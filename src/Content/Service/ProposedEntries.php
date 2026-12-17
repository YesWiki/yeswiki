<?php

namespace YesWiki\Content\Service;

use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Exception\EntryValidationException;
use YesWiki\Content\Field\BazarField;
use YesWiki\Content\Field\EnumField;
use YesWiki\Content\Field\FileField;
use YesWiki\Content\Field\RadioEntryField;
use YesWiki\Content\Field\SelectEntryField;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Entity\Event;
use YesWiki\Kernel\Service\EventDispatcher;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\Journal;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Search\Service\SearchManager;

/** Entries that wait for a decision before they exist: triples on the parent entry, or on the form when there is none. */
class ProposedEntries implements EventSubscriberInterface
{
    public const PROPERTY = 'https://yeswiki.net/vocabulary/proposed-entry';

    /** The proposals somebody decided, kept without their values. */
    public const CLOSED_PROPERTY = 'https://yeswiki.net/vocabulary/closed-proposal';

    /** The form property naming the field that points to the parent entry. */
    public const PARENT_FIELD_PROPERTY = 'propose_parent_field';

    public function __construct(
        private readonly TripleStore $triples,
        private readonly FormManager $forms,
        private readonly PageManager $pages,
        private readonly EntryManager $entries,
        private readonly EntryCreation $creation,
        private readonly EntryLimit $limit,
        private readonly FormPropertiesService $properties,
        private readonly ConditionsChecker $conditions,
        private readonly Suggestions $suggestions,
        private readonly SuggestedFiles $files,
        private readonly SearchManager $search,
        private readonly AclService $acls,
        private readonly AuthenticationService $authentication,
        private readonly HibernationService $hibernation,
        private readonly EventDispatcher $events,
        private readonly Journal $journal,
        private readonly ClockInterface $clock,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return ['user.deleted' => 'onUserDeleted'];
    }

    /** What the files of a form's proposals wait for, in place of a Content's tag. */
    public static function fileHolder(string $formId): string
    {
        return SuggestedFiles::FORM_PREFIX . $formId;
    }

    /** @return list<array{id: string, by: string, created: int, updated: int, version: int, form: string, parent: string, title: string, data: array<string, mixed>, on: string, resource: string, reminded?: int}> every pending proposal whose form exists, oldest first; `resource` is the Content whose writers decide */
    public function pending(): array
    {
        $found = [];
        foreach ($this->triples->getMatching(null, self::PROPERTY) as $triple) {
            $proposal = $this->decode((string)$triple['resource'], (string)$triple['value']);
            if ($proposal !== null) {
                $found[] = $proposal;
            }
        }
        usort($found, static fn (array $a, array $b): int => $a['created'] <=> $b['created']);

        return $found;
    }

    /** @return array{id: string, by: string, created: int, updated: int, version: int, form: string, parent: string, title: string, data: array<string, mixed>, on: string, resource: string, reminded?: int}|null */
    public function find(string $id): ?array
    {
        foreach ($this->pending() as $proposal) {
            if ($proposal['id'] === $id) {
                return $proposal;
            }
        }

        return null;
    }

    /** @return list<array{id: string, by: string, created: int, updated: int, version: int, form: string, parent: string, title: string, data: array<string, mixed>, on: string, resource: string, reminded?: int}> the current person's own */
    public function mine(): array
    {
        $me = $this->me();

        return $me === '' ? [] : array_values(array_filter($this->pending(), static fn (array $one): bool => $one['by'] === $me));
    }

    /** @return list<array{id: string, by: string, created: int, updated: int, version: int, form: string, parent: string, title: string, data: array<string, mixed>, on: string, resource: string, reminded?: int}> those the current person may decide */
    public function toDecide(): array
    {
        return $this->me() === '' ? [] : array_values(array_filter($this->pending(), $this->mayDecide(...)));
    }

    /** @param array{resource: string} $proposal */
    public function mayDecide(array $proposal): bool
    {
        return $this->me() !== '' && $this->acls->hasAccess('write', $proposal['resource']);
    }

    /** @return list<array{id: string, by: string, form: string, title: string, created: int, updated: int, decided: int, decided_by: string, entry: string, corrected: bool, message: string}> the current person's decided proposals, newest decision first */
    public function myClosed(): array
    {
        $me = $this->me();
        $found = [];
        foreach ($me === '' ? [] : $this->triples->getMatching(null, self::CLOSED_PROPERTY) as $triple) {
            $closed = self::decodeClosed((string)$triple['value']);
            if ($closed !== null && $closed['by'] === $me) {
                $found[] = $closed;
            }
        }
        usort($found, static fn (array $a, array $b): int => $b['decided'] <=> $a['decided']);

        return $found;
    }

