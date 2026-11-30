<?php

namespace YesWiki\Render\Formatter;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\ExtensionInterface;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Inline\AbstractStringContainer;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\RawMarkupContainerInterface;
use League\CommonMark\Node\StringContainerInterface;
use League\CommonMark\Parser\Block\AbstractBlockContinueParser;
use League\CommonMark\Parser\Block\BlockContinue;
use League\CommonMark\Parser\Block\BlockContinueParserInterface;
use League\CommonMark\Parser\Block\BlockStart;
use League\CommonMark\Parser\Block\BlockStartParserInterface;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Parser\MarkdownParserStateInterface;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\RegexHelper;

/** Adds support for the YesWiki action syntax, e.g. */
class ActionExtension implements ExtensionInterface
{
    /**
     * @var callable(string): string
     */
    private $renderAction;

    /**
     * @var callable(string, string, ?string, array<string, mixed>): string
     */
    private $renderLink;

    public function __construct(callable $renderAction, callable $renderLink)
    {
        $this->renderAction = $renderAction;
        $this->renderLink = $renderLink;
    }

    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment->addBlockStartParser(new ActionBlockStartParser($this->renderAction));
        $environment->addInlineParser(new ActionInlineParser($this->renderAction));
        $environment->addRenderer(ActionBlock::class, new ActionBlockRenderer());
        $environment->addRenderer(ActionInline::class, new RawHtmlNodeRenderer());
        $environment->addRenderer(Link::class, new WikiLinkRenderer($this->renderLink), 10);
    }
}

final class ActionBlock extends AbstractBlock implements RawMarkupContainerInterface
{
    private string $html;

    public function __construct(string $html)
    {
        parent::__construct();
        $this->html = $html;
    }

    public function getLiteral(): string
    {
        return $this->html;
    }

    public function setLiteral(string $literal): void
    {
        $this->html = $literal;
    }
}

final class ActionInline extends AbstractStringContainer implements RawMarkupContainerInterface
{
}

final class RawHtmlNodeRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if (!$node instanceof StringContainerInterface) {
            throw new \InvalidArgumentException('Incompatible node type: ' . \get_class($node));
        }

        return $node->getLiteral();
    }
}

/** Renders a component, giving it the class and id of a `{...}` line written above it. */
final class ActionBlockRenderer implements NodeRendererInterface
{
    private const HALF_OPEN = '/<(div|section|details|article|aside)\b/i';

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if (!$node instanceof ActionBlock) {
            throw new \InvalidArgumentException('Incompatible node type: ' . \get_class($node));
        }

        $html = $node->getLiteral();
        $attributes = self::allowedAttributes((array)$node->data->get('attributes', []));
        if ($attributes === []) {
            return $html;
        }

        $balance = self::openingBalance($html);
        if ($balance < 0) {
            return $html;
        }
        if ($balance > 0) {
            return self::onFirstElement($html, $attributes);
        }

