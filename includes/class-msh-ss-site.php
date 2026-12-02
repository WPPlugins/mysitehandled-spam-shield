<?php
/**
 * A key serves one WordPress site. When the hub says this key is bound to
 * another one (HTTP 409 site_mismatch), this notice tells the owner so and one
 * button emails the account a link that moves the key here. Messages are still
 * delivered meanwhile (the hub client fails open); only the screening is off.
 *
 * @package MshSpamShield
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The "key is in use on another site" notice and its move button.
 */
class MSH_SS_Site {

	const CAP    = 'manage_options';
	const ACTION = 'msh_ss_move_key';

	/**
	 * Hook in.
	 */
	public static function register() {
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_move' ) );
	}


	/**
	 * Transient holding this user's last move-button result.
	 *
	 * @return string
	 */
	private static function result_key() {
		return 'msh_ss_move_result_' . get_current_user_id();
	}

	/**
	 * The result of the last button press (once), then the standing notice.
	 */
	public static function notices() {
		if ( ! current_user_can( self::CAP ) || ! MSH_SS_Admin::on_a_notice_screen() ) {
			return;
		}
		self::render_result();

		if ( null === MSH_SS_Hub::mismatch() ) {
			return;
		}
		// Ask again (the answer is cached for a minute): a move confirmed from the email clears the notice.
		MSH_SS_Hub::usage();
		$state = MSH_SS_Hub::mismatch();
		if ( null === $state ) {
			return;
		}

		$where = '' !== $state['bound_site'] ? $state['bound_site'] : null;
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Spam Shield is not checking messages on this site.', 'mysitehandled-spam-shield' ) . '</strong> ';
		if ( null !== $where ) {
			/* translators: %s: the address of the site the key is in use on. */
			echo esc_html( sprintf( __( 'Your key is in use on %s, so messages sent through your forms here are delivered as normal, without being screened.', 'mysitehandled-spam-shield' ), $where ) );
		} else {
			echo esc_html__( 'Your key is in use on another site, so messages sent through your forms here are delivered as normal, without being screened.', 'mysitehandled-spam-shield' );
		}
		echo '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 8px">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION, '_wpnonce', false );
		submit_button( __( 'Email me a link to move the key here', 'mysitehandled-spam-shield' ), 'primary', 'submit', false );
		echo '</form><p class="description">';
		if ( null !== $where ) {
			/* translators: %s: the address of the site the key is in use on. */
			echo esc_html( sprintf( __( 'The link goes to the email address on your Spam Shield account. Using it moves the key to this site, and %s stops being screened.', 'mysitehandled-spam-shield' ), $where ) );
		} else {
			echo esc_html__( 'The link goes to the email address on your Spam Shield account. Using it moves the key to this site, and the other site stops being screened.', 'mysitehandled-spam-shield' );
		}
		echo '</p></div>';
	}

	/**
	 * What the button did, once.
	 */
	private static function render_result() {
		$code = get_transient( self::result_key() );
		if ( ! $code ) {
			return;
		}
		delete_transient( self::result_key() );
		$texts = array(
			'sent'         => array( 'success', __( 'We\'ve emailed the address on your Spam Shield account a link to move your key here. Open it and confirm, and messages on this site will be screened again.', 'mysitehandled-spam-shield' ) ),
			'rate_limited' => array( 'error', __( 'Too many tries just now. Check the email address on your Spam Shield account for a link we already sent, or wait a few minutes and try again.', 'mysitehandled-spam-shield' ) ),
			'bad_key'      => array( 'error', __( 'That key was not recognised, so no email was sent. Paste the key from your email again.', 'mysitehandled-spam-shield' ) ),
			'no_key'       => array( 'error', __( 'Paste your key first.', 'mysitehandled-spam-shield' ) ),
			'not_needed'   => array( 'info', __( 'This key already screens this site. Nothing to move.', 'mysitehandled-spam-shield' ) ),
			'no_site'      => array( 'error', __( 'mysitehandled.com could not read this site\'s address, so no email was sent. Check the Site Address (URL) under Settings → General and try again.', 'mysitehandled-spam-shield' ) ),
			'refused'      =>array( 'error', __( 'mysitehandled.com did not accept the request, so no email was sent. Please try again in a minute.', 'mysitehandled-spam-shield' ) ),
			'unreachable'  => array( 'error', __( 'Could not reach mysitehandled.com just now, so no email was sent. Please try again in a minute.', 'mysitehandled-spam-shield' ) ),
		);
		if ( ! isset( $texts[ $code ] ) ) {
			$code = 'unreachable';
		}
		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $texts[ $code ][0] ), esc_html( $texts[ $code ][1] ) );
	}

	/**
	 * POST admin-post.php?action=msh_ss_move_key. Capability first, then the nonce.
	 */
	public static function handle_move() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'mysitehandled-spam-shield' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$reply = MSH_SS_Hub::move();
		set_transient( self::result_key(), isset( $reply['sent'] ) ? 'sent' : $reply['error'], MINUTE_IN_SECONDS );
		wp_safe_redirect( MSH_SS_Admin::url() );
		exit;
	}
}
