<?php

namespace YesWiki\Import\Service;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Mime\MimeTypes;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\ListManager;
use YesWiki\Files\Service\Storage;
use YesWiki\Kernel\Service\HtmlPurifierService;
use YesWiki\Kernel\Service\PinnedFetcher;
use YesWiki\Kernel\Service\SsrfUrlValidator;

class ImporterManager
{
    /** The source id of a look at settings nobody saved yet. */
    public const PREVIEW = '';

    protected ParameterBagInterface $params;
    protected ContainerInterface $services;
    protected EntryManager $entryManager;
    protected FormManager $formManager;
    protected ListManager $listManager;
    /** @var array<string, class-string<Importer>>|null */
    private ?array $availableImporters = null;

    public function __construct(
        ParameterBagInterface $params,
        ContainerInterface $services,
        EntryManager $entryManager,
        FormManager $formManager,
        ListManager $listManager,
        private readonly Storage $storage,
        private readonly PinnedFetcher $fetcher,
        private readonly SsrfUrlValidator $ssrfUrlValidator,
    ) {
        $this->params = $params;
        $this->services = $services;
        $this->entryManager = $entryManager;
        $this->formManager = $formManager;
        $this->listManager = $listManager;
    }

    /**
     * Every importer this wiki has, core's and any extension's, as [short name => class].
     *
     * @return array<string, class-string<Importer>>
     */
    public function getAvailableImporters(): array
    {
        if ($this->availableImporters !== null) {
            return $this->availableImporters;
        }
        if (!$this->services instanceof Container) {
            return [];
        }
        $importers = [];
        foreach ($this->services->getServiceIds() as $serviceId) {
            if (!str_ends_with($serviceId, 'Importer') || !is_subclass_of($serviceId, Importer::class)) {
                continue;
            }
            $parts = explode('\\', $serviceId);
            $shortName = substr((string)end($parts), 0, -strlen('Importer'));
            if ($shortName === '') {
                continue;
            }
            $importers[$shortName] = $serviceId;
        }
        $this->availableImporters = $importers;

        return $importers;
    }

    /**
     * That importer, set to read those options; null when no such importer is installed.
     *
     * @param array<string, mixed> $options
     */
    private function importerFor(string $source, array $options): ?Importer
    {
        $className = $this->getAvailableImporters()[$options['importer'] ?? ''] ?? null;

        return $className === null ? null : new $className(
            $source,
            new ParameterBag(['dataSources' => [$source => $options]] + $this->params->all()),
            $this->services,
            $this->entryManager,
            $this,
            $this->formManager,
            $this->listManager
        );
    }

    /**
     * What can be imported from that address, by importer.
     *
     * @return array<string, array<string, string>> [importer => [url to import from => its name]]
     */
    public function recognise(string $address): array
    {
        $found = [];
        ob_start();
        foreach ($this->getAvailableImporters() as $importer => $className) {
            $found[$importer] = $className::recognise($address, $this->services);
        }
        ob_end_clean();

        return array_filter($found);
    }

    /**
     * Why those options cannot make a source, null when they can.
     *
     * @param array<string, mixed> $options
     */
    public function problemWith(array $options): ?string
    {
        try {
            return $this->importerFor(self::PREVIEW, $options) === null ? _t('IMPORTER_UNKNOWN') : null;
        } catch (\Throwable $refused) {
            return $refused->getMessage();
        }
    }

    /**
     * What a source would bring, read without writing anything.
     *
     * @param array<string, mixed> $options
     *
     * @return array{titles: list<string>, total: int}
     *
     * @throws \Throwable when it cannot be read
     */
    public function preview(array $options, int $limit = 5): array
    {
        ob_start();
        try {
            $importer = $this->importerFor(self::PREVIEW, $options);
            $titles = $importer === null ? [] : $importer->titles($importer->getData());
        } finally {
            ob_end_clean();
        }

        return ['titles' => array_slice($titles, 0, $limit), 'total' => count($titles)];
    }

