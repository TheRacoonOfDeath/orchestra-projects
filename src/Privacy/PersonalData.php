<?php

declare(strict_types=1);

namespace Orchestra\Projects\Privacy;

use Orchestra\Library\LibraryService;
use Orchestra\Projects\Assignment\AssignmentRepository;
use Orchestra\Projects\Assignment\InformedRepository;
use Orchestra\Projects\Fee\FeeRepository;
use Orchestra\Projects\Fee\Money;
use Orchestra\Projects\Field\AnswerRepository;
use Orchestra\Projects\Field\ProjectFields;
use Orchestra\Projects\Participation\Participation;
use Orchestra\Projects\Participation\ParticipationRepository;
use Orchestra\Projects\Project\ProjectRepository;
use Orchestra\Projects\Project\StaffRepository;
use WP_User;

/**
 * Connects participation, assignments and the projects people run to the WordPress privacy tools.
 *
 * The decisions, the payments of project fees and the assigned parts are the orchestra's history and
 * its proof of payment, so the eraser keeps them; when
 * the account is deleted they are anonymized ({@see \Orchestra\Projects\Project\ProjectCleanup::anonymizeUser()}).
 * Everything else about the person is erased: comments and notes, answers to the project fields,
 * being named as conductor or organizer of projects, who changed decisions or made assignments, and
 * changed parts not yet reported.
 */
