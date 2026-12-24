<?php

namespace YesWiki\Content\Entity;

use YesWiki\Kernel\Service\OwnFileAddresses;

/** The one shape of `pages.body` (ticket 09). */
class PageBody
{
    /** Wiki markup, for the Content types that have prose: pages and comments. */
    public const CONTENT = 'content';

    /** Page keywords, a list of strings (ticket 09 moved these out of `triples`). */
    public const KEYWORDS = 'keywords';

    /** Display title. */
    public const TITLE = 'title';

    /**
     * JSON flags used everywhere a body is written, so a value survives a decode/encode round trip unchanged.
     */
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * Decode a stored body, the addresses of the wiki's files in full.
     *
     * @return array<string, mixed>
     */
    public static function decode(?string $stored): array
    {
        $stored = OwnFileAddresses::complete((string)$stored);
        if (trim($stored) === '') {
            return [];
        }

        $decoded = json_decode($stored, true);

        return is_array($decoded) ? $decoded : [self::CONTENT => $stored];
    }

    /**
     * Encode a body for storage, the addresses of the wiki's files without its own.
     *
     * @param array<array-key, mixed> $body
     */
    public static function encode(array $body): string
    {
        return OwnFileAddresses::stored(self::json($body));
    }

    /**
     * A body as JSON for whoever asks for it, every address in full.
     *
     * @param array<array-key, mixed> $body
     */
    public static function json(array $body): string
    {
        return (string)json_encode((object)Translations::forEncoding($body), self::JSON_FLAGS);
    }

    /**
     * The wiki markup of a decoded body, or '' for Content types that have none.
     *
     * @param array<string, mixed> $body
     */
    public static function content(array $body): string
    {
        return (string)($body[self::CONTENT] ?? '');
    }

    /** The text of the first `#` or `##` heading outside code blocks, or of a legacy `======` one, '' when there is none. */
    public static function heading(string $content): string
    {
        $prose = (string)preg_replace('/^(`{3,}|~{3,}).*?^\1[ \t]*$/ms', '', $content);
        if (preg_match('/^ {0,3}#{1,2}[ \t]+(.+?)[ \t]*#*[ \t]*$/m', $prose, $match) === 1) {
            return trim($match[1]);
        }
        foreach (['/={6}(.*)={6}/U', '/={5}(.*)={5}/U'] as $legacy) {
            if (preg_match($legacy, $content, $match) === 1 && trim($match[1]) !== '') {
                return trim($match[1]);
            }
        }

        return '';
    }

    /**
     * Whether two decoded bodies hold the same data, ignoring key order.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public static function equals(array $a, array $b): bool
    {
        self::ksortRecursive($a);
        self::ksortRecursive($b);

        return $a === $b;
    }

    /**
     * @param array<string, mixed> $array
     */
    private static function ksortRecursive(array &$array): void
    {
        ksort($array);
        foreach ($array as &$value) {
            if (is_array($value)) {
                self::ksortRecursive($value);
            }
        }
    }
}
