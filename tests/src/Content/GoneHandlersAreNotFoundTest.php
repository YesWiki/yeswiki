<?php

namespace YesWiki\Test\Content;

use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use YesWiki\Content\Api\FeedApiController;
use YesWiki\Content\Controller\LegacyPageController;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A handler that no longer exists answers 404, so robots following old keyword links stop, and the keyword feed is not indexed. */
#[CoversClass(LegacyPageController::class)]
#[CoversClass(FeedApiController::class)]
class GoneHandlersAreNotFoundTest extends YesWikiTestCase
{
    public function testAGoneHandlerIsNotFound(): void
    {
        $controller = new LegacyPageController();
        $controller->setServices($this->getWiki()->services);
        foreach (['listpages', 'tagrss', 'nosuchhandler'] as $method) {
            $request = Request::create('http://wiki.example/?PagePrincipale/' . $method . '&tags=test');
            $request->attributes->set('_tag', 'PagePrincipale');
            $request->attributes->set('_method', $method);

            try {
                $controller($request);
                $this->fail("$method should be a 404");
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheKeywordFeedAsksNotToBeIndexed(): void
    {
        $controller = $this->getWiki()->services->get(FeedApiController::class);
        $response = $controller->tagsFeed(Request::create('http://wiki.example/?api/tags/rss&tags=test', 'GET', ['tags' => 'test']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
    }
}
