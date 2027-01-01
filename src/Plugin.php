<?php

declare(strict_types=1);

namespace Orchestra\Projects;

use LogicException;
use Orchestra\Core\Authorization\CapabilityRegistry;
use Orchestra\Core\Authorization\Roles;
use Orchestra\Core\Dependencies;
use Orchestra\Core\Plugin as CorePlugin;
use Orchestra\Core\Ui\Menu;
use Orchestra\Core\Ui\MenuItem;
use Orchestra\Email\Plugin as EmailPlugin;
use Orchestra\Library\Plugin as LibraryPlugin;
use Orchestra\Members\MembersService;
use Orchestra\Members\Plugin as MembersPlugin;
use Orchestra\Members\Profile\Profile;
use Orchestra\Projects\Admin\EmailLinks;
use Orchestra\Projects\Admin\Names;
use Orchestra\Projects\Admin\ProjectActions;
use Orchestra\Projects\Admin\ProjectEditor;
use Orchestra\Projects\Admin\ProjectsPage;
use Orchestra\Projects\Assignment\AssignmentChangeService;
use Orchestra\Projects\Assignment\AssignmentRepository;
use Orchestra\Projects\Assignment\AssignmentService;
use Orchestra\Projects\Assignment\InformedRepository;
use Orchestra\Projects\Database\Schema;
use Orchestra\Projects\Email\ChangedPartsEmail;
use Orchestra\Projects\Email\CompletionReminder;
use Orchestra\Projects\Email\DeadlineReminder;
use Orchestra\Projects\Email\PaymentReminder;
use Orchestra\Projects\Email\ProjectEmailGroups;
use Orchestra\Projects\Email\StatusEmails;
use Orchestra\Projects\Export\AssignmentsPdf;
use Orchestra\Projects\Export\AssignmentsPdfController;
use Orchestra\Projects\Export\ParticipantsExport;
use Orchestra\Projects\Export\ParticipantsExportController;
use Orchestra\Projects\Fee\FeeRepository;
use Orchestra\Projects\Fee\FeeService;
use Orchestra\Projects\Field\AnswerRepository;
use Orchestra\Projects\Field\ProjectAnswers;
use Orchestra\Projects\Field\ProjectFields;
use Orchestra\Projects\Frontend\AnswersController;
use Orchestra\Projects\Frontend\FeeController;
use Orchestra\Projects\Frontend\ResponseController;
use Orchestra\Projects\Participation\InactivityHints;
use Orchestra\Projects\Participation\NewMembers;
use Orchestra\Projects\Participation\ParticipationRepository;
use Orchestra\Projects\Participation\ParticipationService;
use Orchestra\Projects\Privacy\PersonalData;
use Orchestra\Projects\Program\ArchiveHints;
use Orchestra\Projects\Program\ProgramRepository;
use Orchestra\Projects\Program\ProgramService;
use Orchestra\Projects\Project\ProjectCleanup;
use Orchestra\Projects\Project\ProjectDeletion;
use Orchestra\Projects\Project\ProjectFormHandler;
use Orchestra\Projects\Project\ProjectPostType;
use Orchestra\Projects\Project\ProjectRepository;
use Orchestra\Projects\Project\ProjectStatusService;
use Orchestra\Projects\Project\StaffRepository;
use Orchestra\Projects\Ui\AssignmentsView;
use Orchestra\Projects\Ui\BankDetailsController;
use Orchestra\Projects\Ui\BankDetailsView;
use Orchestra\Projects\Ui\MemberProjectView;
use Orchestra\Projects\Ui\ParticipationView;
use Orchestra\Projects\Ui\PartChangesView;
use Orchestra\Projects\Ui\ProgramView;
use Orchestra\Projects\Ui\ProjectFieldsController;
use Orchestra\Projects\Ui\ProjectFieldsView;
use Orchestra\Projects\Ui\ProjectFormView;
use Orchestra\Projects\Ui\ProjectListView;
use Orchestra\Projects\Ui\ProjectsShortcode;
use Orchestra\Projects\Ui\ProjectView;
use wpdb;
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

final class Plugin
{
    /** The version in the plugin header, checked by orchestra-core's {@see Dependencies}. */
    public const VERSION = '0.58.0';

    /** Plugins and minimum versions without which this plugin stays switched off. */
    public const REQUIRES = [
        CorePlugin::class => '0.24.0',
        LibraryPlugin::class => '0.17.0',
        MembersPlugin::class => '0.28.0',
    ];

    /** Optional plugins and the minimum versions their integration needs. */
    public const SUPPORTS = [EmailPlugin::class => '0.14.0'];

