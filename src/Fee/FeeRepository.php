<?php

declare(strict_types=1);

namespace Orchestra\Projects\Fee;

use Orchestra\Projects\Project\ProjectRepository;

/**
 * The fees of the projects (post meta) and the default bank details of the orchestra (an option).
 * The names differ from the meta `orchestra_projects_fee` of the fees of 0.23 and 0.24.
 */
final class FeeRepository
{
    public const OPTION = 'orchestra_projects_bank_details';

    public const META_AMOUNT = 'orchestra_projects_fee_amount';
    public const META_DISCOUNTED = 'orchestra_projects_fee_discounted';
    public const META_DISCOUNT_FIELD = 'orchestra_projects_fee_discount_field';
    public const META_RECIPIENT = 'orchestra_projects_fee_recipient';
    public const META_IBAN = 'orchestra_projects_fee_iban';
    public const META_PURPOSE = 'orchestra_projects_fee_purpose';
    /** Until when participants should pay (Y-m-d), since 0.51 */
    public const META_DEADLINE = 'orchestra_projects_fee_deadline';
    /** The day (Y-m-d) the current payment deadline was set, see {@see \Orchestra\Projects\Email\PaymentReminder} */
    public const META_DEADLINE_SET_ON = 'orchestra_projects_fee_deadline_set_on';

    private const META_KEYS = [
        self::META_AMOUNT,
        self::META_DISCOUNTED,
        self::META_DISCOUNT_FIELD,
        self::META_RECIPIENT,
        self::META_IBAN,
        self::META_PURPOSE,
        self::META_DEADLINE,
    ];

    public function find(int $projectId): ?ProjectFee
    {
        $amount = ProjectRepository::meta($projectId, self::META_AMOUNT);
        if ($amount === null || !\ctype_digit($amount) || (int) $amount === 0) {
            return null;
        }
        $discounted = ProjectRepository::meta($projectId, self::META_DISCOUNTED);

        return new ProjectFee(
            (int) $amount,
            $discounted !== null && \ctype_digit($discounted) ? (int) $discounted : null,
            ProjectRepository::meta($projectId, self::META_DISCOUNT_FIELD),
            new BankDetails(
                ProjectRepository::meta($projectId, self::META_RECIPIENT) ?? '',
                ProjectRepository::meta($projectId, self::META_IBAN) ?? '',
                ProjectRepository::meta($projectId, self::META_PURPOSE) ?? ''
            ),
            ProjectRepository::meta($projectId, self::META_DEADLINE)
        );
    }

    /**
     * @param ProjectFee|null $fee null removes the fee
     */
    public function save(int $projectId, ?ProjectFee $fee): void
    {
        $deadline = $fee?->deadline;
        if ($deadline === null) {
            \delete_post_meta($projectId, self::META_DEADLINE_SET_ON);
        } elseif ($deadline !== ProjectRepository::meta($projectId, self::META_DEADLINE)) {
            // The reminders only go out if the deadline was known on their day.
            \update_post_meta($projectId, self::META_DEADLINE_SET_ON, \current_time('Y-m-d'));
        }
        $values = $fee === null ? [] : [
            self::META_AMOUNT => (string) $fee->amount,
            self::META_DISCOUNTED => $fee->discounted === null ? '' : (string) $fee->discounted,
            self::META_DISCOUNT_FIELD => $fee->discountFieldId ?? '',
            self::META_RECIPIENT => $fee->bankDetails->recipient,
            self::META_IBAN => $fee->bankDetails->iban,
            self::META_PURPOSE => $fee->bankDetails->purpose,
            self::META_DEADLINE => $fee->deadline ?? '',
        ];
        foreach (self::META_KEYS as $key) {
            $value = $values[$key] ?? '';
            if ($value === '') {
                \delete_post_meta($projectId, $key);
            } else {
                \update_post_meta($projectId, $key, $value);
            }
        }
    }

    public function defaults(): BankDetails
    {
        $stored = \get_option(self::OPTION, []);
        $stored = \is_array($stored) ? $stored : [];
        $value = static fn (string $key): string => \is_string($stored[$key] ?? null) ? $stored[$key] : '';

        return new BankDetails($value('recipient'), $value('iban'), $value('purpose'));
    }

    public function saveDefaults(BankDetails $details): void
    {
        \update_option(
            self::OPTION,
            ['recipient' => $details->recipient, 'iban' => $details->iban, 'purpose' => $details->purpose],
            false
        );
    }
}
