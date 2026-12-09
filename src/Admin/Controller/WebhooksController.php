<?php

namespace YesWiki\Admin\Controller;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpClient\HttpClient;
use YesWiki\Content\Service\EntryManager;
use YesWiki\Content\Service\FormManager;
use YesWiki\Content\Service\SemanticTransformer;
use YesWiki\Federation\Service\ActivityPubProfiles;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Entity\Event;
use YesWiki\Kernel\Service\FlashMessages;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\TripleStore;
use YesWiki\Kernel\Service\UrlFormatter;

/**
 * Outgoing webhooks on comment and bazar-entry events (ticket 20, formerly the yeswiki-extension-webhooks repo).
 */
class WebhooksController extends YesWikiController implements EventSubscriberInterface
{
    public const WEBHOOKS_ACTION_CREATED_COMMENT = 'comment.created';
    public const WEBHOOKS_ACTION_MODIFIED_COMMENT = 'comment.updated';
    public const WEBHOOKS_ACTION_DELETED_COMMENT = 'comment.deleted';
    public const WEBHOOKS_ACTION_CREATED_ENTRY = 'entry.created';
    public const WEBHOOKS_ACTION_MODIFIED_ENTRY = 'entry.updated';
    public const WEBHOOKS_ACTION_DELETED_ENTRY = 'entry.deleted';

    public const ACTION_ADD = 'add';
    public const ACTION_EDIT = 'edit';
    public const ACTION_DELETE = 'delete';
    public const FORMAT_RAW = 'raw';
    public const FORMAT_ACTIVITYPUB = 'activitypub';
    public const FORMAT_MATTERMOST = 'mattermost';
    public const FORMAT_SLACK = 'slack';
    public const FORMAT_YESWIKI = 'yeswiki';
    public const VOCABULARY_WEBHOOK = 'http://yeswiki.net/_vocabulary/webhook';
    public const VOCABULARY_BOT = 'http://yeswiki.net/_vocabulary/webhook-bot';
    public const ACTIVITYPUB_PUBLIC_URI = 'https://www.w3.org/ns/activitystreams#Public';

    protected AclService $aclService;

    protected ?bool $debugMode;

    protected EntryManager $entryManager;
    protected FormManager $formManager;
    protected ParameterBagInterface $params;
    protected SemanticTransformer $semanticTransformer;
    protected TripleStore $tripleStore;
    protected UserManager $userManager;

    protected ContainerInterface $container;

    public function __construct(
        ContainerInterface $container,
        AclService $aclService,
        EntryManager $entryManager,
        FormManager $formManager,
        ParameterBagInterface $params,
        SemanticTransformer $semanticTransformer,
        TripleStore $tripleStore,
        UserManager $userManager
    ) {
        $this->container = $container;
        $this->aclService = $aclService;
        $this->entryManager = $entryManager;
        $this->formManager = $formManager;
        $this->params = $params;
        $this->semanticTransformer = $semanticTransformer;
        $this->tripleStore = $tripleStore;
        $this->userManager = $userManager;
        $this->debugMode = null;
    }

    public static function getSubscribedEvents()
    {
        return [
            self::WEBHOOKS_ACTION_CREATED_COMMENT => 'sendCommentCreatedWebHook',
            self::WEBHOOKS_ACTION_MODIFIED_COMMENT => 'sendCommentModifiedWebHook',
            self::WEBHOOKS_ACTION_DELETED_COMMENT => 'sendCommentDeletedWebHook',
            self::WEBHOOKS_ACTION_CREATED_ENTRY => 'sendEntryCreatedWebHook',
            self::WEBHOOKS_ACTION_MODIFIED_ENTRY => 'sendEntryModifiedWebHook',
            self::WEBHOOKS_ACTION_DELETED_ENTRY => 'sendEntryDeletedWebHook',
            'form.deleted' => 'forgetFormWebhooks',
        ];
    }

    /** @return array<string, string> each format a webhook can be sent in, with its label's translation key */
    public function formats(): array
    {
        return (array)$this->params->get('webhooks_formats');
    }

