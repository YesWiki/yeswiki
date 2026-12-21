<?php

namespace YesWiki\Bazar\Service;

use YesWiki\Bazar\Field\FileField;
use YesWiki\Bazar\Field\LinkField;
use YesWiki\Core\Service\HtmlPurifierService;

/**
 * Makes forms and entries received from another wiki as safe to display as the ones saved here.
 */
class ExternalContentCleaner
{
    private const SCALAR_KEYS = ['bf_titre', 'owner', 'statut_fiche', 'date_creation_fiche', 'date_maj_fiche', 'date_debut_validite_fiche', 'date_fin_validite_fiche'];
    private const TAG_PATTERN = '/^[^\s"\'<>&?#\/\\\\]+$/u';
    private const FILE_NAME_PATTERN = '/^(?!\.)[\p{L}\p{N}._+@~-]+$/u';

    protected $htmlPurifierService;

    public function __construct(HtmlPurifierService $htmlPurifierService)
    {
        $this->htmlPurifierService = $htmlPurifierService;
    }

    /** The JSON document with every string purified, or '' when it holds neither a list nor an object. */
    public function cleanJson(string $json): string
    {
        $data = json_decode($json, true);

        return is_array($data) ? json_encode($this->clean($data)) : '';
    }

    /** The value with the HTML of every string it holds purified, array keys included. */
    public function clean($value)
    {
        if (is_string($value)) {
            return $this->cleanString($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $cleaned = [];
        foreach ($value as $key => $item) {
            $cleaned[is_string($key) ? $this->cleanString($key) : $key] = $this->clean($item);
        }

        return $cleaned;
    }

    /** The entry with its addresses, file names and system values checked, or null when its tag is not usable. */
    public function cleanEntry(array $entry, array $fields): ?array
    {
        $tag = $entry['id_fiche'] ?? null;
        if (!is_string($tag) || !preg_match(self::TAG_PATTERN, $tag)) {
            return null;
        }
        foreach (self::SCALAR_KEYS as $key) {
            if (isset($entry[$key]) && !is_scalar($entry[$key])) {
                $entry[$key] = '';
            }
        }
        $entry['bf_titre'] = (string)($entry['bf_titre'] ?? '');
        $fileNames = ['imagebf_image', 'fichierbf_fichier'];
        foreach ($fields as $field) {
            $name = $field->getPropertyName();
            if ($field instanceof FileField) {
                $fileNames[] = $name;
            } elseif ($field instanceof LinkField && isset($entry[$name])) {
                $entry[$name] = is_string($entry[$name]) ? LinkField::cleanUrl($entry[$name]) : null;
            }
        }
        foreach (array_unique($fileNames) as $name) {
            if (isset($entry[$name])) {
                $entry[$name] = $this->cleanFileName($entry[$name]);
            }
        }

        return $entry;
    }

    private function cleanFileName($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        if (preg_match('/^https?:\/\//i', $value)) {
            return (string)LinkField::cleanUrl($value);
        }

        return preg_match(self::FILE_NAME_PATTERN, $value) ? $value : '';
    }

    /** Purifies text that could hold a tag, leaving no "" inside the tags for the wiki formatter to cut them at. */
    private function cleanString(string $value): string
    {
        if (!preg_match('/<[a-zA-Z\/!?]/', $value)) {
            return $value;
        }

        return preg_replace_callback(
            '/<[^>]*>/',
            fn ($tag) => str_replace('""', "''", $tag[0]),
            $this->htmlPurifierService->cleanHTML($value)
        );
    }
}
