<?php

namespace YesWiki\Social\Service;

use YesWiki\Content\Entity\ContributesEntryFields;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;

/** An entry's comments and reactions, for whatever is rendering it. */
class ContributesSocialEntryFields implements ContributesEntryFields
{
    public function __construct(
        private readonly CommentService $comments,
        private readonly ReactionManager $reactions,
        private readonly AclService $acl,
        private readonly AuthenticationService $authentication,
    ) {
    }

    public function contributedFieldNames(): array
    {
        return ['comments', 'comments_count', 'reactions', 'reactions_count'];
    }

    public function contributedField(string $name, string $entryId): mixed
    {
        return match ($name) {
            'comments' => $this->comments->loadCommentsRecursive($entryId),
            'comments_count' => $this->comments->getCommentsCount($entryId),
            'reactions' => $this->visibleReactions($entryId),
            'reactions_count' => $this->countsByReaction($entryId),
            default => null,
        };
    }

    /**
     * The entry's reactions; who voted is told to admins only, everyone else gets the counts and their own votes.
     *
     * @return array<string, array<string, mixed>>
     */
    private function visibleReactions(string $entryId): array
    {
        $reactions = $this->reactions->getReactions($entryId, [], '', true);
        if ($this->acl->isAdmin()) {
            return $reactions;
        }
        $userName = $this->authentication->getLoggedUser()['name'] ?? '';

        return array_map(
            static fn (array $reaction): array => array_merge($reaction, ['reactions' => array_values(array_filter(
                $reaction['reactions'] ?? [],
                static fn (array $vote): bool => $userName !== '' && ($vote['user'] ?? null) === $userName
            ))]),
            array_intersect_key($reactions, $this->reactions->getActionParameters($entryId))
        );
    }

    /**
     * The reactions' shape is awkward in a template, so it is flattened to `bf_my_reaction: { like: { label, image, count } }`.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function countsByReaction(string $entryId): array
    {
        $result = [];
        foreach ($this->visibleReactions($entryId) as $field => $data) {
            $fieldResult = [];
            foreach ($data['parameters']['labels'] ?? [] as $reactionId => $label) {
                $fieldResult[$reactionId] = ['label' => $label, 'image' => null, 'count' => 0];
            }
            foreach ($data['parameters']['images'] ?? [] as $reactionId => $image) {
                $fieldResult[$reactionId]['image'] = $image;
            }
            foreach ($data['nb_reactions'] ?? [] as $reactionId => $count) {
                $fieldResult[$reactionId]['count'] = $count;
            }
            $result[$field] = $fieldResult;
        }

        return $result;
    }
}