    /**
     * The options of a source from the form an admin sent: its importer's settings, plus the name, form, frequency and field mapping any source has.
     * A password left empty stays the stored one.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     */
    public function optionsFromInput(string $importer, array $input, array $stored = []): array
    {
        $className = $this->getAvailableImporters()[$importer] ?? null;
        if ($className === null) {
            return [];
        }
        $options = ['importer' => $importer];
        foreach ($className::getAdminFields() as $key => $field) {
            $isAuth = str_starts_with($key, 'auth_');
            $name = $isAuth ? substr($key, 5) : $key;
            $value = $input['options'][$key] ?? '';
            if ($field['type'] === 'checkbox') {
                $value = !empty($value);
            } elseif ($field['type'] === 'password' && $value === '') {
                $value = ($isAuth ? $stored['auth'] ?? [] : $stored)[$name] ?? '';
            }
            if ($value === '') {
                continue;
            }
            $value = $className::normalizeAdminFieldValue($key, $value);
            if ($isAuth) {
                $options['auth'][$name] = $value;
            } else {
                $options[$name] = $value;
            }
        }
        $every = (int)($input['every'] ?? 0);
        $options += array_filter([
            'name' => trim((string)($input['name'] ?? '')),
            'formId' => $className::needsBazarForm() ? (string)($input['formId'] ?? '') : '',
            'fieldsMapping' => array_filter((array)($input['fieldsMapping'] ?? [])),
            'syncIntervalInMin' => $every,
        ]);

        return $className::normalizeAdminOptions($options + ['syncOnMaintenance' => $every > 0]);
    }

    /**
     * Build the remote/local field lists for the mapping table when $importer is pointed at an existing local form: fields come from the importer's fixed getOwnFields() list, or (e.g.
     *
     * @param array<string, mixed> $sourceOptions
     * @param array<string, mixed> $localForm
     *
     * @return array{remote: list<array{key: string, label: string}>, local: list<array{key: string, label: string}>}|null
     */
    public function getFieldMapping(string $importer, array $sourceOptions, array $localForm): ?array
    {
        $available = $this->getAvailableImporters();
        $className = $available[$importer] ?? null;
        $ownFields = $className !== null ? $className::getOwnFields() : [];
        $remoteFields = !empty($ownFields) ? $ownFields : $this->fetchRemoteFormFields($sourceOptions);
        if (empty($remoteFields)) {
            return null;
        }

        return [
            'remote' => $remoteFields,
            'local' => $this->fieldsAsList($localForm['prepared'] ?? []),
        ];
    }

    /**
     * Log into the remote wiki and fetch its form's fields (key + label), to build the field-mapping table.
     *
     * @param array<string, mixed> $sourceOptions
     *
     * @return list<array{key: string, label: string}>|null
     */
    private function fetchRemoteFormFields(array $sourceOptions): ?array
    {
        if (empty($sourceOptions['url']) || empty($sourceOptions['remoteFormId'])) {
            return null;
        }
        $noSSLCheck = !empty($sourceOptions['noSSLCheck']);

        $cookie = '';
        if (!empty($sourceOptions['auth']['user'])) {
            $loginResponse = $this->curl(
                rtrim($sourceOptions['url'], '/') . '/?api/login',
                ['Content-Type: application/x-www-form-urlencoded'],
                true,
                http_build_query([
                    'username' => $sourceOptions['auth']['user'],
                    'password' => $sourceOptions['auth']['password'] ?? '',
                ]),
                $noSSLCheck,
                true
            );
            preg_match_all('/^Set-Cookie:\s*([^;]*)/mi', (string)$loginResponse, $matches);
            $cookie = implode('; ', $matches[1]);
        }

        $formResponse = $this->curl(
            rtrim($sourceOptions['url'], '/') . '/?api/forms/' . $sourceOptions['remoteFormId'],
            $cookie === '' ? [] : ['Cookie: ' . $cookie],
            false,
            [],
            $noSSLCheck
        );
        $remoteForm = json_decode((string)$formResponse, true);
        $template = $remoteForm['template'] ?? $remoteForm['bn_template'] ?? null;
        if (empty($template)) {
            return null;
        }

        return $this->fieldsAsList($this->formManager->prepareData(['template' => is_array($template) ? $template : $this->formManager->parseTemplate((string)$template)]));
    }

    /**
     * @param array<mixed> $fields prepared fields (FormManager::prepareData())
     *
     * @return list<array{key: string, label: string}>
     */
    private function fieldsAsList(array $fields): array
    {
        $result = [];
        foreach ($fields as $field) {
            if ($field && !empty($field->getPropertyName())) {
                $result[] = ['key' => $field->getPropertyName(), 'label' => $field->getLabel()];
            }
        }

        return $result;
    }

