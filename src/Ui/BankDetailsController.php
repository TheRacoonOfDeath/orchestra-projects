<?php

declare(strict_types=1);

namespace Orchestra\Projects\Ui;

use Orchestra\Core\Ui\Notices;
use Orchestra\Core\Ui\Redirect;
use Orchestra\Projects\Capabilities;
use Orchestra\Projects\Fee\FeeService;

/**
 * Saves the default bank details of the project fees
 * (admin-post.php?action=orchestra_projects_save_bank_details).
 */
final class BankDetailsController
{
    public const ACTION = 'orchestra_projects_save_bank_details';

    public function __construct(private readonly FeeService $fees)
    {
    }

    public function register(): void
    {
        \add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    /**
     * @internal Hooked to `admin_post_orchestra_projects_save_bank_details`.
     */
    public function handle(): never
    {
        \check_admin_referer(self::ACTION);
        if (!\current_user_can(Capabilities::PROJECT_MANAGE)) {
            \wp_die(\esc_html__('You are not allowed to change the bank details.', 'orchestra-projects'), 403);
        }

        /** @var array<mixed> $input */
        $input = \wp_unslash($_POST);
        $errors = $this->fees->saveDefaults($input);
        $errors === []
            ? Notices::success(\__('The bank details have been saved.', 'orchestra-projects'))
            : Notices::errors($errors);
        Redirect::back();
    }
}