        return '<div' . self::written($attributes) . '>' . $html . '</div>';
    }

    /**
     * @param array<mixed> $attributes
     *
     * @return array<string, string>
     */
    private static function allowedAttributes(array $attributes): array
    {
        $allowed = [];
        foreach (['class', 'id'] as $name) {
            $value = $attributes[$name] ?? null;
            if (\is_array($value)) {
                $value = \implode(' ', $value);
            }
            if (\is_string($value) && \trim($value) !== '') {
                $allowed[$name] = \trim($value);
            }
        }

        return $allowed;
    }

    private static function openingBalance(string $html): int
    {
        return (int)\preg_match_all(self::HALF_OPEN, $html) - (int)\preg_match_all('/<\/(div|section|details|article|aside)\s*>/i', $html);
    }

    /** @param array<string, string> $attributes */
    private static function onFirstElement(string $html, array $attributes): string
    {
        return (string)\preg_replace_callback('/<([a-z][a-z0-9]*)\b([^>]*)>/i', function (array $tag) use ($attributes) {
            $rest = $tag[2];
            if (isset($attributes['class'])) {
                if (\preg_match('/\sclass\s*=\s*"([^"]*)"/i', $rest)) {
                    $rest = (string)\preg_replace('/(\sclass\s*=\s*")([^"]*)"/i', '$1$2 ' . \htmlspecialchars($attributes['class'], ENT_QUOTES) . '"', $rest, 1);
                } else {
                    $rest = ' class="' . \htmlspecialchars($attributes['class'], ENT_QUOTES) . '"' . $rest;
                }
            }
            if (isset($attributes['id']) && !\preg_match('/\sid\s*=/i', $rest)) {
                $rest = ' id="' . \htmlspecialchars($attributes['id'], ENT_QUOTES) . '"' . $rest;
            }

            return '<' . $tag[1] . $rest . '>';
        }, $html, 1);
    }

    /** @param array<string, string> $attributes */
    private static function written(array $attributes): string
    {
        $written = '';
        foreach ($attributes as $name => $value) {
            $written .= ' ' . $name . '="' . \htmlspecialchars($value, ENT_QUOTES) . '"';
        }

        return $written;
    }
}

final class WikiLinkRenderer implements NodeRendererInterface
{
    /**
     * @var callable(string, string, ?string, array<string, mixed>): string
     */
    private $renderLink;

    public function __construct(callable $renderLink)
    {
        $this->renderLink = $renderLink;
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        if (!$node instanceof Link) {
            throw new \InvalidArgumentException('Incompatible node type: expected ' . Link::class . ', got ' . $node::class);
        }

        $url = RegexHelper::isLinkPotentiallyUnsafe($node->getUrl()) ? '' : $node->getUrl();

        $attributes = $node->data->get('attributes');

        return ($this->renderLink)($url, $childRenderer->renderNodes($node->children()), $node->getTitle(), $attributes);
    }
}

/**
 * Recognizes a line containing nothing but {{action ...}} as its own block, so it doesn't get wrapped in a <p> the way it would if left to inline parsing.
 */
final class ActionBlockStartParser implements BlockStartParserInterface
{
    /**
     * @var callable(string): string
     */
    private $renderAction;

    public function __construct(callable $renderAction)
    {
        $this->renderAction = $renderAction;
    }

    public function tryStart(Cursor $cursor, MarkdownParserStateInterface $parserState): ?BlockStart
    {
        if ($cursor->isIndented()) {
            return BlockStart::none();
        }

        if (!\preg_match('/^\{\{((?:(?!\}\}).)*)\}\}[ \t]*$/s', $cursor->getRemainder(), $matches) || \trim($matches[1]) === '') {
            return BlockStart::none();
        }

        $cursor->advanceToEnd();

        return BlockStart::of(new ActionBlockContinueParser(new ActionBlock(($this->renderAction)($matches[1]))))->at($cursor);
    }
}

final class ActionBlockContinueParser extends AbstractBlockContinueParser
{
    private ActionBlock $block;

    public function __construct(ActionBlock $block)
    {
        $this->block = $block;
    }

    public function getBlock(): ActionBlock
    {
        return $this->block;
    }

    public function tryContinue(Cursor $cursor, BlockContinueParserInterface $activeBlockParser): ?BlockContinue
    {
        return BlockContinue::none();
    }
}

/** Handles {{action ...}} found amid other inline content (not alone on its own line). */
final class ActionInlineParser implements InlineParserInterface
{
    /**
     * @var callable(string): string
     */
    private $renderAction;

    public function __construct(callable $renderAction)
    {
        $this->renderAction = $renderAction;
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('(?s)\{\{(.*?)\}\}');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        [$action] = $inlineContext->getSubMatches();
        if (\trim($action) === '') {
            return false;
        }

        $inlineContext->getCursor()->advanceBy($inlineContext->getFullMatchLength());
        $inlineContext->getContainer()->appendChild(new ActionInline(($this->renderAction)($action)));

        return true;
    }
}
