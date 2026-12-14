<?php

namespace YesWiki\Search\Entity;

/** Hears what the core search index writes, to keep an extension's index in step with it. */
interface IndexesContent
{
    /**
     * After the core rows are committed, in the queue consumer; may throw (the message is retried).
     *
     * @param array<string, mixed>|null $row
     * @param list<IndexedContent>      $contents
     */
    public function indexed(string $tag, ?array $row, array $contents): void;

    /** In the user's request; the core guards the call, an implementation should not throw. */
    public function deleted(string $tag): void;

    /** In the user's request; the core guards the call, an implementation should not throw. */
    public function renamed(string $oldTag, string $newTag): void;
}