    /** @return list<array{format: string, url: string}> the webhooks that watch exactly this form */
    public function formWebhooks(int $formId): array
    {
        $webhooks = [];
        foreach ($this->webhookTriples() as $triple) {
            if (($triple['webhook']['form'] ?? null) === $formId) {
                $webhooks[] = ['format' => (string)$triple['webhook']['format'], 'url' => (string)$triple['webhook']['url']];
            }
        }

        return $webhooks;
    }

    /** @param list<array{format: string, url: string}> $rows replaces this form's webhooks, rows without a url dropped */
    public function saveFormWebhooks(int $formId, array $rows): void
    {
        foreach ($this->webhookTriples() as $triple) {
            if (($triple['webhook']['form'] ?? null) === $formId) {
                $this->tripleStore->delete('BazaR', self::VOCABULARY_WEBHOOK, $triple['value'], '', '');
            }
        }
        foreach ($rows as $row) {
            $url = trim($row['url']);
            if ($url !== '') {
                $this->tripleStore->create('BazaR', self::VOCABULARY_WEBHOOK, json_encode([
                    'format' => $row['format'],
                    'form' => $formId,
                    'url' => $url,
                ], JSON_THROW_ON_ERROR), '', '');
            }
        }
    }

    /** @param list<array{format: string, url: string}> $rows returns why they cannot be saved for this form, null when they can */
    public function formWebhookError(int $formId, array $rows): ?string
    {
        foreach ($rows as $row) {
            $error = $this->rowError($row['format'], $row['url']);
            if ($error !== null) {
                return $error;
            }
            if (trim($row['url']) !== '' && $row['format'] === self::FORMAT_ACTIVITYPUB && empty($this->formManager->getOne($formId)['sem_type'] ?? null)) {
                return _t('WEBHOOKS_ERROR_FORM_NOT_SEMANTIC');
            }
        }

        return null;
    }

    /** @return list<array{format: string, scope: string, url: string}> the webhooks tied to no one form: scope 'all' for every entry, 'comments' for comments */
    public function globalWebhooks(): array
    {
        $webhooks = [];
        foreach ($this->webhookTriples() as $triple) {
            $scope = $this->globalScope($triple['webhook']);
            if ($scope !== null) {
                $webhooks[] = ['format' => (string)$triple['webhook']['format'], 'scope' => $scope, 'url' => (string)$triple['webhook']['url']];
            }
        }

        return $webhooks;
    }

    /** @param list<array{format: string, scope: string, url: string}> $rows replaces the webhooks tied to no one form, rows without a url dropped */
    public function saveGlobalWebhooks(array $rows): void
    {
        foreach ($this->webhookTriples() as $triple) {
            if ($this->globalScope($triple['webhook']) !== null) {
                $this->tripleStore->delete('BazaR', self::VOCABULARY_WEBHOOK, $triple['value'], '', '');
            }
        }
        foreach ($rows as $row) {
            $url = trim($row['url']);
            if ($url !== '') {
                $this->tripleStore->create('BazaR', self::VOCABULARY_WEBHOOK, json_encode([
                    'format' => $row['format'],
                    'form' => $row['scope'] === 'comments' ? 'comments' : 0,
                    'url' => $url,
                ], JSON_THROW_ON_ERROR), '', '');
            }
        }
    }

    /** @param list<array{format: string, scope: string, url: string}> $rows returns why they cannot be saved, null when they can */
    public function globalWebhookError(array $rows): ?string
    {
        foreach ($rows as $row) {
            $error = $this->rowError($row['format'], $row['url']);
            if ($error !== null) {
                return $error;
            }
            if (trim($row['url']) === '') {
                continue;
            }
            if (!in_array($row['scope'], ['all', 'comments'], true)) {
                return _t('WEBHOOKS_ERROR_UNKNOWN_SCOPE');
            }
            if ($row['format'] === self::FORMAT_ACTIVITYPUB && $row['scope'] === 'comments') {
                return _t('WEBHOOKS_ERROR_ACTIVITYPUB_COMMENTS');
            }
            if ($row['format'] === self::FORMAT_ACTIVITYPUB) {
                foreach ($this->formManager->getAll() as $form) {
                    if (empty($form['sem_type'])) {
                        return _t('WEBHOOKS_ERROR_FORM_NOT_SEMANTIC');
                    }
                }
            }
        }

        return null;
    }

