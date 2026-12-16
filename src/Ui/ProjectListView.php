<?php

declare(strict_types=1);

namespace Orchestra\Projects\Ui;

use Orchestra\Core\Ui\Form;
use Orchestra\Core\Ui\Html;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectRepository;
use Orchestra\Projects\Project\ProjectStatus;

/**
 * The projects as cards, in two tabs: the active projects and the completed ones (`?orchestra_completed=1`).
 * Members see their response and parts; conductors and organizers also see drafts.
 */
final class ProjectListView
{
    public const COMPLETED_PARAMETER = 'orchestra_completed';

    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly MemberProjectView $memberView,
        private readonly ParticipationView $participationView,
    ) {
    }

    public function render(ProjectUrls $urls): string
    {
        $staff = \current_user_can(Capabilities::PROGRAM_MANAGE);
        $completed = ($_GET[self::COMPLETED_PARAMETER] ?? null) === '1';
        $projects = \array_values(\array_filter(
            $this->projects->all(),
            static fn (Project $project): bool => $completed
                ? $project->status === ProjectStatus::Completed
                : ($staff ? $project->status->active() : $project->status->current())
        ));

        $html = '';
        if (\current_user_can(Capabilities::PROJECT_MANAGE)) {
            $html .= '<div class="orchestra-toolbar"><span></span><div class="orchestra-actions">'
                . (\current_user_can(Capabilities::FIELDS_MANAGE)
                    ? Form::link($urls->fields(), \__('Project fields', 'orchestra-projects'))
                    : '')
                . Form::link($urls->bankDetails(), \__('Bank details', 'orchestra-projects'))
                . Form::link($urls->edit(null), \__('New project', 'orchestra-projects'), 'primary') . '</div></div>';
        }
        $html .= Html::tabs(
            ['active' => \__('Active', 'orchestra-projects'), 'completed' => \__('Completed', 'orchestra-projects')],
            $completed ? 'completed' : 'active',
            static fn (string $tab): string => self::url($urls, $tab === 'completed')
        );
        if ($projects === []) {
            return $html . Html::empty($completed
                ? \__(
                    'There are no completed projects yet. Projects move here once the organizers complete them.',
                    'orchestra-projects'
                )
                : \__(
                    'There are no current projects. New projects appear here as soon as the organizers open them.',
                    'orchestra-projects'
                ));
        }

        // Completed projects stay newest first, as the repository sorts them. Active ones show the
        // next concert on top, drafts after the running projects.
        if (!$completed) {
            \usort($projects, static fn (Project $a, Project $b): int => [self::group($a), $a->sortDate() ?? '9999']
                <=> [self::group($b), $b->sortDate() ?? '9999']);
        }

        Assets::enqueue();
        // Makes the cards equally high while their sections are closed.
        Assets::enqueueScript();
        $manager = \current_user_can(Capabilities::PROJECT_MANAGE);
        $today = Dates::today();
        $html .= '<div class="orchestra-cards orchestra-projects-cards" data-orchestra-projects-equal>';
        foreach ($projects as $project) {
            // The concerts are on the project page; the list stays short.
            $meta = '<span>' . \esc_html(Dates::range($project)) . '</span>';
            if ($project->showsDeadline()) {
                $meta .= Dates::deadline($project, $this->memberView->awaitsResponse($project));
            }
            if ($staff) {
                $meta .= '<span>' . \esc_html($this->participationView->summary($project)) . '</span>';
            }

            $ended = $manager && $project->waitsForCompletion($today)
                ? ' ' . Html::badge(\__('Ended, please complete', 'orchestra-projects'), 'warning')
                : '';
            // The whole card opens the project; its buttons and downloads stay clickable.
            $html .= '<article class="orchestra-card orchestra-card--linked orchestra-projects-card"><div>'
                . Badges::project($project->status) . $ended . '</div>'
                . '<h3 class="orchestra-card__title"><a class="orchestra-card__link" href="'
                . \esc_url($urls->project($project->id)) . '">'
                . \esc_html($project->title) . '</a></h3><div class="orchestra-card__meta">' . $meta . '</div>'
                . $this->memberView->participation($project, false) . $this->memberView->answers($project, true)
                . $this->memberView->fee($project, true) . $this->memberView->parts($project, true)
                . '</article>';
        }

        return $html . '</div>';
    }

    /**
     * The list of active or completed projects.
     */
    public static function url(ProjectUrls $urls, bool $completed): string
    {
        return $completed
            ? \add_query_arg(self::COMPLETED_PARAMETER, '1', $urls->list())
            : \remove_query_arg(self::COMPLETED_PARAMETER, $urls->list());
    }

    private static function group(Project $project): int
    {
        return $project->status === ProjectStatus::Draft ? 1 : 0;
    }
}
