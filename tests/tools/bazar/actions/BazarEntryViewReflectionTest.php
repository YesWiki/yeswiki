<?php

namespace YesWiki\Test\Bazar\Action;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use YesWiki\Core\Controller\AuthController;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * The entry view of {{bazar}} never echoes what a visitor put in id_fiche as markup.
 */
class BazarEntryViewReflectionTest extends YesWikiTestCase
{
    private const PAYLOAD = '<img src=x onerror=document.title=document.domain>';

    #[DataProvider('probes')]
    public function testARequestedEntryIdIsNeverReflectedAsMarkup(array $query)
    {
        $wiki = $this->getWiki();
        $GLOBALS['wiki'] = $wiki;
        $wiki->services->get(AuthController::class)->logout();
        $wiki->request = Request::create($wiki->config['base_url'], 'GET', ['vue' => 'consulter', 'action' => 'voir_fiche'] + $query);

        $html = $wiki->Action('bazar', 1, ['vue' => 'consulter', 'action' => 'voir_fiche', 'voirmenu' => '0']);

        $this->assertStringNotContainsString(self::PAYLOAD, $html);
    }

    public static function probes(): array
    {
        return [
            'unknown tag' => [['id_fiche' => self::PAYLOAD]],
            'forged entry field' => [['id_fiche' => ['id_fiche' => 'x', 'id_typeannonce' => '1', 'bf_titre' => self::PAYLOAD]]],
            'forged form id' => [['id_fiche' => ['id_fiche' => 'x', 'id_typeannonce' => self::PAYLOAD]]],
        ];
    }
}
