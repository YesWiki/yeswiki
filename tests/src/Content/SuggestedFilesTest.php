<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use YesWiki\Content\Api\FileApiController;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\ProposedEntries;
use YesWiki\Content\Service\SuggestedFiles;
use YesWiki\Content\Service\SuggestionReview;
use YesWiki\Content\Service\Suggestions;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Test\Core\SuggestionFixtures;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';
require_once 'tests/SuggestionFixtures.php';

/** A file sent with a suggestion or a proposed entry is seen by its sender and by whoever decides, until the decision. */
#[CoversClass(SuggestedFiles::class)]
class SuggestedFilesTest extends YesWikiTestCase
{
    use SuggestionFixtures;

    private const PAGE = 'SuggestTestFilesPage';
    private const FORM = '999954';

    protected function setUp(): void
    {
        parent::setUp();
        self::actAs(self::adminName());
        $this->createPeople();
        $this->createPage(self::PAGE, [PageBody::CONTENT => 'depart']);
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        parent::tearDown();
    }

    public function testOnlyTheSenderAndTheReviewerSeeAWaitingFile(): void
    {
        $file = $this->sendAndSuggest();

        $this->assertSame([true, true, false, false], $this->seenBy($file));
        self::actAs(self::adminName());
        $listed = json_decode((string)self::service(FileApiController::class)->getFiles(Request::create('/api/files'))->getContent(), true);
        $this->assertStringNotContainsString('"' . $file . '"', (string)json_encode($listed));
    }

    public function testAFileNotYetInTheSuggestionIsTheSendersOnly(): void
    {
        $this->assertSame([true, false, false, false], $this->seenBy($this->upload(self::BOB)));
    }

    public function testAcceptingOpensTheFileAtTheSameAddress(): void
    {
        $file = $this->sendAndSuggest();

        $this->assertSame(SuggestionReview::ACCEPTED, $this->decide(['content']));

        $this->assertSame([true, true, true, true], $this->seenBy($file));
        $this->assertNull(self::service(SuggestedFiles::class)->waiting($file));
    }

    public function testRefusingDeletesTheFile(): void
    {
        $file = $this->sendAndSuggest();

        $this->assertSame(SuggestionReview::REFUSED, $this->decide([]));

        $this->assertSame([], $this->row($file));
        $this->assertSame([], $this->triples(SuggestedFiles::PROPERTY, $file));
    }

    public function testWithdrawingDeletesTheFile(): void
    {
        $file = $this->sendAndSuggest();
        self::service(Suggestions::class)->withdraw(self::PAGE);

        $this->assertSame([], $this->row($file));
    }

    public function testSomebodyWhoMayNotSuggestSendsNothing(): void
    {
        foreach ([null, self::CAROL] as $person) {
            self::service(\YesWiki\Identity\Service\AclService::class)->save(self::PAGE, 'suggest', self::BOB);
            try {
                $this->upload($person);
                $this->fail('the upload was accepted');
            } catch (AccessDeniedHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testThePurgeDeletesOldFilesNothingMentions(): void
    {
        $forgotten = $this->upload(self::BOB);
        $recent = $this->upload(self::BOB);
        $used = $this->sendAndSuggest();
        $this->age($forgotten);
        $this->age($used);

        self::service(Suggestions::class)->purgeFiles();

        $this->assertSame([], $this->row($forgotten));
        $this->assertNotSame([], $this->row($recent));
        $this->assertNotSame([], $this->row($used));
    }

    public function testAProposedEntrysFileFollowsItsDecision(): void
    {
        self::actAs(self::adminName());
        $form = $this->createForm(self::FORM, [
            ['type' => 'texte', 'name' => 'bf_titre', 'label' => 'Titre'],
            ['type' => 'fichier', 'name' => 'bf_doc', 'label' => 'Document'],
        ], ['create_access' => '@admins', 'propose_access' => '+']);
        $proposals = self::service(ProposedEntries::class);
        foreach (['accept', 'refuse'] as $decision) {
            $file = $this->upload(self::BOB, ProposedEntries::fileHolder(self::FORM));
            $proposals->save($form, ['bf_titre' => 'Suggest test file', 'fichierbf_doc_url' => $this->address($file)]);
            $id = $proposals->mine()[0]['id'];
            $this->assertSame([true, false, false, false], $this->seenBy($file));
            self::actAs(self::adminName());
            $this->assertTrue($proposals->maySeeFile($file, self::service(SuggestedFiles::class)->waiting($file) ?? ['on' => '', 'by' => '', 'at' => 0]));

            if ($decision === 'refuse') {
                $proposals->refuse($id, 1, '');
                $this->assertSame([], $this->row($file));
                continue;
            }
            $proposals->accept($id, 1, [], '');
            $entry = (string)($proposals->closed($id)['entry'] ?? '');
            $this->tags[] = $entry;
            $this->assertSame($this->address($file), $this->stored($entry)['fichierbf_doc'] ?? null);
            $this->assertSame([true, true, true, true], $this->seenBy($file));
        }
    }

    private function address(string $file): string
    {
        return self::service(\YesWiki\Kernel\Service\UrlFormatter::class)->href('', 'api/files/' . $file . '/download', null, false);
    }

    private function upload(?string $by, string $waitsFor = '1'): string
    {
        self::actAs($by);
        $picture = self::picture();
        $request = Request::create('/api/files', 'POST', ['pageTag' => self::PAGE, 'suggesting' => $waitsFor]);
        $request->files->set('upFile', new UploadedFile($picture, 'suggest-test.png', 'image/png', null, true));
        try {
            return (string)json_decode((string)self::service(FileApiController::class)->uploadFile($request)->getContent(), true)['tag'];
        } finally {
            @unlink($picture);
        }
    }

    private function sendAndSuggest(): string
    {
        $file = $this->upload(self::BOB);
        $page = self::service(PageManager::class)->getOne(self::PAGE, null, false, true) ?? [];
        self::service(Suggestions::class)->save(self::PAGE, $page['body'], [PageBody::CONTENT => '![](' . $this->address($file) . ')'] + $page['body'], (int)$page['id']);

        return $file;
    }

    /** @param list<string> $ticked */
    private function decide(array $ticked): string
    {
        self::actAs(self::ALICE);
        $suggestion = self::service(Suggestions::class)->of(self::PAGE)[0];

        return self::service(SuggestionReview::class)->decide(self::PAGE, $suggestion['id'], $suggestion['version'], (int)$this->row(self::PAGE)['id'], $ticked, [], '');
    }

    /** @return list<bool> whether Bob, Alice, Carol and a visitor download it */
    private function seenBy(string $file): array
    {
        return array_map(function (?string $person) use ($file): bool {
            self::actAs($person);
            try {
                return self::service(FileApiController::class)->downloadFile(Request::create('/api/files/' . $file . '/download'), $file)->getStatusCode() === 200;
            } catch (AccessDeniedHttpException) {
                return false;
            }
        }, [self::BOB, self::ALICE, self::CAROL, null]);
    }

    private function age(string $file): void
    {
        $triples = self::service(TripleStore::class);
        $value = $this->triples(SuggestedFiles::PROPERTY, $file)[0];
        $triples->update($file, SuggestedFiles::PROPERTY, $value, (string)json_encode(['at' => time() - 200000] + json_decode($value, true)), '', '');
    }
}
