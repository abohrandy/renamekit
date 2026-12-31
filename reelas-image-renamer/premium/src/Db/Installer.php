<?php
/**
 * Pro database tables: redirects and bulk jobs.
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Db;

/**
 * Creates the Pro tables. Safe to call repeatedly.
 */
final class Installer {

	const DB_VERSION = '2';
	const OPTION     = 'reelas_image_renamer_pro_db_version';

	/**
	 * Redirect table name.
	 *
	 * @return string
	 */
	public static function redirects_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'reelas_image_renamer_redirects';
	}

	/**
	 * Bulk job table name.
	 *
	 * @return string
	 */
	public static function jobs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'reelas_image_renamer_bulk_jobs';
	}

	/**
	 * Bulk item table name.
	 *
	 * @return string
	 */
	public static function items_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'reelas_image_renamer_bulk_items';
	}

	/**
	 * AI suggestion table name.
	 *
	 * @return string
	 */
	public static function suggestions_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'reelas_image_renamer_suggestions';
	}

	/**
	 * Create or update the tables.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset   = $wpdb->get_charset_collate();
		$redirects = self::redirects_table();
		$jobs      = self::jobs_table();
		$items     = self::items_table();

		dbDelta(
			"CREATE TABLE {$redirects} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			old_path_hash char(32) NOT NULL,
			old_path text NOT NULL,
			new_path text NOT NULL,
			log_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY old_path_hash (old_path_hash),
			KEY log_id (log_id)
		) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$jobs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(10) NOT NULL DEFAULT 'rename',
			status varchar(12) NOT NULL DEFAULT 'running',
			total int(10) unsigned NOT NULL DEFAULT 0,
			options longtext NOT NULL,
			created_at datetime NOT NULL,
			finished_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY status (status)
		) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$items} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id bigint(20) unsigned NOT NULL,
			ref_id bigint(20) unsigned NOT NULL,
			new_stem varchar(255) NOT NULL DEFAULT '',
			status varchar(12) NOT NULL DEFAULT 'pending',
			message text NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY job_status (job_id,status)
		) {$charset};"
		);

		$suggestions = self::suggestions_table();
		dbDelta(
			"CREATE TABLE {$suggestions} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			attachment_id bigint(20) unsigned NOT NULL,
			request_id varchar(64) NOT NULL,
			mode varchar(10) NOT NULL DEFAULT 'both',
			status varchar(12) NOT NULL DEFAULT 'requesting',
			candidates longtext NOT NULL,
			alt text NOT NULL,
			chosen_name varchar(255) NOT NULL DEFAULT '',
			error varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			decided_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY request_id (request_id),
			KEY attachment_status (attachment_id,status),
			KEY status_id (status,id)
		) {$charset};"
		);

		update_option( self::OPTION, self::DB_VERSION );
	}

	/**
	 * Install when the stored version is missing or old.
	 */
	public static function maybe_install(): void {
		if ( get_option( self::OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}
}
