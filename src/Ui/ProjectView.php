<?php

declare(strict_types=1);

namespace Orchestra\Projects\Ui;

use Orchestra\Core\Ui\Form;
use Orchestra\Core\Ui\Html;
use Orchestra\Projects\Admin\EmailLinks;
use Orchestra\Projects\Admin\Names;
use Orchestra\Projects\Admin\ProjectActions;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Email\ProjectEmailGroups;
use Orchestra\Projects\Email\StatusEmails;
use Orchestra\Projects\Fee\FeeService;
use Orchestra\Projects\Participation\ParticipationStatus;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectStatus;
use Orchestra\Projects\Project\StaffRepository;
use Orchestra\Projects\ProjectsService;

/**
 * A project with its tabs. Members see the overview and, if they play, their parts in a tab of their
 * own; conductors and organizers also the program, participation and assignments.
 */
final class ProjectView
{
    public const OVERVIEW = 'overview';
    public const PROGRAM = 'program';
    public const PARTICIPATION = 'participation';
    public const ASSIGNMENTS = 'assignments';
    public const ACCEPTED = 'accepted';
    public const PARTS = 'parts';

    public function __construct(
        private readonly StaffRepository $staff,
        private readonly Names $names,
        private readonly MemberProjectView $memberView,
        private readonly ProgramView $programView,
        private readonly ParticipationView $participationView,
        private readonly AssignmentsView $assignmentsView,
        private readonly EmailLinks $emailLinks,
        private readonly FeeService $fees,
        private readonly ?PartChangesView $changes = null,
        private readonly ?StatusEmails $statusEmails = null,
    ) {
    }

    /**
     * Added to the confirmation of leaving Parts assigned while changed parts were not communicated.
     */
    private function forgottenChanges(Project $project): string
    {
        $count = $project->status === ProjectStatus::PartsAssigned
            ? ($this->changes?->affectedCount($project) ?? 0)
            : 0;

        return $count === 0 ? '' : ' ' . \sprintf(
            /* translators: %d: number of members */
            \_n(
                '%d member has not been informed about changed parts; the changes will be forgotten.',
                '%d members have not been informed about changed parts; the changes will be forgotten.',
                $count,
                'orchestra-projects'
            ),
            $count
        );
    }

    /**
     * Whether the current user may see the project at all.
     */
    public static function canSee(Project $project): bool
    {
        return \current_user_can(Capabilities::PROGRAM_MANAGE)
            || ($project->status->visibleToMembers() && \current_user_can(Capabilities::PROJECT_READ));
    }

    /**
     * @return array<string, string> the tabs the current user may open, including those of other
     *         plugins ({@see ProjectsService::TABS_FILTER})
     */
    public function tabs(Project $project): array
    {
        $tabs = [self::OVERVIEW => \__('Overview', 'orchestra-projects')];
        // Those who play find their parts and the sheet music right after the overview.
        if ($this->memberView->hasParts($project)) {
            $tabs[self::PARTS] = \__('Your parts', 'orchestra-projects');
        }
        // Conductors and organizers arrange the program, members see it as a list.
        if (\current_user_can(Capabilities::PROGRAM_MANAGE) || \current_user_can(Capabilities::PROJECT_READ)) {
            $tabs[self::PROGRAM] = \__('Program', 'orchestra-projects');
        }
        if (\current_user_can(Capabilities::PARTICIPATION_READ_OTHERS)) {
            $tabs[self::PARTICIPATION] = \__('Participation', 'orchestra-projects');
        } elseif (\current_user_can(Capabilities::PARTICIPANTS_READ)) {
            // Conductors and organizers see who accepted on the participation tab.
            $tabs[self::ACCEPTED] = \__('Who accepted', 'orchestra-projects');
        }
        // Everyone sees who plays which part; conductors and organizers assign there.
        if (\current_user_can(Capabilities::ASSIGNMENT_READ)) {
            $tabs[self::ASSIGNMENTS] = \__('Assignments', 'orchestra-projects');
        }

        return self::mergeTabs($tabs, \apply_filters(ProjectsService::TABS_FILTER, $tabs, $project));
    }

    /**
     * The tabs in the order of the filtered list. Built-in tabs keep their labels, and those a
     * filter dropped come last, so other plugins can neither replace nor remove them.
     *
     * @internal Public for the tests.
     * @param array<string, string> $tabs the built-in tabs
     * @return array<string, string>
     */
    public static function mergeTabs(array $tabs, mixed $filtered): array
    {
        if (!\is_array($filtered)) {
            return $tabs;
        }

        $merged = [];
        foreach ($filtered as $key => $label) {
            if (!\is_string($key) || !\is_string($label)) {
                continue;
            }
            $key = \sanitize_key($key);
            if (!isset($merged[$key])) {
                $merged[$key] = $tabs[$key] ?? $label;
            }
        }

        return $merged + $tabs;
    }

