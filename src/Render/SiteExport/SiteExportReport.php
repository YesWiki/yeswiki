<?php

namespace YesWiki\Render\SiteExport;

/** What an export did, for the command to print. */
final class SiteExportReport
{
    public int $pages = 0;
    public int $redirects = 0;
    public int $files = 0;
    public int $written = 0;
    public int $removed = 0;
    public int $keywords = 0;
    public int $feeds = 0;

    /** @var list<string> the one at the root of the site first */
    public array $languages = [];

    /** @var list<string> public pages that only hold a form, or lead to what is not exported */
    public array $onlyForTheWiki = [];

    /** @var array<string, string> address of the wiki an author wrote => the first file that shows it */
    public array $stillNamed = [];

    /** @var array<string, string> page => why it could not be rendered */
    public array $failures = [];

    /** @var array<string, string> address => the first page that uses it */
    public array $leftOut = [];
}
