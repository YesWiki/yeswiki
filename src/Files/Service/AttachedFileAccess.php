<?php

namespace YesWiki\Files\Service;

use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;

/**
 * Whether the visitor may see an attached file, judged by the read ACL of the page its name says it belongs to.
 */
class AttachedFileAccess
{
    public function __construct(
        private readonly AttachedFilePaths $paths,
        private readonly PageManager $pageManager,
        private readonly AclService $aclService,
    ) {
    }

    /** Tags may hold underscores, so every page the name could belong to must be readable. */
    public function mayRead(string $fullFilename): bool
    {
        $owner = $this->paths->isSafeMode() ? basename($fullFilename) : basename(dirname($fullFilename)) . '_';
        $tag = '';
        foreach (array_slice(explode('_', $owner), 0, -1) as $piece) {
            $tag .= ($tag === '' ? '' : '_') . $piece;
            if ($this->pageManager->getOne($tag, null, true, true) && !$this->aclService->hasAccess('read', $tag)) {
                return false;
            }
        }

        return true;
    }

    /** The attached file a page names, or '' when it is missing or belongs to a page the visitor cannot read. */
    public function readableFullFilename(string $file): string
    {
        $fullFilename = $this->paths->fullFilename($file);

        return $fullFilename !== '' && $this->mayRead($fullFilename) ? $fullFilename : '';
    }
}