    /**
     * Update metadata, attached to every GitHub release by build-plugin.sh. This download link
     * always points to the latest release and, unlike the GitHub API, has no rate limit for
     * requests without a token.
     */
    private const UPDATE_METADATA_URL =
        'https://github.com/TheRacoonOfDeath/orchestra-projects/releases/latest/download/update.json';

    private static ?self $instance = null;

    private readonly wpdb $wpdb;
    private readonly Schema $schema;
    private readonly ProjectRepository $projectRepository;
    private readonly StaffRepository $staff;
    private readonly ProgramRepository $program;
    private readonly ParticipationRepository $participations;
    private readonly AssignmentRepository $assignments;
    private readonly InformedRepository $informed;
    private readonly AnswerRepository $answers;
    private readonly ProjectFields $fields;
    private readonly ProjectsService $projects;
    private ?PartChangesView $partChangesView = null;

    private function __construct(private readonly string $pluginFile, wpdb $wpdb)
    {
        $this->wpdb = $wpdb;
        $this->schema = new Schema($wpdb);
        $this->projectRepository = new ProjectRepository();
        $this->staff = new StaffRepository($wpdb, $this->schema);
        $this->program = new ProgramRepository($wpdb, $this->schema);
        $this->participations = new ParticipationRepository($wpdb, $this->schema);
        $this->assignments = new AssignmentRepository($wpdb, $this->schema);
        $this->informed = new InformedRepository($wpdb, $this->schema);
        $this->answers = new AnswerRepository($wpdb, $this->schema);
        $this->fields = new ProjectFields();
        $this->projects = new ProjectsService(
            $this->projectRepository,
            $this->program,
            $this->participations,
            $this->assignments,
            fn (): AssignmentService => new AssignmentService(
                $this->assignments,
                $this->participations,
                $this->program,
                $this->projectRepository,
                LibraryPlugin::instance()->library()
            ),
            fn (): ?PartChangesView => $this->partChangesView,
            new NewMembers($this->participations, $this->projectRepository)
        );
    }

    public static function boot(string $pluginFile): self
    {
        if (self::$instance === null) {
            $wpdb = $GLOBALS['wpdb'] ?? null;
            if (!$wpdb instanceof wpdb) {
                throw new LogicException('orchestra-projects requires a WordPress database connection.');
            }

            self::$instance = new self($pluginFile, $wpdb);
            self::$instance->register();
        }

        return self::$instance;
    }

    /**
     * The running plugin. Other plugins use it to access {@see ProjectsService}.
     */
    public static function instance(): self
    {
        return self::$instance ?? throw new LogicException('orchestra-projects is not loaded.');
    }

    public function projects(): ProjectsService
    {
        return $this->projects;
    }

    private function register(): void
    {
        $this->registerUpdateChecker();
        \add_action('init', [$this, 'loadTextDomain'], 0);
        \add_action('plugins_loaded', [$this, 'registerFeatures']);
        \register_deactivation_hook($this->pluginFile, [self::class, 'deactivate']);
    }

    /**
     * Stops the WP-Cron events of the reminders; they are scheduled again on activation.
     *
     * @internal Deactivation hook.
     */
    public static function deactivate(): void
    {
        \wp_clear_scheduled_hook(DeadlineReminder::CRON_HOOK);
        \wp_clear_scheduled_hook(PaymentReminder::CRON_HOOK);
        \wp_clear_scheduled_hook(CompletionReminder::CRON_HOOK);
    }

    /**
     * The language is chosen in orchestra-core (`Orchestra\Core\Ui\Language`).
     *
     * @internal Hooked to `init`, before anything is translated.
     */
    public function loadTextDomain(): void
    {
        $directory = \dirname(\plugin_basename($this->pluginFile)) . '/languages';
        \load_plugin_textdomain('orchestra-projects', false, $directory);
    }

