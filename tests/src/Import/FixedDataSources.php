<?php

namespace YesWiki\Test\Import;

use YesWiki\Import\Service\DataSources;

/** The data sources a test gives, without a configuration to read them from. */
final class FixedDataSources extends DataSources
{
    /** @param array<string, array<string, mixed>> $sources */
    public function __construct(private readonly array $sources)
    {
    }

    public function all(): array
    {
        return $this->sources;
    }
}
