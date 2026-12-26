<?php

namespace YesWiki\Content\Handler;

use YesWiki\Content\Service\TagRename;
use YesWiki\Core\YesWikiHandler;
use YesWiki\Kernel\Performable\RegisteredHandler;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\Redirector;
use YesWiki\Kernel\Service\RuntimeConfig;
use YesWiki\Kernel\Service\UrlFormatter;

/** `/PageName/rename`: its owner or an admin gives a page or an entry another tag, and the old address redirects (webdav 22). */
class RenameHandler extends YesWikiHandler implements RegisteredHandler
{
    public static function performableName(): string
    {
        return 'rename';
    }

    public function run(): string
    {
        $rename = $this->getService(TagRename::class);
        $config = $this->getService(RuntimeConfig::class);
        $tag = $this->getService(PageContext::class)->getTag();
        $posted = $this->getRequest()->request;
        $newTag = trim((string)$posted->get('newTag', ''));
        $error = $rename->mayRename($tag) ? '' : _t('RENAME_NOT_ALLOWED');
        if ($error === '' && $this->getRequest()->isMethod('POST')) {
            $error = (string)$rename->refusal($tag, $newTag);
            if ($error === '') {
                $rename->rename($tag, $newTag, $posted->getBoolean('permanent'));
                $this->getService(Redirector::class)->redirect($this->getService(UrlFormatter::class)->href('', $newTag, null, false));
            }
        }

        return $this->renderFullPage('@core/handlers/rename.twig', [
            'tag' => $tag,
            'newTag' => $newTag ?: $tag,
            'error' => $error,
            'allowed' => $rename->mayRename($tag),
            'days' => (int)($config['tag_alias_days'] ?? TagRename::DEFAULT_ALIAS_DAYS),
            'baseUrl' => preg_replace('/\?$/Ui', '', (string)$config['base_url']),
        ]);
    }
}
