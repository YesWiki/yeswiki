<?php

namespace YesWiki\Test\WebDav;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Exception\ParseException;
use YesWiki\WebDav\Service\Frontmatter;

/** A Markdown file splits into properties and text, and joins back into the same file. */
class FrontmatterTest extends TestCase
{
    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function files(): iterable
    {
        yield 'text alone' => [[], "# Titre\n\nTexte\n"];
        yield 'empty' => [[], ''];
        yield 'text opening with a rule' => [[], "---\nsuite\n"];
        yield 'values YAML would read as something else' => [['cp' => '01000', 'oui' => 'yes', 'note' => 'a: b # c', 'quote' => 'dit "non"'], 'x'];
        yield 'dates' => [['jour' => '2027-03-14', 'heure' => '2027-03-14T18:30:00'], 'x'];
        yield 'lists and nothing' => [['tags' => ['un', 'deux'], 'vide' => ''], "x\n"];
        yield 'several lines' => [['adresse' => "1 rue A\n75000 Paris"], 'x'];
    }

    /** @param array<string, mixed> $properties */
    #[DataProvider('files')]
    public function testAFileComesBackAsItWas(array $properties, string $body): void
    {
        $frontmatter = new Frontmatter();
        [$read, $text] = $frontmatter->split($frontmatter->join($properties, $body));

        $this->assertSame($body, $text);
        $this->assertSame($properties, array_map(static fn (mixed $value): mixed => $value ?? '', $read));
    }

    public function testBrokenPropertiesAreRefused(): void
    {
        $this->expectException(ParseException::class);
        (new Frontmatter())->split("---\na: [b\n---\ntexte");
    }
}
