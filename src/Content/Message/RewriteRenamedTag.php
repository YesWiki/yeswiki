<?php

namespace YesWiki\Content\Message;

/** "Point at the new tag what still names the former one", one span of revisions at a time, after a rename (webdav 22). */
final class RewriteRenamedTag
{
    public function __construct(
        public readonly string $tag,
        public readonly string $newTag,
        public readonly int $after = 0,
    ) {
    }
}
