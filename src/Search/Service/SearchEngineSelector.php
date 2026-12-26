<?php

namespace YesWiki\Search\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use YesWiki\Kernel\Service\RequestScopedState;
use YesWiki\Search\Entity\SearchEngine;

/** Chooses the engine that answers this request: the first ready extension engine, else the SQL index. */
final class SearchEngineSelector implements RequestScopedState
{
    /** @var list<SearchEngine> */
    private array $extensionEngines;

    private ?SearchEngine $current = null;

    /** @param iterable<SearchEngine> $engines */
    public function __construct(
        #[AutowireIterator('yeswiki.search_engine')]
        iterable $engines,
        private readonly SqlSearchEngine $sql,
        private readonly LoggerInterface $logger,
    ) {
        $this->extensionEngines = [];
        foreach ($engines as $engine) {
            if (!$engine instanceof SqlSearchEngine) {
                $this->extensionEngines[] = $engine;
            }
        }
    }

    /** The first ready extension engine, else the SQL index; memoised for the request. */
    public function current(): SearchEngine
    {
        if ($this->current === null) {
            $this->current = $this->sql;
            foreach ($this->extensionEngines as $engine) {
                if ($this->isReady($engine)) {
                    $this->current = $engine;
                    break;
                }
            }
        }

        return $this->current;
    }

    /** An engine that cannot even say whether it is ready is not: the core search must not break because of an extension. */
    private function isReady(SearchEngine $engine): bool
    {
        try {
            return $engine->isReady();
        } catch (\Throwable $e) {
            $this->logger->error('Search engine "' . $engine->name() . '" could not tell whether it is ready, it is skipped.', ['exception' => $e]);

            return false;
        }
    }

    /**
     * Asks the current engine; one that throws is replaced by the SQL index for the rest of the request.
     *
     * @template T
     *
     * @param callable(SearchEngine): T $ask
     *
     * @return T
     */
    public function answer(callable $ask): mixed
    {
        $engine = $this->current();
        if ($engine === $this->sql) {
            return $ask($engine);
        }

        try {
            return $ask($engine);
        } catch (\Throwable $e) {
            $this->logger->error('Search engine "' . $engine->name() . '" failed, the SQL index answers instead.', ['exception' => $e]);
            $this->current = $this->sql;

            return $ask($this->sql);
        }
    }

    /**
     * Names of the extension engines provided, ready or not.
     *
     * @return list<string>
     */
    public function provided(): array
    {
        return array_map(static fn (SearchEngine $engine): string => $engine->name(), $this->extensionEngines);
    }

    public function startNewRequest(): void
    {
        $this->current = null;
    }
}
