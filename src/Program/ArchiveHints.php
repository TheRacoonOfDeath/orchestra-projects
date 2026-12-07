<?php

declare(strict_types=1);

namespace Orchestra\Projects\Program;

use DateTimeImmutable;
use Orchestra\Library\LibraryService;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\Project\ProjectRepository;
use Orchestra\Projects\Ui\Dates;
use Orchestra\Projects\Ui\ProjectView;

/**
 * Tells those who maintain the library (orchestra-library 0.15) which pieces have not been in a
 * project's program for over a year, so they can archive them. Nothing is stored; it is derived
 * from the programs.
 */
final class ArchiveHints
{
    /** The filter of orchestra-library (`Piece\ArchiveHints::FILTER`). */
    public const FILTER = 'orchestra_library_archive_hints';

    public function __construct(
        private readonly ProgramRepository $program,
        private readonly ProjectRepository $projects,
        private readonly LibraryService $library,
    ) {
    }

    public function register(): void
    {
        \add_filter(self::FILTER, [$this, 'hints'], 10, 2);
    }

    /**
     * @internal Hooked to `orchestra_library_archive_hints`.
     */
    public function hints(mixed $hints, mixed $pieceIds): mixed
    {
        if (!\is_array($hints) || !\is_array($pieceIds) || !\current_user_can(Capabilities::PROJECT_READ)) {
            return $hints;
        }

        $pieces = [];
        foreach (\array_filter($pieceIds, \is_int(...)) as $pieceId) {
            $piece = $this->library->piece($pieceId);
            if ($piece !== null) {
                $pieces[$pieceId] = $piece->created;
            }
        }
        if ($pieces === []) {
            return $hints;
        }

        $projectIds = $this->program->projectIdsByPiece(\array_keys($pieces));
        $projects = [];
        foreach (\array_unique(\array_merge([], ...\array_values($projectIds))) as $projectId) {
            $projects[$projectId] = $this->projects->find($projectId);
        }

        foreach (self::among($pieces, $projectIds, \array_filter($projects), Dates::today()) as $pieceId => $last) {
            $project = $last['project'];
            if ($project === null) {
                $hints[$pieceId] = \sprintf(
                    /* translators: %s: date */
                    \__(
                        'Has not been in any project since it was added on %s. Consider archiving this piece.',
                        'orchestra-projects'
                    ),
                    Dates::format($last['date'])
                );
            } elseif (ProjectView::canSee($project)) {
                $hints[$pieceId] = \sprintf(
                    /* translators: 1: date, 2: project name */
                    \__(
                        'Last played in a project on %1$s (%2$s). Consider archiving this piece.',
                        'orchestra-projects'
                    ),
                    Dates::format($last['date']),
                    $project->title
                );
            } else {
                $hints[$pieceId] = \sprintf(
                    /* translators: %s: date */
                    \__('Last played in a project on %s. Consider archiving this piece.', 'orchestra-projects'),
                    Dates::format($last['date'])
                );
            }
        }

        return $hints;
    }

    /**
     * The pieces whose last project ended more than a year before today. A project counts with its
     * last day; one without dates counts as today until it is completed (drafts too: the piece is
     * planned) and is left out afterwards. Pieces that were never in a program count from the day
     * they were added.
     *
     * @param array<int, string|null> $pieces piece ID => the day the piece was added (Y-m-d), null if unknown
     * @param array<int, list<int>> $projectIds piece ID => IDs of the projects whose program contains it
     * @param array<int, Project> $projects project ID => project, for the projects that still exist
     * @param string $today Y-m-d
     * @return array<int, array{date: string, project: ?Project}> piece ID => the last day it was played
     *     and the project, or the day it was added and null
     */
    public static function among(array $pieces, array $projectIds, array $projects, string $today): array
    {
        $yearAgo = (new DateTimeImmutable($today))->modify('-1 year')->format('Y-m-d');
        $stale = [];
        foreach ($pieces as $pieceId => $created) {
            $last = null;
            foreach ($projectIds[$pieceId] ?? [] as $projectId) {
                $project = $projects[$projectId] ?? null;
                if ($project === null) {
                    continue;
                }
                $day = $project->lastDay() ?? ($project->status->active() ? $today : null);
                if ($day !== null && ($last === null || $day > $last['date'])) {
                    $last = ['date' => $day, 'project' => $project];
                }
            }

            $since = $last ?? ($created === null ? null : ['date' => $created, 'project' => null]);
            if ($since !== null && $since['date'] < $yearAgo) {
                $stale[$pieceId] = $since;
            }
        }

        return $stale;
    }
}
