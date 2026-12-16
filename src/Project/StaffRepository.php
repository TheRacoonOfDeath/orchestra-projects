<?php

declare(strict_types=1);

namespace Orchestra\Projects\Project;

use Orchestra\Projects\Database\Row;
use Orchestra\Projects\Database\Schema;
use wpdb;

/**
 * The conductors and organizers who run a project, and whether each of them plays in it. Staff who
 * play are accepted right away once the project is open; staff who don't play are not asked (see
 * {@see \Orchestra\Projects\Participation\StaffParticipation}). Permissions are global.
 */
final class StaffRepository
{
    public const CONDUCTOR = 'conductor';
    public const ORGANIZER = 'organizer';

    public function __construct(private readonly wpdb $wpdb, private readonly Schema $schema)
    {
    }

    /**
     * @return list<int>
     */
    public function userIds(int $projectId, string $role): array
    {
        $rows = Row::all($this->wpdb->get_results(
            $this->wpdb->prepare(
                'SELECT user_id FROM %i WHERE project_id = %d AND role = %s ORDER BY id',
                $this->schema->staffTable(),
                $projectId,
                $role
            ),
            ARRAY_A
        ));

        return \array_map(static fn (array $row): int => Row::int($row, 'user_id'), $rows);
    }

    /**
     * @return list<int> the staff of the project (both roles) who play in it
     */
    public function playingIds(int $projectId): array
    {
        return $this->idsByPlaying($projectId, true);
    }

    /**
     * @return list<int> the staff of the project (both roles) who don't play in it
     */
    public function notPlayingIds(int $projectId): array
    {
        return $this->idsByPlaying($projectId, false);
    }

    /**
     * @param list<int> $userIds
     * @param list<int> $playingIds the users among them who play in the project
     */
    public function replace(int $projectId, string $role, array $userIds, array $playingIds = []): void
    {
        $this->wpdb->delete($this->schema->staffTable(), ['project_id' => $projectId, 'role' => $role]);
        foreach (\array_unique($userIds) as $userId) {
            $this->wpdb->insert(
                $this->schema->staffTable(),
                [
                    'project_id' => $projectId,
                    'user_id' => $userId,
                    'role' => $role,
                    'plays' => \in_array($userId, $playingIds, true) ? 1 : 0,
                ],
                ['%d', '%d', '%s', '%d']
            );
        }
    }

    /**
     * The projects the users run, in any project and role.
     *
     * @param list<int> $userIds
     * @return array<int, list<int>> user ID => project IDs
     */
    public function projectIdsForUsers(array $userIds): array
    {
        $userIds = \array_values(\array_unique(\array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($userIds === []) {
            return [];
        }

        $rows = Row::all($this->wpdb->get_results(
            $this->wpdb->prepare(
                'SELECT user_id, project_id FROM %i WHERE user_id IN ('
                    . \implode(', ', \array_fill(0, \count($userIds), '%d')) . ') ORDER BY id',
                $this->schema->staffTable(),
                ...$userIds
            ),
            ARRAY_A
        ));

        $projectIds = [];
        foreach ($rows as $row) {
            $projectIds[Row::int($row, 'user_id')][] = Row::int($row, 'project_id');
        }

        return $projectIds;
    }

    /**
     * @return list<int>
     */
    private function idsByPlaying(int $projectId, bool $plays): array
    {
        $rows = Row::all($this->wpdb->get_results(
            $this->wpdb->prepare(
                'SELECT user_id FROM %i WHERE project_id = %d AND plays = %d ORDER BY id',
                $this->schema->staffTable(),
                $projectId,
                $plays ? 1 : 0
            ),
            ARRAY_A
        ));

        $ids = \array_map(static fn (array $row): int => Row::int($row, 'user_id'), $rows);

        return \array_values(\array_unique($ids));
    }

    public function deleteForProject(int $projectId): void
    {
        $this->wpdb->delete($this->schema->staffTable(), ['project_id' => $projectId]);
    }

    /**
     * @return list<array{projectId: int, role: string, plays: bool}> the projects the user runs
     */
    public function forUser(int $userId): array
    {
        $rows = Row::all($this->wpdb->get_results(
            $this->wpdb->prepare(
                'SELECT project_id, role, plays FROM %i WHERE user_id = %d ORDER BY id',
                $this->schema->staffTable(),
                $userId
            ),
            ARRAY_A
        ));

        return \array_map(
            static fn (array $row): array => [
                'projectId' => Row::int($row, 'project_id'),
                'role' => Row::string($row, 'role'),
                'plays' => Row::int($row, 'plays') === 1,
            ],
            $rows
        );
    }

    /**
     * @return int the number of deleted rows
     */
    public function deleteForUser(int $userId): int
    {
        $deleted = $this->wpdb->delete($this->schema->staffTable(), ['user_id' => $userId]);

        return \is_int($deleted) ? $deleted : 0;
    }
}
