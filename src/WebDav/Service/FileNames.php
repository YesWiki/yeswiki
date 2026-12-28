<?php

namespace YesWiki\WebDav\Service;

use League\CommonMark\Normalizer\SlugNormalizer;
use Symfony\Component\String\UnicodeString;
use YesWiki\Content\Service\FileManager;
use YesWiki\Content\Service\PageManager;
use YesWiki\Kernel\Service\CachesTheDatabase;
use YesWiki\Kernel\Service\TripleStore;

/** What a synced file says that the wiki has no place for, one triple per Content: a file name no tag can hold, properties no field has, the last synced revision and the file as it was sent. */
class FileNames implements CachesTheDatabase
{
    public const PROPERTY = 'http://outils-reseaux.org/_vocabulary/webdav';
    public const EXTENSION = '.md';

    public const CODE = '(?:```.*?```|`[^`\n]*`|\{\{.*?\}\})(*SKIP)(*FAIL)|';

    /** @var array<array-key, array<string, mixed>>|null */
    private ?array $notes = null;

    public function __construct(private readonly TripleStore $triples, private readonly PageManager $pages)
    {
    }

    public function startNewRequest(): void
    {
        $this->notes = null;
    }

    /** @return array<string, mixed> what is kept beside that Content: `name`, `extra`, `revision`, `since`, `by`, `sent`, `missing`; for an attached file `file`, `held`, `sums` */
    public function notes(string $tag): array
    {
        return $this->allNotes()[$tag] ?? [];
    }

    /** @param array<string, mixed> $changes a null or empty value removing its key */
    public function note(string $tag, array $changes): void
    {
        $before = $this->notes($tag);
        $after = array_filter($changes + $before, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
        if ($after === $before) {
            return;
        }
        $this->notes[$tag] = $after;
        $this->triples->delete($tag, self::PROPERTY, null, '', '');
        if ($after !== []) {
            $this->triples->create($tag, self::PROPERTY, (string)json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '', '');
        }
    }

    /** The name of a Content's file, without its extension. */
    public function nameOf(string $tag): string
    {
        $name = (string)($this->notes($tag)['name'] ?? '');

        return $name === '' || $this->pages->typeOf($name) !== null ? $tag : $name;
    }

    /** The tag of the Content a file name stands for, whether it exists yet or not. */
    public function tagOf(string $name): string
    {
        $name = self::normalized($name);
        if (PageManager::isReachableTag($name) && $this->pages->typeOf($name) !== null) {
            return $name;
        }

        return $this->tagWith('name', $name) ?? self::slug($name);
    }

    /** The first tag whose note of that kind is that value. */
    public function tagWith(string $kind, string $value): ?string
    {
        foreach ($this->allNotes() as $tag => $notes) {
            if (($notes[$kind] ?? null) === $value) {
                return (string)$tag;
            }
        }

        return null;
    }

    /** @return list<string> the files that Content shows and the wiki does not have yet */
    public function missing(string $tag): array
    {
        return array_values(array_map('strval', (array)($this->notes($tag)['missing'] ?? [])));
    }

    /** @return list<string> the tags of the pages and entries that show a file the wiki does not have yet */
    public function tagsMissing(string $file): array
    {
        return array_map('strval', array_keys(array_filter($this->allNotes(), static fn (array $notes): bool => in_array($file, (array)($notes['missing'] ?? []), true))));
    }

    /** Whether a name in a link is a picture's or a document's rather than a page's. */
    public function isFile(string $name): bool
    {
        return !str_ends_with($name, self::EXTENSION) && FileManager::familyOf('', $name) !== 'other' && $this->pages->typeOf($name) === null;
    }

    /** The tag a name becomes, '' when nothing in it can be part of one. */
    public static function slug(string $name): string
    {
        return trim((string)preg_replace('/[^\p{L}\-_.0-9]+/u', '-', self::normalized($name)), '-.');
    }

    /** One spelling per name: macOS sends its accents apart from their letters. */
    public static function normalized(string $name): string
    {
        return trim((new UnicodeString($name))->normalize()->toString());
    }

    /** The tag inside `[[Name]]` or `[[Name|text]]`, or of a bare name. */
    public function tagInLink(string $link): string
    {
        $name = preg_match('/^\[\[([^\]|#]+)/', trim($link), $match) === 1 ? $match[1] : $link;

        return $this->tagOf(basename($name, self::EXTENSION));
    }

    /** A name as the address of a Markdown link. */
    public static function inLink(string $name): string
    {
        return strtr($name, ['%' => '%25', ' ' => '%20', '(' => '%28', ')' => '%29', '#' => '%23', '?' => '%3F']);
    }

    /** Points the links of a wiki text at the files' own names. */
    public function linksForFiles(string $text): string
    {
        if (array_filter(array_column($this->allNotes(), 'name')) === []) {
            return $text;
        }

        return (string)preg_replace_callback('/' . self::CODE . '\]\(([\p{L}\-_.0-9]+)(#[^)\s]*)?\)/su', function (array $match): string {
            $name = $this->nameOf($match[1]);

            return $name === $match[1] ? $match[0] : '](' . self::inLink($name) . ($match[2] ?? '') . ')';
        }, $text);
    }

    /** Turns `[[Name#Heading|text]]` and links to files into the wiki's own `[text](Tag#toc-heading)`. */
    public function linksForWiki(string $text): string
    {
        $text = (string)preg_replace_callback('/' . self::CODE . '(?<!!)\[\[([^\]\n|#\\\\]*)(?:#([^\]\n|\\\\]*))?(?:\\\\?\|([^\]\n]+))?\]\]/su', function (array $match): string {
            $name = basename(trim($match[1]), self::EXTENSION);
            $heading = trim($match[2] ?? '');
            $tag = $name === '' || $this->isFile($name) ? '' : $this->tagOf($name);
            if ($tag === '' && ($name !== '' || $heading === '' || $heading[0] === '^')) {
                return $match[0];
            }

            return '[' . trim($match[3] ?? ($name === '' ? $heading : $name)) . "]({$tag}" . self::anchorOf($heading) . ')';
        }, $text);

        return (string)preg_replace_callback('/' . self::CODE . '\]\(([^)\s:#?]+)(#[^)\s]*)?\)/su', function (array $match): string {
            $target = rawurldecode($match[1]);
            $name = str_ends_with($target, self::EXTENSION) ? basename($target, self::EXTENSION) : $target;
            $tag = !$this->isFile(basename($name)) && ($name !== $target || !PageManager::isReachableTag($name) && !str_contains($name, '/')) ? $this->tagOf($name) : '';
            $anchor = $match[2] ?? '';

            return $tag === '' ? $match[0] : "]({$tag}" . ($name === $target ? $anchor : self::anchorOf(rawurldecode(substr($anchor, 1)))) . ')';
        }, $text);
    }

    /** The anchor the wiki gives that heading, '' for none and for a block of Obsidian's. */
    private static function anchorOf(string $heading): string
    {
        $slug = $heading === '' || $heading[0] === '^' ? '' : (new SlugNormalizer())->normalize($heading);

        return $slug === '' ? '' : "#toc-{$slug}";
    }

    /** @return array<array-key, array<string, mixed>> the notes of every Content, by tag */
    private function allNotes(): array
    {
        if ($this->notes !== null) {
            return $this->notes;
        }
        $notes = [];
        foreach ($this->triples->getMatching(null, self::PROPERTY, null, '=', '=', '=') as $row) {
            $notes[(string)$row['resource']] = json_decode((string)$row['value'], true) ?: [];
        }

        return $this->notes = $notes;
    }
}
