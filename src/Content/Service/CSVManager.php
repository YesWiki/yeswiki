<?php

namespace YesWiki\Content\Service;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Content\Entity\CsvDialect;
use YesWiki\Content\Field\CheckboxField;
use YesWiki\Content\Field\DateField;
use YesWiki\Content\Field\EnumField;
use YesWiki\Content\Field\FileField;
use YesWiki\Content\Field\ImageField;
use YesWiki\Content\Field\MapField;
use YesWiki\Content\Field\TagsField;
use YesWiki\Files\Service\AttachedFilePaths;
use YesWiki\Files\Service\RemoteFile;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\HtmlPurifierService;
use YesWiki\Kernel\Service\StringUtilService;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Search\Service\SearchManager;

/**
 * @phpstan-type CsvHeader array{field: \YesWiki\Content\Field\BazarField, fullHeader: string}
 * @phpstan-type CsvHeaders array<string, CsvHeader>
 * @phpstan-type CsvDetection array{columnIndexes: array<string, int>, firstLine: array<string, mixed>, headers: CsvHeaders, originalHeadersKeys: list<string>}
 * @phpstan-type CsvExtracted list<array{entry: array<string, mixed>, errormsg: list<string>}>
 * @phpstan-type CsvReading array{extracted: CsvExtracted|null, dialect: CsvDialect|null, problem: string|null}
 */
class CSVManager
{
    /** What tells Excel a CSV is UTF-8 (end-users 02). */
    public const UTF8_BOM = "\xEF\xBB\xBF";

    public const IMPORTABLE_EXTENSIONS = ['csv', 'tsv', 'txt'];

    private const SNIFFED_BYTES = 65536;
    private const SNIFFED_LINES = 10;

    /** The delimiter, encoding and byte order mark of a file, read from its first bytes. */
    public static function sniff(string $head): CsvDialect
    {
        $hadBom = str_starts_with($head, self::UTF8_BOM);
        if ($hadBom) {
            $head = substr($head, strlen(self::UTF8_BOM));
        }
        $head = substr($head, 0, self::SNIFFED_BYTES);
        $lastNewline = strrpos($head, "\n");
        if (strlen($head) === self::SNIFFED_BYTES && $lastNewline !== false) {
            $head = substr($head, 0, $lastNewline);
        }
        $encoding = mb_check_encoding($head, CsvDialect::UTF8) ? CsvDialect::UTF8 : CsvDialect::WINDOWS_1252;

        $best = CsvDialect::DELIMITERS[0];
        $bestScore = 0;
        foreach (CsvDialect::DELIMITERS as $delimiter) {
            $score = self::agreeingLines($head, $delimiter);
            if ($score > $bestScore) {
                [$best, $bestScore] = [$delimiter, $score];
            }
        }

        return new CsvDialect($best, $encoding, $hadBom);
    }

