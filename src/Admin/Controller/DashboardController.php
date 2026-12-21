<?php

namespace YesWiki\Admin\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use YesWiki\Admin\Service\DashboardData;
use YesWiki\Admin\Service\ToDo;
use YesWiki\Content\Action\BazarAction;
use YesWiki\Content\Service\FormOverview;
use YesWiki\Content\Service\FormPropertiesService;
use YesWiki\Content\Service\PageTemplates;
use YesWiki\Core\DashboardShell;
use YesWiki\Core\YesWikiController;
use YesWiki\Identity\Service\AclService;
use YesWiki\Identity\Service\AuthenticationService;
use YesWiki\Kernel\Service\PageContext;
use YesWiki\Kernel\Service\UrlFormatter;
use YesWiki\Render\Service\TemplateEngine;

/** `/dashboard` -- what needs doing and what changed, and the public screens beside it. */
class DashboardController extends YesWikiController
{
    use DashboardShell;

    private const HOME_ROWS = 8;

    private const ACTIVITY_ROWS = 20;

    /** The dashboard of whoever has an account; a visitor gets the activity, and an old form link the forms screen. */
    #[Route('/dashboard', options: ['acl' => ['public']])]
    public function index(): Response
    {
        $query = $this->getRequest()->query;
        if ($query->has(BazarAction::URL_VIEW_PARAM) || $query->has(BazarAction::URL_ACTION_PARAM)) {
            return new RedirectResponse($this->getService(UrlFormatter::class)->href(
                '',
                'dashboard/forms',
                array_diff_key($query->all(), ['wiki' => 1, 'dashboard' => 1]),
                false
            ));
        }

        if (empty($this->getService(AuthenticationService::class)->getLoggedUser())) {
            return new RedirectResponse($this->getService(UrlFormatter::class)->href('', 'dashboard/activity', null, false));
        }

        $data = $this->getService(DashboardData::class);
        $forms = $this->getService(FormOverview::class)->all();

        return $this->page('@core/dashboard/index.twig', 'dashboard', [
            'items' => $this->getService(ToDo::class)->items(),
            'updates_wait' => $this->getService(AclService::class)->isAdmin(),
            'can_write' => !$forms['isWikiHibernated'],
            'can_create_page' => $data->mayCreatePage(),
            'open_forms' => array_filter($forms['forms'], static fn (array $form): bool => $form['canCreateContent'] || $form['canProposeContent']),
            'figures' => $data->figures(),
            'recentPages' => $data->recentPages(self::HOME_ROWS),
            'recentComments' => $data->recentComments(self::HOME_ROWS),
            'newestAccounts' => $data->newestAccounts(self::HOME_ROWS),
        ]);
    }

    /** What needs doing, the updates included: asked by the dashboard once it is drawn. */
    #[Route('/admin/todo', methods: ['GET'], options: ['acl' => ['@admins']])]
    public function toDo(): Response
    {
        return new Response($this->render('@core/dashboard/_todo.twig', ['items' => $this->getService(ToDo::class)->items(true)]));
    }

    /** What the wiki has been up to, for anyone, as far as they may read. */
    #[Route('/dashboard/activity', options: ['acl' => ['public']])]
    public function activity(): Response
    {
        $data = $this->getService(DashboardData::class);

        return $this->page('@core/dashboard/activity.twig', 'dashboard/activity', [
            'recentPages' => $data->recentPages(self::ACTIVITY_ROWS),
            'recentComments' => $data->recentComments(self::ACTIVITY_ROWS),
            'keywords' => $data->keywords(40),
        ]);
    }

    #[Route('/dashboard/index', options: ['acl' => ['public']])]
    public function pageIndex(): Response
    {
        return $this->page('@core/dashboard/page-index.twig', 'dashboard/index', [
            'pageIndex' => $this->getService(DashboardData::class)->pageIndex(),
        ]);
    }

    #[Route('/dashboard/exports', options: ['acl' => ['public']])]
    public function exports(): Response
    {
        return $this->page('@core/dashboard/exports.twig', 'dashboard/exports', $this->getService(DashboardData::class)->exportLinks());
    }

    /** Opens the editor on a free address made from the title; the title starts the text unless page templates are offered first. */
    #[Route('/dashboard/new-page', methods: ['GET'], options: ['acl' => ['public']])]
    public function newPage(): Response
    {
        $urls = $this->getService(UrlFormatter::class);
        $title = trim((string)$this->getRequest()->query->get('title', ''));
        if ($title === '') {
            return new RedirectResponse($urls->href('', 'dashboard', null, false));
        }

        return new RedirectResponse($urls->href(
            'edit',
            $this->getService(FormPropertiesService::class)->generateTag($title),
            $this->getService(PageTemplates::class)->available() === [] ? ['body' => $title] : null,
            false
        ));
    }

    /** Every form, and the screens that create, change, import or empty one. */
    #[Route('/dashboard/forms', options: ['acl' => ['public']])]
    public function forms(): Response
    {
        $query = $this->getRequest()->query;

        return $this->page('@core/dashboard/forms.twig', 'dashboard/forms', [
            'is_list' => !$query->has(BazarAction::URL_ACTION_PARAM)
                && $query->get(BazarAction::URL_VIEW_PARAM, BazarAction::VIEW_FORMS) === BazarAction::VIEW_FORMS,
        ]);
    }

    /**
     * A dashboard template inside the wiki's page skeleton.
     *
     * @param array<string, mixed> $data
     */
    private function page(string $template, string $current, array $data = []): Response
    {
        $this->getService(PageContext::class)->setTag($current);

        $templateEngine = $this->getService(TemplateEngine::class);

        return new Response($templateEngine->renderPage(
            $templateEngine->render($template, $this->dashboardShell($current, $data))
        ));
    }
}
