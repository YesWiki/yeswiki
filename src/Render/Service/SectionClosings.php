<?php

namespace YesWiki\Render\Service;

use YesWiki\Kernel\Service\RequestScopedState;

/** What each open `{{section}}` must write when its `{{end elem="section"}}` comes: with or without its inner container. */
class SectionClosings implements RequestScopedState
{
    /** @var list<string> */
    private array $stack = [];

    public function startNewRequest(): void
    {
        $this->stack = [];
    }

    public function open(string $closing): void
    {
        $this->stack[] = $closing;
    }

    /** The closing markup of the innermost open section, or the one with a container when none is open. */
    public function close(): string
    {
        return array_pop($this->stack) ?? '</div></section>';
    }
}
