<?php

namespace YesWiki\Content\Service;

use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Entity\Event;
use YesWiki\Kernel\Service\EventDispatcher;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\Journal;
use YesWiki\Kernel\Service\Lock\Locks;
use YesWiki\Kernel\Service\TripleStore;

/** Changes to a Content that wait for somebody who may write it: one per person and per Content, holding only the fields that changed. */
class Suggestions implements EventSubscriberInterface
{
    public const PROPERTY = 'https://yeswiki.net/vocabulary/suggestion';

    /** The suggestions somebody decided, kept without their texts. */
    public const CLOSED_PROPERTY = 'https://yeswiki.net/vocabulary/closed-suggestion';

    public const CLOSED_KEPT_DAYS = 90;

    private const TYPES = [PageType::PAGE, PageType::ENTRY];

    private const LOCK_TRIES = 30;

    private const LOCK_WAIT = 100000;

    public function __construct(
        private readonly TripleStore $triples,
        private readonly PageManager $pages,
        private readonly AclService $acls,
        private readonly AuthenticationService $authentication,
        private readonly HibernationService $hibernation,
        private readonly EventDispatcher $events,
        private readonly Journal $journal,
        private readonly ClockInterface $clock,
        private readonly Locks $locks,
        private readonly SuggestedFields $fields,
        private readonly SuggestedFiles $files,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return ['user.deleted' => 'onUserDeleted'];
    }