    /** @return array{id: string, by: string, form: string, title: string, created: int, updated: int, decided: int, decided_by: string, entry: string, corrected: bool, message: string}|null */
    public function closed(string $id): ?array
    {
        foreach ($this->triples->getMatching(null, self::CLOSED_PROPERTY) as $triple) {
            $closed = self::decodeClosed((string)$triple['value']);
            if ($closed !== null && $closed['id'] === $id) {
                return $closed;
            }
        }

        return null;
    }

    /**
     * The fields that can point to the parent entry: those holding a single entry of this wiki.
     *
     * @param array<string, mixed> $form
     *
     * @return array<string, EnumField> by the key they store under
     */
    public static function parentFields(array $form): array
    {
        $found = [];
        foreach ($form['prepared'] ?? [] as $field) {
            if (($field instanceof SelectEntryField || $field instanceof RadioEntryField) && filter_var($field->getLinkedObjectName(), FILTER_VALIDATE_URL) === false) {
                $found[(string)$field->getPropertyName()] = $field;
            }
        }

        return $found;
    }

    /**
     * Stores a proposal of the current person, new or in place of their pending one.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $posted
     * @param string|null          $id     the pending proposal it changes
     *
     * @return string the tag of the Content whose writers decide
     */
    public function save(array $form, array $posted, ?string $id = null): string
    {
        $this->refuseWhileHibernated();
        $formId = (string)$form['id'];

        return $this->suggestions->locked(self::fileHolder($formId), function () use ($form, $formId, $posted, $id): string {
            $earlier = $id === null ? null : $this->find($id);
            if ($id !== null && ($earlier === null || $earlier['by'] !== $this->me() || $earlier['form'] !== $formId)) {
                throw new EntryValidationException(_t('PROPOSAL_GONE'));
            }
            if ($earlier === null && !$this->creation->mayPropose($form)) {
                throw new EntryValidationException(_t('ENTRY_CREATION_REFUSED'));
            }
            if ($earlier === null) {
                $this->refuseOverTheLimits($form, $this->me());
            }

            $data = $this->proposedValues($form, $posted, $earlier['data'] ?? []);
            $title = $this->titleOf($form, $data);
            $parent = $this->parentIn($form, $data);
            $resource = $parent === '' ? (string)$form['tag'] : $parent;
            $now = $this->clock->now()->getTimestamp();
            $proposal = [
                'id' => $earlier['id'] ?? bin2hex(random_bytes(8)),
                'by' => $this->me(),
                'created' => $earlier['created'] ?? $now,
                'updated' => $now,
                'version' => ($earlier['version'] ?? 0) + 1,
                'form' => $formId,
                'parent' => $parent,
                'title' => $title,
                'data' => $data,
            ] + (isset($earlier['reminded']) ? ['reminded' => $earlier['reminded']] : []);
            if ($earlier !== null) {
                $this->drop($earlier);
            }
            $this->triples->create($resource, self::PROPERTY, self::encode($proposal), '', '');
            if ($earlier !== null) {
                $this->files->delete(array_values(array_diff($this->filesOf($earlier), $this->filesOf($proposal))));
            }
            $this->journal->audit($earlier === null ? 'proposal.created' : 'proposal.updated', $resource, ['proposal' => $proposal['id'], 'form' => $formId]);
            if ($earlier === null) {
                $this->announce('entry.proposed', $resource, $proposal);
            }

            return $resource;
        });
    }

    /** Takes back a proposal of the current person; false when it no longer waits. */
    public function withdraw(string $id): bool
    {
        $this->refuseWhileHibernated();
        $known = $this->find($id);

        return $known !== null && $this->suggestions->locked(self::fileHolder($known['form']), function () use ($id): bool {
            $proposal = $this->find($id);
            if ($proposal === null || $proposal['by'] !== $this->me()) {
                return false;
            }
            $this->drop($proposal);
            $this->files->delete($this->filesOf($proposal));
            $this->journal->audit('proposal.withdrawn', $proposal['resource'], ['proposal' => $id, 'form' => $proposal['form']]);

            return true;
        });
    }

