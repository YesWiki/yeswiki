<?php

namespace YesWiki\Test\Core;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Security\Controller\SecurityController;

require_once 'tests/YesWikiTestCase.php';

/**
 * Showing a page of a read-only wiki never starts the periodic clean-up, which writes.
 */
class ReadOnlyMaintenanceTest extends YesWikiTestCase
{
    private const LOCK = 'cache/maintenance.lock';

    private $wiki;
    private $security;
    private $params;
    private $previousTime;

    protected function setUp(): void
    {
        $this->wiki = $this->getWiki();
        $this->security = $this->wiki->services->get(SecurityController::class);
        $this->params = (new \ReflectionProperty(SecurityController::class, 'params'))->getValue($this->security);
        $this->previousTime = is_file(self::LOCK) ? filemtime(self::LOCK) : null;
        touch(self::LOCK, time() - 86400);
        clearstatcache();
    }

    protected function tearDown(): void
    {
        $this->useParams($this->params);
        $this->previousTime === null ? unlink(self::LOCK) : touch(self::LOCK, $this->previousTime);
        clearstatcache();
    }

    public function testAReadOnlyWikiSkipsIt()
    {
        $this->readOnly(true);

        $this->assertFalse($this->isDue());
    }

    public function testAnotherWikiRunsIt()
    {
        $this->readOnly(false);

        $this->assertTrue($this->isDue());
    }

    private function readOnly(bool $readOnly): void
    {
        $this->useParams(new ParameterBag(['wiki_status' => $readOnly ? 'hibernate' : 'running'] + $this->params->all()));
    }

    private function useParams(ParameterBagInterface $params): void
    {
        (new \ReflectionProperty(SecurityController::class, 'params'))->setValue($this->security, $params);
    }

    private function isDue(): bool
    {
        return (new \ReflectionMethod($this->wiki, 'shouldRunMaintenance'))->invoke($this->wiki);
    }
}
