<?php

namespace YesWiki\WebDav\Entity;

use Sabre\DAV\INode;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\Xml\Element\XmlFragment;

/** Answers ownCloud's `checksums` property, by which rclone sees a change that keeps a file's size. */
final class Checksums extends ServerPlugin
{
    private const NAMESPACE = 'http://owncloud.org/ns';

    public function initialize(Server $server): void
    {
        $server->xml->namespaceMap[self::NAMESPACE] = 'oc';
        $server->on('propFind', function (PropFind $propFind, INode $node): void {
            if ($node instanceof ContentFile || $node instanceof StoredFile || $node instanceof BuiltFile) {
                $propFind->handle('{' . self::NAMESPACE . '}checksums', function () use ($node): XmlFragment {
                    ['sha1' => $sha1, 'md5' => $md5] = $node->checksums();

                    return new XmlFragment('<oc:checksum xmlns:oc="' . self::NAMESPACE . "\">SHA1:{$sha1} MD5:{$md5}</oc:checksum>");
                });
            }
        });
    }
}
