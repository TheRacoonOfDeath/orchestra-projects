<?php

declare(strict_types=1);

namespace Orchestra\Projects\Tests\Unit;

use Orchestra\Projects\Program\ArchiveHints;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectStatus;
use PHPUnit\Framework\TestCase;

final class ArchiveHintsTest extends TestCase
{
    private const TODAY = '2026-12-07';
    private const OLD_PIECE = '2020-01-01';

    public function testPiecesWhoseLastProjectEndedOverAYearAgo(): void
    {
        $old = self::project(1, '2025-05-01', '2025-05-10', ProjectStatus::Completed);
        $older = self::project(2, '2024-05-01', '2024-05-10', ProjectStatus::Completed);
        $recent = self::project(3, '2026-03-01', '2026-03-10', ProjectStatus::Completed);

        $stale = ArchiveHints::among(
            [10 => self::OLD_PIECE, 11 => self::OLD_PIECE],
            [10 => [1, 2], 11 => [2, 3]],
            [1 => $old, 2 => $older, 3 => $recent],
            self::TODAY
        );

        $this->assertSame([10 => ['date' => '2025-05-10', 'project' => $old]], $stale);
    }

    public function testExactlyAYearAgoIsNotOverAYear(): void
    {
        $project = self::project(1, '2025-12-07', null, ProjectStatus::Completed);

        $this->assertSame(
            [],
            ArchiveHints::among([10 => self::OLD_PIECE], [10 => [1]], [1 => $project], self::TODAY)
        );
    }

    public function testTheLastConcertCountsAsTheLastDay(): void
    {
        $project = new Project(1, 'Tour', '', ProjectStatus::Completed, '2025-05-01', '2025-05-03', ['2026-01-10']);

        $this->assertSame(
            [],
            ArchiveHints::among([10 => self::OLD_PIECE], [10 => [1]], [1 => $project], self::TODAY)
        );
    }

    public function testUpcomingProjectsAndUndatedProjectsUntilCompletedCount(): void
    {
        $old = self::project(1, '2024-05-01', null, ProjectStatus::Completed);
        $upcoming = self::project(2, '2027-04-01', null, ProjectStatus::Open);
        $undatedDraft = self::project(3, null, null, ProjectStatus::Draft);
        $undatedRunning = self::project(4, null, null, ProjectStatus::Preparation);

        $stale = ArchiveHints::among(
            [10 => self::OLD_PIECE, 11 => self::OLD_PIECE, 12 => self::OLD_PIECE],
            [10 => [1, 2], 11 => [1, 3], 12 => [1, 4]],
            [1 => $old, 2 => $upcoming, 3 => $undatedDraft, 4 => $undatedRunning],
            self::TODAY
        );

        $this->assertSame([], $stale);
    }

    public function testCompletedProjectsWithoutDatesAreLeftOut(): void
    {
        $undated = self::project(1, null, null, ProjectStatus::Completed);

        $this->assertSame(
            [10 => ['date' => self::OLD_PIECE, 'project' => null]],
            ArchiveHints::among([10 => self::OLD_PIECE], [10 => [1]], [1 => $undated], self::TODAY)
        );
    }

    public function testTrashedProjectsAndPiecesNotAskedForAreLeftOut(): void
    {
        $recent = self::project(1, '2026-06-01', null, ProjectStatus::Completed);

        $stale = ArchiveHints::among(
            [10 => self::OLD_PIECE, 11 => self::OLD_PIECE],
            [10 => [2], 11 => [1], 12 => [1]], // project 2 was trashed; piece 12 was not asked for
            [1 => $recent],
            self::TODAY
        );

        $this->assertSame([10 => ['date' => self::OLD_PIECE, 'project' => null]], $stale);
    }

    public function testPiecesNeverInAProgramCountFromTheDayTheyWereAdded(): void
    {
        $stale = ArchiveHints::among(
            [10 => '2025-06-01', 11 => '2026-02-01', 12 => null],
            [],
            [],
            self::TODAY
        );

        $this->assertSame([10 => ['date' => '2025-06-01', 'project' => null]], $stale);
    }

    private static function project(int $id, ?string $start, ?string $end, ProjectStatus $status): Project
    {
        return new Project($id, 'Project ' . $id, '', $status, $start, $end);
    }
}
