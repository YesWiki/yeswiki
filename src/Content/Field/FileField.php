<?php

namespace YesWiki\Content\Field;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Content\Api\FileApiController;
use YesWiki\Content\Attribute\Field;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\EntryDateService;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FileManager;
use YesWiki\Files\Service\AttachedFilePaths;
use YesWiki\Files\Service\FileBrowser;
use YesWiki\Files\Service\Storage;
use YesWiki\Identity\Service\Guard;
use YesWiki\Identity\Service\InputFilter;
use YesWiki\Identity\Service\RequestGuard;
use YesWiki\Kernel\Service\AssetRegistry;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\HtmlPurifierService;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\SignedTokens;
use YesWiki\Kernel\Service\StringUtilService;
use YesWiki\Kernel\Service\UrlFormatter;

#[Field(['fichier'])]
class FileField extends BazarField
{
    use ContributesNoSearchableText;

    /** @var string */
    protected $readLabel;
    protected const FIELD_MAX_SIZE = 14;
    protected const FIELD_READ_LABEL = 6;
    protected const FIELD_AUTHORIZED_EXTS_LABEL = 7;

    public const FILE_PRESENT = 'present';
    public const FILE_MISSING = 'missing';
    public const FILE_REMOTE = 'remote';

    /** @var int the largest upload this field accepts, in bytes */
    protected $maxSize;
    /** @var array<int, string> the extensions this field accepts, each with its leading dot */
    protected $authorizedExts;

    /** Check if a value is a URL. */
    protected function isUrl(?string $value): bool
    {
        if (empty($value)) {
            return false;
        }

        return StringUtilService::isWebAddress($value);
    }

    /**
     * @param array<int|string, mixed> $values
     */
    public function __construct(array $values, ContainerInterface $services)
    {
        parent::__construct($values, $services);

        $this->propertyName = $this->type . $this->name;
        $this->readLabel = empty(trim($values[self::FIELD_READ_LABEL])) ? _t('BAZ_FILEFIELD_FILE') : $values[self::FIELD_READ_LABEL];
        $exts = $values[self::FIELD_AUTHORIZED_EXTS_LABEL] ?? '';
        $exts = is_string($exts) && !empty(trim($exts))
            ? explode(',', trim($exts))
            : [];
        $exts = array_map('trim', $exts);
        $this->authorizedExts = array_filter($exts, function (string $ext): bool {
            return preg_match('/^\.[a-z0-9]{1,4}+$/', $ext) === 1;
        });
        $maxFieldSize = $values[self::FIELD_MAX_SIZE]
            ? FileManager::parseSize($values[self::FIELD_MAX_SIZE])
            : 0;

        $maxUploadSize = $this->getService(ParameterBagInterface::class)->get('max-upload-size');
        $this->maxSize = min(array_filter([
            $maxFieldSize,
            is_int($maxUploadSize) ? $maxUploadSize : 0,
        ]) ?: [0]);
    }

