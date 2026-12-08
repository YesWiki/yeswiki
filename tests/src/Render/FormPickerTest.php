<?php

namespace YesWiki\Test\Render;

use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Kernel\Component\Component;
use YesWiki\Render\Component\ComponentRegistry;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A component that asks which FIELD also has to ask which FORM. */
class FormPickerTest extends YesWikiTestCase
{
    /** Setting types whose options are the fields of a form. */
    private const NEEDS_A_FORM = ['form-field', 'field-mapping', 'facets', 'sort-fields'];

    public function testEverySettingMadeOfAFormsFieldsComesWithAFormPicker(): void
    {
        $checked = 0;
        foreach (self::components() as $id => $component) {
            $types = self::settingTypes($component);
            $asksForAField = array_intersect($types, self::NEEDS_A_FORM);
            if ($asksForAField === []) {
                continue;
            }
            $checked++;
            $this->assertContains(
                'form-list',
                $types,
                "{$id} offers " . implode(', ', $asksForAField)
                . ' -- fields OF a form -- so it must also offer the form'
            );
        }

        $this->assertGreaterThan(0, $checked, 'no component asks for a form field at all');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $services = self::getWiki()->services;
        $acl = $services->get(AclService::class);
        $admin = current(array_filter($services->get(UserManager::class)->getAll(), static fn ($user) => $acl->isAdmin($user['name'])));
        $this->assertNotFalse($admin, 'needs an admin, so that the admin-only components are checked too');
        $services->get(AuthenticationService::class)->login($admin);
    }

    protected function tearDown(): void
    {
        self::getWiki()->services->get(AuthenticationService::class)->logout();
        parent::tearDown();
    }

    /** The form picker of a core component writes the parameter core actions read, which is `id`; an extension names its own. */
    public function testTheFormPickerIsTheIdParameter(): void
    {
        foreach (self::components() as $id => $component) {
            foreach (self::settings($component) as $name => $setting) {
                if (($setting['type'] ?? null) === 'form-list') {
                    $this->assertSame('id', $name, "{$id}'s form picker");
                }
            }
        }
    }

    /** @return array<string, array<string, mixed>> the components core declares, extensions left out */
    private static function components(): array
    {
        $registry = self::getWiki()->services->get(ComponentRegistry::class);
        $core = [];
        foreach ($registry->all() as $component) {
            if (self::declaredByCore($registry, $component)) {
                $core[$component->id()] = $component->toArray();
            }
        }

        return $core;
    }

    private static function declaredByCore(ComponentRegistry $registry, Component $component): bool
    {
        $src = realpath('src') . DIRECTORY_SEPARATOR;
        foreach ((new \ReflectionProperty($registry, 'providers'))->getValue($registry) as $provider) {
            foreach ($provider->components() as $declared) {
                if ($declared->id() === $component->id()) {
                    return str_starts_with((string)(new \ReflectionClass($provider))->getFileName(), $src);
                }
            }
        }

        return false;
    }

    /**
     * Every setting a component shows, its own and its shared groups'.
     *
     * @param array<string, mixed> $component
     *
     * @return array<string, array<string, mixed>>
     */
    private static function settings(array $component): array
    {
        $settings = $component['properties'] ?? [];
        foreach ($component['groups'] ?? [] as $group) {
            $settings += $group['properties'] ?? [];
        }

        return $settings;
    }

    /**
     * @param array<string, mixed> $component
     *
     * @return list<string>
     */
    private static function settingTypes(array $component): array
    {
        $types = [];
        foreach (self::settings($component) as $setting) {
            $types[] = $setting['type'] ?? '';
            foreach ($setting['subproperties'] ?? [] as $sub) {
                $types[] = $sub['type'] ?? '';
            }
        }

        return array_values(array_unique($types));
    }
}
