<?php

namespace YesWiki\Test\Core;

use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\DbService;

/** The people, pages, forms and files the tests about suggestions and proposed entries work on, removed afterwards. */
trait SuggestionFixtures
{
    private const ALICE = 'SuggestTestAlice';
    private const BOB = 'SuggestTestBob';
    private const CAROL = 'SuggestTestCarol';
    private const PASSWORD = 'Un mot de passe 1!';

    /** @var list<string> */
    private array $tags = [];

    /** @var list<string> */
    private array $formIds = [];

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function service(string $class): object
    {
        return self::getWiki()->services->get($class);
    }

    private function createPeople(): void
    {
        foreach ([self::ALICE, self::BOB, self::CAROL] as $name) {
            if (!self::service(UserManager::class)->getOneByName($name)) {
                self::service(UserManager::class)->create($name, strtolower($name) . '@example.com', self::PASSWORD);
            }
        }
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $acls
     */
    private function createPage(string $tag, array $body, array $acls = [], string $owner = self::ALICE): void
    {
        $this->tags[] = $tag;
        self::service(PageManager::class)->save($tag, $body, '', true);
        self::service(PageManager::class)->setOwner($tag, $owner);
        self::service(AclService::class)->saveMany($tag, $acls + ['read' => '*', 'write' => $owner === '' ? '@admins' : $owner, 'suggest' => '+']);
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed>       $properties
     *
     * @return array<string, mixed> the form as it was stored
     */
    private function createForm(string $id, array $fields, array $properties = []): array
    {
        $this->formIds[] = $id;
        self::service(FormManager::class)->create(['id' => $id, 'label' => 'Suggest test form ' . $id, 'template' => (string)json_encode($fields), 'entry_title_template' => '{{bf_titre}}'] + $properties);

        return self::service(FormManager::class)->getOne($id) ?? [];
    }

    /** @param array<string, mixed> $values */
    private function createEntry(string $formId, array $values, string $owner = self::ALICE): string
    {
        $entry = self::service(EntryManager::class)->create($formId, $values + ['antispam' => 1]);
        $tag = (string)$entry['tag'];
        $this->tags[] = $tag;
        self::service(PageManager::class)->setOwner($tag, $owner);
        self::service(AclService::class)->saveMany($tag, ['read' => '*', 'write' => $owner, 'suggest' => '+']);

        return $tag;
    }

    /** @return array<string, mixed> the current row, read from the database */
    private function row(string $tag): array
    {
        $db = self::service(DbService::class);

        return $db->loadSingle('SELECT * FROM ' . $db->prefixTable('pages') . " WHERE tag = ? AND latest = 'Y'", [$tag]) ?? [];
    }

    /** @return array<string, mixed> */
    private function stored(string $tag): array
    {
        return PageBody::decode((string)($this->row($tag)['body'] ?? ''));
    }

    /** @return list<string> the values of a property, read from the database */
    private function triples(string $property, ?string $resource = null): array
    {
        $db = self::service(DbService::class);

        return array_column($db->loadAll('SELECT value FROM ' . $db->prefixTable('triples') . ' WHERE property = ?' . ($resource === null ? '' : ' AND resource = ?'), $resource === null ? [$property] : [$property, $resource]), 'value');
    }

    /** A one-pixel picture on disk. */
    private static function picture(): string
    {
        $path = (string)tempnam(sys_get_temp_dir(), 'suggest-test');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

        return $path;
    }

    private function removeFixtures(): void
    {
        self::actAs(self::adminName());
        $db = self::service(DbService::class);
        $pages = self::service(PageManager::class);
        $users = $db->loadAll('SELECT DISTINCT tag, type FROM ' . $db->prefixTable('pages') . " WHERE type IN ('file', 'entry') AND (owner LIKE 'SuggestTest%' OR {$db->quoteIdentifier('user')} LIKE 'SuggestTest%')");
        foreach ($users as $left) {
            $left['type'] === 'file' ? self::service(FileManager::class)->delete((string)$left['tag']) : $pages->deleteOrphaned((string)$left['tag']);
        }
        foreach (array_unique($this->tags) as $tag) {
            $pages->deleteOrphaned($tag);
        }
        foreach (array_unique($this->formIds) as $id) {
            if (self::service(FormManager::class)->getOne($id)) {
                self::service(FormManager::class)->delete($id);
            }
        }
        foreach ([self::ALICE, self::BOB, self::CAROL] as $name) {
            $account = self::service(UserManager::class)->getOneByName($name);
            if ($account !== null) {
                self::service(UserManager::class)->delete($account);
            }
        }
        self::actAs(null);
    }
}