    /** @return list<array{formId: int, label: string, format: string, url: string}> every webhook tied to one form, by form name */
    public function formWebhooksOverview(): array
    {
        $labels = $this->formManager->getAllLabels();
        $overview = [];
        foreach ($this->webhookTriples() as $triple) {
            $formId = $triple['webhook']['form'] ?? null;
            if (is_int($formId) && $formId > 0) {
                $overview[] = [
                    'formId' => $formId,
                    'label' => ($labels[$formId] ?? '') !== '' ? $labels[$formId] : (string)$formId,
                    'format' => (string)$triple['webhook']['format'],
                    'url' => (string)$triple['webhook']['url'],
                ];
            }
        }
        usort($overview, fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']) ?: $a['formId'] <=> $b['formId']);

        return $overview;
    }

    /** @param array<string, mixed> $webhook returns 'all' or 'comments' for a webhook tied to no one form, null for a form's own */
    private function globalScope(array $webhook): ?string
    {
        $form = $webhook['form'] ?? 0;
        if ($form === 'comments') {
            return 'comments';
        }

        return in_array($form, [0, '0', ''], true) ? 'all' : null;
    }

    /** Why a webhook with this format and url cannot be saved, null when it can or has no url. */
    private function rowError(string $format, string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (!array_key_exists($format, $this->formats())) {
            return _t('WEBHOOKS_ERROR_UNKNOWN_FORMAT');
        }

        return $this->is_valid_url($url) ? null : _t('WEBHOOKS_ERROR_INVALID_URL');
    }

    /** Drops a deleted form's webhooks, so a new form reusing its id does not inherit them. */
    public function forgetFormWebhooks(Event $event): void
    {
        $formId = $event->getData()['id'] ?? null;
        if (is_numeric($formId)) {
            $this->saveFormWebhooks((int)$formId, []);
            $this->saveFormBot((int)$formId, '', '');
        }
    }

    /** @return array{name: string, icon: string} the bot name and avatar set on this form, '' where none is */
    public function formBot(int $formId): array
    {
        foreach ($this->tripleStore->getAll('BazaR', self::VOCABULARY_BOT, '', '') as $triple) {
            $bot = json_decode((string)$triple['value'], true);
            if (is_array($bot) && ($bot['form'] ?? null) === $formId) {
                return ['name' => (string)($bot['name'] ?? ''), 'icon' => (string)($bot['icon'] ?? '')];
            }
        }

        return ['name' => '', 'icon' => ''];
    }

    /** Sets the name and avatar this form's chat messages are posted under, clearing them when both are empty. */
    public function saveFormBot(int $formId, string $name, string $icon): void
    {
        foreach ($this->tripleStore->getAll('BazaR', self::VOCABULARY_BOT, '', '') as $triple) {
            $bot = json_decode((string)$triple['value'], true);
            if (is_array($bot) && ($bot['form'] ?? null) === $formId) {
                $this->tripleStore->delete('BazaR', self::VOCABULARY_BOT, (string)$triple['value'], '', '');
            }
        }
        $name = mb_substr(trim($name), 0, 64);
        $icon = trim($icon);
        if ($name !== '' || $icon !== '') {
            $this->tripleStore->create('BazaR', self::VOCABULARY_BOT, json_encode([
                'form' => $formId,
                'name' => $name,
                'icon' => $icon,
            ], JSON_THROW_ON_ERROR), '', '');
        }
    }

    /** Why this avatar address cannot be saved, null when it can (an empty one included). */
    public function formBotError(string $icon): ?string
    {
        $icon = trim($icon);

        return $icon === '' || $this->is_valid_url($icon) ? null : _t('WEBHOOKS_ERROR_INVALID_BOT_ICON');
    }

    /** @return array{name: string, icon: string} what a message about this form is posted as: its own bot, else fallbackBot() */
    public function botFor(int|string $formId): array
    {
        $own = is_numeric($formId) ? $this->formBot((int)$formId) : ['name' => '', 'icon' => ''];
        $fallback = $this->fallbackBot($formId);

        return [
            'name' => $own['name'] !== '' ? $own['name'] : $fallback['name'],
            'icon' => $own['icon'] !== '' ? $own['icon'] : $fallback['icon'],
        ];
    }

    /** @return array{name: string, icon: string} what a form without its own bot posts as: its ActivityPub icon, then the wiki's bot */
    public function fallbackBot(int|string $formId): array
    {
        $form = is_numeric($formId) && (int)$formId !== 0 ? $this->formManager->getOne($formId) : null;
        $icon = $form === null ? '' : $this->getService(ActivityPubProfiles::class)->get($form)['icon'];
        $wiki = $this->wikiBot();

        return [
            'name' => $wiki['name'],
            'icon' => $icon !== '' ? $icon : $wiki['icon'],
        ];
    }

    /** @return array{name: string, icon: string} the bot set on the webhooks admin screen, else the configured or bundled one */
    public function wikiBot(): array
    {
        $own = $this->formBot(0);
        $default = $this->defaultBot();

        return [
            'name' => $own['name'] !== '' ? $own['name'] : $default['name'],
            'icon' => $own['icon'] !== '' ? $own['icon'] : $default['icon'],
        ];
    }

    /** @return array{name: string, icon: string} the configured bot, with the bundled avatar when none is configured */
    public function defaultBot(): array
    {
        return ['name' => $this->configuredString('webhooks_bot_name'), 'icon' => $this->defaultBotIcon()];
    }

    /** The configured avatar, or the bundled one addressed from the wiki's base url without its query part. */
    private function defaultBotIcon(): string
    {
        $configured = $this->configuredString('webhooks_bot_icon');
        if ($configured !== '') {
            return $configured;
        }
        $base = (string)preg_replace('~(?:index\.php|wakka\.php)?\?.*$~', '', $this->configuredString('base_url'));

        return rtrim($base, '/') . '/styles/webhooks/default-bot.png';
    }

    /** @return list<array{value: string, webhook: array<string, mixed>}> every stored webhook, with its triple's raw value */
    private function webhookTriples(): array
    {
        $triples = [];
        foreach ($this->tripleStore->getAll('BazaR', self::VOCABULARY_WEBHOOK, '', '') as $triple) {
            $webhook = json_decode((string)$triple['value'], true);
            if (is_array($webhook)) {
                $triples[] = ['value' => (string)$triple['value'], 'webhook' => $webhook];
            }
        }

        return $triples;
    }

    public function sendCommentCreatedWebHook(Event $event): void
    {
        $data = $event->getData();
        $this->securedExecution([$this, 'webhooks_post_all'], ['comment' => $data['data']], self::WEBHOOKS_ACTION_CREATED_COMMENT);
    }

    public function sendCommentModifiedWebHook(Event $event): void
    {
        $data = $event->getData();
        $this->securedExecution([$this, 'webhooks_post_all'], ['comment' => $data['data']], self::WEBHOOKS_ACTION_MODIFIED_COMMENT);
    }

    public function sendCommentDeletedWebHook(Event $event): void
    {
        $data = $event->getData();
        $this->securedExecution([$this, 'webhooks_post_all'], [
            'comment' => $data['data'],
            'associatedComments' => $data['data']['associatedComments'],
            'parentPage' => $data['data']['parentPage'],
        ], self::WEBHOOKS_ACTION_DELETED_COMMENT);
    }

    public function sendEntryCreatedWebHook(Event $event): void
    {
        $data = $event->getData();
        $this->securedExecution([$this, 'webhooks_post_all'], $data['data'], self::ACTION_ADD);
    }

    public function sendEntryModifiedWebHook(Event $event): void
    {
        $data = $event->getData();
        $this->securedExecution([$this, 'webhooks_post_all'], $data['data'], self::ACTION_EDIT);
    }

    public function sendEntryDeletedWebHook(Event $event): void
    {
        $data = $event->getData();
        $this->securedExecution([$this, 'webhooks_post_all'], $data['data'], self::ACTION_DELETE);
    }

    private function getDebugMode(): bool
    {
        if (is_null($this->debugMode)) {
            $this->debugMode = ($this->getService(RuntimeConfig::class)->getValue('debug') == 'yes');
        }

        return $this->debugMode;
    }

    /** @param callable-string|array{0: object, 1: string} $function runs it, reporting a throw as a toast instead of failing */
    public function securedExecution($function, mixed $param1 = null, mixed $param2 = null, mixed $param3 = null): mixed
    {
        try {
            if (!is_array($function)) {
                return $function($param1, $param2, $param3);
            }
            $object = $function[0];
            $method = $function[1];

            return $object->$method($param1, $param2, $param3);
        } catch (\Throwable $th) {
            if ($this->getDebugMode() && $this->getService(AclService::class)->isAdmin()) {
                throw $th;
            }
            $functionName = is_array($function)
                ? get_class($function[0]) . '->' . $function[1]
                : $function;

            $flash = $this->getService(FlashMessages::class);
            $flash->toast($flash->takeToast() . str_replace(
                ['{method}', '{function}', "\n"],
                [__METHOD__, $functionName, ''],
                nl2br(_t('WEBHOOKS_POST_ERROR'))
            ));

            $this->getService(RuntimeConfig::class)['toast_class'] = 'alert alert-warning';
            $this->getService(RuntimeConfig::class)['toast_duration'] = 10000;

            return null;
        }
    }

    /** @return array<int, array<string, mixed>> the BazaR webhooks: all for 0, the comment ones for 'comments', else those watching that form */
    public function get_all_webhooks(int|string $form_id = 0): array
    {
        $all_webhooks = array_map(function ($webhook) {
            return json_decode($webhook['value'], true);
        }, $this->tripleStore->getAll('BazaR', self::VOCABULARY_WEBHOOK, '', ''));

        if ($form_id === 0) {
            return $all_webhooks;
        }

        return array_filter($all_webhooks, function ($webhook) use ($form_id) {
            return !isset($webhook['form']) || ($form_id != 'comments' && $webhook['form'] === 0) || $webhook['form'] === $form_id;
        });
    }

    /** @return string|false the url itself when it is a well-formed http(s) one, false otherwise */
    protected function is_valid_url(string $url)
    {
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));

