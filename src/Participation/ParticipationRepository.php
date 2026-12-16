<?php

declare(strict_types=1);

namespace Orchestra\Projects\Participation;

use Orchestra\Projects\Database\Row;
use Orchestra\Projects\Database\Schema;
use Orchestra\Projects\Fee\FeeVariant;
use wpdb;

final class ParticipationRepository
{
    public function __construct(private readonly wpdb $wpdb, private readonly Schema $schema)
    {
    }

    public function find(int $participationId): ?Participation
    {
        $row = $this->wpdb->get_row(
            $this->wpdb->prepare(
                'SELECT * FROM %i WHERE id = %d',
                $this->schema->participationTable(),
                $participationId
            ),
            ARRAY_A
        );

        return \is_array($row) ? self::hydrate($row) : null;
    }

    public function findFor(int $projectId, int $userId): ?Participation
    {
        $row = $this->wpdb->get_row(
            $this->wpdb->prepare(
                'SELECT * FROM %i WHERE project_id = %d AND user_id = %d',
                $this->schema->participationTable(),
                $projectId,
                $userId
            ),
            ARRAY_A
        );

        return \is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * @return list<Participation>
     */
    public function forProject(int $projectId, ?ParticipationStatus $status = null): array
    {
        $rows = Row::all($this->wpdb->get_results(
            $this->wpdb->prepare(
                'SELECT * FROM %i WHERE project_id = %d ORDER BY id',
                $this->schema->participationTable(),
                $projectId
            ),
            ARRAY_A
        ));
        $participations = \array_map(self::hydrate(...), $rows);

        return $status === null
            ? $participations
            : \array_values(\array_filter(
                $participations,
                static fn (Participation $p): bool => $p->status === $status
            ));
    }

    /**
     * @return list<Participation>
     */
    public function forUser(int $userId): array
    {
        $rows = Row::all($this->wpdb->get_results(
            $this->wpdb->prepare(
                'SELECT * FROM %i WHERE user_id = %d ORDER BY id',
                $this->schema->participationTable(),
                $userId
            ),
            ARRAY_A
        ));

        return \array_map(self::hydrate(...), $rows);
    }

    /**
     * The accepted participations of the users, in any project.
     *
     * @param list<int> $userIds
     * @return list<Participation>
     */
    public function acceptedForUsers(array $userIds): array
    {
        $userIds = \array_values(\array_unique(\array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($userIds === []) {
            return [];
        }

        $rows = Row::all($this->wpdb->get_results(
            $this->wpdb->prepare(
                'SELECT * FROM %i WHERE status = %s AND user_id IN ('
                    . \implode(', ', \array_fill(0, \count($userIds), '%d')) . ') ORDER BY id',
                $this->schema->participationTable(),
                ParticipationStatus::Accepted->value,
                ...$userIds
            ),
            ARRAY_A
        ));

        return \array_map(self::hydrate(...), $rows);
    }

    /**
     * Creates Open records for the users who have none for the project yet.
     *
     * @param list<int> $userIds
     * @return int number of created records
     */
    public function createMissing(int $projectId, array $userIds): int
    {
        $existing = \array_flip(\array_map(
            static fn (Participation $p): int => $p->userId ?? 0,
            $this->forProject($projectId)
        ));

        $created = 0;
        foreach (\array_unique($userIds) as $userId) {
            if ($userId <= 0 || isset($existing[$userId])) {
                continue;
            }
            $this->wpdb->insert(
                $this->schema->participationTable(),
                ['project_id' => $projectId, 'user_id' => $userId, 'status' => ParticipationStatus::Open->value],
                ['%d', '%d', '%s']
            );
            $created++;
        }

        return $created;
    }

    /**
     * Creates an accepted record without a response, for staff who play (see
     * {@see StaffParticipation}). The caller checks that the user has none yet.
     */
    public function createAccepted(int $projectId, int $userId, int $changedBy): void
    {
        $this->wpdb->insert(
            $this->schema->participationTable(),
            [
                'project_id' => $projectId,
                'user_id' => $userId,
                'status' => ParticipationStatus::Accepted->value,
                'changed_by' => $changedBy,
                'changed_at' => \current_time('mysql', true),
            ],
            ['%d', '%d', '%s', '%d', '%s']
        );
    }

    /**
     * Deletes a record and the answers to the project questions that belong to it, as if the user
     * had never been asked. Only for records that are no history (see {@see StaffParticipation}).
     */
    public function delete(Participation $participation): void
    {
        $this->wpdb->delete($this->schema->participationTable(), ['id' => $participation->id], ['%d']);
        if ($participation->userId !== null) {
            $this->wpdb->delete(
                $this->schema->answersTable(),
                ['project_id' => $participation->projectId, 'user_id' => $participation->userId],
                ['%d', '%d']
            );
        }
    }

    public function setStatus(int $participationId, ParticipationStatus $status, int $changedBy, bool $isResponse): void
    {
        $now = \current_time('mysql', true);
        $data = ['status' => $status->value, 'changed_by' => $changedBy, 'changed_at' => $now];
        if ($isResponse) {
            $data['responded_at'] = $now;
        }

        $this->wpdb->update($this->schema->participationTable(), $data, ['id' => $participationId]);
    }

    public function setMemberComment(int $participationId, ?string $comment): void
    {
        $this->wpdb->update(
            $this->schema->participationTable(),
            ['member_comment' => $comment],
            ['id' => $participationId]
        );
    }

    public function setOrganizerNote(int $participationId, ?string $note): void
    {
        $this->wpdb->update(
            $this->schema->participationTable(),
            ['organizer_note' => $note],
            ['id' => $participationId]
        );
    }

    public function markPaid(int $participationId, FeeVariant $variant): void
    {
        $this->wpdb->update(
            $this->schema->participationTable(),
            ['fee_variant' => $variant->value, 'paid_at' => \current_time('mysql', true)],
            ['id' => $participationId]
        );
    }

    /**
     * Takes back that the fee was paid, and its verification.
     */
    public function unmarkPaid(int $participationId): void
    {
        $this->wpdb->update(
            $this->schema->participationTable(),
            ['fee_variant' => null, 'paid_at' => null, 'payment_verified_at' => null],
            ['id' => $participationId]
        );
    }

    public function setPaymentVerified(int $participationId, bool $verified): void
    {
        $this->wpdb->update(
            $this->schema->participationTable(),
            ['payment_verified_at' => $verified ? \current_time('mysql', true) : null],
            ['id' => $participationId]
        );
    }

    public function deleteForProject(int $projectId): void
    {
        $this->wpdb->delete($this->schema->participationTable(), ['project_id' => $projectId]);
    }

    /**
     * Deletes the user's pending records without payment, which are not history (see
     * {@see Participation::isAnswered()}).
     */
    public function deleteUnansweredForUser(int $userId): void
    {
        $this->execute($this->wpdb->prepare(
            'DELETE FROM %i WHERE user_id = %d AND status = %s AND paid_at IS NULL',
            $this->schema->participationTable(),
            $userId,
            ParticipationStatus::Open->value
        ));
    }

    /**
     * Keeps the records for the history but removes the reference to the user, and the comment and
     * note about them, which are personal.
     */
    public function anonymizeUser(int $userId): void
    {
        $this->execute($this->wpdb->prepare(
            'UPDATE %i SET user_id = NULL, member_comment = NULL, organizer_note = NULL WHERE user_id = %d',
            $this->schema->participationTable(),
            $userId
        ));
        $this->forgetChanger($userId);
    }

    /**
     * @param array<mixed> $row
     */
    private static function hydrate(array $row): Participation
    {
        return new Participation(
            Row::int($row, 'id'),
            Row::int($row, 'project_id'),
            Row::nullableInt($row, 'user_id'),
            ParticipationStatus::tryFrom(Row::string($row, 'status')) ?? ParticipationStatus::Open,
            ($row['responded_at'] ?? null) === null ? null : Row::string($row, 'responded_at'),
            Row::nullableInt($row, 'changed_by'),
            ($row['changed_at'] ?? null) === null ? null : Row::string($row, 'changed_at'),
            ($row['member_comment'] ?? null) === null ? null : Row::string($row, 'member_comment'),
            ($row['organizer_note'] ?? null) === null ? null : Row::string($row, 'organizer_note'),
            FeeVariant::tryFrom(\is_string($row['fee_variant'] ?? null) ? $row['fee_variant'] : ''),
            ($row['paid_at'] ?? null) === null ? null : Row::string($row, 'paid_at'),
            ($row['payment_verified_at'] ?? null) === null ? null : Row::string($row, 'payment_verified_at'),
        );
    }

    /**
     * Deletes the member's comments and the organizers' notes about the member; the decisions stay.
     *
     * @return int the number of participations that had a comment or note
     */
    public function clearTextsOf(int $userId): int
    {
        $query = $this->wpdb->prepare(
            'UPDATE %i SET member_comment = NULL, organizer_note = NULL'
                . ' WHERE user_id = %d AND (member_comment IS NOT NULL OR organizer_note IS NOT NULL)',
            $this->schema->participationTable(),
            $userId
        );
        $changed = $query === null ? 0 : $this->wpdb->query($query);

        return \is_int($changed) ? $changed : 0;
    }

    /**
     * Removes the user as the one who changed others' decisions; the decisions stay.
     */
    public function forgetChanger(int $userId): void
    {
        $this->execute($this->wpdb->prepare(
            'UPDATE %i SET changed_by = NULL WHERE changed_by = %d',
            $this->schema->participationTable(),
            $userId
        ));
    }

    private function execute(?string $query): void
    {
        if ($query !== null) {
            $this->wpdb->query($query);
        }
    }
}
