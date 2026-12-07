<?php

declare(strict_types=1);

namespace Orchestra\Projects\Fee;

use Orchestra\Projects\Project\ProjectDates;

/**
 * Reads the fee fields of the project form.
 */
final class FeeInput
{
    public const FIELD_SHOWN = 'orchestra_projects_fee_shown';
    public const FIELD_AMOUNT = 'orchestra_projects_fee_amount';
    public const FIELD_DISCOUNTED = 'orchestra_projects_fee_discounted';
    public const FIELD_DISCOUNT_FIELD = 'orchestra_projects_fee_discount_field';
    public const FIELD_RECIPIENT = 'orchestra_projects_fee_recipient';
    public const FIELD_IBAN = 'orchestra_projects_fee_iban';
    public const FIELD_PURPOSE = 'orchestra_projects_fee_purpose';
    public const FIELD_DEADLINE = 'orchestra_projects_fee_deadline';

    /**
     * @param array<mixed> $input Unslashed form data
     * @param list<string> $checkboxFieldIds The checkbox profile fields that can decide the discount
     * @return array{?ProjectFee, list<string>} the fee (null without an amount) and the error messages
     */
    public static function fromForm(array $input, array $checkboxFieldIds): array
    {
        $amountText = self::text($input, self::FIELD_AMOUNT);
        $discountedText = self::text($input, self::FIELD_DISCOUNTED);
        [$bankDetails, $errors] = BankDetails::fromInput(
            $input[self::FIELD_RECIPIENT] ?? '',
            $input[self::FIELD_IBAN] ?? '',
            $input[self::FIELD_PURPOSE] ?? ''
        );
        $deadline = ProjectDates::parseDate(
            $input[self::FIELD_DEADLINE] ?? '',
            \__('Payment deadline', 'orchestra-projects'),
            $errors
        );
        if ($amountText === '') {
            return [
                null,
                $discountedText === '' && self::text($input, self::FIELD_DEADLINE) === ''
                    ? []
                    : [\__('Please enter the normal fee too.', 'orchestra-projects')],
            ];
        }

        $amount = Money::parse($amountText);
        if ($amount === null || $amount === 0) {
            $errors[] = \__('Please enter the fee as an amount in euros, e.g. 120 or 120.50.', 'orchestra-projects');
        }
        $discounted = $discountedText === '' ? null : Money::parse($discountedText);
        if ($discountedText !== '' && $discounted === null) {
            $errors[] = \__('Please enter the discounted fee as an amount in euros, e.g. 80.', 'orchestra-projects');
        } elseif ($discounted !== null && $amount !== null && $discounted >= $amount) {
            $errors[] = \__('The discounted fee must be less than the normal fee.', 'orchestra-projects');
        }
        if ($errors !== [] || $amount === null) {
            return [null, $errors];
        }

        $fieldId = \is_string($input[self::FIELD_DISCOUNT_FIELD] ?? null) ? $input[self::FIELD_DISCOUNT_FIELD] : '';

        return [
            new ProjectFee(
                $amount,
                $discounted,
                $discounted !== null && \in_array($fieldId, $checkboxFieldIds, true) ? $fieldId : null,
                $bankDetails,
                $deadline
            ),
            [],
        ];
    }

    /**
     * @param array<mixed> $input
     */
    private static function text(array $input, string $key): string
    {
        return \is_string($input[$key] ?? null) ? \trim($input[$key]) : '';
    }
}
