<?php

$tags = $this->GetParameter('tags');
$class = $this->GetParameter('class');
if (empty($class)) {
    $class = '';
}

if ($this->GetMethod() != 'rss' && $this->GetMethod() != 'xml' && $this->GetMethod() != 'tagrss') {
    echo '<a class="' . $class . ' rss-icon" rel="nofollow" href="' . $this->Href('tagrss', $this->config['root_page'], 'tags=' . $tags) . '" title="' . _t('TAGS_RSS_FEED_FOR_NEW_PAGES_WITH_TAGS') . ' : ' . $tags . '">
		</a>' . "\n";

    return;
}
