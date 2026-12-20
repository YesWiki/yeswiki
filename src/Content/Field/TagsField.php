<?php

namespace YesWiki\Content\Field;

use Psr\Container\ContainerInterface;
use YesWiki\Content\Attribute\Field;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Search\Service\TagsManager;

#[Field(['tags'])]
class TagsField extends EnumField
{
    public function __construct(array $values, ContainerInterface $services)
    {
        parent::__construct($values, $services);

        if (!empty($this->linkedObjectName)) {
            $this->name = $this->linkedObjectName;
        }
        $this->maxChars = $this->maxChars ?? 255;
        $this->propertyName = $this->name;
    }

    public function getValueStructure()
    {
        return [$this->propertyName => ['_mode_' => 'multiple', '_type_' => 'string']];
    }

    /**
     * Keywords reach this field in two shapes: a comma-separated string on a bazar entry, whose tags field is an ordinary form field the webmaster named, and a list on a page, where they are `body.keywords` (ticket 09).
     *
     * @param array<string, mixed>|null $entry
     *
     * @return string|null
     */
    protected function getValue($entry)
    {
        $value = parent::getValue($entry);

        return is_array($value) ? implode(',', array_filter($value, 'is_string')) : $value;
    }

    protected function renderInput($entry)
    {
        $value = $this->getValue($entry);

        if (!isset($value)) {
            if ($this->getRequest()->query->has((string)$this->propertyName)) {
                $value = stripslashes((string)$this->getRequest()->query->get((string)$this->propertyName));
            } else {
                $value = stripslashes($this->default);
            }
        }

        return $this->render('@core/inputs/tags.twig', [
            'value' => $value,

            'tagsSearchUrl' => $this->getService(UrlFormatter::class)->href('', 'api/tags'),
        ]);
    }

    /** The cleaned value is all this writes; `SearchIndexer` indexes the keywords from the body. */
    public function formatValuesBeforeSave($entry)
    {
        $value = $this->getValue($entry);

        return [$this->propertyName => $value === null ? null : implode(',', self::cleanTags($value))];
    }

    /**
     * Non-empty, trimmed tags of a comma-separated value, with any markup removed.
     *
     * @return list<string>
     */
    public static function cleanTags(string $value): array
    {
        return array_values(array_filter(
            array_map(fn ($tag) => trim(str_replace(['<', '>', '"'], '', strip_tags($tag))), explode(',', $value)),
            fn ($tag) => $tag !== ''
        ));
    }

    protected function renderStatic($entry)
    {
        $value = $this->getValue($entry);

        $tags = explode(',', (string)$value);

        if (!empty($tags[0])) {
            sort($tags);
            $tags = array_map(fn ($tag) => [
                'label' => $tag,
                'url' => $this->getService(UrlFormatter::class)->href('', 'search', ['tags' => trim($tag)], false),
            ], $tags);

            return $this->render('@core/fields/tags.twig', [
                'tags' => $tags,
            ]);
        }

        return '';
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

    private function loadOptionsFromTags(): void
    {
        $keywords = array_column($this->getService(TagsManager::class)->getAll(), 'value');
        $this->options = array_combine($keywords, array_map(fn ($keyword) => htmlspecialchars((string)$keyword, ENT_NOQUOTES, 'UTF-8', false), $keywords));
    }

    /** The chosen options, whatever their order. */
    public function holdsTheSame(mixed $one, mixed $other): bool
    {
        $sorted = static function (mixed $value): mixed {
            if (!is_string($value)) {
                return $value;
            }
            $chosen = array_map('trim', explode(',', $value));
            sort($chosen);

            return implode(',', $chosen);
        };

        return parent::holdsTheSame($sorted($one), $sorted($other));
    }
}
