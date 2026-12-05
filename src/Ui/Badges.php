<?php

declare(strict_types=1);

namespace Orchestra\Projects\Ui;

use Orchestra\Core\Ui\Html;
use Orchestra\Projects\Assignment\AssignmentService;
use Orchestra\Projects\Participation\NewMembers;
use Orchestra\Projects\Participation\ParticipationStatus;
use Orchestra\Projects\Project\ProjectStatus;

final class Badges
{
    public static function project(ProjectStatus $status): string
    {
        return Html::badge($status->label(), match ($status) {
            ProjectStatus::Open => 'info',
            ProjectStatus::Preparation => 'warning',
            ProjectStatus::PartsAssigned => 'success',
            ProjectStatus::Completed => 'success',
            ProjectStatus::Draft => '',
        });
    }

    /**
     * The label of a part the member plays for the first time: a yellow starburst.
     */
    public static function newPart(): string
    {
        Assets::enqueue();

        return '<span class="orchestra-projects-new">' . \esc_html(AssignmentService::newPartLabel()) . '</span>';
    }

    /**
     * The label of a member who plays their first project ({@see NewMembers}), for conductors and
     * organizers; plain, so that it is not mistaken for a new part.
     */
    public static function newMember(): string
    {
        return Html::badge(\__('new member', 'orchestra-projects'), 'info');
    }

    public static function participation(ParticipationStatus $status): string
    {
        return Html::badge($status->label(), match ($status) {
            ParticipationStatus::Open => 'warning',
            ParticipationStatus::Accepted => 'success',
            ParticipationStatus::Declined => 'danger',
        });
    }
}
