<?php

namespace YesWiki\Render\SiteExport;

use Symfony\Component\HttpFoundation\Response;

/** The RSS feeds of the exported site: the wiki says which contents a feed lists, the export writes them. */
final class SiteFeeds
{
    private const NS_ATOM = 'http://www.w3.org/2005/Atom';
    private const LATEST = 50;
    private const COMMENTS = 'dernierscommentairesrss';

    /** @var array<string, array{language: string, title: string, tags: list<string>}|null> file => the feed, null when it would be empty */
    private array $feeds = [];

    /**
     * @param \Closure(string, array<string, string>): Response $visit
     * @param list<string>                                      $latest     the tags of the exported contents, last changed first
     * @param array<int, string>                                $formLabels
     */
    public function __construct(
        private readonly WikiAddresses $addresses,
        private readonly \Closure $visit,
        private readonly array $latest,
        private readonly array $formLabels,
        private readonly string $siteName,
    ) {
    }

    /**
     * The exported address of the feed a route of the wiki answers with, null when it is not one or lists nothing.
     *
     * @param array<array-key, mixed> $query
     */
    public function address(string $route, array $query, string $language, ExportedSite $site): ?string
    {
        if ($this->addresses->inFull('/') === '') {
            return null;
        }
        $route = mb_strtolower($route);
        if (str_ends_with($route, '/xml') && !str_starts_with($route, self::COMMENTS)) {
            return $this->general($language);
        }
        $source = match (true) {
            $route === 'api/tags/rss' => 'api/tags/rss',
            $route === 'api/entries/rss', str_ends_with($route, '/rss') => 'api/entries/rss',
            default => null,
        };
        if ($source === null) {
            return null;
        }
        $query = array_filter($query, static fn (mixed $value): bool => is_string($value) && $value !== '');
        ksort($query);
        $id = (string)($query['id'] ?? '');
        $name = match (true) {
            $source === 'api/entries/rss' && $query === [] => 'entries',
            $source === 'api/entries/rss' && array_keys($query) === ['id'] && ctype_digit($id) => "form-$id",
            default => substr(hash('sha256', $source . '?' . http_build_query($query)), 0, 12),
        };
        $file = $this->addresses->languageFolder($language) . "feeds/$name.xml";
        if (!array_key_exists($file, $this->feeds)) {
            $tags = $this->listed(($this->visit)($source, array_map('strval', $query) + ['lang' => $language]), $site);
            $label = ctype_digit($id) ? $this->formLabels[(int)$id] ?? '' : (string)($query['tags'] ?? '');
            $this->feeds[$file] = $tags === [] ? null : [
                'language' => $language,
                'title' => $this->siteName . ($label === '' ? '' : " : $label"),
                'tags' => $tags,
            ];
        }

        return $this->feeds[$file] === null ? null : $this->addresses->of($file);
    }

    /** The exported address of the feed of the latest changes, null without a public address. */
    public function general(string $language): ?string
    {
        if ($this->addresses->inFull('/') === '' || $this->latest === []) {
            return null;
        }
        $file = $this->addresses->languageFolder($language) . 'feed.xml';
        $this->feeds[$file] ??= ['language' => $language, 'title' => $this->siteName, 'tags' => array_slice($this->latest, 0, self::LATEST)];

        return $this->addresses->of($file);
    }

    /** @return list<string> the exported contents a feed of the wiki links to, in its order */
    private function listed(Response $feed, ExportedSite $site): array
    {
        $document = new \DOMDocument();
        if ($feed->getStatusCode() !== Response::HTTP_OK || !@$document->loadXML((string)$feed->getContent(), LIBXML_NONET)) {
            return [];
        }
        $tags = [];
        foreach ($document->getElementsByTagName('item') as $item) {
            $address = (string)$item->getElementsByTagName('link')->item(0)?->textContent;
            $tag = $site->page((string)($this->addresses->read($address)['route'] ?? ''));
            if ($tag !== null) {
                $tags[$tag] = $tag;
            }
        }
        $count = $document->getElementsByTagName('count')->item(0)?->textContent;

        return $count === '0' ? [] : array_values($tags);
    }

    /**
     * Every feed asked for, as XML.
     *
     * @param array<string, array<array-key, PageDescription>> $descriptions language => tag => what the page says of itself
     *
     * @return iterable<string, string> file => contents
     */
    public function documents(array $descriptions): iterable
    {
        foreach ($this->feeds as $file => $feed) {
            if ($feed !== null) {
                yield $file => $this->document($file, $feed, $descriptions[$feed['language']] ?? []);
            }
        }
    }

    public function count(): int
    {
        return count(array_filter($this->feeds));
    }

    /**
     * @param array{language: string, title: string, tags: list<string>} $feed
     * @param array<array-key, PageDescription>                          $descriptions
     */
    private function document(string $file, array $feed, array $descriptions): string
    {
        $document = new \DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;
        $rss = $document->createElement('rss');
        $rss->setAttribute('version', '2.0');
        $document->appendChild($rss);
        $channel = $document->createElement('channel');
        $rss->appendChild($channel);
        $add = static function (\DOMElement $parent, string $name, string $value) use ($document): void {
            $element = $document->createElement($name);
            $element->appendChild($document->createTextNode((string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value)));
            $parent->appendChild($element);
        };
        $add($channel, 'title', $feed['title']);
        $add($channel, 'link', $this->addresses->inFull($this->addresses->of($this->addresses->languageFolder($feed['language']) . 'index.html')));
        $add($channel, 'description', $feed['title']);
        $add($channel, 'language', $feed['language']);
        $self = $document->createElementNS(self::NS_ATOM, 'atom:link');
        $self->setAttribute('href', $this->addresses->inFull($this->addresses->of($file)));
        $self->setAttribute('rel', 'self');
        $self->setAttribute('type', 'application/rss+xml');
        $channel->appendChild($self);

        foreach ($feed['tags'] as $tag) {
            $description = $descriptions[$tag] ?? null;
            if ($description === null) {
                continue;
            }
            $address = $this->addresses->inFull($description->address);
            $item = $document->createElement('item');
            $add($item, 'title', $description->title);
            $add($item, 'link', $address);
            $add($item, 'guid', $address);
            $add($item, 'description', $description->summary);
            $changed = strtotime($description->changed);
            if ($changed !== false) {
                $add($item, 'pubDate', date(\DATE_RSS, $changed));
            }
            $channel->appendChild($item);
        }

        return (string)$document->saveXML();
    }
}
