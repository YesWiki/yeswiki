<?php

namespace YesWiki\Render\SiteExport;

/** A page of the exported site, whatever it shows: its file, its language and where the same page is in the others. */
final class WrittenPage
{
    /**
     * @param array<string, string> $alternates language => exported address, this page's included
     * @param string                $tag        the page of the wiki it shows, '' when it shows none
     * @param string                $title      what it is called when no page of the wiki says it
     */
    public function __construct(
        public readonly string $file,
        public readonly string $language,
        public readonly array $alternates,
        public readonly string $tag = '',
        public readonly string $title = '',
    ) {
    }
}
