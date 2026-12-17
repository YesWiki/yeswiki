<?php

namespace YesWiki\Content\Service;

use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\Guard;

/** What anyone may read of an entry, whoever is asking and whatever share link they hold. */
class PublicEntries
{
    public function __construct(
        private readonly EntryManager $entries,
        private readonly PageManager $pages,
        private readonly AclService $acls,
        private readonly Guard $guard,
        private readonly AuthenticationService $authentication,
    ) {
    }

    /** Whether the entry's own read list lets anyone in. */
    public function isPublic(string $tag): bool
    {
        return $this->authentication->runAs('', fn (): bool => $this->acls->check($this->acls->load($tag, 'read')['list'] ?? '', null, true, $tag));
    }

    /**
     * The stored entry without the fields kept from the public, or null when the entry is not public.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $tag): ?array
    {
        if (!$this->isPublic($tag)) {
            return null;
        }

        return $this->authentication->runAs('', function () use ($tag): ?array {
            $page = $this->pages->getOne($tag, null, false, true);
            if ($page === null) {
                return null;
            }

            return $this->entries->getDataFromPage($this->guard->checkAcls($page, $tag), false, false, '', false) ?: null;
        });
    }
}
