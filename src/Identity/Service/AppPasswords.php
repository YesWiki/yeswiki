<?php

namespace YesWiki\Identity\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\Journal;
use YesWiki\Kernel\Service\TripleStore;

/** Passwords the wiki draws for one application each, kept hashed in triples and withdrawn one by one: what a sync client signs in with. */
class AppPasswords
{
    public const PROPERTY = 'http://outils-reseaux.org/_vocabulary/appPassword';
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';
    private const GROUPS = 5;
    private const GROUP_LENGTH = 5;
    private const USED_PRECISION = 86400;

    public function __construct(
        private readonly TripleStore $triples,
        private readonly UserManager $users,
        private readonly AuthenticationService $authentication,
        private readonly HibernationService $hibernation,
        private readonly Journal $journal,
    ) {
    }

    /** Draws a password for that account and answers it, the only time anybody can read it. */
    public function create(string $user, string $label): string
    {
        $groups = [];
        for ($i = 0; $i < self::GROUPS * self::GROUP_LENGTH; $i++) {
            $groups[intdiv($i, self::GROUP_LENGTH)] = ($groups[intdiv($i, self::GROUP_LENGTH)] ?? '') . self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $password = implode('-', $groups);
        $this->store($user, ['id' => bin2hex(random_bytes(8)), 'label' => $label, 'hash' => self::hash($password), 'created' => time(), 'used' => 0]);
        $this->journal->audit('app_password.create', $user, ['label' => $label]);

        return $password;
    }

    /** @return list<array{id: string, label: string, hash: string, created: int, used: int}> newest first */
    public function of(string $user): array
    {
        $passwords = array_map(static fn (array $row): array => self::decode((string)$row['value']), $this->triples->getAll($user, self::PROPERTY, '', ''));
        usort($passwords, static fn (array $a, array $b): int => $b['created'] <=> $a['created']);

        return $passwords;
    }

    public function revoke(string $user, string $id): bool
    {
        foreach ($this->triples->getAll($user, self::PROPERTY, '', '') as $row) {
            $password = self::decode((string)$row['value']);
            if ($password['id'] === $id) {
                $this->journal->audit('app_password.revoke', $user, ['label' => $password['label']]);

                return $this->triples->delete($user, self::PROPERTY, (string)$row['value'], '', '');
            }
        }

        return false;
    }

    /** The name of the account that password opens, null when it opens none. */
    public function userFor(string $name, string $password): ?string
    {
        if ($name === '' || $password === '') {
            return null;
        }
        $user = $this->users->getOneByName($name);
        if ($user === null || !$this->authentication->placeIsOn($user)) {
            return null;
        }
        $hash = self::hash($password);
        foreach ($this->triples->getAll($user['name'], self::PROPERTY, '', '') as $row) {
            $known = self::decode((string)$row['value']);
            if (hash_equals($known['hash'], $hash)) {
                if (time() - $known['used'] > self::USED_PRECISION && !$this->hibernation->isWikiHibernated()) {
                    $this->triples->update($user['name'], self::PROPERTY, (string)$row['value'], self::encode(['used' => time()] + $known), '', '');
                }

                return (string)$user['name'];
            }
        }

        return null;
    }

    /** Runs $answer as the account whose name and app password the request carries, or answers 401. */
    public function answer(Request $request, callable $answer): Response
    {
        $name = (string)$request->getUser();
        $user = $this->userFor($name, (string)$request->getPassword());
        if ($user !== null) {
            return $this->authentication->runAs($user, $answer);
        }
        if ($name !== '') {
            $this->authentication->recordFailedLogin($name, 'app_password');
        }

        return new Response(_t('WEBDAV_NEEDS_AN_APP_PASSWORD'), Response::HTTP_UNAUTHORIZED, [
            'WWW-Authenticate' => 'Basic realm="YesWiki", charset="UTF-8"',
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    /** @param array{id: string, label: string, hash: string, created: int, used: int} $password */
    private function store(string $user, array $password): void
    {
        $this->triples->create($user, self::PROPERTY, self::encode($password), '', '');
    }

    /** A fast hash is enough for a random 120-bit password, checked on every request. */
    private static function hash(string $password): string
    {
        return hash('sha256', strtolower(str_replace([' ', '-'], '', $password)));
    }

    /** @param array<string, mixed> $password */
    private static function encode(array $password): string
    {
        ksort($password);

        return (string)json_encode($password, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array{id: string, label: string, hash: string, created: int, used: int} */
    private static function decode(string $value): array
    {
        $password = json_decode($value, true) ?: [];

        return [
            'id' => (string)($password['id'] ?? ''),
            'label' => (string)($password['label'] ?? ''),
            'hash' => (string)($password['hash'] ?? ''),
            'created' => (int)($password['created'] ?? 0),
            'used' => (int)($password['used'] ?? 0),
        ];
    }
}
