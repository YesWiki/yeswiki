<?php

namespace YesWiki\Render\SiteExport;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;

/** Turns a page as the wiki renders it into one that stands without the wiki. */
final class PageRewriter
{
    private const SERVER_TOOLS = '.yw-editbar, .yw-page-actions, [data-yw-edit-bar], .publication-pdf-link, .account-link, .reactions-container,'
        . ' .yeswiki-page-comments, .comments-connect-info, .comments-closed-info, .yw-search, .yw-designer, meta[name="csrf-token"],'
        . ' link[rel~="alternate"][hreflang], form noscript';

    /** Scripts that only write to the wiki, and look for the forms the export has not. */
    private const WRITING_SCRIPTS = '~/(vendor/(vditor|altcha|sortablejs)/|(vditor-wiki|unsaved-changes|entry-form-upload|users-table|multidelete|publicationgenerator)\.js)~';

    /** The forms entry-list-browser.js answers. */
    private const LIST_FORMS = 'form.yw-entry-list__toolbar, form.filters';

    private const ADDRESS_ATTRIBUTES = ['href', 'src', 'poster', 'data', 'xlink:href', 'action', 'formaction'];

    /** Marks, while a page is rewritten, the links that already lead to the export. */
    private const REWRITTEN = 'data-site-export-rewritten';

    private const REQUESTS = ['hx-get', 'hx-post', 'hx-put', 'hx-patch', 'hx-delete'];

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR;

    private WrittenPage $page;

    private bool $removedSomething = false;

    /** @var array<string, string> what the author wrote that still names the wiki => the first file that shows it */
    private array $stillNamed = [];

    public function __construct(
        private readonly WikiAddresses $addresses,
        private readonly SiteFiles $files,
        private readonly ExportedSite $site,
    ) {
    }

    /** @return array<string, string> addresses of the wiki left in an author's own text => the first file that shows them */
    public function stillNamed(): array
    {
        return $this->stillNamed;
    }

    /** @return array{html: string, title: string, summary: string} */
    public function rewrite(string $html, WrittenPage $page): array
    {
        $this->page = $page;
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $this->rewriteDocument($document);
        $this->describeThePage($document);
        if ($page->tag === $this->addresses->homeTag() && $page->language === $this->addresses->languages()[0]) {
            $this->followOldAddresses($document);
        }
        $title = $this->titleOf($document);

        return [
            'html' => $this->addresses->withoutUnknownAddress($document->saveHtml()),
            'title' => $page->title === '' ? $title : $page->title,
            'summary' => $this->summaryOf($document),
        ];
    }

    /** The HTML of one entry, which a list, a map or a calendar opens inside its own page. */
    public function rewriteFragment(string $html, WrittenPage $page): string
    {
        $this->page = $page;
        $document = HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR, 'UTF-8');
        $this->rewriteDocument($document);

