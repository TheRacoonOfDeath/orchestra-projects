<?php

declare(strict_types=1);

namespace Orchestra\Projects\Tests\Unit;

use Orchestra\Projects\Ui\ProjectView;
use PHPUnit\Framework\TestCase;

final class ProjectTabsTest extends TestCase
{
    private const TABS = ['overview' => 'Overview', 'program' => 'Program', 'assignments' => 'Assignments'];

    public function testKeepsTheOrderOfTheFilteredTabs(): void
    {
        $filtered = ['overview' => 'Overview', 'program' => 'Program', 'seating' => 'Seating',
            'assignments' => 'Assignments', 'extra' => 'Extra'];

        $this->assertSame($filtered, ProjectView::mergeTabs(self::TABS, $filtered));
    }

    public function testBuiltInTabsCannotBeReplacedOrRemoved(): void
    {
        $filtered = ['Seating' => 'Seating', 'Assignments' => 'Taken over', 'overview' => 'Changed', 7 => 'Numeric'];

        $this->assertSame(
            ['seating' => 'Seating', 'assignments' => 'Assignments', 'overview' => 'Overview', 'program' => 'Program'],
            ProjectView::mergeTabs(self::TABS, $filtered)
        );
    }

    public function testIgnoresAnInvalidFilterResult(): void
    {
        $this->assertSame(self::TABS, ProjectView::mergeTabs(self::TABS, null));
    }
}
