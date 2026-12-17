<?php

namespace YesWiki\Federation\Service;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use YesWiki\Content\Service\PublicEntries;
use YesWiki\Kernel\Entity\Event;

/** Publishes to the form's ActivityPub followers what anyone may read of an entry's changes. */
class FederatesEntryChanges implements EventSubscriberInterface
{
    /** Event name to ActivityStreams verb. */
    private const VERBS = [
        'entry.created' => 'Create',
        'entry.updated' => 'Update',
        'entry.deleted' => 'Delete',
    ];

    public function __construct(
        private readonly ActivityPubService $activityPub,
        private readonly PublicEntries $publicEntries,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return array_map(static fn () => 'onEntryChanged', self::VERBS);
    }

    public function onEntryChanged(Event $event, ?string $eventName = null): void
    {
        $verb = self::VERBS[(string)$eventName] ?? null;
        if ($verb === null) {
            return;
        }

        $data = $event->getData();
        $form = $data['form'] ?? [];

        $entry = $data['data'] ?? [];
        if (!is_array($form) || !is_array($entry) || !$this->activityPub->publishes($form, $entry, (bool)($data['imported'] ?? false))) {
            return;
        }

        $wasPublic = (bool)($data['was_public'] ?? false);
        $public = $verb === 'Delete' ? null : $this->publicEntries->find((string)($entry['tag'] ?? ''));
        if ($public !== null) {
            $this->activityPub->notifyFollowers($form, $public, $wasPublic ? 'Update' : 'Create');
        } elseif ($wasPublic) {
            $this->activityPub->notifyFollowers($form, $entry, 'Delete');
        }
    }
}
