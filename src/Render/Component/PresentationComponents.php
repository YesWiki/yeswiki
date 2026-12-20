<?php

namespace YesWiki\Render\Component;

use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Component\Component;
use YesWiki\Kernel\Component\ProvidesComponents;
use YesWiki\Kernel\Component\Setting;
use YesWiki\Render\Service\PresentationRenderer;

/** The shared Presentations, as palette cards. */
class PresentationComponents implements ProvidesComponents
{
    /** id => [label key, icon, family]. */
    private const PRESENTATIONS = [
        'card' => ['PRESENTATION_CARD', 'layout-grid', 'card'],
        'list' => ['PRESENTATION_LIST', 'layout-list', 'list'],
        'table' => ['PRESENTATION_TABLE', 'table', 'table'],
        'timeline' => ['PRESENTATION_TIMELINE', 'history', 'calendar'],
    ];

    public function __construct(private readonly SourceRegistry $sources)
    {
    }

    public function components(): array
    {
        $sources = $this->sources->all();
        if ($sources === []) {
            return [];
        }

        $components = [];
        foreach (self::PRESENTATIONS as $id => [$labelKey, $icon, $family]) {
            $components[] = $this->presentation($id, $labelKey, $icon, $sources)->family($family);
        }

        return $components;
    }

    /**
     * @param list<array{tag: string, label: string, settings: list<Setting>, selection: list<Setting>}> $sources
     */
    private function presentation(string $id, string $labelKey, string $icon, array $sources): Component
    {
        $choices = [];
        foreach ($sources as $source) {
            $choices[$source['tag']] = $source['label'];
        }

        $component = Component::for("presentation-{$id}")
            ->writes(...array_map(static fn (array $s) => $s['tag'], $sources))
            ->pin('template', $id)
            ->category(Category::Lists)
            ->label(_t($labelKey))
            ->icon($icon)
            ->previewHeight('450px')
            ->settings(
                Setting::choice('source', $choices)
                    ->label(_t('PRESENTATION_SOURCE'))
                    ->withIcon('database')
                    ->decidesTag()
                    ->default($sources[0]['tag']),
            );

        return $component
            ->settings(...self::foldIn($sources, 'settings'))
            ->settings(...self::shapeSettings($id))
            ->settings(...self::withColorStyle($id, self::foldIn($sources, 'selection')));
    }

    /**
     * The same settings, a card's colour field being followed by how the card wears that colour.
     *
     * @param list<Setting> $settings
     *
     * @return list<Setting>
     */
    private static function withColorStyle(string $id, array $settings): array
    {
        $completed = [];
        foreach ($settings as $setting) {
            $completed[] = $setting;
            if ($id === 'card' && $setting->name() === 'colorfield') {
                $completed[] = Setting::choice('colorstyle', [
                    'pellet' => _t('PRESENTATION_COLOR_PELLET'),
                    'border' => _t('PRESENTATION_COLOR_BORDER'),
                ])
                    ->label(_t('PRESENTATION_COLOR_STYLE'))
                    ->default('pellet')
                    ->showIf(['colorfield' => 'notNull']);
            }
        }

        return $completed;
    }

    /**
     * Every Source's settings, each shown for the Source (or Sources) that declared it.
     *
     * @param list<array{tag: string, label: string, settings: list<Setting>, selection: list<Setting>}> $sources
     * @param 'settings'|'selection'                                                                     $course  which of a Source's two lists
     *
     * @return list<Setting>
     */
    private static function foldIn(array $sources, string $course): array
    {
        /** @var array<string, list<string>> $declaredBy */
        $declaredBy = [];
        foreach ($sources as $source) {
            foreach ($source[$course] as $setting) {
                $declaredBy[$setting->name()][] = $source['tag'];
            }
        }

        $settings = [];
        foreach ($sources as $source) {
            foreach ($source[$course] as $setting) {
                $name = $setting->name();
                if (isset($settings[$name])) {
                    continue;
                }
                $settings[$name] = $setting->andShowIf([
                    'source' => implode('|', $declaredBy[$name]),
                ]);
            }
        }

        return array_values($settings);
    }

    /** @return list<Setting> */
    private static function shapeSettings(string $id): array
    {
        if ($id !== 'card') {
            return [];
        }

        return [
            Setting::number('columns')
                ->label(_t('PRESENTATION_COLUMNS'))
                ->withIcon('columns')
                ->default(3)
                ->min(1)
                ->max(6),
            Setting::choice('imagefit', [
                'cover' => _t('PRESENTATION_IMAGE_COVER'),
                'contain' => _t('PRESENTATION_IMAGE_CONTAIN'),
            ])
                ->label(_t('PRESENTATION_IMAGE_FIT'))
                ->withIcon('crop')
                ->default('cover'),
        ];
    }

    /** Whether this template is one of the shared shapes -- the renderer is the authority. */
    public static function isShared(string $template): bool
    {
        return PresentationRenderer::knows($template);
    }
}
