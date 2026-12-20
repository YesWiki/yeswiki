<?php

namespace YesWiki\Render\SiteExport;

use Symfony\Component\HttpFoundation\Response;
use YesWiki\Content\Service\FileManager;
use YesWiki\Files\Service\AttachedFileAccess;
use YesWiki\Files\Service\LocalFiles;
use YesWiki\Files\Service\Storage;
use YesWiki\Kernel\Service\AssetPublisher;

/** Copies into the export the files its pages refer to, when an anonymous visitor may have them. */
final class SiteFiles
{
    private const MEDIA = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'svg', 'ico', 'mp3', 'ogg', 'oga', 'ogv', 'wav', 'flac', 'aac', 'm4a', 'mp4', 'webm', 'mov', 'pdf',
    ];

    private const DISPLAYED_AS_PAGES = ['html', 'htm', 'xhtml', 'xht', 'xml', 'xsl', 'js', 'mjs', 'css', 'mht', 'mhtml'];

    /** @var array<string, string|null> address => path in the export, null when it stays out */
    private array $taken = [];

    /** @var array<string, true> */
    private array $usedByThePage = [];

    private string $page = '';

    /** @var array<string, string> */
    private array $leftOut = [];

    /** @param \Closure(string, array<string, string>): Response $visit */
    public function __construct(
        private readonly WikiAddresses $addresses,
        private readonly ExportFolder $folder,
        private readonly Storage $storage,
        private readonly LocalFiles $localFiles,
        private readonly AttachedFileAccess $access,
        private readonly \Closure $visit,
        private readonly bool $hasPublicAddress,
    ) {
    }

    public function startPage(string $page): void
    {
        $this->page = $page;
        $this->usedByThePage = [];
    }

    /** @return list<string> */
    public function usedByThePage(): array
    {
        return array_map('strval', array_keys($this->usedByThePage));
    }

    /** @return array<string, string> the addresses of files that stay out => the first page that uses them */
    public function leftOut(): array
    {
        return $this->leftOut;
    }

    /** Whether an address names a file, whoever may have it. */
    public function isFile(string $address): bool
    {
        $read = $this->addresses->read($address);

        return isset($read['file']) || $this->downloadTag((string)($read['route'] ?? '')) !== null;
    }

    /** Copies the file an address names, and gives its exported address, or null when it stays out. */
    public function take(string $address): ?string
    {
        $read = $this->addresses->read($address);
        if ($read === null) {
            return null;
        }
        $key = $read['file'] ?? '?' . ($read['route'] ?? '') . ($read['query'] === [] ? '' : '&' . http_build_query($read['query']));
        if (!array_key_exists($key, $this->taken)) {
            $download = $this->downloadTag((string)($read['route'] ?? ''));
            $this->taken[$key] = match (true) {
                isset($read['file']) => $this->copy($read['file']),
                $download !== null => $this->download($download, $read['query']),
                default => null,
            };
        }
        $path = $this->taken[$key];
        if ($path === null) {
            $this->leftOut[$key] ??= $this->page;

            return null;
        }
        $this->usedByThePage[$key] = true;

        return $this->addresses->of($path) . $this->version($address) . ($read['fragment'] === '' ? '' : '#' . $read['fragment']);
    }

    /** The `?v=` that makes browsers fetch a stylesheet or a script again after an upgrade. */
    private function version(string $address): string
    {
        return preg_match('~\?(v=[A-Za-z0-9._-]+)~', $address, $found) === 1 ? '?' . $found[1] : '';
    }

    private function downloadTag(string $route): ?string
    {
        return preg_match('~^api/files/([^/]+)/download$~i', $route, $found) === 1 ? $found[1] : null;
    }

    private function copy(string $path): ?string
    {
        $path = (string)preg_replace('~^cache/assets/[^/]+/~', '', $path);
        if (preg_match('~(^|/)\.|//|\\\\|[\x00-\x1f]~', $path) === 1) {
            return null;
        }
        if (preg_match('~^(files|cache)/~', $path) === 1) {
            return $this->copyAttachment($path);
        }
        $sources = AssetPublisher::withReferences($path);
        foreach ($sources as $relative => $source) {
            $this->folder->put($relative, $this->withoutTheWikisAddress($relative, $this->localFiles->read($source)));
        }

        return $sources === [] ? null : $path;
    }

    /** Points what a theme or a custom stylesheet wrote in full at the exported site. */
    private function withoutTheWikisAddress(string $path, string $contents): string
    {
        if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['css', 'js', 'mjs', 'svg', 'json'], true)) {
            return $contents;
        }

        return (string)preg_replace_callback($this->addresses->pattern(), function (array $found): string {
            $file = $this->addresses->read($found[0])['file'] ?? null;

            return $file === null ? $this->addresses->siteFolder() . '/' : $this->addresses->of($file);
        }, $contents);
    }

    private function copyAttachment(string $path): ?string
    {
        if (!$this->hasPublicAddress && preg_match('~^cache/(qrcode|qrcards|print)-~', $path) === 1) {
            return null;
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $readable = in_array($extension, self::MEDIA, true) || (str_starts_with($path, 'files/') && !$this->isRisky($path));
        if (!$readable || !$this->storage->fileExists($path) || !$this->access->mayRead($path)) {
            return null;
        }
        $this->folder->put($path, $this->storage->read($path));

        return $path;
    }

    /** @param array<array-key, mixed> $query */
    private function download(string $tag, array $query): ?string
    {
        $asked = [];
        foreach (['width', 'height', 'mode'] as $name) {
            if (is_string($query[$name] ?? null) && preg_match('/^[a-z0-9]+$/i', $query[$name]) === 1) {
                $asked[$name] = $query[$name];
            }
        }
        $response = ($this->visit)("api/files/$tag/download", $asked);
        if ($response->getStatusCode() !== Response::HTTP_OK) {
            return null;
        }
        ob_start();
        $response->sendContent();
        $contents = (string)ob_get_clean();

        $name = preg_match('~filename="(.*)"$~', (string)$response->headers->get('Content-Disposition'), $found) === 1 ? $found[1] : '';
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $extension = preg_match('/^[a-z0-9]{1,10}$/', $extension) === 1 && !$this->isRisky($name) ? $extension : 'bin';
        $path = 'files/' . $tag . ($asked === [] ? '' : '_' . implode('_', $asked)) . '.' . $extension;
        $this->folder->put($path, $contents);

        return $path;
    }

    /** Whether a web server could run the file, or a browser display it as a page of the site. */
    private function isRisky(string $name): bool
    {
        return FileManager::hasExecutableExtension($name) || in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::DISPLAYED_AS_PAGES, true);
    }
}
