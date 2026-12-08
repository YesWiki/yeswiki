<?php

namespace YesWiki\Test\Kernel;

use YesWiki\Core\YesWikiKernel;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Files\Service\Storage;
use YesWiki\Kernel\Service\CacheClearer;
use YesWiki\Kernel\Service\ConfigurationFileProvider;
use YesWiki\Kernel\Service\ConfigurationWatch;
use YesWiki\Kernel\Service\EnvironmentConfiguration;
use YesWiki\Kernel\Service\WikiSettings;
use YesWiki\Test\Core\YesWikiTestCase;

require_once 'tests/YesWikiTestCase.php';

/** A worker has to be able to tell that its compiled container has been deleted (ADR-0024). */
class WorkerContainerCacheTest extends YesWikiTestCase
{
    public function testABootedWikiKnowsWhereItsContainerWasDumped(): void
    {
        $wiki = $this->getWiki();

        $directory = new \ReflectionProperty($wiki, 'containerDirectory');
        $path = $directory->getValue($wiki);

        $this->assertIsString($path, 'the container directory could not be derived at all');
        $this->assertDirectoryExists($path);
        $this->assertFileExists(
            $path . '/' . (new \ReflectionClass($wiki->services))->getShortName() . '.php',
            'that is not the directory the container was dumped to'
        );
        $this->assertSame([], glob($path . '/get*Service.php'), 'every factory is in the container class, so a pruned directory breaks no worker');
    }

    public function testAWikiWhoseContainerIsStillThereKeepsServing(): void
    {
        $this->assertFalse($this->getWiki()->containerCacheIsGone());
    }

    public function testAWikiWhoseContainerHasGoneSaysSo(): void
    {
        $wiki = $this->getWiki();

        $directory = new \ReflectionProperty($wiki, 'containerDirectory');
        $was = $directory->getValue($wiki);

        $directory->setValue($wiki, sys_get_temp_dir() . '/a-container-directory-that-was-cleared');
        try {
            $this->assertTrue($wiki->containerCacheIsGone());
        } finally {
            $directory->setValue($wiki, $was);
        }
    }

    /** A saved configuration builds a new container elsewhere, so the old one is still there and only the fingerprint tells. */
    public function testAWikiWhoseConfigurationChangedSaysSo(): void
    {
        $wiki = $this->getWiki();

        $this->withBootedCacheDir($wiki, function () use ($wiki): void {
            $this->assertFalse($wiki->configurationChanged(), 'nothing changed since this worker booted');
            $this->withChangedEnvironment(fn () => $this->assertTrue($wiki->configurationChanged()));
        });
    }

    /** The worker checks as a request arrives, so a file changed while it sat idle is never answered from the old container. */
    public function testAWikiWhoseFilesChangedCannotServeTheNextRequest(): void
    {
        $wiki = $this->getWiki();

        $this->withBootedCacheDir($wiki, function () use ($wiki): void {
            $this->assertFalse($wiki->cannotServeTheNextRequest());
            $this->withChangedEnvironment(fn () => $this->assertTrue($wiki->cannotServeTheNextRequest()));
        });
    }

    /** Stored settings are laid over each request, so a save on another worker sends no visitor back: the worker restarts after serving. */
    public function testStoredSettingsSavedElsewhereDoNotSendTheNextRequestBack(): void
    {
        $wiki = $this->getWiki();

        $this->withBootedCacheDir($wiki, function () use ($wiki): void {
            (new \ReflectionProperty($wiki, 'settingsVersion'))->setValue($wiki, 'a version saved before another worker stored new settings');
            $this->assertTrue($wiki->configurationChanged());
            $this->assertFalse($wiki->cannotServeTheNextRequest());
        });
    }

    /** A blocking queue consumer is told the same thing, through the ConfigurationWatch the runtime binds at boot. */
    public function testTheConfigurationWatchAsksTheRuntime(): void
    {
        $wiki = $this->getWiki();
        $watch = $wiki->services->get(ConfigurationWatch::class);

        $this->withBootedCacheDir($wiki, function () use ($watch): void {
            $this->assertFalse($watch->changedSinceBoot());
            $this->withChangedEnvironment(fn () => $this->assertTrue($watch->changedSinceBoot()));
        });
    }

    public function testAWatchBuiltByHandNeverReportsAChange(): void
    {
        $this->withChangedEnvironment(fn () => $this->assertFalse((new ConfigurationWatch())->changedSinceBoot(), 'unbound, as a service built by hand is: never changed'));
    }

