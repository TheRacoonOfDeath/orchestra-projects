<?php

declare(strict_types=1);

namespace Orchestra\Projects\Tests\Unit;

use Orchestra\Projects\Participation\NewMembers;
use Orchestra\Projects\Participation\Participation;
use Orchestra\Projects\Participation\ParticipationStatus;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectStatus;
use PHPUnit\Framework\TestCase;

final class NewMembersTest extends TestCase
{
    public function testMembersWhoAcceptedAnEarlierProjectAreNotNew(): void
    {
        $current = self::project(5, '2027-03-01');
        $earlier = self::project(9, '2026-10-01');
        $later = self::project(3, '2027-09-01');

        $new = NewMembers::among($current, [10, 11, 12], [
            self::accepted(1, $earlier->id, 10),
            self::accepted(2, $later->id, 11),
            self::accepted(3, $current->id, 12),
        ], [$earlier->id => $earlier, $later->id => $later, $current->id => $current]);

        $this->assertSame([11 => true, 12 => true], $new);
    }

    public function testANewcomerInTwoRunningProjectsIsNewOnlyInTheEarlierOne(): void
    {
        $first = self::project(1, '2027-03-01');
        $second = self::project(2, '2027-05-01');
        $accepted = [self::accepted(1, $first->id, 10), self::accepted(2, $second->id, 10)];
        $projects = [$first->id => $first, $second->id => $second];

        $this->assertSame([10 => true], NewMembers::among($first, [10], $accepted, $projects));
        $this->assertSame([], NewMembers::among($second, [10], $accepted, $projects));
    }

    public function testWithoutStartDatesOrOnTheSameDayTheOlderProjectIsEarlier(): void
    {
        $older = self::project(1, null);
        $newer = self::project(2, '2027-03-01');
        $sameDay = self::project(3, '2027-03-01');

        $this->assertSame([], NewMembers::among($newer, [10], [self::accepted(1, $older->id, 10)], [1 => $older]));
        $this->assertSame([10 => true], NewMembers::among(
            $older,
            [10],
            [self::accepted(1, $newer->id, 10)],
            [2 => $newer]
        ));
        $this->assertSame([], NewMembers::among($sameDay, [10], [self::accepted(1, $newer->id, 10)], [2 => $newer]));
    }

    public function testOnlyAcceptedParticipationsInProjectsThatStillExistCount(): void
    {
        $current = self::project(5, '2027-03-01');
        $earlier = self::project(1, '2026-03-01');

        $new = NewMembers::among($current, [10, 11, 12], [
            new Participation(1, $earlier->id, 10, ParticipationStatus::Declined, null),
            new Participation(2, $earlier->id, 11, ParticipationStatus::Open, null),
            self::accepted(3, 4, 12), // project 4 was trashed
            self::accepted(4, $earlier->id, null), // deleted user
        ], [$earlier->id => $earlier]);

        $this->assertSame([10 => true, 11 => true, 12 => true], $new);
    }

    private static function project(int $id, ?string $startDate): Project
    {
        return new Project($id, 'Project ' . $id, '', ProjectStatus::Open, $startDate, null);
    }

    private static function accepted(int $id, int $projectId, ?int $userId): Participation
    {
        return new Participation($id, $projectId, $userId, ParticipationStatus::Accepted, null);
    }
}
