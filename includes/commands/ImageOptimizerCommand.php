<?php

// core:image-optimize, the conversion of the PNG, JPEG and BMP images of files/ to WebP, with every page and entry pointing to them updated.

namespace YesWiki\Core\Commands;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use YesWiki\Core\Service\DbService;
use YesWiki\Wiki;

class ImageOptimizerCommand extends Command
{
    protected static $defaultName = 'core:image-optimize';
    private const SOURCE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'bmp'];
    private const DATED = '/^(.+)_(\d{14})_(\d{14})\.([^.]+)$/';
    private const NAME_CHARS = '[\w\p{L}\p{M}.\-%~+]';

    protected $wiki;

    public function __construct(Wiki &$wiki)
    {
        parent::__construct();
        $this->wiki = $wiki;
    }

    protected function configure()
    {
        $this
            ->setDescription('Convert the images of files/ to WebP and update the pages and entries that use them.')
            ->setHelp("Without --forcewebp, lists what would be converted.\n"
                . 'With it, writes a WebP copy of each PNG, JPEG and BMP image of files/ when it is smaller, points the latest version of every page '
                . "and entry to it (attach actions, image fields, links), then deletes the original and its thumbnails in cache/.\n"
                . 'Older page versions keep the old names. Run it as the user that owns files/, after a backup of the database and of files/.')
            ->addOption('forcewebp', 'f', InputOption::VALUE_NONE, 'Convert to webp format, update the pages and delete the originals')
            ->addOption('quality', null, InputOption::VALUE_REQUIRED, 'WebP quality, from 0 to 100', '80');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        if (!function_exists('imagewebp')) {
            $output->writeln('<error>PHP GD has no WebP support.</error>');

            return Command::FAILURE;
        }
        $apply = (bool)$input->getOption('forcewebp');
        $quality = max(0, min(100, (int)$input->getOption('quality')));
        [$candidates, $skipped] = $this->candidates();
        foreach ($skipped as $name => $reason) {
            $output->writeln("skip $name: $reason");
        }
        if (!$apply) {
            $size = array_sum(array_map(fn ($name) => filesize("files/$name"), array_keys($candidates)));
            $output->writeln(count($candidates) . ' images to convert, ' . $this->humanFilesize($size) . '. Add --forcewebp to convert them.');

            return Command::SUCCESS;
        }

        $renamed = [];
        $before = $after = 0;
        foreach ($candidates as $name => $webp) {
            $size = filesize("files/$name");
            if (!$this->convert("files/$name", "files/$webp", $quality)) {
                $output->writeln("skip $name: the WebP copy is not smaller or could not be written");
                continue;
            }
            $renamed[$name] = $webp;
            $before += $size;
            $after += filesize("files/$webp");
            $output->writeln("$name: " . $this->humanFilesize($size) . ' -> ' . $this->humanFilesize(filesize("files/$webp")));
        }
        $pages = $this->updatePages($renamed);
        $cache = scandir('cache') ?: [];
        foreach (array_keys($renamed) as $name) {
            unlink("files/$name");
            $this->removeThumbnails($name, $cache);
        }
        $output->writeln(count($renamed) . ' images converted, ' . $this->humanFilesize($before) . ' -> ' . $this->humanFilesize($after) . ", $pages pages and entries updated.");

        return Command::SUCCESS;
    }

    /** [[file => webp name] to convert, [file => reason] left as they are]: a name whose WebP twin exists, or attached under the same name with two extensions, is left. */
    private function candidates(): array
    {
        $names = array_values(array_filter(scandir('files') ?: [], fn ($f) => is_file("files/$f")));
        $extensionsOf = [];
        foreach ($names as $name) {
            if (preg_match(self::DATED, $name, $m)) {
                $extensionsOf[$m[1]][strtolower($m[4])] = true;
            }
        }
        $candidates = $skipped = [];
        foreach ($names as $name) {
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($extension, self::SOURCE_EXTENSIONS, true)) {
                continue;
            }
            $webp = substr($name, 0, -strlen($extension)) . 'webp';
            if (file_exists("files/$webp")) {
                $skipped[$name] = "files/$webp exists";
            } elseif (preg_match(self::DATED, $name, $m) && count($extensionsOf[$m[1]]) > 1) {
                $skipped[$name] = 'attached under the same name with ' . implode(', ', array_keys($extensionsOf[$m[1]]));
            } else {
                $candidates[$name] = $webp;
            }
        }

        return [$candidates, $skipped];
    }

    /** Writes the WebP copy of an image, upright and with its transparency, and tells whether it was written and is smaller than the image. */
    private function convert(string $source, string $target, int $quality): bool
    {
        $type = @getimagesize($source)[2] ?? null;
        $image = match ($type) {
            IMAGETYPE_PNG => @imagecreatefrompng($source),
            IMAGETYPE_JPEG => @imagecreatefromjpeg($source),
            IMAGETYPE_BMP => @imagecreatefrombmp($source),
            default => false,
        };
        if (!$image) {
            return false;
        }
        if ($type === IMAGETYPE_JPEG) {
            $image = $this->upright($image, $source);
        }
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $written = @imagewebp($image, $target, $quality);
        clearstatcache(true, $target);
        if ($written && filesize($target) > 0 && filesize($target) < filesize($source)) {
            touch($target, filemtime($source));

            return true;
        }
        @unlink($target);

        return false;
    }

    /** Turns a JPEG image as its EXIF orientation says, since WebP keeps no EXIF. */
    private function upright(\GdImage $image, string $source): \GdImage
    {
        $orientation = function_exists('exif_read_data') ? (int)(@exif_read_data($source)['Orientation'] ?? 1) : 1;
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        $angle = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
        if ($angle === 0) {
            return $image;
        }
        $turned = imagerotate($image, $angle, 0);
        if ($turned === false) {
            return $image;
        }

        return $turned;
    }

    /** Points the latest version of every page and entry to the WebP names, and returns how many changed. */
    private function updatePages(array $renamed): int
    {
        if (!$renamed) {
            return 0;
        }
        $full = [];
        $attached = [];
        foreach ($renamed as $name => $webp) {
            $full[$name] = $webp;
            $full[substr(json_encode($name), 1, -1)] = substr(json_encode($webp), 1, -1);
            $full[rawurlencode($name)] = rawurlencode($webp);
            if (preg_match(self::DATED, $name, $m)) {
                $attached[$m[1] . '.' . $m[4]] = true;
            }
        }
        $db = $this->wiki->services->get(DbService::class);
        $table = $db->prefixTable('pages');
        $fullPattern = '/(?<!' . self::NAME_CHARS . '|\\\\)((?:' . self::NAME_CHARS . '|\\\\u[0-9a-fA-F]{4})+\.(?:png|jpe?g|bmp))(?![\w])/iu';
        $attachPattern = '/(\b(?:attach)?file=\\\\?")(?:([^"\\\\\/]+)\/)?([^"\\\\\/]+)\.(png|jpe?g|bmp)(\\\\?")/iu';
        $changed = 0;
        foreach ($db->loadAll("SELECT id, tag, body FROM $table WHERE latest = 'Y'") as $page) {
            $body = preg_replace_callback($fullPattern, fn ($m) => $full[$m[1]] ?? $m[1], $page['body']);
            $body = preg_replace_callback($attachPattern, function ($m) use ($page, $attached) {
                $name = str_contains($m[3], '\\u') ? (json_decode('"' . $m[3] . '"') ?? $m[3]) : $m[3];
                $owner = $m[2] !== '' ? $m[2] : $page['tag'];

                return isset($attached[$owner . '_' . $name . '.' . $m[4]]) ? $m[1] . ($m[2] !== '' ? $m[2] . '/' : '') . $m[3] . '.webp' . $m[5] : $m[0];
            }, $body ?? $page['body']);
            if ($body !== null && $body !== $page['body']) {
                $db->query("UPDATE $table SET body = '" . $db->escape($body) . "' WHERE id = '" . $db->escape($page['id']) . "'");
                $changed++;
            }
        }

        return $changed;
    }

    /** Deletes the thumbnails cache/ holds for an image of files/. */
    private function removeThumbnails(string $name, array $cache): void
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $pattern = preg_match(self::DATED, $name, $m)
            ? '/^' . preg_quote($m[1], '/') . '_(?:vignette|cropped)_\d+_\d+_' . $m[2] . '_' . $m[3] . '\.' . preg_quote($extension, '/') . '(?:\.webp)?$/'
            : '/^' . preg_quote(pathinfo($name, PATHINFO_FILENAME), '/') . '_(?:vignette|cropped)_\d+_\d+.*\.' . preg_quote($extension, '/') . '(?:\.webp)?$/';
        foreach ($cache as $file) {
            if (preg_match($pattern, $file)) {
                @unlink("cache/$file");
            }
        }
    }

    /** A number of bytes, in B, KB, MB, GB or TB. */
    private function humanFilesize($bytes, $decimals = 2)
    {
        $factor = (int)floor((strlen((string)(int)$bytes) - 1) / 3);
        $sz = 'KMGT';

        return sprintf("%.{$decimals}f", $bytes / pow(1024, $factor)) . ($factor > 0 ? $sz[$factor - 1] : '') . 'B';
    }
}
