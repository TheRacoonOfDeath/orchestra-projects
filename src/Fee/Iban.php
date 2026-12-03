<?php

declare(strict_types=1);

namespace Orchestra\Projects\Fee;

/**
 * International bank account numbers: stored without spaces, shown in groups of four.
 */
final class Iban
{
    public static function normalize(string $iban): string
    {
        return \strtoupper((string) \preg_replace('/[\s\x{00A0}-]+/u', '', $iban));
    }

    /**
     * Whether the (normalized) IBAN has the right form and check digits (ISO 13616, mod 97).
     */
    public static function valid(string $iban): bool
    {
        if (\preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) !== 1) {
            return false;
        }

        $rearranged = \substr($iban, 4) . \substr($iban, 0, 4);
        $remainder = 0;
        foreach (\str_split($rearranged) as $character) {
            $digits = \ctype_digit($character) ? $character : (string) (\ord($character) - 55);
            foreach (\str_split($digits) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return $remainder === 1;
    }

    /**
     * "DE89 3704 0044 0532 0130 00"
     */
    public static function format(string $iban): string
    {
        return \trim(\chunk_split($iban, 4, ' '));
    }
}
