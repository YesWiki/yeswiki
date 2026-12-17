<?php

namespace YesWiki\Content\Service;

use Caxy\HtmlDiff\HtmlDiff;
use Caxy\HtmlDiff\HtmlDiffConfig;
use Psr\Container\ContainerInterface;
use YesWiki\Content\Controller\EntryController;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Render\Service\MarkdownFormatterService;

class DiffService
{
    /** Above this many bytes, comparing word by word takes too long. */
    private const WORD_DIFF_LIMIT = 10000;

    protected EntryController $entryController;
    protected EntryManager $entryManager;
    protected PageManager $pageManager;
    protected ContainerInterface $container;

    public function __construct(
        ContainerInterface $container,
        PageManager $pageManager,
        EntryManager $entryManager,
        EntryController $entryController
    ) {
        $this->container = $container;
        $this->pageManager = $pageManager;
        $this->entryManager = $entryManager;
        $this->entryController = $entryController;
    }

    /**
     * @param array<string, mixed> $pageA
     * @param array<string, mixed> $pageB
     */
    public function getPageDiff(array $pageA, array $pageB, bool $compareRender = false): string
    {
        $tag = (string)($pageA['tag'] ?? '');
        $isEntry = !empty($tag) && $this->entryManager->isEntry($tag);
        if (self::isTemplate($pageA) || self::isTemplate($pageB)) {
            $textA = self::templateCode($pageA);
            $textB = self::templateCode($pageB);
        } elseif ($isEntry) {
            if ($compareRender) {
                $textA = empty($pageA['time']) ? '' : $this->entryController->view($tag, (string)$pageA['time'], false);
                $textB = empty($pageB['time']) ? '' : $this->entryController->view($tag, (string)$pageB['time'], false);
            } else {
                $textA = $this->formatJsonCodeIntoHtmlTable($pageA);
                $textB = $this->formatJsonCodeIntoHtmlTable($pageB);
            }
        } else {
            if ($compareRender) {
                $textA = $this->formatPageWithOnlySimpleActions($pageA);
                $textB = $this->formatPageWithOnlySimpleActions($pageB);
            } else {
                $textA = PageBody::content(self::body($pageA));
                $textB = PageBody::content(self::body($pageB));
            }
        }

        $config = new HtmlDiffConfig();
        $config->setKeepNewLines(true);
        if (!$isEntry) {
            $config->setIsolatedDiffTags([]);
        }
        $firstHtmlDiff = HtmlDiff::create($textA, $textB, $config);

        return $firstHtmlDiff->build();
    }

    /** The differences between two texts, shown as text: nothing they contain is rendered or run. Only the lines between the first and the last change are compared, word by word unless there are too many. */
    public static function textDiff(string $before, string $after): string
    {
        $old = explode("\n", str_replace("\r", '', $before));
        $new = explode("\n", str_replace("\r", '', $after));
        $shortest = min(count($old), count($new));
        for ($head = 0; $head < $shortest && $old[$head] === $new[$head]; $head++) {
        }
        for ($tail = 0; $tail < $shortest - $head && $old[count($old) - 1 - $tail] === $new[count($new) - 1 - $tail]; $tail++) {
        }
        $escaped = static fn (array $lines): string => htmlspecialchars(implode("\n", $lines), ENT_QUOTES);
        $removed = $escaped(array_slice($old, $head, count($old) - $head - $tail));
        $added = $escaped(array_slice($new, $head, count($new) - $head - $tail));

        if (max(strlen($removed), strlen($added)) > self::WORD_DIFF_LIMIT) {
            $middle = '<del>' . $removed . "</del>\n<ins>" . $added . '</ins>';
        } else {
            $config = new HtmlDiffConfig();
            $config->setKeepNewLines(true);
            $config->setIsolatedDiffTags([]);
            $middle = HtmlDiff::create($removed, $added, $config)->build();
        }

        return implode("\n", array_filter([
            $head === 0 ? null : $escaped(array_slice($old, 0, $head)),
            $removed === '' && $added === '' ? null : $middle,
            $tail === 0 ? null : $escaped(array_slice($old, -$tail)),
        ], static fn (?string $part): bool => $part !== null));
    }

    /**
     * @param array<string, mixed> $page
     */
    private function formatPageWithOnlySimpleActions(array $page): string
    {
        $actionsToKeep = [
            'grid', 'section', 'col', 'button', 'configuration', 'end', 'label', 'nav', 'panel',
            'accordion', 'currentpage', 'pagetitle', 'value', 'lang',
        ];
        $regexpr = "/(\{\{";
        foreach ($actionsToKeep as $action) {
            $regexpr .= "(?!$action)";
        }
        $regexpr .= ".*?\}\})/s";

        $content = PageBody::content(self::body($page));
        $code = preg_replace($regexpr, '""<pre class="ignored-action">$1</pre>""', $content) ?? $content;

        return $this->container->get(MarkdownFormatterService::class)->format($code);
    }

    /**
     * @param array<string, mixed> $page
     */
    public function formatJsonCodeIntoHtmlTable(array $page): string
    {
        $result = self::body($page);
        ksort($result);
        $html = "<table class='entry-code'><tbody>";
        foreach ($result as $key => $value) {
            $html .= "<tr><td class='key'><pre>$key</pre></td><td><pre>" . (is_scalar($value) ? $value : json_encode($value)) . '</pre></td></tr>';
        }
        $html .= '</tbody></table>';

        return $html;
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return array<string, mixed>
     */
    private static function body(array $page): array
    {
        return is_array($page['body'] ?? null) ? $page['body'] : [];
    }

    /** @param array<string, mixed> $page */
    private static function isTemplate(array $page): bool
    {
        return ($page['type'] ?? null) === PageType::TEMPLATE;
    }

    /** @param array<string, mixed> $page a template revision, whose Twig comes back escaped so a diff shows the code and never runs it (ticket 18) */
    public static function templateCode(array $page): string
    {
        $twig = self::body($page)['twig'] ?? '';

        return htmlspecialchars(is_string($twig) ? $twig : '', ENT_QUOTES);
    }
}
