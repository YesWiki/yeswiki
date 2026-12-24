<?php

namespace YesWiki\Identity\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Service\AppPasswords;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\SignIn\SignInFlow;
use YesWiki\Identity\Service\SignIn\Type\LocalType;
use YesWiki\Identity\Service\UserManager;
use YesWiki\Identity\SignIn\Contract\FailureReason;
use YesWiki\Identity\SignIn\SignInOutcome;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\RouteProvider;
use YesWiki\Kernel\Service\UrlFormatter;

/** Gives an application its own password in exchange for the account's, which it then has no need to keep. */
class AppSignInApiController extends YesWikiController
{
    /** Only takes JSON, which a page of another site cannot send without asking first. An app password is answered as it came. */
    #[Route('/api/apps/sign-in', methods: ['POST'], options: ['acl' => ['public'], RouteProvider::CROSS_SITE => true])]
    public function signIn(): Response
    {
        $request = $this->getRequest();
        $asked = $request->getContentTypeFormat() === 'json' ? json_decode($request->getContent(), true) : null;
        $login = is_string($asked['user'] ?? null) ? trim($asked['user']) : '';
        $password = is_string($asked['password'] ?? null) ? $asked['password'] : '';
        $label = is_string($asked['application'] ?? null) ? mb_substr(trim($asked['application']), 0, 80) : '';
        if ($login === '' || $password === '' || $label === '') {
            return $this->json(['error' => _t('APPS_SIGN_IN_INCOMPLETE')], Response::HTTP_BAD_REQUEST);
        }

        $users = $this->getService(UserManager::class);
        $user = $users->getOneByName($login) ?? (filter_var($login, FILTER_VALIDATE_EMAIL) ? $users->getOneByEmail($login) : null);
        $passwords = $this->getService(AppPasswords::class);
        $name = $user === null ? null : $passwords->userFor($user->getName(), trim($password));
        if ($name !== null) {
            return $this->json(['user' => $name, 'password' => trim($password)]);
        }
        if ($this->getService(HibernationService::class)->isWikiHibernated()) {
            return $this->json(['error' => _t('WIKI_IN_HIBERNATION')], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $outcome = $this->getService(SignInFlow::class)->password($user?->provider() ?? LocalType::NAME, $login, $password, false);
        if ($outcome->kind !== SignInOutcome::SIGNED_IN) {
            $isElsewhere = in_array($outcome->reason, [FailureReason::ConfigurationInvalid, FailureReason::LinkedElsewhere, FailureReason::ProviderDisabled], true);

            return $this->json(['error' => $isElsewhere
                ? _t('APPS_SIGN_IN_ELSEWHERE', ['url' => $this->getService(UrlFormatter::class)->href('', 'user/app-passwords', [], false)])
                : $outcome->messageForPerson()], Response::HTTP_UNAUTHORIZED);
        }
        $authentication = $this->getService(AuthenticationService::class);
        $name = $authentication->signedInName();
        $authentication->logout();

        return $this->json(['user' => $name, 'password' => $passwords->create($name, $label)]);
    }

    /** @param array<string, string> $data */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