    /**
     * Imports one source by hand, answering a failure rather than throwing it, and keeps the run in its log.
     *
     * @param array<string, mixed> $sourceOptions
     *
     * @return array{result: string, log: string, failed: bool}
     */
    public function syncByHand(string $source, array $sourceOptions, bool $wipe = false): array
    {
        $failed = false;
        ob_start();
        try {
            $result = $this->syncSource($source, $sourceOptions, $wipe);
        } catch (\Throwable $error) {
            $failed = true;
            $result = $error->getMessage();
        }
        $log = trim(ob_get_clean() . "\n" . $result);
        $this->services->get(SyncLog::class)->recordRun($source, $log, $failed);

        return ['result' => $result, 'log' => $log, 'failed' => $failed];
    }

    /**
     * Imports one source and answers what to tell its admin; throws when the importer is unknown or the import failed.
     *
     * @param array<string, mixed> $sourceOptions
     *
     * @throws \RuntimeException
     */
    public function syncSource(string $source, array $sourceOptions, bool $wipe = false): string
    {
        $startTime = microtime(true);
        $importer = $this->importerFor($source, $sourceOptions);
        if (!$importer) {
            throw new \RuntimeException('Importer ' . ($sourceOptions['importer'] ?? '') . ' not found');
        }
        try {
            $data = $importer->getData();
            if ($wipe) {
                $this->wipe($importer, $sourceOptions, $importer->sourceAnswered($data));
            }
            $data = $importer->mapData($data);
            $importer->syncFormModel();
            $importer->syncData($data);
        } catch (\Throwable $th) {
            throw new \RuntimeException($th->getMessage() . ' ' . _t('IMPORTER_ELAPSED_TIME', ['duration' => $this->formatDuration($startTime)]), 0, $th);
        }

        return _t('SOURCE_SUCCESSFULLY_SYNCED', ['source' => $source])
            . ' ' . _t('IMPORTER_ELAPSED_TIME', ['duration' => $this->formatDuration($startTime)]);
    }

    /**
     * Deletes the target form and its entries before a rebuild, unless the source brought nothing back.
     *
     * @param array<string, mixed> $sourceOptions
     */
    private function wipe(Importer $importer, array $sourceOptions, bool $sourceAnswered): void
    {
        $formId = (string)($sourceOptions['formId'] ?? '');
        if (!$importer::needsBazarForm() || $formId === '') {
            return;
        }
        if (!$sourceAnswered) {
            echo _t('IMPORTER_WIPE_SKIPPED', ['formId' => $formId]) . "\n";

            return;
        }
        $this->formManager->delete($formId);
        echo _t('IMPORTER_SOURCE_WIPED', ['formId' => $formId]) . "\n";
    }

    private function formatDuration(float $startTime): string
    {
        return number_format(microtime(true) - $startTime, 2) . 's';
    }

    /**
     * A request to a source wiki pinned to the checked address: reads go through PinnedFetcher, a login is one pinned request that follows no redirect.
     *
     * @param list<string>             $headers
     * @param string|array<mixed>|null $postData
     *
     * @return string|false the response body, or false when the request could not be made
     */
    public function curl(
        string $url,
        array $headers = [],
        bool $isPost = false,
        $postData = null,
        bool $noSSLCheck = false,
        bool $showHeader = false,
        int $timeoutInSec = 30
    ) {
        if (!$isPost && !$showHeader) {
            try {
                return $this->fetcher->fetch($url, [
                    'connectTimeout' => $timeoutInSec,
                    'timeout' => $timeoutInSec,
                    'headers' => $headers,
                    'verifyPeer' => !$noSSLCheck,
                ]);
            } catch (\Throwable $error) {
                echo 'Erreur de connexion à "' . $url . '" : ' . $error->getMessage() . "\n";

                return false;
            }
        }

        try {
            $pin = $this->ssrfUrlValidator->curlPin($url, ['http', 'https']);
        } catch (\Throwable $error) {
            echo 'Erreur de connexion à "' . $url . '" : ' . $error->getMessage() . "\n";

            return false;
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return false;
        }
        curl_setopt_array($ch, $pin + [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADER => $showHeader,
            CURLOPT_CONNECTTIMEOUT => $timeoutInSec,
            CURLOPT_TIMEOUT => $timeoutInSec,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POST => $isPost,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        if ($postData) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        }
        if ($noSSLCheck) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        }
        $response = curl_exec($ch);
        $errors = curl_error($ch);
        if (!empty($errors)) {
            echo 'Erreur de connexion à "' . $url . '" : ' . $errors . "\n";
        }

        return is_bool($response) ? false : $response;
    }