    /** Whether Content of this type can receive suggestions. */
    public static function supports(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    /** Whether the current person is offered to suggest a change to this Content. */
    public function offeredOn(string $tag): bool
    {
        return self::supports((string)$this->pages->typeOf($tag)) && $this->acls->maySuggest($tag);
    }

    /** Whether the current person accepts or refuses what is suggested on this Content: they have an account and may write it. */
    public function mayDecide(string $tag): bool
    {
        return self::supports((string)$this->pages->typeOf($tag)) && $this->me() !== '' && $this->acls->hasAccess('write', $tag);
    }

    /**
     * Runs $work while nobody else changes or decides the suggestions of this Content, on what is stored now.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function locked(string $tag, callable $work): mixed
    {
        $lock = 'suggestions-' . sha1($tag);
        for ($try = 1; !$this->locks->tryAcquire($lock); $try++) {
            if ($try >= self::LOCK_TRIES) {
                throw new \RuntimeException(_t('SUGGESTION_BUSY'));
            }
            usleep(self::LOCK_WAIT);
        }
        try {
            $this->triples->forget($tag, '');

            return $work();
        } finally {
            $this->locks->release($lock);
        }
    }

    /** @return list<array{id: string, by: string, created: int, updated: int, base: int, version: int, fields: array<string, array{from: mixed, to: mixed}>, reminded?: int}> the pending suggestions on a Content, oldest first; whoever calls decides who may see them */
    public function of(string $tag): array
    {
        $found = [];
        foreach ($this->triples->getAll($tag, self::PROPERTY, '', '') as $triple) {
            $suggestion = self::decode((string)$triple['value']);
            if ($suggestion !== null) {
                $found[] = $suggestion;
            }
        }
        usort($found, static fn (array $a, array $b): int => $a['created'] <=> $b['created']);

        return $found;
    }

    /** @return array{id: string, by: string, created: int, updated: int, base: int, version: int, fields: array<string, array{from: mixed, to: mixed}>, reminded?: int}|null the current person's own pending suggestion */
    public function mine(string $tag): ?array
    {
        $me = $this->me();
        foreach ($me === '' ? [] : $this->of($tag) as $suggestion) {
            if ($suggestion['by'] === $me) {
                return $suggestion;
            }
        }

        return null;
    }

    /** @return list<array{tag: string, suggestion: array{id: string, by: string, created: int, updated: int, base: int, version: int, fields: array<string, array{from: mixed, to: mixed}>, reminded?: int}}> every pending suggestion outside the trash, oldest first */
    public function pending(): array
    {
        $found = [];
        foreach ($this->triples->getMatching(null, self::PROPERTY) as $triple) {
            $suggestion = self::decode((string)$triple['value']);
            if ($suggestion !== null) {
                $found[] = ['tag' => (string)$triple['resource'], 'suggestion' => $suggestion];
            }
        }
        usort($found, static fn (array $a, array $b): int => $a['suggestion']['created'] <=> $b['suggestion']['created']);

        return $found;
    }

    /** @return list<array{tag: string, suggestion: array{id: string, by: string, created: int, updated: int, base: int, version: int, fields: array<string, array{from: mixed, to: mixed}>, reminded?: int}}> the pending suggestions the current person may decide */
    public function toDecide(): array
    {
        return $this->me() === '' ? [] : array_values(array_filter($this->pending(), fn (array $one): bool => $this->mayDecide($one['tag']) && $this->fields->concern($one['tag'], $one['suggestion']['fields'])));
    }

    /** How many suggestions on this Content wait for the current person. */
    public function countToDecideOn(string $tag): int
    {
        return $this->mayDecide($tag)
            ? count(array_filter($this->of($tag), fn (array $one): bool => $this->fields->concern($tag, $one['fields'])))
            : 0;
    }

    /** @return list<array{tag: string, suggestion: array{id: string, by: string, created: int, updated: int, decided: int, decided_by: string, kept: list<string>, dropped: list<string>, corrected: bool, message: string}}> the current person's decided suggestions, newest decision first */
    public function myClosed(): array
    {
        $me = $this->me();
        $found = [];
        foreach ($me === '' ? [] : $this->triples->getMatching(null, self::CLOSED_PROPERTY) as $triple) {
            $closed = self::decodeClosed((string)$triple['value']);
            if ($closed !== null && $closed['by'] === $me) {
                $found[] = ['tag' => (string)$triple['resource'], 'suggestion' => $closed];
            }
        }
        usort($found, static fn (array $a, array $b): int => $b['suggestion']['decided'] <=> $a['suggestion']['decided']);

        return $found;
    }

    /** Records that the owner was reminded of a suggestion, if it still waits. */
    public function markReminded(string $tag, string $id): void
    {
        $this->locked($tag, function () use ($tag, $id): void {
            foreach ($this->of($tag) as $suggestion) {
                if ($suggestion['id'] === $id) {
                    $this->triples->update($tag, self::PROPERTY, self::encode($suggestion), self::encode(['reminded' => $this->clock->now()->getTimestamp()] + $suggestion), '', '');
                }
            }
        });
    }

    /**
     * A body as it reads once the suggested values are in it.
     *
     * @param array<string, mixed>                              $body
     * @param array<string, array{from: mixed, to: mixed}>|null $fields
     *
     * @return array<string, mixed>
     */
    public static function applied(array $body, ?array $fields): array
    {
        foreach ($fields ?? [] as $name => $change) {
            if ($change['to'] === null) {
                unset($body[$name]);
            } else {
                $body[$name] = $change['to'];
            }
        }

        return $body;
    }

    /**
     * Stores the current person's suggestion in place of their earlier one; false when it changes nothing.
     *
     * @param array<string, mixed> $opened    the body their editor opened on
     * @param array<string, mixed> $suggested the body they sent
     * @param int                  $base      the revision $opened comes from
     */
    public function save(string $tag, array $opened, array $suggested, int $base): bool
    {
        if ($this->hibernation->isWikiHibernated()) {
            throw new \Exception(_t('WIKI_IN_HIBERNATION'));
        }
        if (!$this->offeredOn($tag) && !$this->mayDecide($tag)) {
            throw new \Exception(_t('SUGGESTION_NOT_ALLOWED'));
        }

        return $this->locked($tag, fn (): bool => $this->store($tag, $opened, $suggested, $base));
    }

    /**
     * @param array<string, mixed> $opened
     * @param array<string, mixed> $suggested
     */
    private function store(string $tag, array $opened, array $suggested, int $base): bool
    {
        $earlier = $this->mine($tag);
        $fields = [];
        foreach (array_keys($opened + $suggested) as $name) {
            $from = $opened[$name] ?? null;
            $to = $suggested[$name] ?? null;
            if (!PageBody::equals(['value' => $from], ['value' => $to])) {
                $fields[(string)$name] = ['from' => isset($earlier['fields'][$name]) ? $earlier['fields'][$name]['from'] : $from, 'to' => $to];
            }
        }
        if ($fields === []) {
            return false;
        }

        $now = $this->clock->now()->getTimestamp();
        $suggestion = [
            'id' => $earlier['id'] ?? bin2hex(random_bytes(8)),
            'by' => $this->me(),
            'created' => $earlier['created'] ?? $now,
            'updated' => $now,
            'base' => $earlier['base'] ?? $base,
            'version' => ($earlier['version'] ?? 0) + 1,
            'fields' => $fields,
        ] + (isset($earlier['reminded']) ? ['reminded' => $earlier['reminded']] : []);
        if ($earlier === null) {
            $this->triples->create($tag, self::PROPERTY, self::encode($suggestion), '', '');
        } else {
            $this->triples->update($tag, self::PROPERTY, self::encode($earlier), self::encode($suggestion), '', '');
        }
        $this->announce($earlier === null ? 'created' : 'updated', $tag, $suggestion);

        return true;
    }

    /** Takes back the current person's suggestion; false when they have none. */
    public function withdraw(string $tag): bool
    {
        return $this->locked($tag, function () use ($tag): bool {
            $mine = $this->mine($tag);
            if ($mine === null) {
                return false;
            }
            $this->triples->delete($tag, self::PROPERTY, self::encode($mine), '', '');
            $this->announce('withdrawn', $tag, $mine);
            $this->files->delete($this->files->in($tag, $mine['by'], $mine['fields']));

            return true;
        });
    }

    /**
     * Closes a suggestion with its decision and without its texts, leaving in wait the fields the reviewer could not decide; called inside locked().
     *
     * @param array{id: string, by: string, created: int, updated: int, base: int, version: int, fields: array<string, array{from: mixed, to: mixed}>} $suggestion
     * @param list<string>                                                                                                                             $kept       the fields published
     * @param array<string, array{from: mixed, to: mixed}>                                                                                             $rest       the fields left for somebody else
     */
    public function close(string $tag, array $suggestion, array $kept, bool $corrected, string $message, array $rest = []): void
    {
        $decided = array_map('strval', array_keys(array_diff_key($suggestion['fields'], $rest)));
        $closed = [
            'id' => $rest === [] ? $suggestion['id'] : bin2hex(random_bytes(8)),
            'by' => $suggestion['by'],
            'created' => $suggestion['created'],
            'updated' => $suggestion['updated'],
            'decided' => $this->clock->now()->getTimestamp(),
            'decided_by' => $this->me(),
            'kept' => $kept,
            'dropped' => array_values(array_diff($decided, $kept)),
            'corrected' => $corrected,
            'message' => $message,
        ];
        $this->triples->create($tag, self::CLOSED_PROPERTY, json_encode($closed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), '', '');
        if ($rest === []) {
            $this->triples->delete($tag, self::PROPERTY, self::encode($suggestion), '', '');
        } else {
            $left = ['fields' => $rest, 'version' => $suggestion['version'] + 1] + $suggestion;
            $this->triples->update($tag, self::PROPERTY, self::encode($suggestion), self::encode($left), '', '');
        }
        $this->announce($kept === [] ? 'refused' : 'accepted', $tag, ['id' => $closed['id'], 'fields' => array_intersect_key($suggestion['fields'], array_flip($decided))] + $suggestion, ['decided_by' => $closed['decided_by'], 'kept' => $kept]);
    }

    /** @return array{id: string, by: string, created: int, updated: int, decided: int, decided_by: string, kept: list<string>, dropped: list<string>, corrected: bool, message: string}|null a decided suggestion */
    public function closed(string $tag, string $id): ?array
    {
        foreach ($this->triples->getAll($tag, self::CLOSED_PROPERTY, '', '') as $triple) {
            $closed = self::decodeClosed((string)$triple['value']);
            if ($closed !== null && $closed['id'] === $id) {
                return $closed;
            }
        }

        return null;
    }

    /** Whether the current person may send files that wait with their suggestion on this Content. */
    public function mayAttachTo(string $tag): bool
    {
        return $this->offeredOn($tag) || $this->mayDecide($tag);
    }

    /**
     * Whether the current person sees a file that waits: they sent it, or decide on the Content and may read the field that shows it.
     *
     * @param array{on: string, by: string, at: int} $waiting
     */
    public function maySeeFile(string $file, array $waiting): bool
    {
        $me = $this->me();
        if ($me !== '' && $me === $waiting['by']) {
            return true;
        }
        if (!$this->mayDecide($waiting['on'])) {
            return false;
        }
        foreach ($this->of($waiting['on']) as $suggestion) {
            if ($suggestion['by'] !== $waiting['by']) {
                continue;
            }
            foreach ($suggestion['fields'] as $name => $change) {
                if ($this->fields->isReadable($waiting['on'], (string)$name) && in_array($file, SuggestedFiles::mentioned([$change['to']]), true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Deletes the files no pending suggestion shows, past the time their author may still be writing; those of a Content in the trash stay. */
    public function purgeFiles(): void
    {
        foreach ($this->files->all() as $file => $waiting) {
            if (SuggestedFiles::isForAForm($waiting) || !$this->files->isOld($waiting) || $this->pages->isTrashed($waiting['on'])) {
                continue;
            }
            $this->locked($waiting['on'], function () use ($file, $waiting): void {
                foreach ($this->of($waiting['on']) as $suggestion) {
                    if ($suggestion['by'] === $waiting['by'] && in_array($file, $this->files->in($waiting['on'], $waiting['by'], $suggestion['fields']), true)) {
                        return;
                    }
                }
                $this->files->delete([$file]);
            });
        }
    }

    /** Deletes the decided suggestions past CLOSED_KEPT_DAYS. */
    public function purgeClosed(): void
    {
        $limit = $this->clock->now()->getTimestamp() - self::CLOSED_KEPT_DAYS * 86400;
        foreach ($this->triples->getMatching(null, self::CLOSED_PROPERTY) as $triple) {
            if ((self::decodeClosed((string)$triple['value'])['decided'] ?? 0) < $limit) {
                $this->triples->delete($triple['resource'], self::CLOSED_PROPERTY, $triple['value'], '', '');
            }
        }
    }

    /** Deletes the suggestions, pending or decided, of an account that is gone. */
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
     * @param array{id: string, by: string, fields: array<string, array{from: mixed, to: mixed}>} $suggestion
     * @param array<string, mixed>                                                                $decision
     */
    private function announce(string $what, string $tag, array $suggestion, array $decision = []): void
    {
        $this->journal->audit('suggestion.' . $what, $tag, ['suggestion' => $suggestion['id'], 'fields' => array_keys($suggestion['fields'])] + $decision);
        $this->events->yesWikiDispatch('suggestion.' . $what, [
            'id' => $tag,
            'data' => ['tag' => $tag, 'suggestion' => $suggestion['id'], 'by' => $suggestion['by']] + $decision,
        ]);
    }

    private function me(): string
    {
        return (string)($this->authentication->getLoggedUser()['name'] ?? '');
    }

    /** @param array{id: string, by: string, created: int, updated: int, base: int, version: int, fields: array<string, array{from: mixed, to: mixed}>, reminded?: int} $suggestion */
    private static function encode(array $suggestion): string
    {
        ksort($suggestion);

        return json_encode($suggestion, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array{id: string, by: string, created: int, updated: int, base: int, version: int, fields: array<string, array{from: mixed, to: mixed}>, reminded?: int}|null */
    private static function decode(string $value): ?array
    {
        $stored = json_decode($value, true);
        if (!is_array($stored) || !is_string($stored['id'] ?? null) || !is_string($stored['by'] ?? null) || !is_array($stored['fields'] ?? null)) {
            return null;
        }
        $fields = [];
        foreach ($stored['fields'] as $name => $change) {
            if (is_array($change)) {
                $fields[(string)$name] = ['from' => $change['from'] ?? null, 'to' => $change['to'] ?? null];
            }
        }

        return [
            'id' => $stored['id'],
            'by' => $stored['by'],
            'created' => (int)($stored['created'] ?? 0),
            'updated' => (int)($stored['updated'] ?? 0),
            'base' => (int)($stored['base'] ?? 0),
            'version' => (int)($stored['version'] ?? 1),
            'fields' => $fields,
        ] + (isset($stored['reminded']) ? ['reminded' => (int)$stored['reminded']] : []);
    }

    /** @return array{id: string, by: string, created: int, updated: int, decided: int, decided_by: string, kept: list<string>, dropped: list<string>, corrected: bool, message: string}|null */
    private static function decodeClosed(string $value): ?array
    {
        $stored = json_decode($value, true);
        if (!is_array($stored) || !is_string($stored['id'] ?? null) || !is_string($stored['by'] ?? null)) {
            return null;
        }
        $names = static fn (mixed $list): array => is_array($list) ? array_values(array_filter($list, 'is_string')) : [];

        return [
            'id' => $stored['id'],
            'by' => $stored['by'],
            'created' => (int)($stored['created'] ?? 0),
            'updated' => (int)($stored['updated'] ?? 0),
            'decided' => (int)($stored['decided'] ?? 0),
            'decided_by' => (string)($stored['decided_by'] ?? ''),
            'kept' => $names($stored['kept'] ?? null),
            'dropped' => $names($stored['dropped'] ?? null),
            'corrected' => (bool)($stored['corrected'] ?? false),
            'message' => (string)($stored['message'] ?? ''),
        ];
    }
}
