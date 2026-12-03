<?php

declare(strict_types=1);

namespace Orchestra\Projects\Fee;

use Orchestra\Members\MembersService;
use Orchestra\Members\Profile\ProfileField;
use Orchestra\Projects\Participation\Participation;
use Orchestra\Projects\Participation\ParticipationRepository;
use Orchestra\Projects\Project\Project;

/**
 * Project fees: what each participant owes, where to transfer it, and recording the payments. Members
 * mark their fee as paid and take that back until an organizer verified it; organizers change both.
 * The callers check the capabilities.
 */
final class FeeService
{
    public function __construct(
        private readonly FeeRepository $fees,
        private readonly ParticipationRepository $participations,
        private readonly MembersService $members,
    ) {
    }

    public function fee(Project $project): ?ProjectFee
    {
        return $this->fees->find($project->id);
    }

    public function defaults(): BankDetails
    {
        return $this->fees->defaults();
    }

    /**
     * @param array<mixed> $input Unslashed form data
     * @return list<string> error messages; nothing is saved then
     */
    public function saveDefaults(array $input): array
    {
        [$details, $errors] = BankDetails::fromInput(
            $input[FeeInput::FIELD_RECIPIENT] ?? '',
            $input[FeeInput::FIELD_IBAN] ?? '',
            $input[FeeInput::FIELD_PURPOSE] ?? ''
        );
        if ($errors === []) {
            $this->fees->saveDefaults($details);
        }

        return $errors;
    }

    /**
     * Saves the fee fields of the project form.
     *
     * @param array<mixed> $input Unslashed form data
     * @return list<string> error messages; the fee is not changed then
     */
    public function saveFromForm(int $projectId, array $input): array
    {
        [$fee, $errors] = FeeInput::fromForm(
            $input,
            \array_map(static fn (ProfileField $field): string => $field->id, $this->discountFields())
        );
        if ($errors === []) {
            $this->fees->save($projectId, $fee);
        }

        return $errors;
    }

    /**
     * The profile fields that can decide the discount: the checkboxes.
     *
     * @return list<ProfileField>
     */
    public function discountFields(): array
    {
        return \array_values(\array_filter(
            $this->members->profileFields(),
            static fn (ProfileField $field): bool => $field->type === ProfileField::TYPE_CHECKBOX
        ));
    }

    /**
     * The linked profile field of the discount, if it still exists as a checkbox.
     */
    public function discountField(ProjectFee $fee): ?ProfileField
    {
        foreach ($this->discountFields() as $field) {
            if ($field->id === $fee->discountFieldId) {
                return $field;
            }
        }

        return null;
    }

    /**
     * The bank details of the project, completed with the defaults.
     */
    public function bankDetails(ProjectFee $fee): BankDetails
    {
        return $fee->bankDetails->orDefaults($this->fees->defaults());
    }

    /**
     * The variant the participant owes, or null if they choose it themselves.
     */
    public function due(ProjectFee $fee, Participation $participation): ?FeeVariant
    {
        $field = $fee->discounted === null ? null : $this->discountField($fee);
        $ticked = null;
        if ($field !== null && $participation->userId !== null) {
            $ticked = $this->members->profile($participation->userId)?->value($field->id) === '1';
        }

        return FeeRules::due($fee, $participation, $ticked);
    }

    /**
     * Marks the fee as paid, or takes that back (which also removes the verification). Members take
     * it back only until the payment is verified.
     *
     * @param FeeVariant|null $chosen The variant chosen by the participant, if they choose
     * @return string|null an error message
     */
    public function setPaid(
        Project $project,
        Participation $participation,
        bool $paid,
        ?FeeVariant $chosen,
        bool $byOrganizer,
    ): ?string {
        $fee = $this->fee($project);
        $refusal = FeeRules::refusal($fee, $project->status, $participation);
        if ($refusal !== null || $fee === null) {
            return $refusal;
        }

        if (!$paid) {
            if (!$byOrganizer && !FeeRules::memberMayUnmark($participation)) {
                return $participation->paidAt === null
                    ? null
                    : \__(
                        'The organizers have already verified your payment. Please contact them.',
                        'orchestra-projects'
                    );
            }
            $this->participations->unmarkPaid($participation->id);

            return null;
        }
        if ($participation->paidAt !== null) {
            return null;
        }
        $variant = FeeRules::paidVariant($this->due($fee, $participation), $chosen);
        if ($variant === null) {
            return \__('Please choose which fee you paid.', 'orchestra-projects');
        }
        $this->participations->markPaid($participation->id, $variant);

        return null;
    }

    /**
     * Records that the organizers found the payment, or takes that back. Only for payments marked as
     * paid.
     */
    public function setVerified(Project $project, Participation $participation, bool $verified): ?string
    {
        $refusal = FeeRules::refusal($this->fee($project), $project->status, $participation);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($participation->paidAt === null) {
            return \__('Please mark the fee as paid first.', 'orchestra-projects');
        }
        $this->participations->setPaymentVerified($participation->id, $verified);

        return null;
    }
}
