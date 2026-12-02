<?php
/**
 * Pro: the upgrade and Manage billing buttons on the settings page, the
 * quota-spent notice, and the handlers that take the owner to Stripe.
 *
 * Every price, count and date shown here comes from the hub's usage answer
 * (docs/spam-shield-api.md); none is typed in this plugin. The upgrade link
 * appears in the quota notice and on the settings page only.
 *
 * @package MshSpamShield
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pro upgrade, billing portal and the quota notice.
 */
class MSH_SS_Billing {

	const CAP          = 'manage_options';
	const DISMISS_META = 'mysitehandled_ss_quota_dismissed';
	const ANCHOR       = 'msh-ss-pro';

	/**
	 * The only hosts a hub-supplied link may open, per action.
	 */
	const HOSTS = array(
		'upgrade' => 'checkout.stripe.com',
		'billing' => 'billing.stripe.com',
	);

	/**
	 * Hook in.
	 */
	public static function register() {
		add_action( 'admin_post_msh_ss_upgrade', array( __CLASS__, 'handle_upgrade' ) );
		add_action( 'admin_post_msh_ss_billing', array( __CLASS__, 'handle_billing' ) );
		add_action( 'admin_post_msh_ss_dismiss_quota', array( __CLASS__, 'handle_dismiss_quota' ) );
	}

