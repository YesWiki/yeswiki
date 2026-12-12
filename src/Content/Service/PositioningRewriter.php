<?php

namespace YesWiki\Content\Service;

/** Moves the alignment and float classes of component tags to the block's `{...}` line. */
final class PositioningRewriter
{
    /** Per action, each class that placed it and the alignment it becomes; '' is the default, written as nothing. */
    public const POSITIONING = [
        'attach' => ['left' => '', 'center' => 'center', 'right' => 'right', 'pull-left' => '', 'pull-right' => 'right'],
        'video' => ['pull-left' => '', 'pull-right' => 'right'],
        'pdf' => ['pull-left' => '', 'pull-right' => 'right'],
        'button' => ['pull-left' => '', 'pull-right' => 'right'],
        'section' => ['text-left' => '', 'text-center' => 'center', 'text-right' => 'right', 'text-justify' => 'justify'],
    ];

    /** Per action, each class that drew a shadow and the shadow it becomes. */
    public const SHADOWS = [
        'attach' => ['lightshadow' => 'sm'],
    ];

    private const TAG = '/\{\{(attach|video|pdf|button|section)\b((?:[^}"]|"[^"]*")*)\}\}/';

    private const ATTRIBUTE_LINE = '/^\{(?!\{)[^{}]*\}$/';

    /** A tag's classes without the ones that placed it. */
    public static function withoutPositioning(string $action, string $classes): string
    {
        $dropped = self::POSITIONING[$action] ?? [];
        $shadows = self::SHADOWS[$action] ?? [];
        $kept = [];
        foreach (preg_split('/\s+/', trim($classes)) ?: [] as $class) {
            if ($class === '' || array_key_exists($class, $dropped)) {
                continue;
            }
            $kept[] = isset($shadows[$class]) ? 'yw-shadow-' . $shadows[$class] : $class;
        }

        return implode(' ', array_unique($kept));
    }

    /**
     * Rewrite every string of a stored body.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed>|null the body, or null when nothing changed
     */
    public function rewriteBody(array $body, int &$inline = 0): ?array
    {
        $changed = false;
        array_walk_recursive($body, function (&$value) use (&$changed, &$inline): void {
            if (!is_string($value) || !str_contains($value, '{{')) {
                return;
            }
            $rewritten = $this->rewriteText($value, $inline);
            if ($rewritten !== $value) {
                $value = $rewritten;
                $changed = true;
            }
        });

        return $changed ? $body : null;
    }

    /** Rewrite one text, counting in `$inline` the tags inside a paragraph that lost their placement. */
    public function rewriteText(string $text, int &$inline = 0): string
    {
        $lines = explode("\n", $text);
        $out = [];
        foreach ($lines as $line) {
            $look = ['align' => '', 'shadow' => ''];
            $tags = 0;
            $rewritten = (string)preg_replace_callback(self::TAG, function (array $match) use (&$look, &$tags): string {
                $tags++;

                return $this->rewriteTag($match, $look);
            }, $line);
            if ($rewritten === $line || ($look['align'] === '' && $look['shadow'] === '')) {
                $out[] = $rewritten;
                continue;
            }
            $previous = $out === [] ? '' : trim((string)end($out));
            $alone = $tags === 1 && preg_match(self::TAG, trim($rewritten), $only) === 1 && $only[0] === trim($rewritten);
            $opensABlock = $previous === '' || str_starts_with($previous, '{{') || preg_match(self::ATTRIBUTE_LINE, $previous) === 1;
            if (!$alone || !$opensABlock) {
                $inline++;
                $out[] = $rewritten;
                continue;
            }
            if ($out !== [] && preg_match(self::ATTRIBUTE_LINE, $previous) === 1) {
                $out[count($out) - 1] = self::withLook($previous, $look);
            } else {
                $out[] = self::withLook('{}', $look);
            }
            $out[] = $rewritten;
        }

        return implode("\n", $out);
    }

    /**
     * @param array<int, string>                   $match
     * @param array{align: string, shadow: string} $look
     */
    private function rewriteTag(array $match, array &$look): string
    {
        [$tag, $action, $parameters] = $match;
        $dropped = self::POSITIONING[$action] ?? [];
        $shadows = self::SHADOWS[$action] ?? [];
        if (preg_match('/(\s)class\s*=\s*"([^"]*)"/', $parameters, $class) !== 1) {
            return $tag;
        }
        $kept = [];
        foreach (preg_split('/\s+/', trim($class[2])) ?: [] as $token) {
            if (array_key_exists($token, $dropped)) {
                $look['align'] = $dropped[$token] !== '' ? $dropped[$token] : $look['align'];
            } elseif (isset($shadows[$token])) {
                $look['shadow'] = $shadows[$token];
            } elseif ($token !== '') {
                $kept[] = $token;
            }
        }
        $replacement = $kept === [] ? '' : $class[1] . 'class="' . implode(' ', $kept) . '"';
        $parameters = str_replace($class[0], $replacement, $parameters);

        return '{{' . $action . $parameters . '}}';
    }

    /** @param array{align: string, shadow: string} $look */
    private static function withLook(string $line, array $look): string
    {
        $parts = preg_split('/\s+/', trim(substr($line, 1, -1))) ?: [];
        $parts = array_values(array_filter($parts, static fn (string $part) => $part !== ''));
        $has = static fn (string $pattern) => preg_grep($pattern, $parts) !== [];
        if ($look['align'] !== '' && !$has('/^\.yw-text-(left|center|right|justify)$/')) {
            $parts[] = '.yw-text-' . $look['align'];
        }
        if ($look['shadow'] !== '' && !$has('/^\.yw-shadow-/')) {
            $parts[] = '.yw-shadow-' . $look['shadow'];
        }

        return '{' . implode(' ', $parts) . '}';
    }
}
