<?php

use YesWiki\Core\YesWikiMigration;
use YesWiki\Kernel\Service\WikiSettings;
use YesWiki\Render\Service\LayoutService;

/** Doryphore's `water` theme is not ported: a wiki that wore it gets `yeswiki` with its menu down the left side, which is where water put it. */
class WaterBecomesYeswikiWithASideMenu extends YesWikiMigration
{
    private const RETIRED = 'water';

    public function run()
    {
        $settings = $this->getService(WikiSettings::class);
        $changes = self::changesFor($settings->all());
        if ($changes === []) {
            return;
        }

        $settings->store($changes);
        $this->say(
            'The water theme is not part of Ectoplasme: this wiki now wears ' . THEME_PAR_DEFAUT
            . ' with its main menu down the left side, as water had it. The side can be changed on the appearance screen.'
        );
    }

    /**
     * @param array<string, mixed> $config the wiki's settings
     *
     * @return array<string, string> the settings to write, empty when the wiki does not wear water
     */
    public static function changesFor(array $config): array
    {
        if (($config['favorite_theme'] ?? '') !== self::RETIRED) {
            return [];
        }

        return [
            'favorite_theme' => THEME_PAR_DEFAUT,
            'favorite_style' => CSS_PAR_DEFAUT,
            'favorite_squelette' => SQUELETTE_PAR_DEFAUT,
            'favorite_preset' => '',
            LayoutService::NAVBAR_POSITION => 'left',
        ];
    }
}
