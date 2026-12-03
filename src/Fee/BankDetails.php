<?php

declare(strict_types=1);

namespace Orchestra\Projects\Fee;

/**
 * Where participants transfer a project fee to. Each part may be empty: a project takes the empty
 * parts from the defaults of the orchestra.
 */
final class BankDetails
{
    /** The limits of SEPA transfers. */
    public const RECIPIENT_MAX_LENGTH = 70;
    public const PURPOSE_MAX_LENGTH = 140;

    public function __construct(
        public readonly string $recipient = '',
        /** Normalized, without spaces */
        public readonly string $iban = '',
        /** The purpose of the transfer (Verwendungszweck) */
        public readonly string $purpose = '',
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->recipient === '' && $this->iban === '' && $this->purpose === '';
    }

    /**
     * These details, with the empty parts taken from the defaults.
     */
    public function orDefaults(self $defaults): self
    {
        return new self(
            $this->recipient !== '' ? $this->recipient : $defaults->recipient,
            $this->iban !== '' ? $this->iban : $defaults->iban,
            $this->purpose !== '' ? $this->purpose : $defaults->purpose,
        );
    }

    /**
     * Reads and checks the three form fields.
     *
     * @return array{self, list<string>} the details and the error messages
     */
    public static function fromInput(mixed $recipient, mixed $iban, mixed $purpose): array
    {
        $details = new self(
            self::text($recipient),
            Iban::normalize(\is_string($iban) ? $iban : ''),
            self::text($purpose)
        );
        $errors = [];
        if (\mb_strlen($details->recipient) > self::RECIPIENT_MAX_LENGTH) {
            $errors[] = \sprintf(
                /* translators: %d: maximum number of characters */
                \__('The recipient can have at most %d characters.', 'orchestra-projects'),
                self::RECIPIENT_MAX_LENGTH
            );
        }
        if ($details->iban !== '' && !Iban::valid($details->iban)) {
            $errors[] = \__('The IBAN is not valid. Please check it.', 'orchestra-projects');
        }
        if (\mb_strlen($details->purpose) > self::PURPOSE_MAX_LENGTH) {
            $errors[] = \sprintf(
                /* translators: %d: maximum number of characters */
                \__('The purpose can have at most %d characters.', 'orchestra-projects'),
                self::PURPOSE_MAX_LENGTH
            );
        }

        return [$details, $errors];
    }

    /**
     * One line of plain text.
     */
    private static function text(mixed $value): string
    {
        return \is_string($value) ? \trim((string) \preg_replace('/\s+/u', ' ', \strip_tags($value))) : '';
    }
}
