<?php

namespace YesWiki\Files\Service;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Kernel\Service\PinnedFetcher;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\SsrfUrlValidator;
use YesWiki\Kernel\Service\UrlFormatter;

/** A picture from somewhere else, fetched once and served from here. */
class RemoteImageCache
{
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const MISS_TTL = 3600;
    private const USER_AGENT = 'YesWiki/1.0 (+https://yeswiki.net)';
    private const TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
    private const EXTENSION = 'webp';

    private ParameterBagInterface $params;
    private RuntimeConfig $config;
    private UrlFormatter $urlFormatter;
    private ImageResizer $resizer;
    private Storage $storage;
    private PinnedFetcher $fetcher;

    public function __construct(
        ParameterBagInterface $params,
        RuntimeConfig $config,
        UrlFormatter $urlFormatter,
        ImageResizer $resizer,
        Storage $storage,
        ?PinnedFetcher $fetcher = null
    ) {
        $this->params = $params;
        $this->config = $config;
        $this->urlFormatter = $urlFormatter;
        $this->resizer = $resizer;
        $this->storage = $storage;
        $this->fetcher = $fetcher ?? new PinnedFetcher(new SsrfUrlValidator($params));
    }

    /** Whether a field value links to another address rather than naming an uploaded file. */
    public static function isRemote(mixed $value): bool
    {
        return is_string($value) && preg_match('#^(https?:)?//#i', trim($value)) === 1;
    }

    /** The address of one of the wiki's files, asked at that size; any other address as it is. */
    public static function sized(string $url, int $width, int $height, string $mode = 'fit'): string
    {
        if ($width < 1 || $height < 1 || preg_match('#api/files/[^/?&]+/download#', $url) !== 1) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?')
            . http_build_query(['width' => $width, 'height' => $height] + ($mode === 'crop' ? ['mode' => 'crop'] : []));
    }

    /**
     * This picture, served from this wiki -- or the address it came from, if it cannot be.
     *
     * @phpstan-impure
     */
    public function localUrl(string $url, ?int $width = null, ?int $height = null, string $mode = 'fit'): string
    {
        $url = trim($url);
        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        }
        if (!$this->isFetchable($url)) {
            return self::sized($url, (int)$width, (int)$height, $mode);
        }

        $width = $width ?: (int)($this->config['image-render-max-width'] ?? 0);
        $height = $height ?: (int)($this->config['image-render-max-height'] ?? 0);
        if ($width < 1 || $height < 1) {
            return $url;
        }

        $directory = $this->directory();
        $key = sha1($url . '|' . $width . 'x' . $height);
        $cached = $directory . '/' . $key . '.' . self::EXTENSION;
        if ($this->storage->fileExists($cached)) {
            return $this->storage->url($cached);
        }

        $miss = $directory . '/' . $key . '.miss';
        if ($this->storage->fileExists($miss) && (time() - $this->storage->lastModified($miss)) < self::MISS_TTL) {
            return $url;
        }

        $stored = $this->store($url, $directory, $key, $width, $height);
        if ($stored === null) {
            $this->storage->storeDerived($miss, '');

            return $url;
        }

        return $this->storage->url($stored);
    }

    /** Is this an address worth this server making a request to? */
    private function isFetchable(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = (string)($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        return !str_starts_with($url, $this->urlFormatter->getBaseUrl());
    }

    /** The shared cache directory, which the first write brings into being. */
    private function directory(): string
    {
        $attachConfig = $this->params->get('attach_config');
        $base = is_array($attachConfig) ? (string)($attachConfig['cache_path'] ?? 'cache') : 'cache';

        return $base . '/remote';
    }

    /** Fetch, check, resize, keep. */
    private function store(string $url, string $directory, string $key, int $width, int $height): ?string
    {
        $bytes = $this->fetch($url);
        if ($bytes === null) {
            return null;
        }

        $size = @getimagesizefromstring($bytes);
        if ($size === false || !in_array($size[2], self::TYPES, true)) {
            return null;
        }

        $destination = $directory . '/' . $key . '.' . self::EXTENSION;

        if ($size[2] === IMAGETYPE_WEBP && $size[0] <= $width && $size[1] <= $height) {
            return $this->storage->storeDerived($destination, $bytes) ? $destination : null;
        }

        $temporary = $destination . '.tmp';
        if (!$this->storage->storeDerived($temporary, $bytes)) {
            return null;
        }

        $resized = $this->resizer->resize(
            $temporary,
            $destination,
            min($width, $size[0]),
            min($height, $size[1])
        );
        $this->storage->delete($temporary);

        return $resized === $destination ? $destination : null;
    }

    /** GET, with a ceiling on both time and size, from a public address checked again on every redirect. */
    protected function fetch(string $url): ?string
    {
        try {
            return $this->fetcher->fetch($url, [
                'connectTimeout' => 5,
                'timeout' => 10,
                'maxBytes' => self::MAX_BYTES,
                'userAgent' => self::USER_AGENT,
            ]);
        } catch (\Throwable $error) {
            return null;
        }
    }
}
