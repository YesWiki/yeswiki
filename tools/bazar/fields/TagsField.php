<?php

namespace YesWiki\Bazar\Field;

use Psr\Container\ContainerInterface;
use YesWiki\Core\Service\TripleStore;
use YesWiki\Tags\Service\TagsManager;

/**
 * @Field({"tags"})
 */
class TagsField extends EnumField
{
    public function __construct(array $values, ContainerInterface $services)
    {
        parent::__construct($values, $services);
        $this->name = $this->linkedObjectName;
        $this->maxChars = $this->maxChars ?? 255;
        $this->propertyName = $this->name;
    }

    public function requireIDFiche()
    {
        return true;
    }

    public function getValueStructure()
    {
        return [$this->propertyName => ['_mode_' => 'multiple', '_type_' => 'string']];
    }

    protected function renderInput($entry)
    {
        $tagsManager = $this->getService(TagsManager::class);

        $value = $this->getValue($entry);

        $storedTags = $tagsManager->getAll();
        $allTags = array_map(
            fn ($tag) => self::escapeTag(_convert($tag['value'], 'ISO-8859-15')),
            is_array($storedTags) ? $storedTags : []
        );
        sort($allTags);
        $allTags = json_encode(array_values($allTags), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

        $script = '$(function(){
            var tagsexistants = ' . $allTags . ';
            var pagetag = $(\'.bazar-form .yeswiki-input-pagetag[name="' . $this->getName() . '"]\');
            pagetag.tagsinput({
                typeahead: {
                    afterSelect: function(val) { pagetag.tagsinput(\'input\').val(""); },
                    source: tagsexistants,
                    autoSelect: false,
                },
                confirmKeys: [13, 186, 188]
            });
        });';

        $GLOBALS['wiki']->AddJavascript($script);

        if (!isset($value)) {
            if ($this->getRequest()->query->has($this->propertyName)) {
                $value = stripslashes($this->getRequest()->query->get($this->propertyName));
            } else {
                $value = stripslashes($this->default);
            }
        }

        $GLOBALS['wiki']->AddJavascriptFile('tools/tags/libs/vendor/bootstrap-tagsinput.min.js');

        return $this->render('@bazar/inputs/tags.twig', [
            'value' => $value,
            'allTags' => $allTags,
        ]);
    }

    public function formatValuesBeforeSave($entry)
    {
        $tripleStore = $this->getService(TripleStore::class);

        $value = $this->getValue($entry);

        if (!isset($GLOBALS['delete_tags']) && !empty($entry['id_fiche'])) {
            $tripleStore->delete($entry['id_fiche'], 'http://outils-reseaux.org/_vocabulary/tag', null, '', '');
            $GLOBALS['delete_tags'] = true;
        }

        $tags = self::cleanTags(is_string($value) ? $value : '');
        foreach ($tags as $tag) {
            $tripleStore->create($entry['id_fiche'], 'http://outils-reseaux.org/_vocabulary/tag', _convert($tag, YW_CHARSET, true), '', '');
        }

        return [$this->propertyName => implode(',', $tags)];
    }

    protected function renderStatic($entry)
    {
        $value = $this->getValue($entry);

        $tags = explode(',', $value);

        if (count($tags) > 0 && !empty($tags[0])) {
            sort($tags);
            $tags = array_map(function ($tag) {
                return '<a class="tag-label label label-info" rel="nofollow" href="' . htmlspecialchars($GLOBALS['wiki']->href('listpages', $GLOBALS['wiki']->config['root_page'], 'tags=' . urlencode(trim($tag))), ENT_QUOTES) . '" title="' . _t('TAGS_SEE_ALL_PAGES_WITH_THIS_TAGS') . '">' . self::escapeTag(trim($tag)) . '</a>';
            }, $tags);

            return $this->render('@bazar/fields/tags.twig', [
                'value' => join(' ', $tags) ?? '',
            ]);
        }

        return '';
    }

    /** Non-empty, trimmed tags of a comma-separated value, with any markup removed. */
    public static function cleanTags(string $value): array
    {
        return array_values(array_filter(
            array_map(fn ($tag) => trim(str_replace(['<', '>', '"'], '', strip_tags($tag))), explode(',', $value)),
            fn ($tag) => $tag !== ''
        ));
    }

    /** A tag as HTML text; tags saved from pages are already entity-encoded, so entities are not encoded twice. */
    public static function escapeTag(string $tag): string
    {
        return htmlspecialchars($tag, ENT_QUOTES, YW_CHARSET, false);
    }

    public function getName()
    {
        return $this->name;
    }

    public function getOptions()
    {
        if (empty($this->options)) {
            $this->loadOptionsFromTags();
        }

        return parent::getOptions();
    }

    private function loadOptionsFromTags()
    {
        $tripleStore = $this->getService(TripleStore::class);

        $rawOptions = $tripleStore->getMatching(null, 'http://outils-reseaux.org/_vocabulary/tag');
        $this->options = array_map(function ($rawOption) {
            return $rawOption['value'];
        }, $rawOptions);
        $this->options = array_combine($this->options, $this->options);
    }
}
