<?php

declare(strict_types=1);

namespace Orchestra\Projects\Ui;

use Closure;
use Orchestra\Core\Ui\Form;
use Orchestra\Core\Ui\Html;
use Orchestra\Library\Capabilities as LibraryCapabilities;
use Orchestra\Library\LibraryService;
use Orchestra\Library\Piece\Duration;
use Orchestra\Library\Piece\Piece;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Program\ProgramDuration;
use Orchestra\Projects\Program\ProgramRepository;
use Orchestra\Projects\Program\ProgramService;
use Orchestra\Projects\Project\Project;

/**
 * The program of a project: read-only for members, editable for conductors and organizers. Those
 * who maintain the library open a piece's editor by its title, which leads back to the program.
 */
final class ProgramView
{
    public function __construct(
        private readonly ProgramRepository $program,
        private readonly ProgramService $programService,
        private readonly LibraryService $library,
    ) {
    }

    /**
     * The ordered program for everyone.
     */
    public function list(Project $project, ProjectUrls $urls): string
    {
        $title = $this->titles($project, $urls);
        $items = '';
        $pieces = [];
        foreach ($this->program->pieceIds($project->id) as $pieceId) {
            $piece = $this->library->piece($pieceId);
            if ($piece !== null) {
                $pieces[] = $piece;
                $items .= '<li>' . $title($piece)
                    . ($piece->composer === '' ? '' : '<span class="orchestra-muted">' . \esc_html($piece->composer)
                    . '</span>')
                    . ($piece->duration === null ? '' : '<span class="orchestra-muted" style="margin-left:auto">'
                    . \esc_html(Duration::format($piece->duration)) . '</span>')
                    . '</li>';
            }
        }

        return $items === ''
            ? '<p class="orchestra-muted">'
                . \esc_html__(
                    'The program has not been published yet. The pieces appear here once the conductors have'
                        . ' chosen them.',
                    'orchestra-projects'
                ) . '</p>'
            : '<ol class="orchestra-program">' . $items . '</ol>' . self::total(ProgramDuration::of($pieces));
    }

    public function manage(Project $project, ProjectUrls $urls): string
    {
        $title = $this->titles($project, $urls);
        $pieceIds = $this->program->pieceIds($project->id);
        $editable = $project->status->programEditable() && \current_user_can(Capabilities::PROGRAM_MANAGE);
        $html = '';
        if (!$project->status->programEditable()) {
            $html .= '<div class="orchestra-notice"><p>'
                . \esc_html__('The program of a completed project cannot be changed.', 'orchestra-projects')
                . '</p></div>';
        }

        $rows = [];
        $pieces = [];
        $last = \count($pieceIds) - 1;
        foreach ($pieceIds as $index => $pieceId) {
            $piece = $this->library->piece($pieceId);
            if ($piece !== null) {
                $pieces[] = $piece;
            }
            $assignments = $this->programService->assignmentCount($project->id, $pieceId);
            $row = [
                (string) ($index + 1),
                ($piece === null ? '<strong>#' . $pieceId . '</strong>' : $title($piece))
                    . ($piece?->archived === true ? ' '
                    . Html::badge(\__('archived', 'orchestra-projects'), 'warning') : ''),
                \esc_html($piece->composer ?? ''),
                $piece?->duration === null ? '–' : \esc_html(Duration::format($piece->duration)),
                (string) \count($this->library->parts($pieceId)),
                (string) $assignments,
            ];
            if ($editable) {
                $actions = '';
                if ($index > 0) {
                    $actions .= ProjectForms::button($project->id, 'program_up', '↑', ['piece' => $pieceId]);
                }
                if ($index < $last) {
                    $actions .= ProjectForms::button($project->id, 'program_down', '↓', ['piece' => $pieceId]);
                }
                $confirm = $assignments === 0
                    ? \__('Remove the piece from the program?', 'orchestra-projects')
                    : \sprintf(
                        /* translators: %d: number of assignments */
                        \__('Remove the piece? Its %d assignments will be removed.', 'orchestra-projects'),
                        $assignments
                    );
                $actions .= ProjectForms::button(
                    $project->id,
                    'program_remove',
                    \__('Remove', 'orchestra-projects'),
                    ['piece' => $pieceId, 'confirm' => 1],
                    $confirm,
                    'small danger'
                );
                $row[] = '<div class="orchestra-actions">' . $actions . '</div>';
            }
            $rows[] = $row;
        }

        $headings = [
            '#',
            \__('Piece', 'orchestra-projects'),
            \__('Composer', 'orchestra-projects'),
            \__('Duration', 'orchestra-projects'),
            \__('Parts', 'orchestra-projects'),
            \__('Assignments', 'orchestra-projects'),
        ];
        if ($editable) {
            $headings[] = '';
        }
        $html .= Html::table($headings, $rows, \__('The program is empty.', 'orchestra-projects'))
            . self::total(ProgramDuration::of($pieces));

        return $editable ? $html . $this->addForm($project, $pieceIds) : $html;
    }

