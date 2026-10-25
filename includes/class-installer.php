<?php
/**
 * The plugin's tables and what happens on activation and deactivation.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * Installs and upgrades.
 */
final class Installer {

	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = 'ancrm_db_version';
	const NOTICE_OPTION     = 'ancrm_connect_notice';

	/**
	 * On activation: the tables, the repeating jobs and the "Connect your CRM" notice.
	 *
	 * @param bool $network_wide Whether it was activated for every site of a network.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 1000,
				)
			) as $site_id ) {
				switch_to_blog( $site_id );
				self::activate_site();
				restore_current_blog();
			}
			return;
		}
		self::activate_site();
	}

	/**
	 * Activation on one site.
	 *
	 * @return void
	 */
	public static function activate_site() {
		self::create_tables();
		Scheduler::ensure_recurring();
		if ( '' === Connection::key() ) {
			update_option( self::NOTICE_OPTION, 1, false );
		}
	}

	/**
	 * On deactivation: the jobs stop (the connection and data stay).
	 *
	 * @return void
	 */
	public static function deactivate() {
		Scheduler::unschedule_all();
	}

	/**
	 * Creates or upgrades the tables when the plugin's version of them is newer.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::create_tables();
		}
	}

	/**
	 * The events table: what is waiting to go to the CRM and what went (kept 30 days).
	 *
	 * @return string
	 */
	public static function events_table() {
		global $wpdb;
		return $wpdb->prefix . 'ancrm_events';
	}

	/**
	 * The carts table: carts with an email typed at checkout.
	 *
	 * @return string
	 */
	public static function carts_table() {
		global $wpdb;
		return $wpdb->prefix . 'ancrm_carts';
	}

	/**
	 * Creates the tables (dbDelta).
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $wpdb->get_charset_collate();
		$events  = self::events_table();
		$carts   = self::carts_table();

		dbDelta(
			"CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id varchar(200) NOT NULL,
  type varchar(20) NOT NULL,
  object_key varchar(100) NOT NULL,
  label varchar(40) NOT NULL DEFAULT '',
  summary text NULL,
  payload longtext NULL,
  status varchar(20) NOT NULL DEFAULT 'queued',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  message text NULL,
  record_type varchar(40) NULL,
  record_id varchar(64) NULL,
  imported tinyint(1) NOT NULL DEFAULT 0,
  solo tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  next_attempt_at datetime NOT NULL,
  deadline_at datetime NOT NULL,
  sent_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY event_id (event_id(191)),
  KEY status_next (status,next_attempt_at),
  KEY object_key (object_key),
  KEY created_at (created_at)
) {$collate};"
		);

		dbDelta(
			"CREATE TABLE {$carts} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  cart_key char(32) NOT NULL,
  session_key varchar(100) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  email varchar(254) NOT NULL DEFAULT '',
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  phone varchar(40) NOT NULL DEFAULT '',
  currency char(3) NOT NULL DEFAULT '',
  total varchar(32) NOT NULL DEFAULT '0',
  contents longtext NULL,
  visit text NULL,
  status varchar(20) NOT NULL DEFAULT 'open',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  abandoned_at datetime NULL,
  recovered_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY cart_key (cart_key),
  KEY session_key (session_key),
  KEY email (email(100)),
  KEY status_updated (status,updated_at)
) {$collate};"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}
}