    /**
     * An upgrade (`git pull && migrate`) or a `cache:clear` empties the container cache with the configuration unchanged: the consumer then runs old classes against a new schema, and is told to restart as FrankenPHP's worker is.
     */
    public function testTheConfigurationWatchSaysSoWhenTheContainerIsGone(): void
    {
        $wiki = $this->getWiki();
        $watch = $wiki->services->get(ConfigurationWatch::class);
        $directory = new \ReflectionProperty($wiki, 'containerDirectory');

        $this->withBootedCacheDir($wiki, function () use ($watch, $wiki, $directory): void {
            $wasDirectory = $directory->getValue($wiki);
            try {
                $this->assertFalse($watch->changedSinceBoot());
                $directory->setValue($wiki, sys_get_temp_dir() . '/a-container-directory-that-was-cleared');
                $this->assertTrue($watch->changedSinceBoot(), 'the configuration is the same, the code may not be');
            } finally {
                $directory->setValue($wiki, $wasDirectory);
            }
        });
    }

    /** A request that read the configuration before a save must not cache its old values under the new file's hash. */
    public function testAContainerIsCachedUnderTheConfigurationItWasBuiltFrom(): void
    {
        $wiki = $this->getWiki();
        $onDisk = new YesWikiKernel($wiki, 'test');
        $readBeforeTheSave = new YesWikiKernel($wiki, 'test', md5('the configuration before the save'));
        $file = ConfigurationFileProvider::getConfigFileFromEnv();
        $readJustNow = new YesWikiKernel($wiki, 'test', is_file($file) ? (string)md5_file($file) : '');

        $this->assertNotSame($onDisk->getCacheDir(), $readBeforeTheSave->getCacheDir());
        $this->assertSame($onDisk->getCacheDir(), $readJustNow->getCacheDir());
        $this->onTheSettingsAsTheyAre($wiki, fn () => $this->assertFalse($wiki->configurationChanged(), 'a wiki boots on the hash of what it loaded'));
    }

    /** Twig keeps a compiled template's class in memory, so an override saved elsewhere is only seen by a fresh worker. */
    public function testAWikiWhoseTemplatesWereClearedSaysSo(): void
    {
        $wiki = $this->getWiki();
        $stamp = new \ReflectionProperty($wiki, 'templatesStamp');
        $was = $stamp->getValue($wiki);
        $current = @file_get_contents(CacheClearer::TEMPLATES_STAMP);
        $stamp->setValue($wiki, $current === false ? '' : $current);

        try {
            $this->assertFalse($wiki->templatesChanged(), 'nothing was cleared since this worker booted');
            CacheClearer::stampTemplatesCleared(new Storage());
            $this->assertTrue($wiki->templatesChanged());
        } finally {
            $stamp->setValue($wiki, $was);
        }
    }

    /** Runs $test as a worker that booted just now would: on today's configuration, a container that is there and the templates as last cleared, whatever earlier tests cleared; then puts the wiki back. */
    private function withBootedCacheDir(YesWikiRuntime $wiki, callable $test): void
    {
        $booted = new \ReflectionProperty($wiki, 'bootedCacheDir');
        $directory = new \ReflectionProperty($wiki, 'containerDirectory');
        $stamp = new \ReflectionProperty($wiki, 'templatesStamp');
        $was = [$booted->getValue($wiki), $directory->getValue($wiki), $stamp->getValue($wiki)];
        $container = sys_get_temp_dir() . '/yw-booted-container-' . getmypid();
        is_dir($container) || mkdir($container);
        $booted->setValue($wiki, (new YesWikiKernel($wiki, $wiki->getEnvironment()))->getCacheDir());
        $directory->setValue($wiki, $container);
        $current = @file_get_contents(CacheClearer::TEMPLATES_STAMP);
        $stamp->setValue($wiki, $current === false ? '' : $current);

        try {
            $this->onTheSettingsAsTheyAre($wiki, $test);
        } finally {
            [$wasBooted, $wasDirectory, $wasStamp] = $was;
            $booted->setValue($wiki, $wasBooted);
            $directory->setValue($wiki, $wasDirectory);
            $stamp->setValue($wiki, $wasStamp);
            @rmdir($container);
        }
    }

    /** Runs $test as a worker that read the wiki settings as they are now, whatever another test stored since this one booted. */
    private function onTheSettingsAsTheyAre(YesWikiRuntime $wiki, callable $test): void
    {
        $settings = new \ReflectionProperty($wiki, 'settingsVersion');
        $was = $settings->getValue($wiki);
        $settings->setValue($wiki, $wiki->services->get(WikiSettings::class)->freshVersion());

        try {
            $test();
        } finally {
            $settings->setValue($wiki, $was);
        }
    }

    /** Runs $test with one of the wiki's environment settings changed, then puts it back. */
    private function withChangedEnvironment(callable $test): void
    {
        $name = (string)array_key_first(EnvironmentConfiguration::knownEnvNames());
        $value = getenv($name);
        putenv($name . '=changed-under-a-running-worker');

        try {
            $test();
        } finally {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }
}
