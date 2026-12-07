<?php

declare(strict_types=1);

namespace Orchestra\Projects\Fee;

/**
 * The fee of a project: a normal and optionally a discounted amount, the profile field that decides
 * who gets the discount, the project's own bank details and optionally a payment deadline.
 */
final class ProjectFee
{
    public function __construct(
        /** In cents, more than 0 */
        public readonly int $amount,
        /** In cents, less than the amount; null without a discount */
        public readonly ?int $discounted = null,
        /**
         * The checkbox profile field of orchestra-members whose ticked members get the discount; null
         * lets the members choose
         */
        public readonly ?string $discountFieldId = null,
        /** The project's own bank details; empty parts are taken from the defaults */
        public readonly BankDetails $bankDetails = new BankDetails(),
        /** Until when participants should pay (Y-m-d), see {@see \Orchestra\Projects\Email\PaymentReminder} */
        public readonly ?string $deadline = null,
    ) {
    }

    public function amountOf(FeeVariant $variant): int
    {
        return $variant === FeeVariant::Discounted ? $this->discounted ?? $this->amount : $this->amount;
    }

    /**
     * "120,00 €" or "120,00 € (discounted 80,00 €)"
     */
    public function summary(): string
    {
        return $this->discounted === null
            ? Money::format($this->amount)
            : \sprintf(
                /* translators: 1: normal amount, 2: discounted amount */
                \__('%1$s (discounted %2$s)', 'orchestra-projects'),
                Money::format($this->amount),
                Money::format($this->discounted)
            );
    }
}
