<?php

namespace YesWiki\Identity\Service;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use YesWiki\Content\Entity\PageType;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\Journal;
use YesWiki\Kernel\Service\PersonalResponse;
use YesWiki\Kernel\Service\RequestScopedState;
use YesWiki\Kernel\Service\SignedTokens;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Kernel\Service\WikiCookies;

/** Signed addresses that let whoever holds them read, or also edit, one page or entry until a date. */
class ShareLinks implements RequestScopedState
{
    public const PROPERTY = 'https://yeswiki.net/vocabulary/share-link';
    public const PARAMETER = 'share_link';
    public const COOKIE_PREFIX = 'yw-share-';

    public const READ = 'read';
    public const WRITE = 'write';
    public const TYPES = [self::READ, self::WRITE];

    public const AUTHOR_FIELD = 'share_author';

    public const NEVER = 'never';
    public const UNTIL_DATE = 'date';
    public const DEFAULT_DURATION = '1-month';
    public const DURATIONS = [
        '1-day' => '+1 day',
        '1-week' => '+1 week',
        '2-weeks' => '+2 weeks',
        '1-month' => '+1 month',
        '3-months' => '+3 months',
    ];

    public const KEPT_AFTER_EXPIRY = 30 * 86400;

    private const COOKIE_LIFETIME = 30 * 86400;
    private const NAME_MAX_LENGTH = 100;
    private const AUTHOR_COOKIE = 'yw-guest-name';
    private const AUTHOR_MAX_LENGTH = 60;
    private const AUTHOR_COOKIE_LIFETIME = 365 * 86400;
    private const SHAREABLE_TYPES = [PageType::PAGE, PageType::ENTRY];

    private bool $used = false;

    /** @var array{tag: string, name: string, link: string, link_name: string}|null */
    private ?array $signedEdit = null;

    public function __construct(
        private readonly TripleStore $triples,
        private readonly SignedTokens $signer,
        private readonly CurrentRequest $request,
        private readonly WikiCookies $cookies,
        private readonly PersonalResponse $personal,
        private readonly UrlFormatter $urls,
        private readonly Journal $journal,
        private readonly HibernationService $hibernation,
        private readonly AuthenticationService $authentication,
        private readonly ClockInterface $clock,
    ) {
    }

    public function startNewRequest(): void
    {
        $this->used = false;
        $this->signedEdit = null;
    }

    /** Whether Content of this type can have share links. */
    public static function supports(string $type): bool
    {
        return in_array($type, self::SHAREABLE_TYPES, true);
    }

