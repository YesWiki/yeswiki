<?php

namespace YesWiki\Render\Service;

/** The actions that show something and change nothing: the only ones that run while a page is drawn for an application. */
class ReadOnlyActions
{
    public const NAMES = [
        'accordion', 'attach', 'button', 'buttondropdown', 'col', 'end', 'entrylist', 'filtertags', 'grid', 'include',
        'includepages', 'label', 'listusers', 'map', 'mychanges', 'mypages', 'nav', 'pageindex', 'pageonlyindex', 'panel',
        'pdf', 'player', 'qrcode', 'recentchanges', 'recentcomments', 'recentlycommented', 'section', 'syndication', 'tab',
        'tabs', 'tagcloud', 'usercomments', 'userfavorites', 'userreactions', 'value', 'video', 'yeswikiversion',
    ];

    private bool $alone = false;

    /**
     * Runs $render with every other action refused, however deep a page includes it.
     *
     * @template T
     *
     * @param callable():T $render
     *
     * @return T
     */
    public function alone(callable $render): mixed
    {
        $before = $this->alone;
        $this->alone = true;
        try {
            return $render();
        } finally {
            $this->alone = $before;
        }
    }

    /** Whether the action of that name, aliases resolved, must not run now. */
    public function refuses(string $name): bool
    {
        return $this->alone && !in_array($name, self::NAMES, true);
    }
}
