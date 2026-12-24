<?php

namespace YesWiki\Social\Action;

use YesWiki\Core\YesWikiAction;
use YesWiki\Kernel\Performable\RegisteredAction;
use YesWiki\Kernel\Service\PerformableArguments;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\MarkdownFormatterService;
use YesWiki\Social\Service\CommentService;

/**
 * `{{recentlycommented}}` -- converted from the procedural actions/recentlycommented.php by ticket 06.
 */
class RecentlycommentedAction extends YesWikiAction implements RegisteredAction
{
    public static function performableName(): string
    {
        return 'recentlycommented';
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
                $max = 50;
            } else {
                $last = (int)$max;
            }
        } else {
            $max = 50;
        }

        if ($pages = $this->getService(CommentService::class)->getRecentlyCommented($max)) {
            if ($this->getService(PerformableArguments::class)->get('max')) {
                foreach ($pages as $page) {
                    echo '(',$page['comment_time'],') <a href="',$this->getService(UrlFormatter::class)->href('', $page['tag'], 'show_comments=1'),'#',htmlspecialchars((string)$page['comment_tag'], ENT_QUOTES, YW_CHARSET),'">',htmlspecialchars((string)$page['tag'], ENT_QUOTES, YW_CHARSET),'</a> . . . . ' . _t('LAST_COMMENT') . ' ' . _t('BY') . ' ',$this->getService(MarkdownFormatterService::class)->format($page['comment_user']),"<br />\n";
                }
            } else {
                $curday = '';
                foreach ($pages as $page) {
                    list($day, $time) = explode(' ', $page['comment_time']);
                    if ($day != $curday) {
                        if ($curday) {
                            echo "<br />\n";
                        }
                        echo "<b>$day&nbsp;:</b><br />\n";
                        $curday = $day;
                    }

                    echo '&nbsp;&nbsp;&nbsp;(',$time,') <a href="',$this->getService(UrlFormatter::class)->href('', $page['tag'], 'show_comments=1'),'#',htmlspecialchars((string)$page['comment_tag'], ENT_QUOTES, YW_CHARSET),'">',htmlspecialchars((string)$page['tag'], ENT_QUOTES, YW_CHARSET),'</a> . . . . ' . _t('LAST_COMMENT') . ' ' . _t('BY') . ' ',$this->getService(MarkdownFormatterService::class)->format($page['comment_user']),"<br />\n";
                }
            }
        } else {
            echo '<i>' . _t('NO_RECENT_COMMENTS_ON_PAGES') . '.</i>';
        }
    }
}
