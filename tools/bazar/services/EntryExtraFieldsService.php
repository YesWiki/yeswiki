<?php

namespace YesWiki\Bazar\Service;

use YesWiki\Core\Controller\AuthController;
use YesWiki\Core\Service\AclService;
use YesWiki\Core\Service\CommentService;
use YesWiki\Core\Service\ReactionManager;
use YesWiki\Core\Service\TripleStore;
use YesWiki\Wiki;

/**
 * Gets more data about an entry, limited to what the current user may see.
 */
class EntryExtraFieldsService
{
    public const EXTRA_FIELDS = ['comments', 'comments_count', 'reactions', 'reactions_count', 'triples', 'linked_data'];

    protected $wiki;
    protected $entryId;

    public function __construct(Wiki $wiki)
    {
        $this->wiki = $wiki;
    }

    public function setEntryId($entryId)
    {
        $this->entryId = $entryId;
    }

    /** The extra field $prop of the entry, null when it is unknown or the entry may not be read. */
    public function get($prop)
    {
        if (!in_array($prop, self::EXTRA_FIELDS, true) || !$this->mayRead((string)$this->entryId)) {
            return null;
        }
        $methodName = 'get' . $this->snakeToPascal($prop);
        if (method_exists($this, $methodName)) {
            return $this->$methodName();
        }

        return null;
    }

    private function snakeToPascal(string $string): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $string)));
    }

    /** The entry's reactions; who voted is told to admins only, everyone else gets the counts and their own votes. */
    public function getReactions()
    {
        $manager = $this->wiki->services->get(ReactionManager::class);
        $reactions = $manager->getReactions($this->entryId, [], '', true);
        if ($this->wiki->UserIsAdmin()) {
            return $reactions;
        }
        $readable = array_intersect_key($reactions, $manager->getActionParameters($this->entryId));

        return array_map(
            fn ($reaction) => array_merge($reaction, ['reactions' => $this->ownOnly($reaction['reactions'] ?? [])]),
            $readable
        );
    }

    /** The reactions as { field: { reaction: { label, image, count } } }. */
    public function getReactionsCount()
    {
        $reactions = $this->getReactions();
        $result = [];
        foreach ($reactions as $field => $data) {
            $fieldResult = [];
            foreach ($data['parameters']['labels'] ?? [] as $reactionId => $label) {
                $fieldResult[$reactionId] = ['label' => $label, 'image' => null, 'count' => 0];
            }
            foreach ($data['parameters']['images'] ?? [] as $reactionId => $image) {
                $fieldResult[$reactionId]['image'] = $image;
            }
            foreach ($data['nb_reactions'] ?? [] as $reactionId => $count) {
                $fieldResult[$reactionId]['count'] = $count;
            }
            $result[$field] = $fieldResult;
        }

        return $result;
    }

    public function getComments()
    {
        return $this->wiki->services->get(CommentService::class)->loadCommentsRecursive($this->entryId);
    }

    public function getCommentsCount()
    {
        return $this->wiki->services->get(CommentService::class)->getCommentsCount($this->entryId);
    }

    /** The triples of the entry; a user who is not an admin only gets the ones recorded in their name. */
    public function getTriples()
    {
        $triples = $this->wiki->services->get(TripleStore::class)->getMatching($this->entryId, null, null, '=');
        if ($this->wiki->UserIsAdmin()) {
            return $triples;
        }

        return array_values(array_filter(
            $triples,
            fn ($triple) => $this->ownOnly([json_decode($triple['value'] ?? '', true)]) !== []
        ));
    }

    /** The readable entries this entry links to, by field then by tag. */
    public function getLinkedData(): array
    {
        $fields = [];
        $entryManager = $this->wiki->services->get(EntryManager::class);
        $formManager = $this->wiki->services->get(FormManager::class);

        $entry = $entryManager->getOne($this->entryId);
        if (empty($entry)) {
            return [];
        }
        $entryFields = $formManager->findTypeOfFields($entry['id_typeannonce'], ['SelectEntryField', 'CheckboxEntryField']);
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

    private function mayRead(string $tag): bool
    {
        return trim($tag) !== '' && $this->wiki->services->get(AclService::class)->hasAccess('read', $tag);
    }

    /** The records whose `user` is the logged-in one. */
    private function ownOnly(array $records): array
    {
        $userName = $this->wiki->services->get(AuthController::class)->getLoggedUser()['name'] ?? '';

        return array_values(array_filter(
            $records,
            fn ($record) => $userName !== '' && is_array($record) && ($record['user'] ?? null) === $userName
        ));
    }

    public function appendHtmlData(array $linkedData): string
    {
        $sep = '_-_';
        $htmlData = '';
        foreach ($linkedData as $fieldName => $entries) {
            foreach ($entries as $entry) {
                $htmlData .= str_replace(
                    'data-',
                    'data-' . $fieldName . $sep . $entry['id_fiche'] . $sep,
                    $entry['html_data']
                ) . ' ';
            }
        }

        return $htmlData;
    }
}