    public function render(Project $project, string $tab, ProjectUrls $urls, bool $withHeading = true): string
    {
        $tabs = $this->tabs($project);
        $tab = isset($tabs[$tab]) ? $tab : self::OVERVIEW;

        $completed = $project->status === ProjectStatus::Completed;
        $html = '<p class="orchestra-back"><a href="' . \esc_url(ProjectListView::url($urls, $completed)) . '">&larr; '
            . ($completed
                ? \esc_html__('Completed projects', 'orchestra-projects')
                : \esc_html__('All projects', 'orchestra-projects'))
            . '</a></p>';
        if ($withHeading) {
            $edit = \current_user_can('edit_post', $project->id)
                ? Form::link($urls->edit($project->id), \__('Edit', 'orchestra-projects'), 'small')
                : '';
            $html .= '<div class="orchestra-toolbar"><h2>' . \esc_html($project->title) . ' '
                . Badges::project($project->status)
                . '</h2>' . $edit . '</div>';
        }
        $html .= $this->completionNotice($project);
        if (\count($tabs) > 1) {
            $html .= Html::tabs($tabs, $tab, static fn (string $key): string => $urls->project($project->id, $key));
        }

        return $html . match ($tab) {
            self::PROGRAM => \current_user_can(Capabilities::PROGRAM_MANAGE)
                ? $this->programView->manage($project, $urls)
                : $this->programView->list($project, $urls),
            self::PARTICIPATION => $this->participationView->render($project),
            self::ACCEPTED => $this->participationView->accepted($project),
            self::PARTS => '<div class="orchestra-card orchestra-stack">' . $this->memberView->parts($project)
                . '</div>',
            self::ASSIGNMENTS => $this->assignmentsView->render($project),
            self::OVERVIEW => $this->overview($project, !$withHeading),
            default => self::pluginTab($project, $tab, $urls),
        };
    }

    /**
     * Tells organizers that the project is over and offers to complete it.
     */
    private function completionNotice(Project $project): string
    {
        if (!\current_user_can(Capabilities::PROJECT_MANAGE) || !$project->waitsForCompletion(Dates::today())) {
            return '';
        }

        return '<div class="orchestra-notice orchestra-notice--warning"><p>' . \esc_html(\sprintf(
            /* translators: %s: date */
            \__('The project ended on %s. Complete it to move it to the completed projects.', 'orchestra-projects'),
            Dates::format($project->lastDay())
        )) . '</p>' . ProjectForms::button(
            $project->id,
            'complete',
            \__('Complete the project', 'orchestra-projects'),
            [],
            \__(
                'Complete the project? Its program, participation and parts can no longer be changed.',
                'orchestra-projects'
            ) . $this->forgottenChanges($project),
            'primary small'
        ) . '</div>';
    }

    /**
     * A tab of another plugin, see {@see ProjectsService::TAB_CONTENT_FILTER}. The plugin escapes
     * its output.
     */
    private static function pluginTab(Project $project, string $tab, ProjectUrls $urls): string
    {
        $tabUrl = $urls->project($project->id, $tab);
        $html = \apply_filters(ProjectsService::TAB_CONTENT_FILTER, '', $tab, $project, $tabUrl);

        return \is_string($html) ? $html : '';
    }

