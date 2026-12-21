<?php

namespace YesWiki\Test\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use YesWiki\Render\Service\PublicSite;

/** Addresses of the wiki turned into those of the static site named by `public_url`. */
class PublicSiteTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function addresses(): iterable
    {
        yield 'a page' => ['https://wiki.example/?MaPage', 'https://site.example/MaPage/'];
        yield 'a page and a fragment' => ['https://wiki.example/?MaPage#haut', 'https://site.example/MaPage/#haut'];
        yield 'a page by its tag' => ['MaPage', 'https://site.example/MaPage/'];
        yield 'the home page' => ['https://wiki.example/?Accueil', 'https://site.example/'];
        yield 'the wiki itself' => ['https://wiki.example/', 'https://site.example/'];
        yield 'a file' => ['https://wiki.example/files/a%20b.png', 'https://site.example/files/a%20b.png'];
        yield 'what only the wiki does' => ['https://wiki.example/?MaPage/edit', 'https://site.example/'];
        yield 'the api' => ['https://wiki.example/?api/entries/rss&id=3', 'https://site.example/'];
        yield 'an address of the site' => ['https://site.example/MaPage/', 'https://site.example/MaPage/'];
        yield 'another site' => ['https://other.example/?MaPage', 'https://other.example/?MaPage'];
        yield 'a longer host' => ['https://wiki.example.org/?MaPage', 'https://wiki.example.org/?MaPage'];
        yield 'a mail address' => ['mailto:a@wiki.example', 'mailto:a@wiki.example'];
        yield 'a place in the page' => ['#haut', '#haut'];
    }

    private function site(string $publicUrl = 'https://site.example/'): PublicSite
    {
        return new PublicSite(new ParameterBag(['base_url' => 'https://wiki.example/?', 'public_url' => $publicUrl, 'root_page' => 'Accueil']));
    }

    #[DataProvider('addresses')]
    public function testAnAddress(string $address, string $expected): void
    {
        $this->assertSame($expected, $this->site()->addressOf($address));
        $this->assertSame($address, $this->site('')->addressOf($address));
    }

    public function testLinksAndBareAddressesOfATextAreRewritten(): void
    {
        $this->assertSame(
            '<p><a href="https://site.example/MaPage/">x</a> https://site.example/MaPage/ <a href="https://o.example/?a&amp;b">y</a></p>',
            $this->site()->rewrite('<p><a href="MaPage">x</a> https://wiki.example/?MaPage <a href="https://o.example/?a&amp;b">y</a></p>')
        );
    }

    public function testWithoutAStaticSiteTheWikiGoesByItsOwnAddress(): void
    {
        $this->assertSame('https://wiki.example/?', $this->site('')->baseUrl());
        $this->assertSame('https://site.example/?', $this->site()->baseUrl());
        $this->assertFalse($this->site('')->holds('https://site.example/'));
        $this->assertFalse($this->site()->holds('https://site.example.org/'));
    }
}
