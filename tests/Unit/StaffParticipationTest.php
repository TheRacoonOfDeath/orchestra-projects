<?php

declare(strict_types=1);

namespace Orchestra\Projects\Tests\Unit;

use Orchestra\Projects\Participation\ParticipationStatus;
use Orchestra\Projects\Participation\StaffParticipation;
use Orchestra\Projects\Project\ProjectStatus;
use PHPUnit\Framework\TestCase;

final class StaffParticipationTest extends TestCase
{
    public function testDraftsAndCompletedProjectsOnlyStoreTheChoice(): void
    {
        foreach ([ProjectStatus::Draft, ProjectStatus::Completed] as $status) {
            $this->assertSame(StaffParticipation::NONE, self::action($status, true, false, null));
            $this->assertSame(
                StaffParticipation::NONE,
                self::action($status, false, true, ParticipationStatus::Accepted)
            );
        }
    }

    public function testStaffWhoPlayAreAccepted(): void
    {
        foreach ([ProjectStatus::Open, ProjectStatus::Preparation, ProjectStatus::PartsAssigned] as $status) {
            $this->assertSame(StaffParticipation::ACCEPT, self::action($status, true, false, null));
            $this->assertSame(
                StaffParticipation::ACCEPT,
                self::action($status, true, false, ParticipationStatus::Open)
            );
            $this->assertSame(
                StaffParticipation::ACCEPT,
                self::action($status, true, true, ParticipationStatus::Declined)
            );
            $this->assertSame(
                StaffParticipation::NONE,
                self::action($status, true, true, ParticipationStatus::Accepted)
            );
        }
    }

    public function testStaffWhoDoNotPlayAreNotAsked(): void
    {
        $this->assertSame(StaffParticipation::NONE, self::action(ProjectStatus::Open, false, false, null));
        $this->assertSame(
            StaffParticipation::REMOVE,
            self::action(ProjectStatus::Open, false, false, ParticipationStatus::Open)
        );
        // An answer given before they were put on the staff stays.
        $this->assertSame(
            StaffParticipation::NONE,
            self::action(ProjectStatus::Open, false, false, ParticipationStatus::Accepted)
        );
        $this->assertSame(
            StaffParticipation::NONE,
            self::action(ProjectStatus::Open, false, false, ParticipationStatus::Declined)
        );
    }

    public function testTakingPlaysAwayRemovesTheParticipationUnlessItIsHistory(): void
    {
        $this->assertSame(
            StaffParticipation::REMOVE,
            self::action(ProjectStatus::Preparation, false, true, ParticipationStatus::Accepted)
        );
        $this->assertSame(
            StaffParticipation::REFUSE,
            self::action(ProjectStatus::Preparation, false, true, ParticipationStatus::Accepted, true)
        );
        $this->assertSame(StaffParticipation::NONE, self::action(ProjectStatus::Preparation, false, true, null));
    }

    public function testListsTheStaffWhoDontPlayWithTheParticipantsOnceTheProjectIsOpen(): void
    {
        $this->assertSame([], StaffParticipation::listedNotPlaying(ProjectStatus::Draft, [5, 6], []));
        $this->assertSame([5, 6], StaffParticipation::listedNotPlaying(ProjectStatus::Open, [5, 6, 5], [1, 2]));
        $this->assertSame(
            [6],
            StaffParticipation::listedNotPlaying(ProjectStatus::Completed, [5, 6], [1, 5]),
            'staff who accepted before they were put on the staff are listed as participants already'
        );
    }

    private static function action(
        ProjectStatus $projectStatus,
        bool $plays,
        bool $wasPlaying,
        ?ParticipationStatus $current,
        bool $isHistory = false,
    ): string {
        return StaffParticipation::action($projectStatus, $plays, $wasPlaying, $current, $isHistory);
    }
}
