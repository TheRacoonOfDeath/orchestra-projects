<?php

declare(strict_types=1);

namespace Orchestra\Projects\Ui;

use Orchestra\Core\Ui\Form;
use Orchestra\Core\Ui\Html;
use Orchestra\Projects\Fee\BankDetails;
use Orchestra\Projects\Fee\FeeInput;
use Orchestra\Projects\Fee\FeeService;
use Orchestra\Projects\Fee\Iban;

/**
 * The form of the default bank details of the project fees, which projects use where they leave
 * theirs empty. Shown by `[orchestra_projects]` (`?orchestra_bank_details=1`) and in wp-admin;
 * saved by {@see BankDetailsController}.
 */
final class BankDetailsView
{
    public function __construct(private readonly FeeService $fees)
    {
    }

    public function form(): string
    {
        $defaults = $this->fees->defaults();
        $field = static fn (string $name, string $label, string $value, int $max, string $hint = ''): string
            => Html::field(
                $name,
                $label,
                '<input type="text" id="' . $name . '" name="' . $name . '" value="' . \esc_attr($value)
                    . '" maxlength="' . $max . '">',
                $hint
            );

        return '<p class="orchestra-muted">' . \esc_html__(
            'Members who accepted a project with a fee see these bank details, unless the project has its own.',
            'orchestra-projects'
        ) . '</p>'
            . Form::open(BankDetailsController::ACTION, BankDetailsController::ACTION, [], [
                'class' => 'orchestra-form',
            ])
            . '<div class="orchestra-card orchestra-stack">'
            . $field(
                FeeInput::FIELD_RECIPIENT,
                \__('Recipient', 'orchestra-projects'),
                $defaults->recipient,
                BankDetails::RECIPIENT_MAX_LENGTH,
                \__('The account holder, e.g. the name of the orchestra.', 'orchestra-projects')
            )
            . $field(FeeInput::FIELD_IBAN, \__('IBAN', 'orchestra-projects'), Iban::format($defaults->iban), 42)
            . $field(
                FeeInput::FIELD_PURPOSE,
                \__('Purpose', 'orchestra-projects'),
                $defaults->purpose,
                BankDetails::PURPOSE_MAX_LENGTH,
                \__('Usually set per project, e.g. "Spring Concert 2027".', 'orchestra-projects')
            )
            . '</div><div class="orchestra-actions">' . Form::submit(\__('Save', 'orchestra-projects'), 'primary')
            . '</div></form>';
    }
}