    protected function renderInput($entry)
    {
        $value = $this->getValue($entry);
        $deletedFile = false;
        $isUrl = $this->isUrl($value);
        $this->getService(AssetRegistry::class)->addJsFile('javascripts/inputs/file-field.js');

        if (!empty($value) && !$isUrl) {
            if (!empty($entry) && isset($_GET['delete_file']) && $_GET['delete_file'] === $value) {
                if (!$this->deletionLinkIsSigned()) {
                    $alertMessage = $this->unsignedDeletionAlert();
                } elseif ($this->isAllowedToDeleteFile($entry, $value)) {
                    if (substr($value, 0, strlen($this->defineFilePrefix($entry))) == $this->defineFilePrefix($entry)) {
                        $rawFileName = $this->getService(InputFilter::class)->filterInput(INPUT_GET, 'delete_file', FILTER_SANITIZE_FULL_SPECIAL_CHARS, false, 'string');
                        if (!empty($rawFileName)) {
                            $this->getService(FileBrowser::class)->moveToTrash($rawFileName);
                        }
                    } else {
                        $deletedFile = true;
                        $this->updateEntryAfterFileDelete($entry);
                    }
                } else {
                    $alertMessage = '<div class="alert alert-info">' . _t('BAZ_DROIT_INSUFFISANT') . '</div>' . "\n";
                }
            }
        }

        if ($isUrl && !empty($entry) && $this->getRequest()->query->get('delete_file') === $value) {
            if (!$this->deletionLinkIsSigned()) {
                $alertMessage = $this->unsignedDeletionAlert();
            } elseif ($this->isAllowedToDeleteFile($entry, (string)$value)) {
                $this->updateEntryAfterFileDelete($entry);

                return $this->render('@core/inputs/file.twig', ['maxSize' => $this->maxSize, 'isUrl' => false]);
            }
        }

        if ($isUrl) {
            return ($alertMessage ?? '') . $this->render('@core/inputs/file.twig', [
                'value' => $value,
                'maxSize' => $this->maxSize,
                'isUrl' => true,
                'shortFileName' => $this->fileNameInUrl((string)$value),
                'fileUrl' => $value,
                'deleteUrl' => empty($entry['tag']) ? '' : $this->signedDeletionUrl($this->getService(UrlFormatter::class)->href('edit', $entry['tag'], ['delete_file' => $value], false)),
                'isAllowedToDeleteFile' => !empty($entry['tag']) && $this->isAllowedToDeleteFile($entry, (string)$value),
            ]);
        }

        return ($alertMessage ?? '') . $this->render(
            '@core/inputs/file.twig',
            empty($value) || !$this->storage()->exists($this->getBasePath() . $value) || $deletedFile
            ? [
                'maxSize' => $this->maxSize,
                'isUrl' => false,
            ]
            : [
                'value' => $value,
                'maxSize' => $this->maxSize,
                'isUrl' => false,
                'shortFileName' => $this->getShortFileName($value),
                'fileUrl' => $this->getBasePath() . $value,
                'deleteUrl' => empty($entry) ? '' : $this->signedDeletionUrl($this->getService(UrlFormatter::class)->href('edit', $entry['tag'], ['delete_file' => $value], false)),
                'isAllowedToDeleteFile' => empty($entry) ? false : $this->isAllowedToDeleteFile($entry, $value),
            ]
        );
    }

    /** Inputs also carry the page and token that let a visitor upload from this form. */
    protected function render($templatePath, $data = [])
    {
        if (str_starts_with((string)$templatePath, '@core/inputs/')) {
            $pageTag = $this->getService(PageContext::class)->getTag();
            $data += [
                'uploadPageTag' => $pageTag,
                'uploadToken' => $this->suggesting ? '' : $this->getService(SignedTokens::class)->sign(FileApiController::uploadTokenId($pageTag)),
            ];
        }

        return parent::render($templatePath, $data);
    }

    /** Whether the edit link asking to delete a file carries the session's token. */
    protected function deletionLinkIsSigned(): bool
    {
        return $this->getService(RequestGuard::class)->linkIsSigned($this->getRequest());
    }

    /** The given file deletion link with the session's token added. */
    protected function signedDeletionUrl(string $url): string
    {
        return $this->getService(RequestGuard::class)->sign($url);
    }

    /** The alert shown instead of deleting a file when the link lacks the session's token. */
    protected function unsignedDeletionAlert(): string
    {
        return '<div class="alert alert-danger">' . _t('CSRF_TOKEN_FAIL_ERROR') . '</div>' . "\n";
    }

    public function requiresTagBeforeFormatting()
    {
        return true;
    }

    public function formatValuesBeforeSave($entry)
    {
        $value = $this->getValue($entry);

        $urlPropertyName = $this->propertyName . '_url';
        $urlValue = $entry[$urlPropertyName] ?? null;
        if (!empty($urlValue) && $this->isUrl($urlValue)) {
            return [
                $this->propertyName => $urlValue,
                'fields-to-remove' => [$urlPropertyName],
            ];
        }

        if ($this->isUrl($value) && empty($_FILES[$this->propertyName]['name'])) {
            return [$this->propertyName => $value];
        }

        $params = $this->getService(ParameterBagInterface::class);
        if (!empty($_FILES[$this->propertyName]['name']) && !empty($entry['tag'])) {
            $rawFileName = filter_var($_FILES[$this->propertyName]['name'], FILTER_UNSAFE_RAW);
            $rawFileName = in_array($rawFileName, [false, null], true) ? '' : htmlspecialchars(strip_tags($rawFileName));
            $sanitizedFilename = $this->sanitizeFilename($rawFileName);
            $fileName = "{$this->getPropertyName()}_$sanitizedFilename";
            $filePath = $this->getFullFileName($fileName, $entry['tag'], true);

            $pathinfo = pathinfo($filePath);

            $extension = strtolower($pathinfo['extension'] ?? '');
            $extension = preg_replace('/_$/', '', $extension);
            if ($extension != '' && in_array($extension, array_keys($params->get('authorized-extensions'))) && !FileManager::hasExecutableExtension($rawFileName)) {
                if (!$this->storage()->exists($filePath)) {
                    if ($_FILES[$this->propertyName]['size'] > $this->maxSize) {
                        throw new \Exception(_t('BAZ_FILEFIELD_TOO_LARGE_FILE', ['fileMaxSize' => $this->maxSize]));
                    }
                    $this->storeUploadedFile($filePath);
                } else {
                    echo _t('BAZ_FILE_ALREADY_EXISTING') . '<br />';
                }
            } else {
                echo _t('BAZ_NOT_AUTHORIZED_FILE') . '<br />';

                return [$this->propertyName => ''];
            }

            return [$this->propertyName => basename($filePath)];
        } elseif (!empty($value)) {
            return [$this->propertyName => $this->storage()->exists($this->getBasePath() . $value) ? $value : ''];
        }

        return [$this->propertyName => ''];
    }