final class PersonalData
{
    private const ID = 'orchestra-projects';

    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly ParticipationRepository $participations,
        private readonly AssignmentRepository $assignments,
        private readonly LibraryService $library,
        private readonly StaffRepository $staff,
        private readonly InformedRepository $informed,
        private readonly AnswerRepository $answers,
        private readonly ProjectFields $fields,
        private readonly FeeRepository $fees,
    ) {
    }

    public function register(): void
    {
        \add_filter('wp_privacy_personal_data_exporters', [$this, 'addExporter']);
        \add_filter('wp_privacy_personal_data_erasers', [$this, 'addEraser']);
        \add_action('admin_init', [$this, 'addPolicyText']);
    }

    /**
     * @internal Hooked to `wp_privacy_personal_data_exporters`.
     * @param array<mixed> $exporters
     * @return array<mixed>
     */
    public function addExporter(array $exporters): array
    {
        $exporters[self::ID] = [
            'exporter_friendly_name' => \__('Orchestra projects', 'orchestra-projects'),
            'callback' => [$this, 'export'],
        ];

        return $exporters;
    }

    /**
     * @internal Hooked to `wp_privacy_personal_data_erasers`.
     * @param array<mixed> $erasers
     * @return array<mixed>
     */
    public function addEraser(array $erasers): array
    {
        $erasers[self::ID] = [
            'eraser_friendly_name' => \__('Orchestra projects', 'orchestra-projects'),
            'callback' => [$this, 'erase'],
        ];

        return $erasers;
    }

    /**
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public function export(string $email, int $page = 1): array
    {
        $user = \get_user_by('email', $email);
        if (!$user instanceof WP_User) {
            return ['data' => [], 'done' => true];
        }

        $data = [];
        foreach ($this->participations->forUser($user->ID) as $participation) {
            $data[] = [
                'group_id' => self::ID . '-participation',
                'group_label' => \__('Project participation', 'orchestra-projects'),
                'item_id' => 'orchestra-participation-' . $participation->id,
                'data' => [
                    [
                        'name' => \__('Project', 'orchestra-projects'),
                        'value' => $this->projectName($participation->projectId),
                    ],
                    ['name' => \__('Participation', 'orchestra-projects'), 'value' => $participation->status->label()],
                    ['name' => \__('Responded', 'orchestra-projects'), 'value' => $participation->respondedAt ?? ''],
                    [
                        'name' => \__('Last changed', 'orchestra-projects'),
                        'value' => $participation->changedAt ?? '',
                    ],
                    [
                        'name' => \__('Your comment', 'orchestra-projects'),
                        'value' => $participation->memberComment ?? '',
                    ],
                    // Not shown to the member on the site, but data about them.
                    [
                        'name' => \__('Organizer note', 'orchestra-projects'),
                        'value' => $participation->organizerNote ?? '',
                    ],
                    ...$this->payment($participation),
                ],
            ];
        }
        foreach ($this->assignments->forUser($user->ID) as $assignment) {
            $data[] = [
                'group_id' => self::ID . '-assignments',
                'group_label' => \__('Assigned parts', 'orchestra-projects'),
                'item_id' => 'orchestra-assignment-' . $assignment->id,
                'data' => [
                    [
                        'name' => \__('Project', 'orchestra-projects'),
                        'value' => $this->projectName($assignment->projectId),
                    ],
                    [
                        'name' => \__('Piece', 'orchestra-projects'),
                        'value' => $this->library->piece($assignment->pieceId)->title ?? '',
                    ],
                    [
                        'name' => \__('Part', 'orchestra-projects'),
                        'value' => $this->library->part($assignment->partId)->name ?? '',
                    ],
                ],
            ];
        }

        $labels = [];
        foreach ($this->fields->all() as $field) {
            $labels[$field->id] = $field;
        }
        foreach ($this->answers->forUser($user->ID) as $projectId => $answers) {
            $items = [['name' => \__('Project', 'orchestra-projects'), 'value' => $this->projectName($projectId)]];
            foreach ($answers as $fieldId => $answer) {
                $field = $labels[$fieldId] ?? null;
                $items[] = [
                    'name' => $field->label ?? $fieldId,
                    'value' => $field === null ? $answer : $field->display($answer),
                ];
            }
            $data[] = [
                'group_id' => self::ID . '-answers',
                'group_label' => \__('Answers to project questions', 'orchestra-projects'),
                'item_id' => 'orchestra-answers-' . $projectId,
                'data' => $items,
            ];
        }

        foreach ($this->staff->forUser($user->ID) as $index => $staff) {
            $data[] = [
                'group_id' => self::ID . '-staff',
                'group_label' => \__('Projects you run', 'orchestra-projects'),
                'item_id' => 'orchestra-staff-' . $user->ID . '-' . $index,
                'data' => [
                    [
                        'name' => \__('Project', 'orchestra-projects'),
                        'value' => $this->projectName($staff['projectId']),
                    ],
                    [
                        'name' => \__('Role', 'orchestra-projects'),
                        'value' => $staff['role'] === StaffRepository::CONDUCTOR
                            ? \__('Conductor', 'orchestra-projects')
                            : \__('Organizer', 'orchestra-projects'),
                    ],
                    [
                        'name' => \__('Plays', 'orchestra-projects'),
                        'value' => $staff['plays'] ? \__('Yes', 'orchestra-projects') : \__('No', 'orchestra-projects'),
                    ],
                ],
            ];
        }

        return ['data' => $data, 'done' => true];
    }

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public function erase(string $email, int $page = 1): array
    {
        $user = \get_user_by('email', $email);
        if (!$user instanceof WP_User) {
            return ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        }

        $removed = $this->participations->clearTextsOf($user->ID)
            + $this->staff->deleteForUser($user->ID)
            + $this->informed->deleteForUser($user->ID)
            + $this->answers->deleteForUser($user->ID);
        $this->participations->forgetChanger($user->ID);
        $this->assignments->forgetCreator($user->ID);
        $retained = $this->participations->forUser($user->ID) !== [] || $this->assignments->forUser($user->ID) !== [];

        return [
            'items_removed' => $removed > 0,
            'items_retained' => $retained,
            'messages' => $retained
                ? [\__(
                    'Participation, payments of project fees and assigned parts are kept as history and proof of'
                        . ' payment, and anonymized when the account is deleted.',
                    'orchestra-projects'
                )]
                : [],
            'done' => true,
        ];
    }

    /**
     * @internal Hooked to `admin_init`.
     */
    public function addPolicyText(): void
    {
        if (!\function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        $paragraphs = [
            [
                \__('For each project, we store whether members accepted or declined.', 'orchestra-projects'),
                \__(
                    'Everyone who can see a project sees the names of those who accepted; who declined or has not'
                        . ' responded yet is only visible to conductors and organizers.',
                    'orchestra-projects'
                ),
                \__(
                    'For each project, we store which conductors and organizers run it and whether they play in'
                        . ' it; their names are shown on the project page.',
                    'orchestra-projects'
                ),
                \__(
                    'Members can add a comment for the organizers, and organizers can add a note; only organizers'
                        . ' see them on the website.',
                    'orchestra-projects'
                ),
                \__(
                    'Projects can ask the members who accepted a few questions, e.g. how they arrive. Only the'
                        . ' member and the organizers see the answers; they are deleted on request and when the'
                        . ' account is deleted.',
                    'orchestra-projects'
                ),
            ],
            [
                \__(
                    'Projects can have a fee. We store whether members who accepted marked it as paid, which of'
                        . ' the amounts they paid and whether the organizers verified the payment. If the discount'
                        . ' depends on a field of the member profile (e.g. financial support), the fee shown to the'
                        . ' member follows that field. Only the member and the organizers see the payments; they'
                        . ' are kept as proof of payment and no longer show the name once the account is deleted.',
                    'orchestra-projects'
                ),
            ],
            [
                \__(
                    'We store which parts members play in each project, to plan future projects. Once the parts are'
                        . ' assigned, all members can see who plays which part; conductors and organizers can download'
                        . ' this as a PDF.',
                    'orchestra-projects'
                ),
            ],
            [
                \__(
                    'Organizers can download the profiles of the members who accepted a project and of the'
                        . ' conductors and organizers running it, including the information they entered in their'
                        . ' profile and their answers to the questions of the project, as a file to plan the'
                        . ' project.',
                    'orchestra-projects'
                ),
            ],
            [
                \__(
                    'This history is kept after members leave, based on the legitimate interest of the orchestra in'
                        . ' its history, and no longer shows their name once their account is deleted. On request,'
                        . ' comments, notes and answers are deleted at once.',
                    'orchestra-projects'
                ),
            ],
        ];
        $text = '';
        foreach ($paragraphs as $sentences) {
            $text .= '<p>' . \esc_html(\implode(' ', $sentences)) . '</p>';
        }
        \wp_add_privacy_policy_content(\__('Orchestra Projects', 'orchestra-projects'), \wp_kses_post($text));
    }

    /**
     * The fee paid for a participation, if it was marked as paid.
     *
     * @return list<array{name: string, value: string}>
     */
    private function payment(Participation $participation): array
    {
        if ($participation->paidAt === null) {
            return [];
        }
        $fee = $this->fees->find($participation->projectId);
        $variant = $participation->feeVariant;

        return [
            [
                'name' => \__('Fee', 'orchestra-projects'),
                'value' => $fee === null || $variant === null
                    ? ($variant?->label() ?? '')
                    : Money::format($fee->amountOf($variant)) . ' (' . $variant->label() . ')',
            ],
            ['name' => \__('Marked as paid', 'orchestra-projects'), 'value' => $participation->paidAt],
            [
                'name' => \__('Payment verified', 'orchestra-projects'),
                'value' => $participation->paymentVerifiedAt ?? '',
            ],
        ];
    }

    private function projectName(int $projectId): string
    {
        return $this->projects->find($projectId)->title ?? '#' . $projectId;
    }
}