    /** @return SuggestionReview::REFUSED|SuggestionReview::GONE|SuggestionReview::CHANGED */
    public function refuse(string $id, int $version, string $message): string
    {
        return $this->decide($id, $version, function (array $proposal) use ($message): string {
            $this->close($proposal, '', false, $message);
            $this->files->delete($this->filesOf($proposal));

            return SuggestionReview::REFUSED;
        });
    }

    /**
     * Creates the entry in the name of whoever proposed it, with the values as the reviewer left them.
     *
     * @param int                  $version the version of the proposal the reviewer read
     * @param array<string, mixed> $posted
     *
     * @return SuggestionReview::ACCEPTED|SuggestionReview::GONE|SuggestionReview::CHANGED
     */
    public function accept(string $id, int $version, array $posted, string $message): string
    {
        return $this->decide($id, $version, function (array $proposal) use ($posted, $message): string {
            $form = $this->forms->getOne($proposal['form']);
            if (empty($form) || !EntryCreation::acceptsProposals($form)) {
                throw new EntryValidationException(_t('PROPOSAL_FORM_CLOSED'));
            }
            $this->refuseOverTheLimits($form, $proposal['by']);
            $data = $this->reviewedValues($form, $proposal['data'], $posted);
            $this->parentIn($form, $data);
            $corrected = $this->differs($form, $proposal['data'], $data);
            $sent = $this->filesOf($proposal);
            $published = $this->filesOf(['data' => $data] + $proposal);
            $this->entries->createProposed($form, $data, $posted, $proposal['by'], $corrected, function (string $tag) use ($proposal, $corrected, $message, $sent, $published): void {
                $this->close($proposal, $tag, $corrected, $message);
                $this->files->open($published, $tag);
                $this->files->delete(array_values(array_diff($sent, $published)));
            });

            return SuggestionReview::ACCEPTED;
        });
    }

    /**
     * The fields the current person may not edit, whose proposed value is published as it was sent.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $data
     *
     * @return list<string> their labels
     */
    public function lockedLabels(array $form, array $data): array
    {
        $labels = [];
        foreach ($this->fieldsOf($form) as $name => $field) {
            if (!$field->isEmpty($data[$name] ?? null) && !$field->canEdit([])) {
                $labels[] = trim(strip_tags((string)$field->getLabel())) ?: $name;
            }
        }

        return $labels;
    }

    /** Records that a reminder was sent about a proposal, if it still waits. */
    public function markReminded(string $id): void
    {
        $known = $this->find($id);
        if ($known === null) {
            return;
        }
        $this->suggestions->locked(self::fileHolder($known['form']), function () use ($id): void {
            $proposal = $this->find($id);
            if ($proposal !== null) {
                $this->triples->update($proposal['on'], self::PROPERTY, self::encode($proposal), self::encode(['reminded' => $this->clock->now()->getTimestamp()] + $proposal), '', '');
            }
        });
    }

