<?php

namespace YesWiki\Content\Service;

use Psr\Clock\ClockInterface;
use YesWiki\Identity\Service\OwnerAccounts;
use YesWiki\Kernel\Service\DateService;
use YesWiki\Kernel\Service\Lock\Locks;
use YesWiki\Kernel\Service\Mailer;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;

/** One mail to each owner, once, about the suggestions and proposed entries that have waited more than AFTER_DAYS. */
class SuggestionReminder
{
    public const AFTER_DAYS = 7;

    private const LOCK = 'suggestion-reminder';

    public function __construct(
        private readonly Suggestions $suggestions,
        private readonly ProposedEntries $proposals,
        private readonly OwnerAccounts $accounts,
        private readonly Mailer $mailer,
        private readonly TemplateEngine $templates,
        private readonly UrlFormatter $urls,
        private readonly RuntimeConfig $config,
        private readonly DateService $dates,
        private readonly Locks $locks,
        private readonly ClockInterface $clock,
    ) {
    }

    /** Sends the mails, unless another replica is already doing it. */
    public function send(): void
    {
        if (!$this->locks->tryAcquire(self::LOCK)) {
            return;
        }
        try {
            $limit = $this->clock->now()->getTimestamp() - self::AFTER_DAYS * 86400;
            $forgotten = array_filter(
                $this->suggestions->pending(),
                static fn (array $one): bool => !isset($one['suggestion']['reminded']) && $one['suggestion']['created'] <= $limit
            );
            $proposed = array_filter(
                $this->proposals->pending(),
                static fn (array $one): bool => !isset($one['reminded']) && $one['created'] <= $limit
            );
            $lines = [];
            foreach ($forgotten as ['tag' => $tag, 'suggestion' => $suggestion]) {
                $line = _t('SUGGESTION_REMINDER_LINE', ['tag' => $tag, 'name' => $suggestion['by'], 'date' => $this->dates->display($suggestion['created'])]);
                foreach ($this->accounts->of($tag) as $account) {
                    $lines[(string)$account['email']][] = $line;
                }
            }
            foreach ($proposed as $proposal) {
                $line = _t('PROPOSAL_REMINDER_LINE', ['title' => $proposal['title'], 'name' => $proposal['by'], 'date' => $this->dates->display($proposal['created'])]);
                foreach ($this->accounts->of($proposal['resource']) as $account) {
                    $lines[(string)$account['email']][] = $line;
                }
            }
            foreach ($lines as $address => $about) {
                $this->mail((string)$address, $about);
            }
            foreach ($forgotten as ['tag' => $tag, 'suggestion' => $suggestion]) {
                $this->suggestions->markReminded($tag, $suggestion['id']);
            }
            foreach ($proposed as $proposal) {
                $this->proposals->markReminded($proposal['id']);
            }
        } finally {
            $this->locks->release(self::LOCK);
        }
    }

    /** @param list<string> $lines */
    private function mail(string $address, array $lines): void
    {
        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        $mail = [
            'intro' => _t('SUGGESTION_REMINDER', ['days' => self::AFTER_DAYS]),
            'lines' => $lines,
            'message' => '',
            'linkLabel' => _t('SUGGESTION_REMINDER_LINK'),
            'link' => $this->urls->href('', 'dashboard/suggestions', null, false),
        ];
        $this->mailer->queueEmailFromAdmin(
            $address,
            _t('SUGGESTION_REMINDER_SUBJECT', ['wiki' => (string)$this->config->getValue('yeswiki_name', '')]),
            $this->templates->render('@core/suggestion-email-text.twig', $mail),
            $this->templates->render('@core/suggestion-email-html.twig', $mail)
        );
    }
}
