<?php

declare(strict_types=1);

namespace Orchestra\Projects\Participation;

use DateTimeImmutable;
use Orchestra\Members\MembersService;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectRepository;
use Orchestra\Projects\Ui\Dates;
use WP_User;

/**
 * Tells organizers in the member list (orchestra-members 0.25) which players have not taken part in
 * a project for over a year, so they can set them inactive. Nothing is stored; it is derived from
 * the accepted participations.
 */
final class InactivityHints
{
    /** The filter of orchestra-members (`Status\StatusHints::FILTER`). */
    public const FILTER = 'orchestra_members_status_hints';

    public function __construct(
        private readonly ParticipationRepository $participations,
        private readonly ProjectRepository $projects,
        private readonly MembersService $members,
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
        $projects = [];
        foreach ($accepted as $participation) {
            $id = $participation->projectId;
            if (!\array_key_exists($id, $projects)) {
                $projects[$id] = $this->projects->find($id);
            }
        }

        foreach (self::among($players, $accepted, \array_filter($projects), Dates::today()) as $userId => $last) {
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
     * The players whose last project ended more than a year before today. A project counts with its
     * last day; one without dates counts as today while it is running and is left out otherwise.
     * Players who never took part count from the day their account was created.
     *
     * @param array<int, string|null> $players user ID => the day the account was created (Y-m-d), null if unknown
     * @param list<Participation> $accepted Accepted participations of the players, in any project
     * @param array<int, Project> $projects project ID => project, for the projects that still exist
     * @param string $today Y-m-d
     * @return array<int, array{date: string, project: ?Project}> user ID => the last day they took part
     *     and the project, or the day the account was created and null
     */
    public static function among(array $players, array $accepted, array $projects, string $today): array
    {
        $last = [];
        foreach ($accepted as $participation) {
            $project = $projects[$participation->projectId] ?? null;
            $userId = $participation->userId;
            if (
                $userId === null
                || !\array_key_exists($userId, $players)
                || $participation->status !== ParticipationStatus::Accepted
                || $project === null
            ) {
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
