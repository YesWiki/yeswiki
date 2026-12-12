<?php

namespace YesWiki\Render\Component;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Core\YesWikiPerformable;
use YesWiki\Identity\Service\AclService;
use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Component\Component;
use YesWiki\Kernel\Component\ProvidesComponents;
use YesWiki\Render\Entity\Presentation;
use YesWiki\Render\Service\TemplateEngine;

/** Every Component this wiki offers, asked of the services that declare them. */
class ComponentRegistry
{
    /**
     * @var list<Component>|null
     */
    private ?array $components = null;

    /**
     * @param iterable<ProvidesComponents> $providers tagged services, in no particular
     *                                                order -- Category and PaletteOrder decide it
     */
    public function __construct(
        #[AutowireIterator('yeswiki.component_provider')]
        private readonly iterable $providers,
        private readonly ContainerInterface $container,
        private readonly ParameterBagInterface $params,
        private readonly TemplateEngine $twig,
        private readonly AclService $acl,
        private readonly HiddenComponents $hidden,
    ) {
    }

    /**
     * @return list<Component> everything this wiki has, palette-ordered, including the ones
     *                         the palette will not show (`notOffered()`) -- the rail still
     *                         has to recognise those in a page that already holds one
     */
    public function all(): array
    {
        $isAdmin = $this->acl->isAdmin();

        return array_values(array_filter(
            $this->everyComponent(),
            static fn (Component $c) => $isAdmin || !$c->isAdminOnly(),
        ));
    }

    /** @return list<Component> every component of this wiki, whoever asks, palette-ordered */
    private function everyComponent(): array
    {
        if ($this->components !== null) {
            return $this->components;
        }

        $components = [];
        foreach ($this->providers as $provider) {
            if ($provider instanceof YesWikiPerformable) {
                $provider->setServices($this->container);
                $provider->setParams($this->params);
                $provider->setTwig($this->twig);
            }

            foreach ($provider->components() as $component) {
                $placed = PaletteOrder::categoryOf($component->id());
                $components[] = $placed === null ? $component : $component->category($placed);
            }
        }

        usort(
            $components,
            static fn (Component $a, Component $b) => [$a->categoryOf()->position(), PaletteOrder::rankOf($a->id())]
                <=> [$b->categoryOf()->position(), PaletteOrder::rankOf($b->id())],
        );

        return $this->components = $components;
    }

    /**
     * Which Component wrote this tag.
     *
     * @param array<string, string> $arguments the tag's parameters, as parsed
     */
    public function match(string $tag, array $arguments): ?Component
    {
        $best = null;
        $bestPins = -1;

        foreach ($this->all() as $component) {
            if (!in_array($tag, $component->tags(), true)) {
                continue;
            }
            $pins = $component->pins();
            foreach ($pins as $name => $value) {
                if (($arguments[$name] ?? null) !== $value) {
                    continue 2;
                }
            }
            if (count($pins) > $bestPins) {
                $best = $component;
                $bestPins = count($pins);
            }
        }

        return $best;
    }

    /**
     * The palette, as the browser reads it: categories in core's order, each holding the Components that named it and are offered, hidden ones too when asked.
     *
     * @return list<array<string, mixed>>
     */
    public function palette(bool $withHidden = false): array
    {
        $byCategory = [];
        foreach ($this->all() as $component) {
            $array = $component->toArray();
            if (($array['offered'] ?? false) !== true || (!$withHidden && $this->hidden->isHidden($component->id()))) {
                continue;
            }
            $byCategory[$component->categoryOf()->value][] = $array;
        }

        $palette = [];
        foreach (Category::cases() as $category) {
            if (empty($byCategory[$category->value])) {
                continue;
            }
            $palette[] = [
                'id' => $category->value,
                'label' => $category->label(),
                'components' => $byCategory[$category->value],
            ];
        }

        return $palette;
    }

    /**
     * The lists of contents the palette offers, by family in the gallery's order.
     *
     * @return list<array{id: string, label: string, icon: string, components: list<array<string, mixed>>}>
     */
    public function gallery(bool $withHidden = false): array
    {
        $byFamily = [];
        foreach ($this->all() as $component) {
            if ($component->categoryOf() !== Category::Lists) {
                continue;
            }
            $array = $component->toArray();
            if (($array['offered'] ?? false) !== true || (!$withHidden && $this->hidden->isHidden($component->id()))) {
                continue;
            }
            $family = $component->familyOf();
            $byFamily[in_array($family, Presentation::GALLERY_ORDER, true) ? $family : 'other'][] = $array;
        }

        $gallery = [];
        foreach (Presentation::GALLERY_ORDER as $family) {
            if (!empty($byFamily[$family])) {
                $gallery[] = [
                    'id' => $family,
                    'label' => Presentation::categoryLabel($family),
                    'icon' => Presentation::categoryIcon($family),
                    'components' => $byFamily[$family],
                ];
            }
        }

        return $gallery;
    }

    /**
     * Every Component by id, palette-visible or not -- what the settings rail looks one up in once recognition has named it.
     *
     * @return array<string, array<string, mixed>>
     */
    public function byId(): array
    {
        $map = [];
        foreach ($this->all() as $component) {
            $map[$component->id()] = $component->toArray();
        }

        return $map;
    }
}
