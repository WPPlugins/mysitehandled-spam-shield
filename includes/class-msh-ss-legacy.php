<?php
/**
 * The move from the old msh-spam-shield/ folder. This plugin stores nothing under
 * the old names, because the old copy's uninstall.php (shipped, and not
 * changeable) deletes those names: it would wipe this plugin's key and held
 * messages if they shared them. So the data is copied across once, the old copy's
 * data is never touched, and an old copy that is still active is switched off,
 * never deleted.
 *
 * @package MshSpamShield
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Import from, and retire, the old msh-spam-shield/ copy.
 */
class MSH_SS_Legacy {

	/**
	 * The old copy's main file, as active_plugins lists it.
	 */
	const PLUGIN = 'msh-spam-shield/msh-spam-shield.php';

	/**
	 * The old copy's table, without the site prefix.
	 */
	const TABLE = 'msh_spam_held';

	/**
	 * Set once the import has run: it never runs again.
	 */
	const IMPORTED_OPTION = 'mysitehandled_ss_legacy_import';

	/**
	 * Set when something came from, or was switched off in, the old copy: the
	 * settings page then says so. Holds what the import actually copied,
	 * array{key:bool,held:int}, so the notice never claims more than came across.
	 */
	const MOVED_OPTION = 'mysitehandled_ss_moved';

	/**
	 * Per-user: this administrator dismissed the moved notice.
	 */
	const DISMISS_META = 'mysitehandled_ss_moved_dismissed';

	/**
	 * Hook in (admin only).
	 */
	public static function register() {
		add_action( 'admin_post_msh_ss_dismiss_moved', array( __CLASS__, 'handle_dismiss' ) );
	}

	/**
	 * The old option names and the new ones they come across to.
	 *
	 * @return array old name => new name.
	 */
	private static function options() {
		return array(
			'msh_spam_shield_key'             => MSH_SS_Hub::KEY_OPTION,
			'msh_spam_shield_quota_reached'   => MSH_SS_Hub::QUOTA_OPTION,
			'msh_spam_shield_billing_pending' => MSH_SS_Hub::BILLING_OPTION,
		);
	}

	/**
	 * Copy the old copy's settings and held messages into this plugin's own
	 * storage, once. Nothing is changed or deleted on the old side, and nothing
	 * already saved here is overwritten.
	 *
	 * @return bool Whether this call imported.
	 */
	public static function import() {
		global $wpdb;

		if ( get_option( self::IMPORTED_OPTION ) ) {
			return false;
		}

		$found      = false;
		$key_copied = false;
		$missing    = new stdClass();
		foreach ( self::options() as $old => $new ) {
			$value = get_option( $old, $missing );
			if ( $missing === $value ) {
				continue;
			}
			$found = true;
			if ( false === get_option( $new ) ) {
				add_option( $new, $value );
				if ( MSH_SS_Hub::KEY_OPTION === $new && is_string( $value ) && '' !== $value ) {
					$key_copied = true;
				}
			}
		}

		$old_table = $wpdb->prefix . self::TABLE;
		$old_cols  = self::columns( $old_table );
		$new_cols  = self::columns( MSH_SS_Store::table() );
		$shared    = array_values( array_intersect( $new_cols, $old_cols ) );
		if ( ! empty( $old_cols ) ) {
			$found = true;
		}
		$held = 0;
		if ( in_array( 'id', $shared, true ) ) {
			// One %i per column: the names (from DESCRIBE of this plugin's own tables) are escaped as identifiers.
			$slots = implode( ', ', array_fill( 0, count( $shared ), '%i' ) );
			$args  = array_merge( array( MSH_SS_Store::table() ), $shared, $shared, array( $old_table ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- only %i slots are interpolated, and there is one argument per slot (the sniff cannot count a built array).
			$copied = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i ({$slots}) SELECT {$slots} FROM %i", $args ) );
			$held   = is_int( $copied ) ? $copied : 0;
		}

		update_option( self::IMPORTED_OPTION, gmdate( 'Y-m-d\TH:i:s\Z' ), false );
		if ( $found ) {
			update_option(
				self::MOVED_OPTION,
				array(
					'key'  => $key_copied,
					'held' => $held,
				),
				false
			);
		}
		return true;
	}

	/**
	 * A table's column names, or an empty array when it does not exist.
	 *
	 * @param string $table Table name.
	 * @return string[]
	 */
	private static function columns( $table ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- looking for the old copy's table.
		$columns = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $table ) );
		$wpdb->suppress_errors( $previous );
		return is_array( $columns ) ? $columns : array();
	}

