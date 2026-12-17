<?php

namespace YesWiki\Content\Service;

use Psr\Clock\ClockInterface;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Service\Journal;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\TripleStore;

/** The files sent with a suggestion: ordinary file Contents whose rights stay closed until the decision, so their address never changes. */
class SuggestedFiles
{
    public const PROPERTY = 'https://yeswiki.net/vocabulary/suggested-file';

    /** Before a form's id, what the files of its proposed entries wait for. */
    public const FORM_PREFIX = 'form:';

    /** Neither the owner's list nor the admins' alone, so that no share link to a Content with the same list opens them. */
    public const CLOSED = ['read' => "%\n@admins", 'write' => "%\n@admins", 'comment' => 'comments-closed'];

    /** How long a file nothing mentions is kept: its author may still be writing. */
    private const UNSENT_KEPT_SECONDS = 86400;

    public function __construct(
        private readonly TripleStore $triples,
        private readonly FileManager $files,
        private readonly AclService $acls,
        private readonly RuntimeConfig $config,
        private readonly ClockInterface $clock,
        private readonly Journal $journal,
    ) {
    }

    /** Marks a file, created with the CLOSED rights, as waiting with a suggestion of that person on that Content. */
    public function hold(string $file, string $on, string $by): void
    {
        $this->triples->create($file, self::PROPERTY, json_encode(['on' => $on, 'by' => $by, 'at' => $this->clock->now()->getTimestamp()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), '', '');
    }

    /** @return array{on: string, by: string, at: int}|null the Content and the person a file waits with, null for any other file */
    public function waiting(string $file): ?array
    {
        $value = $this->triples->getOne($file, self::PROPERTY, '', '');

        return $value === null ? null : self::decode($value);
    }

    /** @return array<string, array{on: string, by: string, at: int}> every waiting file by its tag */
    public function all(): array
    {
        $found = [];
        foreach ($this->triples->getMatching(null, self::PROPERTY) as $triple) {
            $found[(string)$triple['resource']] = self::decode((string)$triple['value']);
        }

        return $found;
    }

    /**
     * The waiting files of that person that these values show.
     *
     * @param array<string, array{from: mixed, to: mixed}> $fields
     *
     * @return list<string>
     */
    public function in(string $on, string $by, array $fields): array
    {
        $found = [];
        foreach (self::mentioned(array_column($fields, 'to')) as $file) {
            $waiting = $this->waiting($file);
            if ($waiting !== null && $waiting['on'] === $on && $waiting['by'] === $by) {
                $found[] = $file;
            }
        }

        return $found;
    }

    /**
     * Gives the files the rights of the Content they were sent for.
     *
     * @param list<string> $files
     */
    public function open(array $files, string $on): void
    {
        foreach ($files as $file) {
            $this->acls->saveMany($file, [
                'read' => (string)($this->acls->load($on, 'read')['list'] ?? ''),
                'write' => (string)$this->config->getValue('default_write_acl', ''),
                'comment' => (string)$this->config->getValue('default_comment_acl', ''),
            ]);
            $this->triples->delete($file, self::PROPERTY, null, '', '');
        }
    }

    /**
     * Takes back what open() gave, when the publication failed.
     *
     * @param list<string> $files
     */
    public function close(array $files, string $on, string $by): void
    {
        foreach ($files as $file) {
            if ($this->waiting($file) === null) {
                $this->hold($file, $on, $by);
            }
            $this->acls->saveMany($file, self::CLOSED);
        }
    }

    /**
     * Deletes waiting files; one that resists is left to the daily cleanup.
     *
     * @param list<string> $files
     */
    public function delete(array $files): void
    {
        foreach ($files as $file) {
            try {
                if ($this->waiting($file) !== null) {
                    $this->files->delete($file);
                }
            } catch (\Throwable $failed) {
                $this->journal->audit('suggestion.file_kept', $file, ['error' => $failed->getMessage()]);
            }
        }
    }

    /** @param array{on: string} $waiting */
    public static function isForAForm(array $waiting): bool
    {
        return str_starts_with($waiting['on'], self::FORM_PREFIX);
    }

    /** @param array{on: string, by: string, at: int} $waiting */
    public function isOld(array $waiting): bool
    {
        return $waiting['at'] < $this->clock->now()->getTimestamp() - self::UNSENT_KEPT_SECONDS;
    }

    /**
     * The tags of the files named by an address or by an action's parameter.
     *
     * @param array<array-key, mixed> $values
     *
     * @return list<string>
     */
    public static function mentioned(array $values): array
    {
        $found = [];
        array_walk_recursive($values, static function (mixed $value) use (&$found): void {
            if (is_string($value)) {
                preg_match_all('#api/files/([^/?&"\'\s]+)/download#', $value, $addresses);
                preg_match_all('#=\s*"([^"]+)"#', $value, $parameters);
                array_push($found, ...array_map('rawurldecode', $addresses[1]), ...array_map('trim', $parameters[1]));
            }
        });

        return array_values(array_unique($found));
    }

    /** @return array{on: string, by: string, at: int} */
    private static function decode(string $value): array
    {
        $stored = json_decode($value, true);
        $stored = is_array($stored) ? $stored : [];

        return ['on' => (string)($stored['on'] ?? ''), 'by' => (string)($stored['by'] ?? ''), 'at' => (int)($stored['at'] ?? 0)];
    }
}
