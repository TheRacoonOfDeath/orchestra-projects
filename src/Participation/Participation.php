<?php

declare(strict_types=1);

namespace Orchestra\Projects\Participation;

use Orchestra\Projects\Fee\FeeVariant;

final class Participation
{
    public function __construct(
        public readonly int $id,
        public readonly int $projectId,
        /** null once the user has been deleted */
        public readonly ?int $userId,
        public readonly ParticipationStatus $status,
        /** When the member responded themselves (UTC, Y-m-d H:i:s) */
        public readonly ?string $respondedAt,
        /** Who changed the status last: the member or an organizer; null if nobody or deleted */
        public readonly ?int $changedBy = null,
        /** When the status was changed last (UTC, Y-m-d H:i:s) */
        public readonly ?string $changedAt = null,
        /** The member's comment, e.g. on which concerts they can play; for the member and organizers */
        public readonly ?string $memberComment = null,
        /** The organizers' note on the member's participation; only for organizers */
        public readonly ?string $organizerNote = null,
        /** The variant of the project fee, stored when it was marked as paid */
        public readonly ?FeeVariant $feeVariant = null,
        /** When the fee was marked as paid (UTC, Y-m-d H:i:s), by the member or an organizer */
        public readonly ?string $paidAt = null,
        /** When an organizer verified the payment (UTC, Y-m-d H:i:s) */
        public readonly ?string $paymentVerifiedAt = null,
    ) {
    }

    /**
     * Whether the record is part of the history: a decision (by the member or an organizer) or a
     * payment. A pending record without payment only exists because the project was opened.
     */
    public function isAnswered(): bool
    {
        return $this->status !== ParticipationStatus::Open || $this->paidAt !== null;
    }
}
