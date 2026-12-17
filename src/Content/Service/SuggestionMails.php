<?php

namespace YesWiki\Content\Service;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use YesWiki\Content\Controller\ProposalController;
use YesWiki\Identity\Service\OwnerAccounts;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Entity\Event;
use YesWiki\Kernel\Service\Mailer;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;

/** The mails about a suggestion or a proposed entry: to the owner when it arrives, to its author when it is decided. */
class SuggestionMails implements EventSubscriberInterface
{
    public function __construct(
        private readonly Suggestions $suggestions,
        private readonly SuggestionReview $review,
        private readonly ProposedEntries $proposals,
        private readonly OwnerAccounts $accounts,
        private readonly UserManager $users,
        private readonly Mailer $mailer,
        private readonly TemplateEngine $templates,
        private readonly UrlFormatter $urls,
        private readonly RuntimeConfig $config,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'suggestion.created' => 'tellOwner',
            'suggestion.accepted' => 'tellAuthor',
            'suggestion.refused' => 'tellAuthor',
            'entry.proposed' => 'tellOwnerOfProposal',
            'entry.proposal-accepted' => 'tellProposer',
            'entry.proposal-refused' => 'tellProposer',
        ];
    }

    public function tellOwner(Event $event): void
    {
        $data = $event->getData()['data'] ?? [];
        $tag = (string)($data['tag'] ?? '');
        foreach ($this->accounts->of($tag) as $account) {
            $this->send((string)$account['email'], 'SUGGESTION_MAIL_NEW_SUBJECT', $tag, [
                'intro' => _t('SUGGESTION_MAIL_NEW', ['name' => (string)($data['by'] ?? ''), 'tag' => $tag]),
                'lines' => [],
                'message' => '',
                'linkLabel' => _t('SUGGESTION_MAIL_DECIDE'),
                'link' => $this->urls->href('suggestions', $tag, ['suggestion' => (string)($data['suggestion'] ?? '')], false),
            ]);
        }
    }

    public function tellAuthor(Event $event): void
    {
        $data = $event->getData()['data'] ?? [];
        $tag = (string)($data['tag'] ?? '');
        $closed = $this->suggestions->closed($tag, (string)($data['suggestion'] ?? ''));
        $author = $closed === null || $closed['by'] === $closed['decided_by'] ? null : $this->users->getOneByName($closed['by']);
        if ($closed === null || $author === null) {
            return;
        }

        $accepted = $closed['kept'] !== [];
        $labels = fn (array $names): string => implode(', ', array_map(fn (string $name): string => $this->review->label($tag, $name), $names));
        $this->send((string)$author['email'], $accepted ? 'SUGGESTION_MAIL_ACCEPTED_SUBJECT' : 'SUGGESTION_MAIL_REFUSED_SUBJECT', $tag, [
            'intro' => _t($accepted ? 'SUGGESTION_MAIL_ACCEPTED' : 'SUGGESTION_MAIL_REFUSED', ['name' => $closed['decided_by'], 'tag' => $tag]),
            'lines' => !$accepted ? [] : array_values(array_filter([
                $closed['corrected'] ? _t('SUGGESTION_MAIL_CORRECTED') : '',
                _t('SUGGESTION_MAIL_KEPT', ['fields' => $labels($closed['kept'])]),
                $closed['dropped'] === [] ? '' : _t('SUGGESTION_MAIL_DROPPED', ['fields' => $labels($closed['dropped'])]),
            ])),
            'message' => $closed['message'],
            'linkLabel' => _t('SUGGESTION_MAIL_PAGE'),
            'link' => $this->urls->href('', $tag, null, false),
        ]);
    }

    public function tellOwnerOfProposal(Event $event): void
    {
        $data = $event->getData()['data'] ?? [];
        $tag = (string)($data['tag'] ?? '');
        $title = (string)($data['title'] ?? '');
        foreach ($this->accounts->of($tag) as $account) {
            $this->send((string)$account['email'], 'PROPOSAL_MAIL_NEW_SUBJECT', $title, [
                'intro' => _t('PROPOSAL_MAIL_NEW', ['name' => (string)($data['by'] ?? ''), 'title' => $title, 'tag' => $tag]),
                'lines' => [],
                'message' => '',
                'linkLabel' => _t('PROPOSAL_MAIL_DECIDE'),
                'link' => $this->urls->href('', ProposalController::ROUTE . '/' . ($data['proposal'] ?? ''), null, false),
            ]);
        }
    }

    public function tellProposer(Event $event): void
    {
        $closed = $this->proposals->closed((string)($event->getData()['data']['proposal'] ?? ''));
        $author = $closed === null || $closed['by'] === $closed['decided_by'] ? null : $this->users->getOneByName($closed['by']);
        if ($closed === null || $author === null) {
            return;
        }
        $accepted = $closed['entry'] !== '';
        $this->send((string)$author['email'], $accepted ? 'PROPOSAL_MAIL_ACCEPTED_SUBJECT' : 'PROPOSAL_MAIL_REFUSED_SUBJECT', $closed['title'], [
            'intro' => _t($accepted ? 'PROPOSAL_MAIL_ACCEPTED' : 'PROPOSAL_MAIL_REFUSED', ['name' => $closed['decided_by'], 'title' => $closed['title']]),
            'lines' => $closed['corrected'] ? [_t('PROPOSAL_CORRECTED')] : [],
            'message' => $closed['message'],
            'linkLabel' => _t($accepted ? 'SUGGESTION_MAIL_PAGE' : 'PROPOSAL_MAIL_LIST'),
            'link' => $this->urls->href('', $accepted ? $closed['entry'] : 'dashboard/suggestions', null, false),
        ]);
    }

    /** @param array{intro: string, lines: list<string>, message: string, linkLabel: string, link: string} $mail */
    private function send(string $address, string $subject, string $tag, array $mail): void
    {
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        $this->mailer->queueEmailFromAdmin(
            $address,
            _t($subject, ['wiki' => (string)$this->config->getValue('yeswiki_name', ''), 'tag' => $tag]),
            $this->templates->render('@core/suggestion-email-text.twig', $mail),
            $this->templates->render('@core/suggestion-email-html.twig', $mail)
        );
    }
}