    /** How many of the first lines split into the same number of fields, more than one, with that delimiter. */
    private static function agreeingLines(string $head, string $delimiter): int
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return 0;
        }
        fwrite($stream, $head);
        rewind($stream);
        $counts = [];
        for ($line = 0; $line < self::SNIFFED_LINES && ($fields = fgetcsv($stream, 0, $delimiter, '"', '')) !== false; $line++) {
            if (count($fields) > 1) {
                $counts[count($fields)] = ($counts[count($fields)] ?? 0) + 1;
            }
        }
        fclose($stream);

        return $counts === [] ? 0 : max($counts);
    }

    /** Whether the import takes a file by that name: `.csv`, `.tsv` or `.txt`, in any case. */
    public static function isImportableFilename(string $filename): bool
    {
        return in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), self::IMPORTABLE_EXTENSIONS, true);
    }

    protected bool $debug;
    protected EntryManager $entryManager;
    protected FormManager $formManager;
    protected ContainerInterface $container;
    protected bool $importdone;

    /** @var list<string> */
    protected array $errormsg;

    protected UrlFormatter $urlFormatter;
    protected Storage $storage;

    /**
     * contructor.
     */
    public function __construct(
        EntryManager $entryManager,
        FormManager $formManager,
        ContainerInterface $container,
        UrlFormatter $urlFormatter,
        Storage $storage,
    ) {
        $this->storage = $storage;
        $this->urlFormatter = $urlFormatter;
        $this->entryManager = $entryManager;
        $this->formManager = $formManager;
        $this->container = $container;
        $this->debug = (bool)$this->container->get(\YesWiki\Kernel\Service\RuntimeConfig::class)->getValue('debug');
        $this->importdone = false;
        $this->errormsg = [];
    }

    /**
     * A stored `Y-m-d H:i:s` as `d/m/Y H:i:s`, or the raw value when it does not parse.
     */
    private static function formatStoredDate(mixed $stored): string
    {
        $date = is_string($stored) ? date_create_from_format('Y-m-d H:i:s', $stored) : false;

        return $date === false ? (string)$stored : date_format($date, 'd/m/Y H:i:s');
    }

    /**
     * get headers from a form, keyed by property name.
     *
     * @param array<string, mixed> $form
     *
     * @return CsvHeaders
     */
    private function getHeaders(array $form): array
    {
        $headers = [];
        foreach ($form['prepared'] as $field) {
            $propName = $field->getPropertyName();
            if (!empty($propName)) {
                $fullHeader = $field->getLabel();
                if (!empty($fullHeader)) {
                    if ($field->isRequired()) {
                        $fullHeader .= ' *';
                    }

                    $headers[$propName] = [
                        'field' => $field,
                        'fullHeader' => $fullHeader,
                    ];
                }
            }
        }

        return $headers;
    }

    /**
     * convert array to csv.
     *
     * @param array<int, array<int|string, mixed>>|null $data
     */
    public function arrayToCSV(?array $data): string
    {
        $csv = '';
        if (!empty($data)) {
            $csvResource = fopen('php://temp/maxmemory:' . (50 * 1024 * 1024), 'r+');
            if ($csvResource === false) {
                throw new \Exception('could not open a temporary stream to build the CSV');
            }

            foreach ($data as $line) {
                fputcsv($csvResource, $line, ',', '"', '');
            }
            rewind($csvResource);

            $csv = stream_get_contents($csvResource);

            fclose($csvResource);
        }

        return (string)$csv;
    }

    /**
     * get CSV of all entries from form.
     *
     * @param array<string, mixed>      $pParams  parameters for SearchManager::search:
     *                                            "query" (string|array) and "keywords" (string)
     * @param array<string, mixed>|null $pOptions "fakeMode" (bool) to create a template,
     *                                            "keysInsteadOfValues" (bool) to export keys
     * @param mixed                     $pFormID  a form id, or the `locals`/`externals` shape getTheID() reads
     *
     * @return list<list<mixed>>|null the CSV rows, header row first; null when there is no form
     */
    public function getCSVfromFormId(
        $pFormID,
        array $pParams,
        ?array $pOptions = null,
    ): ?array {
        $vBazarListService = $this->container->get(BazarListService::class);

        $vID = $vBazarListService->getTheID($pFormID);
        if (empty($vID)) {
            return null;
        }

        $vForms = $pOptions['forms'] ?? $vBazarListService->getForms(array_merge($pParams, ['id' => $pFormID]));

        $vForm = $vForms[$vID['key']];

        $vFakeMode = isset($pOptions) ? ($pOptions['fakeMode'] ?? false) : false;
        $vKeysInsteadOfValues = isset($pOptions) ? ($pOptions['keysInsteadOfValues'] ?? false) : false;

        if (empty($vForm)) {
            throw new \Exception('Cannot get form');
        }

        $csv_raw = [];

        $headers = $this->getHeaders($vForm);

        $csv_raw[] = array_values(array_merge(
            $vFakeMode ? [] : ['datetime_create', 'datetime_latest'],
            $vKeysInsteadOfValues
                ? array_keys($headers)
                : array_map(function ($fieldHeader) {
                    return $fieldHeader['fullHeader'];
                }, $headers),
        ));

        if (!$vFakeMode) {
            $vSearchManager = $this->container->get(SearchManager::class);

            $request = $this->container->get(CurrentRequest::class)->get();
            $vQuery = $vSearchManager->aggregateQueries($pParams['query'] ?? null, $request->query->all());
            $vKeywords = $vSearchManager->aggregateKeywords($pParams['keywords'] ?? null, CurrentRequest::input($request, 'q'), CurrentRequest::input($request, 'keywords'));

            $vEntries = $vBazarListService->getEntries(array_merge($pParams, [
                'id' => $pFormID,
                'keywords' => $vKeywords,
                'queries' => $vQuery,
                'forms' => $vForms,
            ]));
            $vEntries = $vBazarListService->filterEntriesOnFacets($vEntries);

            foreach ($vEntries as $vEntry) {
                $csv_raw[] = $this->getCSVLineFromEntry($vEntry, $headers, $vKeysInsteadOfValues);
            }
        } else {
            for ($i = 1; $i < 4; $i++) {
                $csv_line = $this->getTemplateCSVLine($headers, $i);
                if ($csv_line) {
                    $csv_raw[] = $csv_line;
                }
            }
        }

        return $csv_raw;
    }

    /**
     * getCSVLineFromEntry.
     *
     * @param array<string, mixed> $entry
     * @param CsvHeaders           $headers             from $this->getHeaders
     * @param bool                 $keysInsteadOfValues to export keys insteadof values
     *
     * @return list<mixed> $entry in csv
     */
    private function getCSVLineFromEntry(array $entry, array $headers, bool $keysInsteadOfValues = false): array
    {
        $line = [];
        $line[] = self::formatStoredDate($entry['created_at'] ?? null);
        $line[] = self::formatStoredDate($entry['updated_at'] ?? null);

        foreach ($headers as $propertyName => $header) {
            $value = $entry[$propertyName] ?? null;

            if ($value) {
                if (($header['field'] instanceof ImageField) || ($header['field'] instanceof FileField)) {
                    $value = $this->storage->url(AttachedFilePaths::UPLOAD_DIR . $value);
                } elseif (
                    $header['field'] instanceof EnumField
                    && !($header['field'] instanceof TagsField)
                    && !$keysInsteadOfValues
                ) {
                    $value = $this->getLabelsFromEnumFieldOptions($value, $header['field'], $entry);
                }
            }
            if ($header['field'] instanceof MapField) {
                $vResult = [];

                if (!empty($entry[$header['field']->getPropertyName()])) {
                    $value = $entry[$header['field']->getPropertyName()];

                    if (is_array($value)) {
                        $vResult['latitude'] = $value['latitude'] ?? $value['bf_latitude'] ?? null;
                        $vResult['longitude'] = $value['longitude'] ?? $value['bf_longitude'] ?? null;
                        $vResult['geometries'] = $value['geometries'] ?? null;
                    }
                } elseif (!empty($entry['carte_google'])) {
                    $values = explode('|', (string)$entry['carte_google']);
                    $vResult['latitude'] = $values[0];
                    $vResult['longitude'] = $values[1] ?? null;
                } else {
                    $vResult['latitude'] = $entry['bf_latitude'] ?? null;
                    $vResult['longitude'] = $entry['bf_longitude'] ?? null;
                }

                $value = json_encode($vResult);
            }

            $line[] = $value ?? '';
        }

        return $line;
    }

    /**
     * getLabelsFromEnumFieldOptions.
     *
     * @param mixed                $value the stored value, expected to be a comma-separated string
     * @param array<string, mixed> $entry
     *
     * @return string|null
     */
    private function getLabelsFromEnumFieldOptions($value, EnumField $field, array $entry)
    {
        if (is_array($value)) {
            $reasonMessage = 'an array : ' . json_encode($value)
                . ', which has been exported to string (not maintained). ';
            $value = implode(',', array_values($value));
        }

        if (!is_string($value)) {
            $reasonMessage = 'this : ' . json_encode($value)
                . ', which was replaced by null. ';
            $value = null;
        }
        if ($this->debug && !empty($reasonMessage)) {
            trigger_error('Error when exporting \'' . $field->getPropertyName() . '\''
                . ' from entry \'' . ($entry['tag'] ?? '<no tag>') . '\'.'
                . ' Waiting a string, giving ' . $reasonMessage
                . 'You should edit and save this entry to prevent error.');
        }

        if (!empty($value)) {
            $options = $field->getOptions();
            $values = array_map(function ($tag) use ($options) {
                return $options[$tag] ?? $tag;
            }, explode(',', $value));
            $newValue = rtrim($this->arrayToCSV([$values]), "\n");
        }

        return $newValue ?? null;
    }

    /**
     * getTempalteCSVLine.
     *
     * @param CsvHeaders $headers from $this->getHeaders
     *
     * @return list<string> $entry in csv
     */
    private function getTemplateCSVLine(array $headers, int $lineNumber): array
    {
        $line = [];
        $columnNumber = 1;

        foreach ($headers as $propertyName => $header) {
            if ($header['field'] instanceof CheckboxField) {
                $options = $header['field']->getOptions();
                $nb = min(3, count($options));
                if (!empty($options)) {
                    $line[] = rtrim($this->arrayToCSV([
                        array_map(function ($index) use ($options) {
                            return $options[array_keys($options)[$index]];
                        }, range(0, $nb - 1)),
                    ]), "\n");
                } else {
                    $line[] = 'ligne ' . $lineNumber . ' - champ ' . $columnNumber;
                }
            } elseif ($header['field'] instanceof DateField) {
                $line[] = '2026-02-01';
            } elseif ($header['field'] instanceof TagsField) {
                $line[] = implode(',', array_map(function ($index) use ($lineNumber, $columnNumber) {
                    return 'ligne ' . $lineNumber . ' - champ ' . $columnNumber . ' - tag ' . $index;
                }, [1, 2, 3]));
            } elseif ($header['field'] instanceof EnumField) {
                $options = $header['field']->getOptions();
                $index = rand(1, count($options)) - 1;
                $line[] = rtrim($this->arrayToCSV([
                    [
                        'ligne ' . $lineNumber . ' - champ ' . $columnNumber .
                            (empty($options) ? '' : ' - ex: ' . $options[array_keys($options)[$index]]),
                    ],
                ]), "\n");
            } else {
                $line[] = 'ligne ' . $lineNumber . ' - champ ' . $columnNumber;
            }
            $columnNumber++;
        }

        return $line;
    }

    /** @param array<string, mixed> $entry one imported line, created as a new entry and never over the entry holding its tag, whose tag is returned */
    public function importOne(string $formId, array $entry): ?string
    {
        unset($entry['tag'], $entry['id_fiche']);
        $created = $this->container->get(ImportContext::class)->during(fn () => $this->entryManager->create($formId, $entry));

        return empty($created['tag']) ? null : (string)$created['tag'];
    }

    /**
     * importEntry.
     *
     * @param list<string> $importedEntries each a JSON-encoded entry, or a base64-encoded serialized one from an older form
     *
     * @return list<array<string, mixed>>|null $createdEntries, null when an import already ran
     */
    public function importEntry(array $importedEntries, string $formId): ?array
    {
        if ($this->importdone) {
            return null;
        }

        $createdEntries = $this->container->get(ImportContext::class)->during(function () use ($importedEntries, $formId): array {
            $created = [];
            foreach ($importedEntries as $entry) {
                $entry = $this->decodeImportedEntry((string)$entry);
                if ($entry === null) {
                    continue;
                }

                if (isset($entry['tag'])) {
                    unset($entry['tag']);
                }
                $entry = $this->entryManager->create($formId, $entry);

                if ($entry) {
                    $created[] = $entry;
                }
            }

            return $created;
        });
        $this->container->get(EntryUploads::class)->becomeFiles(array_map(static fn (array $entry): string => (string)$entry['tag'], $createdEntries), true);
        $this->importdone = true;

        return $createdEntries;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeImportedEntry(string $posted): ?array
    {
        $entry = json_decode($posted, true);
        if (!is_array($entry)) {
            $decoded = base64_decode($posted, true);
            $entry = $decoded === false ? false : @unserialize($decoded, ['allowed_classes' => false]);
        }
        if (!is_array($entry)) {
            return null;
        }

        return array_map(fn ($value) => is_array($value) ? $value : (string)$value, $entry);
    }

    /**
     * The entries a CSV file holds, without saying how it was read.
     *
     * @param mixed                     $pFormId   a form id, or the shape getTheID() reads
     * @param array<string, mixed>|null $filesData one $_FILES entry
     * @param array<string, mixed>|null $pForm     the form the CSV describes
     *
     * @return CsvExtracted|null
     */
    public function extractCSVfromCSVFile($pFormId, $filesData, bool $detectColumnsOnHeaders = true, $pForm = null, bool $keepRemoteFilesAsUrl = false)
    {
        return $this->readImportFile($pFormId, $filesData, $detectColumnsOnHeaders, $pForm, $keepRemoteFilesAsUrl)['extracted'];
    }

    /**
     * The entries a CSV file holds, how it was read, and why nothing was read when nothing was.
     *
     * @param mixed                     $pFormId   a form id, or the shape getTheID() reads
     * @param array<string, mixed>|null $filesData one $_FILES entry
     * @param array<string, mixed>|null $pForm     the form the CSV describes
     *
     * @return CsvReading
     */
    public function readImportFile($pFormId, $filesData, bool $detectColumnsOnHeaders = true, $pForm = null, bool $keepRemoteFilesAsUrl = false): array
    {
        $reading = ['extracted' => null, 'dialect' => null, 'problem' => null];
        $vID = $this->container->get(BazarListService::class)->getTheID($pFormId);
        if (empty($vID) || $pForm == null || empty($filesData) || $filesData['error'] != 0) {
            return $reading;
        }
        $headers = $this->getHeaders($pForm);
        $filename = basename((string)$filesData['name']);
        if (!self::isImportableFilename($filename)) {
            $reading['problem'] = _t('BAZ_CSV_UNSUPPORTED_FILE', [
                'name' => $filename,
                'extensions' => implode(', ', array_map(fn (string $extension): string => '.' . $extension, self::IMPORTABLE_EXTENSIONS)),
            ]);

            return $reading;
        }

        $handle = $this->storage->readForeignStream($filesData['tmp_name']);
        $content = (string)stream_get_contents($handle);
        fclose($handle);
        $dialect = $reading['dialect'] = self::sniff(substr($content, 0, self::SNIFFED_BYTES));

        $stream = fopen('php://temp/maxmemory:' . (50 * 1024 * 1024), 'r+');
        if ($stream === false) {
            throw new \Exception('could not open a temporary stream to read the CSV');
        }
        fwrite($stream, $dialect->toUtf8($content));
        unset($content);
        rewind($stream);

        $firstLine = fgetcsv($stream, 0, $dialect->delimiter, '"', '');
        $columnIndexesForPropertyNames = $firstLine === false ? null : $this->getColumnIndexesForPropertyNames($firstLine, $headers, $detectColumnsOnHeaders);
        if ($columnIndexesForPropertyNames === null) {
            fclose($stream);
            $reading['problem'] = _t('BAZ_CSV_NO_HEADER_MATCHED', [
                'headers' => implode(', ', array_map(fn (array $header): string => '"' . $header['fullHeader'] . '"', $headers)),
            ]);

            return $reading;
        }

        $extracted = [];
        while (($data = fgetcsv($stream, 0, $dialect->delimiter, '"', '')) !== false) {
            if ($data === [null]) {
                continue;
            }
            $this->errormsg = [];
            $extractedData = $this->getEntryFromCSVLine($data, $headers, $columnIndexesForPropertyNames, $vID['id'], $keepRemoteFilesAsUrl);
            $extracted[] = [
                'entry' => $extractedData,
                'errormsg' => $this->errormsg,
            ];
        }
        fclose($stream);
        $reading['extracted'] = $extracted;

        return $reading;
    }

    /**
     * get columnIndexes for propertyNames.
     *
     * @param list<string|null> $firstLine of the CSV from fgetcsv
     * @param CsvHeaders        $headers   from getHeaders
     *
     * @return array<string, int>|null [$propertyName => $index, ...], null if error
     */
    private function getColumnIndexesForPropertyNames(array $firstLine, array $headers, bool $detectColumnsOnHeaders = false): ?array
    {
        if ($detectColumnsOnHeaders) {
            $firstLineIndexed = [];
            foreach ($firstLine as $key => $val) {
                $firstLineIndexed['key_' . $key] = $val;
            }
            $data = [
                'columnIndexes' => [],
                'firstLine' => $firstLineIndexed,
                'headers' => $headers,
                'originalHeadersKeys' => array_keys($headers),
            ];
            $data = $this->detectDateTimeHeaders($data);
            $data = $this->detectHeadersOnFullHeader($data);
            $data = $this->detectHeadersOnLabels($data);
            $data = $this->detectHeadersOnLabelsWithStar($data);
            $data = $this->detectHeadersOnPropertyName($data);
            if ($data['columnIndexes'] === []) {
                return null;
            }
            $data = $this->detectHeadersModifiedAfterOneDetected($data);
            $columnIndexes = $data['columnIndexes'];
        } else {
            $index = 0;
            $columnIndexes = [];
            foreach ($headers as $propertyName => $header) {
                if (isset($firstLine[$index])) {
                    $columnIndexes[$propertyName] = $index;
                }
                $index++;
            }
        }

        return !empty($columnIndexes) ? $columnIndexes : null;
    }

    /**
     * splice array from key.
     *
     * @param array<string, mixed> $line
     */
    private function array_splice_from_key(array &$line, string $key): void
    {
        $index = array_search($key, array_keys($line));
        if ($index === false) {
            return;
        }
        array_splice($line, $index, 1);
    }

    /**
     * get column indexes for datetimes.
     *
     * @param CsvDetection $data
     *
     * @return CsvDetection
     */
    private function detectDateTimeHeaders(array $data): array
    {
        foreach (['datetime_create', 'datetime_latest'] as $value) {
            $first_found_key = array_search($value, $data['firstLine'], true);
            if ($first_found_key !== false) {
                $first_found_key = (string)$first_found_key;
                $this->array_splice_from_key($data['firstLine'], $first_found_key);
                $data['columnIndexes'][$value] = (int)substr($first_found_key, strlen('key_'));
            }
        }

        return $data;
    }

    /**
     * get column indexes on condition.
     *
     * @param CsvDetection                       $data
     * @param callable(string, CsvHeader): mixed $condition what to look for in the CSV's first line
     *
     * @return CsvDetection
     */
    private function detectHeaders(array $data, $condition): array
    {
        $foundPropertyNames = [];
        foreach ($data['headers'] as $propertyName => $header) {
            $first_found_key = array_search($condition($propertyName, $header), $data['firstLine'], true);
            if ($first_found_key !== false) {
                $first_found_key = (string)$first_found_key;
                $this->array_splice_from_key($data['firstLine'], $first_found_key);
                $foundPropertyNames[] = $propertyName;
                $data['columnIndexes'][$propertyName] = (int)substr($first_found_key, strlen('key_'));
            }
        }
        foreach ($foundPropertyNames as $propertyName) {
            $this->array_splice_from_key($data['headers'], $propertyName);
        }

        return $data;
    }

    /**
     * get column indexes on fullHeaders.
     *
     * @param CsvDetection $data
     *
     * @return CsvDetection
     */
    private function detectHeadersOnFullHeader(array $data): array
    {
        return $this->detectHeaders($data, function ($propertyName, $header) {
            return $header['fullHeader'];
        });
    }

    /**
     * get column indexes on labels.
     *
     * @param CsvDetection $data
     *
     * @return CsvDetection
     */
    private function detectHeadersOnLabels(array $data): array
    {
        return $this->detectHeaders($data, function ($propertyName, $header) {
            return $header['field']->getLabel();
        });
    }

    /**
     * get column indexes on labels with stars.
     *
     * @param CsvDetection $data
     *
     * @return CsvDetection
     */
    private function detectHeadersOnLabelsWithStar(array $data): array
    {
        return $this->detectHeaders($data, function ($propertyName, $header) {
            return $header['field']->getLabel() . ' *';
        });
    }

    /**
     * get column indexes on propertyName.
     *
     * @param CsvDetection $data
     *
     * @return CsvDetection
     */
    private function detectHeadersOnPropertyName(array $data): array
    {
        return $this->detectHeaders($data, function ($propertyName, $header) {
            return $propertyName;
        });
    }

    /**
     * get column indexes if modified after one detected columns.
     *
     * @param CsvDetection $data
     *
     * @return CsvDetection
     */
    private function detectHeadersModifiedAfterOneDetected(array $data): array
    {
        $notFoundIndexes = array_map(function ($key) {
            return (int)substr((string)$key, strlen('key_'));
        }, array_keys($data['firstLine']));
        foreach ($notFoundIndexes as $index) {
            $propertyNameForPreviousIndex = array_search($index - 1, $data['columnIndexes'], true);
            if ($index == 0 || $propertyNameForPreviousIndex !== false) {
                if ($index == 0 || $propertyNameForPreviousIndex == 'datetime_latest') {
                    $keyIndexForPreviousPropertyName = -1;
                } else {
                    $found = array_search($propertyNameForPreviousIndex, $data['originalHeadersKeys'], true);
                    $keyIndexForPreviousPropertyName = $found === false ? -1 : $found;
                }
                $waitedPropertyName = $data['originalHeadersKeys'][$keyIndexForPreviousPropertyName + 1] ?? null;
                if ($waitedPropertyName !== null && array_key_exists($waitedPropertyName, $data['headers'])) {
                    $this->array_splice_from_key($data['firstLine'], 'key_' . $index);
                    $data['columnIndexes'][$waitedPropertyName] = $index;
                    $this->array_splice_from_key($data['headers'], $waitedPropertyName);
                }
            }
        }

        return $data;
    }

    /**
     * getEntryFromCSVLine.
     *
     * @param list<string|null>  $data                          array line from CSV file
     * @param CsvHeaders         $headers                       from getHeaders
     * @param array<string, int> $columnIndexesForPropertyNames from getcolumnIndexesForPropertyNames
     *
     * @return array<string, mixed> entry
     */
    private function getEntryFromCSVLine(array $data, array $headers, array $columnIndexesForPropertyNames, string $formId, bool $keepRemoteFilesAsUrl = false): array
    {
        $entry = [];
        $skipFields = ['datetime_create', 'datetime_latest'];
        foreach ($columnIndexesForPropertyNames as $propertyName => $index) {
            if (!in_array($propertyName, $skipFields)) {
                $field = $headers[$propertyName]['field'];
            } else {
                $field = '';
            }

            if (intval($index) == $index) {
                $value = $this->getValueFromData($data, $index);
                if (!empty($value)) {
                    if (
                        $field instanceof EnumField
                            && !($field instanceof TagsField)
                    ) {
                        $value = $this->extractValueFromEnumFieldData($value, $field);
                    } elseif ($field instanceof MapField) {
                        $value = $this->extractValueFromMapFieldData((string)$value, $field);
                    } elseif ($field instanceof ImageField) {
                        if (!($keepRemoteFilesAsUrl && StringUtilService::isWebAddress(trim($value)))) {
                            $value = $this->extractValueFromImageFieldData($value, $field);
                        }
                    } elseif ($field instanceof FileField) {
                        if (!($keepRemoteFilesAsUrl && StringUtilService::isWebAddress(trim($value)))) {
                            $value = $this->extractValueFromFileFieldData($value, $field);
                        }
                    } elseif ($field instanceof DateField || in_array($propertyName, $skipFields, true)) {
                        $zone = new \DateTimeZone($this->container->get(\YesWiki\Kernel\Service\RuntimeConfig::class)['timezone']);
                        $read = $field instanceof DateField ? CsvDateReader::storedValue((string)$value, $zone) : CsvDateReader::read((string)$value, $zone)?->getTimestamp();
                        if ($read === null) {
                            $this->errormsg[] = _t('BAZ_UNREADABLE_DATE', [
                                'column' => $field instanceof DateField ? ($field->getLabel() ?: $propertyName) : $propertyName,
                                'value' => (string)$value,
                                'formats' => CsvDateReader::EXAMPLES,
                            ]);
                            continue;
                        }
                        $value = $read;
                    }
                    $entry[$propertyName] = $value;
                }
            }
        }
        $entry['form_id'] = $formId;
        $entry['created_at'] = date('Y-m-d H:i:s', $entry['datetime_create'] ?? time());
        $entry['updated_at'] = date('Y-m-d H:i:s', $entry['datetime_latest'] ?? time());
        if ($this->container->get(AclService::class)->isAdmin()) {
            $entry['status'] = 1;
        } else {
            $entry['status'] = $this->container->get(\YesWiki\Kernel\Service\RuntimeConfig::class)['BAZ_ETAT_VALIDATION'];
        }
        foreach ($skipFields as $field) {
            if (isset($entry[$field])) {
                unset($entry[$field]);
            }
        }

        return $entry;
    }

    /**
     * extract value from data.
     *
     * @param list<string|null> $data array line from CSV file
     *
     * @return mixed value
     */
    private function getValueFromData(array $data, int $index)
    {
        $value = $data[$index] ?? null;

        return $value === null ? null : self::decodeTextEntities($value);
    }

    /** Typographic entities such as `&rsquo;` as the UTF-8 characters they name; the ones that spell markup stay as they are. */
    private static function decodeTextEntities(string $value): string
    {
        return (string)preg_replace_callback(
            '/&(?:[a-zA-Z][a-zA-Z0-9]*|#[0-9]+|#[xX][0-9a-fA-F]+);/',
            static function (array $match): string {
                $decoded = html_entity_decode($match[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return in_array($decoded, ['<', '>', '&', '"', "'"], true) ? $match[0] : $decoded;
            },
            $value,
        );
    }

    /**
     * Convert a CSV list of labels or of keys into the comma separated list of keys stored in an entry.
     *
     * @param string $value CSV list read from one cell
     *
     * @return string comma separated keys
     */
    private function extractValueFromEnumFieldData(string $value, EnumField $field): string
    {
        $options = array_map('trim', $field->getOptions());
        $flippedOptions = [];
        foreach ($options as $key => $val) {
            $key = trim((string)$key);
            $val = trim($val);

            if (!isset($flippedOptions[$val])) {
                $flippedOptions[$val] = $key;
            }
        }

        $values = str_getcsv($value, ',', '"', '');

        $indexes = [];
        foreach ($values as $option) {
            $option = trim((string)$option);
            if ($option === '') {
                continue;
            }
            if (isset($flippedOptions[$option])) {
                $indexes[] = $flippedOptions[$option];
            } elseif (isset($options[$option])) {
                $indexes[] = $option;
            } else {
                $this->errormsg[] = _t('BAZ_UNKNOWN_OPTION') . ' : ' . $field->getPropertyName() . ' = ' . $option;
            }
        }

        return implode(',', $indexes);
    }

    /**
     * The latitude/longitude/geometries structure back from the JSON cell the export writes.
     *
     * @return array{latitude: string, longitude: string, geometries: string}|string the raw cell when it cannot be read
     */
    private function extractValueFromMapFieldData(string $value, MapField $field): array|string
    {
        $decoded = json_decode(trim($value), true);
        if (!is_array($decoded)) {
            $this->errormsg[] = _t('BAZ_UNREADABLE_MAP_VALUE') . ' : ' . $field->getPropertyName();

            return $value;
        }

        $geometries = $decoded['geometries'] ?? '';

        return [
            'latitude' => (string)($decoded['latitude'] ?? $decoded['bf_latitude'] ?? ''),
            'longitude' => (string)($decoded['longitude'] ?? $decoded['bf_longitude'] ?? ''),
            'geometries' => is_string($geometries) ? $geometries : (string)json_encode($geometries),
        ];
    }

    /**
     * extractValueFromImageFieldData.
     *
     * @param string $value, CSV saved in value
     *
     * @return string $newValue
     */
    private function extractValueFromImageFieldData(string $value, ImageField $field): string
    {
        $imageorig = trim($value);
        if ($this->isOwnFile($imageorig)) {
            return $imageorig;
        }
        $nomimage = RemoteFile::filenameFor($imageorig);

        $imageExtPreg = $this->container->get(ParameterBagInterface::class)->get('attach_config')['ext_images'];
        if (!preg_match("/({$imageExtPreg})$/i", $nomimage)) {
            $this->errormsg[] = _t('BAZ_BAD_IMAGE_FILE_EXTENSION');

            return $value;
        }

        return $this->uploadFor($imageorig, $nomimage) ?? $this->notFound(_t('BAZ_IMAGE_FILE_NOT_FOUND'), $imageorig);
    }

    /** The name in the upload folder of the file a cell gives, downloaded when it is an address; null when there is none. */
    private function uploadFor(string $given, string $name): ?string
    {
        if (StringUtilService::isWebAddress($given)) {
            $downloaded = sha1($given) . '_' . $name;
            if ($this->downloadSafely($given, AttachedFilePaths::UPLOAD_DIR . $downloaded)) {
                return $downloaded;
            }
        }
        if ($this->storage->exists(AttachedFilePaths::UPLOAD_DIR . $name)) {
            return $name;
        }
        if (StringUtilService::isWebAddress($given) || !$this->storage->exists(AttachedFilePaths::UPLOAD_DIR . $given)) {
            return null;
        }
        $this->storage->move(AttachedFilePaths::UPLOAD_DIR . $given, AttachedFilePaths::UPLOAD_DIR . $name);

        return $name;
    }

    private function notFound(string $message, string $given): string
    {
        $this->errormsg[] = $message . ' : ' . $given;

        return $given;
    }

    /** Whether a cell gives the address of one of this wiki's files, which needs no copy. */
    private function isOwnFile(string $value): bool
    {
        return str_starts_with($value, $this->container->get(UrlFormatter::class)->getBaseUrl()) && preg_match('~api/files/[^/?&]+/download~', $value) === 1;
    }

    /** Downloads a remote file into the upload folder. */
    private function downloadSafely(string $url, string $localPath): bool
    {
        if ($this->storage->exists($localPath)) {
            return true;
        }

        return RemoteFile::download($url, $localPath)
            && $this->container->get(HtmlPurifierService::class)->cleanStoredFile($localPath);
    }

    /**
     * extractValueFromFileFieldData.
     *
     * @param string $value, CSV saved in value
     *
     * @return string $newValue
     */
    private function extractValueFromFileFieldData(string $value, FileField $field): string
    {
        $fileUrl = trim($value);
        if ($this->isOwnFile($fileUrl)) {
            return $fileUrl;
        }
        $file = RemoteFile::filenameFor($fileUrl);

        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $authorizedExtensions = array_keys($this->container->get(ParameterBagInterface::class)->get('authorized-extensions'));
        if ($extension === '' || !in_array($extension, $authorizedExtensions, true)) {
            $this->errormsg[] = _t('BAZ_NOT_AUTHORIZED_FILE');

            return $value;
        }

        return $this->uploadFor($fileUrl, $file) ?? $this->notFound(_t('BAZ_FILE_NOT_FOUND'), $fileUrl);
    }

    /**
     * convert CSV raw to string to display in <pre>.
     *
     * @param list<list<mixed>>|null $data
     *
     * @return string $csvToDisplay
     */
    public function arrayToCSVToDisplay(?array $data): ?string
    {
        $csv = $this->arrayToCSV($data);

        $csvToDisplay = str_replace('<', htmlentities('<'), $csv);
        $csvToDisplay = str_replace('>', htmlentities('>'), $csvToDisplay);

        return $csvToDisplay;
    }

    /**
     * @param mixed $pFormID a form id, or the shape getTheID() returns
     */
    public function buildExportFilename($pFormID): string
    {
        $vFilename = 'export-fiche-';

        if (is_array($pFormID)) {
            $vFilename .= $pFormID['key'];
        } else {
            $vFilename .= $pFormID;
        }

        $vFilename .= '.csv';

        return $vFilename;
    }

    /**
     * send CSV file or archive.
     *
     * @params $pFormIDs : forms ids
     * @params <array> $pParams for search. ex : [ "query" => ..., "keywords" => ..., "field" => ..., "order" => ... ]
     *
     * @param mixed                $pFormIDs forms ids
     * @param array<string, mixed> $pParams  for search. ex : [ "query" => ..., "keywords" => ..., "field" => ..., "order" => ... ]
     */
    public function sendCsvOrZip($pFormIDs, array $pParams, string $zipFileName = 'yeswiki-csv-exports.zip'): void
    {
        $vBazarListService = $this->container->get(BazarListService::class);

        $vFormIDs = $vBazarListService->getIDs($pFormIDs);

        $csvFiles = [];

        foreach ($vFormIDs['locals'] as $vFormID) {
            $vFilename = $this->buildExportFilename($vFormID);

            $csvFiles[$vFilename] = self::UTF8_BOM . $this->arrayToCSV(
                $this->getCSVfromFormId(['locals' => [$vFormID], 'externals' => []], $pParams),
            );
        }

        $fileCount = count($csvFiles);

        if ($fileCount === 0) {
            exit('Error: No file data was provided.');
        }

        if ($fileCount === 1) {
            $fileName = key($csvFiles);
            $csvContent = reset($csvFiles);

            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $fileName . '"');
            header('Content-Length: ' . strlen($csvContent));
            header('Connection: close');

            echo $csvContent;
            exit;
        }

        if (!class_exists('ZipArchive')) {
            exit('Error: The ZipArchive PHP extension is not installed or enabled.');
        }

        $archive = $this->storage->withTemporaryFile('zip', function (string $tempZipFile) use ($csvFiles): string {
            $zip = new \ZipArchive();
            if ($zip->open($tempZipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                exit('Error: Cannot create ZIP archive.');
            }
            foreach ($csvFiles as $filename => $csvString) {
                $zip->addFromString($filename, $csvString);
            }
            $zip->close();

            return $this->storage->readForeign($tempZipFile);
        });

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zipFileName . '"');
        header('Content-Length: ' . strlen($archive));
        header('Connection: close');

        echo $archive;
        exit;
    }
}
