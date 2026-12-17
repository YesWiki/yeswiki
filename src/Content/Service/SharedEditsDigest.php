<?php

namespace YesWiki\Content\Service;

use YesWiki\Identity\Service\OwnerAccounts;
use YesWiki\Identity\Service\ShareCredits;
use YesWiki\Kernel\Service\Lock\Locks;
use YesWiki\Kernel\Service\Mailer;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;

/** One mail to each owner about the edits made through share links that no mail has told yet. */
class SharedEditsDigest
{
    private const LOCK = 'shared-edits-digest';

    public function __construct(
        private readonly ShareCredits $credits,
        private readonly OwnerAccounts $accounts,
        private readonly PageManager $pages,
        private readonly Mailer $mailer,
        private readonly TemplateEngine $templates,
        private readonly UrlFormatter $urls,
        private readonly RuntimeConfig $config,
        private readonly Locks $locks,
    ) {
    }

    /** Sends the mails, unless another replica is already doing it. */
    public function send(): void
    {
        if (!$this->locks->tryAcquire(self::LOCK)) {
            return;
        }
        try {
            $credits = $this->credits->untold();
            foreach ($this->byRecipient($credits) as $email => $pages) {
                $data = ['pages' => $pages, 'wiki' => (string)$this->config->getValue('yeswiki_name', '')];
                $this->mailer->queueEmailFromAdmin(
                    (string)$email,
                    _t('SHARED_EDITS_MAIL_SUBJECT', ['wiki' => $data['wiki']]),
                    $this->templates->render('@core/shared-edits-email-text.twig', $data),
                    $this->templates->render('@core/shared-edits-email-html.twig', $data)
                );
            }
            $this->credits->markTold($credits);
        } finally {
            $this->locks->release(self::LOCK);
        }
    }

    /**
     * @param list<array{tag: string, revision: int, name: string, link: string, link_name: string}> $credits
     *
     * @return array<string, list<array{tag: string, history: string, rights: string, links: list<array{name: string, authors: list<string>, edits: int}>}>> address => the pages to tell it about
     */
    private function byRecipient(array $credits): array
    {
        $edits = [];
        foreach ($credits as $credit) {
            $user = (string)($this->pages->getById($credit['revision'], true)['user'] ?? '');
            if ($user !== '' && $user === (string)$this->pages->getOwner($credit['tag'])) {
                continue;
            }
            $link = $edits[$credit['tag']][$credit['link']] ?? ['name' => $credit['link_name'], 'authors' => [], 'edits' => 0];
            $author = $credit['name'] === '' ? $user : _t('SHARE_CREDIT_UNVERIFIED', ['name' => $credit['name']]);
            $link['authors'] = array_values(array_unique([...$link['authors'], $author]));
            $link['edits']++;
            $edits[$credit['tag']][$credit['link']] = $link;
        }

        $mails = [];
        foreach ($edits as $tag => $links) {
            $tag = (string)$tag;
            $page = [
                'tag' => $tag,
                'history' => $this->urls->href('revisions', $tag, null, false),
                'rights' => $this->urls->href('acls', $tag, null, false) . '#share-links',
                'links' => array_values($links),
            ];
            foreach ($this->accounts->of($tag) as $account) {
                $mails[(string)$account['email']][] = $page;
            }
        }

        return $mails;
    }
}
