<?php

declare(strict_types=1);

namespace Orchestra\Projects\Ui;

use Orchestra\Core\Ui\Form;
use Orchestra\Core\Ui\Html;
use Orchestra\Core\Ui\Redirect;
use Orchestra\Library\LibraryService;
use Orchestra\Library\Part\Part;
use Orchestra\Projects\Admin\Names;
use Orchestra\Projects\Assignment\Assignment;
use Orchestra\Projects\Assignment\AssignmentMatrix;
use Orchestra\Projects\Assignment\AssignmentRepository;
use Orchestra\Projects\Assignment\AssignmentService;
use Orchestra\Projects\Assignment\HistoryMark;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Export\AssignmentsPdfController;
use Orchestra\Projects\Participation\NewMembers;
use Orchestra\Projects\Participation\ParticipationRepository;
use Orchestra\Projects\Participation\ParticipationStatus;
use Orchestra\Projects\Program\ProgramRepository;
use Orchestra\Projects\Project\Project;
use Orchestra\Projects\ProjectsService;

/**
 * The parts of every piece in the program with their players; conductors assign members here.
 */
final class AssignmentsView
{
    /** `?orchestra_assignments_view=members` shows the assignments by member, read-only. */
    public const VIEW_PARAMETER = 'orchestra_assignments_view';
    public const VIEW_MEMBERS = 'members';
    /**
     * `?orchestra_piece=<id>` opens that piece, which is otherwise closed for conductors and
     * organizers: the forms of a piece return to it, so that it stays open after each change.
     */
    public const PIECE_PARAMETER = 'orchestra_piece';

    public function __construct(
        private readonly ProgramRepository $program,
        private readonly AssignmentRepository $assignments,
        private readonly AssignmentService $assignmentService,
        private readonly ParticipationRepository $participations,
        private readonly LibraryService $library,
        private readonly Names $names,
        private readonly ?PartChangesView $changes = null,
        private readonly ?NewMembers $newMembers = null,
    ) {
    }

    /**
     * Members see the assignments once the parts are assigned (status Parts assigned or Completed);
     * conductors and organizers, who make them, always.
     */
    public static function hiddenFromMembers(Project $project): bool
    {
        return !$project->status->assignmentsVisibleToMembers()
            && !\current_user_can(Capabilities::ASSIGNMENT_MANAGE);
    }

    /**
     * What members see instead of the assignments before the parts are assigned.
     */
    public static function notAssignedYet(): string
    {
        return \__('The parts have not been assigned yet.', 'orchestra-projects');
    }

