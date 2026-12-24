<?php

namespace YesWiki\WebDav\Service;

use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Symfony\Component\Yaml\Exception\ParseException;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Exception\ListInUseException;
use YesWiki\Content\Exception\TrashedTagException;
use YesWiki\Content\Service\ListManager;
use YesWiki\Content\Service\ListOverview;
use YesWiki\Content\Service\PageManager;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Routing\ReservedTags;

/** Each list as a Markdown file: its title as a property, then one `- id: label` line per value, indented under its parent. */
final class ListFiles implements BuiltFiles
{
    public const FOLDER = 'lists';
    private const LINE = '/^([ \t]*)[-*+][ \t]+([^:]+?)[ \t]*:[ \t]*(.*?)[ \t]*$/u';

    public function __construct(
        private readonly ListManager $lists,
        private readonly ListOverview $overview,
        private readonly PageManager $pages,
        private readonly AclService $acls,
        private readonly Frontmatter $frontmatter,
    ) {
    }

    public function folder(): string
    {
        return self::FOLDER;
    }

    public function isOffered(): bool
    {
        return true;
    }

    public function names(): array
    {
        $names = [];
        foreach ($this->pages->tagsOfType(PageType::LIST) as $tag) {
            if ($this->acls->hasAccess('read', $tag)) {
                $names[$tag . FileNames::EXTENSION] = (string)($this->pages->getOne($tag)['time'] ?? '');
            }
        }

        return $names;
    }

    public function read(string $name): ?string
    {
        $tag = self::tagOf($name);
        $list = $this->acls->hasAccess('read', $tag) ? $this->lists->getUntranslated($tag) : null;

        return $list === null ? null : $this->frontmatter->join(['title' => (string)($list['title'] ?? '')], self::lines((array)($list['nodes'] ?? [])));
    }

    public function save(string $name, string $text): void
    {
        $tag = self::tagOf($name);
        try {
            [$properties, $body] = $this->frontmatter->split($text);
        } catch (ParseException $e) {
            throw new BadRequest(_t('WEBDAV_BROKEN_FRONTMATTER', ['error' => $e->getMessage()]));
        }
        $list = $this->lists->getUntranslated($tag);
        $known = [];
        self::byId((array)($list['nodes'] ?? []), $known);
        $rows = [];
        foreach (preg_split('/\R/u', $body) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (preg_match(self::LINE, $line, $match) !== 1) {
                throw new BadRequest(_t('WEBDAV_LIST_LINE', ['line' => trim($line)]));
            }
            $rows[] = [strlen(str_replace("\t", '    ', $match[1])), $match[2], $match[3]];
        }
        $nodes = self::nested($rows, $known);
        $title = is_scalar($properties['title'] ?? null) ? (string)$properties['title'] : (string)($list['title'] ?? $tag);
        if ($list !== null) {
            $this->overview->mayEdit($tag) ?: throw new Forbidden(_t('BAZ_DROIT_INSUFFISANT'));
            $this->lists->update($tag, $title, $nodes);

            return;
        }
        $this->overview->mayCreate() ?: throw new Forbidden(_t('BAZ_DROIT_INSUFFISANT'));
        if (preg_match('/^\p{L}[\p{L}0-9_-]*$/u', $tag) !== 1 || ReservedTags::isReserved($tag) || !empty($this->pages->getOne($tag))) {
            throw new Conflict(_t('BAZ_ENTRY_TAG_ALREADY_USED', ['tag' => $tag]));
        }
        try {
            $this->lists->create($title, $nodes, $tag);
        } catch (TrashedTagException $e) {
            throw new Conflict($e->getMessage());
        }
    }

    public function delete(string $name): void
    {
        $tag = self::tagOf($name);
        $this->overview->mayDelete($tag) ?: throw new Forbidden(_t('BAZ_DROIT_INSUFFISANT'));
        try {
            $this->lists->delete($tag, true);
        } catch (ListInUseException $e) {
            throw new Conflict($e->getMessage());
        }
    }

    private static function tagOf(string $name): string
    {
        return str_ends_with($name, FileNames::EXTENSION) ? substr($name, 0, -strlen(FileNames::EXTENSION)) : throw new Forbidden(_t('WEBDAV_MARKDOWN_ONLY'));
    }

    /** @param array<array-key, mixed> $nodes */
    private static function lines(array $nodes, int $depth = 0): string
    {
        $lines = '';
        foreach ($nodes as $node) {
            $label = preg_replace('/\s*\R\s*/u', ' ', is_scalar($node['label'] ?? null) ? (string)$node['label'] : '');
            $lines .= str_repeat('    ', $depth) . rtrim("- {$node['id']}: {$label}") . "\n" . self::lines((array)($node['children'] ?? []), $depth + 1);
        }

        return $lines;
    }

    /**
     * @param array<array-key, mixed>                $nodes
     * @param array<string, array<array-key, mixed>> $known the stored values by id, filled here
     */
    private static function byId(array $nodes, array &$known): void
    {
        foreach (array_filter($nodes, 'is_array') as $node) {
            $known[(string)($node['id'] ?? '')] = $node;
            self::byId((array)($node['children'] ?? []), $known);
        }
    }

    /**
     * The values written under that indent, each keeping what the file does not say about it.
     *
     * @param list<array{int, string, string}>       $rows  indent, id and label of each line still to place
     * @param array<string, array<array-key, mixed>> $known
     *
     * @return list<array<string, mixed>>
     */
    private static function nested(array &$rows, array $known, int $above = -1): array
    {
        $nodes = [];
        while ($rows !== [] && $rows[0][0] > $above) {
            [$indent, $id, $label] = array_shift($rows);
            $stored = $known[$id] ?? [];
            $nodes[] = ['id' => $stored['id'] ?? $id, 'label' => $label, 'children' => self::nested($rows, $known, $indent)] + $stored;
        }

        return $nodes;
    }
}
