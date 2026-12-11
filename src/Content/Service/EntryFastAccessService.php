<?php

namespace YesWiki\Content\Service;

/**
 * Detects the bazar "fast access" entry view: a request for exactly one entry as pre-rendered html (`api/entries/html/{tag}?fields=html_output`).
 */
class EntryFastAccessService
{
    /**
     * @param array<string, mixed> $get
     */
    public function isFastAccess(mixed $output, mixed $selectedEntries, array $get): bool
    {
        return $output == 'html'
            && !empty($selectedEntries) && is_string($selectedEntries) && count(explode(',', $selectedEntries)) == 1
            && !empty($get['fields']) && $get['fields'] == 'html_output';
    }
}
