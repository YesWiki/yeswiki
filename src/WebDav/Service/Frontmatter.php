<?php

namespace YesWiki\WebDav\Service;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** The YAML block at the top of a Markdown file, written the way Obsidian writes its properties. */
class Frontmatter
{
    private const DATE = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2})?$/';

    /**
     * @return array{0: array<array-key, mixed>, 1: string} the properties, and the text under them
     *
     * @throws ParseException
     */
    public function split(string $text): array
    {
        if (preg_match('/\A(?:\x{FEFF})?---[ \t]*\R(?:(.*?)\R)??---[ \t]*(?:\R|\z)/su', $text, $match) !== 1) {
            return [[], $text];
        }
        $properties = Yaml::parse($match[1] ?? '', Yaml::PARSE_DATETIME) ?? [];
        if (!is_array($properties)) {
            return [[], $text];
        }

        return [self::plain($properties), substr($text, strlen($match[0]))];
    }

    /** @param array<array-key, mixed> $properties */
    public function join(array $properties, string $body): string
    {
        if ($properties === [] && !str_starts_with($body, '---')) {
            return $body;
        }
        $lines = '';
        foreach ($properties as $key => $value) {
            $lines .= self::property((string)$key, $value);
        }

        return "---\n{$lines}---\n{$body}";
    }

    private static function property(string $key, mixed $value): string
    {
        $name = Yaml::dump($key) . ':';
        if ($value === null || $value === '' || $value === []) {
            return "{$name}\n";
        }
        if (is_scalar($value)) {
            return "{$name} " . self::scalar($value) . "\n";
        }
        if (is_array($value) && array_is_list($value) && $value === array_filter($value, 'is_scalar')) {
            return "{$name}\n" . implode('', array_map(static fn ($item): string => '  - ' . self::scalar($item) . "\n", $value));
        }

        return Yaml::dump([$key => $value], 8, 2);
    }

    private static function scalar(bool|int|float|string $value): string
    {
        if (is_string($value) && preg_match(self::DATE, $value) === 1) {
            return $value;
        }
        $written = Yaml::dump($value);

        return is_string($value) && preg_match('/^[\'"]|\n/', $written) === 1
            ? (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : $written;
    }

    /** The same value with its dates back as text. */
    private static function plain(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map([self::class, 'plain'], $value);
        }
        if (!$value instanceof \DateTimeInterface) {
            return $value;
        }
        if ($value->getOffset() !== 0) {
            return $value->format('c');
        }

        return $value->format($value->format('His') === '000000' ? 'Y-m-d' : 'Y-m-d\TH:i:s');
    }
}