    protected function renderStatic($entry)
    {
        $value = $this->getValue($entry);

        if ($this->isUrl($value)) {
            return $this->render('@core/fields/file.twig', [
                'value' => $value,
                'fileUrl' => $value,
                'shortFileName' => $this->fileNameInUrl($value),
                'isUrl' => true,
            ]);
        }

        $basePath = $this->getBasePath();
        if (!empty($value) && $this->storage()->exists($basePath . $value)) {
            $shortFileName = $this->getShortFileName($value);

            return $this->render('@core/fields/file.twig', [
                'value' => $value,
                'fileUrl' => ($shortFileName == $value)
                    ? $this->storage()->url($basePath . $value)
                    : $this->getService(UrlFormatter::class)->href('download', ($entry['tag'] ?? '') . '_' . $this->getPropertyName(), ['file' => $value], false),
                'shortFileName' => $shortFileName,
                'isUrl' => false,
            ]);
        }

        return '';
    }

    /** The name of a file of this wiki, the trailing path segment of any other address, or the address itself. */
    private function fileNameInUrl(string $url): string
    {
        if (preg_match('#api/files/([^/?&]+)/download#', $url, $file) === 1) {
            $tag = rawurldecode($file[1]);
            $own = str_starts_with($url, $this->getService(UrlFormatter::class)->getBaseUrl());

            return (string)(($own ? $this->getService(FileManager::class)->getOne($tag)['original_filename'] ?? null : null) ?: $tag);
        }
        $path = parse_url($url, PHP_URL_PATH);

        return (is_string($path) ? basename($path) : '') ?: $url;
    }

    /**
     * check if user is allowed to delete file.
     *
     * @param array<string, mixed> $entry
     */
    protected function isAllowedToDeleteFile(array $entry, string $fileName): bool
    {
        return !$this->getService(HibernationService::class)->isWikiHibernated()
            && $this->getService(Guard::class)->isAllowed('supp_fiche', $entry['owner'] ?? '');
    }

    /**
     * define file prefix.
     *
     * @param array<string, mixed> $entry
     *
     * @return string $prefixFileName
     */
    protected function defineFilePrefix(array $entry)
    {
        return $entry['tag'] . '_' . $this->getPropertyName() . '_';
    }

    /**
     * method to get the filename from the value.
     *
     * @return string $shortFileName
     */
    protected function getShortFileName(string $longFileName): string
    {
        $fullFileName = "{$this->getBasePath()}$longFileName";
        $fileNameInfos = $this->storage()->exists($fullFileName) ? $this->paths()->decodeLongFilename($fullFileName) : [];

        $shortFileName = (empty($fileNameInfos['name']))
            ? $longFileName
            : (
                (preg_match("/^{$this->getPropertyName()}_(.*)$/m", "{$fileNameInfos['name']}.{$fileNameInfos['ext']}", $match)
                && !empty($match[1]))
                ? $match[1]
                : "{$fileNameInfos['name']}.{$fileNameInfos['ext']}"
            );

        return $shortFileName;
    }

    public function getReadLabel(): string
    {
        return $this->readLabel;
    }