        return filter_var($url, FILTER_VALIDATE_URL) !== false && in_array($scheme, ['http', 'https'], true) ? $url : false;
    }

    /** @param array<string, mixed> $data renders the chat message for this action */
    protected function get_notification_text(array $data, string $action_type, string $user_name): string
    {
        switch ($action_type) {
            case self::WEBHOOKS_ACTION_CREATED_COMMENT:
            case self::WEBHOOKS_ACTION_MODIFIED_COMMENT:
            case self::WEBHOOKS_ACTION_DELETED_COMMENT:
                $formulaire = '';
                break;
            default:
                $formId = $data['form_id'] ?? '';
                if (is_array($formId) and count($formId) > 0) {
                    $formId = $formId[0];
                }
                if (!empty($formId) && strval($formId) == strval(intval($formId))) {
                    $formulaire = $this->formManager->getOne($formId);
                } else {
                    $formulaire = $this->formManager->getAll()[0];
                }
                break;
        }
        $tabData = [
            'data' => $data,
            'form' => $formulaire,
            'user' => $user_name,
            'url' => $this->params->get('base_url'),
        ];
        switch ($action_type) {
            case self::ACTION_ADD:
                return $this->render('@core/webhooks/message-add.twig', $tabData);
            case self::ACTION_EDIT:
                return $this->render('@core/webhooks/message-edit.twig', $tabData);
            case self::ACTION_DELETE:
                return $this->render('@core/webhooks/message-delete.twig', $tabData);
            case self::WEBHOOKS_ACTION_CREATED_COMMENT:
                return $this->render('@core/webhooks/message-create-comment.twig', $tabData);
            case self::WEBHOOKS_ACTION_MODIFIED_COMMENT:
                return $this->render('@core/webhooks/message-modify-comment.twig', $tabData);
            case self::WEBHOOKS_ACTION_DELETED_COMMENT:
                return $this->render('@core/webhooks/message-delete-comment.twig', $tabData);
        }

        throw new \Exception("Webhook error: no notification template for action '{$action_type}'");
    }

    /** Turns a stored 'YYYY-MM-DD HH:MM:SS' date into an XSD dateTime. */
    protected function format_date_xsd(string $date): string
    {
        $date_array = explode(' ', $date);

        return $date_array[0] . 'T' . $date_array[1] . 'Z';
    }

    /** The actor uri for an entry, falling back to the logged-in user and rebased on webhooks_activitypub_actors_base_url. */
    protected function get_actor_uri(?string $actor): string
    {
        $defaultActor = $this->configuredString('webhooks_activitypub_default_actor');
        if ($defaultActor !== '') {
            return $defaultActor;
        }

        if (!$actor) {
            $user = $this->userManager->getLoggedUser();
            $actor = $this->getService(UrlFormatter::class)->href('', !empty($user['name']) ? $user['name'] : _t('WEBHOOKS_ANONYMOUS_USER'));
        }

        $actorsBaseUrl = $this->configuredString('webhooks_activitypub_actors_base_url');
        if ($actorsBaseUrl !== '') {
            return $actorsBaseUrl . str_replace($this->configuredString('base_url'), '', $actor);
        }

        return $actor;
    }

    /** A configuration value that only makes sense as a string, '' when unset or set to something else. */
    private function configuredString(string $name): string
    {
        if (!$this->params->has($name)) {
            return '';
        }
        $value = $this->params->get($name);

        return is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $data returns the body to POST, shaped for $format */
    protected function format_json_data(string $format, array $data): mixed
    {
        switch ($format) {
            case self::FORMAT_RAW:
                return $data;

            case self::FORMAT_ACTIVITYPUB:
                $semanticData = $data['data']['semantic'];
                if (!$semanticData) {
                    throw new \Exception('Webhook error: unable to format data for activitypub (no semantic data defined)');
                }

                $actorUri = $this->get_actor_uri($semanticData['actor']);
                $to = [
                    $actorUri . '/followers',
                    self::ACTIVITYPUB_PUBLIC_URI,
                ];
                $activityPubActions = [
                    self::ACTION_ADD => 'Create',
                    self::ACTION_EDIT => 'Update',
                    self::ACTION_DELETE => 'Delete',
                ];

                if ($data['action'] === self::ACTION_DELETE) {
                    $object = $semanticData['@id'];
                } else {
                    $object = array_merge(
                        [
                            'id' => $semanticData['@id'],
                            'type' => $semanticData['@type'],
                            'attributedTo' => $actorUri,
                            'to' => $to,

                            'published' => $this->format_date_xsd($data['data']['created_at']),
                            'updated' => $this->format_date_xsd($data['data']['updated_at']),
                        ],
                        $data['data']['semantic']
                    );

                    unset($object['@context']);
                    unset($object['@type']);
                    unset($object['@id']);
                    unset($object['actor']);
                }

                return [
                    '@context' => $semanticData['@context'],
                    'type' => $activityPubActions[$data['action']],
                    'to' => $to,
                    'actor' => $actorUri,
                    'object' => $object,
                ];

            case self::FORMAT_MATTERMOST:
            case self::FORMAT_SLACK:
                $bot = $this->botFor($data['bazar_form_id'] ?? '');

                return [
                    'username' => $bot['name'],
                    'icon_url' => $bot['icon'],
                    'text' => $data['text'],
                ];

            case self::FORMAT_YESWIKI:
                foreach ($data['data'] as $key => $value) {
                    if (!in_array($key, ['tag', 'title', 'bf_titre', 'form_id', 'url', 'updated_at'], true)) {
                        unset($data['data'][$key]);
                    }
                }
                $data['base_url'] = $this->params->get('base_url');

                return $data;
        }

        return $data;
    }

    /** @return array{0: string, 1: array<string, mixed>} the url to call and the request options its format needs */
    protected function extract_url_options(string $format, string $url): array
    {
        $options = [];
        $original = $url;

        switch ($format) {
            case self::FORMAT_YESWIKI:
                $query = parse_url($original, PHP_URL_QUERY);
                if (!empty($query)) {
                    parse_str($query, $queries);

                    if (isset($queries['bearer'])) {
                        if (!empty($queries['bearer']) && is_string($queries['bearer'])) {
                            $options['headers'] = ['Authorization' => 'Bearer ' . $queries['bearer']];
                        }
                        unset($queries['bearer']);
                    }

                    array_walk($queries, function (&$item, $key) {
                        $item = empty($item)
                            ? $key
                            : (
                                is_array($item)
                                ? $key . '=' . implode(',', $item)
                                : $key . '=' . $item
                            );
                    });
                    $newQuery = implode('&', $queries);
                    $url = str_replace($query, $newQuery, $original);
                }
                break;

            default:
                break;
        }

        return [$url, $options];
    }

    /** @param array<string, mixed> $data posts it to every webhook watching its form, or the comments */
    public function webhooks_post_all(array $data, string $action_type): void
    {
        switch ($action_type) {
            case self::WEBHOOKS_ACTION_CREATED_COMMENT:
            case self::WEBHOOKS_ACTION_MODIFIED_COMMENT:
            case self::WEBHOOKS_ACTION_DELETED_COMMENT:
                $form_id = 'comments';
                break;
            default:
                if (!isset($data['form_id'])) {
                    throw new \Exception('Webhook error: unable to determine the form ID (form_id is not defined)');
                }

                $form_id = intval($data['form_id']);
                break;
        }

        $webhooks = $this->get_all_webhooks($form_id);

        if (count($webhooks) > 0) {
            if (!isset($data['semantic'])) {
                $activityPubWebhooks = array_filter($webhooks, function ($webhook) {
                    return $webhook['format'] === self::FORMAT_ACTIVITYPUB;
                });

                if (count($activityPubWebhooks) > 0) {
                    $data['semantic'] = $this->semanticTransformer->convertToSemanticData($data['form_id'], $data);
                }
            }

            $logged_user = $this->userManager->getLoggedUser();
            $logged_user_name = empty($logged_user) ? _t('WEBHOOKS_ANONYMOUS_USER') : $logged_user['name'];

            $data_to_send = [
                'action' => $action_type,
                'user' => $logged_user_name,
                'text' => $this->get_notification_text($data, $action_type, $logged_user_name),
                'data_type' => 'bazar',
                'bazar_form_id' => $form_id,
                'data' => $data,
            ];

            $client = HttpClient::create([
                'headers' => ['Connection' => 'Close'],

                'timeout' => 4,
                'max_duration' => 4,
            ]);

            $responses = [];
            foreach ($webhooks as $webhook) {
                list($url, $options) = $this->extract_url_options((string)$webhook['format'], (string)$webhook['url']);
                try {
                    $responses[] = $client->request(
                        'POST',
                        $url,
                        $options + ['json' => $this->format_json_data($webhook['format'], $data_to_send)]
                    );
                } catch (\Throwable $th) {
                }
            }

            foreach ($responses as $response) {
                try {
                    $response->getStatusCode();
                } catch (\Throwable $th) {
                }
            }
        }
    }
}
