<?php

namespace YesWiki\Import\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Routing\Attribute\Route;
use YesWiki\Content\Service\FormManager;
use YesWiki\Core\DashboardShell;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Service\AclService;
use YesWiki\Import\Message\SyncDataSource;
use YesWiki\Import\Service\DataSources;
use YesWiki\Import\Service\ImporterManager;
use YesWiki\Import\Service\SourcesOverview;
use YesWiki\Kernel\Queue\QueueWording;
use YesWiki\Kernel\Service\Flash;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\Queue\QueueRequestTrigger;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;

/** `/dashboard/sources` -- where the wiki's imported contents come from, and where an admin adds a source and follows it. */
class SourcesController extends YesWikiController
{
    use DashboardShell;

    private const ADMIN_ACL = ['@admins'];

    private const CURRENT = 'dashboard/sources';

    /** The minutes between two syncs an admin can pick. */
    private const FREQUENCIES = [30, 60, 1440, 10080];

    #[Route('/dashboard/sources', options: ['acl' => ['public']])]
    public function index(): Response
    {
        $isAdmin = $this->getService(AclService::class)->isAdmin();
        $overview = $this->getService(SourcesOverview::class);

        return $this->page('@core/sources/index.twig', [
            'cards' => $isAdmin ? $overview->cards() : [],
            'origins' => $overview->origins($isAdmin),
            'importers' => $this->importers(),
        ]);
    }

    /** The administration's former imports screen, kept so its links still lead somewhere. */
    #[Route('/admin/imports', options: ['acl' => self::ADMIN_ACL])]
    public function imports(): Response
    {
        return $this->toIndex();
    }

    /** What an address offers, or the settings of a new source once its importer is known. */
    #[Route('/admin/sources/new', methods: ['GET', 'POST'], options: ['acl' => self::ADMIN_ACL])]
    public function add(): Response
    {
        $query = $this->getRequest()->query;
        $importer = $query->getString('importer');
        if ($importer !== '') {
            return $this->edited(null, ['importer' => $importer] + array_filter([
                'url' => $query->getString('url'),
                'name' => $query->getString('name'),
            ]) + ['syncOnMaintenance' => true, 'syncIntervalInMin' => 1440]);
        }

        $address = trim($query->getString('address'));
        if ($address !== '' && !preg_match('~^https?://~i', $address)) {
            $address = 'https://' . $address;
        }

        return $this->page('@core/sources/found.twig', [
            'address' => $address,
            'found' => $address === '' ? [] : $this->getService(ImporterManager::class)->recognise($address),
            'importers' => $this->importers(),
        ]);
    }

    #[Route('/admin/sources/{id}/edit', methods: ['GET', 'POST'], options: ['acl' => self::ADMIN_ACL])]
    public function edit(string $id): Response
    {
        return $this->edited($id, $this->stored($id));
    }

    /** The first items the settings being typed would bring. */
    #[Route('/admin/sources/preview', methods: ['POST'], options: ['acl' => self::ADMIN_ACL])]
    public function preview(): Response
    {
        try {
            $preview = $this->getService(ImporterManager::class)->preview($this->posted());
        } catch (\Throwable $failed) {
            $preview = ['error' => $failed->getMessage()];
        }

        return new Response($this->render('@core/sources/_preview.twig', $preview));
    }

    /** Which field of the chosen form each imported field fills. */
    #[Route('/admin/sources/mapping', methods: ['POST'], options: ['acl' => self::ADMIN_ACL])]
    public function mapping(): Response
    {
        $options = $this->posted();
        $form = $this->getService(FormManager::class)->getOne((string)($options['formId'] ?? ''));
        ob_start();
        $mapping = $form === null || $options === [] ? null : $this->getService(ImporterManager::class)->getFieldMapping($options['importer'], $options, $form);
        ob_end_clean();

        return new Response($this->render('@core/sources/_mapping.twig', [
            'asked' => $form !== null,
            'mapping' => $mapping,
            'chosen' => $options['fieldsMapping'] ?? [],
        ]));
    }

    #[Route('/admin/sources/sync', methods: ['POST'], options: ['acl' => self::ADMIN_ACL])]
    public function syncAll(): Response
    {
        foreach (array_keys($this->getService(DataSources::class)->all()) as $id) {
            $this->queue((string)$id);
        }

        return $this->toIndex();
    }

    #[Route('/admin/sources/{id}/sync', methods: ['POST'], options: ['acl' => self::ADMIN_ACL])]
    public function sync(string $id): Response
    {
        $this->stored($id);
        $this->queue($id);

        return $this->card($id);
    }

    #[Route('/admin/sources/{id}/card', methods: ['GET'], options: ['acl' => self::ADMIN_ACL])]
    public function card(string $id): Response
    {
        return new Response($this->render('@core/sources/_card.twig', [
            'id' => $id,
            'source' => $this->getService(SourcesOverview::class)->cards()[$id] ?? throw new NotFoundHttpException(),
        ]));
    }