	/**
	 * The Pro block on the settings page: upgrade buttons, "not available", or
	 * Manage billing, from the usage answer.
	 *
	 * @param array $usage MSH_SS_Hub::usage().
	 */
	public static function render_pro_box( array $usage ) {
		if ( 'ok' !== $usage['status'] ) {
			return;
		}
		$pro     = $usage['pro'];
		$billing = $usage['billing'];
		$buttons = array_filter(
			array(
				'month' => $pro['prices']['month'],
				'year'  => $pro['prices']['year'],
			),
			'strlen'
		);
		$on_sale = $pro['available'] && $billing['can_upgrade'] && ! empty( $buttons );
		$soon    = ! $pro['available'] && 'pro' !== $usage['plan'];
		$dates   = self::pro_dates_line( $usage );

		if ( ! $on_sale && ! $soon && ! $billing['can_manage'] && '' === $dates ) {
			return;
		}

		echo '<div class="msh-ss-card" id="' . esc_attr( self::ANCHOR ) . '">';
		if ( '' !== $dates ) {
			echo '<p><strong>' . esc_html( $dates ) . '</strong></p>';
		}
		if ( $on_sale ) {
			if ( $pro['checks'] > 0 ) {
				/* translators: %s: number of checks a month on the Pro plan. */
				$heading = sprintf( __( 'Upgrade to Pro: %s checks a month', 'mysitehandled-spam-shield' ), number_format_i18n( $pro['checks'] ) );
			} else {
				$heading = __( 'Upgrade to Pro', 'mysitehandled-spam-shield' );
			}
			echo '<p><strong>' . esc_html( $heading ) . '</strong></p><p>';
			foreach ( $buttons as $interval => $label ) {
				self::button_form( 'msh_ss_upgrade', $label, 'primary', array( 'interval' => $interval ) );
			}
			echo '</p>';
		} elseif ( $soon ) {
			echo '<p><strong>' . esc_html__( 'Pro: not available', 'mysitehandled-spam-shield' ) . '</strong></p>';
		}
		if ( $billing['can_manage'] ) {
			echo '<p>';
			self::button_form( 'msh_ss_billing', __( 'Manage billing or cancel', 'mysitehandled-spam-shield' ), 'secondary', array() );
			echo '</p>';
		}
		if ( $on_sale || $billing['can_manage'] ) {
			echo '<p class="description">' . esc_html( self::statement_line() ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * "Pro plan · renews December 10, 2026", or "Pro plan · ends …" once a cancel is
	 * scheduled, from the usage answer's billing dates. On the hub's UTC day, the
	 * day the cancel email names. '' for a free key or a hub that sent no date.
	 *
	 * @param array $usage MSH_SS_Hub::usage(), status ok.
	 * @return string
	 */
	public static function pro_dates_line( array $usage ) {
		if ( 'pro' !== $usage['plan'] ) {
			return '';
		}
		$ends = self::reset_date( $usage['billing']['ends_at'] );
		if ( '' !== $ends ) {
			/* translators: %s: the date Pro ends, in the site's date format. */
			return sprintf( __( 'Pro plan · ends %s', 'mysitehandled-spam-shield' ), $ends );
		}
		$renews = self::reset_date( $usage['billing']['renews_at'] );
		if ( '' !== $renews ) {
			/* translators: %s: the date Pro renews, in the site's date format. */
			return sprintf( __( 'Pro plan · renews %s', 'mysitehandled-spam-shield' ), $renews );
		}
		return '';
	}

	/**
	 * The plain line about who takes a Pro payment and what the card statement shows.
	 * The privacy policy text carries the same sentence.
	 *
	 * @return string
	 */
	public static function statement_line() {
		/* translators: %s: the name on the card statement, such as MYSITEHANDLED.COM. */
		return sprintf( __( 'Payments are taken by Stripe; your card statement shows %s.', 'mysitehandled-spam-shield' ), MSH_SS_STATEMENT_DESCRIPTOR );
	}

	/**
	 * One admin-post.php button with its nonce.
	 *
	 * @param string $action admin-post action, also the nonce action.
	 * @param string $label  Button text.
	 * @param string $type   primary or secondary.
	 * @param array  $fields Extra hidden fields.
	 */
	private static function button_form( $action, $label, $type, array $fields ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 8px 0 0">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		wp_nonce_field( $action, '_wpnonce', false );
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	/**
	 * POST admin-post.php?action=msh_ss_upgrade.
	 */
	public static function handle_upgrade() {
		self::guard( 'msh_ss_upgrade' );
		// The nonce was checked in guard().
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$interval = isset( $_POST['interval'] ) ? sanitize_key( wp_unslash( $_POST['interval'] ) ) : '';
		self::go( MSH_SS_Hub::checkout( $interval ), 'upgrade' );
	}

	/**
	 * POST admin-post.php?action=msh_ss_billing.
	 */
	public static function handle_billing() {
		self::guard( 'msh_ss_billing' );
		self::go( MSH_SS_Hub::billing_portal(), 'billing' );
	}

	/**
	 * Capability first, then the nonce.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'mysitehandled-spam-shield' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Open the hub's link at Stripe, or come back to the settings page with
	 * the reason as a notice.
	 *
	 * @param array  $reply MSH_SS_Hub::checkout() or billing_portal().
	 * @param string $kind  upgrade or billing (picks the allowed host).
	 */
	private static function go( array $reply, $kind ) {
		$url = isset( $reply['url'] ) ? self::stripe_url( $reply['url'], $kind ) : '';
		if ( '' !== $url ) {
			// The host is allow-listed to Stripe by stripe_url(), which wp_safe_redirect() would refuse.
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			wp_redirect( $url );
			exit;
		}
		$code = isset( $reply['error'] ) ? $reply['error'] : 'bad_link';
		set_transient( self::error_key(), $code, MINUTE_IN_SECONDS );
		wp_safe_redirect( MSH_SS_Admin::url() );
		exit;
	}

	/**
	 * The link if it is an https address on exactly the Stripe host for this
	 * action (no credentials, no other port), else ''.
	 *
	 * @param string $url  Link the hub returned.
	 * @param string $kind upgrade or billing.
	 * @return string
	 */
	public static function stripe_url( $url, $kind ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( self::HOSTS[ $kind ], $parts['scheme'], $parts['host'] ) ) {
			return '';
		}
		if ( 'https' !== $parts['scheme'] || self::HOSTS[ $kind ] !== strtolower( $parts['host'] ) ) {
			return '';
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) ) {
			return '';
		}
		return esc_url_raw( $url, array( 'https' ) );
	}

	/**
	 * Transient holding this user's last billing error code.
	 *
	 * @return string
	 */
	private static function error_key() {
		return 'msh_ss_billing_error_' . get_current_user_id();
	}

	/**
	 * The reason the last upgrade or billing click did not reach Stripe, once.
	 */
	public static function render_error() {
		$code = get_transient( self::error_key() );
		if ( ! $code ) {
			return;
		}
		delete_transient( self::error_key() );
		$texts = array(
			'already_pro'     => __( 'This key is already on Pro. Use Manage billing or cancel below.', 'mysitehandled-spam-shield' ),
			'pro_unavailable' => __( 'Pro is not available. No checkout was opened.', 'mysitehandled-spam-shield' ),
			'no_subscription' => __( 'There is no billing to manage for this key yet.', 'mysitehandled-spam-shield' ),
			'bad_key'         => __( 'That key was not recognised. Paste the key from your email again.', 'mysitehandled-spam-shield' ),
			'no_key'          => __( 'Paste your key first.', 'mysitehandled-spam-shield' ),
			'rate_limited'    => __( 'Too many tries just now. Wait a minute and try again.', 'mysitehandled-spam-shield' ),
			'bad_interval'    => __( 'Choose monthly or yearly.', 'mysitehandled-spam-shield' ),
			'site_mismatch'   => __( 'This key is in use on another site, so nothing was opened. Use the button at the top of this page to move it here.', 'mysitehandled-spam-shield' ),
			'bad_link'        =>__( 'mysitehandled.com sent an address we did not recognise, so it was not opened. Please try again.', 'mysitehandled-spam-shield' ),
			'unreachable'     => __( 'Could not reach mysitehandled.com just now. Please try again in a minute.', 'mysitehandled-spam-shield' ),
		);
		if ( ! isset( $texts[ $code ] ) ) {
			$code = 'unreachable';
		}
		printf( '<div class="notice notice-error inline"><p>%s</p></div>', esc_html( $texts[ $code ] ) );
	}

	/**
	 * The quota-spent notice, on the dashboard, the Plugins list and Settings →
	 * Spam Shield only (MSH_SS_Admin::on_a_notice_screen), until dismissed for
	 * the period: when checks come back, and for a free key how to get more.
	 */
	public static function quota_notice() {
		if ( ! MSH_SS_Admin::on_a_notice_screen() ) {
			return;
		}
		$quota_at = (int) get_option( MSH_SS_Hub::QUOTA_OPTION, 0 );
		if ( ! $quota_at || gmdate( 'Y-m', $quota_at ) !== gmdate( 'Y-m' ) || '' === MSH_SS_Hub::key() ) {
			return;
		}
		$usage = MSH_SS_Hub::usage();
		$ok    = 'ok' === $usage['status'];
		if ( $ok && $usage['used'] < $usage['quota'] ) {
			return; // Checks are back, or the key is on a bigger plan.
		}
		$period = $ok && '' !== $usage['period_ends_at'] ? $usage['period_ends_at'] : gmdate( 'Y-m' );
		if ( get_user_meta( get_current_user_id(), self::DISMISS_META, true ) === $period ) {
			return;
		}

		$resets = self::reset_date( $ok ? $usage['period_ends_at'] : '' );
		$link   = '';
		if ( '' === $resets ) {
			$text = __( 'Your checks for this month are used up. Messages are delivered unscreened until next month starts.', 'mysitehandled-spam-shield' );
		} elseif ( 'pro' === $usage['plan'] ) {
			/* translators: %s: the date checks come back, in the site's date format. */
			$text = sprintf( __( 'Your Pro checks are used up until %s. Messages are delivered unscreened until then.', 'mysitehandled-spam-shield' ), $resets );
		} else {
			/* translators: %s: the date checks come back, in the site's date format. */
			$text = sprintf( __( 'Free checks used up until %s. Messages are delivered unscreened until then.', 'mysitehandled-spam-shield' ), $resets );
			$pro  = $usage['pro'];
			if ( $pro['available'] && $usage['billing']['can_upgrade'] && '' !== $pro['prices']['month'] ) {
				/* translators: 1: Pro monthly price such as $9/month, 2: number of checks a month on Pro. */
				$link = sprintf( __( 'Upgrade to Pro: %1$s for %2$s checks a month.', 'mysitehandled-spam-shield' ), $pro['prices']['month'], number_format_i18n( $pro['checks'] ) );
			} elseif ( ! $pro['available'] ) {
				$text .= ' ' . __( 'Pro is not available.', 'mysitehandled-spam-shield' );
			}
		}

		echo '<div class="notice notice-warning"><p>' . esc_html( $text );
		if ( '' !== $link ) {
			printf( ' <a href="%s">%s</a>', esc_url( MSH_SS_Admin::url() . '#' . self::ANCHOR ), esc_html( $link ) );
		}
		$dismiss = wp_nonce_url( add_query_arg( 'action', 'msh_ss_dismiss_quota', admin_url( 'admin-post.php' ) ), 'msh_ss_dismiss_quota' );
		printf( ' <a href="%s">%s</a>', esc_url( $dismiss ), esc_html__( 'Dismiss for this month', 'mysitehandled-spam-shield' ) );
		echo '</p></div>';
	}

	/**
	 * A moment from the hub as a date in the site's date format. It is shown
	 * in UTC, the hub's own month boundary, so a reset date never reads later
	 * than the moment checks actually come back (and a Pro date is the day the
	 * hub's emails name).
	 *
	 * @param string $period_ends_at ISO 8601 from the usage answer.
	 * @return string '' when there is no usable date.
	 */
	private static function reset_date( $period_ends_at ) {
		$time = '' === $period_ends_at ? false : strtotime( $period_ends_at );
		if ( false === $time ) {
			return '';
		}
		return (string) wp_date( get_option( 'date_format' ), $time, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * GET admin-post.php?action=msh_ss_dismiss_quota: hide the notice for the
	 * rest of this period. It returns next period if the quota is spent again.
	 */
	public static function handle_dismiss_quota() {
		self::guard( 'msh_ss_dismiss_quota' );
		$usage  = MSH_SS_Hub::usage();
		$period = 'ok' === $usage['status'] && '' !== $usage['period_ends_at'] ? $usage['period_ends_at'] : gmdate( 'Y-m' );
		update_user_meta( get_current_user_id(), self::DISMISS_META, $period );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : MSH_SS_Admin::url() );
		exit;
	}
}
