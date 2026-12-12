<?php

if ($user = $this->GetUser()) {
    $max = $user['changescount'];
} else {
    $max = 20;
}

if ($this->GetMethod() != 'xml') {
    echo _t('TO_OBTAIN_RSS_FEED_TO_GO_THIS_ADDRESS') . ' : ';
    echo $this->Link($this->getPageTag(), 'xml', null, $this->Href('xml'));

    return;
}

$readableFilter = '';
if (!$this->UserIsAdmin()) {
    $aclRequest = $this->services->get(YesWiki\Core\Service\AclService::class)->updateRequestWithACL();
    $readableFilter = empty($aclRequest) ? '' : ' and (' . $aclRequest . ')';
}

$pages = $this->LoadAll('select tag, time, user, owner, body from ' . $this->config['table_prefix'] . "pages where latest = 'Y' and comment_on = ''" . $readableFilter . ' order by time desc limit ' . (int)$max);
$pages = array_map(
    fn ($page) => ['body' => mb_substr($page['body'], 0, 500)] + $page,
    $this->services->get(YesWiki\Core\Service\PageManager::class)->checkEntriesACL($pages)
);
if ($pages) {
    if (!($link = $this->GetParameter('link'))) {
        $link = $this->config['root_page'];
    }

    $output = "<?xml version=\"1.0\" encoding=\"iso-8859-1\"?> \n";
    $output .= "<rss version=\"0.91\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\">\n";

    $output .= "<channel>\n";
    $output .= '<title> ' . _t('LATEST_CHANGES_ON') . ' ' . $this->config['wakka_name'] . "</title>\n";
    $output .= '<link>' . $this->config['base_url'] . $link . "</link>\n";
    $output .= '<description> ' . _t('LATEST_CHANGES_ON') . ' ' . $this->config['wakka_name'] . " </description>\n";

    $items = '';
    foreach ($pages as $i => $page) {
        $tag = $page['tag'];

        list($day, $time) = explode(' ', $page['time']);
        $day = preg_replace('/-/', ' ', $day);
        list($hh, $mm, $ss) = explode(':', $time);

        $body = htmlspecialchars($this->Format($page['body'], 'wakka', $page['tag']), ENT_COMPAT, YW_CHARSET);

        $items .= "<item>\n";
        $items .= '<title>' . $tag . ' --- ' . _t('BY') . ' ' . $page['user'] . ' le ' . $day . ' - ' . $hh . ':' . $mm . "</title>\n";
        $items .= '<description> ' . _t('RSS_CHANGE_OF') . ' ' . $tag . ' --- ' . _t('BY') . ' ' . $page['user'] . ' ' . _t('RSS_ON_DATE') . ' ' . $day . ' - ' . $hh . ':' . $mm . $body . "</description>\n";
        $items .= '<dc:format>text/html</dc:format>';
        $items .= '<link>' . $this->config['base_url'] . $tag . '&amp;time=' . rawurlencode($page['time']) . "</link>\n";
        $items .= "</item>\n";
    }

    $output .= $items . "\n";
    $output .= "</channel>\n";
    $output .= "</rss>\n";

    // Définition du type de document et de son encodage.
    header('Content-Type: text/xml; charset=ISO-8859-1');
    echo $output;
    $this->exit();
}
