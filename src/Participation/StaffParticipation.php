<?php

declare(strict_types=1);

namespace Orchestra\Projects\Participation;

use Orchestra\Projects\Project\ProjectStatus;

/**
 * What the project form's choice "Plays" does to the participation of a conductor or organizer of
 * the project's staff. Staff who play are accepted without being asked; staff who don't play are
 * not asked. Conductors and organizers who are not on the staff are asked like members. Only
 * applied while the project is open for participation or later, before it is completed: drafts
 * only store the choice, and opening the project applies it.
 */
final class StaffParticipation
{
    public const NONE = 'none';
    /** Create an accepted participation, or accept the existing one. */
    public const ACCEPT = 'accept';
    /** Remove the participation, as if they had never been asked. */
    public const REMOVE = 'remove';
    /** "Plays" was taken away, but the participation is history (parts or a payment) and stays. */
    public const REFUSE = 'refuse';

    /**
     * @param bool $wasPlaying whether the person played before the form was saved
     * @param ParticipationStatus|null $current their participation, null if they have none
     * @param bool $isHistory whether they have parts in the project or a recorded payment
     * @return self::NONE|self::ACCEPT|self::REMOVE|self::REFUSE
     */
    public static function action(
        ProjectStatus $projectStatus,
        bool $plays,
        bool $wasPlaying,
        ?ParticipationStatus $current,
        bool $isHistory,
    ): string {
        if (
            $projectStatus === ProjectStatus::Draft
            || $projectStatus === ProjectStatus::Completed
        ) {
            return self::NONE;
        }
        if ($plays) {
            return $current === ParticipationStatus::Accepted ? self::NONE : self::ACCEPT;
        }
        if ($current === null) {
            return self::NONE;
        }
        if ($wasPlaying) {
            return $isHistory ? self::REFUSE : self::REMOVE;
        }

        // Asked before the choice was made (e.g. a conductor invited when the project opened).
        return $current === ParticipationStatus::Open && !$isHistory ? self::REMOVE : self::NONE;
    }

    /**
     * The staff who don't play and are listed with the participants anyway (on the Participation
     * tab and in the export), because they take part in the project: those not accepted (the
     * accepted ones are listed as participants already). None in drafts, where the choice is only
     * stored.
     *
     * @param list<int> $notPlayingIds the staff of the project who don't play
     * @param list<int> $acceptedIds the accepted participants
     * @return list<int>
     */
    public static function listedNotPlaying(
        ProjectStatus $projectStatus,
        array $notPlayingIds,
        array $acceptedIds,
    ): array {
        if ($projectStatus === ProjectStatus::Draft) {
            return [];
        }

        return \array_values(\array_unique(\array_diff($notPlayingIds, $acceptedIds)));
    }
}