    /**
     * @param bool $showStatus Whether to list the status, which is otherwise shown next to the title
     */
    private function overview(Project $project, bool $showStatus): string
    {
        $facts = $showStatus ? [[\__('Status', 'orchestra-projects'), Badges::project($project->status)]] : [];
        $facts = [
            ...$facts,
            [\__('Dates', 'orchestra-projects'), \esc_html(Dates::range($project))],
            [Dates::concertsLabel($project), \esc_html(Dates::concerts($project) ?: '—')],
            ...($project->registrationDeadline === null
                ? []
                : [[
                    \__('Registration deadline', 'orchestra-projects'),
                    Dates::deadline($project, $this->memberView->awaitsResponse($project), false),
                ]]),
            [
                \__('Conductors', 'orchestra-projects'),
                \esc_html($this->names->list($this->staff->userIds($project->id, StaffRepository::CONDUCTOR))),
            ],
            [
                \__('Organizers', 'orchestra-projects'),
                \esc_html($this->names->list($this->staff->userIds($project->id, StaffRepository::ORGANIZER))),
            ],
        ];
        $fee = $this->fees->fee($project);
        if ($fee !== null) {
            $facts[] = [\__('Fee', 'orchestra-projects'), \esc_html($fee->summary())];
            if ($fee->deadline !== null) {
                $facts[] = [\__('Payment deadline', 'orchestra-projects'), \esc_html(Dates::format($fee->deadline))];
            }
        }
        if (\current_user_can(Capabilities::PARTICIPATION_READ_OTHERS)) {
            $summary = $this->participationView->summary($project);
            $facts[] = [\__('Participation', 'orchestra-projects'), \esc_html($summary)];
        }

        $html = '<div class="orchestra-card">' . Html::details($facts);
        if (\trim($project->description) !== '') {
            $html .= '<div class="orchestra-description">' . \wp_kses_post(\wpautop($project->description)) . '</div>';
        }
        $html .= '</div>';

        $own = $this->memberView->participation($project) . $this->memberView->answers($project)
            . $this->memberView->fee($project);
        if ($own !== '') {
            $html .= '<div class="orchestra-card orchestra-stack">' . $own . '</div>';
        }


        $email = $this->emailLinks->buttons($project, [
            ProjectEmailGroups::participantsGroupId($project->id, ParticipationStatus::Accepted)
                => \__('Email accepted participants', 'orchestra-projects'),
            ProjectEmailGroups::participantsGroupId($project->id, ParticipationStatus::Open)
                => \__('Email pending participants', 'orchestra-projects'),
            ProjectEmailGroups::participantsGroupId($project->id)
                => \__('Email accepted and pending', 'orchestra-projects'),
        ]);
        if ($email !== '') {
            $html .= '<section class="orchestra-stack"><h3>' . \esc_html__('Email', 'orchestra-projects') . '</h3>'
                . '<div class="orchestra-actions">' . $email . '</div></section>';
        }
        if (\current_user_can(Capabilities::PROJECT_MANAGE)) {
            $html .= $this->statusButtons($project);
        }

        return $html;
    }

    private function statusButtons(Project $project): string
    {
        $buttons = '';
        // Back on the left, forward on the right.
        foreach ([$project->status->previous(), $project->status->next()] as $index => $target) {
            if ($target === null) {
                continue;
            }
            $confirm = \sprintf(
                /* translators: %s: project status */
                \__('Change the status to "%s"?', 'orchestra-projects'),
                $target->label()
            );
            $confirm .= $this->forgottenChanges($project);
            if ($target === ProjectStatus::Open) {
                $confirm .= ' ' . \__(
                    'All active members and organizers who have not been asked yet will be asked to respond.',
                    'orchestra-projects'
                );
            }
            $label = $index === 1
                /* translators: %s: project status */
                ? \sprintf(\__('Move to "%s"', 'orchestra-projects'), $target->label())
                /* translators: %s: project status */
                : \sprintf(\__('Back to "%s"', 'orchestra-projects'), $target->label());
            $buttons .= $this->statusEmails !== null && StatusEmails::informs($project->status, $target)
                ? $this->informingStatusButton($project, $target, $label, $confirm, $index === 1 ? 'primary' : '')
                : ProjectForms::button(
                    $project->id,
                    'status',
                    $label,
                    ['target' => $target->value],
                    $confirm,
                    $index === 1 ? 'primary' : ''
                );
        }

        return $buttons === ''
            ? ''
            : '<section class="orchestra-stack"><h3>' . \esc_html__('Status', 'orchestra-projects') . '</h3>'
                . '<div class="orchestra-actions">' . $buttons . '</div></section>';
    }

    /**
     * A status button with the choice to inform the members by email, ticked unless they were
     * informed when the project reached the status before.
     */
    private function informingStatusButton(
        Project $project,
        ProjectStatus $target,
        string $label,
        string $confirm,
        string $style,
    ): string {
        Assets::enqueue();
        $checked = $this->statusEmails?->informedBefore($project->id, $target) === false ? ' checked' : '';

        return Form::open(
            ProjectActions::ACTION,
            ProjectActions::nonceAction($project->id),
            ['project' => $project->id, 'op' => 'status', 'target' => $target->value],
            ['class' => 'orchestra-inline-form orchestra-projects-status-form', 'data-orchestra-confirm' => $confirm]
        )
            . Form::submit($label, $style)
            . ' <label class="orchestra-checkbox"><input type="checkbox" name="inform" value="1"' . $checked . '> '
            . \esc_html__('Inform the members by email', 'orchestra-projects') . '</label>'
            . '</form>';
    }
}
