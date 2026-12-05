<?php

declare(strict_types=1);

namespace Orchestra\Projects\Tests\Unit;

use Orchestra\Projects\Email\CompletionReminder;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectStatus;
use PHPUnit\Framework\TestCase;

final class CompletionReminderTest extends TestCase
{
    public function testTheReminderIsSentOncePerMonth(): void
    {
        $this->assertFalse(CompletionReminder::due('2027-03', '2027-03-01'));
        $this->assertFalse(CompletionReminder::due('2027-03', '2027-03-31'));
        $this->assertTrue(CompletionReminder::due('2027-03', '2027-04-01'));
        $this->assertTrue(
            CompletionReminder::due('2027-03', '2027-04-05'),
            'a late WP-Cron still sends it later in the month'
        );
        $this->assertTrue(CompletionReminder::due('2026-12', '2027-01-01'));
    }

    public function testBeforeTheFirstReminderItIsOnlyDueOnTheFirstOfTheMonth(): void
    {
        $this->assertTrue(CompletionReminder::due(null, '2027-04-01'));
        $this->assertFalse(
            CompletionReminder::due(null, '2027-04-05'),
            'an update in the middle of a month waits for the next first'
        );
    }

    public function testOnlyEndedProjectsThatAreStillRunningAreListedTheLongestEndedFirst(): void
    {
        $projects = [
            self::project(1, ProjectStatus::PartsAssigned, '2027-02-20'),
            self::project(2, ProjectStatus::Open, '2027-01-10'),
            self::project(3, ProjectStatus::Preparation, '2027-02-01'),
            self::project(4, ProjectStatus::Completed, '2027-01-05'),
            self::project(5, ProjectStatus::Draft, '2027-01-05'),
            self::project(6, ProjectStatus::PartsAssigned, '2027-03-01'),
            self::project(7, ProjectStatus::PartsAssigned, null),
        ];

        $ids = \array_map(
            static fn (Project $project): int => $project->id,
            CompletionReminder::toComplete($projects, '2027-03-01')
        );

        $this->assertSame([2, 3, 1], $ids, 'a project ending today is not over yet');
    }

    public function testNoProjectsToCompleteMeansAnEmptyList(): void
    {
        $this->assertSame(
            [],
            CompletionReminder::toComplete([self::project(1, ProjectStatus::Completed, '2027-01-05')], '2027-03-01')
        );
    }

    private static function project(int $id, ProjectStatus $status, ?string $endDate): Project
    {
        return new Project($id, 'Project ' . $id, '', $status, $endDate, $endDate);
    }
}
