<?php

namespace YesWiki\Import\Service;

use League\HTMLToMarkdown\HtmlConverter;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use YesWiki\Content\Service\EntryUploads;
use YesWiki\Content\Service\FeedLoader;
use YesWiki\Kernel\Service\StringUtilService;

#[Autoconfigure(autowire: false)]
class RssImporter extends Importer
{
    private const FORM_TEMPLATE = <<<EOT
texte***bf_titre***Titre***255***255*** *** ***text***1*** *** *** * *** * *** *** *** ***
image***bf_image***Image***400***400***1000***1000***right***0*** *** *** * *** * *** *** *** ***
textelong***bf_chapeau***Résumé***80***8*** *** ***wiki***0*** *** *** * *** * *** *** *** ***
textelong***bf_description***Contenu***80***12*** *** ***wiki***0*** *** *** * *** * *** *** *** ***
texte***bf_auteurice***Auteurices***255***255*** *** ***wiki***0*** *** *** * *** * *** *** *** ***
tags***bf_categories***Catégories*** *** *** *** *** ***0*** *** *** * *** * *** *** *** ***
lien_internet***bf_url***Url de l'article*** *** *** *** *** ***0*** *** *** * *** * *** *** *** ***
EOT;

    /** A feed, or the one a web page announces, read afresh: a cached page no longer says which feed it led to. */
    public static function recognise(string $address, ContainerInterface $services): array
    {
        return $services->get(FeedLoader::class)->read(
            $address,
            static fn (\SimplePie\SimplePie $feed): array => $feed->error() || (string)$feed->subscribe_url() === ''
                ? []
                : [(string)$feed->subscribe_url() => html_entity_decode((string)$feed->get_title(), ENT_QUOTES | ENT_HTML5)],
            cache: false
        ) ?? [];
    }

    public static function getAdminFields(): array
    {
        return [
            'url' => ['type' => 'url', 'required' => true, 'label' => 'IMPORTER_FIELD_RSS_URL'],
        ];
    }

    public static function getOwnFields(): array
    {
        return [
            ['key' => 'bf_titre', 'label' => 'Titre'],
            ['key' => 'bf_auteurice', 'label' => 'Auteurices'],
            ['key' => 'bf_categories', 'label' => 'Catégories'],
            ['key' => 'bf_chapeau', 'label' => 'Résumé'],
            ['key' => 'bf_description', 'label' => 'Contenu'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws \RuntimeException when the feed cannot be read
     */
    public function getData(): array
    {
        $data = $this->getService(FeedLoader::class)->read(
            (string)$this->config['url'],
            function (\SimplePie\SimplePie $feed): array {
                $data = [];
                $errors = $feed->error();
                if ($errors) {
                    throw $this->unreadable(implode(', ', (array)$errors));
                }
                $rssItems = $feed->get_items();
                echo count($rssItems) . ' article(s) trouvé(s) dans le flux.' . "\n";
                foreach ($rssItems as $item) {
                    $content = (string)$item->get_content();
                    preg_match_all(
                        '~<img\s[^>]*?src\s*=\s*[\'\"]([^\'\"]*?)[\'\"][^>]*?>~',
                        $content,
                        $matches
                    );
                    $img = $matches[1][0] ?? '';
                    if (empty($img)) {
                        if ($enclosure = $item->get_enclosure()) {
                            $img = $enclosure->get_thumbnail() ?: $enclosure->get_link();
                        }
                    }
                    if (empty($img) && ($thumbnail = $item->get_thumbnail())) {
                        $img = $thumbnail['url'];
                    }
                    $cats = [];
                    $categories = $item->get_categories();
                    if (!empty($categories)) {
                        foreach ($categories as $category) {
                            $cats[] = $category->get_label();
                        }
                    }
                    if ($author = $item->get_author()) {
                        $author = $author->get_name();
                    }
                    $data[] = [
                        'title' => $item->get_title(),
                        'author' => $author,
                        'categories' => $cats,
                        'summary' => $item->get_description(),
                        'link' => $item->get_link(),
                        'date' => $item->get_date('Y-m-d H:i:s'),
                        'content' => $content,
                        'image' => $img,
                    ];
                }

                return $data;
            }
        );

        return $data ?? throw $this->unreadable();
    }

    /**
     * @return array<array-key, array<string, mixed>>
     */
    public function mapData(mixed $data): array
    {
        $preparedData = [];
        $converter = new HtmlConverter(['strip_tags' => true]);
        foreach ($data as $i => $item) {
            $entry = [];
            $entry['bf_titre'] = $item['title'];
            $entry['bf_auteurice'] = $item['author'];
            $entry['bf_categories'] = implode(', ', $item['categories']);
            $entry['bf_description'] = $converter->convert($item['content']);
            $entry['bf_chapeau'] = $converter->convert($item['summary']);
            $entry['bf_url'] = $item['link'];
            $entry['date_creation_fiche'] = $item['date'];
            $entry['imagebf_image'] = $item['image'];
            $preparedData[$i] = $this->applyFieldsMapping($entry);
        }

        return $preparedData;
    }

    /**
     * @param array<mixed> $data
     */
    public function syncData(array $data): void
    {
        $existingEntries = $this->entryManager->search(['formsIds' => [$this->config['formId']]]);
        $image = $this->config['fieldsMapping']['imagebf_image'] ?? 'imagebf_image';
        $created = [];
        foreach ($data as $entry) {
            $res = StringUtilService::searchNested($existingEntries, 'bf_url', $entry['bf_url']);
            if (!$res) {
                $entry[$image] = $this->importerManager->downloadFile((string)($entry[$image] ?? ''));
                $created[] = (string)($this->entryManager->create($this->config['formId'], $entry, false, $entry['bf_url'])['tag'] ?? '');
                echo 'L\'article "' . ($entry['bf_titre'] ?? $entry['bf_url']) . '" créé.' . "\n";
            } else {
                echo 'L\'article "' . ($entry['bf_titre'] ?? $entry['bf_url']) . '" existe déja.' . "\n";
            }
        }
        $this->getService(EntryUploads::class)->becomeFiles(array_values(array_filter($created)));
    }

    public function syncFormModel(): void
    {
        $this->createFormIfMissing('Imports de flux RSS', self::FORM_TEMPLATE);
    }
}
