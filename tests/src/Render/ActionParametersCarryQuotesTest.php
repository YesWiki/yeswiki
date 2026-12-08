<?php

namespace YesWiki\Test\Render;

use YesWiki\Render\Component\ComponentRegistry;
use YesWiki\Render\Component\ComponentSettings;
use YesWiki\Render\Service\ActionRunner;
use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A double quote inside a parameter is written `&quot;`, reaches the action as `"`, and never breaks out of the HTML the action writes. */
class ActionParametersCarryQuotesTest extends YesWikiTestCase
{
    private const BREAKOUT = 'Q&quot; data-injected=&quot;1&quot; z=&quot;';

    public function testAQuoteWrittenAsAnEntityReachesTheActionAsAQuote(): void
    {
        $runner = $this->getWiki()->services->get(ActionRunner::class);
        $runner->action('button text="Dis &quot;oui&quot;" link="https://yeswiki.net"');
        $log = $runner->actionsLog();

        $this->assertSame('Dis "oui"', end($log)['vars']['text'] ?? null);
    }

    public function testTheSettingsRailWritesAQuoteAsAnEntity(): void
    {
        $settings = $this->getWiki()->services->get(ComponentSettings::class);
        $found = $settings->fromTag('button text="Dis &quot;oui&quot;" link="https://yeswiki.net"');
        $this->assertNotNull($found);

        $this->assertSame(
            '{{button link="https://yeswiki.net" text="Dis &quot;oui&quot;"}}',
            $settings->code($found['component'], $found['state'], true)
        );
    }

    public function testNoParameterOfAnyComponentBreaksOutOfTheHtmlItIsWrittenInto(): void
    {
        self::actAs(self::adminName());
        $formatter = $this->getWiki()->services->get(MarkdownFormatterService::class);
        $breaking = [];
        foreach ($this->getWiki()->services->get(ComponentRegistry::class)->all() as $component) {
            $shape = $component->toArray();
            foreach ($this->parametersOf($shape) as $parameter) {
                foreach ($component->tags() as $tag) {
                    $html = $this->rendered($formatter, $shape, $tag, $parameter);
                    if ($html !== null && $this->injected($html)) {
                        $breaking[] = "{{{$tag} {$parameter}}}";
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($breaking)), 'these parameters let a double quote out of an HTML attribute');
    }

    /** @param array<string, mixed> $shape */
    private function rendered(MarkdownFormatterService $formatter, array $shape, string $tag, string $parameter): ?string
    {
        $params = '';
        foreach ($shape['pins'] ?? [] as $name => $value) {
            if ($name !== $parameter) {
                $params .= " {$name}=\"{$value}\"";
            }
        }
        $code = '{{' . $tag . $params . ' ' . $parameter . '="' . self::BREAKOUT . '"}}';
        if (!empty($shape['isWrapper'])) {
            $code .= "\n\ncontenu\n\n{{end elem=\"{$tag}\"}}";
        }
        ob_start();
        try {
            $html = $formatter->format($code);
        } catch (\Throwable) {
            $html = null;
        } finally {
            ob_end_clean();
        }

        return $html;
    }

    private function injected(string $html): bool
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');

        $found = (new \DOMXPath($document))->query('//*[@data-injected]');

        return $found === false || $found->length > 0;
    }

    /**
     * @param array<string, mixed> $shape
     *
     * @return list<string>
     */
    private function parametersOf(array $shape): array
    {
        $properties = $shape['properties'] ?? [];
        foreach ($shape['groups'] ?? [] as $group) {
            $properties += $group['properties'] ?? [];
        }
        $names = [];
        foreach ($properties as $name => $property) {
            if (in_array($property['type'] ?? '', ['divider', 'hint'], true)) {
                continue;
            }
            $names[] = (string)($property['writesTo'] ?? $name);
            foreach (array_keys($property['subproperties'] ?? []) as $sub) {
                $names[] = (string)$sub;
            }
        }

        return array_values(array_unique($names));
    }
}