        return $this->addresses->withoutUnknownAddress($document->body->innerHTML ?? '');
    }

    /** Whether a page is there only for something the wiki has to answer, such as a form to fill in. */
    public function isOnlyForTheWiki(string $html, WrittenPage $page): bool
    {
        $this->page = $page;
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $main = $this->mainOf($document);
        if ($main === null) {
            return false;
        }
        $this->removedSomething = false;
        foreach ($this->all($document, 'body > *') as $around) {
            if (!$around->contains($main) && $around !== $main) {
                $around->remove();
            }
        }
        $forms = count($this->all($document, 'form, .account-link, .yw-search'));
        $this->removeWhatNeedsTheWiki($document);
        if ($forms === 0 || !$this->removedSomething) {
            return false;
        }
        if ($main->querySelector('img, video, audio, iframe, table, .yw-entry-list, .yw-entry-map, .yw-entry-calendar') !== null) {
            return false;
        }

        foreach ($this->all($main, 'a') as $link) {
            if (!$this->isInRunningText($link)) {
                $link->remove();
            }
        }

        return $this->textOf($main) === '';
    }

    private function rewriteDocument(HTMLDocument $document): void
    {
        $this->removeWhatNeedsTheWiki($document);
        $this->linkKeywords($document);
        $this->prepareLists($document);
        foreach ($this->all($document, 'a[href], area[href]') as $link) {
            $this->rewriteLink($link);
        }
        foreach ($this->all($document, '*') as $element) {
            $this->rewriteElement($element);
        }
        $this->rewriteTexts($document);
    }

    /** @return list<Element> */
    private function all(HTMLDocument|Element $within, string $selector): array
    {
        return array_values(iterator_to_array($within->querySelectorAll($selector)));
    }

    private function removeWhatNeedsTheWiki(HTMLDocument $document): void
    {
        $this->writeLanguageSwitches($document);
        foreach ($this->all($document, self::SERVER_TOOLS) as $tool) {
            $this->drop($tool);
        }
        foreach ($this->all($document, 'script[src]') as $script) {
            if (preg_match(self::WRITING_SCRIPTS, (string)$script->getAttribute('src')) === 1) {
                $script->remove();
            }
        }
        foreach ($this->all($document, 'form') as $form) {
            if ($this->isAnsweredByTheBrowser($form)) {
                continue;
            }
            foreach ($this->all($document, '.titre_type_fiche') as $title) {
                $this->drop($title);
            }
            $this->drop($form);
        }
        foreach ($this->all($document, 'button, input, select, textarea') as $control) {
            if ($control->closest('form') !== null) {
                continue;
            }
            foreach (self::REQUESTS as $request) {
                if ($control->hasAttribute($request)) {
                    $this->drop($control);
                    break;
                }
            }
        }
    }

    private function isAnsweredByTheBrowser(Element $form): bool
    {
        return $form->matches(self::LIST_FORMS) && $form->closest('.yw-entry-list')?->querySelector('.yw-entry-list__index') !== null;
    }

    /** Points each language at this same page, and removes the languages that are not exported. */
    private function writeLanguageSwitches(HTMLDocument $document): void
    {
        foreach ($this->all($document, 'a.yw-switcher__option[hreflang]') as $option) {
            $address = count($this->page->alternates) > 1 ? $this->page->alternates[(string)$option->getAttribute('hreflang')] ?? null : null;
            if ($address === null) {
                $this->drop($option);
                continue;
            }
            $option->setAttribute('href', $address);
            $option->setAttribute(self::REWRITTEN, '');
        }
    }

    /** Makes every keyword a plain link to its page. */
    private function linkKeywords(HTMLDocument $document): void
    {
        foreach ($this->all($document, 'a.tag-link') as $link) {
            $address = $this->site->keywordAddress((string)$link->textContent, $this->page->language);
            if ($address === null) {
                $this->drop($link);
                continue;
            }
            foreach (['data-title', 'data-content'] as $popover) {
                $link->removeAttribute($popover);
            }
            $link->classList->remove('tag-link');
            $link->setAttribute('href', $address);
        }
        foreach ($this->all($document, 'span.tag-label') as $label) {
            $address = $this->site->keywordAddress((string)$label->textContent, $this->page->language);
            if ($address === null || $label->closest('a') !== null) {
                continue;
            }
            $link = $label->ownerDocument?->createElement('a');
            $link?->setAttribute('class', (string)$label->getAttribute('class'));
            $link?->setAttribute('href', $address);
            $link?->append(...iterator_to_array($label->childNodes));
            $link === null ?: $label->replaceWith($link);
        }
    }

    /** Marks what shows each entry of a list, for the browser to filter, sort and page them. */
    private function prepareLists(HTMLDocument $document): void
    {
        foreach ($this->all($document, '.yw-entry-map, .yw-entry-calendar') as $drawn) {
            $this->prepareDrawnList($drawn);
        }
        foreach ($this->all($document, '.yw-entry-list__index') as $index) {
            $root = $index->closest('.yw-entry-list');
            $list = $root?->querySelector('.entry-list > .list');
            $read = json_decode((string)$index->textContent, true);
            if ($list === null || !is_array($read)) {
                continue;
            }
            $this->markEntries($list, array_fill_keys(array_column($read['entries'] ?? [], 'tag'), true));
            foreach ($this->all($list, '.yw-entry-map, .yw-entry-calendar') as $drawn) {
                $source = $document->createElement('template');
                $source->setAttribute('data-yw-list-source', '');
                $source->innerHTML = $document->saveHtml($drawn);
                $drawn->before($source);
            }
        }
        foreach ($this->all($document, '[data-owner]') as $owned) {
            $owned->removeAttribute('data-owner');
        }
    }

    /** Points a map or a calendar at the exported addresses of its entries and of their HTML. */
    private function prepareDrawnList(Element $drawn): void
    {
        $data = $drawn->querySelector('script[type="application/json"]');
        $setup = json_decode((string)$data?->textContent, true);
        if ($data === null || !is_array($setup)) {
            return;
        }
        $excluded = ($setup['display'] ?? '') === 'popup' && is_string($setup['excludeFields'] ?? null) ? $setup['excludeFields'] : '';
        foreach (['points', 'events'] as $key) {
            $kept = [];
            foreach (is_array($setup[$key] ?? null) ? $setup[$key] : [] as $shown) {
                $tag = $this->site->page((string)($shown['tag'] ?? ''));
                if ($tag === null) {
                    continue;
                }
                $shown['url'] = $this->addresses->of($this->addresses->pageFile($tag, $this->page->language));
                if (in_array($setup['display'] ?? '', ['sidebar', 'popup'], true)) {
                    $this->site->fragmentAddress($tag, $excluded, $this->page->language);
                }
                $kept[] = $shown;
            }
            if (isset($setup[$key])) {
                $setup[$key] = $kept;
            }
        }
        unset($setup['excludeFields'], $setup['icalUrl']);
        $data->textContent = json_encode($setup, self::JSON_FLAGS);
        $drawn->setAttribute('data-fragment-url', $this->site->fragmentTemplate($excluded, $this->page->language));
    }

    /** @param array<array-key, true> $tags */
    private function markEntries(Element $list, array $tags): void
    {
        $marked = [];
        foreach ($this->all($list, '[data-tag]') as $element) {
            $tag = (string)$element->getAttribute('data-tag');
            if (isset($tags[$tag]) && $element->parentElement?->closest('[data-yw-list-entry]') === null) {
                $element->setAttribute('data-yw-list-entry', $tag);
                $marked[$tag] = true;
            }
        }
        $links = [];
        foreach ($this->all($list, 'a[href]') as $link) {
            $tag = $this->site->page(explode('/', $this->addresses->read((string)$link->getAttribute('href'))['route'] ?? '')[0]);
            if ($tag !== null && isset($tags[$tag]) && !isset($marked[$tag]) && $link->closest('[data-yw-list-entry]') === null) {
                $links[$tag][] = $link;
            }
        }
        foreach ($links as $tag => $ofTheEntry) {
            foreach ($ofTheEntry as $link) {
                $root = $link;
                while ($root->parentElement !== null && $root->parentElement !== $list && !$this->holdsAnother($root->parentElement, (string)$tag, $links)) {
                    $root = $root->parentElement;
                }
                $root->setAttribute('data-yw-list-entry', (string)$tag);
            }
        }
    }

    /** @param array<array-key, list<Element>> $links */
    private function holdsAnother(Element $element, string $tag, array $links): bool
    {
        if ($element->matches('[data-yw-list-entry]') || $element->querySelector('[data-yw-list-entry]:not([data-yw-list-entry="' . addcslashes($tag, '"\\') . '"])') !== null) {
            return true;
        }
        foreach ($links as $other => $ofTheOther) {
            if ((string)$other !== $tag && array_filter($ofTheOther, static fn (Element $link): bool => $element->contains($link)) !== []) {
                return true;
            }
        }

        return false;
    }

    private function rewriteLink(Element $link): void
    {
        if ($link->hasAttribute(self::REWRITTEN)) {
            $link->removeAttribute(self::REWRITTEN);

            return;
        }
        $address = (string)$link->getAttribute('href');
        if ($this->files->isFile($address)) {
            $copied = $this->files->take($address);
            $copied === null ? $this->unwrap($link) : $link->setAttribute('href', $copied);

            return;
        }
        $read = $this->addresses->read($address);
        if ($link->hasAttribute('data-missing-tag')) {
            $this->giveUp($link, true);

            return;
        }
        if (!isset($read['route'])) {
            if ($this->addresses->isTheWikiIn($address)) {
                $this->giveUp($link, true);
            }

            return;
        }
        $exported = $this->site->addressOf($read, $this->page->language);
        if ($exported === null) {
            $this->giveUp($link, !$this->site->asksTheWiki($read['route']));

            return;
        }
        $link->setAttribute('href', $exported);
        $link->removeAttribute('data-method');
    }

    /** Takes a link away, leaving its words when they belong to a text and say nothing but what the author wrote. */
    private function giveUp(Element $link, bool $toAPage): void
    {
        if ($link->hasAttribute('data-yw-dropdown-toggle')) {
            $link->setAttribute('href', '#');

            return;
        }
        $inMenu = $link->closest('nav, .yw-topnav, .yw-topnav-fast-access, .yw-dropdown__menu, .yw-menu') !== null;
        if (!$inMenu && ($toAPage || $this->isInRunningText($link))) {
            $this->unwrap($link);

            return;
        }
        $this->drop($link);
    }

    private function isInRunningText(Element $link): bool
    {
        foreach ($link->parentNode->childNodes ?? [] as $beside) {
            if ($beside->nodeType === XML_TEXT_NODE && preg_match('/\p{L}/u', (string)$beside->textContent) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Removes an element, with what was only there to hold it. */
    private function drop(Element $element): void
    {
        $parent = $element->parentElement;
        if ($element->parentNode === null) {
            return;
        }
        $element->remove();
        $this->removedSomething = true;
        while ($parent !== null && $this->isEmptyContainer($parent)) {
            $above = $parent->parentElement;
            $parent->remove();
            $parent = $above;
        }
    }

    private function isEmptyContainer(Element $element): bool
    {
        if ($element->parentElement === null || in_array($element->localName, ['body', 'head', 'html', 'main', 'td', 'th', 'tr', 'tbody', 'table'], true)) {
            return false;
        }
        if ($element->hasAttribute('id') || preg_match('~(^|\s)(col|col-\S+|span\d+|page|list)(\s|$)~', (string)$element->getAttribute('class')) === 1) {
            return false;
        }
        if ($element->classList->contains('yw-dropdown')) {
            $toggle = $element->querySelector('[data-yw-dropdown-toggle]');
            if ($toggle === null || $element->querySelector('.yw-dropdown__menu') !== null) {
                return false;
            }
            $leads = $toggle->localName === 'a' && !in_array((string)$toggle->getAttribute('href'), ['', '#'], true);
            if ($leads) {
                $toggle->removeAttribute('data-yw-dropdown-toggle');
                $toggle->querySelector('.yw-dropdown__caret')?->remove();
            }

            return !$leads;
        }

        return $element->firstElementChild === null && trim((string)$element->textContent) === '';
    }

    private function unwrap(Element $link): void
    {
        $link->replaceWith(...iterator_to_array($link->childNodes));
    }

    private function rewriteElement(Element $element): void
    {
        if ($element->parentNode === null) {
            return;
        }
        $name = $element->localName;
        $this->keepOnlyExportedRequests($element);
        foreach (iterator_to_array($element->attributes) as $attribute) {
            if (str_starts_with($attribute->name, 'data-yw-edit') || ($name === 'form' && $attribute->name === 'action')) {
                $element->removeAttribute($attribute->name);
                continue;
            }
            if (($name === 'a' || $name === 'area') && $attribute->name === 'href') {
                continue;
            }
            $value = $attribute->value;
            if ($attribute->name === 'style') {
                $attribute->value = $this->rewriteStyles($value);
            } elseif ($attribute->name === 'srcset') {
                $attribute->value = $this->rewriteSourceSet($value);
            } elseif (in_array($attribute->name, self::ADDRESS_ATTRIBUTES, true) || $this->isAWikiAddress($value)) {
                $rewritten = $this->rewriteAddress($value);
                $needed = in_array($attribute->name, ['href', 'src', 'data'], true);
                if ($rewritten === null && $needed && in_array($name, ['img', 'source', 'script', 'link', 'audio', 'video', 'embed', 'object', 'iframe'], true)) {
                    $this->drop($element);

                    return;
                }
                $rewritten === null ? $element->removeAttribute($attribute->name) : $attribute->value = $rewritten;
            } elseif (str_contains($value, '<')) {
                $attribute->value = $this->withoutTheWiki($this->rewriteMarkupInAttribute($value));
            } elseif (preg_match($this->addresses->pattern(), $value) === 1) {
                $attribute->value = $this->withoutTheWiki($value);
            }
        }
        if ($name === 'script') {
            $element->textContent = $this->rewriteScript($element);
        } elseif ($name === 'style') {
            $element->textContent = $this->rewriteStyles((string)$element->textContent);
        } elseif ($name === 'template') {
            $element->innerHTML = $this->rewriteTemplate($element->innerHTML);
        }
    }

    /** Keeps htmx where what it asks for is a file of the export, and removes it everywhere else. */
    private function keepOnlyExportedRequests(Element $element): void
    {
        $address = $element->getAttribute('hx-get');
        $read = $address === null ? null : $this->addresses->read($address);
        $exported = isset($read['route']) && str_contains($read['route'], '/fragment') ? $this->site->addressOf($read, $this->page->language) : null;
        foreach (iterator_to_array($element->attributes) as $attribute) {
            if (str_starts_with($attribute->name, 'hx-') && ($exported === null || in_array($attribute->name, ['hx-boost', 'hx-push-url', 'hx-headers'], true))) {
                $element->removeAttribute($attribute->name);
            }
        }
        if ($exported !== null) {
            $element->setAttribute('hx-get', $exported);
        }
    }

    /** What a script copies into the page later is rewritten like the page. */
    private function rewriteTemplate(string $html): string
    {
        $document = HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR, 'UTF-8');
        foreach ($this->all($document, 'a[href], area[href]') as $link) {
            $this->rewriteLink($link);
        }
        foreach ($this->all($document, 'body *') as $element) {
            $this->rewriteElement($element);
        }

        return $document->body->innerHTML ?? '';
    }

    /** Follows the addresses in the HTML a tooltip or a popover keeps in an attribute. */
    private function rewriteMarkupInAttribute(string $markup): string
    {
        return (string)preg_replace_callback('~\b(href|src)=(["\'])(.*?)\2~i', function (array $found): string {
            $address = html_entity_decode($found[3], ENT_QUOTES | ENT_HTML5);

            return $found[1] . '=' . $found[2] . htmlspecialchars($this->rewriteAddress($address) ?? '', ENT_QUOTES) . $found[2];
        }, $markup);
    }

    private function isAWikiAddress(string $value): bool
    {
        return preg_match('~^(https?:)?//~i', $value) === 1 && $this->addresses->read($value) !== null;
    }

    /** The new address of anything that is not a link, null when it has no place in the export. */
    private function rewriteAddress(string $address): ?string
    {
        if ($this->files->isFile($address)) {
            return $this->files->take($address);
        }
        $read = $this->addresses->read($address);
        if ($read === null) {
            return $this->addresses->namesTheWiki($address) ? null : $address;
        }

        return $this->site->addressOf($read, $this->page->language);
    }

    private function rewriteStyles(string $css): string
    {
        return $this->withoutTheWiki((string)preg_replace_callback('~url\(\s*(["\']?)(.*?)\1\s*\)~i', function (array $found): string {
            if ($found[2] === 'files/') {
                return 'none';
            }

            return $this->files->isFile($found[2])
                ? 'url(' . $found[1] . ($this->files->take($found[2]) ?? 'data:,') . $found[1] . ')'
                : $found[0];
        }, $css));
    }

    private function rewriteSourceSet(string $sources): string
    {
        $kept = [];
        foreach (preg_split('~,\s+~', trim($sources)) ?: [] as $source) {
            [$address, $size] = explode(' ', trim($source), 2) + [1 => ''];
            $rewritten = $this->rewriteAddress($address);
            if ($rewritten !== null) {
                $kept[] = trim($rewritten . ' ' . $size);
            }
        }

        return implode(', ', $kept);
    }

    /** Points the files and pages a script names, plainly or inside JSON, at their copies. */
    private function rewriteScript(Element $element): string
    {
        $script = (string)$element->textContent;
        if (in_array((string)$element->getAttribute('type'), ['application/json', 'application/ld+json'], true)) {
            $data = json_decode($script, true);
            if (is_array($data)) {
                return json_encode($this->rewriteData($data), self::JSON_FLAGS);
            }
        }
        $script = (string)preg_replace_callback(
            '~"baseUrl":"(?:[^"\\\\]|\\\\.)*"~',
            fn (): string => '"staticSite":true,"baseUrl":window.location.origin+' . json_encode($this->addresses->siteFolder() . '/?', JSON_THROW_ON_ERROR),
            $script
        );
        $script = (string)preg_replace_callback('~(\\\\?["\'`])((?:[^"\'`\\\\\s<>]|\\\\/)+)\1~', function (array $found): string {
            $address = str_replace('\/', '/', $found[2]);
            if (!str_contains($address, '/') || (!$this->files->isFile($address) && !$this->isAWikiAddress($address))) {
                return $found[0];
            }
            $copied = $this->rewriteAddress($address);
            if ($copied === null) {
                return $this->isAWikiAddress($address) ? $found[1] . $found[1] : $found[0];
            }

            return $found[1] . (str_contains($found[2], '\/') ? str_replace('/', '\/', $copied) : $copied) . $found[1];
        }, $script);

        return $this->withoutTheWiki($script);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function rewriteData(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->rewriteData($value);
            } elseif (is_string($value) && str_contains($value, '<')) {
                $data[$key] = $this->withoutTheWiki($this->rewriteMarkupInAttribute($value));
            } elseif (is_string($value) && ($this->isAWikiAddress($value) || (str_contains($value, '/') && $this->files->isFile($value)))) {
                $data[$key] = $this->rewriteAddress($value) ?? '';
            } elseif (is_string($value)) {
                $data[$key] = $this->withoutTheWiki($value);
            }
        }

        return $data;
    }

    /** Replaces every address of the wiki left in a script, a style or an attribute, where no author wrote it to be read. */
    private function withoutTheWiki(string $text): string
    {
        return (string)preg_replace_callback($this->addresses->pattern(), function (array $found): string {
            $address = str_replace('\/', '/', $found[0]);
            $exported = $this->rewriteAddress($address) ?? $this->addresses->siteFolder() . '/';

            return $exported === $address ? $found[0] : (str_contains($found[0], '\/') ? str_replace('/', '\/', $exported) : $exported);
        }, $text);
    }

    /** Follows the addresses of the wiki an author wrote out, and notes those that lead nowhere in the export. */
    private function rewriteTexts(HTMLDocument $document): void
    {
        $hosts = implode('|', array_map(static fn (string $host): string => preg_quote($host, '~'), $this->addresses->wikiHosts()));
        $this->eachText($document, function (Node $text) use ($hosts): void {
            $written = (string)$text->textContent;
            $rewritten = (string)preg_replace_callback($this->addresses->pattern(), function (array $found): string {
                $address = rtrim($found[0], '.,;:!?)');
                $read = $this->addresses->read($address);
                $exported = $read === null ? null : (isset($read['file']) ? $this->files->take($address) : $this->site->addressOf($read, $this->page->language));

                return $exported === null ? $found[0] : ($this->addresses->inFull($exported) ?: $exported) . substr($found[0], strlen($address));
            }, $written);
            $rewritten = $this->addresses->withoutUnknownAddress($rewritten);
            if ($rewritten !== $written) {
                $text->textContent = $rewritten;
            }
            if ($hosts !== '' && preg_match('~(?<![\w.-])(?:https?://)?(?:' . $hosts . ')(?![\w-])[^\s"\'<>]*~i', $rewritten, $found) === 1) {
                $this->stillNamed[$found[0]] ??= $this->page->file;
            }
        });
    }

    /** @param callable(Node): void $do */
    private function eachText(Node $within, callable $do): void
    {
        foreach (iterator_to_array($within->childNodes) as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                $do($child);
            } elseif ($child->nodeType === XML_COMMENT_NODE) {
                if (preg_match($this->addresses->pattern(), (string)$child->textContent) === 1) {
                    $child->textContent = $this->withoutTheWiki((string)$child->textContent);
                }
            } elseif (!$child instanceof Element || !in_array($child->localName, ['script', 'style', 'template'], true)) {
                $this->eachText($child, $do);
            }
        }
    }

    /** Gives the page its public address and those of its translations, or none when the export does not know them. */
    private function describeThePage(HTMLDocument $document): void
    {
        if (count($this->page->alternates) > 1) {
            $document->documentElement?->setAttribute('lang', $this->page->language);
        }
        $own = $this->page->alternates[$this->page->language] ?? '';
        $address = $own === '' || str_ends_with($this->page->file, '404.html') ? '' : $this->addresses->inFull($own);
        foreach (['link[rel="canonical"]' => 'href', 'meta[property="og:url"]' => 'content'] as $selector => $attribute) {
            foreach ($this->all($document, $selector) as $element) {
                $address === '' ? $element->remove() : $element->setAttribute($attribute, $address);
            }
        }
        foreach ($this->all($document, 'meta[property="og:image"], meta[name="twitter:image"]') as $image) {
            $copied = (string)$image->getAttribute('content');
            $full = str_starts_with($copied, '/') ? $this->addresses->inFull($copied) : $copied;
            $full === '' ? $image->remove() : $image->setAttribute('content', $full);
        }
        if ($this->page->title !== '') {
            foreach ($this->all($document, 'title, meta[name="robots"]') as $element) {
                $element->localName === 'title' ? $element->textContent = $this->page->title : $element->remove();
            }
        }
        if ($address === '' || count($this->page->alternates) < 2) {
            return;
        }
        foreach ($this->page->alternates + ['x-default' => $this->page->alternates[$this->addresses->languages()[0]]] as $language => $alternate) {
            $link = $document->createElement('link');
            $link->setAttribute('rel', 'alternate');
            $link->setAttribute('hreflang', $language);
            $link->setAttribute('href', $this->addresses->inFull($alternate));
            $document->head?->append($link, "\n");
        }
    }

    private function mainOf(HTMLDocument $document): ?Element
    {
        return $document->querySelector('#yw-main') ?? $document->querySelector('[role="main"], main');
    }

    /** What a page calls itself: the wiki gives those that say nothing the name of the whole site. */
    private function titleOf(HTMLDocument $document): string
    {
        $title = trim((string)$document->querySelector('meta[property="og:title"]')?->getAttribute('content'));
        $site = trim((string)$document->querySelector('meta[property="og:site_name"]')?->getAttribute('content'));
        if ($title !== '' && $title !== $site) {
            return $title;
        }

        return trim((string)$this->mainOf($document)?->querySelector('h1, h2')?->textContent) ?: $this->page->tag;
    }

    private function summaryOf(HTMLDocument $document): string
    {
        $main = $this->mainOf($document);
        $text = $main === null ? '' : $this->addresses->withoutWikiAddresses($this->textOf($main));

        return mb_strlen($text) > 300 ? (string)preg_replace('/\s+\S*$/u', '', mb_substr($text, 0, 300)) . '…' : $text;
    }

    /** The sentences of an element, without its titles, menus, lists and scripts. */
    private function textOf(Element $element): string
    {
        $copy = $element->cloneNode(true);
        if (!$copy instanceof Element) {
            return '';
        }
        foreach ($this->all($copy, 'script, style, template, noscript, nav, h1, h2, h3, h4, h5, h6, form, .yw-entry-list, .page-tags, .yw-alert, .alert') as $aside) {
            $aside->remove();
        }

        return trim((string)preg_replace('/\s+/u', ' ', (string)$copy->textContent));
    }

    /** Sends `/?PageTag`, the address pages have on the wiki, to the exported page. */
    private function followOldAddresses(HTMLDocument $document): void
    {
        $script = $document->createElement('script');
        $values = json_encode([$this->addresses->siteFolder(), $this->addresses->homeTag(), $this->addresses->languages()], self::JSON_FLAGS);
        $script->textContent = <<<JS
            (function (site, home, languages) {
              var asked = /^\\?(?:wiki=)?([^=&\\/]+)(?:\\/show)?(?:&|$)/.exec(window.location.search);
              if (!asked) return;
              var tag = decodeURIComponent(asked[1]);
              var language = languages.indexOf(new URLSearchParams(window.location.search).get('lang'));
              var folder = languages.indexOf(tag.toLowerCase()) < 0 ? tag : tag + '-page';
              window.location.replace(site + '/' + (language > 0 ? languages[language] + '/' : '')
                + (tag === home ? '' : encodeURIComponent(folder) + '/') + window.location.hash);
            })(...{$values});
            JS;
        $document->head?->prepend($script);
    }
}
