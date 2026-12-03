<?php

declare(strict_types=1);

namespace Orchestra\Projects\Frontend;

use Orchestra\Core\Ui\LoginPageRedirect;
use Orchestra\Core\Ui\Notices;
use Orchestra\Core\Ui\Redirect;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Fee\FeeService;
use Orchestra\Projects\Fee\FeeVariant;
use Orchestra\Projects\Participation\ParticipationRepository;
use Orchestra\Projects\Project\ProjectRepository;

/**
 * A member marks their project fee as paid, or takes that back until it is verified
 * (admin-post.php?action=orchestra_projects_fee). Only for the member's own participation.
 */
final class FeeController
{
    public const ACTION = 'orchestra_projects_fee';
    public const FIELD_PAID = 'paid';
    public const FIELD_VARIANT = 'variant';

    public function __construct(
        private readonly ParticipationRepository $participations,
        private readonly ProjectRepository $projects,
        private readonly FeeService $fees,
    ) {
    }

    public function register(): void
    {
        \add_action('admin_post_' . self::ACTION, [$this, 'handle']);
        \add_action('admin_post_nopriv_' . self::ACTION, [LoginPageRedirect::class, 'requireLogin']);
    }

    public static function nonceAction(int $participationId): string
    {
        return self::ACTION . '_' . $participationId;
    }

    /**
     * @internal Hooked to `admin_post_orchestra_projects_fee`.
     */
    public function handle(): never
    {
        $participationId = \absint(\is_string($_POST['participation'] ?? null) ? $_POST['participation'] : 0);
        \check_admin_referer(self::nonceAction($participationId));

        $participation = $this->participations->find($participationId);
        $project = $participation === null ? null : $this->projects->find($participation->projectId);
        if (
            $participation === null
            || $project === null
            || $participation->userId !== \get_current_user_id()
            || !\current_user_can(Capabilities::PARTICIPATION_RESPOND, $participationId)
        ) {
            \wp_die(\esc_html__('You are not allowed to do this.', 'orchestra-projects'), 403);
        }

        $paid = ($_POST[self::FIELD_PAID] ?? null) === '1';
        $variant = \is_string($_POST[self::FIELD_VARIANT] ?? null)
            ? FeeVariant::tryFrom(\sanitize_key($_POST[self::FIELD_VARIANT]))
            : null;
        $error = $this->fees->setPaid($project, $participation, $paid, $variant, false);
        if ($error !== null) {
            Notices::error($error);
        } else {
            Notices::success($paid
                ? \__('Thank you! The organizers will verify your payment.', 'orchestra-projects')
                : \__('The fee is no longer marked as paid.', 'orchestra-projects'));
        }
        Redirect::back();
    }
}