    public function render(Project $project): string
    {
        if (self::hiddenFromMembers($project)) {
            return Html::empty(self::notAssignedYet());
        }

        $pieceIds = $this->program->pieceIds($project->id);
        if ($pieceIds === []) {
            return Html::empty(\__(
                'Add pieces to the program first. Their parts can then be assigned here.',
                'orchestra-projects'
            ));
        }

        $byMember = ($_GET[self::VIEW_PARAMETER] ?? null) === self::VIEW_MEMBERS;
        $html = '<div class="orchestra-toolbar">' . self::viewSwitch($byMember)
            . (AssignmentsPdfController::available() && AssignmentsPdfController::allowed()
                ? Form::link(
                    AssignmentsPdfController::url($project->id),
                    \__('Download PDF', 'orchestra-projects'),
                    'small'
                )
                : '')
            . '</div>';
        $changes = $this->changes?->render($project) ?? '';
        if (ProjectsService::reviewingPartChanges() && $changes !== '') {
            return $changes;
        }
        $html .= $changes;
        $editable = $project->status->assignmentsEditable() && \current_user_can(Capabilities::ASSIGNMENT_MANAGE);
        $manager = \current_user_can(Capabilities::ASSIGNMENT_MANAGE);
        if ($manager && !$project->status->assignmentsEditable()) {
            $html .= '<div class="orchestra-notice"><p>' . \esc_html__(
                'Assignments cannot be changed in drafts and completed projects.',
                'orchestra-projects'
            ) . '</p></div>';
        }

        $byPart = [];
        foreach ($this->assignments->forProject($project->id) as $assignment) {
            $byPart[$assignment->partId][] = $assignment;
        }
        $new = $this->assignmentService->newParts($project->id, $pieceIds);
        $players = [];
        foreach ($this->participations->forProject($project->id, ParticipationStatus::Accepted) as $participation) {
            if ($participation->userId !== null) {
                $players[$participation->userId] = $this->names->of($participation->userId);
            }
        }
        \asort($players, SORT_NATURAL | SORT_FLAG_CASE);
        // Who plays their first project: for conductors and organizers only.
        $newMembers = $this->newMembers !== null && \current_user_can(Capabilities::PARTICIPATION_READ_OTHERS)
            ? $this->newMembers->ids($project, \array_keys($players))
            : [];
        if ($byMember) {
            return $html . $this->matrix($project, $pieceIds, $players, $new, $newMembers);
        }
        if ($editable && $players === []) {
            $html .= '<div class="orchestra-notice orchestra-notice--warning"><p>'
                . \esc_html__('Nobody has accepted to participate yet.', 'orchestra-projects') . '</p></div>';
        }

        $lastParts = $editable ? \count($this->assignmentService->lastPartAssignments($project)) : 0;
        if ($lastParts > 0) {
            $html .= '<div class="orchestra-actions">' . ProjectForms::button(
                $project->id,
                'assign_last',
                \__('Assign the parts played last time', 'orchestra-projects'),
                [],
                null,
                'primary small'
            ) . '<span class="orchestra-muted">' . \esc_html(\sprintf(
                /* translators: %d: number of parts */
                \_n(
                    'Assigns %d part: members who are not assigned in a piece yet get the part they played last'
                        . ' time. Members who never played the piece are not assigned.',
                    'Assigns %d parts: members who are not assigned in a piece yet get the part they played last'
                        . ' time. Members who never played the piece are not assigned.',
                    $lastParts,
                    'orchestra-projects'
                ),
                $lastParts
            )) . '</span></div>';
        }

        // The columns of all pieces line up.
        $html .= '<div class="orchestra-aligned-tables orchestra-stack">';
        Assets::enqueue();
        // Those who assign see the pieces closed, members open.
        $requested = \is_numeric($_GET[self::PIECE_PARAMETER] ?? null) ? (int) $_GET[self::PIECE_PARAMETER] : 0;
        foreach ($pieceIds as $pieceId) {
            $open = !$manager || $pieceId === $requested;
            $html .= $this->piece(
                $project,
                $pieceId,
                $byPart,
                $players,
                $new,
                $newMembers,
                $editable,
                $open,
                $pieceIds
            );
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * "By piece" (the parts with their players, where assigning happens) or "By member".
     */
    private static function viewSwitch(bool $byMember): string
    {
        $url = Redirect::currentUrl();
        $link = static fn (string $href, string $label, bool $current): string => '<a class="orchestra-button small'
            . ($current ? ' orchestra-button--primary' : '') . '" href="' . \esc_url($href) . '"'
            . ($current ? ' aria-current="page"' : '') . '>' . \esc_html($label) . '</a>';

        return '<div class="orchestra-actions" role="group" aria-label="'
            . \esc_attr__('View', 'orchestra-projects') . '">'
            . $link(\remove_query_arg(self::VIEW_PARAMETER, $url), \__('By piece', 'orchestra-projects'), !$byMember)
            . $link(
                \add_query_arg(self::VIEW_PARAMETER, self::VIEW_MEMBERS, $url),
                \__('By member', 'orchestra-projects'),
                $byMember
            )
            . '</div>';
    }

    /**
     * The assignments by member: a row per member, a column per piece.
     *
     * @param list<int> $pieceIds
     * @param array<int, string> $players
     * @param array<int, true> $new
     * @param array<int, true> $newMembers user IDs of the members who play their first project
     */
    private function matrix(Project $project, array $pieceIds, array $players, array $new, array $newMembers): string
    {
        $partNames = [];
        $headings = [\__('Member', 'orchestra-projects')];
        foreach ($pieceIds as $pieceId) {
            $headings[] = $this->library->piece($pieceId)->title ?? '#' . $pieceId;
            foreach ($this->library->parts($pieceId) as $part) {
                $partNames[$part->id] = $part->name;
            }
        }
        $rows = AssignmentMatrix::rows(
            $players,
            $pieceIds,
            $this->assignments->forProject($project->id),
            $partNames,
            $new,
            fn (int $userId): string => $this->names->of($userId)
        );
        if ($rows === []) {
            return Html::empty(\__('Nobody has accepted to participate yet.', 'orchestra-projects'));
        }

        return Html::table($headings, \array_map(static fn (array $row): array => [
            '<strong>' . \esc_html($row['name']) . '</strong>'
                . (isset($newMembers[$row['userId']]) ? ' ' . Badges::newMember() : ''),
            ...\array_map(static fn (?array $cell): string => $cell === null
                ? '<span class="orchestra-muted">—</span>'
                : \esc_html($cell['part']) . ($cell['new'] ? ' ' . Badges::newPart() : ''), $row['cells']),
        ], $rows));
    }

    /**
     * @param array<int, list<Assignment>> $byPart
     * @param array<int, string> $players user ID => name of the accepted participants
     * @param array<int, true> $new IDs of the assignments to a part the member plays for the first time
     * @param array<int, true> $newMembers user IDs of the members who play their first project
     * @param list<int> $pieceIds the pieces of the program, whose assignments can be taken over
     */
    private function piece(
        Project $project,
        int $pieceId,
        array $byPart,
        array $players,
        array $new,
        array $newMembers,
        bool $editable,
        bool $open,
        array $pieceIds = [],
    ): string {
        $piece = $this->library->piece($pieceId);
        $parts = $this->library->parts($pieceId);
        $title = \esc_html($piece->title ?? '#' . $pieceId);
        if ($parts === []) {
            return self::disclosure($pieceId, $title, $open)
                . Html::empty(\__('The piece has no parts.', 'orchestra-projects')) . '</div></details>';
        }

        $partOf = [];
        foreach ($parts as $part) {
            foreach ($byPart[$part->id] ?? [] as $assignment) {
                $partOf[$assignment->userId ?? 0] = $part->name;
            }
        }
        // Accepted participants without a part in this piece.
        $unassigned = \array_diff_key($players, $partOf);
        if ($players !== []) {
            $title .= ' <span class="orchestra-muted">' . \esc_html(\sprintf(
                /* translators: 1: number of assigned members, 2: number of participating members */
                \_n(
                    '%1$d of %2$d member assigned',
                    '%1$d of %2$d members assigned',
                    \count($players),
                    'orchestra-projects'
                ),
                \count($players) - \count($unassigned),
                \count($players)
            )) . '</span>';
        }
        // The warning is for those who assign; members see the parts only.
        if ($editable && $unassigned !== []) {
            $title .= ' ' . Html::badge(
                \__('At least one member has not been assigned a part yet', 'orchestra-projects'),
                'warning'
            );
        }
        $html = self::disclosure($pieceId, $title, $open)
            . ($editable ? $this->copyForm($project, $pieceId, $pieceIds) : '');

        $headings = [\__('Part', 'orchestra-projects'), \__('Assigned', 'orchestra-projects')];
        if ($editable) {
            $headings[] = \__('Assign', 'orchestra-projects');
        }
        $rows = [];
        foreach ($parts as $part) {
            $assigned = $byPart[$part->id] ?? [];
            $row = ['<strong>' . \esc_html($part->name)
                . '</strong>', $this->assignedList($project, $part, $assigned, $new, $newMembers, $editable)];
            if ($editable) {
                $row[] = $this->assignForm($project, $part, $unassigned, $newMembers);
            }
            $rows[] = $row;
        }

        return $html . Html::table($headings, $rows) . '</div></details>';
    }

    /**
     * Opens a piece that can be closed and opened, with its title as the summary. Close it with
     * `</details>`.
     */
    private static function disclosure(int $pieceId, string $title, bool $open): string
    {
        return '<details class="orchestra-projects-piece" id="' . self::anchor($pieceId) . '"'
            . ($open ? ' open' : '') . '><summary><h3>' . $title . '</h3></summary>'
            . '<div class="orchestra-stack">';
    }

    private static function anchor(int $pieceId): string
    {
        return 'orchestra-piece-' . $pieceId;
    }

    /**
     * Where the forms of a piece return to: this page with the piece open, scrolled to it.
     *
     * @return array<string, string>
     */
    private static function returnTo(int $pieceId): array
    {
        $url = \add_query_arg(
            self::PIECE_PARAMETER,
            (string) $pieceId,
            \remove_query_arg(self::PIECE_PARAMETER, Redirect::currentUrl())
        );

        return [Redirect::FIELD => $url . '#' . self::anchor($pieceId)];
    }

    /**
     * "Take over the assignment" of another piece of the program: replaces the assignments of this
     * piece, matching the parts by their exact name.
     *
     * @param list<int> $pieceIds
     */
    private function copyForm(Project $project, int $pieceId, array $pieceIds): string
    {
        $options = '';
        foreach ($pieceIds as $id) {
            if ($id !== $pieceId) {
                $options .= '<option value="' . $id . '">'
                    . \esc_html($this->library->piece($id)->title ?? '#' . $id) . '</option>';
            }
        }
        if ($options === '') {
            return '';
        }
        $id = 'orchestra-projects-copy-' . $pieceId;

        return ProjectForms::open($project->id, 'copy_assignments', ['piece' => $pieceId] + self::returnTo($pieceId), [
            'class' => 'orchestra-actions',
        ])
            . '<label for="' . $id . '">' . \esc_html__('Take over the assignment of', 'orchestra-projects')
            . '</label><select id="' . $id . '" name="from" required style="width:auto">'
            . '<option value="">' . \esc_html__('Choose a piece', 'orchestra-projects') . '</option>' . $options
            . '</select><button type="submit" class="orchestra-button orchestra-button--small"'
            . ' data-orchestra-confirm="' . \esc_attr__(
                'Replace all assignments of this piece? Every member gets the part with the same name as their'
                    . ' part in the chosen piece; members whose part does not exist here are left without a part.',
                'orchestra-projects'
            ) . '">' . \esc_html__('Take over', 'orchestra-projects') . '</button></form>';
    }

    /**
     * "last" (green) for the part the member played last time, "earlier" (yellow) for a part they
     * played before that, in any other project, null if they never played it.
     *
     * @param list<HistoryMark> $history
     */
    private static function played(array $history): ?string
    {
        if (\in_array(HistoryMark::LastTime, $history, true)) {
            return 'last';
        }

        // Without "never played", the member played the part before.
        return \in_array(HistoryMark::Never, $history, true) ? null : 'earlier';
    }

    /**
     * @param list<Assignment> $assigned
     * @param array<int, true> $new IDs of the assignments to a part the member plays for the first time
     * @param array<int, true> $newMembers user IDs of the members who play their first project
     */
    private function assignedList(
        Project $project,
        Part $part,
        array $assigned,
        array $new,
        array $newMembers,
        bool $editable,
    ): string {
        if ($assigned === []) {
            return '<span class="orchestra-muted">—</span>';
        }

        // By name, like the PDF.
        \usort($assigned, fn (Assignment $a, Assignment $b): int => \strnatcasecmp(
            $this->names->of($a->userId),
            $this->names->of($b->userId)
        ));
        $items = '';
        $returnTo = self::returnTo($part->pieceId);
        foreach ($assigned as $assignment) {
            $name = $this->names->of($assignment->userId);
            // A quiet ×, red on hover; screen readers hear "Remove …".
            $remove = $editable
                ? ProjectForms::open($project->id, 'unassign', ['assignment' => $assignment->id] + $returnTo, [
                    'class' => 'orchestra-inline-form',
                ])
                . '<button type="submit" class="orchestra-button--link orchestra-projects-remove" title="'
                . \esc_attr__('Remove', 'orchestra-projects') . '" aria-label="' . \esc_attr(\sprintf(
                    /* translators: %s: member name */
                    \__('Remove %s', 'orchestra-projects'),
                    $name
                )) . '">×</button></form>'
                : '';
            $items .= '<li class="orchestra-actions"><span>' . \esc_html($name)
                . (isset($newMembers[$assignment->userId ?? 0]) ? ' ' . Badges::newMember() : '')
                . (isset($new[$assignment->id]) ? ' ' . Badges::newPart() : '')
                . '</span>' . $remove . '</li>';
        }

        return '<ul class="orchestra-projects-assigned">' . $items . '</ul>';
    }

    /**
     * @param array<int, string> $candidates user ID => name of the accepted participants without a part in
     *     this piece; members who play another part are moved by removing them there first
     * @param array<int, true> $newMembers user IDs of the members who play their first project
     */
    private function assignForm(Project $project, Part $part, array $candidates, array $newMembers): string
    {
        if ($candidates === []) {
            return '<span class="orchestra-muted">—</span>';
        }

        $marks = \current_user_can(Capabilities::ASSIGNMENT_HISTORY_READ)
            ? $this->assignmentService->historyMarks($project, $part, \array_keys($candidates))
            : [];
        if ($marks !== []) {
            Assets::enqueue();
        }

        // With the history, grouped into green, yellow and the others; by name within each group.
        \asort($candidates, \SORT_NATURAL | \SORT_FLAG_CASE);
        $groups = ['last' => '', 'earlier' => '', 'never' => ''];
        foreach ($candidates as $userId => $name) {
            $history = $marks[$userId] ?? [];
            $state = $marks === [] ? null : self::played($history);
            // The group heading says whether it was last time, before or never; "completed" is only read out.
            $notes = \in_array(HistoryMark::Completed, $history, true) ? HistoryMark::Completed->label() : '';
            $groups[$state ?? 'never'] .= '<label class="orchestra-checkbox'
                . ($state === null ? '' : ' orchestra-projects-played orchestra-projects-played--' . $state) . '">'
                . '<input type="checkbox" name="users[]" value="' . $userId . '"'
                . ($history === [] ? '' : ' data-history="' . \esc_attr(\implode(' ', \array_map(
                    static fn (HistoryMark $mark): string => $mark->value,
                    $history
                ))) . '"')
                . '> <span>' . \esc_html($name)
                . ($notes === '' ? '' : '<span class="screen-reader-text"> — ' . \esc_html($notes) . '</span>')
                . (isset($newMembers[$userId]) ? ' ' . Badges::newMember() : '')
                . '</span></label>';
        }

        $boxes = '';
        if ($marks === []) {
            $boxes = $groups['never'];
        } else {
            // Empty groups are left out; a single one keeps its heading as a reminder of the history.
            $labels = [
                'last' => \__('Played last time', 'orchestra-projects'),
                'earlier' => \__('Played before', 'orchestra-projects'),
                'never' => \__('Never played', 'orchestra-projects'),
            ];
            foreach ($groups as $state => $group) {
                if ($group !== '') {
                    $headingId = 'orchestra-projects-history-' . $part->id . '-' . $state;
                    $boxes .= '<div class="orchestra-checklist orchestra-projects-history-group" role="group"'
                        . ' aria-labelledby="' . $headingId . '"><span id="' . $headingId
                        . '" class="orchestra-projects-history-heading">' . \esc_html($labels[$state]) . '</span>'
                        . $group . '</div>';
                }
            }
        }

        return '<details class="orchestra-disclosure"><summary>' . \esc_html__('Assign members', 'orchestra-projects')
            . ' <span class="orchestra-muted">(' . \count($candidates) . ')</span></summary>'
            . ProjectForms::open(
                $project->id,
                'assign',
                ['part' => $part->id] + self::returnTo($part->pieceId),
                ['class' => 'orchestra-stack']
            )
            . '<div class="orchestra-checklist" id="orchestra-projects-part-' . $part->id . '" role="group"'
            . ' aria-label="' . \esc_attr__('Members', 'orchestra-projects') . '">' . $boxes . '</div>'
            . Form::submit(\__('Assign', 'orchestra-projects'), 'primary small') . '</form></details>';
    }
}
