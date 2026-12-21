<?php

namespace YesWiki\Render\Command;

use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use YesWiki\Render\Service\PublicSite;
use YesWiki\Render\Service\SiteExporter;
use YesWiki\Render\SiteExport\SiteExportException;

/** `./yeswicli site:export <folder>`: writes the public pages of the wiki as a static site. */
class SiteExportCommand extends Command
{
    public function __construct(private readonly ContainerInterface $services)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('site:export')
            ->setDescription('Write what an anonymous visitor reads of this wiki as a static site')
            ->setHelp(
                "Run it again on the same folder to update it: only what changed is written, and pages that are no longer public are removed.\n"
                . 'The exit code is not 0 when a page could not be rendered; its last exported version then stays in place.'
            )
            ->addArgument('folder', InputArgument::REQUIRED, 'An empty folder, or the one of an earlier export')
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'The public address of the exported site; by default the setting public_url; without either there are no RSS feeds, no sitemap.xml and no QR codes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $folder = rtrim((string)$input->getArgument('folder'), '/');
        $folder = str_starts_with($folder, '/') ? $folder : getcwd() . '/' . $folder;
        $url = rtrim((string)($input->getOption('url') ?? $this->services->get(PublicSite::class)->url()), '/');
        if ($url !== '' && preg_match('~^https?://[^/?#]+(/[^?#]*)?$~', $url) !== 1) {
            $output->writeln('<error>--url takes an address such as https://www.example.org</error>');

            return Command::INVALID;
        }

        try {
            $report = $this->services->get(SiteExporter::class)->export($folder, $url, function (string $tag, int $rank, int $total) use ($output): void {
                $output->writeln("  $rank/$total  $tag", OutputInterface::VERBOSITY_VERBOSE);
            });
        } catch (SiteExportException $stopped) {
            $output->writeln('<error>' . $stopped->getMessage() . '</error>');

            return Command::FAILURE;
        }

        foreach ($report->leftOut as $address => $page) {
            $output->writeln("<comment>  left out, missing or not public: $address, used by $page</comment>", OutputInterface::VERBOSITY_VERBOSE);
        }
        if ($report->onlyForTheWiki !== []) {
            $output->writeln('<comment>  left out, they only work on the wiki: ' . implode(', ', $report->onlyForTheWiki) . '</comment>');
        }
        foreach ($report->stillNamed as $address => $file) {
            $output->writeln("<comment>  an author wrote this address of the wiki, and it is not in the export: $address, in $file</comment>");
        }
        if ($url === '') {
            $output->writeln('<comment>  no --url: the site has no RSS feeds, no sitemap.xml, no canonical links and no QR codes, which all need its public address.</comment>');
        }
        foreach ($report->failures as $page => $reason) {
            $output->writeln("<error>  $page: $reason</error>");
        }
        $output->writeln(sprintf(
            '%d pages in %s, %d redirects, %d keywords and %d feeds in %s: %d files, %d written, %d removed, %d left out.',
            $report->pages,
            implode(', ', $report->languages),
            $report->redirects,
            $report->keywords,
            $report->feeds,
            $folder,
            $report->files,
            $report->written,
            $report->removed,
            count($report->leftOut)
        ));
        if ($report->failures !== []) {
            $output->writeln(sprintf('<error>The export is incomplete: %d failure(s).</error>', count($report->failures)));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
