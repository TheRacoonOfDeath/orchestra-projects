<?php

declare(strict_types=1);

namespace Orchestra\Projects\Email;

use Orchestra\Core\Authorization\Roles;
use Orchestra\Email\Automatic\AutomaticEmail;
use Orchestra\Email\Automatic\AutomaticEmailRegistry;
use Orchestra\Email\EmailService;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectRepository;
use Orchestra\Projects\Ui\Dates;

/**
 * The automatic email that reminds the organizers at the start of every month of the projects that
 * have ended but are not completed yet, with a link to each. Nothing is sent when there are none.
 * WP-Cron checks once a day; a late WP-Cron still sends it later in the month, never twice a month.
 *
 * The first check after the plugin was installed or updated only remembers the month (unless it is the
 * first of the month), so that an update in the middle of a month does not send it at once.
 */
final class CompletionReminder
{
    public const ID = 'orchestra_projects_completion_reminder';
    public const CRON_HOOK = 'orchestra_projects_completion_reminders';
    /** The month (Y-m) the reminder was last sent for. */
    public const OPTION_SENT = 'orchestra_projects_completion_reminder_sent';

    public function __construct(
        private readonly EmailService $email,
        private readonly ProjectRepository $projects,
    ) {
    }

    public function register(): void
    {
        \add_action(EmailService::REGISTER_AUTOMATIC_ACTION, [$this, 'registerEmail']);
        \add_action(self::CRON_HOOK, [$this, 'sendDue']);
        if (\wp_next_scheduled(self::CRON_HOOK) === false) {
            \wp_schedule_event(\time(), 'daily', self::CRON_HOOK);
        }
    }

    /**
     * @internal Hooked to `orchestra_email_register_automatic`.
     */
    public function registerEmail(AutomaticEmailRegistry $registry): void
    {
        $registry->add(new AutomaticEmail(
            self::ID,
            \__('Reminder to complete ended projects', 'orchestra-projects'),
            \__(
                'Sent automatically at the start of every month to all organizers if projects have ended but'
                    . ' are not completed yet.',
                'orchestra-projects'
            ),
            Capabilities::NOTIFICATION_EDIT,
            \__('Ended projects to complete', 'orchestra-projects'),
            \__(
                '<p>Hello {name},</p><p>these projects have ended but are not completed yet. Please complete'
                    . ' them, so that they move to the completed projects:</p>{projects}',
                'orchestra-projects'
            ),
            [
                'name' => \__('The name of the organizer', 'orchestra-projects'),
                'projects' => \__('The list of ended projects, each with its dates and a link', 'orchestra-projects'),
            ]
        ));
    }

    /**
     * Sends the reminder if it is due.
     *
     * @internal Hooked to the WP-Cron event `orchestra_projects_completion_reminders`.
     */
    public function sendDue(): void
    {
        $today = Dates::today();
        $sent = \get_option(self::OPTION_SENT, null);
        $sentMonth = \is_string($sent) && $sent !== '' ? $sent : null;
        if (!self::due($sentMonth, $today)) {
            if ($sentMonth === null) {
                \update_option(self::OPTION_SENT, self::month($today), false);
            }
            return;
        }

        // Remembered first, so that a failure never sends it twice.
        \update_option(self::OPTION_SENT, self::month($today), false);
        $projects = self::toComplete($this->projects->all(), $today);
        if ($projects !== []) {
            $this->send($projects);
        }
    }

    /**
     * Whether the reminder is due today: it was not sent this month yet. Before it was ever sent (the
     * first check after the update), only on the first of the month.
     *
     * @param ?string $sentMonth the month (Y-m) it was last sent for, or null if never
     * @param string $today Y-m-d in the site's time zone
     */
    public static function due(?string $sentMonth, string $today): bool
    {
        if ($sentMonth === null) {
            return \substr($today, 8, 2) === '01';
        }

        return $sentMonth !== self::month($today);
    }

    /**
     * The projects to complete: ended, but still running (no drafts), the longest ended first.
     *
     * @param list<Project> $projects
     * @param string $today Y-m-d in the site's time zone
     * @return list<Project>
     */
    public static function toComplete(array $projects, string $today): array
    {
        $ended = \array_values(\array_filter(
            $projects,
            static fn (Project $project): bool => $project->waitsForCompletion($today)
        ));
        \usort($ended, static fn (Project $a, Project $b): int => [$a->lastDay() ?? '', $a->id]
            <=> [$b->lastDay() ?? '', $b->id]);

        return $ended;
    }

    /**
     * @param list<Project> $projects
     * @return int the number of organizers emailed
     */
    public function send(array $projects): int
    {
        $list = '<ul>';
        foreach ($projects as $project) {
            $list .= '<li><a href="' . \esc_url(StatusEmails::link($project)) . '">' . \esc_html($project->title)
                . '</a> (' . \esc_html(Dates::range($project)) . ')</li>';
        }
        $list .= '</ul>';

        // Chosen like the group "All organizers" of orchestra-members; orchestra-email leaves out
        // inactive organizers and those who turned automatic emails off.
        $values = [];
        foreach (\get_users(['role' => Roles::ORGANIZER]) as $user) {
            $values[$user->ID] = ['name' => \esc_html($user->display_name), 'projects' => $list];
        }

        return $values === [] ? 0 : $this->email->sendAutomatic(
            self::ID,
            0,
            \__('Ended projects to complete', 'orchestra-projects'),
            $values
        );
    }

    private static function month(string $today): string
    {
        return \substr($today, 0, 7);
    }
}
