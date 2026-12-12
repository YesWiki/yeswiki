<?php

namespace YesWiki\Render\Component;

use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Service\WikiSettings;

/** The components an admin took out of the palette, for everyone; a page that holds one still opens it in the rail. */
class HiddenComponents
{
    public const SETTING = 'hidden_components';

    /** What the minimal setting keeps in the palette, besides every Administration tool. */
    public const MINIMAL = [
        'section', 'button', 'grid', 'panel', 'accordion', 'tabs',
        'presentation-list', 'presentation-card', 'presentation-table', 'bazarcalendar', 'entrymap',
        'video', 'document', 'nav', 'toc', 'bazar', 'contact', 'search', 'reactions',
        'recentchanges', 'pageindex',
    ];

    public function __construct(private readonly WikiSettings $settings)
    {
    }

    /** @return list<string> */
    public function ids(): array
    {
        $stored = $this->settings->all()[self::SETTING] ?? [];

        return is_array($stored) ? array_values(array_filter($stored, 'is_string')) : [];
    }

    public function isHidden(string $id): bool
    {
        return in_array($id, $this->ids(), true);
    }

    /** @param list<string> $ids */
    public function store(array $ids): void
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $this->settings->store([self::SETTING => $ids === [] ? null : $ids]);
    }

    /**
     * What the minimal setting hides among these components.
     *
     * @param array<string, string> $categories component id => its category
     *
     * @return list<string>
     */
    public static function minimal(array $categories): array
    {
        $hidden = [];
        foreach ($categories as $id => $category) {
            if ($category !== Category::Admin->value && !in_array($id, self::MINIMAL, true)) {
                $hidden[] = (string)$id;
            }
        }

        return $hidden;
    }
}
