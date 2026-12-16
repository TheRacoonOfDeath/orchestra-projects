<?php

declare(strict_types=1);

namespace Orchestra\Projects\Participation;

use DateTimeImmutable;
use Orchestra\Members\MembersService;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectRepository;
use Orchestra\Projects\Project\StaffRepository;
use Orchestra\Projects\Ui\Dates;
use WP_User;

/**
 * Tells organizers in the member list (orchestra-members 0.25) which players have not taken part in
 * a project for over a year, so they can set them inactive. Nothing is stored; it is derived from
 * the accepted participations and the staff of the projects (conductors and organizers who run a
 * project take part in it, also when they don't play).
 */
final class InactivityHints
{
    /** The filter of orchestra-members (`Status\StatusHints::FILTER`). */
    public const FILTER = 'orchestra_members_status_hints';

    public function __construct(
        private readonly ParticipationRepository $participations,
        private readonly ProjectRepository $projects,
        private readonly MembersService $members,
        private readonly StaffRepository $staff,
    ) {
    }

    public function register(): void
    {
        \add_filter(self::FILTER, [$this, 'hints'], 10, 2);
    }

    /**
     * @internal Hooked to `orchestra_members_status_hints`.
     */
    public function hints(mixed $hints, mixed $userIds): mixed
    {
        if (
            !\is_array($hints)
            || !\is_array($userIds)
            || !\current_user_can(Capabilities::PARTICIPATION_READ_OTHERS)
        ) {
            return $hints;
        }

        $asked = \array_flip(\array_filter($userIds, \is_int(...)));
        $players = [];
        foreach ($this->members->members(ParticipationService::PLAYER_ROLES) as $member) {
            if (isset($asked[$member->id])) {
                $players[$member->id] = self::accountCreated($member->id);
            }
        }
        if ($players === []) {
            return $hints;
        }

        $accepted = $this->participations->acceptedForUsers(\array_keys($players));
        $staff = $this->staff->projectIdsForUsers(\array_keys($players));
        $projectIds = \array_map(static fn (Participation $participation): int => $participation->projectId, $accepted);
        foreach ($staff as $ids) {
            $projectIds = [...$projectIds, ...$ids];
        }
        $projects = [];
        foreach (\array_unique($projectIds) as $id) {
            $projects[$id] = $this->projects->find($id);
        }

        $today = Dates::today();
        foreach (self::among($players, $accepted, \array_filter($projects), $today, $staff) as $userId => $last) {
            $hints[$userId] = $last['project'] === null
                ? \sprintf(
                    /* translators: %s: date */
                    \__(
                        'Has not taken part in any project since the account was created on %s.'
                            . ' Consider setting this member inactive.',
                        'orchestra-projects'
                    ),
                    Dates::format($last['date'])
                )
                : \sprintf(
                    /* translators: 1: date, 2: project name */
                    \__(
                        'Last took part in a project on %1$s (%2$s). Consider setting this member inactive.',
                        'orchestra-projects'
                    ),
                    Dates::format($last['date']),
                    $last['project']->title
                );
        }

        return $hints;
    }

    /**
     * The players whose last project ended more than a year before today. Players take part in the
     * projects they accepted and in those they run as staff. A project counts with its last day; one
     * without dates counts as today while it is running and is left out otherwise. Players who never
     * took part count from the day their account was created.
     *
     * @param array<int, string|null> $players user ID => the day the account was created (Y-m-d), null if unknown
     * @param list<Participation> $accepted Accepted participations of the players, in any project
     * @param array<int, Project> $projects project ID => project, for the projects that still exist
     * @param string $today Y-m-d
     * @param array<int, list<int>> $staff user ID => the projects they run as conductor or organizer
     * @return array<int, array{date: string, project: ?Project}> user ID => the last day they took part
     *     and the project, or the day the account was created and null
     */
    public static function among(
        array $players,
        array $accepted,
        array $projects,
        string $today,
        array $staff = [],
    ): array {
        $takenPart = [];
        foreach ($accepted as $participation) {
            if ($participation->userId !== null && $participation->status === ParticipationStatus::Accepted) {
                $takenPart[] = [$participation->userId, $participation->projectId];
            }
        }
        foreach ($staff as $userId => $projectIds) {
            foreach ($projectIds as $projectId) {
                $takenPart[] = [$userId, $projectId];
            }
        }

        $last = [];
        foreach ($takenPart as [$userId, $projectId]) {
            $project = $projects[$projectId] ?? null;
            if (!\array_key_exists($userId, $players) || $project === null) {
                continue;
            }
            $day = $project->lastDay() ?? ($project->status->current() ? $today : null);
            if ($day !== null && (!isset($last[$userId]) || $day > $last[$userId]['date'])) {
                $last[$userId] = ['date' => $day, 'project' => $project];
            }
        }

        $yearAgo = (new DateTimeImmutable($today))->modify('-1 year')->format('Y-m-d');
        $inactive = [];
        foreach ($players as $userId => $created) {
            $since = $last[$userId] ?? ($created === null ? null : ['date' => $created, 'project' => null]);
            if ($since !== null && $since['date'] < $yearAgo) {
                $inactive[$userId] = $since;
            }
        }

        return $inactive;
    }

    /**
     * The day the account was created, in the site's time zone (Y-m-d).
     */
    private static function accountCreated(int $userId): ?string
    {
        $user = \get_userdata($userId);
        if (
            !$user instanceof WP_User
            || $user->user_registered === ''
            || \str_starts_with($user->user_registered, '0000')
        ) {
            return null;
        }

        return \get_date_from_gmt($user->user_registered, 'Y-m-d');
    }
}
