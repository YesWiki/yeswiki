<?php

namespace YesWiki\Render\Service;

use YesWiki\Content\Field\TabsField;
use YesWiki\Kernel\Service\RequestScopedState;

class TabsService implements RequestScopedState
{
    public const DEFAULT_DATA = [
        'titles' => [],
        'slugs' => [],
        'counter' => false,
        'btnClass' => '',
        'prefixCounter' => 0,
        'bottom_nav' => true,
        'counter_on_bottom_nav' => true,
        'selectedtab' => 1,
        'isClosed' => false,
        'tabOpened' => false,
    ];

    protected int $nextPrefix;

    /** @var array<string, array<string, mixed>> one entry per mode ('form', 'view', 'action') */
    protected array $data;

    /** @var array<string, list<array<string, mixed>>> per mode, the enclosing tab sets still open */
    protected array $stack;

    /** @var list<string> */
    protected array $usedSlugs;

    /** @var list<array{data: array<string, array<string, mixed>>, stack: array<string, list<array<string, mixed>>>, usedSlugs: list<string>, nextPrefix: int}> */
    protected array $states;

    public function __construct()
    {
        $this->startNewRequest();
    }

    public function startNewRequest(): void
    {
        $this->nextPrefix = 1;
        $this->stack = [];
        $this->usedSlugs = [];
        $this->data = [
            'form' => self::DEFAULT_DATA,
            'view' => self::DEFAULT_DATA,
            'action' => self::DEFAULT_DATA,
        ];
        $this->states = [];
    }

    public function setFormTitles(TabsField $field): void
    {
        $this->setTitles(
            $field->getFormTitles(),
            'form',
            $field->getBtnClass(),
            self::DEFAULT_DATA['bottom_nav'],
            self::DEFAULT_DATA['counter_on_bottom_nav'],
            self::DEFAULT_DATA['selectedtab']
        );
    }

    public function setViewTitles(TabsField $field): void
    {
        $this->setTitles(
            $field->getViewTitles(),
            'view',
            $field->getBtnClass(),
            self::DEFAULT_DATA['bottom_nav'],
            self::DEFAULT_DATA['counter_on_bottom_nav'],
            self::DEFAULT_DATA['selectedtab']
        );
    }

    /**
     * @param array<string, mixed> $params the tabs action's arguments
     */
    public function setActionTitles(array $params): void
    {
        $rawTitles = $params['titles'] ?? [];
        $this->setTitles(
            is_array($rawTitles) ? array_values(array_map('strval', $rawTitles)) : [],
            'action',
            (string)($params['btnClass'] ?? ''),
            (bool)($params['bottom_nav'] ?? self::DEFAULT_DATA['bottom_nav']),
            (bool)($params['counter_on_bottom_nav'] ?? self::DEFAULT_DATA['counter_on_bottom_nav']),
            (int)($params['selectedtab'] ?? 1)
        );
    }

    /**
     * @param array<int, string> $titles
     */
    private function setTitles(array $titles, string $mode, string $btnClass, bool $bottom_nav, bool $counter_on_bottom_nav, int $selectedtab): void
    {
        $this->saveInStackIfNeeded($mode);
        $this->data[$mode]['titles'] = $titles;
        $this->data[$mode]['counter'] = 1;
        $this->data[$mode]['btnClass'] = $btnClass;
        $this->data[$mode]['bottom_nav'] = $bottom_nav;
        $this->data[$mode]['counter_on_bottom_nav'] = $counter_on_bottom_nav;
        $this->data[$mode]['prefixCounter'] = $this->getNewPrefix();
        $this->data[$mode]['selectedtab'] = ($selectedtab > 0 && $selectedtab <= count($titles)) ? $selectedtab : 1;
        $this->data[$mode]['isClosed'] = false;
        $this->data[$mode]['tabOpened'] = false;
        $this->data[$mode]['slugs'] = array_map(function ($id) use ($titles, $mode) {
            $title = $titles[$id];
            $slug = \URLify::slug($title);
            if (in_array($slug, $this->usedSlugs)) {
                return "{$slug}_{$this->data[$mode]['prefixCounter']}_" . ($id + 1);
            }
            $this->usedSlugs[] = $slug;

            return $slug;
        }, array_keys($titles));
    }

    /**
     * @return array<string, mixed>
     */
    public function getFormData(bool $increment = true)
    {
        return $this->getData('form', $increment);
    }

    /**
     * @return array<string, mixed>
     */
    public function getViewData(bool $increment = true)
    {
        return $this->getData('view', $increment);
    }

    /**
     * @return array<string, mixed>
     */
    public function getActionData(bool $increment = true)
    {
        return $this->getData('action', $increment);
    }

    /**
     * @return list<string>
     */
    public function getSlugs(string $mode): array
    {
        return $this->data[$mode]['slugs'];
    }

    private function saveInStackIfNeeded(string $mode): void
    {
        if ($this->data[$mode]['counter'] !== false) {
            if (!isset($this->stack[$mode])) {
                $this->stack[$mode] = [];
            }
            $this->stack[$mode][] = $this->data[$mode];
            $this->data[$mode]['counter'] = false;
        }
    }

    private function retrieveFromStackIfNeeded(string $mode): void
    {
        if (!empty($this->stack[$mode])) {
            $this->data[$mode] = array_pop($this->stack[$mode]);
        }
    }

    private function getNewPrefix(): int
    {
        $newPrefix = $this->nextPrefix;
        $this->nextPrefix = $this->nextPrefix + 1;

        return $newPrefix;
    }

    /**
     * @return array<string, mixed>
     */
    private function getData(string $mode, bool $increment = true)
    {
        $data = $this->data[$mode];
        $data['isLast'] = false;

        if ($data['counter'] !== false) {
            if ($increment) {
                $this->data[$mode]['tabOpened'] = false;

                if ($data['counter'] < count($data['titles'])) {
                    $this->data[$mode]['counter'] = $data['counter'] + 1;
                } else {
                    $this->data[$mode]['counter'] = false;
                    $data['isLast'] = true;
                }
            }
        } else {
            $data['titles'] = [];
        }

        return $data;
    }

    public function openTab(string $mode): void
    {
        $this->data[$mode]['tabOpened'] = true;
    }

    public function registerClose(string $mode): void
    {
        $this->data[$mode]['isClosed'] = true;
        $this->retrieveFromStackIfNeeded($mode);
    }

    /**
     * save current state and return associated index useful for LinkedEntryField to prevent interference with other rendering.
     *
     * @return int index
     */
    public function saveState(): int
    {
        $this->states[] = [
            'data' => $this->data,
            'stack' => $this->stack,
            'usedSlugs' => $this->usedSlugs,
            'nextPrefix' => $this->nextPrefix,
        ];

        return count($this->states) - 1;
    }

    /**
     * reset current state from associated index and return success useful for LinkedEntryField to prevent interference with other rendering.
     */
    public function resetState(int $index): bool
    {
        if (array_key_exists($index, $this->states)) {
            $this->data = $this->states[$index]['data'];
            $this->stack = $this->states[$index]['stack'];
            $this->usedSlugs = $this->states[$index]['usedSlugs'];
            $this->nextPrefix = $this->states[$index]['nextPrefix'];

            return true;
        }

        return false;
    }
}
