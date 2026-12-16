<?php

declare(strict_types=1);

namespace Orchestra\Projects\Database;

use Orchestra\Projects\Participation\ParticipationStatus;
use wpdb;

/**
 * Creates and migrates the custom tables of orchestra-projects.
 *
 * Pieces and parts are referenced by their orchestra-library IDs. User IDs of participation and
 * assignments (also who changed or made them) become NULL when the user is deleted, so the history
 * stays complete but anonymous.
 */
final class Schema
{
    /** Increase whenever a table definition changes; dbDelta() applies the difference. */
    public const VERSION = 9;

    public const OPTION_VERSION = 'orchestra_projects_schema_version';

    public function __construct(private readonly wpdb $wpdb)
    {
    }

    public function staffTable(): string
    {
        return $this->wpdb->prefix . 'orchestra_projects_staff';
    }

    public function programTable(): string
    {
        return $this->wpdb->prefix . 'orchestra_projects_program';
    }

    public function participationTable(): string
    {
        return $this->wpdb->prefix . 'orchestra_projects_participation';
    }

    public function assignmentsTable(): string
    {
        return $this->wpdb->prefix . 'orchestra_projects_assignments';
    }

    /** Since version 5: the assignments the members were last informed about. */
    public function informedTable(): string
    {
        return $this->wpdb->prefix . 'orchestra_projects_informed';
    }

    /** Since version 7: the answers of the participants to the project fields. */
    public function answersTable(): string
    {
        return $this->wpdb->prefix . 'orchestra_projects_answers';
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return [
            $this->staffTable(),
            $this->programTable(),
            $this->participationTable(),
            $this->assignmentsTable(),
            $this->informedTable(),
            $this->answersTable(),
        ];
    }

    /**
     * @return int|null the version that was installed before (0 for a new install), null if the
     *         schema was up to date
     */
    public function migrateIfOutdated(): ?int
    {
        $installed = \get_option(self::OPTION_VERSION, 0);
        if (\is_numeric($installed) && (int) $installed >= self::VERSION) {
            return null;
        }

        $installed = \is_numeric($installed) ? (int) $installed : 0;
        $this->migrate($installed);

        return $installed;
    }

    /**
     * Drops all tables. Only for uninstalling.
     */
    public function drop(): void
    {
        foreach ($this->tables() as $table) {
            $this->wpdb->query("DROP TABLE IF EXISTS {$table}");
        }
        \delete_option(self::OPTION_VERSION);
    }

    private function migrate(int $installed): void
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charsetCollate = $this->wpdb->get_charset_collate();

        // dbDelta() is picky: one column per line, two spaces after PRIMARY KEY, KEY instead of INDEX.
        \dbDelta("CREATE TABLE {$this->staffTable()} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  role varchar(20) NOT NULL,
  plays tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY project_role_user (project_id,role,user_id),
  KEY user_id (user_id)
) {$charsetCollate};");

        \dbDelta("CREATE TABLE {$this->programTable()} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  piece_id bigint(20) unsigned NOT NULL,
  position int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY project_piece (project_id,piece_id),
  KEY piece_id (piece_id)
) {$charsetCollate};");

        \dbDelta("CREATE TABLE {$this->participationTable()} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  status varchar(20) NOT NULL,
  responded_at datetime DEFAULT NULL,
  changed_by bigint(20) unsigned DEFAULT NULL,
  changed_at datetime DEFAULT NULL,
  member_comment text DEFAULT NULL,
  organizer_note text DEFAULT NULL,
  fee_variant varchar(20) DEFAULT NULL,
  paid_at datetime DEFAULT NULL,
  payment_verified_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY project_user (project_id,user_id),
  KEY user_id (user_id)
) {$charsetCollate};");

        // piece_id is the piece of the part, stored for the rule "one part per piece and member".
        \dbDelta("CREATE TABLE {$this->assignmentsTable()} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  piece_id bigint(20) unsigned NOT NULL,
  part_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY project_piece_user (project_id,piece_id,user_id),
  KEY part_id (part_id),
  KEY user_id (user_id)
) {$charsetCollate};");

        // A snapshot of the assignments per project while it is in Parts assigned, see AssignmentChangeService.
        \dbDelta("CREATE TABLE {$this->informedTable()} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  piece_id bigint(20) unsigned NOT NULL,
  part_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (id),
  KEY project_id (project_id),
  KEY user_id (user_id)
) {$charsetCollate};");

        // One answer per project, member and project field; deleted with the account (no history).
        \dbDelta("CREATE TABLE {$this->answersTable()} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  project_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  field_id varchar(40) NOT NULL,
  answer text NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY project_user_field (project_id,user_id,field_id),
  KEY user_id (user_id),
  KEY field_id (field_id)
) {$charsetCollate};");

        // Only installs that had the fees of 0.23 and 0.24; later fees use other names, see FeeRepository.
        if ($installed > 0 && $installed < 4) {
            $this->removeFees();
        }
        $this->allowAnonymousCreators();
        if ($installed > 0 && $installed < 9) {
            $this->markPlayingStaff();
        }
        \update_option(self::OPTION_VERSION, self::VERSION, true);
    }

    /**
     * Version 6: who made an assignment becomes NULL when that user is deleted. dbDelta() does not
     * change whether a column allows NULL, so this does.
     */
    private function allowAnonymousCreators(): void
    {
        $table = $this->assignmentsTable();
        $column = $this->wpdb->get_row(
            (string) $this->wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, 'created_by'),
            ARRAY_A
        );
        if (\is_array($column) && ($column['Null'] ?? '') === 'NO') {
            $this->wpdb->query(
                (string) $this->wpdb->prepare(
                    'ALTER TABLE %i MODIFY created_by bigint(20) unsigned DEFAULT NULL',
                    $table
                )
            );
        }
    }

    /**
     * Version 9: staff choose whether they play. Before, staff who play had simply accepted, so
     * they are marked as playing.
     */
    private function markPlayingStaff(): void
    {
        $this->wpdb->query(
            (string) $this->wpdb->prepare(
                'UPDATE %i s INNER JOIN %i p ON p.project_id = s.project_id AND p.user_id = s.user_id'
                    . ' SET s.plays = 1 WHERE p.status = %s',
                $this->staffTable(),
                $this->participationTable(),
                ParticipationStatus::Accepted->value
            )
        );
    }

    /**
     * Version 3 (orchestra-projects 0.23 and 0.24) stored project fees and who had paid them. The
     * feature was removed; dbDelta() does not drop columns, so this does.
     */
    private function removeFees(): void
    {
        $table = $this->participationTable();
        $column = $this->wpdb->get_var($this->wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, 'fee_paid'));
        if ($column !== null) {
            $this->wpdb->query("ALTER TABLE {$table} DROP COLUMN fee_paid");
        }
        \delete_post_meta_by_key('orchestra_projects_fee');
    }
}
