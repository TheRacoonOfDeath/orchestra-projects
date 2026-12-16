<?php

declare(strict_types=1);

namespace Orchestra\Projects\Project;

use Orchestra\Core\Authorization\Roles;
use Orchestra\Members\Member;
use Orchestra\Members\MembersService;
use Orchestra\Projects\Fee\FeeInput;
use Orchestra\Projects\Fee\FeeService;
use Orchestra\Projects\Field\ProjectFields;
use Orchestra\Projects\Participation\ParticipationService;

/**
 * Saves the dates, staff, project fields and fee of a project, from the project editor in wp-admin or the project form
 * on the projects page. The caller checks that the user may edit the project.
 */
final class ProjectFormHandler
{
    public const FIELD_STAFF = 'orchestra_projects_staff';
    /** The user IDs of the staff who play in the project. */
    public const FIELD_STAFF_PLAYS = 'orchestra_projects_staff_plays';
    public const FIELD_FIELDS = 'orchestra_projects_fields';
    /** Set when the form had the choice of project fields. */
    public const FIELD_FIELDS_SHOWN = 'orchestra_projects_fields_shown';

    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly StaffRepository $staff,
        private readonly MembersService $members,
        private readonly ProjectFields $fields,
        private readonly FeeService $fees,
        private readonly ParticipationService $participation,
    ) {
    }

    /**
     * @param array<mixed> $input Unslashed form data
     * @return list<string> error messages; the rest is saved
     */
    public function save(int $projectId, array $input): array
    {
        $dates = ProjectDates::fromInput(
            $input[ProjectPostType::META_START_DATE] ?? '',
            $input[ProjectPostType::META_END_DATE] ?? '',
            $input[ProjectPostType::META_CONCERT_DATE] ?? [],
            $input[ProjectPostType::META_DEADLINE] ?? ''
        );
        if ($dates->errors === []) {
            $this->projects->saveDates($projectId, $dates);
        }

        $staffErrors = $this->saveStaff($projectId, $input);

        if (($input[self::FIELD_FIELDS_SHOWN] ?? null) === '1') {
            $ids = \is_array($input[self::FIELD_FIELDS] ?? null) ? $input[self::FIELD_FIELDS] : [];
            $this->fields->select($projectId, \array_values(\array_filter($ids, 'is_string')));
        }

        $errors = [...$dates->errors, ...\array_values($staffErrors)];
        if (($input[FeeInput::FIELD_SHOWN] ?? null) === '1') {
            $errors = [...$errors, ...$this->fees->saveFromForm($projectId, $input)];
        }

        return $errors;
    }

    /**
     * Saves the conductors and organizers of the project and whether they play, and applies that to
     * their participation.
     *
     * @param array<mixed> $input
     * @return array<int, string> user ID => error message, for the people who keep playing
     */
    private function saveStaff(int $projectId, array $input): array
    {
        $ids = static function (mixed $value): array {
            $ids = \is_array($value) ? \array_filter($value, \is_scalar(...)) : [];

            return \array_values(\array_map('absint', $ids));
        };

        $submitted = \is_array($input[self::FIELD_STAFF] ?? null) ? $input[self::FIELD_STAFF] : [];
        $selected = [];
        foreach (self::staffRoles() as $staffRole => $role) {
            $candidates = \array_map(static fn (Member $member): int => $member->id, $this->members->members([$role]));
            $selected[$staffRole] = \array_values(\array_intersect($ids($submitted[$staffRole] ?? null), $candidates));
        }
        $staffIds = \array_values(\array_unique(\array_merge(...\array_values($selected))));
        $playing = \array_values(\array_intersect($ids($input[self::FIELD_STAFF_PLAYS] ?? null), $staffIds));
        $previouslyPlaying = $this->staff->playingIds($projectId);

        $project = $this->projects->find($projectId);
        $errors = $project === null
            ? []
            : $this->participation->applyStaff(
                $project,
                $staffIds,
                $playing,
                \get_current_user_id(),
                $previouslyPlaying
            );
        $playing = [...$playing, ...\array_keys($errors)];

        foreach ($selected as $staffRole => $userIds) {
            $this->staff->replace($projectId, $staffRole, $userIds, $playing);
        }

        return $errors;
    }

    /**
     * @return array<string, string> staff role => the WordPress role of the candidates
     */
    public static function staffRoles(): array
    {
        return [StaffRepository::CONDUCTOR => Roles::CONDUCTOR, StaffRepository::ORGANIZER => Roles::ORGANIZER];
    }
}
