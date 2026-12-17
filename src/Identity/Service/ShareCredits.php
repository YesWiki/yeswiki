<?php

namespace YesWiki\Identity\Service;

use YesWiki\Kernel\Service\TripleStore;

/** What the history says beside a revision's user: the name typed by whoever used a share link, never checked, or who accepted the suggestion it publishes. */
class ShareCredits
{
    public const PROPERTY = 'https://yeswiki.net/vocabulary/share-credit';

    public function __construct(private readonly TripleStore $triples)
    {
    }

    /** @param array{name: string, link: string, link_name: string} $edit */
    public function record(string $tag, int $revision, array $edit): void
    {
        $this->triples->create($tag, self::PROPERTY, self::encode(['revision' => $revision] + $edit), '', '');
    }

    /** Says who accepted the suggestion this revision publishes, and whether they corrected it. */
    public function recordDecision(string $tag, int $revision, string $reviewer, bool $corrected): void
    {
        $this->triples->create($tag, self::PROPERTY, self::encode(['revision' => $revision, 'reviewer' => $reviewer, 'corrected' => $corrected]), '', '');
    }

    /** What to show as the author of a revision, as plain text: its credit when it has one, else its user. */
    public function author(string $tag, int $revision, string $user): string
    {
        return $this->creditOf($tag, $revision, $user) ?? $user;
    }

    /** The credit of a revision saved through a link or from a suggestion, as plain text, null for any other. */
    public function creditOf(string $tag, int $revision, string $user): ?string
    {
        foreach ($this->triples->getAll($tag, self::PROPERTY, '', '') as $triple) {
            $credit = json_decode((string)$triple['value'], true);
            if (!is_array($credit) || ($credit['revision'] ?? null) !== $revision) {
                continue;
            }
            if (isset($credit['reviewer'])) {
                return _t(empty($credit['corrected']) ? 'SUGGESTION_CREDIT' : 'SUGGESTION_CREDIT_CORRECTED', ['name' => $user, 'reviewer' => (string)$credit['reviewer']]);
            }
            $name = (string)($credit['name'] ?? '');
            $link = (string)($credit['link_name'] ?? '');

            return _t($link === '' ? 'SHARE_CREDIT_UNNAMED_LINK' : 'SHARE_CREDIT', [
                'name' => $name === '' ? $user : _t('SHARE_CREDIT_UNVERIFIED', ['name' => $name]),
                'link' => $link,
            ]);
        }

        return null;
    }

    /** @return list<array{tag: string, revision: int, name: string, link: string, link_name: string}> the credits no mail has told their owner about */
    public function untold(): array
    {
        $untold = [];
        foreach ($this->triples->getMatching(null, self::PROPERTY) as $triple) {
            $credit = json_decode((string)$triple['value'], true);
            if (is_array($credit) && !isset($credit['told']) && !isset($credit['reviewer'])) {
                $untold[] = [
                    'tag' => (string)$triple['resource'],
                    'revision' => (int)($credit['revision'] ?? 0),
                    'name' => (string)($credit['name'] ?? ''),
                    'link' => (string)($credit['link'] ?? ''),
                    'link_name' => (string)($credit['link_name'] ?? ''),
                ];
            }
        }

        return $untold;
    }

    /** @param list<array{tag: string, revision: int, name: string, link: string, link_name: string}> $credits */
    public function markTold(array $credits): void
    {
        foreach ($credits as $credit) {
            $tag = $credit['tag'];
            unset($credit['tag']);
            $this->triples->update($tag, self::PROPERTY, self::encode($credit), self::encode($credit + ['told' => true]), '', '');
        }
    }

    /** @param array<string, mixed> $credit */
    private static function encode(array $credit): string
    {
        ksort($credit);

        return (string)json_encode($credit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param list<int> $revisions forgets the credits of deleted revisions */
    public function forget(array $revisions): void
    {
        $gone = array_flip($revisions);
        foreach ($this->triples->getMatching(null, self::PROPERTY) as $triple) {
            $credit = json_decode((string)$triple['value'], true);
            if (is_array($credit) && isset($gone[(int)($credit['revision'] ?? 0)])) {
                $this->triples->delete($triple['resource'], self::PROPERTY, $triple['value'], '', '');
            }
        }
    }
}
