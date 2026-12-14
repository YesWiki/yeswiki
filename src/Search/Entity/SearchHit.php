<?php

namespace YesWiki\Search\Entity;

/** One Content an engine found. */
final class SearchHit
{
    /** A null excerptHtml lets the presenter build the excerpt; otherwise it is already escaped, matches marked. */
    public function __construct(
        public readonly string $tag,
        public readonly string $title,
        public readonly string $contentType,
        public readonly string $formId,
        public readonly string $updatedAt,
        public readonly ?string $excerptHtml = null,
    ) {
    }

    /** @return array{tag: string, title: string, content_type: string, form_id: string, updated_at: string} */
    public function toRow(): array
    {
        return [
            'tag' => $this->tag,
            'title' => $this->title,
            'content_type' => $this->contentType,
            'form_id' => $this->formId,
            'updated_at' => $this->updatedAt,
        ];
    }
}
