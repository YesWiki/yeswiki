<?php

namespace YesWiki\Kernel\Service;

/** The addresses of this wiki's files, stored without the wiki's own so that they still answer once it moves: `yeswiki:api/files/photo/download`. */
final class OwnFileAddresses
{
    private const STORED = 'yeswiki:';

    private const FILE = 'api/files/[^/?&\s"\'\\\\()<>]+/download';

    /** @var (\Closure(): string)|null */
    private static ?\Closure $baseUrl = null;

    /** @param \Closure(): string $baseUrl asked each time, since a wiki can answer at another address while it is exported */
    public static function bind(\Closure $baseUrl): void
    {
        self::$baseUrl = $baseUrl;
    }

    /** That JSON or text as it is stored, over http or https and with or without the `?`. */
    public static function stored(string $text): string
    {
        $base = (string)preg_replace('~^https?://~i', '', rtrim(self::baseUrl(), '?'));
        if ($base === '' || !str_contains($text, 'api/files/')) {
            return $text;
        }

        return (string)preg_replace('~https?://' . preg_quote($base, '~') . '\??(' . self::FILE . ')~i', self::STORED . '$1', $text);
    }

    /** That stored JSON or text with the wiki's address back in it. */
    public static function complete(string $text): string
    {
        $base = self::baseUrl();
        if ($base === '' || !str_contains($text, self::STORED)) {
            return $text;
        }

        return (string)preg_replace_callback('~' . self::STORED . '(' . self::FILE . ')~', static fn (array $found): string => $base . $found[1], $text);
    }

    private static function baseUrl(): string
    {
        return self::$baseUrl === null ? '' : (self::$baseUrl)();
    }
}
