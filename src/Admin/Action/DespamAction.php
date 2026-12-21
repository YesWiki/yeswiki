<?php

namespace YesWiki\Admin\Action;

use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Service\PageManager;
use YesWiki\Content\Service\PageOperationsService;
use YesWiki\Content\Service\PageSummary;
use YesWiki\Core\YesWikiAction;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\CsrfTokenChecker;
use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Component\Component;
use YesWiki\Kernel\Component\ProvidesComponents;
use YesWiki\Kernel\Component\Setting;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Service\DbService;
use YesWiki\Kernel\Service\HibernationService;
use YesWiki\Kernel\Service\PageContext;

/** `{{despam}}`: what changed lately, to send to the trash or take back to an earlier version in one go. */
class DespamAction extends YesWikiAction implements RegisteredAction, ProvidesComponents
{
    private const HOURS_OFFERED = [1, 3, 6, 12, 24, 48, 168, 336, 744];
    private const HOURS_BY_DEFAULT = 24;
    private const VERSIONS_OFFERED = 20;

    public static function performableName(): string
    {
        return 'despam';
    }

    public function components(): array
    {
        return [
            Component::for('despam')
                ->category(Category::Admin)
                ->label(_t('AB_management_despam_label'))
                ->icon('ban')
                ->hint(_t('AB_management_despam_hint'))
                ->previewHeight('200px')
                ->adminOnly()
                ->settings(
                    Setting::note('hint', '')
                        ->hint(_t('AB_management_despam_hint_details'))
                        ->documentedAt('https://yeswiki.net/?LutterContreLeSpam'),
                ),
        ];
    }

    public function run(): string
    {
        if (!$this->getService(AclService::class)->isAdmin()) {
            return $this->alert('danger', _t('DESPAM_ONLY_FOR_ADMINS'));
        }
        $request = $this->getRequest();
        $asked = $request->request->all()['spam'] ?? null;
        $notice = is_array($asked) ? $this->clean(array_filter($asked)) : '';
        $hours = $request->query->getInt('since', self::HOURS_BY_DEFAULT);

        return $notice . $this->render('@core/despam.twig', [
            'tag' => $this->getService(PageContext::class)->getTag(),
            'since' => $hours,
            'periods' => self::HOURS_OFFERED,
            'changes' => $this->changes($hours),
        ]);
    }

    /**
     * What changed in the last hours, newest first, each with the versions it can go back to. Accounts are left out.
     *
     * @return list<array<string, mixed>>
     */
    private function changes(int $hours): array
    {
        $db = $this->getService(DbService::class);
        $pages = $this->getService(PageManager::class);
        $rows = $db->loadAll('SELECT tag FROM ' . $db->prefixTable('pages')
            . " WHERE latest = 'Y' AND type <> ? AND time > " . $db->dateSubHours(max(1, $hours))
            . ' ORDER BY time DESC, id DESC', [PageType::USER]);

        $changes = [];
        foreach ($rows as $row) {
            $page = $pages->getOne($row['tag']);
            if ($page === null) {
                continue;
            }
            $changes[] = [
                'tag' => $page['tag'],
                'title' => $this->getService(PageSummary::class)->title($page),
                'excerpt' => $page['type'] === PageType::COMMENT ? mb_strimwidth(strip_tags(PageBody::content($page['body'])), 0, 120, '…') : '',
                'time' => $page['time'],
                'user' => $page['user'],
                'versions' => array_slice($pages->getRevisions($page['tag'], self::VERSIONS_OFFERED + 1), 1),
            ];
        }

        return $changes;
    }

    /**
     * Sends to the trash or takes back to an earlier version, and says what was done.
     *
     * @param array<string, string> $asked tag => 'delete' or the id of the version to go back to
     */
    private function clean(array $asked): string
    {
        $done = ['DESPAM_RESTORED_PAGES' => [], 'DESPAM_DELETED_PAGES' => []];
        try {
            $this->getService(CsrfTokenChecker::class)->checkToken('main', 'POST', 'csrf-token', false);
            if ($this->getService(HibernationService::class)->isWikiHibernated()) {
                throw new \Exception(_t('WIKI_IN_HIBERNATION'));
            }
            foreach ($asked as $tag => $what) {
                if ($what === 'delete') {
                    $this->getService(PageOperationsService::class)->delete((string)$tag);
                    $done['DESPAM_DELETED_PAGES'][] = $tag;
                } else {
                    $this->getService(PageManager::class)->revertToRevision((string)$tag, (int)$what, true);
                    $done['DESPAM_RESTORED_PAGES'][] = $tag;
                }
            }
        } catch (\Throwable $error) {
            $failed = $this->alert('danger', htmlspecialchars($error->getMessage()));
        }
        $said = [];
        foreach (array_filter($done) as $key => $tags) {
            $said[] = _t($key) . ' : ' . htmlspecialchars(implode(', ', $tags));
        }

        return ($said === [] ? '' : $this->alert('success', implode('<br>', $said))) . ($failed ?? '');
    }

    private function alert(string $type, string $message): string
    {
        return $this->render('@core/alert-message.twig', ['type' => $type, 'message' => $message]);
    }
}