	/**
	 * Switch the old copy off when it is active, so the two never screen the
	 * same form twice. It is deactivated, never deleted.
	 *
	 * @return bool Whether the old copy was active.
	 */
	public static function deactivate() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! is_plugin_active( self::PLUGIN ) ) {
			return false;
		}
		deactivate_plugins( self::PLUGIN );
		if ( ! get_option( self::MOVED_OPTION ) ) {
			// Nothing is known to have come across yet: the notice stays neutral until the import says what did.
			update_option(
				self::MOVED_OPTION,
				array(
					'key'  => false,
					'held' => 0,
				),
				false
			);
		}
		return true;
	}

	/**
	 * Whether this administrator should see the moved notice.
	 *
	 * @return bool
	 */
	private static function show_notice() {
		return (bool) get_option( self::MOVED_OPTION ) && ! get_user_meta( get_current_user_id(), self::DISMISS_META, true );
	}

	/**
	 * The notice's first sentence, built from what the import copied: a key only
	 * when one came across, a count only of the held messages that did.
	 *
	 * @return string
	 */
	private static function moved_sentence() {
		$moved = get_option( self::MOVED_OPTION );
		$key   = is_array( $moved ) && ! empty( $moved['key'] );
		$held  = is_array( $moved ) && isset( $moved['held'] ) ? max( 0, (int) $moved['held'] ) : 0;

		if ( $key && $held > 0 ) {
			/* translators: %d: number of held messages. */
			return sprintf( _n( 'Your key and %d held message came across.', 'Your key and %d held messages came across.', $held, 'mysitehandled-spam-shield' ), $held );
		}
		if ( $key ) {
			return __( 'Your key came across.', 'mysitehandled-spam-shield' );
		}
		if ( $held > 0 ) {
			/* translators: %d: number of held messages. */
			return sprintf( _n( '%d held message came across.', '%d held messages came across.', $held, 'mysitehandled-spam-shield' ), $held );
		}
		return '';
	}

	/**
	 * The notice, on the Spam Shield settings page only.
	 */
	public static function render_notice() {
		if ( ! self::show_notice() ) {
			return;
		}
		$dismiss = wp_nonce_url( add_query_arg( 'action', 'msh_ss_dismiss_moved', admin_url( 'admin-post.php' ) ), 'msh_ss_dismiss_moved' );
		$came    = self::moved_sentence();
		printf(
			'<div class="notice notice-info inline"><p>%s <a href="%s">%s</a></p></div>',
			esc_html(
				__( 'Spam Shield moved to a new plugin folder.', 'mysitehandled-spam-shield' ) .
				( '' === $came ? '' : ' ' . $came ) . ' ' .
				__( 'You can delete the old \'MySiteHandled Spam Shield (msh-spam-shield)\' copy.', 'mysitehandled-spam-shield' )
			),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'mysitehandled-spam-shield' )
		);
	}

	/**
	 * GET admin-post.php?action=msh_ss_dismiss_moved.
	 */
	public static function handle_dismiss() {
		if ( ! current_user_can( MSH_SS_Admin::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'mysitehandled-spam-shield' ), 403 );
		}
		check_admin_referer( 'msh_ss_dismiss_moved' );
		update_user_meta( get_current_user_id(), self::DISMISS_META, 1 );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : MSH_SS_Admin::url() );
		exit;
	}
}
