<?php

namespace YesWiki\Test\Core\Controller;

use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Depends;
use YesWiki\Admin\Controller\WebhooksController;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Kernel\Entity\Event;
use YesWiki\Kernel\Service\EventDispatcher;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * Ticket 20 (webhooks absorbed into core): the controller must be registered in the container, subscribed to the same comment/entry events as the old extension (and nothing more — no form/user events, per the ticket's scope), and read subscriptions from the triple store unchanged.
 */
#[CoversMethod(WebhooksController::class, 'getSubscribedEvents')]
#[CoversMethod(WebhooksController::class, 'get_all_webhooks')]
#[CoversMethod(WebhooksController::class, 'formWebhooks')]
#[CoversMethod(WebhooksController::class, 'saveFormWebhooks')]
#[CoversMethod(WebhooksController::class, 'formWebhookError')]
#[CoversMethod(WebhooksController::class, 'forgetFormWebhooks')]
#[CoversMethod(WebhooksController::class, 'formBot')]
#[CoversMethod(WebhooksController::class, 'saveFormBot')]
#[CoversMethod(WebhooksController::class, 'botFor')]
#[CoversMethod(WebhooksController::class, 'formBotError')]
#[CoversMethod(WebhooksController::class, 'globalWebhooks')]
#[CoversMethod(WebhooksController::class, 'saveGlobalWebhooks')]
#[CoversMethod(WebhooksController::class, 'globalWebhookError')]
#[CoversMethod(WebhooksController::class, 'formWebhooksOverview')]
class WebhooksControllerTest extends YesWikiTestCase
{
    public function testWikiExisting(): YesWikiRuntime
    {
        $wiki = $this->getWiki();
        $this->assertTrue($wiki->services->has(WebhooksController::class));

        return $wiki;
    }

    #[Depends('testWikiExisting')]
    public function testSubscribedEventsUnchangedFromExtension(YesWikiRuntime $wiki): void
    {
        $events = WebhooksController::getSubscribedEvents();
        $this->assertSame([
            'comment.created' => 'sendCommentCreatedWebHook',
            'comment.updated' => 'sendCommentModifiedWebHook',
            'comment.deleted' => 'sendCommentDeletedWebHook',
            'entry.created' => 'sendEntryCreatedWebHook',
            'entry.updated' => 'sendEntryModifiedWebHook',
            'entry.deleted' => 'sendEntryDeletedWebHook',
            'form.deleted' => 'forgetFormWebhooks',
        ], $events, 'outgoing events must match the old extension exactly; form.deleted only drops the form\'s webhooks');
    }

    #[Depends('testWikiExisting')]
    public function testRegisteredAsEventSubscriber(YesWikiRuntime $wiki): void
    {
        $this->assertTrue($wiki->services->has(EventDispatcher::class));
        $dispatcher = $wiki->services->get(EventDispatcher::class);
        $listeners = $dispatcher->getListeners('entry.created');
        $found = false;
        foreach ($listeners as $listener) {
            if (is_array($listener) && $listener[0] instanceof WebhooksController) {
                $found = true;
            }
        }
        $this->assertTrue($found, 'WebhooksController must listen on entry.created');
    }

    #[Depends('testWikiExisting')]
    public function testNoWebhooksRegisteredReturnsEmptyList(YesWikiRuntime $wiki): void
    {
        $controller = $wiki->services->get(WebhooksController::class);
        $this->assertSame([], $controller->get_all_webhooks());
    }

    #[Depends('testWikiExisting')]
    public function testFormWebhooksAreSavedReadAndReplaced(YesWikiRuntime $wiki): void
    {
        $controller = $wiki->services->get(WebhooksController::class);
        $formId = 987654;

        try {
            $controller->saveFormWebhooks($formId, [
                ['format' => 'mattermost', 'url' => 'https://chat.example.org/hooks/abc'],
                ['format' => 'raw', 'url' => ''],
            ]);
            $this->assertSame([['format' => 'mattermost', 'url' => 'https://chat.example.org/hooks/abc']], $controller->formWebhooks($formId));
            $this->assertCount(1, $controller->get_all_webhooks($formId));

            $controller->saveFormWebhooks($formId, [['format' => 'slack', 'url' => 'https://hooks.example.org/x']]);
            $this->assertSame([['format' => 'slack', 'url' => 'https://hooks.example.org/x']], $controller->formWebhooks($formId));
            $this->assertSame([], $controller->formWebhooks($formId + 1));
        } finally {
            $controller->saveFormWebhooks($formId, []);
        }
        $this->assertSame([], $controller->get_all_webhooks());
    }

    #[Depends('testWikiExisting')]
    public function testFormWebhooksAreForgottenWhenTheFormIsDeleted(YesWikiRuntime $wiki): void
    {
        $controller = $wiki->services->get(WebhooksController::class);
        $formId = 987655;

        try {
            $controller->saveFormWebhooks($formId, [['format' => 'mattermost', 'url' => 'https://chat.example.org/hooks/abc']]);
            $controller->saveFormBot($formId, 'Robot', 'https://img.example.org/robot.png');
            $controller->forgetFormWebhooks(new Event(['id' => (string)$formId, 'data' => ['form_id' => (string)$formId, 'tag' => 'Gone']]));
            $this->assertSame([], $controller->formWebhooks($formId));
            $this->assertSame(['name' => '', 'icon' => ''], $controller->formBot($formId));
        } finally {
            $controller->saveFormWebhooks($formId, []);
            $controller->saveFormBot($formId, '', '');
        }
    }

    #[Depends('testWikiExisting')]
    public function testFormWebhookError(YesWikiRuntime $wiki): void
    {
        $controller = $wiki->services->get(WebhooksController::class);

        $this->assertNull($controller->formWebhookError(987656, [
            ['format' => 'mattermost', 'url' => 'https://chat.my-org.example/hooks/abc'],
            ['format' => 'raw', 'url' => ''],
        ]));
        $this->assertNotNull($controller->formWebhookError(987656, [['format' => 'mattermost', 'url' => 'javascript:alert(1)']]));
        $this->assertNotNull($controller->formWebhookError(987656, [['format' => 'nope', 'url' => 'https://chat.example.org/hooks/abc']]));
        $this->assertNotNull($controller->formWebhookError(987656, [['format' => 'activitypub', 'url' => 'https://chat.example.org/inbox']]));
    }

    #[Depends('testWikiExisting')]
    public function testFormBotIsSavedReadAndCleared(YesWikiRuntime $wiki): void
    {
        $controller = $wiki->services->get(WebhooksController::class);
        $formId = 987657;

        try {
            $this->assertSame(['name' => '', 'icon' => ''], $controller->formBot($formId));
            $controller->saveFormBot($formId, '  Robot  ', 'https://img.example.org/robot.png');
            $this->assertSame(['name' => 'Robot', 'icon' => 'https://img.example.org/robot.png'], $controller->formBot($formId));
            $this->assertSame(['name' => 'Robot', 'icon' => 'https://img.example.org/robot.png'], $controller->botFor($formId));
            $controller->saveFormBot($formId, 'Autre', '');
            $this->assertSame(['name' => 'Autre', 'icon' => ''], $controller->formBot($formId));
        } finally {
            $controller->saveFormBot($formId, '', '');
        }
        $this->assertSame(['name' => '', 'icon' => ''], $controller->formBot($formId));
    }

    #[Depends('testWikiExisting')]
    public function testBotFallsBackToTheWikiDefaults(YesWikiRuntime $wiki): void
    {
        $controller = $wiki->services->get(WebhooksController::class);
        $bot = $controller->botFor('comments');

        $this->assertSame($wiki->config['webhooks_bot_name'], $bot['name']);
        $this->assertStringEndsWith('/styles/webhooks/default-bot.png', $bot['icon']);
        $this->assertStringNotContainsString('?', $bot['icon']);
        $this->assertStringStartsWith('http', $bot['icon']);
    }

    #[Depends('testWikiExisting')]
    public function testFormBotError(YesWikiRuntime $wiki): void
    {
        $controller = $wiki->services->get(WebhooksController::class);

        $this->assertNull($controller->formBotError(''));
        $this->assertNull($controller->formBotError('https://ectoplasme.test/?api/files/robot/download&width=128&height=128&mode=crop'));
        $this->assertNotNull($controller->formBotError('javascript:alert(1)'));
        $this->assertNotNull($controller->formBotError('/relative.png'));
    }

    #[Depends('testWikiExisting')]
    public function testGlobalWebhooksAreSavedApartFromTheFormOnes(YesWikiRuntime $wiki): void
    {
        $controller = $wiki->services->get(WebhooksController::class);
        $formId = 987658;

        try {
            $controller->saveFormWebhooks($formId, [['format' => 'slack', 'url' => 'https://hooks.example.org/form']]);
            $controller->saveGlobalWebhooks([
                ['format' => 'mattermost', 'scope' => 'all', 'url' => 'https://chat.example.org/hooks/all'],
                ['format' => 'raw', 'scope' => 'comments', 'url' => 'https://example.org/comments'],
                ['format' => 'raw', 'scope' => 'all', 'url' => ''],
            ]);

            $this->assertSame([
                ['format' => 'mattermost', 'scope' => 'all', 'url' => 'https://chat.example.org/hooks/all'],
                ['format' => 'raw', 'scope' => 'comments', 'url' => 'https://example.org/comments'],
            ], $controller->globalWebhooks());
            $this->assertCount(2, $controller->get_all_webhooks($formId), 'a form gets its own webhook and the all-entries one');
            $this->assertCount(1, $controller->get_all_webhooks('comments'));

            $controller->saveGlobalWebhooks([]);
            $this->assertSame([], $controller->globalWebhooks());
            $this->assertSame([['format' => 'slack', 'url' => 'https://hooks.example.org/form']], $controller->formWebhooks($formId), 'saving the global ones leaves the form ones alone');
        } finally {
            $controller->saveGlobalWebhooks([]);
            $controller->saveFormWebhooks($formId, []);
        }
    }

    #[Depends('testWikiExisting')]
    public function testFormWebhooksOverviewListsEachFormWebhook(YesWikiRuntime $wiki): void
    {
        $controller = $wiki->services->get(WebhooksController::class);
        $formId = 987659;

        try {
            $controller->saveFormWebhooks($formId, [['format' => 'mattermost', 'url' => 'https://chat.example.org/hooks/f']]);
            $controller->saveGlobalWebhooks([['format' => 'raw', 'scope' => 'all', 'url' => 'https://example.org/all']]);

            $this->assertSame([
                ['formId' => $formId, 'label' => (string)$formId, 'format' => 'mattermost', 'url' => 'https://chat.example.org/hooks/f'],
            ], $controller->formWebhooksOverview());
        } finally {
            $controller->saveGlobalWebhooks([]);
            $controller->saveFormWebhooks($formId, []);
        }
    }

    #[Depends('testWikiExisting')]
    public function testGlobalWebhookError(YesWikiRuntime $wiki): void
    {
        $controller = $wiki->services->get(WebhooksController::class);

        $this->assertNull($controller->globalWebhookError([
            ['format' => 'mattermost', 'scope' => 'all', 'url' => 'https://chat.example.org/hooks/abc'],
            ['format' => 'raw', 'scope' => 'comments', 'url' => ''],
        ]));
        $this->assertNotNull($controller->globalWebhookError([['format' => 'mattermost', 'scope' => 'all', 'url' => 'ftp://example.org']]));
        $this->assertNotNull($controller->globalWebhookError([['format' => 'nope', 'scope' => 'all', 'url' => 'https://example.org']]));
        $this->assertNotNull($controller->globalWebhookError([['format' => 'raw', 'scope' => '12', 'url' => 'https://example.org']]));
        $this->assertNotNull($controller->globalWebhookError([['format' => 'activitypub', 'scope' => 'comments', 'url' => 'https://example.org/inbox']]));
    }
}
