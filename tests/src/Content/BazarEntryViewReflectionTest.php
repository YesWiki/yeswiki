<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Service\CurrentRequest;
use YesWiki\Kernel\Service\RequestScope;
use YesWiki\Render\Service\ActionRunner;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/**
 * The entry views of {{bazar}} never echo what a visitor put in `tag` as markup.
 */
class BazarEntryViewReflectionTest extends YesWikiTestCase
{
    private const PAYLOAD = '<img src=x onerror=document.title=document.domain>';

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('probes')]
    public function testARequestedTagIsNeverReflectedAsMarkup(string $view, string $action, array $query): void
    {
        $services = $this->getWiki()->services;
        $services->get(AuthenticationService::class)->logout();
        $currentRequest = $services->get(CurrentRequest::class);
        $previous = $currentRequest->get();
        $services->get(RequestScope::class)->startNewRequest();
        $currentRequest->replace(new Request(['view' => $view, 'action' => $action] + $query));

        try {
            $html = (string)$services->get(ActionRunner::class)->action('bazar', ['view' => $view, 'action' => $action, 'showmenu' => '0']);
        } finally {
            $currentRequest->replace($previous);
        }

        $this->assertStringNotContainsString(self::PAYLOAD, $html);
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function probes(): array
    {
        return [
            'unknown tag' => ['consulter', 'voir_fiche', ['tag' => self::PAYLOAD]],
            'forged entry field' => ['consulter', 'voir_fiche', ['tag' => ['tag' => 'x', 'form_id' => '1', 'bf_titre' => self::PAYLOAD]]],
            'forged form id' => ['consulter', 'voir_fiche', ['tag' => ['tag' => 'x', 'form_id' => self::PAYLOAD]]],
            'unknown tag to edit' => ['saisir', 'modif_fiche', ['tag' => self::PAYLOAD]],
        ];
    }
}