    /**
     * @internal Hooked to `plugins_loaded`, when the other Orchestra plugins are loaded if active.
     */
    public function registerFeatures(): void
    {
        if (!\class_exists(Dependencies::class)) { // orchestra-core older than 0.24
            \add_action('admin_notices', [$this, 'renderMissingDependencyNotice']);
            return;
        }
        if (!Dependencies::check(self::class, [ProjectsShortcode::TAG])) {
            return;
        }

        $library = LibraryPlugin::instance()->library();
        $members = MembersPlugin::instance()->members();
        Ui\Assets::register($this->pluginFile);
        $previousSchema = $this->schema->migrateIfOutdated();

        $participation = new ParticipationService(
            $this->participations,
            $this->assignments,
            $this->projectRepository,
            $members,
            $this->staff
        );
        if ($previousSchema !== null && $previousSchema > 0 && $previousSchema < 9) {
            // Conductors play since schema version 9: they are asked in the projects open right now.
            foreach ($members->activeMemberIds([Roles::CONDUCTOR]) as $conductorId) {
                $participation->createForUser($conductorId);
            }
        }
        $programService = new ProgramService($this->program, $this->assignments, $library);
        $assignmentService = new AssignmentService(
            $this->assignments,
            $this->participations,
            $this->program,
            $this->projectRepository,
            $library
        );
        $statusService = new ProjectStatusService($this->projectRepository, $participation);
        $feeRepository = new FeeRepository();
        $fees = new FeeService($feeRepository, $this->participations, $members);
        $formHandler = new ProjectFormHandler(
            $this->projectRepository,
            $this->staff,
            $members,
            $this->fields,
            $fees,
            $participation
        );
        $projectAnswers = new ProjectAnswers($this->fields, $this->answers);
        $names = new Names($members);
        // The export needs the names and profile fields of orchestra-members 0.9. Plugins are
        // updated one by one, so an older version may still be running.
        $exportAvailable = \in_array('profileFields', \get_class_methods($members), true);
        // The birth date exists since orchestra-members 0.22.
        $birthDates = \property_exists(Profile::class, 'birthDate');

        // orchestra-email is optional.
        $email = Dependencies::supports(self::class, EmailPlugin::class)
            ? EmailPlugin::instance()->email()
            : null;
        if ($email !== null) {
            (new ProjectEmailGroups($this->projectRepository, $this->participations))->register();
        }
        $emailLinks = new EmailLinks($email);

        // Changed parts are remembered from Parts assigned on; informing needs orchestra-email 0.10.
        $changes = new AssignmentChangeService($this->informed, $this->assignments);
        \add_action(ProjectStatusService::ACTION_STATUS_CHANGED, [$changes, 'statusChanged'], 10, 3);
        $changedPartsEmail = $email !== null && ChangedPartsEmail::available($email)
            ? new ChangedPartsEmail($email, $library, $this->program, $this->assignments, $assignmentService)
            : null;
        $changedPartsEmail?->register();
        // Informing the members about a new status also needs orchestra-email 0.10.
        $statusEmails = $email !== null && StatusEmails::available($email)
            ? new StatusEmails($email, $this->participations)
            : null;
        $statusEmails?->register();
        // The reminder before the registration deadline as well.
        $deadlineReminder = $email === null || $statusEmails === null
            ? null
            : new DeadlineReminder($email, $this->projectRepository, $this->participations);
        $deadlineReminder?->register();
        // The reminders before and after the payment deadline of a fee as well.
        if ($email !== null && $statusEmails !== null) {
            (new PaymentReminder($email, $this->projectRepository, $this->participations, $fees))->register();
        }
        // And the monthly reminder to the organizers to complete ended projects.
        if ($email !== null && $statusEmails !== null) {
            (new CompletionReminder($email, $this->projectRepository))->register();
        }
        $partChangesView = $changedPartsEmail === null
            ? null
            : new PartChangesView($changes, $changedPartsEmail, $names, $members);
        $this->partChangesView = $partChangesView;

        \add_action(
            'orchestra_core_register_capabilities',
            fn (CapabilityRegistry $registry) => Capabilities::register(
                $registry,
                fn (int $participationId): ?int => $this->participations->find($participationId)?->userId
            )
        );
        (new ProjectPostType())->register();
        (new ProjectCleanup(
            $this->projectRepository,
            $this->staff,
            $this->program,
            $this->participations,
            $this->assignments,
            $this->informed,
            $this->wpdb,
            $this->answers
        ))->register();
        $this->registerParticipationTriggers($participation);
        (new InactivityHints($this->participations, $this->projectRepository, $members, $this->staff))->register();
        (new ArchiveHints($this->program, $this->projectRepository, $library))->register();
        (new PersonalData(
            $this->projectRepository,
            $this->participations,
            $this->assignments,
            $library,
            $this->staff,
            $this->informed,
            $this->answers,
            $this->fields,
            $feeRepository
        ))->register();

        // The views are shared by the projects page and the wp-admin screens.
        $newMembers = new NewMembers($this->participations, $this->projectRepository);
        $memberView = new MemberProjectView(
            $this->participations,
            $this->assignments,
            $this->program,
            $library,
            $assignmentService,
            $projectAnswers,
            $fees
        );
        $participationView = new ParticipationView(
            $this->participations,
            $this->assignments,
            $names,
            $members,
            $exportAvailable,
            $projectAnswers,
            $fees,
            $newMembers,
            $this->staff
        );
        $listView = new ProjectListView($this->projectRepository, $memberView, $participationView);
        $deletion = new ProjectDeletion($this->participations);
        $formView = new ProjectFormView(
            $this->staff,
            $members,
            $this->fields,
            $deletion,
            $fees,
            $deadlineReminder !== null
        );
        $fieldsView = new ProjectFieldsView($this->fields);
        $bankDetailsView = new BankDetailsView($fees);
        $projectView = new ProjectView(
            $this->staff,
            $names,
            $memberView,
            new ProgramView($this->program, $programService, $library),
            $participationView,
            new AssignmentsView(
                $this->program,
                $this->assignments,
                $assignmentService,
                $this->participations,
                $library,
                $names,
                $partChangesView,
                $newMembers
            ),
            $emailLinks,
            $fees,
            $partChangesView,
            $statusEmails
        );

        (new ResponseController($this->participations, $participation))->register();
        (new AnswersController($this->participations, $this->projectRepository, $projectAnswers))->register();
        (new ProjectFieldsController($this->fields, $this->answers))->register();
        (new FeeController($this->participations, $this->projectRepository, $fees))->register();
        (new BankDetailsController($fees))->register();
        if ($exportAvailable) {
            (new ParticipantsExportController(
                $this->projectRepository,
                new ParticipantsExport(
                    $this->participations,
                    $members,
                    $projectAnswers,
                    $birthDates,
                    $fees,
                    $this->staff
                )
            ))->register();
        }
        (new AssignmentsPdfController(
            $this->projectRepository,
            new AssignmentsPdf(
                $this->program,
                $this->assignments,
                $assignmentService,
                $library,
                $names,
                $this->participations
            )
        ))->register();
        (new ProjectActions(
            $this->projectRepository,
            $statusService,
            $programService,
            $this->participations,
            $participation,
            $assignmentService,
            $formHandler,
            $changes,
            $deletion,
            $fees,
            $changedPartsEmail,
            $statusEmails
        ))->register();
        (new ProjectsShortcode(
            $this->projectRepository,
            $listView,
            $projectView,
            $formView,
            $fieldsView,
            $bankDetailsView
        ))->register();
        \add_action(Menu::REGISTER_ACTION, [self::class, 'registerMenuItem']);

        if (\is_admin()) {
            (new ProjectEditor($this->projectRepository, $formView, $formHandler))->register();
            (new ProjectsPage(
                $this->projectRepository,
                $listView,
                $projectView,
                $fieldsView,
                $bankDetailsView
            ))->register();
        }
    }