    /**
     * Download $sourceUrl into the wiki's upload directory and return the local file name to store in an entry's file/image field (empty string on failure).
     *
     * @param list<string> $headers request headers, a session cookie above all: a login-protected upload directory answers 403 without one
     */
    public function downloadFile(
        string $sourceUrl,
        bool $noSSLCheck = false,
        int $timeoutInSec = 30,
        bool $replaceExisting = false,
        ?string $destFileName = null,
        array $headers = []
    ): string {
        if (empty($sourceUrl)) {
            return '';
        }
        $urlFileName = rawurldecode(basename(parse_url($sourceUrl, PHP_URL_PATH) ?: $sourceUrl));
        $destFile = $this->sanitizeDownloadedFileName($destFileName ?? (sha1($sourceUrl) . '_' . $urlFileName));
        if (empty($destFile)) {
            echo 'Fichier "' . $sourceUrl . '" non téléchargé : nom ou extension de fichier non autorisé.' . "\n";

            return '';
        }
        $destPath = $this->uploadPath() . '/' . $destFile;
        if ($this->storage->exists($destPath) && !$replaceExisting) {
            return $destFile;
        }

        try {
            $body = $this->fetcher->stream($sourceUrl, [
                'connectTimeout' => $timeoutInSec,
                'timeout' => $timeoutInSec,
                'headers' => $headers,
                'verifyPeer' => !$noSSLCheck,
            ]);
        } catch (\Throwable $error) {
            echo 'Téléchargement de "' . $sourceUrl . '" échoué : ' . $error->getMessage() . "\n";

            return '';
        }

        if (pathinfo($destFile, PATHINFO_EXTENSION) === '') {
            $destFile = $this->sanitizeDownloadedFileName($destFile . '.' . $this->extensionOf($body));
            if (pathinfo($destFile, PATHINFO_EXTENSION) === '') {
                fclose($body);
                echo 'Fichier "' . $sourceUrl . '" non conservé : type de fichier non autorisé.' . "\n";

                return '';
            }
            $destPath = $this->uploadPath() . '/' . $destFile;
        }

        try {
            $this->storage->writeStream($destPath, $body);
        } finally {
            fclose($body);
        }
        if (!$this->services->get(HtmlPurifierService::class)->cleanStoredFile($destPath)) {
            echo 'Fichier "' . $sourceUrl . '" non conservé : ' . _t('ERROR_UNSAFE_FILE') . "\n";

            return '';
        }

        return $destFile;
    }

    /**
     * The first extension of these bytes' type that the wiki takes, '' when there is none.
     *
     * @param resource $body
     */
    private function extensionOf($body): string
    {
        $known = MimeTypes::getDefault()->getExtensions(mime_content_type($body) ?: '');
        rewind($body);
        $authorized = $this->params->has('authorized-extensions') ? $this->params->get('authorized-extensions') : null;

        return (string)(is_array($authorized) ? current(array_intersect($known, array_map('strval', array_keys($authorized)))) : $known[0] ?? '');
    }

    /** A remote file's name as this wiki writes it. */
    public static function plainFileName(string $fileName): string
    {
        return trim((string)preg_replace('/[^A-Za-z0-9._-]/', '_', basename(str_replace('\\', '/', $fileName))), '.');
    }

    private function uploadPath(): string
    {
        $attachConfig = $this->params->has('attach_config') ? $this->params->get('attach_config') : [];
        $attachConfig = is_array($attachConfig) ? $attachConfig : [];
        $path = !empty($attachConfig['upload_path']) ? $attachConfig['upload_path'] : 'files';

        return rtrim((string)$path, '/');
    }

    /**
     * Keep a downloaded file's name usable as a plain file name inside the upload directory: it comes from a remote source, so it must not escape that directory nor land there with an extension the wiki would refuse on a regular upload (a server-side executable one above all).
     */
    private function sanitizeDownloadedFileName(string $fileName): string
    {
        $fileName = self::plainFileName($fileName);
        if ($fileName === '' || strlen($fileName) > 200) {
            return '';
        }
        $extension = (string)preg_replace('/_+$/', '', strtolower((string)pathinfo($fileName, PATHINFO_EXTENSION)));
        $forbiddenExts = [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'phtml', 'phar',
            'cgi', 'pl', 'py', 'sh', 'bash', 'exe', 'com', 'bat', 'htaccess', 'htpasswd',
        ];
        if (in_array($extension, $forbiddenExts, true)) {
            return '';
        }
        $authorizedExts = $this->params->has('authorized-extensions') ? $this->params->get('authorized-extensions') : null;
        if (is_array($authorizedExts) && $extension !== '' && !array_key_exists($extension, $authorizedExts)) {
            return '';
        }

        return $fileName;
    }
}
