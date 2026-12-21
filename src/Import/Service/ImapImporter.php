<?php

namespace YesWiki\Import\Service;

use League\HTMLToMarkdown\HtmlConverter;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use YesWiki\Files\Service\Storage;
use YesWiki\Kernel\Service\StringUtilService;

#[Autoconfigure(autowire: false)]
class ImapImporter extends Importer
{
    private const FORM_TEMPLATE = <<<EOT
texte***bf_titre***Sujet***255***255*** *** ***text***1*** *** *** * *** * *** *** *** ***
date***bf_date***Date de réception*** *** *** *** *** ***0*** *** *** * *** * *** *** *** ***
texte***bf_auteurice***Emeteurice***255***255*** *** *** ***0*** *** *** * *** * *** *** *** ***
email***bf_auteurice_email***Email émeteurice*** *** *** *** *** ***0*** *** *** * *** * *** *** *** ***
textelong***bf_description***Message***80***12*** *** ***wiki***0*** *** *** * *** * *** *** *** ***
texte***message_id***message_id***80***8*** *** ***wiki***0*** *** *** * *** * *** *** *** ***
EOT;

    protected mixed $mailBox = null;

    /**
     * Check if config input is good enough to be used by Importer.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed> checked config
     */
    public function checkConfig(array $config)
    {
        $config = parent::checkConfig($config);
        $folder = $this->source === ImporterManager::PREVIEW ? '' : (string)($config['attachments_folder'] ?? '');
        $config['attachments_folder'] = $folder === '' ? null : $folder;
        $storage = $this->services->get(Storage::class);
        if ($folder !== '' && !$storage->directoryExists($folder) && !$storage->makeDirectory($folder)) {
            throw new \Exception("Folder for attachments {$folder} couldn't be created.");
        }

        return $config;
    }

    public static function getAdminFields(): array
    {
        return [
            'imap_server_and_folder' => ['type' => 'text', 'required' => true],
            'imap_user' => ['type' => 'text', 'required' => true],
            'imap_password' => ['type' => 'password', 'required' => true],
            'imap_query' => ['type' => 'text', 'required' => true],
            'attachments_folder' => ['type' => 'text', 'required' => false],
        ];
    }

    public static function getOwnFields(): array
    {
        return [
            ['key' => 'bf_titre', 'label' => 'Sujet'],
            ['key' => 'bf_date', 'label' => 'Date de réception'],
            ['key' => 'bf_auteurice', 'label' => 'Emeteurice'],
            ['key' => 'bf_auteurice_email', 'label' => 'Email émeteurice'],
            ['key' => 'bf_description', 'label' => 'Message'],
        ];
    }

    public function authenticate(): void
    {
        if (!class_exists(\PhpImap\Mailbox::class)) {
            throw new \Exception('L\'import de mails demande la librairie php-imap : "composer require php-imap/php-imap" (et l\'extension php "imap").');
        }

        $this->mailBox = new \PhpImap\Mailbox(
            $this->config['imap_server_and_folder'],
            $this->config['imap_user'],
            $this->config['imap_password'],
            $this->config['attachments_folder'],
            'UTF-8',
            true,
            true
        );

        $this->mailBox->setConnectionArgs(
            CL_EXPUNGE
        );
    }

    /**
     * @return array<string, mixed> the mails found, keyed by message id
     */
    public function getData(): array
    {
        $this->authenticate();
        try {
            $mailsIds = $this->mailBox->searchMailbox($this->config['imap_query']);
        } catch (\PhpImap\Exceptions\ConnectionException $ex) {
            throw new \Exception('IMAP connection failed: ' . implode(',', $ex->getErrors('all')));
        }

        if (!$mailsIds) {
            echo 'No emails found.' . "\n";

            return [];
        }
        $data = [];
        foreach ($mailsIds as $m) {
            $mail = $this->mailBox->getMail($m, false);
            $data[$mail->messageId] = $mail;
        }

        return $data;
    }

    public function titles(mixed $data): array
    {
        return array_values(array_map(static fn (object $mail): string => (string)($mail->subject ?? ''), $data));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function mapData(mixed $data): array
    {
        $preparedData = [];
        $converter = new HtmlConverter(['strip_tags' => true]);
        foreach ($data as $i => $email) {
            if ($email->textHtml) {
                $message = $email->textHtml;
            } else {
                $message = $email->textPlain;
            }
            $entry = [];
            $entry['bf_titre'] = $email->subject;
            $entry['bf_auteurice'] = (string)($email->fromName ?? $email->fromAddress);
            $entry['bf_auteurice_email'] = (string)$email->fromAddress;
            $entry['bf_description'] = $converter->convert($message);
            $entry['message_id'] = trim($i, '<>');
            $receivedAt = date_create((string)$email->date) ?: new \DateTime();
            $entry['created_at'] = $entry['bf_date'] = date_format($receivedAt, 'Y-m-d H:i:s');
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
        foreach ($data as $entry) {
            $res = StringUtilService::searchNested($existingEntries, 'message_id', $entry['message_id']);
            if (!$res) {
                $this->entryManager->create($this->config['formId'], $entry, false, $entry['message_id']);
                echo 'L\'email "' . ($entry['bf_titre'] ?? $entry['message_id']) . '" a été créé.' . "\n";
            } else {
                echo 'L\'email "' . ($entry['bf_titre'] ?? $entry['message_id']) . '" existe déja.' . "\n";
            }
        }
    }

    public function syncFormModel(): void
    {
        $this->createFormIfMissing('Imports de mails depuis imap', self::FORM_TEMPLATE);
    }
}