    /**
     * @internal Hooked to `orchestra_core_register_menu_items`.
     */
    public static function registerMenuItem(Menu $menu): void
    {
        // The menu is built for the current user, so the description fits what they do with projects.
        $plans = \current_user_can(Capabilities::PROGRAM_MANAGE);
        $plays = \current_user_can(Capabilities::PARTICIPATION_RESPOND_OWN);
        $description = match (true) {
            $plans && $plays => \__(
                'Plan projects, respond to them and download your sheet music.',
                'orchestra-projects'
            ),
            $plans => \__('Plan projects: program, participation, parts and seating.', 'orchestra-projects'),
            default => \__('Respond to projects, see your parts and download your sheet music.', 'orchestra-projects'),
        };
        $menu->add(new MenuItem(
            ProjectsShortcode::TAG,
            \__('Projects', 'orchestra-projects'),
            $description,
            static fn (int $userId): bool => \user_can($userId, Capabilities::PROJECT_READ)
                || \user_can($userId, Capabilities::PROGRAM_MANAGE),
            20
        ));
    }

    /**
     * New, reactivated and promoted players are asked to respond to the open projects.
     */
    private function registerParticipationTriggers(ParticipationService $participation): void
    {
        \add_action(MembersService::ACTION_ACTIVATED, [$participation, 'createForUser']);
        \add_action('set_user_role', static fn (int $userId) => $participation->createForUser($userId));
        \add_action('add_user_role', static fn (int $userId) => $participation->createForUser($userId));
    }

    /**
     * @internal Hooked to `admin_notices`.
     */
    public function renderMissingDependencyNotice(): void
    {
        echo '<div class="notice notice-error"><p>'
            . \esc_html__(
                'Orchestra Projects requires Orchestra Core 0.24 or later to be active.',
                'orchestra-projects'
            )
            . '</p></div>';
    }

    private function registerUpdateChecker(): void
    {
        PucFactory::buildUpdateChecker(self::UPDATE_METADATA_URL, $this->pluginFile, 'orchestra-projects');
    }
}
