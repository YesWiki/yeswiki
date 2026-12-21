<?php

namespace YesWiki\Test\Federation;

use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use YesWiki\Content\Service\SemanticTransformer;
use YesWiki\Federation\Message\DeliverActivity;
use YesWiki\Federation\Message\DeliverActivityHandler;
use YesWiki\Federation\Service\ActivityPubInbox;
use YesWiki\Federation\Service\ActivityPubKeyStore;
use YesWiki\Federation\Service\ActivityPubLog;
use YesWiki\Federation\Service\ActivityPubProfiles;
use YesWiki\Federation\Service\ActivityPubService;
use YesWiki\Federation\Service\HttpSignatureService;
use YesWiki\Files\Service\Storage;
use YesWiki\Kernel\Service\KeyPairGenerator;
use YesWiki\Kernel\Service\SsrfUrlValidator;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Render\Service\PublicSite;

require_once 'tests/YesWikiTestCase.php';
require_once 'src/constants.php';
require_once 'tests/src/Federation/RecordingBus.php';
require_once 'tests/src/Federation/RecordingJournal.php';

/** A form's actor: its profile and key, the follows it sends and receives, and what it tells its followers. */
class ActivityPubServiceTest extends TestCase
{
    private const US = 'https://us.example/actors/1';
    private const THEM = 'https://them.example/users/them';

    private string $root;
    /** @var list<array{resource: string, property: string, value: string}> */
    private array $triples = [];
    /** @var list<array{url: string, body: array<string, mixed>, headers: array<string, list<string>>, timeout: float|int, max_duration: float|int}> */
    private array $posted = [];
    /** @var list<string> */
    private array $unreachable = [];
    /** @var array<string, mixed> */
    private array $profile = ['username' => 'agenda'];

    /** @var array<string, mixed> what the entry's object holds besides its id and type */
    private array $note = [];

    private RecordingJournal $journal;

    /** What was sent to the queue instead of being posted. */
    private RecordingBus $bus;

    private string $baseUrl = 'https://us.example/?';

    private string $publicUrl = '';

