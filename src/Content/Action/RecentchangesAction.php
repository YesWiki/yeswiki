<?php

namespace YesWiki\Content\Action;

use YesWiki\Content\Service\PageManager;
use YesWiki\Core\YesWikiAction;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Identity\Service\ShareCredits;
use YesWiki\Kernel\Component\Category;
use YesWiki\Kernel\Component\Component;
use YesWiki\Kernel\Component\ProvidesComponents;
use YesWiki\Kernel\Component\Setting;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Service\DateService;
use YesWiki\Kernel\Service\PerformableArguments;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\LinkRenderer;

class RecentchangesAction extends YesWikiAction implements RegisteredAction, ProvidesComponents
{
    public static function performableName(): string
    {
        return 'recentchanges';
    }

    public function components(): array
    {
        return [
            Component::for('recentchanges')
                ->category(Category::Admin)
                ->label(_t('AB_advanced_action_recentchanges_label'))
                ->icon('history')
                ->previewHeight('200px')
                ->settings(
                    Setting::number('max')
                        ->label(_t('AB_advanced_action_recentchanges_max_label'))
                        ->default('')
                        ->min(1),
                    Setting::text('period')
                        ->label(_t('AB_advanced_action_recentchanges_period_label'))
                        ->hint(_t('AB_advanced_action_recentchanges_period_hint')),
                ),
        ];
    }

    public function run(): string
    {
        ob_start();
        try {
            $this->emit();
        } catch (\Throwable $t) {
            $this->output .= (string)ob_get_clean();

            throw $t;
        }

        return (string)ob_get_clean();
    }

    private function emit(): void
    {
        if ($max = $this->getService(PerformableArguments::class)->get('max')) {
            if ($max == 'last') {
                $max = 500;
            } else {
                $last = (int)$max;
            }
        } elseif ($user = $this->getService(AuthenticationService::class)->getLoggedUser()) {
            $max = $user['changescount'];
        } else {
            $max = 500;
        }

        $period = isset($_GET['period']) ? $_GET['period'] : $this->getService(PerformableArguments::class)->get('period');
        $dateMin = '';
        if (in_array($period, ['day', 'week', 'month'], true)) {
            switch ($period) {
                case 'day':
                    $d = strtotime('-1 day');
                    $dateMin = date('Y-m-d H:i:s', $d);
                    break;
                case 'week':
                    $d = strtotime('-1 week');
                    $dateMin = date('Y-m-d H:i:s', $d);
                    break;
                case 'month':
                    $d = strtotime('-1 month');
                    $dateMin = date('Y-m-d H:i:s', $d);
                    break;
            }
        }

        if ($pages = $this->getService(PageManager::class)->getRecentlyChanged($max, $dateMin)) {
            $svgIcon = '<img style="vertical-align:baseline;" width="12" src=\'data:image/svg+xml;utf8,<svg height="1792" viewBox="0 0 1792 1792" width="1792" xmlns="http://www.w3.org/2000/svg"><path d="M192 1664h288v-288h-288v288zm352 0h320v-288h-320v288zm-352-352h288v-320h-288v320zm352 0h320v-320h-320v320zm-352-384h288v-288h-288v288zm736 736h320v-288h-320v288zm-384-736h320v-288h-320v288zm768 736h288v-288h-288v288zm-384-352h320v-320h-320v320zm-352-864v-288q0-13-9.5-22.5t-22.5-9.5h-64q-13 0-22.5 9.5t-9.5 22.5v288q0 13 9.5 22.5t22.5 9.5h64q13 0 22.5-9.5t9.5-22.5zm736 864h288v-320h-288v320zm-384-384h320v-288h-320v288zm384 0h288v-288h-288v288zm32-480v-288q0-13-9.5-22.5t-22.5-9.5h-64q-13 0-22.5 9.5t-9.5 22.5v288q0 13 9.5 22.5t22.5 9.5h64q13 0 22.5-9.5t9.5-22.5zm384-64v1280q0 52-38 90t-90 38h-1408q-52 0-90-38t-38-90v-1280q0-52 38-90t90-38h128v-96q0-66 47-113t113-47h64q66 0 113 47t47 113v96h384v-96q0-66 47-113t113-47h64q66 0 113 47t47 113v96h128q52 0 90 38t38 90z"/></svg>\' alt="' . _t('HISTORY') . '">';

            if ($this->getService(PerformableArguments::class)->get('max')) {
                foreach ($pages as $i => $page) {
                    echo '<small><a href="' . $this->getService(UrlFormatter::class)->href('revisions', $page['tag']) . '">' . $svgIcon . '</a>&nbsp;' . $page['time'] . '</small> ', $this->getService(LinkRenderer::class)->linkToPage($page['tag'], '', ''),' <small>' . _t('BY') . ' ', $this->author($page), "</small><br>\n";
                }
            } else {
                $curday = '';
                foreach ($pages as $i => $page) {
                    list($day, $time) = explode(' ', $page['time']);
                    if ($day != $curday) {
                        if ($curday) {
                            echo "<br>\n";
                        }
                        echo '<strong>' . htmlspecialchars($this->getService(DateService::class)->display($day) ?: $day) . '&nbsp;:</strong><br>' . "\n";
                        $curday = $day;
                    }

                    echo '<small><a href="' . $this->getService(UrlFormatter::class)->href('revisions', $page['tag']) . '">' . $svgIcon . '</a>&nbsp;' . $time . '</small> ', $this->getService(LinkRenderer::class)->linkToPage($page['tag'], '', ''),' <small>' . _t('BY') . ' ', $this->author($page), "</small><br>\n";
                }
            }
        }
    }

    /** @param array<string, mixed> $page the last author as HTML: a link to their page, or the credit of an edit made through a share link */
    private function author(array $page): string
    {
        $credit = $this->getService(ShareCredits::class)->creditOf((string)$page['tag'], (int)$page['id'], (string)$page['user']);

        return $credit === null
            ? (string)$this->getService(LinkRenderer::class)->linkToPage($page['user'], '', '')
            : htmlspecialchars($credit, ENT_COMPAT, YW_CHARSET);
    }
}
