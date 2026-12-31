<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Local delivery log: one row per delivery attempt (sent / retrying /
 * failed / requeued). 'failed' rows keep the payload so the event can be
 * retried from the Tijaraq admin page. Rows older than RETENTION_DAYS are
 * pruned daily.
 */
class Ecomm_Connector_Event_Log
{
    const DB_VERSION = '2';
    const OPTION_DB_VERSION = 'ecomm_connector_event_log_db_version';
    const RETENTION_DAYS = 30;
    const PRUNE_HOOK = 'ecomm_connector_prune_event_log';

    public static function table_name(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'ecomm_connector_event_log';
    }

    public static function init(): void
    {
        add_action(self::PRUNE_HOOK, [ __CLASS__, 'prune' ]);

        // Upgrades from v0.2 (no activation hook runs on a plain update).
        if (get_option(self::OPTION_DB_VERSION) !== self::DB_VERSION) {
            self::create_table();
        }

        // Checked in wp-admin only, to keep front-end requests query-free. Action Scheduler is not ready before "init".
        add_action('admin_init', [ __CLASS__, 'schedule_prune' ]);
    }

    public static function schedule_prune(): void
    {
        if (function_exists('as_has_scheduled_action') && !as_has_scheduled_action(self::PRUNE_HOOK, [], ECOMM_CONNECTOR_AS_GROUP)) {
            as_schedule_recurring_action(time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::PRUNE_HOOK, [], ECOMM_CONNECTOR_AS_GROUP);
        }
    }

    /** dbDelta() reconciles the schema on activation and on upgrade. */
    public static function create_table(): void
    {
        global $wpdb;

        $table = self::table_name();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_id VARCHAR(64) NOT NULL,
            event_type VARCHAR(100) NOT NULL,
            status VARCHAR(20) NOT NULL,
            attempt_count INT UNSIGNED NOT NULL DEFAULT 1,
            response_code SMALLINT NOT NULL DEFAULT 0,
            error_message VARCHAR(255) NULL,
            payload LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY event_id (event_id),
            KEY status (status),
            KEY created_at (created_at)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
        update_option(self::OPTION_DB_VERSION, self::DB_VERSION, false);
    }

    public static function record( string $event_id, string $event_type, string $status, int $attempt_count, int $response_code, ?array $payload = null, ?string $error = null ): void
    {
        global $wpdb;

        // The payload is only needed to retry a dead-lettered event.
        $keep_payload = $status === 'failed' && $payload !== null;

        $wpdb->insert(self::table_name(), [
            'event_id' => $event_id,
            'event_type' => $event_type,
            'status' => $status,
            'attempt_count' => $attempt_count,
            'response_code' => $response_code,
            'error_message' => $error !== null ? mb_substr($error, 0, 255) : null,
            'payload' => $keep_payload ? wp_json_encode($payload) : null,
            'created_at' => current_time('mysql'),
        ], [ '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s' ]);
    }

    public static function recent( int $limit = 10 ): array
    {
        return self::query([], $limit, 0)['rows'];
    }

    /**
     * @param array{status?: string, event_type?: string} $filters
     * @return array{rows: array<int, array>, total: int}
     */
    public static function query( array $filters, int $per_page, int $offset ): array
    {
        global $wpdb;

        $table = self::table_name();
        $status = (string) ( $filters['status'] ?? '' );
        $type = (string) ( $filters['event_type'] ?? '' );

        // Fixed SQL; an empty filter value matches every row.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$table} is this plugin's own prefixed table name.
        $total = (int) $wpdb->get_var(
            $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE (%s = '' OR status = %s) AND (%s = '' OR event_type = %s)", $status, $status, $type, $type )
        );
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, event_id, event_type, status, attempt_count, response_code, error_message, created_at FROM {$table} WHERE (%s = '' OR status = %s) AND (%s = '' OR event_type = %s) ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
                $status,
                $status,
                $type,
                $type,
                $per_page,
                $offset
            ),
            ARRAY_A
        ) ?: [];
        // phpcs:enable

        return [ 'rows' => $rows, 'total' => $total ];
    }

    public static function latest_for_event( string $event_id ): ?array
    {
        global $wpdb;

        $table = self::table_name();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE event_id = %s ORDER BY id DESC LIMIT 1", $event_id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        return $row ?: null;
    }

    public static function last_success_at(): ?string
    {
        global $wpdb;

        $table = self::table_name();

        return $wpdb->get_var("SELECT MAX(created_at) FROM {$table} WHERE status = 'sent'") ?: null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public static function count_by_status( string $status ): int
    {
        global $wpdb;

        $table = self::table_name();

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE status = %s", $status)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public static function prune(): void
    {
        global $wpdb;

        $table = self::table_name();
        // created_at is site-local time (current_time('mysql')).
        $cutoff = wp_date('Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE created_at < %s", $cutoff)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public static function drop_table(): void
    {
        global $wpdb;

        $table = self::table_name();
        $wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- own table, uninstall only.
        delete_option(self::OPTION_DB_VERSION);
    }
}