    /**
     * Whether the current person sees a file that waits with a proposal: they sent it, or decide on a proposal that shows it in a field they may read.
     *
     * @param array{on: string, by: string, at: int} $waiting
     */
    public function maySeeFile(string $file, array $waiting): bool
    {
        $me = $this->me();
        if ($me !== '' && $me === $waiting['by']) {
            return true;
        }
        foreach ($this->toDecide() as $proposal) {
            if ($proposal['by'] !== $waiting['by'] || self::fileHolder($proposal['form']) !== $waiting['on']) {
                continue;
            }
            foreach ($this->fieldsOf($this->forms->getOne($proposal['form']) ?? []) as $name => $field) {
                if ($field->canRead(['tag' => $proposal['resource']]) && in_array($file, SuggestedFiles::mentioned([$proposal['data'][$name] ?? null]), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Deletes what is left behind: old decisions, proposals of erased forms, and files no pending proposal shows. Proposals and files stay while the trash holds a form or a Content with proposals. */
    public function purge(): void
    {
        $limit = $this->clock->now()->getTimestamp() - Suggestions::CLOSED_KEPT_DAYS * 86400;
        foreach ($this->triples->getMatching(null, self::CLOSED_PROPERTY) as $triple) {
            if ((self::decodeClosed((string)$triple['value'])['decided'] ?? 0) < $limit) {
                $this->triples->delete($triple['resource'], self::CLOSED_PROPERTY, $triple['value'], '', '');
            }
        }

        foreach ($this->triples->getMatching(null, PageManager::TRASH_PROPERTY) as $trashed) {
            if (str_contains((string)$trashed['value'], self::PROPERTY) || (json_decode((string)$trashed['value'], true)['type'] ?? null) === PageType::FORM) {
                return;
            }
        }
        foreach ($this->triples->getMatching(null, self::PROPERTY) as $triple) {
            $stored = json_decode((string)$triple['value'], true);
            if (!is_array($stored) || empty($this->forms->getOne((string)($stored['form'] ?? '')))) {
                $this->triples->delete($triple['resource'], self::PROPERTY, $triple['value'], '', '');
            }
        }
        foreach ($this->files->all() as $file => $waiting) {
            if (!SuggestedFiles::isForAForm($waiting) || !$this->files->isOld($waiting)) {
                continue;
            }
            $this->suggestions->locked($waiting['on'], function () use ($file, $waiting): void {
                foreach ($this->pending() as $proposal) {
                    if (self::fileHolder($proposal['form']) === $waiting['on'] && in_array($file, $this->filesOf($proposal), true)) {
                        return;
                    }
                }
                $this->files->delete([$file]);
            });
        }
    }

    /** Deletes the proposals, pending or decided, of an account that is gone. */
    public function onUserDeleted(Event $event): void
    {
        $name = $event->getData()['name'] ?? '';
        if (!is_string($name) || $name === '') {
            return;
        }
        foreach ([self::PROPERTY, self::CLOSED_PROPERTY] as $property) {
            foreach ($this->triples->getMatching(null, $property) as $triple) {
                $stored = json_decode((string)$triple['value'], true);
                if (is_array($stored) && ($stored['by'] ?? null) === $name) {
                    $this->triples->delete($triple['resource'], $property, $triple['value'], '', '');
                }
            }
        }
    }

    /**
     * Runs a decision on a proposal that still waits, while nobody else changes the form's proposals.
     *
     * @template T of string
     *
     * @param callable(array{id: string, by: string, created: int, updated: int, version: int, form: string, parent: string, title: string, data: array<string, mixed>, on: string, resource: string, reminded?: int}): T $work
     *
     * @return T|SuggestionReview::GONE|SuggestionReview::CHANGED
     */
    private function decide(string $id, int $version, callable $work): string
    {
        $this->refuseWhileHibernated();
        $known = $this->find($id);
        if ($known === null) {
            return SuggestionReview::GONE;
        }

        return $this->suggestions->locked(self::fileHolder($known['form']), function () use ($id, $version, $work): string {
            $proposal = $this->find($id);
            if ($proposal === null) {
                return SuggestionReview::GONE;
            }
            if (!$this->mayDecide($proposal)) {
                throw new \RuntimeException(_t('PROPOSAL_NOT_ALLOWED'));
            }

            return $proposal['version'] !== $version ? SuggestionReview::CHANGED : $work($proposal);
        });
    }

    /** @param array{id: string, by: string, created: int, updated: int, version: int, form: string, parent: string, title: string, data: array<string, mixed>, on: string, resource: string} $proposal */
    private function close(array $proposal, string $entry, bool $corrected, string $message): void
    {
        $closed = [
            'id' => $proposal['id'],
            'by' => $proposal['by'],
            'form' => $proposal['form'],
            'title' => $proposal['title'],
            'created' => $proposal['created'],
            'updated' => $proposal['updated'],
            'decided' => $this->clock->now()->getTimestamp(),
            'decided_by' => $this->me(),
            'entry' => $entry,
            'corrected' => $corrected,
            'message' => $message,
        ];
        $this->triples->create($proposal['resource'], self::CLOSED_PROPERTY, json_encode($closed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), '', '');
        $this->drop($proposal);
        $decision = ['decided_by' => $closed['decided_by']] + ($entry === '' ? [] : ['entry' => $entry]);
        $this->journal->audit($entry === '' ? 'proposal.refused' : 'proposal.accepted', $proposal['resource'], ['proposal' => $proposal['id'], 'form' => $proposal['form']] + $decision);
        $this->announce($entry === '' ? 'entry.proposal-refused' : 'entry.proposal-accepted', $proposal['resource'], $proposal, $decision);
    }

    /** @param array{id: string, on: string} $proposal */
    private function drop(array $proposal): void
    {
        foreach ($this->triples->getMatching($proposal['on'], self::PROPERTY, null, '=') as $triple) {
            if ((json_decode((string)$triple['value'], true)['id'] ?? null) === $proposal['id']) {
                $this->triples->delete($triple['resource'], self::PROPERTY, $triple['value'], '', '');
            }
        }
    }

    /**
     * The posted values of the fields the current person fills, formatted as an entry stores them.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $posted
     * @param array<string, mixed> $earlier
     *
     * @return array<string, mixed>
     */
    private function proposedValues(array $form, array $posted, array $earlier): array
    {
        $data = [];
        $fields = array_filter($this->fieldsOf($form), static fn (BazarField $field): bool => $field->canEdit([]));
        foreach ($fields as $name => $field) {
            if ($field instanceof FileField && !empty($_FILES[$name]['name'])) {
                throw new EntryValidationException(_t('UPLOAD_NOT_IN_SUGGESTION'));
            }
            if (!SuggestedFields::isPosted($field, $posted)) {
                if ($field instanceof FileField && isset($earlier[$name])) {
                    $data[$name] = $earlier[$name];
                }
                continue;
            }
            $data = self::withFormatted($data, $field, $posted);
        }
        array_walk_recursive($data, static function (mixed $value): void {
            if (is_string($value) && stripos($value, 'data:image/') !== false) {
                throw new EntryValidationException(_t('UPLOAD_NOT_IN_SUGGESTION'));
            }
        });

        $data = $this->conditions->clearHiddenValues($form, $data);
        $missing = array_intersect_key($this->entries->missingValues($form, $data), $fields);
        if ($missing !== []) {
            throw new EntryValidationException(_t('BAZ_CHAMPS_REQUIS') . ' : ' . implode(', ', $missing));
        }

        return $data;
    }

    /**
     * The proposed values with what the reviewer changed or added; a field they may not edit keeps what was sent.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $data
     * @param array<string, mixed> $posted
     *
     * @return array<string, mixed>
     */
    private function reviewedValues(array $form, array $data, array $posted): array
    {
        foreach ($this->fieldsOf($form) as $name => $field) {
            if ($field->canEdit([]) && SuggestedFields::isPosted($field, $posted)) {
                $data = self::withFormatted($data, $field, $posted);
            } elseif (!array_key_exists($name, $data) && !$field->isEmpty($field->getDefault())) {
                $data[$name] = $field->getDefault();
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $posted
     *
     * @return array<string, mixed> $data with what this field stores
     */
    private static function withFormatted(array $data, BazarField $field, array $posted): array
    {
        $formatted = $field->formatValuesBeforeSave(array_diff_key($posted, ['tag' => true]));
        foreach ($formatted['fields-to-remove'] ?? [] as $gone) {
            unset($data[$gone]);
        }

        return array_merge($data, array_diff_key($formatted, ['fields-to-remove' => true, 'sendmail' => true]));
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function differs(array $form, array $before, array $after): bool
    {
        foreach ($this->fieldsOf($form) as $name => $field) {
            if (!$field->holdsTheSame($before[$name] ?? null, $after[$name] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $form
     *
     * @return array<string, BazarField> the fields whose value can wait, by the key they store under
     */
    private function fieldsOf(array $form): array
    {
        $found = [];
        foreach ($form['prepared'] ?? [] as $field) {
            if ($field instanceof BazarField && !empty($field->getPropertyName()) && $field->acceptsProposals()) {
                $found[(string)$field->getPropertyName()] = $field;
            }
        }

        return $found;
    }

    /**
     * The parent entry these values name, checked, or '' when they name none.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $data
     */
    private function parentIn(array $form, array $data): string
    {
        $fields = self::parentFields($form);
        $chosen = (string)($form[self::PARENT_FIELD_PROPERTY] ?? '');
        $name = isset($fields[$chosen]) ? $chosen : (string)array_key_first($fields);
        $parent = $name === '' ? '' : trim((string)($data[$name] ?? ''));
        if ($parent === '') {
            return '';
        }
        $linked = $this->forms->getOne($fields[$name]->getLinkedObjectName());
        $entry = $this->pages->typeOf($parent) === PageType::ENTRY && $this->acls->hasAccess('read', $parent) ? $this->entries->getOne($parent) : null;
        if (empty($linked) || empty($entry) || (string)($entry['form_id'] ?? '') !== (string)$linked['id']) {
            throw new EntryValidationException(_t('PROPOSAL_PARENT_REFUSED', ['field' => trim(strip_tags((string)$fields[$name]->getLabel())) ?: $name]));
        }

        return (string)$entry['tag'];
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $data
     */
    private function titleOf(array $form, array $data): string
    {
        $request = $_REQUEST;
        $_REQUEST = [];
        try {
            $title = trim($this->properties->computeTitle($form, ['form_id' => (string)$form['id']] + $data));
        } finally {
            $_REQUEST = $request;
        }
        if ($title === '') {
            throw new EntryValidationException(_t('BAZ_FICHE_NON_SAUVEE_PAS_DE_TITRE'));
        }

        return $title;
    }

    /** @param array<string, mixed> $form */
    private function refuseOverTheLimits(array $form, string $author): void
    {
        $refusal = $this->limit->refusal($form);
        if ($refusal !== null) {
            throw new EntryValidationException(htmlspecialchars($refusal));
        }
        if (($form['only_one_entry'] ?? '') === 'Y' && $this->search->search(['formsIds' => [(string)$form['id']], 'user' => $author]) !== []) {
            throw new EntryValidationException(_t('PROPOSAL_ONLY_ONE_ENTRY', ['name' => htmlspecialchars($author)]));
        }
    }

    /**
     * @param array{by: string, form: string, data: array<string, mixed>} $proposal
     *
     * @return list<string> the waiting files a proposal shows
     */
    private function filesOf(array $proposal): array
    {
        return $this->files->in(self::fileHolder($proposal['form']), $proposal['by'], array_map(static fn (mixed $value): array => ['from' => null, 'to' => $value], $proposal['data']));
    }

    /**
     * @param array{id: string, by: string, form: string, parent: string, title: string} $proposal
     * @param array<string, string>                                                      $decision
     */
    private function announce(string $event, string $resource, array $proposal, array $decision = []): void
    {
        $this->events->yesWikiDispatch($event, [
            'id' => $resource,
            'data' => ['tag' => $resource, 'proposal' => $proposal['id'], 'by' => $proposal['by'], 'form_id' => $proposal['form'], 'parent' => $proposal['parent'], 'title' => $proposal['title']] + $decision,
        ]);
    }

    private function refuseWhileHibernated(): void
    {
        if ($this->hibernation->isWikiHibernated()) {
            throw new \RuntimeException(_t('WIKI_IN_HIBERNATION'));
        }
    }

    private function me(): string
    {
        return (string)($this->authentication->getLoggedUser()['name'] ?? '');
    }

    /** @param array<string, mixed> $proposal */
    private static function encode(array $proposal): string
    {
        unset($proposal['on'], $proposal['resource']);
        ksort($proposal);

        return json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array{id: string, by: string, created: int, updated: int, version: int, form: string, parent: string, title: string, data: array<string, mixed>, on: string, resource: string, reminded?: int}|null null when the value is broken or its form is not there */
    private function decode(string $on, string $value): ?array
    {
        $stored = json_decode($value, true);
        if (!is_array($stored) || !is_string($stored['id'] ?? null) || !is_string($stored['by'] ?? null) || !is_array($stored['data'] ?? null)) {
            return null;
        }
        $form = $this->forms->getOne((string)($stored['form'] ?? ''));
        if (empty($form)) {
            return null;
        }
        $parent = (string)($stored['parent'] ?? '');

        return [
            'id' => $stored['id'],
            'by' => $stored['by'],
            'created' => (int)($stored['created'] ?? 0),
            'updated' => (int)($stored['updated'] ?? 0),
            'version' => (int)($stored['version'] ?? 1),
            'form' => (string)$stored['form'],
            'parent' => $parent,
            'title' => (string)($stored['title'] ?? ''),
            'data' => $stored['data'],
            'on' => $on,
            'resource' => $parent === '' ? (string)$form['tag'] : $on,
        ] + (isset($stored['reminded']) ? ['reminded' => (int)$stored['reminded']] : []);
    }

    /** @return array{id: string, by: string, form: string, title: string, created: int, updated: int, decided: int, decided_by: string, entry: string, corrected: bool, message: string}|null */
    private static function decodeClosed(string $value): ?array
    {
        $stored = json_decode($value, true);
        if (!is_array($stored) || !is_string($stored['id'] ?? null) || !is_string($stored['by'] ?? null)) {
            return null;
        }

        return [
            'id' => $stored['id'],
            'by' => $stored['by'],
            'form' => (string)($stored['form'] ?? ''),
            'title' => (string)($stored['title'] ?? ''),
            'created' => (int)($stored['created'] ?? 0),
            'updated' => (int)($stored['updated'] ?? 0),
            'decided' => (int)($stored['decided'] ?? 0),
            'decided_by' => (string)($stored['decided_by'] ?? ''),
            'entry' => (string)($stored['entry'] ?? ''),
            'corrected' => (bool)($stored['corrected'] ?? false),
            'message' => (string)($stored['message'] ?? ''),
        ];
    }
}
