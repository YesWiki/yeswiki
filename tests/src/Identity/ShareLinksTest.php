<?php

namespace YesWiki\Test\Identity;

use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\Trash;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\GroupManager;
use YesWiki\Identity\Service\ShareLinks;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\Journal;
use YesWiki\Kernel\Service\PersonalResponse;
use YesWiki\Kernel\Service\SignedTokens;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Kernel\Service\WikiCookies;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A share link opens one page to read, until it expires or is revoked. */
#[CoversClass(ShareLinks::class)]
#[CoversClass(AclService::class)]
class ShareLinksTest extends YesWikiTestCase
{
    private const PAGE = 'ShareLinksTestPage';
    private const OTHER = 'ShareLinksTestOther';
    private const COMMENT = 'comment99917';
    private const PICTURE = 'ShareLinksTestPicture';
    private const RESTRICTED = 'ShareLinksTestRestricted';
    private const ALL = [self::PAGE, self::OTHER, self::COMMENT, self::PICTURE, self::RESTRICTED];

    private string $admin = '';
    private ?Request $before = null;

    protected function setUp(): void
    {
        parent::setUp();
        $services = self::getWiki()->services;
        $admins = $services->get(GroupManager::class)->getMembers('admins');
        if ($admins === []) {
            $this->markTestSkipped('no admin account in the test wiki');
        }
        $this->admin = (string)$admins[0];
        $current = $services->get(CurrentRequest::class);
        $this->before = $current->has() ? $current->get() : null;
        self::actAs($this->admin);
        $pages = $services->get(PageManager::class);
        foreach ([self::PAGE, self::OTHER] as $tag) {
            $pages->save($tag, [PageBody::CONTENT => 'privé'], '', true);
            $services->get(AclService::class)->saveMany($tag, ['read' => '@admins', 'write' => '@admins']);
        }
        $this->hold([]);
    }

    protected function tearDown(): void
    {
        $services = self::getWiki()->services;
        self::actAs($this->admin);
        foreach (self::ALL as $tag) {
            if ($services->get(Trash::class)->record($tag) !== null) {
                $services->get(Trash::class)->erase($tag);
            }
            $services->get(PageManager::class)->deleteOrphaned($tag);
            $services->get(TripleStore::class)->delete($tag, ShareLinks::PROPERTY, null, '', '');
        }
        self::actAs(null);
        if ($this->before !== null) {
            $services->get(CurrentRequest::class)->replace($this->before);
        }
        parent::tearDown();
    }

    public function testALinkOpensItsPageAndNothingElse(): void
    {
        $this->hold([$this->link()]);

        $this->assertTrue($this->reads(self::PAGE));
        $this->assertFalse($this->reads(self::OTHER));
        $this->assertFalse(self::getWiki()->services->get(AclService::class)->hasAccess('write', self::PAGE));
        $this->assertTrue(self::getWiki()->services->get(AclService::class)->readsOnlyThroughALink(self::PAGE));
        $this->assertTrue(self::getWiki()->services->get(PersonalResponse::class)->isMarked());
    }

    public function testNobodyReadsWithoutTheLinkOrWithAForgedOne(): void
    {
        $link = $this->link();

        $this->assertFalse($this->reads(self::PAGE));
        $this->hold([[$link[0], strrev($link[1])]]);
        $this->assertFalse($this->reads(self::PAGE));
        $this->hold([['0000000000000000', $link[1]]]);
        $this->assertFalse($this->reads(self::PAGE));
    }

    public function testALinkIsForTheVisitorNotForAnotherAccountAskedAbout(): void
    {
        $this->hold([$this->link()]);

        $this->assertFalse(self::getWiki()->services->get(AclService::class)->hasAccess('read', self::PAGE, 'ShareLinksNobody'));
    }

    public function testRevokingClosesAWindowAlreadyOpen(): void
    {
        $link = $this->link();
        $this->hold([$link]);
        $this->assertTrue($this->reads(self::PAGE));

        $this->links()->revoke(self::PAGE, $link[0]);

        $this->assertFalse($this->reads(self::PAGE));
    }

    public function testALinkExpiresAndTheSameAddressWorksOnceExtended(): void
    {
        $clock = new MockClock('2026-12-17 12:00:00');
        $links = $this->linksAt($clock);
        $id = $links->create(self::PAGE, 'mairie', '1-week')['id'];
        $address = $links->address(self::PAGE, $id);
        $this->hold([$this->tokenIn($address)]);

        $this->assertTrue($links->opens(self::PAGE));
        $clock->modify('+8 days');
        $this->assertFalse($links->opens(self::PAGE));
        $this->assertFalse($links->enter(self::PAGE, implode('.', $this->tokenIn($address))));

        $links->extend(self::PAGE, $id, '1-day');
        $this->assertTrue($links->opens(self::PAGE));
        $this->assertSame($address, $links->address(self::PAGE, $id));
        $this->assertSame('mairie', $links->of(self::PAGE)[0]['name']);
    }

    public function testAnAddressUsedWithAnotherPageIsRefused(): void
    {
        $token = implode('.', $this->link());

        $this->assertTrue($this->links()->enter(self::PAGE, $token));
        $this->assertFalse($this->links()->enter(self::OTHER, $token));
        $this->assertFalse($this->links()->enter(self::PAGE, ''));
        $this->assertFalse($this->links()->enter(self::PAGE, 'nimporte.quoi'));
    }

