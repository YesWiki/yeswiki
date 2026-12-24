<?php

namespace YesWiki\WebDav\Entity;

use Sabre\HTTP\Request;
use Sabre\HTTP\ResponseInterface;
use Sabre\HTTP\Sapi;

/** Keeps sabre/dav away from PHP's own request and output, which the wiki's kernel reads and sends. */
final class HeldSapi extends Sapi
{
    public static function getRequest(): Request
    {
        return new Request('GET', '/');
    }

    public static function sendResponse(ResponseInterface $response): void
    {
    }
}
