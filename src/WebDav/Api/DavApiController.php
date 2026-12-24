<?php

namespace YesWiki\WebDav\Api;

use Sabre\DAV\Server;
use Sabre\HTTP\Request as DavRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use YesWiki\Core\YesWikiController;
use YesWiki\Core\YesWikiRuntime;
use YesWiki\Identity\Service\AppPasswords;
use YesWiki\Kernel\Service\RouteProvider;
use YesWiki\WebDav\Entity\Checksums;
use YesWiki\WebDav\Entity\HeldSapi;
use YesWiki\WebDav\Entity\Vault;
use YesWiki\WebDav\Service\AttachedFiles;
use YesWiki\WebDav\Service\ContentFiles;
use YesWiki\WebDav\Service\ListFiles;
use YesWiki\WebDav\Service\TemplateFiles;

/** The wiki as a WebDAV folder of Markdown files and of the files they show, opened with an app password only: cookies count for nothing here. */
class DavApiController extends YesWikiController
{
    public const ROOT = '/api/dav';

    #[Route('/api/dav{path}', requirements: ['path' => '(/.*)?'], options: ['acl' => ['public'], RouteProvider::CROSS_SITE => true])]
    public function serve(): Response
    {
        $request = $this->getRequest();
        $uri = $request->getRequestUri();
        $root = strpos($uri, self::ROOT);
        if ($root === false || str_contains(substr($uri, 0, $root), '?')) {
            return new Response(_t('WEBDAV_NEEDS_A_PATH'), Response::HTTP_BAD_REQUEST, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return $this->getService(AppPasswords::class)->answer($request, fn (): Response => $this->answer(substr($uri, 0, $root) . self::ROOT . '/'));
    }

    /** What sabre/dav answers to the current request, for the folder served at that path. */
    private function answer(string $baseUri): Response
    {
        $request = $this->getRequest();
        if ((int)$request->headers->get('Content-Length') > 0 && $request->getContent() === '') {
            return new Response(_t('WEBDAV_BODY_LOST'), Response::HTTP_UNSUPPORTED_MEDIA_TYPE, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        $server = new Server(new Vault($this->getService(ContentFiles::class), $this->getService(AttachedFiles::class), [$this->getService(ListFiles::class), $this->getService(TemplateFiles::class)]), new HeldSapi());
        $server->setBaseUri($baseUri);
        $server->enablePropfindDepthInfinity = true;
        $server->httpRequest = new DavRequest($request->getMethod(), $request->getRequestUri(), $request->headers->all(), $request->getContent());
        $server->addPlugin(new Checksums());
        $failure = null;
        $server->on('exception', function (\Throwable $th) use (&$failure): void {
            $failure = $th;
        });

        ob_start();
        try {
            $server->start();
        } finally {
            ob_end_clean();
        }

        $answer = $server->httpResponse;
        if ($failure !== null && $answer->getStatus() === Response::HTTP_INTERNAL_SERVER_ERROR) {
            $incident = $this->getService(YesWikiRuntime::class)->incident($failure);

            return new Response($incident['error'], Response::HTTP_INTERNAL_SERVER_ERROR, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $headers = $answer->getHeaders() + ['Cache-Control' => ['no-store']];
        $body = $answer->getBody();
        if (!is_resource($body)) {
            return new Response($answer->getBodyAsString(), $answer->getStatus(), $headers);
        }

        return new StreamedResponse(function () use ($body, $answer): void {
            $length = $answer->getHeader('Content-Length');
            stream_copy_to_stream($body, fopen('php://output', 'w') ?: throw new \RuntimeException('no output'), $length === null ? null : (int)$length);
        }, $answer->getStatus(), $headers);
    }
}