    public function testAChosenDateLastsUntilItsEndAndAPastOneIsRefused(): void
    {
        $clock = new MockClock('2026-12-17 12:00:00', date_default_timezone_get());
        $links = $this->linksAt($clock);

        $this->assertSame('2026-12-17 23:59:59', date('Y-m-d H:i:s', (int)$links->create(self::PAGE, '', 'date', '2026-12-17')['expires']));
        $this->assertNull($links->create(self::PAGE, '', 'never')['expires']);
        foreach ([['date', '2026-12-16'], ['date', ''], ['date', '2026-02-31'], ['10-years', '']] as [$duration, $date]) {
            try {
                $links->create(self::PAGE, '', $duration, $date);
                $this->fail("$duration $date was accepted");
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertCount(2, $links->of(self::PAGE));
    }

    public function testThePurgeKeepsALinkThirtyDaysAfterItsExpiry(): void
    {
        $clock = new MockClock('2001-01-01 12:00:00');
        $links = $this->linksAt($clock);
        $links->create(self::PAGE, 'court', '1-day');
        $links->create(self::PAGE, 'infini', 'never');

        $clock->modify('+30 days');
        $links->purge();
        $this->assertCount(2, $links->of(self::PAGE));

        $clock->modify('+2 days');
        $links->purge();
        $this->assertSame(['infini'], array_column($links->of(self::PAGE), 'name'));
    }

    public function testTheTrashStopsTheLinkAndRestoringBringsItBack(): void
    {
        $this->hold([$this->link()]);
        $trash = self::getWiki()->services->get(Trash::class);

        self::actAs($this->admin);
        $trash->trash(self::PAGE);
        self::actAs(null);
        $this->assertFalse($this->links()->opens(self::PAGE));

        self::actAs($this->admin);
        $trash->restore(self::PAGE);
        self::actAs(null);
        $this->assertTrue($this->reads(self::PAGE));
    }

    public function testCommentsStayHidden(): void
    {
        $services = self::getWiki()->services;
        self::actAs($this->admin);
        $services->get(PageManager::class)->save(self::COMMENT, [PageBody::CONTENT => 'entre nous'], self::PAGE, true, null, PageType::COMMENT);
        $services->get(AclService::class)->save(self::COMMENT, 'read', '*');
        self::actAs(null);
        $this->hold([$this->link()]);

        $this->assertTrue($this->reads(self::PAGE));
        $this->assertFalse($this->reads(self::COMMENT));
    }

    public function testAFileUploadedFromThePageOpensUnlessItIsMoreRestricted(): void
    {
        $services = self::getWiki()->services;
        self::actAs($this->admin);
        foreach ([self::PICTURE => '@admins', self::RESTRICTED => $this->admin] as $tag => $acl) {
            $services->get(PageManager::class)->save($tag, ['original_filename' => 'a.png', 'stored_filename' => 'a.png', 'uploaded_from' => self::PAGE], '', true, null, PageType::FILE);
            $services->get(AclService::class)->save($tag, 'read', $acl);
        }
        self::actAs(null);
        $this->assertFalse($this->reads(self::PICTURE));

        $this->hold([$this->link()]);

        $this->assertTrue($this->reads(self::PICTURE));
        $this->assertFalse($this->reads(self::RESTRICTED));
    }

    public function testListingsIgnoreLinks(): void
    {
        $this->hold([$this->link()]);
        $filter = self::getWiki()->services->get(AclService::class)->readableTagFilter('tag');
        $db = self::getWiki()->services->get(\YesWiki\Kernel\Service\DbService::class);

        $this->assertFalse($filter->isEmpty());
        $this->assertSame([], $db->loadAll(
            'SELECT tag FROM ' . $db->prefixTable('pages') . " WHERE latest = 'Y' AND tag = ? AND " . $filter->sql,
            [self::PAGE, ...$filter->params]
        ));
    }

    private function links(): ShareLinks
    {
        return self::getWiki()->services->get(ShareLinks::class);
    }

    private function linksAt(MockClock $clock): ShareLinks
    {
        $services = self::getWiki()->services;

        return new ShareLinks(
            $services->get(TripleStore::class),
            $services->get(SignedTokens::class),
            $services->get(CurrentRequest::class),
            $services->get(WikiCookies::class),
            $services->get(PersonalResponse::class),
            $services->get(UrlFormatter::class),
            $services->get(Journal::class),
            $services->get(HibernationService::class),
            $services->get(AuthenticationService::class),
            $clock,
        );
    }

    /** @return array{string, string} the id and signature of a new one-week link */
    private function link(): array
    {
        $links = $this->links();

        return $this->tokenIn($links->address(self::PAGE, $links->create(self::PAGE, '', '1-week')['id']));
    }

    /** @return array{string, string} */
    private function tokenIn(string $address): array
    {
        if (preg_match('/share_link=([^.&]+)\.([^&]+)$/', $address, $found) !== 1) {
            $this->fail($address);
        }

        return [$found[1], urldecode($found[2])];
    }

    /** @param list<array{string, string}> $tokens becomes an anonymous visitor holding these links */
    private function hold(array $tokens): void
    {
        $cookies = [];
        foreach ($tokens as [$id, $signature]) {
            $cookies[ShareLinks::COOKIE_PREFIX . $id] = $signature;
        }
        self::getWiki()->services->get(CurrentRequest::class)->replace(Request::create('/', 'GET', [], $cookies));
        self::actAs(null);
    }

    private function reads(string $tag): bool
    {
        return self::getWiki()->services->get(AclService::class)->hasAccess('read', $tag);
    }
}
