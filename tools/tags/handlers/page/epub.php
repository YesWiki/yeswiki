<?php

error_reporting(0);

if (!$this->HasAccess('read')) {
    echo $this->Header() . '<div class="alert alert-danger">' . _t('DENY_READ') . '</div>' . $this->Footer();

    return;
}

$metadatas = $this->GetMetaDatas($this->GetPageTag());

if (isset($metadatas['ebook-title']) && isset($metadatas['ebook-description']) && isset($metadatas['ebook-author']) && isset($metadatas['ebook-biblio-author']) && isset($metadatas['ebook-cover-image'])) {
    $content_start =
    "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n"
    . "<!DOCTYPE html PUBLIC \"-//W3C//DTD XHTML 1.1//EN\"\n"
    . "    \"http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd\">\n"
    . "<html xmlns=\"http://www.w3.org/1999/xhtml\">\n"
    . '<head>'
    . "<meta http-equiv=\"Content-Type\" content=\"text/html; charset=utf-8\" />\n"
    . "<link rel=\"stylesheet\" type=\"text/css\" href=\"styles.css\" />\n"
    . '<title>' . $metadatas['ebook-title'] . "</title>\n"
    . "</head>\n"
    . "<body>\n";

    $bookEnd = "</body>\n</html>\n";

    include_once 'tools/tags/libs/WikiEbook.php';

    $book = new WikiEbook($this->config['base_url']);
    $book->setTitle($metadatas['ebook-title']);
    $book->setIdentifier($this->href('', $this->getPageTag()), EPub::IDENTIFIER_URI);
    $book->setLanguage($this->config['lang']);
    $book->setDescription($metadatas['ebook-description']);
    $book->setAuthor($metadatas['ebook-author'], $metadatas['ebook-author-biblio']);
    $book->setPublisher($metadatas['ebook-author'], $this->href('', $this->getPageTag()));
    $book->setDate(time());
    $book->setRights(_t('TAGS_PUBLISHED_UNDER_CREATIVE_COMMONS_BY_SA'));
    $book->setSourceURL($this->href('', $this->getPageTag()));
    $styles = $this->Format('{{linkstyle}}');
    preg_match_all('/href="(.*css)"/U', $styles, $matches);
    $cssData = '';
    foreach ($matches[1] as $key => $value) {
        $cssData .= file_get_contents($value);
    }

    $book->addCSSFile('styles.css', 'css1', $cssData);

    $coverImage = read_ebook_cover_image($metadatas['ebook-cover-image']);
    if (!empty($coverImage)) {
        $book->setCoverImage('Cover.jpg', $coverImage['content'], $coverImage['mime']);
    }
    $cover = $content_start . '<h1>' . $metadatas['ebook-title'] . '</h1>' . "\n" . '<h2>' . _t('TAGS_BY') . ': ' . $metadatas['ebook-author'] . '</h2>' . "\n" . $metadatas['ebook-description'] . $bookEnd;
    $book->addChapter(_t('TAGS_ABOUT_THIS_EBOOK'), 'Cover.html', $cover);
    preg_match_all('/{{include.*page="(.*)".*class="(.*)".*}}/U', $this->page['body'], $matches);
    foreach ($matches[1] as $nb => $pageWiki) {
        $page = $this->LoadPage($pageWiki);
        if (empty($page) || !$this->HasAccess('read', $pageWiki)) {
            continue;
        }
        $url = explode('wakka.php', $this->config['base_url']);
        if (YW_CHARSET != 'UTF-8') {
            $contentpage = mb_convert_encoding($content_start . str_replace('<img loading="lazy" src="' . $url[0], '<img loading="lazy" src="', $this->Format('{{include page="' . $pageWiki . '" class="' . $matches[2][$nb] . '"}}')) . $bookEnd, 'UTF-8', 'ISO-8859-1');
        } else {
            $contentpage = $content_start . str_replace('<img loading="lazy" src="' . $url[0], '<img loading="lazy" src="', $this->Format('{{include page="' . $pageWiki . '" class="' . $matches[2][$nb] . '"}}')) . $bookEnd;
        }
        $book->addChapter(get_title_from_body($page), $pageWiki . '.html', $contentpage, false, EPub::EXTERNAL_REF_ADD);
    }

    $book->finalize();
    $zipData = $book->sendBook($this->getPageTag());
} else {
    echo $this->Header() . '<div class="alert alert-danger">' . _t('TAGS_NO_EBOOK_METADATAS') . '</div>' . $this->Footer();
}
