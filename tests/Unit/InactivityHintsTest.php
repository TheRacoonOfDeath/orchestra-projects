<?php

declare(strict_types=1);

namespace Orchestra\Projects\Tests\Unit;

use Orchestra\Projects\Participation\InactivityHints;
use Orchestra\Projects\Participation\Participation;
use Orchestra\Projects\Participation\ParticipationStatus;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectStatus;
use PHPUnit\Framework\TestCase;

final class InactivityHintsTest extends TestCase
{
    private const TODAY = '2026-12-07';
    private const OLD_ACCOUNT = '2020-01-01';

    public function testPlayersWhoseLastProjectEndedOverAYearAgo(): void
    {
        $old = self::project(1, '2025-05-01', '2025-05-10', ProjectStatus::Completed);
        $older = self::project(2, '2024-05-01', '2024-05-10', ProjectStatus::Completed);
        $recent = self::project(3, '2026-03-01', '2026-03-10', ProjectStatus::Completed);

        $inactive = InactivityHints::among(
            [10 => self::OLD_ACCOUNT, 11 => self::OLD_ACCOUNT],
            [self::accepted(1, 1, 10), self::accepted(2, 2, 10), self::accepted(3, 2, 11), self::accepted(4, 3, 11)],
            [1 => $old, 2 => $older, 3 => $recent],
            self::TODAY
        );

        $this->assertSame([10 => ['date' => '2025-05-10', 'project' => $old]], $inactive);
    }

    public function testExactlyAYearAgoIsNotOverAYear(): void
    {
        $project = self::project(1, '2025-12-07', null, ProjectStatus::Completed);

        $this->assertSame(
            [],
            InactivityHints::among([10 => self::OLD_ACCOUNT], [self::accepted(1, 1, 10)], [1 => $project], self::TODAY)
        );
    }

    public function testTheLastConcertCountsAsTheLastDay(): void
    {
        $project = new Project(1, 'Tour', '', ProjectStatus::Completed, '2025-05-01', '2025-05-03', ['2026-01-10']);

        $this->assertSame(
            [],
            InactivityHints::among([10 => self::OLD_ACCOUNT], [self::accepted(1, 1, 10)], [1 => $project], self::TODAY)
        );
    }

    public function testAnUpcomingOrRunningProjectWithoutDatesCountsAsTakingPart(): void
    {
        $old = self::project(1, '2024-05-01', null, ProjectStatus::Completed);
        $upcoming = self::project(2, '2027-04-01', null, ProjectStatus::Open);
        $undatedRunning = self::project(3, null, null, ProjectStatus::Preparation);

        $inactive = InactivityHints::among(
            [10 => self::OLD_ACCOUNT, 11 => self::OLD_ACCOUNT],
            [self::accepted(1, 1, 10), self::accepted(2, 2, 10), self::accepted(3, 1, 11), self::accepted(4, 3, 11)],
            [1 => $old, 2 => $upcoming, 3 => $undatedRunning],
            self::TODAY
        );

        $this->assertSame([], $inactive);
    }

    public function testCompletedProjectsWithoutDatesAreLeftOut(): void
    {
        $undated = self::project(1, null, null, ProjectStatus::Completed);

        $this->assertSame(
            [10 => ['date' => self::OLD_ACCOUNT, 'project' => null]],
            InactivityHints::among([10 => self::OLD_ACCOUNT], [self::accepted(1, 1, 10)], [1 => $undated], self::TODAY)
        );
    }

    public function testOnlyAcceptedParticipationsInExistingProjectsOfThePlayersCount(): void
    {
        $recent = self::project(1, '2026-06-01', null, ProjectStatus::Completed);

        $inactive = InactivityHints::among(
            [10 => self::OLD_ACCOUNT, 11 => self::OLD_ACCOUNT, 12 => self::OLD_ACCOUNT],
            [
                new Participation(1, 1, 10, ParticipationStatus::Declined, null),
                new Participation(2, 1, 11, ParticipationStatus::Open, null),
                self::accepted(3, 4, 12), // project 4 was trashed
                self::accepted(4, 1, 13), // not a player asked for
                self::accepted(5, 1, null), // deleted user
            ],
            [1 => $recent],
            self::TODAY
        );

        $this->assertSame([10, 11, 12], \array_keys($inactive));
        $this->assertNotContains(13, \array_keys($inactive));
    }

    public function testPlayersWhoNeverTookPartCountFromTheirAccount(): void
    {
        $inactive = InactivityHints::among(
            [10 => '2025-06-01', 11 => '2026-02-01', 12 => null],
            [],
            [],
            self::TODAY
        );

        $this->assertSame([10 => ['date' => '2025-06-01', 'project' => null]], $inactive);
    }

    public function testRunningAProjectCountsAsTakingPartAlsoWithoutPlaying(): void
    {
        $old = self::project(1, '2024-05-01', '2024-05-10', ProjectStatus::Completed);
        $recent = self::project(2, '2026-03-01', '2026-03-10', ProjectStatus::Completed);

        $inactive = InactivityHints::among(
            [10 => self::OLD_ACCOUNT, 11 => self::OLD_ACCOUNT, 12 => self::OLD_ACCOUNT],
            [self::accepted(1, 1, 11)],
            [1 => $old, 2 => $recent],
            self::TODAY,
            [10 => [2], 11 => [1, 2], 12 => [3]]
        );

        // 12 runs only a project that no longer exists, so it does not count.
        $this->assertSame([12 => ['date' => self::OLD_ACCOUNT, 'project' => null]], $inactive);
    }

    private static function project(int $id, ?string $start, ?string $end, ProjectStatus $status): Project
    {
        return new Project($id, 'Project ' . $id, '', $status, $start, $end);
    }

    private static function accepted(int $id, int $projectId, ?int $userId): Participation
    {
        return new Participation($id, $projectId, $userId, ParticipationStatus::Accepted, null);
    }
}
