<?php

use YesWiki\Core\Service\LinkTracker;

$link = $this->GetParameter('link');
if ($link == 'config/root_page') {
    $link = $this->config['root_page'];
    $this->setParameter('link', $link);
}

$linkParts = $this->extractLinkParts($link);
if ($linkParts) {
    $link = $this->href($linkParts['method'], $linkParts['tag'], $linkParts['params']);
    $this->services->get(LinkTracker::class)->forceAddIfNotIncluded($linkParts['tag']);
}
$link = $this->generateLink($link);
$text = $this->GetParameter('text');
$title = $this->GetParameter('title');
$icon = trim($this->GetParameter('icon'));
if (!empty($icon)) {
    if (preg_match('/\s/', $icon)) {
        $icon = '<i class="' . htmlspecialchars($icon, ENT_QUOTES, YW_CHARSET) . '"></i>';
    } else {
        $icon = htmlspecialchars($icon, ENT_QUOTES, YW_CHARSET);
        $icon = '<i class="icon-' . $icon . ' fa fa-' . $icon . '"></i>';
    }
    if (!empty($text)) {
        $icon = $icon . ' ';
    }
}
$class = $this->GetParameter('class');
$class .= (!empty($class) ? ' ' : '') . 'btn';
if (!preg_match('/\bbtn-\w+\b/i', $class)) {
    $class .= ' btn-default';
}

$datasize = '';
if (preg_match('/\bmodalbox\b/i', $class)) {
    $datasize .= 'modal-lg';
}

$nobtn = $this->GetParameter('nobtn');
if (!empty($nobtn) && $nobtn == '1') {
    $class = preg_replace('/\b(?:btn(?!-)|btn-\w+)\b/i', '', $class);
    $class = preg_replace('/(^\s*)|(\s*$)/', '', preg_replace('/\s{2,}/', ' ', $class));
}

$hideIfNoAccess = $this->GetParameter('hideifnoaccess');
if ($hideIfNoAccess == 'true' && isset($linkParts['tag']) && !$GLOBALS['wiki']->HasAccess('read', $linkParts['tag'])) {
    echo '';
} elseif (empty($link)) {
    echo '<div class="alert alert-danger"><strong>' . _t('TEMPLATE_ACTION_BUTTON') . '</strong> : ' . _t('TEMPLATE_LINK_PARAMETER_REQUIRED') . '.</div>' . "\n";
} else {
    $btn = '<a'
        . ' href="' . htmlspecialchars($link, ENT_QUOTES, YW_CHARSET, false) . '"'
        . (!empty($class) ? ' class="' . htmlspecialchars($class, ENT_QUOTES, YW_CHARSET) . '"' : '')
        . (!empty($datasize) ? ' data-size="' . $datasize . '"' : '')
        . ((!empty($datasize) && empty($linkParts)) ? ' data-iframe="1"' : '')
        . (!empty($title) ? ' title="' . htmlentities($title, ENT_COMPAT, YW_CHARSET) . '"' : '');
    $btn .= '>' . $icon . (!empty($text) ? htmlentities($text, ENT_COMPAT, YW_CHARSET) : '') . '</a>';
    echo $btn;
}
