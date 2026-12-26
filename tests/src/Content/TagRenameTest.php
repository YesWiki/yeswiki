<?php

namespace YesWiki\Test\Content;

use YesWiki\Content\Controller\TagAliasesController;
use YesWiki\Content\Exception\ReservedTagException;
use YesWiki\Content\Message\RewriteRenamedTag;
use YesWiki\Content\Message\RewriteRenamedTagHandler;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\TagRename;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A page takes another tag: what follows at once, what the queue rewrites, and how long the former tag leads there. */
class TagRenameTest extends YesWikiTestCase
{
    private const OLD = 'RenameTestBefore';
    private const NEW = 'RenameTestAfter';
    private const LINKING = 'RenameTestLinking';
    private const WRITER = 'RenameTestWriter';
    private const NOTE = 'http://outils-reseaux.org/_vocabulary/renameTestNote';

    private TagRename $rename;
    private PageManager $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $services = $this->getWiki()->services;
        $this->rename = $services->get(TagRename::class);
        $this->pages = $services->get(PageManager::class);
        $services->get(UserManager::class)->getOneByName(self::WRITER)
            ?: $services->get(UserManager::class)->create(self::WRITER, 'renametestwriter@example.org', bin2hex(random_bytes(8)));
        self::actAs(self::adminName());
        $this->pages->save(self::OLD, ['content' => 'first'], '', true);
        $this->pages->save(self::OLD, ['content' => 'second'], '', true);
        $this->pages->save(self::LINKING, ['content' => implode("\n", [
            '[a](' . self::OLD . ') [b](' . self::OLD . '#part) [c](' . self::OLD . 'Longer) [d](https://example.org/' . self::OLD . ')',
            '{{button link="' . self::OLD . '" text="' . self::OLD . '"}}',
            'the word ' . self::OLD . ' alone',
        ])], '', true);
        $services->get(TripleStore::class)->create(self::OLD, self::NOTE, 'kept', '', '');
        $services->get(TripleStore::class)->create(self::LINKING, self::NOTE, self::OLD, '', '');
    }

    protected function tearDown(): void
    {
        $services = $this->getWiki()->services;
        self::actAs(self::adminName());
        $db = $services->get(DbService::class);
        $db->query("DELETE FROM {$db->prefixTable('triples')} WHERE resource LIKE 'RenameTest%'");
        foreach ([self::OLD, self::NEW, self::LINKING] as $tag) {
            $this->pages->deleteOrphaned($tag);
        }
        $user = $services->get(UserManager::class)->getOneByName(self::WRITER);
        if ($user !== null) {
            $services->get(UserManager::class)->delete($user);
        }
        $db->query("DELETE FROM {$db->prefixTable('queue')} WHERE message_type = ?", [RewriteRenamedTag::class]);
        self::actAs(null);
        parent::tearDown();
    }

    private function content(string $tag): string
    {
        return (string)($this->pages->getOne($tag, null, false, true)['body']['content'] ?? '');
    }

    public function testTheContentItsHistoryAndItsTriplesFollowAndTheFormerTagLeadsThere(): void
    {
        $db = $this->getWiki()->services->get(DbService::class);
        $revisions = $db->loadAll("SELECT id FROM {$db->prefixTable('pages')} WHERE tag = ? ORDER BY id", [self::OLD]);
        $this->rename->rename(self::OLD, self::NEW);
        $triples = $this->getWiki()->services->get(TripleStore::class);

        $this->assertSame('second', $this->content(self::NEW));
        $this->assertSame($revisions, $db->loadAll("SELECT id FROM {$db->prefixTable('pages')} WHERE tag = ? ORDER BY id", [self::NEW]));
        $this->assertFalse($this->pages->tagExists(self::OLD));
        $this->assertSame('kept', $triples->getOne(self::NEW, self::NOTE, '', ''));
        $this->assertSame(self::NEW, $this->rename->target(self::OLD));
        $alias = $this->rename->aliases()[self::OLD];
        $this->assertEqualsWithDelta(time() + TagRename::DEFAULT_ALIAS_DAYS * 86400, $alias['until'], 5);
    }

    public function testTheQueueRewritesLinksParametersAndTriplesAndNothingElse(): void
    {
        $this->rename->rename(self::OLD, self::NEW, true);
        $this->getWiki()->services->get(RewriteRenamedTagHandler::class)(new RewriteRenamedTag(self::OLD, self::NEW));
        $this->pages->forget(self::LINKING);

        $this->assertSame(implode("\n", [
            '[a](' . self::NEW . ') [b](' . self::NEW . '#part) [c](' . self::OLD . 'Longer) [d](https://example.org/' . self::OLD . ')',
            '{{button link="' . self::NEW . '" text="' . self::OLD . '"}}',
            'the word ' . self::OLD . ' alone',
        ]), $this->content(self::LINKING));
        $this->assertSame(self::NEW, $this->getWiki()->services->get(TripleStore::class)->getOne(self::LINKING, self::NOTE, '', ''));
        $this->assertSame([null, true], [$this->rename->aliases()[self::OLD]['until'], $this->rename->aliases()[self::OLD]['rewritten']]);
    }

    public function testOnlyTheOwnerAndAdminsRenameAndATakenOrReservedTagIsRefused(): void
    {
        $this->assertNotNull($this->rename->refusal(self::OLD, self::LINKING));
        $this->assertNotNull($this->rename->refusal(self::OLD, 'admin'));
        $this->assertNotNull($this->rename->refusal(self::OLD, 'not a tag'));
        $this->assertNull($this->rename->refusal(self::OLD, self::NEW));

        self::actAs(self::WRITER);
        $this->assertFalse($this->rename->mayRename(self::OLD));
        $this->expectException(\DomainException::class);
        $this->rename->rename(self::OLD, self::NEW);
    }

    public function testAFormerTagIsKeptForItsContentWhichMayTakeItBack(): void
    {
        $this->rename->rename(self::OLD, self::NEW);

        $this->assertNotNull($this->rename->refusal(self::LINKING, self::OLD));
        $this->assertNotSame(self::OLD, $this->pages->suggestFreeTag(self::OLD));
        try {
            $this->pages->save(self::OLD, ['content' => 'somebody else'], '', true);
            $this->fail('a page took a former tag');
        } catch (ReservedTagException) {
        }

        $this->rename->rename(self::NEW, self::OLD);
        $this->assertSame('second', $this->content(self::OLD));
        $this->assertSame([self::OLD], [$this->rename->target(self::NEW)]);
        $this->assertArrayNotHasKey(self::OLD, $this->rename->aliases());
    }

    public function testAnAdminKeepsLimitsAndFreesAFormerTagOnceItsLinksAreRewritten(): void
    {
        $this->rename->rename(self::OLD, self::NEW);
        $this->assertNotNull($this->rename->aliases()[self::OLD]['until']);
        $this->assertStringContainsString(self::OLD, (string)$this->getWiki()->services->get(TagAliasesController::class)->index()->getContent());

        $this->assertTrue($this->rename->keep(self::OLD, true));
        $this->assertNull($this->rename->aliases()[self::OLD]['until']);
        $this->assertTrue($this->rename->keep(self::OLD, false));
        $this->assertGreaterThan(time(), $this->rename->aliases()[self::OLD]['until']);
        $this->assertFalse($this->rename->keep('RenameTestNoAlias', true));

        $this->assertFalse($this->rename->free(self::OLD), 'texts still name the former tag');
        $this->rename->markRewritten(self::OLD);
        $this->assertTrue($this->rename->free(self::OLD));
        $this->assertNull($this->rename->target(self::OLD));
        $this->pages->save(self::OLD, ['content' => 'somebody else'], '', true);
        $this->assertSame('somebody else', $this->content(self::OLD));
    }

    public function testAnAliasEndsOnlyOncePastItsTimeAndRewrittenAndFollowsALaterRename(): void
    {
        $this->rename->rename(self::OLD, 'RenameTestMiddle');
        $this->rename->rename('RenameTestMiddle', self::NEW);
        $this->assertSame(self::NEW, $this->rename->target(self::OLD));

        $db = $this->getWiki()->services->get(DbService::class);
        $past = json_encode(['to' => self::NEW, 'at' => 1, 'until' => 2, 'rewritten' => false]);
        $db->query("UPDATE {$db->prefixTable('triples')} SET value = ? WHERE resource = ? AND property = ?", [$past, self::OLD, TagRename::ALIAS_PROPERTY]);
        $this->getWiki()->services->get(TripleStore::class)->forget(self::OLD, '');
        $this->rename->purgeExpired();
        $this->assertSame(self::NEW, $this->rename->target(self::OLD));

        $this->rename->markRewritten(self::OLD);
        $this->rename->purgeExpired();
        $this->assertNull($this->rename->target(self::OLD));
    }
}
