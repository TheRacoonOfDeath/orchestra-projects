<?php

declare(strict_types=1);

namespace Orchestra\Projects\Tests\Unit;

use Orchestra\Projects\Fee\FeeVariant;
use Orchestra\Projects\Participation\Participation;
use Orchestra\Projects\Participation\ParticipationStatus;
use PHPUnit\Framework\TestCase;

final class ParticipationTest extends TestCase
{
    public function testDecisionsAndPaymentsAreHistoryButPendingRecordsAreNot(): void
    {
        $this->assertFalse((new Participation(1, 2, 3, ParticipationStatus::Open, null))->isAnswered());
        $this->assertTrue((new Participation(1, 2, 3, ParticipationStatus::Accepted, null))->isAnswered());
        $this->assertTrue((new Participation(1, 2, 3, ParticipationStatus::Declined, null))->isAnswered());
        $paid = new Participation(
            1,
            2,
            3,
            ParticipationStatus::Open,
            null,
            feeVariant: FeeVariant::cases()[0],
            paidAt: '2027-01-10 12:00:00'
        );
        $this->assertTrue($paid->isAnswered());
    }
}
