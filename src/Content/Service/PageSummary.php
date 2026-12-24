<?php

namespace YesWiki\Content\Service;

use Psr\Container\ContainerInterface;
use YesWiki\Content\Entity\PageBody;
use YesWiki\Content\Entity\PageType;
use YesWiki\Content\Entity\Translations;
use YesWiki\Files\Service\AttachedFilePaths;
use YesWiki\Files\Service\ImageResizer;
use YesWiki\Files\Service\RemoteImageCache;
use YesWiki\Files\Service\Storage;
use YesWiki\Render\Service\MarkdownFormatterService;

/** A page's title and its first picture, for the cards `{{filtertags}}` and friends draw. */
class PageSummary
{
    public function __construct(private readonly ContainerInterface $services)
    {
    }

    /**
     * The page's title: its own if it has one (a form's label, a file's name), else its first big heading, else its tag.
     *
     * @param array<string, mixed> $page
     */
    public function title(array $page): string
    {
        $body = $this->bodyForReader($page);
        $content = PageBody::content($body);

        $entryTitle = (string)match ($page['type'] ?? '') {
            PageType::FORM => $body['label'] ?? '',
            PageType::FILE => $body['original_filename'] ?? $body[PageBody::TITLE] ?? '',
            PageType::USER => $body['username'] ?? '',
            default => $body[PageBody::TITLE] ?? $body['bf_titre'] ?? '',
        };
        if ($entryTitle !== '') {
            $title = $entryTitle;
        } else {
            $heading = PageBody::heading($content);
            $title = $heading === ''
                ? $page['tag']
                : $this->services->get(MarkdownFormatterService::class)->format($heading);
        }

        return strip_tags($title);
    }

    /**
     * The first picture the page shows, as an `<img>`, or '' when it shows none.
     *
     * @param array<string, mixed> $page
     */
    public function image(array $page): string
    {
        $body = $this->bodyForReader($page);
        $content = PageBody::content($body);
        preg_match_all("/\{\{attach.*file=\".*\.(?i)(jpg|png|gif|bmp).*\}\}/U", $content, $images);
        if (isset($images[0][0]) && $images[0][0] != '') {
            preg_match_all("/.*file=\"(.*\.(?i)(jpg|png|gif|bmp))\".*desc=\"(.*)\".*\}\}/U", $images[0][0], $attachimg);
            $image = $this->thumbnail(
                $this->services->get(AttachedFilePaths::class)->uploadPath()
                    . '/' . $attachimg[1][0],
                $attachimg[3][0] ?? '',
                'filtered-image'
            );
        } else {
            $imagefile = $body['imagebf_image'] ?? '';
            if ($imagefile != '') {
                $class = 'filtered-image img-responsive';
                $image = RemoteImageCache::isRemote($imagefile)
                    ? self::img($this->services->get(RemoteImageCache::class)->localUrl($imagefile, 300, 225), '', $class)
                    : $this->thumbnail('files/' . $imagefile, '', $class);
            } else {
                preg_match_all("/\[\[(http.*\.(?i)(jpg|png|gif|bmp)) .*\]\]/U", $content, $image);
                if (isset($image[1][0])) {
                    $image = $this->services->get(MarkdownFormatterService::class)->format('""<img loading="lazy" alt=\'\' class="img-responsive" src="' . trim(str_replace('\\', '', $image[1][0])) . '" />""');
                } else {
                    preg_match_all("/\<img.*src=\"(.*)\"/U", $content, $image);
                    if (isset($image[1][0])) {
                        $image = $this->services->get(MarkdownFormatterService::class)->format('""<img loading="lazy" alt=\'\' class="img-responsive" src="' . trim($image[1][0]) . '" />""');
                    } else {
                        $image = '';
                    }
                }
            }
        }

        return $image;
    }

    /**
     * The page's body in the reader's language, its translations applied.
     *
     * @param array<string, mixed> $page
     *
     * @return array<string, mixed>
     */
    private function bodyForReader(array $page): array
    {
        $body = is_array($page['body'] ?? null) ? $page['body'] : [];
        if (!Translations::carries($body)) {
            return $body;
        }
        $translatable = $this->services->get(TranslatableContent::class);
        if (empty($body['form_id'])) {
            return $translatable->forReader($body, $translatable->sourceLanguageOfPage(is_array($page['metadatas'] ?? null) ? $page['metadatas'] : null));
        }

        $form = $this->services->get(FormManager::class)->getOne((string)$body['form_id']);
        $language = $translatable->readerLanguage();
        if ($language === $translatable->sourceLanguageOf($form ?? [])) {
            return Translations::strip($body);
        }
        $translated = Translations::apply($body, $language);
        $translated[PageBody::TITLE] = $this->services->get(FormPropertiesService::class)->translatedTitleOf($form, $body, $language);

        return $translated;
    }

    /** A resized `<img>` for a file already on disk, or '' when it cannot be produced. */
    private function thumbnail(string $fileName, string $description, string $class): string
    {
        if ($fileName === '' || !$this->services->get(Storage::class)->exists($fileName)) {
            return '';
        }

        $resizer = $this->services->get(ImageResizer::class);
        $thumbnail = $resizer->resizedFilename($fileName, '300', '225', 'fit');
        if (!$this->services->get(Storage::class)->exists($thumbnail) && $resizer->resize($fileName, $thumbnail, 300, 225) !== $thumbnail) {
            $thumbnail = $fileName;
        }

        return self::img($thumbnail, $description, $class);
    }

    private static function img(string $address, string $description, string $class): string
    {
        return '<img loading="lazy" class="' . htmlspecialchars($class, ENT_COMPAT, YW_CHARSET) . '"'
            . ' src="' . htmlspecialchars($address, ENT_COMPAT, YW_CHARSET) . '"'
            . ' alt="' . htmlspecialchars($description, ENT_COMPAT, YW_CHARSET) . '" />';
    }
}
