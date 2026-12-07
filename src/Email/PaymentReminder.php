<?php

declare(strict_types=1);

namespace Orchestra\Projects\Email;

use DateTimeImmutable;
use Orchestra\Email\Automatic\AutomaticEmail;
use Orchestra\Email\Automatic\AutomaticEmailRegistry;
use Orchestra\Email\EmailService;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Fee\FeeRepository;
use Orchestra\Projects\Fee\FeeRules;
use Orchestra\Projects\Fee\FeeService;
use Orchestra\Projects\Fee\Money;
use Orchestra\Projects\Fee\ProjectFee;
use Orchestra\Projects\Participation\ParticipationRepository;
use Orchestra\Projects\Participation\ParticipationStatus;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectRepository;
use Orchestra\Projects\Project\ProjectStatus;
use Orchestra\Projects\Ui\Dates;

/**
 * The automatic emails that remind the accepted participants whose payment the organizers have not
 * verified yet of the payment deadline of a project fee: seven days before it, and once more seven
 * days after it. WP-Cron checks the projects every hour. The user who created the project is their
 * sender, so replies go to them.
 *
 * Each is sent once per deadline, from Open for Participation on (also after the project is
 * completed), and only if the deadline was known on its day: a deadline set with less than seven
 * days left gets no reminder, and one set more than seven days in the past no overdue email.
 */
final class PaymentReminder
{
    public const ID = 'orchestra_projects_payment_reminder';
    public const OVERDUE_ID = 'orchestra_projects_payment_overdue';
    public const CRON_HOOK = 'orchestra_projects_payment_reminders';
    /** The reminder comes this many days before the deadline, the overdue email this many after it. */
    public const DAYS = 7;
    /** The deadline (Y-m-d) the reminder was sent for */
    public const META_REMINDER_SENT = 'orchestra_projects_payment_reminder_sent';
    /** The deadline (Y-m-d) the overdue email was sent for */
    public const META_OVERDUE_SENT = 'orchestra_projects_payment_overdue_sent';

    public function __construct(
        private readonly EmailService $email,
        private readonly ProjectRepository $projects,
        private readonly ParticipationRepository $participations,
        private readonly FeeService $fees,
    ) {
    }

    public function register(): void
    {
        \add_action(EmailService::REGISTER_AUTOMATIC_ACTION, [$this, 'registerEmail']);
        \add_action(self::CRON_HOOK, [$this, 'sendDue']);
        if (\wp_next_scheduled(self::CRON_HOOK) === false) {
            \wp_schedule_event(\time(), 'hourly', self::CRON_HOOK);
        }
    }

    /**
     * @internal Hooked to `orchestra_email_register_automatic`.
     */
    public function registerEmail(AutomaticEmailRegistry $registry): void
    {
        $contact = \__(
            'If you have already marked it as paid, please contact an organizer so they can check that your'
                . ' payment has arrived.',
            'orchestra-projects'
        );
        $registry->add(new AutomaticEmail(
            self::ID,
            \__('Payment deadline reminder', 'orchestra-projects'),
            \sprintf(
                /* translators: %d: number of days */
                \__(
                    'Sent automatically %d days before the payment deadline of a project fee to all participants'
                        . ' whose payment has not been verified yet.',
                    'orchestra-projects'
                ),
                self::DAYS
            ),
            Capabilities::NOTIFICATION_EDIT,
            \__('Reminder: please pay the fee for {project} by {deadline}', 'orchestra-projects'),
            \__(
                '<p>Hello {name},</p><p>please transfer the fee of {amount} for the project {project} ({dates})'
                    . ' by {deadline} and then mark it as paid on the project page: {link}</p>',
                'orchestra-projects'
            ) . '<p>' . $contact . '</p>',
            self::placeholders()
        ));
        $registry->add(new AutomaticEmail(
            self::OVERDUE_ID,
            \__('Payment deadline passed', 'orchestra-projects'),
            \sprintf(
                /* translators: %d: number of days */
                \__(
                    'Sent automatically %d days after the payment deadline of a project fee to all participants'
                        . ' whose payment has not been verified yet.',
                    'orchestra-projects'
                ),
                self::DAYS
            ),
            Capabilities::NOTIFICATION_EDIT,
            \__('Your fee for {project} is overdue', 'orchestra-projects'),
            \__(
                '<p>Hello {name},</p><p>the payment deadline of the project {project} ({dates}) was {deadline},'
                    . ' and we have not been able to confirm your payment of {amount} yet. Please transfer the fee'
                    . ' and mark it as paid on the project page: {link}</p>',
                'orchestra-projects'
            ) . '<p>' . $contact . '</p>',
            self::placeholders()
        ));
    }

