<?php

declare(strict_types=1);

namespace Orchestra\Projects\Fee;

use Orchestra\Projects\Participation\Participation;
use Orchestra\Projects\Participation\ParticipationStatus;
use Orchestra\Projects\Project\ProjectStatus;

/**
 * Who owes which fee and when payments are recorded: accepted participants, from Open for
 * Participation until after the project is completed, so late payments can still be recorded.
 */
final class FeeRules
{
    public static function paymentsOpen(ProjectStatus $status): bool
    {
        return $status !== ProjectStatus::Draft;
    }

    /**
     * The variant the participant owes, or null if they choose it themselves.
     *
     * @param bool|null $discountTicked Whether the participant ticked the profile field of the
     *     discount; null if the project links no field or the field no longer exists
     */
    public static function due(ProjectFee $fee, Participation $participation, ?bool $discountTicked): ?FeeVariant
    {
        // Once marked as paid, the variant is kept, also when the profile changes later.
        if ($participation->paidAt !== null && $participation->feeVariant !== null) {
            return $participation->feeVariant;
        }
        if ($fee->discounted === null) {
            return FeeVariant::Normal;
        }
        if ($discountTicked === null) {
            return null;
        }

        return $discountTicked ? FeeVariant::Discounted : FeeVariant::Normal;
    }

    /**
     * Why the payment of the participation cannot be changed now, or null.
     */
    public static function refusal(?ProjectFee $fee, ProjectStatus $status, Participation $participation): ?string
    {
        if ($fee === null) {
            return \__('This project has no fee.', 'orchestra-projects');
        }
        if (!self::paymentsOpen($status)) {
            return \__('Payments are recorded once the project is open for participation.', 'orchestra-projects');
        }
        if ($participation->status !== ParticipationStatus::Accepted) {
            return \__('Only participants who accepted pay the fee.', 'orchestra-projects');
        }

        return null;
    }

    /**
     * The variant to store when the fee is marked as paid: the one due, or the one chosen if the
     * participant chooses. Null if a choice is needed but missing.
     */
    public static function paidVariant(?FeeVariant $due, ?FeeVariant $chosen): ?FeeVariant
    {
        return $due ?? $chosen;
    }

    /**
     * Members take back their mark only until the organizers verified the payment.
     */
    public static function memberMayUnmark(Participation $participation): bool
    {
        return $participation->paidAt !== null && $participation->paymentVerifiedAt === null;
    }
}
