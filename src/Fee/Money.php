<?php

declare(strict_types=1);

namespace Orchestra\Projects\Fee;

/**
 * Amounts in euros, stored in cents.
 */
final class Money
{
    /** 999,999.99 € */
    public const MAX_CENTS = 99999999;

    /**
     * Reads "120", "120,50", "120.50" or "120 €".
     *
     * @return int|null the amount in cents, or null if it is no amount
     */
    public static function parse(string $input): ?int
    {
        $value = \str_replace([' ', "\u{00A0}", '€'], '', \trim($input));
        if (\preg_match('/^(\d{1,6})(?:[.,](\d{1,2}))?$/', $value, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1] * 100 + (int) \str_pad($matches[2] ?? '', 2, '0');
    }

    /**
     * "120,50 €" in the Orchestra language.
     */
    public static function format(int $cents): string
    {
        return \sprintf(
            /* translators: %s: amount, e.g. 120.50 */
            \__('%s €', 'orchestra-projects'),
            \number_format_i18n($cents / 100, 2)
        );
    }

    /**
     * The amount for a form field, e.g. "120.50"; whole euros without decimals.
     */
    public static function input(?int $cents): string
    {
        if ($cents === null) {
            return '';
        }

        $euros = \intdiv($cents, 100);

        return $cents % 100 === 0 ? (string) $euros : \sprintf('%d.%02d', $euros, $cents % 100);
    }
}
