<?php
/**
 * Creates and upgrades the log table, and schedules log pruning.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Log;

/**
 * Database setup. Safe to call repeatedly.
 */
final class Installer {

	const DB_VERSION = '1';
	const OPTION     = 'reelas_image_renamer_db_version';
	const CRON_HOOK  = 'reelas_image_renamer_prune_log';

	/**
	 * Name of the log table for the current site.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'reelas_image_renamer_log';
	}

	/**
	 * Create or update the table and schedule pruning.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			attachment_id bigint(20) unsigned NOT NULL,
			old_name varchar(255) NOT NULL,
			new_name varchar(255) NOT NULL,
			old_stem varchar(255) NOT NULL,
			new_stem varchar(255) NOT NULL,
			old_urls longtext NOT NULL,
			new_urls longtext NOT NULL,
			refs_changed int(10) unsigned NOT NULL DEFAULT 0,
			batch_id varchar(40) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'done',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY attachment_id (attachment_id),
			KEY status_created (status,created_at)
		) {$charset};"
		);

		update_option( self::OPTION, self::DB_VERSION );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Install when the stored version is missing or old.
	 */
	public static function maybe_install(): void {
		if ( get_option( self::OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Stop the scheduled pruning.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}
}