    /**
     * @return array<string, string> the placeholders of both emails, with their descriptions
     */
    private static function placeholders(): array
    {
        return [
            'name' => \__('The name of the member', 'orchestra-projects'),
            'project' => \__('The name of the project', 'orchestra-projects'),
            'dates' => \__('The dates of the project', 'orchestra-projects'),
            'deadline' => \__('The payment deadline', 'orchestra-projects'),
            'amount' => \__('The fee the member owes', 'orchestra-projects'),
            'link' => \__('The link to the project, where members mark the fee as paid', 'orchestra-projects'),
        ];
    }

    /**
     * Sends the emails that are due.
     *
     * @internal Hooked to the WP-Cron event `orchestra_projects_payment_reminders`.
     */
    public function sendDue(): void
    {
        $today = Dates::today();
        $statuses = \array_values(\array_filter(
            ProjectStatus::cases(),
            static fn (ProjectStatus $status): bool => FeeRules::paymentsOpen($status)
        ));
        foreach ($this->projects->all($statuses) as $project) {
            $fee = $this->fees->fee($project);
            $deadline = $fee?->deadline;
            if ($fee === null || $deadline === null) {
                continue;
            }
            $setOn = ProjectRepository::meta($project->id, FeeRepository::META_DEADLINE_SET_ON);
            $sentKeys = [self::ID => self::META_REMINDER_SENT, self::OVERDUE_ID => self::META_OVERDUE_SENT];
            foreach ($sentKeys as $id => $key) {
                $sentFor = ProjectRepository::meta($project->id, $key);
                if (self::due($id, $project->status, $deadline, $setOn, $sentFor, $today)) {
                    // Remembered first, so that a failure never sends it twice.
                    \update_post_meta($project->id, $key, $deadline);
                    $this->send($project, $fee, $id);
                }
            }
        }
    }

    /**
     * Whether an email is due today: payments are open in the project, today is in its window (the
     * reminder: from seven days before the deadline up to the deadline; the overdue email: from seven
     * days after it for seven days, so a late WP-Cron still sends it), it was not sent for this
     * deadline, and the deadline was set by its first day.
     *
     * @param string $id {@see self::ID} or {@see self::OVERDUE_ID}
     * @param ?string $setOn the day the deadline was set (Y-m-d); null for deadlines set before it was stored
     * @param ?string $sentFor the deadline the email was sent for
     * @param string $today Y-m-d in the site's time zone
     */
    public static function due(
        string $id,
        ProjectStatus $status,
        string $deadline,
        ?string $setOn,
        ?string $sentFor,
        string $today,
    ): bool {
        if (!FeeRules::paymentsOpen($status) || $sentFor === $deadline) {
            return false;
        }
        $overdue = $id === self::OVERDUE_ID;
        $first = self::shift($deadline, $overdue ? self::DAYS : -self::DAYS);
        $last = $overdue ? self::shift($deadline, 2 * self::DAYS - 1) : $deadline;

        return $first !== null
            && $last !== null
            && $today >= $first
            && $today <= $last
            && ($setOn === null || $setOn <= $first);
    }

    /**
     * The day (Y-m-d) a number of days after (or before) a date, or null if it is no date.
     */
    public static function shift(string $date, int $days): ?string
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $day === false ? null : $day->modify(\sprintf('%+d days', $days))->format('Y-m-d');
    }

    /**
     * @param string $id the automatic email: {@see self::ID} or {@see self::OVERDUE_ID}
     * @return int the number of members emailed
     */
    public function send(Project $project, ProjectFee $fee, string $id = self::ID): int
    {
        $link = StatusEmails::link($project);
        $values = [];
        foreach ($this->participations->forProject($project->id, ParticipationStatus::Accepted) as $participation) {
            if ($participation->paymentVerifiedAt !== null) {
                continue;
            }
            $user = $participation->userId === null ? false : \get_userdata($participation->userId);
            if (!$user instanceof \WP_User) {
                continue;
            }
            $due = $this->fees->due($fee, $participation);
            $values[$user->ID] = [
                'name' => \esc_html($user->display_name),
                'project' => \esc_html($project->title),
                'dates' => \esc_html(Dates::range($project)),
                'deadline' => \esc_html(Dates::format($fee->deadline)),
                // The summary with both amounts when the member chooses.
                'amount' => \esc_html($due === null ? $fee->summary() : Money::format($fee->amountOf($due))),
                'link' => '<a href="' . \esc_url($link) . '">' . \esc_html($link) . '</a>',
            ];
        }

        // The author of the project; 0 (no reply address) once that account is deleted.
        $author = \get_post_field('post_author', $project->id);

        return $values === [] ? 0 : $this->email->sendAutomatic(
            $id,
            \is_numeric($author) ? (int) $author : 0,
            /* translators: %s: project name */
            \sprintf(\__('Payment deadline: %s', 'orchestra-projects'), $project->title),
            $values
        );
    }
}