    /**
     * @return array<int, string>
     */
    public function getAuthorizedExts(): array
    {
        return $this->authorizedExts;
    }

    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        return array_merge(
            parent::jsonSerialize(),
            [
                'readLabel' => $this->getReadLabel(),
                'authorizedExts' => $this->getAuthorizedExts(),
            ],
        );
    }

    protected function getFullFileName(string $fileName, string $tag, bool $newName = false): string
    {
        $previousTag = $this->getService(PageContext::class)->getTag();
        $previousPage = $this->getService(PageContext::class)->getPage();

        $this->getService(PageContext::class)->setTag($tag);
        $this->getService(PageContext::class)->setPage([
            'tag' => $tag,
            'body' => [PageBody::CONTENT => '{##}'],
            'time' => date('YmdHis'),
            'owner' => '',
            'user' => '',
        ]);
        $fullFileName = $this->paths()->fullFilename($fileName, $newName);

        $this->getService(PageContext::class)->setTag($previousTag);
        $this->getService(PageContext::class)->setPage($previousPage);

        return $fullFileName;
    }

    /**
     * sanitize filename.
     *
     * @return string $sanitizedFilename
     */
    protected function sanitizeFilename(string $filename): string
    {
        return $this->getService(FileManager::class)->sanitizeFilename($filename);
    }

    /**
     * Tell where the value stored on an entry points: a remote URL, a file the wiki holds, or nothing at all.
     *
     * Storage answers whether a file is there, not whether the process may read it, so there is no unreadable case to report -- a file the backend will not give up reads as missing.
     *
     * @param array<string, mixed> $entry
     */
    public function locateFile(array $entry, ?string $value): string
    {
        if (empty($value)) {
            return self::FILE_MISSING;
        }
        if ($this->isUrl($value)) {
            return self::FILE_REMOTE;
        }

        return $this->storage()->exists($this->getBasePath() . $value)
            ? self::FILE_PRESENT
            : self::FILE_MISSING;
    }

    /** Stores an upload, sanitizing svg and html. */
    protected function storeUploadedFile(string $filePath): void
    {
        $source = $_FILES[$this->propertyName]['tmp_name'] ?? '';
        if (!$this->isUploadedFile($source)) {
            throw new \Exception(_t('ERROR_NO_FILE_UPLOADED'));
        }
        $this->storage()->writeFrom($filePath, $source);
        if (!$this->getService(HtmlPurifierService::class)->cleanStoredFile($filePath)) {
            throw new \Exception(_t('ERROR_UNSAFE_FILE'));
        }
    }

    protected function isUploadedFile(string $source): bool
    {
        return is_uploaded_file($source);
    }

    protected function getBasePath(): string
    {
        $basePath = $this->paths()->uploadPath();

        return $basePath . (substr($basePath, -1) != '/' ? '/' : '');
    }

    private function paths(): AttachedFilePaths
    {
        return $this->getService(AttachedFilePaths::class);
    }

    protected function storage(): Storage
    {
        return $this->getService(Storage::class);
    }

    /**
     * @param array<string, mixed>|null $entry
     */
    protected function updateEntryAfterFileDelete($entry): void
    {
        if (empty($entry['tag'])) {
            return;
        }

        $entryManager = $this->services->get(EntryManager::class);

        $entryFromDb = $entryManager->getOne($entry['tag']);
        if (!empty($entryFromDb)) {
            $previousGet = $_GET;
            $_GET = ['wiki' => $previousGet['wiki']];
            $previousPost = $_POST;
            $_POST = [];
            $previousRequest = $_REQUEST;
            $_REQUEST = [];

            unset($entryFromDb[$this->propertyName]);

            if (isset($entryFromDb['bf_date_fin_evenement_data']) && is_string($entryFromDb['bf_date_fin_evenement_data'])) {
                unset($entryFromDb['bf_date_fin_evenement_data']);
            }

            $entryFromDb['updated_at'] = date('Y-m-d H:i:s', time());
            $newEntry = $entryManager->update($entryFromDb['tag'], $entryFromDb, false, true);

            $_GET = $previousGet;
            $_POST = $previousPost;
            $_REQUEST = $previousRequest;

            if (!empty($newEntry['tag'])
                && is_string($newEntry['tag'])
                && isset($newEntry['bf_date_fin_evenement'])) {
                $this->getService(EntryDateService::class)->followId($newEntry['tag']);
            }
        }
    }

    public function acceptsSuggestions(): bool
    {
        return true;
    }
}
