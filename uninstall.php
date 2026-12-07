<?php

/**
 * Removes all projects, programs, participation (with the payments of fees), assignments, project
 * fields and their answers and the default bank details when the plugin is deleted.
 *
 * Deactivating the plugin intentionally keeps all data.
 */

declare(strict_types=1);

use Orchestra\Projects\Database\Schema;
use Orchestra\Projects\Email\CompletionReminder;
use Orchestra\Projects\Email\DeadlineReminder;
use Orchestra\Projects\Email\PaymentReminder;
use Orchestra\Projects\Fee\FeeRepository;
use Orchestra\Projects\Field\ProjectFields;
use Orchestra\Projects\Project\ProjectPostType;

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';

$orchestraProjectsDatabase = $GLOBALS['wpdb'];
if (! $orchestraProjectsDatabase instanceof wpdb) {
    exit;
}

$orchestraProjectsIds = get_posts([
    'post_type' => ProjectPostType::NAME,
    'post_status' => array_keys(get_post_stati()),
    'numberposts' => -1,
    'fields' => 'ids',
]);
foreach ($orchestraProjectsIds as $orchestraProjectsId) {
    wp_delete_post((int) $orchestraProjectsId, true);
}

(new Schema($orchestraProjectsDatabase))->drop();
delete_option(ProjectFields::OPTION);
delete_option(FeeRepository::OPTION);
wp_clear_scheduled_hook(DeadlineReminder::CRON_HOOK);
wp_clear_scheduled_hook(PaymentReminder::CRON_HOOK);
wp_clear_scheduled_hook(CompletionReminder::CRON_HOOK);
delete_option(CompletionReminder::OPTION_SENT);
