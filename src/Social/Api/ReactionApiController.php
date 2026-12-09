<?php

namespace YesWiki\Social\Api;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use YesWiki\Core\ApiResponse;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Social\Service\ReactionManager;

class ReactionApiController extends YesWikiController
{
    #[Route('/api/reactions', methods: ['GET'], options: ['acl' => ['@admins']])]
    public function getAllReactions(): ApiResponse
    {
        return new ApiResponse($this->getService(ReactionManager::class)->getReactions('', []));
    }

    #[Route('/api/reactions/{id}', methods: ['GET'], options: ['acl' => ['@admins']])]
    public function getReactions(string $id): ApiResponse
    {
        $id = array_map('trim', explode(',', $id));

        return new ApiResponse($this->getService(ReactionManager::class)->getReactions('', $id));
    }

    #[Route('/api/users/{userId}/reactions', options: ['acl' => ['+']])]
    public function getAllReactionsFromUser(string $userId): ApiResponse
    {
        return $this->reactionsOf($userId, []);
    }

    #[Route('/api/users/{userId}/reactions/{id}', options: ['acl' => ['+']])]
    public function getReactionsFromUser(string $userId, string $id): ApiResponse
    {
        return $this->reactionsOf($userId, array_map('trim', explode(',', $id)));
    }

    /**
     * The reactions of $userName, shown only to that user and to administrators.
     *
     * @param list<string> $ids
     */
    private function reactionsOf(string $userName, array $ids): ApiResponse
    {
        $user = $this->getService(AuthenticationService::class)->getLoggedUser();
        if (empty($user) || ($user['name'] !== $userName && !$this->getService(AclService::class)->isAdmin())) {
            return new ApiResponse(['error' => _t('DENY_READ')], Response::HTTP_FORBIDDEN);
        }

        return new ApiResponse($this->getService(ReactionManager::class)->getReactions('', $ids, $userName));
    }

    public function deleteReaction(string $idreaction, string $id, string $page, string $username): ApiResponse
    {
        if ($user = $this->getService(AuthenticationService::class)->getLoggedUser()) {
            if (!$this->getService(AclService::class)->hasAccess('read', $page)) {
                return new ApiResponse(['error' => _t('DENY_READ')], Response::HTTP_FORBIDDEN);
            }
            if ($username == $user['name'] || $this->getService(AclService::class)->isAdmin()) {
                $reactionManager = $this->getService(ReactionManager::class);
                if ($reactionManager->deleteUserReaction($page, $idreaction, $id, $username)) {
                    return new ApiResponse(
                        [
                            'idReaction' => $idreaction,
                            'id' => $id,
                            'page' => $page,
                            'user' => $username,
                        ],
                        Response::HTTP_OK
                    );
                }

                return new ApiResponse(
                    ['error' => 'reaction not deleted'],
                    Response::HTTP_INTERNAL_SERVER_ERROR
                );
            }

            return new ApiResponse(
                ['error' => 'Seul les admins ou l\'utilisateur concerné peuvent supprimer les réactions.'],
                Response::HTTP_UNAUTHORIZED
            );
        }

        return new ApiResponse(
            ['error' => 'Vous devez être connecté pour supprimer les réactions.'],
            Response::HTTP_UNAUTHORIZED
        );
    }

    #[Route('/api/reactions/{idreaction}/{id}/{page}/{username}/delete', methods: ['POST'], options: ['acl' => ['+']])]
    public function deleteReactionViaPostMethod(string $idreaction, string $id, string $page, string $username): ApiResponse
    {
        return $this->deleteReaction($idreaction, $id, $page, $username);
    }

    #[Route('/api/reactions', methods: ['POST'], options: ['acl' => ['+']])]
    public function addReactionFromUser(): ApiResponse
    {
        $post = $this->getRequest()->request;
        if ($user = $this->getService(AuthenticationService::class)->getLoggedUser()) {
            if ($post->get('username') == $user['name'] || $this->getService(AclService::class)->isAdmin()) {
                $reactionid = $post->getString('reactionid');
                $pagetag = $post->getString('pagetag');
                $reactionIdValue = $post->getString('id');
                if ($reactionid) {
                    if ($pagetag) {
                        if (!$this->getService(AclService::class)->hasAccess('read', $pagetag)) {
                            return new ApiResponse(['error' => _t('DENY_READ')], Response::HTTP_FORBIDDEN);
                        }
                        $userReactions = $this->getService(ReactionManager::class)->getReactions($pagetag, [$reactionid], $user['name']);
                        $params = $this->getService(ReactionManager::class)->getActionParameters($pagetag);
                        if (!empty($params[$reactionid])) {
                            if ($reactionIdValue) {
                                if (!empty($params['maxreaction']) && count($userReactions) >= $params['maxreaction']) {
                                    return new ApiResponse(
                                        ['error' => 'Seulement ' . $params['maxreaction'] . ' réaction(s) possible(s). Vous pouvez désélectionner une de vos réactions pour changer.'],
                                        Response::HTTP_UNAUTHORIZED
                                    );
                                }
                                $reactionValues = [
                                    'userName' => $user['name'],
                                    'reactionId' => $reactionid,
                                    'id' => $reactionIdValue,
                                    'date' => date('Y-m-d H:i:s'),
                                ];
                                $this->getService(ReactionManager::class)->addUserReaction(
                                    $pagetag,
                                    $reactionValues
                                );

                                return new ApiResponse(
                                    $reactionValues,
                                    Response::HTTP_OK
                                );
                            }

                            return new ApiResponse(
                                ['error' => 'Il faut renseigner une valeur de reaction (id).'],
                                Response::HTTP_BAD_REQUEST
                            );
                        }

                        return new ApiResponse(
                            ['error' => "'" . strval($reactionid) . "' n'est pas une réaction déclarée sur la page '" . strval($pagetag) . "'"],
                            Response::HTTP_INTERNAL_SERVER_ERROR
                        );
                    }

                    return new ApiResponse(
                        ['error' => 'Il faut renseigner une page wiki contenant la réaction.'],
                        Response::HTTP_BAD_REQUEST
                    );
                }

                return new ApiResponse(
                    ['error' => 'Il faut renseigner un id de la réaction.'],
                    Response::HTTP_BAD_REQUEST
                );
            }

            return new ApiResponse(
                ['error' => 'Seul les admins ou l\'utilisateur concerné peuvent réagir.'],
                Response::HTTP_UNAUTHORIZED
            );
        }

        return new ApiResponse(
            json_encode(['error' => 'Vous devez être connecté pour réagir.']),
            Response::HTTP_UNAUTHORIZED
        );
    }
}