    /**
     * The title of a piece, linked to its editor in the library for those who maintain the library.
     *
     * @return Closure(Piece): string
     */
    private function titles(Project $project, ProjectUrls $urls): Closure
    {
        $editable = \current_user_can(LibraryCapabilities::PIECE_EDIT);
        $back = $urls->project($project->id, ProjectView::PROGRAM);

        return function (Piece $piece) use ($editable, $back, $project): string {
            $title = '<strong>' . \esc_html($piece->title) . '</strong>';
            $url = $editable ? $this->library->pieceEditUrl($piece->id, $back, $project->title) : null;

            return $url === null ? $title : '<a href="' . \esc_url($url) . '">' . $title . '</a>';
        };
    }

    /**
     * "Total: 42:30 (2 pieces without duration)", or nothing if no piece has a duration.
     */
    private static function total(ProgramDuration $total): string
    {
        if (!$total->known()) {
            return '';
        }

        return '<p class="orchestra-program-total"><strong>' . \esc_html(\sprintf(
            /* translators: %s: total duration, e.g. 42:30 */
            \__('Total: %s', 'orchestra-projects'),
            Duration::format($total->seconds)
        )) . '</strong>' . ($total->missing === 0 ? '' : ' <span class="orchestra-muted">' . \esc_html(\sprintf(
            /* translators: %d: number of pieces in the program without a duration */
            \_n('(%d piece without duration)', '(%d pieces without duration)', $total->missing, 'orchestra-projects'),
            $total->missing
        )) . '</span>') . '</p>';
    }

    /**
     * @param list<int> $pieceIds
     */
    private function addForm(Project $project, array $pieceIds): string
    {
        $available = \array_values(\array_filter(
            $this->library->searchPieces('', false, 1000),
            static fn (Piece $piece): bool => !\in_array($piece->id, $pieceIds, true)
        ));
        if ($available === []) {
            return '<p class="orchestra-muted">'
                . \esc_html__('All pieces of the library are in the program.', 'orchestra-projects') . '</p>';
        }

        $options = '';
        foreach ($available as $piece) {
            $label = $piece->composer === '' ? $piece->title : $piece->title . ' (' . $piece->composer . ')';
            $options .= '<option value="' . $piece->id . '">' . \esc_html($label) . '</option>';
        }

        return '<div class="orchestra-card">'
            . ProjectForms::open($project->id, 'program_add', [], ['class' => 'orchestra-form'])
            . Html::field(
                'orchestra-projects-piece',
                \__('Add a piece', 'orchestra-projects'),
                '<select id="orchestra-projects-piece" name="piece">' . $options . '</select>'
            )
            . '<div class="orchestra-actions">' . Form::submit(\__('Add to program', 'orchestra-projects'), 'primary')
            . '</div></form></div>';
    }
}