    /** @var list<string> addresses the static site does not serve yet */
    private array $notExported = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/yeswiki-activitypub-' . bin2hex(random_bytes(4));
        $this->journal = new RecordingJournal();
        $this->bus = new RecordingBus();
    }

    protected function tearDown(): void
    {
        Storage::rootedAt($this->root)->deleteDirectory(ActivityPubKeyStore::DIRECTORY);
        foreach (['/private/keys', '/private', ''] as $directory) {
            @rmdir($this->root . $directory);
        }
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'id' => '1',
            'label' => 'Agenda',
            'description' => "Les événements du collectif.\nVoir https://us.example/",
            'activitypub_enable' => '1',
            'activitypub' => $this->profile,
        ];
    }

    private function service(): ActivityPubService
    {
        $tripleStore = $this->createStub(TripleStore::class);
        $tripleStore->method('getMatching')->willReturnCallback(
            fn ($resource, $property) => array_values(array_filter(
                $this->triples,
                fn ($t) => ($resource === null || $t['resource'] === $resource) && $t['property'] === $property
            ))
        );
        $tripleStore->method('create')->willReturnCallback(function ($resource, $property, $value) {
            $this->triples[] = ['resource' => $resource, 'property' => $property, 'value' => $value];

            return 0;
        });
        $tripleStore->method('delete')->willReturnCallback(function ($resource, $property, $value) {
            $this->triples = array_values(array_filter(
                $this->triples,
                fn ($t) => !($t['resource'] === $resource && $t['property'] === $property && ($value === null || $t['value'] === $value))
            ));

            return true;
        });

        $params = new ParameterBag(['base_url' => $this->baseUrl, 'public_url' => $this->publicUrl]);

        $semanticTransformer = $this->createStub(SemanticTransformer::class);
        $semanticTransformer->method('convertToSemanticData')->willReturn($this->note + ['@context' => 'x', 'id' => 'https://us.example/?Fiche', 'type' => 'Note']);

        $client = new MockHttpClient(function ($method, $url, $options) {
            if ($method === 'HEAD') {
                return new MockResponse('', ['http_code' => in_array($url, $this->notExported, true) ? 404 : 200]);
            }
            if ($method === 'GET') {
                if (in_array($url, $this->unreachable, true)) {
                    return new MockResponse('', ['http_code' => 500]);
                }

                return new MockResponse((string)json_encode(['id' => $url, 'inbox' => $url . '/inbox']));
            }
            $this->posted[] = ['url' => $url, 'body' => json_decode($options['body'], true), 'headers' => $options['normalized_headers'], 'timeout' => $options['timeout'], 'max_duration' => $options['max_duration']];

            return new MockResponse('', ['http_code' => 202]);
        });

        $httpSignatureService = new HttpSignatureService($this->createStub(SsrfUrlValidator::class));
        (new \ReflectionProperty($httpSignatureService, 'httpClient'))->setValue($httpSignatureService, $client);

        $service = new ActivityPubService(
            $httpSignatureService,
            $semanticTransformer,
            $tripleStore,
            $this->createStub(SsrfUrlValidator::class),
            new ActivityPubKeyStore(Storage::rootedAt($this->root), new KeyPairGenerator()),
            new ActivityPubProfiles($this->createStub(ContainerInterface::class)),
            new ActivityPubLog(new ParameterBag(['activitypub_log' => true]), $this->journal),
            $this->bus,
            new PublicSite($params),
        );
        (new \ReflectionProperty($service, 'httpClient'))->setValue($service, $client);

        return $service;
    }

    /** What a pass of the queue would do with the deliveries sent to it: each one posted, the way the handler does, a failing one only logged. */
    private function deliverQueued(): void
    {
        $handler = new DeliverActivityHandler($this->service());
        foreach ($this->bus->messages as $message) {
            if (!$message instanceof DeliverActivity) {
                continue;
            }
            try {
                $handler($message);
            } catch (\Throwable) {
            }
        }
        $this->bus->messages = [];
    }

    public function testTheActorDeclaresTheSecurityContextItsKeyNeeds(): void
    {
        $actor = $this->service()->getActor($this->form());

        $this->assertContains('https://w3id.org/security/v1', $actor['@context']);
        $this->assertSame(self::US . '#main-key', $actor['publicKey']['id']);
    }

    public function testTheKeyIsGeneratedOnceInProtectedStorageAndMatchesTheActor(): void
    {
        $service = $this->service();

        $actor = $service->getActor($this->form());
        $signer = $service->signer($this->form());

        $this->assertNotNull($signer);
        $this->assertFileExists($this->root . '/' . ActivityPubKeyStore::DIRECTORY . '/1.pem');
        $key = openssl_pkey_get_private($signer['privateKey']);
        $this->assertNotFalse($key);
        $this->assertSame((openssl_pkey_get_details($key) ?: [])['key'] ?? null, $actor['publicKey']['publicKeyPem']);
        $this->assertSame($actor['publicKey']['publicKeyPem'], $this->service()->getActor($this->form())['publicKey']['publicKeyPem']);
    }

    public function testAFormIdCannotReachOutsideTheKeyDirectory(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid ActivityPub account');

        $this->service()->signer($this->form(['id' => '../signing']));
    }

    public function testAFormWithoutUsernameHasNoActor(): void
    {
        $this->profile = [];

        $this->assertFalse($this->service()->hasActor($this->form()));
        $this->assertNull($this->service()->signer($this->form()));
    }

    public function testADisabledFormHasNoActorEvenWithAUsername(): void
    {
        $this->assertFalse($this->service()->hasActor($this->form(['activitypub_enable' => '0'])));
    }

    public function testChangingTheUsernameKeepsTheKey(): void
    {
        $before = $this->service()->getActor($this->form());
        $this->profile['username'] = 'evenements';
        $after = $this->service()->getActor($this->form());

        $this->assertSame('evenements', $after['preferredUsername']);
        $this->assertSame($before['publicKey']['publicKeyPem'], $after['publicKey']['publicKeyPem']);
    }

    public function testTheActorShowsItsProfile(): void
    {
        $this->profile = [
            'username' => 'agenda',
            'icon' => 'files/Logo.png',
            'image' => 'https://cdn.example/banner.jpg',
            'fields' => ['Site' => 'https://us.example/', 'Empty' => '', 'Contact' => 'agenda@us.example'],
        ];

        $actor = $this->service()->getActor($this->form());

        $this->assertSame(['type' => 'Image', 'url' => 'https://us.example/files/Logo.png', 'mediaType' => 'image/png'], $actor['icon']);
        $this->assertSame('https://cdn.example/banner.jpg', $actor['image']['url']);
        $this->assertSame(['Site', 'Contact'], array_column($actor['attachment'], 'name'));
        $this->assertStringContainsString('<a href="https://us.example/"', $actor['attachment'][0]['value']);
        $this->assertSame('https://us.example/', $actor['url']);
    }

    public function testTheProfileSummaryReplacesTheDescription(): void
    {
        $this->profile = ['username' => 'agenda', 'summary' => 'Agenda des rencontres'];

        $this->assertSame('<p>Agenda des rencontres</p>', $this->service()->getActor($this->form())['summary']);
    }

    public function testTheSummaryFallsBackToTheFormDescription(): void
    {
        $actor = $this->service()->getActor($this->form());

        $this->assertStringStartsWith('<p>Les événements du collectif.<br>', $actor['summary']);
        $this->assertArrayNotHasKey('icon', $actor);
        $this->assertArrayNotHasKey('attachment', $actor);
    }

    public function testEachFollowHasItsOwnIdAndOnlyItsAcceptCounts(): void
    {
        $service = $this->service();

        $service->follow($this->form(), self::THEM);
        $first = $this->posted[0]['body']['id'];
        $service->follow($this->form(), self::THEM);
        $second = $this->posted[1]['body']['id'];

        $this->assertNotSame($first, $second);
        $this->assertSame([self::THEM], $service->getPendingFollowing($this->form()));
        $this->assertFalse($service->acceptFollow($this->form(), self::THEM, $first));
        $this->assertTrue($service->acceptFollow($this->form(), self::THEM, $second));
        $this->assertSame([self::THEM], $service->getFollowing($this->form()));
        $this->assertSame([], $service->getPendingFollowing($this->form()));
    }

    public function testUnfollowUndoesTheFollowThatWasSent(): void
    {
        $service = $this->service();
        $service->follow($this->form(), self::THEM);
        $followId = $this->posted[0]['body']['id'];

        $service->unfollow($this->form(), self::THEM);

        $this->assertSame('Undo', $this->posted[1]['body']['type']);
        $this->assertSame($followId, $this->posted[1]['body']['object']['id']);
    }

    public function testDeliveriesAreSignedOverTheirBody(): void
    {
        $this->service()->follow($this->form(), self::THEM);

        $headers = $this->posted[0]['headers'];
        $this->assertStringContainsString('headers="(request-target) host date digest content-type"', $headers['signature'][0]);
        $this->assertSame('Content-Type: application/activity+json', $headers['content-type'][0]);
    }

    public function testEachFollowerIsItsOwnMessageSoADeadOnesDeliveryFailsAloneAndTheLiveOneIsPosted(): void
    {
        $this->triples[] = ['resource' => self::US . '/followers', 'property' => ActivityPubService::$AS_PREFIX . 'items', 'value' => 'https://down.example/users/a'];
        $this->triples[] = ['resource' => self::US . '/followers', 'property' => ActivityPubService::$AS_PREFIX . 'items', 'value' => self::THEM];
        $this->unreachable[] = 'https://down.example/users/a';

        $this->service()->notifyFollowers($this->form(), ['tag' => 'Fiche'], 'Create');
        $this->deliverQueued();

        $this->assertCount(1, $this->posted);
        $activity = $this->posted[0]['body'];
        $this->assertSame([ActivityPubService::PUBLIC], $activity['to']);
        $this->assertSame(self::US, $activity['object']['attributedTo']);
        $this->assertArrayNotHasKey('@context', $activity['object']);
    }

    public function testAFollowIsAcceptedAtOnceWithItsOwnId(): void
    {
        $service = $this->service();

        $service->receiveFollow($this->form(), ['type' => 'Follow', 'id' => self::THEM . '#follows/1', 'actor' => self::THEM, 'object' => self::US]);

        $this->assertSame('Accept', $this->posted[0]['body']['type']);
        $this->assertSame(self::THEM . '#follows/1', $this->posted[0]['body']['object']['id']);
        $this->assertSame(self::US, $this->posted[0]['body']['object']['object']);
        $this->assertSame([self::THEM], $service->getFollowers($this->form()));
        $this->assertSame([], $service->getFollowRequests($this->form()));
    }

    public function testAFollowWhoseAcceptCannotBeDeliveredStaysARequest(): void
    {
        $this->unreachable[] = self::THEM;
        $service = $this->service();

        $service->receiveFollow($this->form(), ['type' => 'Follow', 'id' => self::THEM . '#follows/1', 'actor' => self::THEM, 'object' => self::US]);

        $this->assertSame([], $service->getFollowers($this->form()));
        $this->assertSame([self::THEM], $service->getFollowRequests($this->form()));
    }

    public function testAFollowWaitsWhenTheProfileApprovesFollowersByHand(): void
    {
        $this->profile['approve_followers'] = true;
        $service = $this->service();

        $service->receiveFollow($this->form(), ['type' => 'Follow', 'id' => self::THEM . '#follows/1', 'actor' => self::THEM, 'object' => self::US]);

        $this->assertCount(0, $this->posted);
        $this->assertTrue($service->getActor($this->form())['manuallyApprovesFollowers']);
        $this->assertSame([self::THEM], $service->getFollowRequests($this->form()));

        $service->acceptFollower($this->form(), self::THEM);

        $this->assertSame(self::THEM . '#follows/1', $this->posted[0]['body']['object']['id']);
        $this->assertSame([self::THEM], $service->getFollowers($this->form()));
        $this->assertSame([], $service->getFollowRequests($this->form()));
    }

    public function testARefusedRequestIsRejectedWithItsOwnId(): void
    {
        $this->profile['approve_followers'] = true;
        $service = $this->service();
        $service->receiveFollow($this->form(), ['type' => 'Follow', 'id' => self::THEM . '#follows/1', 'actor' => self::THEM, 'object' => self::US]);

        $service->rejectFollower($this->form(), self::THEM);

        $this->assertSame('Reject', $this->posted[0]['body']['type']);
        $this->assertSame(self::THEM . '#follows/1', $this->posted[0]['body']['object']['id']);
        $this->assertSame([], $service->getFollowRequests($this->form()));
    }

    public function testAnUndoneFollowLeavesNoRequestBehind(): void
    {
        $this->profile['approve_followers'] = true;
        $service = $this->service();
        $service->receiveFollow($this->form(), ['type' => 'Follow', 'id' => self::THEM . '#follows/1', 'actor' => self::THEM, 'object' => self::US]);

        $service->undoFollow($this->form(), self::THEM);

        $this->assertSame([], $service->getFollowRequests($this->form()));
        $this->assertSame([], $service->getFollowers($this->form()));
    }

    public function testTheActorIsAnApplicationAsMastodonAndMobilizonExpect(): void
    {
        $this->assertSame('Application', $this->service()->getActor($this->form())['type']);
    }

    public function testEveryDeliveryIsLoggedWithTheAnswerItGot(): void
    {
        $this->triples[] = ['resource' => self::US . '/followers', 'property' => ActivityPubService::$AS_PREFIX . 'items', 'value' => 'https://down.example/users/a'];
        $this->triples[] = ['resource' => self::US . '/followers', 'property' => ActivityPubService::$AS_PREFIX . 'items', 'value' => self::THEM];
        $this->unreachable[] = 'https://down.example/users/a';

        $this->service()->notifyFollowers($this->form(), ['tag' => 'Fiche'], 'Create');
        $this->deliverQueued();

        $records = array_column($this->journal->records, 'context');
        $byPeer = array_column($records, null, 'peer');
        $this->assertSame('activitypub.delivered', $byPeer[self::THEM]['action']);
        $this->assertSame(202, $byPeer[self::THEM]['status']);
        $this->assertSame('Create', $byPeer[self::THEM]['activity']['type']);
        $this->assertSame('activitypub.delivery_failed', $byPeer['https://down.example/users/a']['action']);
        $this->assertStringContainsString('500', $byPeer['https://down.example/users/a']['error']);
    }

    public function testADeletionIsSentAsATombstoneSoTheReceiverChecksTheObjectIsGone(): void
    {
        $this->triples[] = ['resource' => self::US . '/followers', 'property' => ActivityPubService::$AS_PREFIX . 'items', 'value' => self::THEM];

        $this->service()->notifyFollowers($this->form(), ['tag' => 'Fiche'], 'Delete');
        $this->deliverQueued();

        $this->assertSame('Delete', $this->posted[0]['body']['type']);
        $this->assertSame(['id' => 'https://us.example/?Fiche', 'type' => 'Tombstone', 'formerType' => 'Note'], $this->posted[0]['body']['object']);
    }

    public function testFollowersAreToldWhenTheProfileChanges(): void
    {
        $this->triples[] = ['resource' => self::US . '/followers', 'property' => ActivityPubService::$AS_PREFIX . 'items', 'value' => self::THEM];
        $this->profile['icon'] = 'https://us.example/files/avatar.png';
        $service = $this->service();

        $service->announceProfile($this->form());
        $this->deliverQueued();

        $activity = $this->posted[0]['body'];
        $actor = $service->getActor($this->form());
        $this->assertSame('Update', $activity['type']);
        $this->assertSame($actor['@context'], $activity['@context']);
        $this->assertSame(self::US, $activity['object']['id']);
        $this->assertSame('https://us.example/files/avatar.png', $activity['object']['icon']['url']);
        $this->assertArrayNotHasKey('@context', $activity['object']);
        $this->assertSame([ActivityPubService::PUBLIC], $activity['to']);
    }

    /** @return list<string> the tags published among a local, a mirrored, a read-only and an RSS entry */
    private function publishedTags(): array
    {
        $this->triples = [
            ['resource' => 'Mirrored', 'property' => ActivityPubInbox::REMOTE_ACTOR_URI, 'value' => self::THEM],
            ['resource' => 'Mirrored', 'property' => TripleStore::SOURCE_URL_URI, 'value' => 'https://them.example/notes/1'],
            ['resource' => 'JustReceived', 'property' => TripleStore::SOURCE_URL_URI, 'value' => 'https://them.example/notes/2'],
            ['resource' => 'Rss', 'property' => TripleStore::SOURCE_URL_URI, 'value' => 'https://news.example/article'],
        ];
        $entries = [['tag' => 'Local'], ['tag' => 'Mirrored'], ['tag' => 'JustReceived', 'read-only' => 1], ['tag' => 'Rss']];
        $service = $this->service();
        $published = array_column($service->publishedEntries($this->form(), $entries), 'tag');
        $oneByOne = array_values(array_filter($entries, fn ($entry) => $service->publishes($this->form(), $entry)));
        $this->assertSame($published, array_column($oneByOne, 'tag'));

        return $published;
    }

    public function testImportedEntriesAreNotPublishedByDefault(): void
    {
        $this->assertSame(['Local'], $this->publishedTags());
    }

    public function testSharingImportsStillLeavesOutFediversePosts(): void
    {
        $this->profile['share_imported'] = true;

        $this->assertSame(['Local', 'Rss'], $this->publishedTags());
    }

    public function testADeletedImportStaysUnannouncedOnceItsSourceIsGone(): void
    {
        $this->assertFalse($this->service()->publishes($this->form(), ['tag' => 'Gone'], true));
        $this->assertTrue($this->service()->publishes($this->form(), ['tag' => 'Gone'], false));
    }

    public function testAFormWithoutActorPublishesNoEntry(): void
    {
        $this->assertFalse($this->service()->publishes($this->form(['activitypub_enable' => '0']), ['tag' => 'Local']));
    }

    public function testAFormWithoutActorAnnouncesNothing(): void
    {
        $this->triples[] = ['resource' => self::US . '/followers', 'property' => ActivityPubService::$AS_PREFIX . 'items', 'value' => self::THEM];
        $this->profile = [];

        $this->service()->announceProfile($this->form());
        $this->deliverQueued();

        $this->assertSame([], $this->posted);
    }

    public function testDeliveriesCarryTheClientTimeouts(): void
    {
        $this->triples[] = ['resource' => self::US . '/followers', 'property' => ActivityPubService::$AS_PREFIX . 'items', 'value' => self::THEM];

        $this->service()->notifyFollowers($this->form(), ['tag' => 'Fiche'], 'Create');
        $this->deliverQueued();

        $this->assertSame(HttpSignatureService::TIMEOUT, (int)$this->posted[0]['timeout']);
        $this->assertSame(HttpSignatureService::MAX_DURATION, (int)$this->posted[0]['max_duration']);
    }

    public function testTheRoutesToCheckAreTheOnesOtherServersAsk(): void
    {
        $this->assertSame([
            'atDomainRoot' => true,
            'webfinger' => 'https://us.example/.well-known/webfinger?resource=acct%3Aagenda%40us.example',
            'actor' => self::US,
        ], $this->service()->routesToCheck($this->form()));
    }

    public function testAWikiInASubfolderIsNotAtTheDomainRoot(): void
    {
        $this->baseUrl = 'https://us.example/wiki/?';

        $this->assertFalse($this->service()->routesToCheck($this->form())['atDomainRoot']);
    }

    public function testAWikiPublishedAsAStaticSiteIsOnlyKnownByThatSite(): void
    {
        $this->baseUrl = 'https://wiki.example/?';
        $this->publicUrl = 'https://us.example';
        $this->profile = ['username' => 'agenda', 'summary' => 'Voir https://wiki.example/?Autre', 'icon' => 'files/logo.png', 'fields' => ['Site' => 'https://wiki.example/']];
        $this->note = [
            'id' => 'https://wiki.example/?Fiche',
            'content' => '<a href="https://wiki.example/?Autre">ici</a>',
            'attachment' => [['type' => 'Image', 'url' => 'https://wiki.example/files/a.png']],
        ];
        $service = $this->service();
        $actor = $service->getActor($this->form());
        $object = $service->entryObject($this->form(), ['tag' => 'Fiche']);

        $this->assertSame(self::US, $actor['id']);
        $this->assertSame('@agenda@us.example', $service->handle($this->form()));
        $this->assertSame('us.example', $service->hostSignedFor($this->form()));
        $this->assertSame('https://us.example/files/logo.png', $actor['icon']['url']);
        $this->assertSame('https://us.example/files/a.png', $object['attachment'][0]['url']);
        $this->assertStringContainsString('href="https://us.example/Autre/"', $object['content']);
        $this->assertStringNotContainsString('wiki.example', (string)json_encode([$actor, $object], JSON_UNESCAPED_SLASHES));
    }

    public function testAnEntryWaitsForTheStaticSiteToServeItAndItsImage(): void
    {
        $this->publicUrl = 'https://us.example';
        $this->note = ['attachment' => [['type' => 'Image', 'url' => 'https://us.example/files/a.png']]];
        $this->notExported = ['https://us.example/files/a.png'];
        $service = $this->service();
        $service->addFollower($this->form(), self::THEM);
        $service->notifyFollowers($this->form(), ['tag' => 'Fiche'], 'Create');
        $queued = $this->bus->messages;

        $this->deliverQueued();
        $this->assertSame([], $this->posted);

        $this->notExported = [];
        $this->bus->messages = $queued;
        $this->deliverQueued();
        $this->assertCount(1, $this->posted);
    }

    public function testADeletionDoesNotWaitForTheStaticSite(): void
    {
        $this->publicUrl = 'https://us.example';
        $this->notExported = ['https://us.example/Fiche/'];
        $service = $this->service();
        $service->addFollower($this->form(), self::THEM);
        $service->notifyFollowers($this->form(), ['tag' => 'Fiche'], 'Delete');
        $this->deliverQueued();

        $this->assertSame('Tombstone', $this->posted[0]['body']['object']['type']);
    }
}
