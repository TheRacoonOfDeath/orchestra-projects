<?php

declare(strict_types=1);

namespace Orchestra\Projects\Participation;

use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectRepository;

/**
 * Who plays their first project: a member is new in a project when they accepted no project that
 * started earlier. Conductors and organizers see it, e.g. to seat newcomers next to experienced
 * players. Nothing is stored; it is derived from the participation.
 */
final class NewMembers
{
    public function __construct(
        private readonly ParticipationRepository $participations,
        private readonly ProjectRepository $projects,
    ) {
    }

    /**
     * @param list<int> $userIds
     * @return array<int, true> user ID => true, for the users who are new in the project
     */
    public function ids(Project $project, array $userIds): array
    {
        $accepted = $this->participations->acceptedForUsers($userIds);
        $projects = [];
        foreach ($accepted as $participation) {
            $id = $participation->projectId;
            if ($id !== $project->id && !\array_key_exists($id, $projects)) {
                $projects[$id] = $this->projects->find($id);
            }
        }

        return self::among($project, $userIds, $accepted, \array_filter($projects));
    }

    /**
     * @param list<int> $userIds
     * @param list<Participation> $accepted Accepted participations of the users, in any project
     * @param array<int, Project> $projects project ID => project, for the projects that still exist
     * @return array<int, true> user ID => true
     */
    public static function among(Project $current, array $userIds, array $accepted, array $projects): array
    {
        $experienced = [];
        foreach ($accepted as $participation) {
            $other = $projects[$participation->projectId] ?? null;
            if (
                $participation->userId !== null
                && $participation->status === ParticipationStatus::Accepted
                && $other !== null
                && $other->id !== $current->id
                && self::earlier($other, $current)
            ) {
                $experienced[$participation->userId] = true;
            }
        }

        $new = [];
        foreach ($userIds as $userId) {
            if ($userId > 0 && !isset($experienced[$userId])) {
                $new[$userId] = true;
            }
        }

        return $new;
    }

    /**
     * Whether the project started before the other one: by the start dates, or, without them or on
     * the same day, by the order in which the projects were created.
     */
    private static function earlier(Project $project, Project $other): bool
    {
        if ($project->startDate !== null && $other->startDate !== null && $project->startDate !== $other->startDate) {
            return $project->startDate < $other->startDate;
        }

        return $project->id < $other->id;
    }
}
