<?php

namespace YesWiki\Content\Service;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use YesWiki\Kernel\Service\TripleStore;

class FavoritesManager
{
    public const TYPE_URI = 'https://yeswiki.net/vocabulary/favorite';

    protected ParameterBagInterface $params;
    protected TripleStore $tripleStore;

    public function __construct(ParameterBagInterface $params, TripleStore $tripleStore)
    {
        $this->params = $params;
        $this->tripleStore = $tripleStore;
    }

    public function isUserFavorite(string $userName, string $tag): bool
    {
        if (empty($userName)) {
            throw new \Exception('userName should not be empty !');
        }
        if (empty($tag)) {
            throw new \Exception('tag should not be empty !');
        }

        return $this->ofUser($userName, $tag) !== [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getUserFavorites(string $userName): array
    {
        if (empty($userName)) {
            throw new \Exception('userName should not be empty !');
        }

        return $this->ofUser($userName, null);
    }

    /**
     * The favorite triples recorded for exactly $userName, on $tag or on any page.
     *
     * @return list<array<string, mixed>>
     */
    private function ofUser(string $userName, ?string $tag): array
    {
        $triples = $this->tripleStore->getMatching($tag, self::TYPE_URI, '%"user":"' . $userName . '"%', '=', '=', 'LIKE');

        return array_values(array_filter($triples, static function (array $triple) use ($userName): bool {
            $value = json_decode((string)($triple['value'] ?? ''), true);

            return is_array($value) && ($value['user'] ?? null) === $userName;
        }));
    }

    public function areFavoritesActivated(): bool
    {
        return (bool)$this->params->get('favorites_activated');
    }
}
