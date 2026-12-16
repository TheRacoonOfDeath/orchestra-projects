<?php

declare(strict_types=1);

namespace Orchestra\Projects\Participation;

use Orchestra\Core\Authorization\Roles;
use Orchestra\Members\MembersService;
use Orchestra\Projects\Assignment\AssignmentRepository;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectRepository;
use Orchestra\Projects\Project\ProjectStatus;
use Orchestra\Projects\Project\StaffRepository;
use WP_User;

final class ParticipationService
{
    /**
     * Roles that are asked to play in projects; librarians are members who also maintain the
     * library. Conductors and organizers on the staff of a project are not asked: the project form
     * decides whether they play ({@see StaffParticipation}).
     */
    public const PLAYER_ROLES = [Roles::MEMBER, Roles::CONDUCTOR, Roles::ORGANIZER, Roles::LIBRARIAN];

    public function __construct(
        private readonly ParticipationRepository $participations,
        private readonly AssignmentRepository $assignments,
        private readonly ProjectRepository $projects,
        private readonly MembersService $members,
        private readonly StaffRepository $staff,
    ) {
    }

    /**
     * Creates Open records for all active players who have none yet, except the staff of the
     * project, and accepts the staff who play. Called when a project is opened for participation.
     */
    public function createForProject(int $projectId): int
    {
        $created = $this->participations->createMissing(
            $projectId,
            \array_values(\array_diff(
                $this->members->activeMemberIds(self::PLAYER_ROLES),
                $this->staff->notPlayingIds($projectId)
            ))
        );

        $project = $this->projects->find($projectId);
        if ($project !== null) {
            $playing = $this->staff->playingIds($projectId);
            $this->applyStaff($project, $playing, $playing, \get_current_user_id());
        }

        return $created;
    }

    /**
     * Creates Open records in all open projects for a player who was created, reactivated or got a
     * player role.
     *
     * @internal Hooked to `orchestra_members_member_activated` and `set_user_role`.
     */
    public function createForUser(int $userId): void
    {
        $user = \get_userdata($userId);
        if (
            !$user instanceof WP_User
            || \array_intersect(self::PLAYER_ROLES, $user->roles) === []
            || !$this->members->isActive($userId)
        ) {
            return;
        }

        foreach ($this->projects->all([ProjectStatus::Open]) as $project) {
            if (\in_array($userId, $this->staff->playingIds($project->id), true)) {
                $this->applyStaff($project, [$userId], [$userId], $userId);
            } elseif (!\in_array($userId, $this->staff->notPlayingIds($project->id), true)) {
                $this->participations->createMissing($project->id, [$userId]);
            }
        }
    }

    /**
     * Applies the choice of the project form whether the conductors and organizers of the staff
     * play ({@see StaffParticipation}): those who play are accepted, those who don't are not asked.
     * Taking "Plays" away is refused while the participation is history.
     *
     * @param list<int> $staffIds the conductors and organizers of the project
     * @param list<int> $playingIds those of them who play
     * @param list<int> $previouslyPlayingIds those who played before the form was saved
     * @return array<int, string> user ID => error message, for the people who keep playing
     */
    public function applyStaff(
        Project $project,
        array $staffIds,
        array $playingIds,
        int $actorId,
        ?array $previouslyPlayingIds = null,
    ): array {
        $previouslyPlayingIds ??= $playingIds;
        $errors = [];
        foreach ($staffIds as $userId) {
            $participation = $this->participations->findFor($project->id, $userId);
            $isHistory = $participation !== null
                && ($participation->paidAt !== null
                    || $this->assignments->forProjectAndUser($project->id, $userId) !== []);
            $action = StaffParticipation::action(
                $project->status,
                \in_array($userId, $playingIds, true),
                \in_array($userId, $previouslyPlayingIds, true),
                $participation?->status,
                $isHistory
            );

            if ($action === StaffParticipation::ACCEPT) {
                if ($participation === null) {
                    $this->participations->createAccepted($project->id, $userId, $actorId);
                } else {
                    $this->change($participation, ParticipationStatus::Accepted, $actorId, false);
                }
            } elseif ($action === StaffParticipation::REMOVE && $participation !== null) {
                $this->participations->delete($participation);
            } elseif ($action === StaffParticipation::REFUSE) {
                $errors[$userId] = \sprintf(
                    /* translators: %s: name of the conductor or organizer */
                    \__(
                        '%s has parts or a payment in this project and keeps playing.'
                            . ' Change their participation on the Participation tab.',
                        'orchestra-projects'
                    ),
                    $this->members->member($userId)->displayName ?? ''
                );
            }
        }

        return $errors;
    }

    /**
     * A member's own, final response.
     *
     * @return string|null An error message, or null on success
     */
    public function respond(Participation $participation, int $userId, ParticipationStatus $response): ?string
    {
        $project = $this->projects->find($participation->projectId);
        if ($project === null || $participation->userId !== $userId) {
            return \__('This response is not possible.', 'orchestra-projects');
        }

        $refusal = ParticipationRules::responseRefusal($project->status, $participation->status, $response);
        if ($refusal !== null) {
            return $refusal;
        }

        $this->participations->setStatus($participation->id, $response, $userId, true);

        return null;
    }

    /**
     * The member's own comment on their participation.
     *
     * @return string|null An error message, or null on success
     */
    public function comment(Participation $participation, int $userId, string $comment): ?string
    {
        $project = $this->projects->find($participation->projectId);
        if ($project === null || $participation->userId !== $userId) {
            return \__('This comment is not possible.', 'orchestra-projects');
        }
        if (!ParticipationRules::commentsOpen($project->status)) {
            return \__(
                'Comments can only be changed while the project is open for participation.',
                'orchestra-projects'
            );
        }

        $this->participations->setMemberComment(
            $participation->id,
            ParticipationRules::text($comment, ParticipationRules::COMMENT_MAX_LENGTH)
        );

        return null;
    }

    /**
     * The organizers' note on a participation, which only organizers see.
     */
    public function note(Participation $participation, string $note): void
    {
        $this->participations->setOrganizerNote(
            $participation->id,
            ParticipationRules::text($note, ParticipationRules::NOTE_MAX_LENGTH)
        );
    }

    /**
     * An organizer changes a decision. Leaving Accepted removes the member's assignments in the
     * project, which must be confirmed.
     *
     * @return string|null An error message, or null on success
     */
    public function change(
        Participation $participation,
        ParticipationStatus $status,
        int $organizerId,
        bool $assignmentRemovalConfirmed,
    ): ?string {
        if ($participation->status === $status) {
            return null;
        }

        $removesAssignments = $participation->status === ParticipationStatus::Accepted
            && $participation->userId !== null
            && $this->assignments->forProjectAndUser($participation->projectId, $participation->userId) !== [];
        if ($removesAssignments && !$assignmentRemovalConfirmed) {
            return \__(
                'The member has assignments in this project. Confirm that they are removed.',
                'orchestra-projects'
            );
        }

        $this->participations->setStatus($participation->id, $status, $organizerId, false);
        if ($removesAssignments) {
            $this->assignments->deleteForProjectAndUser($participation->projectId, $participation->userId);
        }

        return null;
    }
}
