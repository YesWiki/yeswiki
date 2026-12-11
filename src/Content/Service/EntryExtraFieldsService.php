<?php

namespace YesWiki\Content\Service;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use YesWiki\Content\Entity\ContributesEntryFields;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Service\TripleStore;

/** Gets more data about an entry, limited to what the current user may see. */
class EntryExtraFieldsService
{
    /** The names this service answers for a template or an API response. */
    public const EXTRA_FIELDS = ['comments', 'comments_count', 'reactions', 'reactions_count', 'triples', 'linked_data'];

    protected ContainerInterface $container;
    protected string $entryId = '';

    /**
     * @var iterable<ContributesEntryFields> tagged `yeswiki.entry_fields`
     */
    private iterable $contributors;

    /**
     * @param iterable<ContributesEntryFields> $contributors
     */
    public function __construct(ContainerInterface $container, #[AutowireIterator('yeswiki.entry_fields')] iterable $contributors = [])
    {
        $this->container = $container;
        $this->contributors = $contributors;
    }

    public function setEntryId(string $entryId): void
    {
        $this->entryId = $entryId;
    }

    /** The extra field $prop of the entry, null when nothing answers it or the entry may not be read. */
    public function get(string $prop): mixed
    {
        if (!$this->mayRead($this->entryId)) {
            return null;
        }
        $methodName = 'get' . $this->snakeToPascal($prop);
        if (in_array($prop, self::EXTRA_FIELDS, true) && method_exists($this, $methodName)) {
            return $this->$methodName();
        }

        foreach ($this->contributors as $contributor) {
            if (in_array($prop, $contributor->contributedFieldNames(), true)) {
                return $contributor->contributedField($prop, $this->entryId);
            }
        }

        return null;
    }

    private function mayRead(string $tag): bool
    {
        return trim($tag) !== '' && $this->container->get(AclService::class)->hasAccess('read', $tag);
    }

    private function snakeToPascal(string $string): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $string)));
    }

    /**
     * The triples of the entry; a user who is not an admin only gets the ones recorded in their name.
     *
     * @return list<array<string, mixed>>
     */
    public function getTriples(): array
    {
        $triples = $this->container->get(TripleStore::class)->getMatching($this->entryId, null, null, '=');
        if ($this->container->get(AclService::class)->isAdmin()) {
            return $triples;
        }
        $userName = $this->container->get(AuthenticationService::class)->getLoggedUser()['name'] ?? '';

        return array_values(array_filter($triples, static function (array $triple) use ($userName): bool {
            $value = json_decode((string)($triple['value'] ?? ''), true);

            return $userName !== '' && is_array($value) && ($value['user'] ?? null) === $userName;
        }));
    }

    /**
     * The readable entries this entry links to, by field then by tag.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function getLinkedData(): array
    {
        $fields = [];
        $entryManager = $this->container->get(EntryManager::class);
        $formManager = $this->container->get(FormManager::class);

        $entry = $entryManager->getOne($this->entryId);
        if (empty($entry)) {
            return [];
        }
        $entryFields = $formManager->findTypeOfFields($entry['form_id'], ['SelectEntryField', 'CheckboxEntryField']);
        foreach ($entryFields as $field) {
            $prop = $field->getPropertyName();
            $fields[$prop] = [];
            if (!empty($entry[$prop])) {
                foreach (explode(',', $entry[$prop]) as $val) {
                    $linked = $this->mayRead($val) ? $entryManager->getOne($val) : null;
                    if (!empty($linked)) {
                        $fields[$prop][$val] = $linked;
                    }
                }
            }
        }

        return $fields;
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $linkedData
     */
    public function appendHtmlData(array $linkedData): string
    {
        $sep = '_-_';
        $htmlData = '';
        foreach ($linkedData as $fieldName => $entries) {
            foreach ($entries as $entry) {
                $htmlData .= str_replace(
                    'data-',
                    'data-' . $fieldName . $sep . $entry['tag'] . $sep,
                    $entry['html_data']
                ) . ' ';
            }
        }

        return $htmlData;
    }
}
