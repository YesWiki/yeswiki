<?php

namespace YesWiki\Test\Core\Service;

use YesWiki\Core\Service\AfterResponse;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

class AfterResponseTest extends YesWikiTestCase
{
    public static function setUpBeforeClass(): void
    {
        self::getWiki();
    }

    public function testADeferredTaskRunsInTheDirectoryItWasQueuedFrom()
    {
        $wikiRoot = getcwd();
        $afterResponse = new class extends AfterResponse {
            protected function canFinishEarly(): bool
            {
                return true;
            }
        };
        $seen = null;
        $afterResponse->defer(function () use (&$seen) {
            $seen = getcwd();
        });

        chdir('/');
        try {
            $afterResponse->run();
        } finally {
            chdir($wikiRoot);
        }

        $this->assertSame($wikiRoot, $seen);
    }
}