    #[Route('/admin/sources/{id}/delete', methods: ['POST'], options: ['acl' => self::ADMIN_ACL])]
    public function delete(string $id): Response
    {
        $this->getService(DataSources::class)->delete($id);
        Flash::success(_t('IMPORTER_SOURCE_DELETED'));

        return $this->toIndex();
    }

    /**
     * The settings of a source: saved and synced when they were sent, else shown.
     *
     * @param array<string, mixed> $options
     */
    private function edited(?string $id, array $options): Response
    {
        $manager = $this->getService(ImporterManager::class);
        $importer = (string)$options['importer'];
        $className = $manager->getAvailableImporters()[$importer] ?? throw new NotFoundHttpException();
        $problem = null;
        if ($this->getRequest()->isMethod('POST')) {
            $options = $this->posted($id, $importer);
            $problem = $manager->problemWith($options);
            if ($problem === null) {
                $this->queue($this->getService(DataSources::class)->save($id, $options));
                Flash::success(_t('IMPORTER_SOURCE_SAVED'));

                return $this->toIndex();
            }
        }

        $every = empty($options['syncOnMaintenance']) ? 0 : max(self::FREQUENCIES[0], (int)($options['syncIntervalInMin'] ?? 0));
        $frequencies = array_unique([...self::FREQUENCIES, ...array_filter([$every])]);
        sort($frequencies);
        $labels = $this->getService(FormManager::class)->getAllLabels();
        $formId = (string)($options['formId'] ?? 'new');

        return $this->page('@core/sources/edit.twig', [
            'id' => $id,
            'importer' => $importer,
            'name' => $options['name'] ?? '',
            'problem' => $problem,
            'fields' => $this->fields($className::getAdminFields(), $className::denormalizeAdminOptions($options)),
            'every' => $every,
            'frequencies' => array_combine($frequencies, array_map(static fn (int $minutes): string => QueueWording::duration($minutes * 60), $frequencies)),
            'forms' => $className::needsBazarForm() ? $labels + ($formId === 'new' ? [] : [$formId => $options['name'] ?? $formId]) : null,
            'formId' => $formId,
            'mapping' => $options['fieldsMapping'] ?? [],
        ]);
    }

    /**
     * The importer's settings ready to be drawn, a password told apart by whether one is stored and never by its value.
     *
     * @param array<string, array<string, mixed>> $declared
     * @param array<string, mixed>                $options
     *
     * @return array<string, array<string, mixed>>
     */
    private function fields(array $declared, array $options): array
    {
        $fields = [];
        foreach ($declared as $key => $field) {
            $value = str_starts_with($key, 'auth_') ? $options['auth'][substr($key, 5)] ?? '' : $options[$key] ?? '';
            $isSecret = $field['type'] === 'password';
            $fields[$key] = $field + ['label' => 'IMPORTER_FIELD_' . strtoupper($key), 'help' => null, 'options' => [], 'visible' => !empty($field['required'])];
            $fields[$key]['value'] = $isSecret ? '' : $value;
            $fields[$key]['kept'] = $isSecret && $value !== '';
        }

        return $fields;
    }

    /**
     * The options of the source being typed.
     *
     * @return array<string, mixed>
     */
    private function posted(?string $id = null, ?string $importer = null): array
    {
        $input = $this->getRequest()->request->all();
        $stored = $this->getService(DataSources::class)->all()[$id ?? (string)($input['id'] ?? '')] ?? [];

        return $this->getService(ImporterManager::class)->optionsFromInput($importer ?? (string)($input['importer'] ?? ''), $input, $stored);
    }

    /** @return array<string, mixed> */
    private function stored(string $id): array
    {
        return $this->getService(DataSources::class)->all()[$id] ?? throw new NotFoundHttpException();
    }

    /** Queues a sync, run at the end of this request where nothing else would take it soon. */
    private function queue(string $id): void
    {
        $sent = $this->getService(MessageBusInterface::class)->dispatch(new SyncDataSource($id))->last(TransportMessageIdStamp::class);
        $trigger = $this->getService(QueueRequestTrigger::class);
        if ($sent !== null && $trigger->runsItself()) {
            $trigger->pin((int)$sent->getId());
        }
    }

    /** @return list<string> */
    private function importers(): array
    {
        return array_keys($this->getService(ImporterManager::class)->getAvailableImporters());
    }

    private function toIndex(): Response
    {
        return new RedirectResponse($this->getService(UrlFormatter::class)->href('', self::CURRENT, null, false));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function page(string $template, array $data): Response
    {
        $this->getService(PageContext::class)->setTag(self::CURRENT);
        $templateEngine = $this->getService(TemplateEngine::class);

        return new Response($templateEngine->renderPage(
            $templateEngine->render($template, $this->dashboardShell(self::CURRENT, $data))
        ));
    }
}
