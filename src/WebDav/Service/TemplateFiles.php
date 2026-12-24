<?php

namespace YesWiki\WebDav\Service;

use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Symfony\Component\Yaml\Exception\ParseException;
use YesWiki\Identity\Service\AclService;
use YesWiki\Render\Service\TemplateOverrides;

/** Each template the administration changed as a Markdown file: its path as a property, then its Twig in a code block. */
final class TemplateFiles implements BuiltFiles
{
    public const FOLDER = 'templates';

    public function __construct(
        private readonly TemplateOverrides $overrides,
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
        return $this->acls->isAdmin();
    }

    public function names(): array
    {
        return $this->isOffered() ? $this->timesByName() : [];
    }

    public function read(string $name): ?string
    {
        $path = $this->isOffered() ? $this->pathOf($name) : null;
        $twig = $path === null ? null : $this->overrides->read($path);
        if ($path === null || $twig === null) {
            return null;
        }
        preg_match_all('/`+/', $twig, $runs);
        $fence = str_repeat('`', max(3, 1 + max([0, ...array_map('strlen', $runs[0])])));

        return $this->frontmatter->join(['path' => $path], "{$fence}twig\n{$twig}\n{$fence}\n");
    }

    public function save(string $name, string $text): void
    {
        $this->isOffered() ?: throw new Forbidden(_t('BAZ_DROIT_INSUFFISANT'));
        try {
            [$properties, $body] = $this->frontmatter->split($text);
        } catch (ParseException $e) {
            throw new BadRequest(_t('WEBDAV_BROKEN_FRONTMATTER', ['error' => $e->getMessage()]));
        }
        $path = is_string($properties['path'] ?? null) ? $properties['path'] : $this->pathOf($name) ?? throw new BadRequest(_t('WEBDAV_TEMPLATE_NEEDS_A_PATH'));
        $twig = preg_match('/\A\s*(`{3,})[^\n`]*\n(.*)\n\1\s*\z/s', $body, $match) === 1 ? $match[2] : $body;
        try {
            $expected = TemplateOverrides::tagFor($path) . FileNames::EXTENSION;
            $expected === $name ?: throw new BadRequest(_t('WEBDAV_TEMPLATE_NAME', ['name' => $expected]));
            $this->overrides->save($path, $twig);
        } catch (\InvalidArgumentException $e) {
            throw new BadRequest($e->getMessage());
        }
    }

    public function delete(string $name): void
    {
        $this->isOffered() ?: throw new Forbidden(_t('BAZ_DROIT_INSUFFISANT'));
        $path = $this->pathOf($name);
        if ($path !== null) {
            $this->overrides->delete($path);
        }
    }

    /** @return array<string, string> */
    private function timesByName(): array
    {
        $times = [];
        foreach ($this->overrides->all() as ['tag' => $tag, 'time' => $time]) {
            $times[$tag . FileNames::EXTENSION] = $time;
        }

        return $times;
    }

    private function pathOf(string $name): ?string
    {
        foreach ($this->overrides->all() as ['tag' => $tag, 'path' => $path]) {
            if ($tag . FileNames::EXTENSION === $name) {
                return $path;
            }
        }

        return null;
    }
}
