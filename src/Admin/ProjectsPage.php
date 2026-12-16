<?php

declare(strict_types=1);

namespace Orchestra\Projects\Admin;

use Orchestra\Core\Ui\Html;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Project\ProjectPostType;
use Orchestra\Projects\Project\ProjectRepository;
use Orchestra\Projects\Ui\BankDetailsView;
use Orchestra\Projects\Ui\ProjectFieldsView;
use Orchestra\Projects\Ui\ProjectListView;
use Orchestra\Projects\Ui\ProjectUrls;
use Orchestra\Projects\Ui\ProjectView;

/**
 * The "Projects" screen in wp-admin, showing the same views as `[orchestra_projects]`.
 * Projects are created and edited with the WordPress editor here.
 */
final class ProjectsPage
{
    public const SLUG = 'orchestra-projects';
    public const FIELDS_SLUG = 'orchestra-project-fields';
    public const BANK_DETAILS_SLUG = 'orchestra-project-bank-details';

    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly ProjectListView $listView,
        private readonly ProjectView $projectView,
        private readonly ProjectFieldsView $fieldsView,
        private readonly BankDetailsView $bankDetailsView,
    ) {
    }

    public function register(): void
    {
        \add_action('admin_menu', [$this, 'addMenu']);
    }

    public static function url(?int $projectId = null, string $tab = ProjectView::OVERVIEW): string
    {
        $args = ['page' => self::SLUG];
        if ($projectId !== null) {
            $args['project'] = $projectId;
            $args['tab'] = $tab;
        }

        return \add_query_arg($args, \admin_url('admin.php'));
    }

    public static function urls(): ProjectUrls
    {
        return new ProjectUrls(
            static fn (): string => self::url(),
            static fn (int $projectId, string $tab): string => self::url($projectId, $tab),
            static fn (?int $projectId): string => $projectId === null
                ? \admin_url('post-new.php?post_type=' . ProjectPostType::NAME)
                : (string) \get_edit_post_link($projectId, 'url'),
            static fn (): string => \add_query_arg('page', self::FIELDS_SLUG, \admin_url('admin.php')),
            static fn (): string => \add_query_arg('page', self::BANK_DETAILS_SLUG, \admin_url('admin.php'))
        );
    }

    /**
     * @internal Hooked to `admin_menu`.
     */
    public function addMenu(): void
    {
        $hookSuffix = \add_menu_page(
            \__('Projects', 'orchestra-projects'),
            \__('Projects', 'orchestra-projects'),
            Capabilities::PROGRAM_MANAGE,
            self::SLUG,
            [$this, 'render'],
            'dashicons-calendar-alt',
            72
        );
        \add_action('load-' . $hookSuffix, [$this, 'authorize']);

        // The first submenu entry replaces the top-level one, so it is added explicitly. "Add Project"
        // also gives the project editor its place in the menu, without which WordPress denies it.
        \add_submenu_page(
            self::SLUG,
            \__('Projects', 'orchestra-projects'),
            \__('All Projects', 'orchestra-projects'),
            Capabilities::PROGRAM_MANAGE,
            self::SLUG
        );
        \add_submenu_page(
            self::SLUG,
            \__('Add Project', 'orchestra-projects'),
            \__('Add Project', 'orchestra-projects'),
            Capabilities::PROJECT_MANAGE,
            'post-new.php?post_type=' . ProjectPostType::NAME
        );
        \add_submenu_page(
            self::SLUG,
            \__('Project Fields', 'orchestra-projects'),
            \__('Project Fields', 'orchestra-projects'),
            Capabilities::FIELDS_MANAGE,
            self::FIELDS_SLUG,
            [$this, 'renderFields']
        );
        \add_submenu_page(
            self::SLUG,
            \__('Bank Details', 'orchestra-projects'),
            \__('Bank Details', 'orchestra-projects'),
            Capabilities::PROJECT_MANAGE,
            self::BANK_DETAILS_SLUG,
            [$this, 'renderBankDetails']
        );
    }

    /**
     * @internal Submenu page callback.
     */
    public function renderBankDetails(): void
    {
        echo Html::adminPage(\__('Bank Details', 'orchestra-projects'), $this->bankDetailsView->form()); // escaped
    }

    /**
     * @internal Submenu page callback.
     */
    public function renderFields(): void
    {
        echo Html::adminPage(\__('Project Fields', 'orchestra-projects'), $this->fieldsView->form()); // escaped
    }

    /**
     * Rejects unknown projects and tabs before any output is sent.
     *
     * @internal Hooked to `load-{page}`.
     */
    public function authorize(): void
    {
        $projectId = self::requestedProjectId();
        if ($projectId === 0) {
            return;
        }
        $project = $this->projects->find($projectId);
        if ($project === null) {
            \wp_die(\esc_html__('The project does not exist.', 'orchestra-projects'), 404);
        }
        if (!\array_key_exists(self::requestedTab(), $this->projectView->tabs($project))) {
            \wp_die(\esc_html__('You are not allowed to view this page.', 'orchestra-projects'), 403);
        }
    }

    /**
     * @internal Menu page callback.
     */
    public function render(): void
    {
        $project = $this->projects->find(self::requestedProjectId());
        if ($project === null) {
            $list = $this->listView->render(self::urls());
            echo Html::adminPage(\__('Projects', 'orchestra-projects'), $list); // escaped by the view
            return;
        }

        echo Html::adminPage(
            $project->title,
            $this->projectView->render($project, self::requestedTab(), self::urls(), false)
        ); // escaped by the views
    }

    private static function requestedProjectId(): int
    {
        return \absint(\is_string($_GET['project'] ?? null) ? $_GET['project'] : 0);
    }

    private static function requestedTab(): string
    {
        return \is_string($_GET['tab'] ?? null) ? \sanitize_key($_GET['tab']) : ProjectView::OVERVIEW;
    }
}