    /** @return array{id: string, type: string, name: string, by: string, created: int, expires: int|null} */
    public function create(string $tag, string $name, string $duration, string $date = '', string $type = self::READ): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException(_t('SHARE_LINK_TYPE_UNKNOWN'));
        }
        $link = [
            'id' => bin2hex(random_bytes(8)),
            'type' => $type,
            'name' => mb_substr(trim($name), 0, self::NAME_MAX_LENGTH),
            'by' => $this->authentication->getLoggedUserName(),
            'created' => $this->now(),
            'expires' => $this->expiry($duration, $date),
        ];
        $this->triples->create($tag, self::PROPERTY, self::encode($link), '', '');
        $this->journal->audit('share.create', $tag, ['link' => $link['id'], 'type' => $link['type'], 'expires' => $link['expires']]);

        return $link;
    }

    /** Gives a link a new expiry, counted from now, without changing its address. */
    public function extend(string $tag, string $id, string $duration, string $date = ''): void
    {
        $link = $this->find($tag, $id) ?? throw new \InvalidArgumentException(_t('SHARE_LINK_NOT_FOUND'));
        $extended = ['expires' => $this->expiry($duration, $date)] + $link;
        $this->triples->update($tag, self::PROPERTY, self::encode($link), self::encode($extended), '', '');
        $this->journal->audit('share.extend', $tag, ['link' => $id, 'expires' => $extended['expires']]);
    }

    public function revoke(string $tag, string $id): void
    {
        $link = $this->find($tag, $id) ?? throw new \InvalidArgumentException(_t('SHARE_LINK_NOT_FOUND'));
        $this->triples->delete($tag, self::PROPERTY, self::encode($link), '', '');
        $this->journal->audit('share.revoke', $tag, ['link' => $id]);
    }

    /** @return list<array{id: string, type: string, name: string, by: string, created: int, expires: int|null}> the links of a page, oldest first */
    public function of(string $tag): array
    {
        $links = [];
        foreach ($this->triples->getAll($tag, self::PROPERTY, '', '') as $triple) {
            $link = self::decode((string)$triple['value']);
            if ($link !== null) {
                $links[] = $link;
            }
        }
        usort($links, static fn (array $a, array $b): int => $a['created'] <=> $b['created']);

        return $links;
    }

    /** @param array{id: string, expires: int|null} $link */
    public function isExpired(array $link): bool
    {
        return $link['expires'] !== null && $link['expires'] <= $this->now();
    }

    /** The address to give away. */
    public function address(string $tag, string $id): string
    {
        return $this->urls->href('', $tag, [self::PARAMETER => $id . '.' . $this->signature($id)], false);
    }

    /** Remembers the link an address holds in a cookie; false when it opens nothing on this page. */
    public function enter(string $tag, string $token): bool
    {
        $this->personal->mark();
        [$id, $signature] = explode('.', $token, 2) + ['', ''];
        $link = $this->signer->verify(self::signedId($id), $signature) ? $this->find($tag, $id) : null;
        if ($link === null || $this->isExpired($link)) {
            return false;
        }
        $this->cookies->set(
            self::COOKIE_PREFIX . $id,
            $signature,
            min($link['expires'] ?? PHP_INT_MAX, $this->now() + self::COOKIE_LIFETIME)
        );

        return true;
    }

    /** Whether the visitor holds a valid link to this page. */
    public function opens(string $tag): bool
    {
        return $this->heldLink($tag, self::TYPES) !== null;
    }

    /** Whether the visitor holds a valid link to edit this page. */
    public function opensToWrite(string $tag): bool
    {
        return $this->heldLink($tag, [self::WRITE]) !== null;
    }

    /** Whether the visitor has to type a name before they save. */
    public function asksForAName(): bool
    {
        return empty($this->authentication->getLoggedUser());
    }

    /** The name the visitor typed, in this form or in an earlier one. */
    public function authorName(): string
    {
        $request = $this->request->get();
        $typed = $request->request->all()[self::AUTHOR_FIELD] ?? $request->cookies->all()[self::AUTHOR_COOKIE] ?? '';
        $clean = is_string($typed) ? preg_replace('/[\p{C}\s]+/u', ' ', $typed) : '';

        return mb_substr(trim((string)$clean), 0, self::AUTHOR_MAX_LENGTH);
    }

    /** Lets this request save the page through the visitor's write link, once the editor has checked it; false without a link or a name. */
    public function signEdit(string $tag): bool
    {
        $link = $this->heldLink($tag, [self::WRITE]);
        $name = $this->asksForAName() ? $this->authorName() : '';
        if ($link === null || ($this->asksForAName() && $name === '')) {
            return false;
        }
        if ($name !== '') {
            $this->cookies->set(self::AUTHOR_COOKIE, $name, $this->now() + self::AUTHOR_COOKIE_LIFETIME);
        }
        $this->signedEdit = ['tag' => $tag, 'name' => $name, 'link' => $link['id'], 'link_name' => $link['name']];

        return true;
    }

    /** @return array{name: string, link: string, link_name: string}|null who is saving this page through a link, once signEdit() allowed it */
    public function signedEdit(string $tag): ?array
    {
        if ($this->signedEdit === null || $this->signedEdit['tag'] !== $tag) {
            return null;
        }

        ['name' => $name, 'link' => $link, 'link_name' => $linkName] = $this->signedEdit;

        return ['name' => $name, 'link' => $link, 'link_name' => $linkName];
    }

    /**
     * @param list<string> $types
     *
     * @return array{id: string, type: string, name: string, by: string, created: int, expires: int|null}|null the first valid link of these types the visitor holds
     */
    private function heldLink(string $tag, array $types): ?array
    {
        $held = $this->held();
        if ($tag === '' || $held === []) {
            return null;
        }
        foreach ($this->of($tag) as $link) {
            if (in_array($link['type'], $types, true) && isset($held[$link['id']]) && !$this->isExpired($link) && $this->signer->verify(self::signedId($link['id']), $held[$link['id']])) {
                $this->used = true;
                $this->personal->mark();

                return $link;
            }
        }

        return null;
    }

    /** Whether the visitor's cookies name a link at all, valid or not. */
    public function anyHeld(): bool
    {
        return $this->held() !== [];
    }

    /** kernel.response listener: keeps what a link opened out of search engines. */
    public function onResponse(ResponseEvent $event): void
    {
        if ($this->used && $event->isMainRequest()) {
            $event->getResponse()->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }
    }

    /** Deletes the links that expired too long ago to be extended. */
    public function purge(): void
    {
        if ($this->hibernation->isWikiHibernated()) {
            return;
        }
        foreach ($this->triples->getMatching(null, self::PROPERTY) as $triple) {
            $link = self::decode((string)$triple['value']);
            if ($link === null || ($link['expires'] !== null && $link['expires'] + self::KEPT_AFTER_EXPIRY < $this->now())) {
                $this->triples->delete($triple['resource'], self::PROPERTY, $triple['value'], '', '');
            }
        }
    }

    /** @return array<string, string> link id => signature, from the visitor's cookies */
    private function held(): array
    {
        if (!$this->request->has()) {
            return [];
        }
        $held = [];
        foreach ($this->request->get()->cookies->all() as $name => $value) {
            if (is_string($value) && str_starts_with((string)$name, self::COOKIE_PREFIX)) {
                $held[substr((string)$name, strlen(self::COOKIE_PREFIX))] = $value;
            }
        }

        return $held;
    }

    /** @return array{id: string, type: string, name: string, by: string, created: int, expires: int|null}|null */
    private function find(string $tag, string $id): ?array
    {
        foreach ($this->of($tag) as $link) {
            if ($link['id'] === $id) {
                return $link;
            }
        }

        return null;
    }

    /** The timestamp a duration ends at, null for never; a chosen date lasts until its end. */
    private function expiry(string $duration, string $date): ?int
    {
        if ($duration === self::NEVER) {
            return null;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        if ($duration === self::UNTIL_DATE) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($day === false || $day->format('Y-m-d') !== $date) {
                throw new \InvalidArgumentException(_t('SHARE_LINK_DATE_INVALID'));
            }
            $end = $day->setTime(23, 59, 59);
            if ($end <= $now) {
                throw new \InvalidArgumentException(_t('SHARE_LINK_DATE_PAST'));
            }

            return $end->getTimestamp();
        }
        if (!isset(self::DURATIONS[$duration])) {
            throw new \InvalidArgumentException(_t('SHARE_LINK_DURATION_UNKNOWN'));
        }

        return $now->modify(self::DURATIONS[$duration])->getTimestamp();
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private function signature(string $id): string
    {
        return $this->signer->sign(self::signedId($id));
    }

    private static function signedId(string $id): string
    {
        return 'share-link|' . $id;
    }

    /** @param array{id: string, type: string, name: string, by: string, created: int, expires: int|null} $link */
    private static function encode(array $link): string
    {
        ksort($link);

        return (string)json_encode($link, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array{id: string, type: string, name: string, by: string, created: int, expires: int|null}|null */
    private static function decode(string $value): ?array
    {
        $link = json_decode($value, true);
        if (!is_array($link) || !is_string($link['id'] ?? null) || $link['id'] === '' || !in_array($link['type'] ?? null, self::TYPES, true)) {
            return null;
        }

        return [
            'id' => $link['id'],
            'type' => $link['type'],
            'name' => (string)($link['name'] ?? ''),
            'by' => (string)($link['by'] ?? ''),
            'created' => (int)($link['created'] ?? 0),
            'expires' => isset($link['expires']) ? (int)$link['expires'] : null,
        ];
    }
}
