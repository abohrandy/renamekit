<?php
/**
 * Pro database tables: redirects and bulk jobs.
 *
 * @package RenameKit
 */

namespace RenameKit\Premium\Db;

/**
 * Creates the Pro tables. Safe to call repeatedly.
 */
final class Installer {

	const DB_VERSION = '1';
	const OPTION     = 'renamekit_pro_db_version';

	/**
	 * Redirect table name.
	 *
	 * @return string
	 */
	public static function redirects_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'renamekit_redirects';
	}

	/**
	 * Bulk job table name.
	 *
	 * @return string
	 */
	public static function jobs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'renamekit_bulk_jobs';
	}

	/**
	 * Bulk item table name.
	 *
	 * @return string
	 */
	public static function items_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'renamekit_bulk_items';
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
