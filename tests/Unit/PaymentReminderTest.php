<?php

declare(strict_types=1);

namespace Orchestra\Projects\Tests\Unit;

use Orchestra\Projects\Email\PaymentReminder;
use Orchestra\Projects\Project\ProjectStatus;
use PHPUnit\Framework\TestCase;

final class PaymentReminderTest extends TestCase
{
    private const REMINDER = PaymentReminder::ID;
    private const OVERDUE = PaymentReminder::OVERDUE_ID;

    public function testTheReminderIsDueFromSevenDaysBeforeTheDeadlineUntilTheDeadline(): void
    {
        $this->assertFalse(self::due(self::REMINDER, '2027-03-07'));
        $this->assertTrue(self::due(self::REMINDER, '2027-03-08'));
        $this->assertTrue(self::due(self::REMINDER, '2027-03-15'), 'a late WP-Cron still sends it on the deadline');
        $this->assertFalse(self::due(self::REMINDER, '2027-03-16'));
    }

    public function testTheOverdueEmailIsDueForSevenDaysFromSevenDaysAfterTheDeadline(): void
    {
        $this->assertFalse(self::due(self::OVERDUE, '2027-03-21'));
        $this->assertTrue(self::due(self::OVERDUE, '2027-03-22'));
        $this->assertTrue(self::due(self::OVERDUE, '2027-03-28'), 'a late WP-Cron still sends it');
        $this->assertFalse(self::due(self::OVERDUE, '2027-03-29'), 'never long after the deadline');
    }

    public function testEachEmailIsSentOncePerDeadline(): void
    {
        $this->assertFalse(self::due(self::REMINDER, '2027-03-10', sentFor: '2027-03-15'));
        $this->assertFalse(self::due(self::OVERDUE, '2027-03-22', sentFor: '2027-03-15'));
        $this->assertTrue(
            self::due(self::OVERDUE, '2027-03-22', sentFor: '2027-03-10'),
            'a new deadline gets its own email'
        );
    }

    public function testNoEmailIfTheDeadlineWasSetAfterItsDay(): void
    {
        $this->assertFalse(self::due(self::REMINDER, '2027-03-10', setOn: '2027-03-09'));
        $this->assertTrue(self::due(self::REMINDER, '2027-03-10', setOn: '2027-03-08'));
        $this->assertTrue(
            self::due(self::OVERDUE, '2027-03-22', setOn: '2027-03-12'),
            'a deadline set with less than seven days left still gets the overdue email'
        );
        $this->assertFalse(
            self::due(self::OVERDUE, '2027-03-23', setOn: '2027-03-23'),
            'a deadline set in the past gets no overdue email'
        );
        $this->assertTrue(self::due(self::REMINDER, '2027-03-10', setOn: null));
    }

    public function testOnlyProjectsWithOpenPaymentsGetEmails(): void
    {
        $this->assertFalse(self::due(self::REMINDER, '2027-03-10', ProjectStatus::Draft));
        $this->assertTrue(self::due(self::REMINDER, '2027-03-10', ProjectStatus::Preparation));
        $this->assertTrue(
            self::due(self::OVERDUE, '2027-03-22', ProjectStatus::Completed),
            'late payments are still collected after the project'
        );
    }

    public function testShiftsDates(): void
    {
        $this->assertSame('2027-02-22', PaymentReminder::shift('2027-03-01', -7));
        $this->assertSame('2028-01-03', PaymentReminder::shift('2027-12-27', 7));
        $this->assertNull(PaymentReminder::shift('soon', 7));
    }

    private static function due(
        string $id,
        string $today,
        ProjectStatus $status = ProjectStatus::Open,
        ?string $setOn = '2027-01-01',
        ?string $sentFor = null,
    ): bool {
        return PaymentReminder::due($id, $status, '2027-03-15', $setOn, $sentFor, $today);
    }
}
