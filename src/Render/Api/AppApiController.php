<?php

namespace YesWiki\Render\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Service\AppPasswords;
use YesWiki\Kernel\Performable\ActionRegistry;
use YesWiki\Kernel\Service\AssetRegistry;
use YesWiki\Kernel\Service\RouteProvider;
use YesWiki\Render\Component\ComponentRegistry;
use YesWiki\Render\Service\CoreAssets;
use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Render\Service\ReadOnlyActions;
use YesWiki\WebDav\Service\AttachedFiles;
use YesWiki\WebDav\Service\EntryForms;

/** What an editor asks to show a wiki's pages: its actions drawn as HTML, the list of its components, its forms, and its settings for pictures. An app password opens it, never a cookie. */
class AppApiController extends YesWikiController
{
    public const MAX_ACTIONS = 40;
    public const MAX_LENGTH = 5000;

    #[Route('/api/apps/render', methods: ['POST'], options: ['acl' => ['public'], RouteProvider::CROSS_SITE => true])]
    public function draw(): Response
    {
        return $this->getService(AppPasswords::class)->answer($this->getRequest(), function (): Response {
            $asked = json_decode($this->getRequest()->getContent(), true)['actions'] ?? null;
            $written = is_array($asked) ? array_filter($asked, static fn (mixed $one): bool => is_string($one) && strlen($one) <= self::MAX_LENGTH) : [];
            if ($written === [] || count($written) !== count($asked) || count($written) > self::MAX_ACTIONS) {
                return $this->json(['error' => _t('APPS_BAD_ACTIONS', ['count' => (string)self::MAX_ACTIONS])], Response::HTTP_BAD_REQUEST);
            }

            return $this->json(['actions' => $this->getService(ReadOnlyActions::class)->alone(fn (): array => array_map($this->drawn(...), array_values($written)))]);
        });
    }

    #[Route('/api/apps/components', methods: ['GET'], options: ['acl' => ['public'], RouteProvider::CROSS_SITE => true])]
    public function components(): Response
    {
        return $this->getService(AppPasswords::class)->answer($this->getRequest(), fn (): Response => $this->json(['components' => array_map(
            static fn (array $component): array => [
                'id' => $component['id'],
                'tag' => $component['tags'][0],
                'pins' => (object)($component['pins'] ?? []),
                'wraps' => $component['isWrapper'] ?? false,
                'label' => $component['label'],
            ],
            array_merge(...array_column($this->getService(ComponentRegistry::class)->palette(), 'components'))
        )]));
    }

    #[Route('/api/apps/forms', methods: ['GET'], options: ['acl' => ['public'], RouteProvider::CROSS_SITE => true])]
    public function forms(): Response
    {
        return $this->getService(AppPasswords::class)->answer($this->getRequest(), fn (): Response => $this->json(['forms' => $this->getService(EntryForms::class)->all()]));
    }

    #[Route('/api/apps/pictures', methods: ['GET'], options: ['acl' => ['public'], RouteProvider::CROSS_SITE => true])]
    public function pictures(): Response
    {
        return $this->getService(AppPasswords::class)->answer($this->getRequest(), fn (): Response => $this->json($this->getService(CoreAssets::class)->imageUpload()));
    }

    /**
     * The HTML of one action, null when an application cannot show it: it changes something, or a script draws it.
     *
     * @return array{html: string, styles: list<string>}|null
     */
    private function drawn(string $written): ?array
    {
        [$name] = $this->getService(ActionRegistry::class)->resolve('action', (string)preg_replace('/^\s*([\w-]*).*$/s', '$1', $written));
        if ($this->getService(ReadOnlyActions::class)->refuses($name)) {
            return null;
        }
        $html = '';
        $assets = $this->getService(AssetRegistry::class)->capture(
            fn (): string => $this->getService(MarkdownFormatterService::class)->format('{{' . $written . '}}'),
            $html
        );
        $styles = array_values(array_filter(array_map(static fn ($entry): ?string => $entry->isCss() ? $entry->url() : null, $assets->entries())));

        return str_contains($html, '<script') ? null : ['html' => $this->withFileNames($html), 'styles' => $styles];
    }

    /** Names, beside the address of each picture, its file in the synced folder: an application has it there, without a sign-in or a network. */
    private function withFileNames(string $html): string
    {
        return (string)preg_replace_callback('/<img\b[^>]*?\ssrc="([^"]*api\/files\/[^"]*)"/i', function (array $match): string {
            $name = $this->getService(AttachedFiles::class)->nameAt(html_entity_decode($match[1]));

            return $name === null ? $match[0] : $match[0] . ' data-yw-file="' . htmlspecialchars($name) . '"';
        }, $html);
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
