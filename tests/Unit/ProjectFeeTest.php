<?php

declare(strict_types=1);

namespace Orchestra\Projects\Tests\Unit;

use Orchestra\Projects\Fee\BankDetails;
use Orchestra\Projects\Fee\FeeInput;
use Orchestra\Projects\Fee\FeeRules;
use Orchestra\Projects\Fee\FeeVariant;
use Orchestra\Projects\Fee\Iban;
use Orchestra\Projects\Fee\Money;
use Orchestra\Projects\Fee\ProjectFee;
use Orchestra\Projects\Participation\Participation;
use Orchestra\Projects\Participation\ParticipationStatus;
use Orchestra\Projects\Project\ProjectStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectFeeTest extends TestCase
{
    /**
     * @return list<array{string, ?int}>
     */
    public static function amounts(): array
    {
        return [
            ['120', 12000],
            ['120,5', 12050],
            ['120.50', 12050],
            [' 80 € ', 8000],
            ['0', 0],
            ['', null],
            ['12,345', null],
            ['1.000,00', null],
            ['-5', null],
            ['abc', null],
        ];
    }

    #[DataProvider('amounts')]
    public function testReadsAmountsInEuros(string $input, ?int $cents): void
    {
        $this->assertSame($cents, Money::parse($input));
    }

    public function testShowsAmountsInFormFields(): void
    {
        $this->assertSame('120', Money::input(12000));
        $this->assertSame('120.05', Money::input(12005));
        $this->assertSame('', Money::input(null));
    }

    public function testChecksIbans(): void
    {
        $iban = Iban::normalize(' de89 3704 0044 0532 0130 00 ');

        $this->assertSame('DE89370400440532013000', $iban);
        $this->assertTrue(Iban::valid($iban));
        $this->assertFalse(Iban::valid('DE88370400440532013000'), 'wrong check digits');
        $this->assertFalse(Iban::valid('DE89 3704'), 'too short');
        $this->assertSame('DE89 3704 0044 0532 0130 00', Iban::format($iban));
    }

    public function testReadsAndChecksBankDetails(): void
    {
        [$details, $errors] = BankDetails::fromInput(
            ' Orchestra  e.V. ',
            'de89 3704 0044 0532 0130 00',
            '<b>Spring</b>'
        );

        $this->assertSame([], $errors);
        $this->assertSame('Orchestra e.V.', $details->recipient);
        $this->assertSame('DE89370400440532013000', $details->iban);
        $this->assertSame('Spring', $details->purpose);

        [, $errors] = BankDetails::fromInput(\str_repeat('a', 71), 'DE00 1234', '');
        $this->assertSame(
            ['The recipient can have at most 70 characters.', 'The IBAN is not valid. Please check it.'],
            $errors
        );
    }

    public function testProjectsTakeEmptyBankDetailsFromTheDefaults(): void
    {
        $details = (new BankDetails('', '', 'Spring Concert'))
            ->orDefaults(new BankDetails('Orchestra e.V.', 'DE89370400440532013000', 'Fee'));

        $this->assertSame('Orchestra e.V.', $details->recipient);
        $this->assertSame('DE89370400440532013000', $details->iban);
        $this->assertSame('Spring Concert', $details->purpose);
    }

    public function testReadsTheFeeOfTheProjectForm(): void
    {
        [$fee, $errors] = FeeInput::fromForm([
            FeeInput::FIELD_AMOUNT => '120',
            FeeInput::FIELD_DISCOUNTED => '80,50',
            FeeInput::FIELD_DISCOUNT_FIELD => 'financial_support',
            FeeInput::FIELD_IBAN => 'DE89 3704 0044 0532 0130 00',
        ], ['financial_support']);

        $this->assertSame([], $errors);
        $this->assertNotNull($fee);
        $this->assertSame(12000, $fee->amount);
        $this->assertSame(8050, $fee->discounted);
        $this->assertSame('financial_support', $fee->discountFieldId);
        $this->assertSame('DE89370400440532013000', $fee->bankDetails->iban);
    }

    public function testIgnoresUnknownDiscountFieldsAndFieldsWithoutDiscount(): void
    {
        [$fee] = FeeInput::fromForm([
            FeeInput::FIELD_AMOUNT => '120',
            FeeInput::FIELD_DISCOUNTED => '80',
            FeeInput::FIELD_DISCOUNT_FIELD => 'diet',
        ], ['financial_support']);
        $this->assertNull($fee?->discountFieldId, 'a field that is no checkbox lets the members choose');

        [$fee] = FeeInput::fromForm([
            FeeInput::FIELD_AMOUNT => '120',
            FeeInput::FIELD_DISCOUNT_FIELD => 'financial_support',
        ], ['financial_support']);
        $this->assertNull($fee?->discountFieldId, 'without a discounted fee, no field is linked');
    }

    public function testAnEmptyAmountRemovesTheFee(): void
    {
        $this->assertSame([null, []], FeeInput::fromForm([FeeInput::FIELD_AMOUNT => ' '], []));
    }

    public function testRejectsInvalidFees(): void
    {
        [$fee, $errors] = FeeInput::fromForm([FeeInput::FIELD_AMOUNT => '0'], []);
        $this->assertNull($fee);
        $this->assertSame(['Please enter the fee as an amount in euros, e.g. 120 or 120.50.'], $errors);

        [, $errors] = FeeInput::fromForm([FeeInput::FIELD_AMOUNT => '80', FeeInput::FIELD_DISCOUNTED => '80'], []);
        $this->assertSame(['The discounted fee must be less than the normal fee.'], $errors);

        [, $errors] = FeeInput::fromForm([FeeInput::FIELD_DISCOUNTED => '80'], []);
        $this->assertSame(['Please enter the normal fee too.'], $errors);

        [, $errors] = FeeInput::fromForm([FeeInput::FIELD_AMOUNT => '80', FeeInput::FIELD_IBAN => 'DE00'], []);
        $this->assertSame(['The IBAN is not valid. Please check it.'], $errors);
    }

    public function testReadsThePaymentDeadline(): void
    {
        [$fee, $errors] = FeeInput::fromForm(
            [FeeInput::FIELD_AMOUNT => '120', FeeInput::FIELD_DEADLINE => ' 2027-05-08 '],
            []
        );
        $this->assertSame([], $errors);
        $this->assertSame('2027-05-08', $fee?->deadline);

        [$fee] = FeeInput::fromForm([FeeInput::FIELD_AMOUNT => '120', FeeInput::FIELD_DEADLINE => ''], []);
        $this->assertNull($fee?->deadline, 'the deadline is optional');

        [$fee, $errors] = FeeInput::fromForm(
            [FeeInput::FIELD_AMOUNT => '120', FeeInput::FIELD_DEADLINE => '2027-02-30'],
            []
        );
        $this->assertNull($fee);
        $this->assertSame(['Payment deadline is not a valid date.'], $errors);

        [, $errors] = FeeInput::fromForm([FeeInput::FIELD_DEADLINE => '2027-05-08'], []);
        $this->assertSame(['Please enter the normal fee too.'], $errors);
    }

    public function testTheProfileFieldDecidesTheDiscount(): void
    {
        $fee = new ProjectFee(12000, 8000, 'financial_support');
        $unpaid = self::participation();

        $this->assertSame(FeeVariant::Discounted, FeeRules::due($fee, $unpaid, true));
        $this->assertSame(FeeVariant::Normal, FeeRules::due($fee, $unpaid, false));
        $this->assertNull(FeeRules::due($fee, $unpaid, null), 'without a field, members choose');
        $this->assertSame(FeeVariant::Normal, FeeRules::due(new ProjectFee(12000), $unpaid, null));
        $this->assertSame(8000, $fee->amountOf(FeeVariant::Discounted));
        $this->assertSame(12000, (new ProjectFee(12000))->amountOf(FeeVariant::Discounted));
    }

    public function testThePaidVariantIsKeptWhenTheProfileChanges(): void
    {
        $fee = new ProjectFee(12000, 8000, 'financial_support');
        $paid = self::participation(FeeVariant::Discounted, '2026-12-01 10:00:00');

        $this->assertSame(FeeVariant::Discounted, FeeRules::due($fee, $paid, false));
    }

    public function testMembersChooseOnlyWhenNoFieldDecides(): void
    {
        $this->assertSame(FeeVariant::Normal, FeeRules::paidVariant(FeeVariant::Normal, FeeVariant::Discounted));
        $this->assertSame(FeeVariant::Discounted, FeeRules::paidVariant(null, FeeVariant::Discounted));
        $this->assertNull(FeeRules::paidVariant(null, null));
    }

    public function testPaymentsAreRecordedForAcceptedParticipantsOnceTheProjectIsOpen(): void
    {
        $fee = new ProjectFee(12000);
        $accepted = self::participation();
        $pending = new Participation(1, 1, 5, ParticipationStatus::Open, null);

        $this->assertNull(FeeRules::refusal($fee, ProjectStatus::Open, $accepted));
        $this->assertNull(FeeRules::refusal($fee, ProjectStatus::Completed, $accepted), 'late payments too');
        $this->assertNotNull(FeeRules::refusal($fee, ProjectStatus::Draft, $accepted));
        $this->assertNotNull(FeeRules::refusal($fee, ProjectStatus::Open, $pending));
        $this->assertNotNull(FeeRules::refusal(null, ProjectStatus::Open, $accepted));
    }

    public function testMembersTakeBackTheirMarkOnlyUntilItIsVerified(): void
    {
        $this->assertTrue(FeeRules::memberMayUnmark(self::participation(FeeVariant::Normal, '2026-12-01 10:00:00')));
        $this->assertFalse(FeeRules::memberMayUnmark(
            self::participation(FeeVariant::Normal, '2026-12-01 10:00:00', '2026-12-02 10:00:00')
        ));
        $this->assertFalse(FeeRules::memberMayUnmark(self::participation()));
    }

    private static function participation(
        ?FeeVariant $variant = null,
        ?string $paidAt = null,
        ?string $verifiedAt = null,
    ): Participation {
        return new Participation(
            1,
            1,
            5,
            ParticipationStatus::Accepted,
            null,
            feeVariant: $variant,
            paidAt: $paidAt,
            paymentVerifiedAt: $verifiedAt
        );
    }
}
