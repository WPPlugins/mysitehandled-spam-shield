<?php
/**
 * The held-messages table. Nothing is deleted except by the daily prune,
 * MSH_SS_HOLD_DAYS after a message arrived.
 *
 * @package MshSpamShield
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Held messages: install, write, read, release claim, prune.
 */
class MSH_SS_Store {

	const DB_VERSION        = '1';
	const DB_VERSION_OPTION = 'mysitehandled_ss_db_version';
	const CRON_HOOK         = 'mysitehandled_ss_prune';
	const PER_PAGE          = 50;
	const CLAIM_TTL         = 600;

	/**
	 * Table name with the site prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mysitehandled_ss_held';
	}

	/**
	 * Create or update the table and schedule the prune.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				source varchar(20) NOT NULL,
				form_id bigint(20) unsigned NOT NULL DEFAULT 0,
				form_title varchar(255) NOT NULL DEFAULT '',
				from_email varchar(255) NOT NULL DEFAULT '',
				from_name varchar(255) NOT NULL DEFAULT '',
				subject text NOT NULL,
				body longtext NOT NULL,
				hub_action varchar(10) NOT NULL,
				reason varchar(64) NOT NULL DEFAULT '',
				check_id varchar(64) NOT NULL DEFAULT '',
				payload longtext NOT NULL,
				claimed_at datetime DEFAULT NULL,
				released_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at)
			) {$charset};"
		);

		// The first install on this site: bring across what the old msh-spam-shield/ copy left, once.
		if ( false === get_option( self::DB_VERSION_OPTION ) ) {
			MSH_SS_Legacy::import();
		}

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION ); // Autoloaded: read on every request by maybe_upgrade().
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Re-run install after a zip upgrade changes the schema.
	 */
	public static function maybe_upgrade() {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Stop the prune on deactivation (the table and its messages stay).
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Hold one message.
	 *
	 * @param array $row source, form_id, form_title, from_email, from_name, subject, body, hub_action, reason, check_id, payload (array).
	 * @return int The new id, or 0 if it could not be stored.
	 */
	public static function hold( array $row ) {
		global $wpdb;
		$data = array(
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'source'     => (string) $row['source'],
			'form_id'    => (int) $row['form_id'],
			'form_title' => (string) $row['form_title'],
			'from_email' => (string) $row['from_email'],
			'from_name'  => (string) $row['from_name'],
			'subject'    => (string) $row['subject'],
			'body'       => (string) $row['body'],
			'hub_action' => (string) $row['hub_action'],
			'reason'     => (string) $row['reason'],
			'check_id'   => (string) $row['check_id'],
			'payload'    => (string) wp_json_encode( $row['payload'] ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table.
		$ok = $wpdb->insert( self::table(), $data );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * One held message, payload decoded.
	 *
	 * @param int $id Row id.
	 * @return array|null
	 */
	public static function find( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read once per action.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$payload        = json_decode( $row['payload'], true );
		$row['payload'] = is_array( $payload ) ? $payload : array();
		return $row;
	}

	/**
	 * Newest first.
	 *
	 * @param int $page 1-based page.
	 * @return array
	 */
	public static function latest( $page = 1 ) {
		global $wpdb;
		$offset = max( 0, ( (int) $page - 1 ) * self::PER_PAGE );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; the list must be current.
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, created_at, source, form_title, from_email, from_name, subject, body, hub_action, reason, released_at FROM %i ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d',
				self::table(),
				self::PER_PAGE,
				$offset
			),
			ARRAY_A
		);
	}

	/**
	 * How many messages were held since a moment.
	 *
	 * @param int $since Unix time.
	 * @return int
	 */
	public static function count_since( $since ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created_at >= %s', self::table(), gmdate( 'Y-m-d H:i:s', $since ) ) );
	}

	/**
	 * Claim a held message for release. Only one caller can win, and a claim
	 * left by a request that died mid-send goes stale after CLAIM_TTL seconds,
	 * so the owner can try again.
	 *
	 * @param int $id Row id.
	 * @return bool
	 */
	public static function claim_release( $id ) {
		global $wpdb;
		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic claim on the plugin's own table.
		$claimed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET claimed_at = %s WHERE id = %d AND released_at IS NULL AND ( claimed_at IS NULL OR claimed_at < %s )', self::table(), gmdate( 'Y-m-d H:i:s', $now ), $id, gmdate( 'Y-m-d H:i:s', $now - self::CLAIM_TTL ) ) );
		return 1 === $claimed;
	}

	/**
	 * Mark a claimed message delivered.
	 *
	 * @param int $id Row id.
	 */
	public static function finish_release( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET released_at = %s, claimed_at = NULL WHERE id = %d', self::table(), gmdate( 'Y-m-d H:i:s' ), $id ) );
	}

	/**
	 * Undo a claim when delivery failed, so the owner can try again.
	 *
	 * @param int $id Row id.
	 */
	public static function unclaim_release( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET claimed_at = NULL WHERE id = %d', self::table(), $id ) );
	}

	/**
	 * Delete messages older than MSH_SS_HOLD_DAYS (WP-Cron, daily).
	 *
	 * @return int Rows deleted.
	 */
	public static function prune() {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - MSH_SS_HOLD_DAYS * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', self::table(), $cutoff ) );
	}
}
