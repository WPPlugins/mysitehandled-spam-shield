<?php
/**
 * The mysitehandled.com spam hub client (contract: docs/spam-hub-api.md).
 *
 * Every fault answers "deliver": no key, a timeout, a network error, any
 * non-200, or a 200 without one of the three known actions.
 *
 * @package MshSpamShield
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Talks to the hub. Static: one site, one key.
 */
class MSH_SS_Hub {

	const KEY_OPTION   = 'mysitehandled_ss_key';
	const USAGE_CACHE  = 'mysitehandled_ss_usage';
	const EMAIL_MAX    = 255;
	const LIMITS       = array(
		'from_name' => 255,
		'subject'   => 1000,
		'body'      => 4000,
		'phone'     => 50,
	);
	const ACTIONS      = array( 'deliver', 'spam', 'drop' );
	const DEFAULT_URL  = 'https://mysitehandled.com';
	const QUOTA_REASON = 'quota_reached';
	const QUOTA_OPTION = 'mysitehandled_ss_quota_reached';

	/**
	 * Set while the hub says this key is bound to another site (HTTP 409
	 * site_mismatch): {bound_site, at}. Cleared by the next 200.
	 */
	const SITE_OPTION = 'mysitehandled_ss_site_mismatch';

	/**
	 * Set when the owner leaves for Stripe: {at, plan}. Until the plan changes
	 * (or BILLING_PENDING_SECONDS pass) usage() skips its cache.
	 */
	const BILLING_OPTION          = 'mysitehandled_ss_billing_pending';
	const BILLING_PENDING_SECONDS = 1800;
	const INTERVALS               = array( 'month', 'year' );

	/**
	 * Hub base URL. A MSH_SPAM_SHIELD_URL constant in wp-config.php overrides it (staging).
	 *
	 * @return string
	 */
	public static function base_url() {
		$url = defined( 'MSH_SPAM_SHIELD_URL' ) ? (string) constant( 'MSH_SPAM_SHIELD_URL' ) : self::DEFAULT_URL;
		return untrailingslashit( $url );
	}

	/**
	 * The saved key, or ''.
	 *
	 * @return string
	 */
	public static function key() {
		return (string) get_option( self::KEY_OPTION, '' );
	}

	/**
	 * The state of a key bound to another site, or null while the hub serves this one.
	 *
	 * @return array{bound_site:string,at:int}|null bound_site is '' when the hub did not name a usable host.
	 */
	public static function mismatch() {
		$state = get_option( self::SITE_OPTION, false );
		if ( ! is_array( $state ) ) {
			return null;
		}
		return array(
			'bound_site' => isset( $state['bound_site'] ) ? (string) $state['bound_site'] : '',
			'at'         => isset( $state['at'] ) ? (int) $state['at'] : 0,
		);
	}

	/**
	 * Ask the hub about one message.
	 *
	 * @param array $message from_email (required), from_name, subject, body, phone, reply_to.
	 * @return array{action:string,reason:string,check_id:string}
	 */
	public static function check( array $message ) {
		$deliver = array(
			'action'   => 'deliver',
			'reason'   => 'hub_unavailable',
			'check_id' => '',
		);

		$key = self::key();
		if ( '' === $key ) {
			$deliver['reason'] = 'no_key';
			return $deliver;
		}
		if ( ! self::sendable_email( isset( $message['from_email'] ) ? $message['from_email'] : '' ) ) {
			$deliver['reason'] = 'no_sender';
			return $deliver;
		}

		$payload = array( 'channel' => 'form' );
		foreach ( array( 'from_email', 'from_name', 'subject', 'body', 'phone', 'reply_to' ) as $field ) {
			if ( isset( $message[ $field ] ) && '' !== $message[ $field ] ) {
				$payload[ $field ] = (string) $message[ $field ];
			}
		}
		foreach ( self::LIMITS as $field => $max ) {
			if ( isset( $payload[ $field ] ) ) {
				$payload[ $field ] = mb_substr( $payload[ $field ], 0, $max );
			}
		}
		if ( isset( $payload['reply_to'] ) && ! self::sendable_email( $payload['reply_to'] ) ) {
			unset( $payload['reply_to'] );
		}

		$response = self::request( 'POST', '/api/spam/check', $payload );
		if ( null === $response ) {
			return $deliver;
		}

		$action = isset( $response['action'] ) ? $response['action'] : '';
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return $deliver;
		}

		$reason = isset( $response['reason'] ) ? sanitize_key( $response['reason'] ) : '';
		if ( self::QUOTA_REASON === $reason ) {
			update_option( self::QUOTA_OPTION, time(), false );
		} else {
			delete_option( self::QUOTA_OPTION );
		}
		delete_transient( self::USAGE_CACHE );

		return array(
			'action'   => $action,
			'reason'   => $reason,
			'check_id' => isset( $response['check_id'] ) ? sanitize_text_field( $response['check_id'] ) : '',
		);
	}

	/**
	 * A valid address within the hub's 255-character limit. A longer one would
	 * be refused with a 422, so it is never sent (the message is delivered).
	 *
	 * @param string $email Address.
	 * @return bool
	 */
	private static function sendable_email( $email ) {
		return '' !== $email && strlen( $email ) <= self::EMAIL_MAX && false !== is_email( $email );
	}

	/**
	 * Tell the hub the owner says this sender is not spam.
	 *
	 * @param string $from_email Sender address.
	 * @return bool Whether the hub took it.
	 */
	public static function unmark( $from_email ) {
		if ( '' === self::key() || ! self::sendable_email( $from_email ) ) {
			return false;
		}
		return null !== self::request( 'POST', '/api/spam/unmark', array( 'from_email' => $from_email ) );
	}

	/**
	 * Plan, checks used this month and what Pro costs, cached briefly.
	 *
	 * While a visit to Stripe is pending (the owner left for checkout or the
	 * billing portal and may be back) each call reads the hub afresh, until
	 * the plan changes or BILLING_PENDING_SECONDS pass, so the page shows the
	 * new plan at once instead of after the 5-minute cache.
	 *
	 * @param bool $fresh Skip the cache.
	 * @return array{status:string,plan?:string,used?:int,quota?:int,period_ends_at?:string,pro?:array,billing?:array}
	 */
	public static function usage( $fresh = false ) {
		if ( '' === self::key() ) {
			return array( 'status' => 'no_key' );
		}
		$pending = self::billing_pending();
		if ( ! $fresh && ! $pending ) {
			$cached = get_transient( self::USAGE_CACHE );
			// An entry cached by an older version of this plugin has no Pro fields, or no Pro dates: read again.
			if ( is_array( $cached ) && ( 'ok' !== $cached['status'] || ( isset( $cached['pro'], $cached['billing'] ) && array_key_exists( 'ends_at', $cached['billing'] ) ) ) ) {
				return $cached;
			}
		}

		$code     = 0;
		$response = self::request( 'GET', '/api/shield/usage', null, $code );
		if ( null === $response ) {
			$status = 'unreachable';
			if ( 401 === $code ) {
				$status = 'bad_key';
			} elseif ( 409 === $code && null !== self::mismatch() ) {
				$status = 'site_mismatch';
			}
			$usage = array( 'status' => $status );
		} else {
			$pro     = isset( $response['pro'] ) && is_array( $response['pro'] ) ? $response['pro'] : array();
			$prices  = isset( $pro['prices'] ) && is_array( $pro['prices'] ) ? $pro['prices'] : array();
			$billing = isset( $response['billing'] ) && is_array( $response['billing'] ) ? $response['billing'] : array();
			$usage   = array(
				'status'         => 'ok',
				'plan'           => isset( $response['plan'] ) ? sanitize_key( $response['plan'] ) : 'free',
				'used'           => isset( $response['used'] ) ? (int) $response['used'] : 0,
				'quota'          => isset( $response['quota'] ) ? (int) $response['quota'] : 0,
				'period_ends_at' => isset( $response['period_ends_at'] ) ? sanitize_text_field( $response['period_ends_at'] ) : '',
				'pro'            => array(
					'available' => ! empty( $pro['available'] ),
					'checks'    => isset( $pro['checks'] ) ? (int) $pro['checks'] : 0,
					'prices'    => array(
						'month' => self::price_label( $prices, 'month' ),
						'year'  => self::price_label( $prices, 'year' ),
					),
				),
				'billing'        => array(
					'can_upgrade' => ! empty( $billing['can_upgrade'] ),
					'can_manage'  => ! empty( $billing['can_manage'] ),
					// When Pro renews, or ends once a cancel is scheduled: ISO 8601 UTC, '' when the hub sent none.
					'renews_at'   => self::iso_date( $billing, 'renews_at' ),
					'ends_at'     => self::iso_date( $billing, 'ends_at' ),
				),
			);
			if ( $pending && $usage['plan'] !== $pending['plan'] ) {
				delete_option( self::BILLING_OPTION );
			}
		}

		// A key bound elsewhere is read again every minute, so a confirmed move shows up soon.
		set_transient( self::USAGE_CACHE, $usage, 'site_mismatch' === $usage['status'] ? MINUTE_IN_SECONDS : MSH_SS_USAGE_CACHE_SECONDS );
		return $usage;
	}

	/**
	 * One price label ("$9/month") from the usage answer's pro.prices.
	 *
	 * @param array  $prices   pro.prices.
	 * @param string $interval month or year.
	 * @return string
	 */
	private static function price_label( array $prices, $interval ) {
		if ( isset( $prices[ $interval ]['label'] ) && is_string( $prices[ $interval ]['label'] ) ) {
			return sanitize_text_field( $prices[ $interval ]['label'] );
		}
		return '';
	}

	/**
	 * One date from the usage answer's billing block, if it is a string PHP can read as a time.
	 *
	 * @param array  $billing billing.
	 * @param string $field   renews_at or ends_at.
	 * @return string The ISO 8601 text, or ''.
	 */
	private static function iso_date( array $billing, $field ) {
		if ( ! isset( $billing[ $field ] ) || ! is_string( $billing[ $field ] ) ) {
			return '';
		}
		$value = sanitize_text_field( $billing[ $field ] );
		return false === strtotime( $value ) ? '' : $value;
	}

	/**
	 * The pending visit to Stripe, or null once the plan changed or it went stale.
	 *
	 * @return array{at:int,plan:string}|null
	 */
	private static function billing_pending() {
		$pending = get_option( self::BILLING_OPTION, false );
		if ( false === $pending ) {
			return null;
		}
		if ( ! is_array( $pending ) || ! isset( $pending['at'], $pending['plan'] ) || time() - (int) $pending['at'] > self::BILLING_PENDING_SECONDS ) {
			delete_option( self::BILLING_OPTION );
			return null;
		}
		return $pending;
	}

	/**
	 * Ask for a Stripe Checkout link for Pro. The body carries this settings page's
	 * address as return_url, so the owner lands back on it after paying or cancelling.
	 *
	 * @param string $interval month or year.
	 * @return array{url?:string,error?:string} A url, or an error code: already_pro, pro_unavailable, bad_interval, bad_key, rate_limited, unreachable.
	 */
	public static function checkout( $interval ) {
		if ( ! in_array( $interval, self::INTERVALS, true ) ) {
			return array( 'error' => 'bad_interval' );
		}
		return self::billing_call(
			'/api/shield/checkout',
			array(
				'interval'   => $interval,
				'return_url' => MSH_SS_Admin::url(),
			)
		);
	}

	/**
	 * Ask for a Stripe Billing Portal link (manage billing or cancel).
	 *
	 * @return array{url?:string,error?:string} A url, or an error code: no_subscription, bad_key, rate_limited, unreachable.
	 */
	public static function billing_portal() {
		return self::billing_call( '/api/shield/billing-portal', array( 'return_url' => MSH_SS_Admin::url() ) );
	}

	/**
	 * Ask the hub to email the account's address a link that moves this key to this site.
	 *
	 * @return array{sent?:bool,error?:string} sent, or an error code: no_key, not_needed (already bound here, nothing sent), bad_key, no_site (the hub could not read this site's address), rate_limited, refused, unreachable.
	 */
	public static function move() {
		if ( '' === self::key() ) {
			return array( 'error' => 'no_key' );
		}
		$code  = 0;
		$reply = self::request( 'POST', '/api/shield/move', null, $code, true );
		if ( 202 === $code && is_array( $reply ) && ! empty( $reply['sent'] ) ) {
			return array( 'sent' => true );
		}
		// 200 sent:false: the key already serves this site (or the call just bound it). No email; request() cleared the mismatch.
		if ( 200 === $code && is_array( $reply ) && isset( $reply['sent'] ) && false === $reply['sent'] ) {
			delete_transient( self::USAGE_CACHE );
			return array( 'error' => 'not_needed' );
		}
		if ( 401 === $code ) {
			return array( 'error' => 'bad_key' );
		}
		if ( 422 === $code ) {
			return array( 'error' => 'no_site' );
		}
		if ( 429 === $code ) {
			return array( 'error' => 'rate_limited' );
		}
		if ( 409 === $code ) {
			return array( 'error' => 'refused' );
		}
		return array( 'error' => 'unreachable' );
	}

	/**
	 * One billing call: the link, or why there is none. A link starts a
	 * pending visit to Stripe (see usage()).
	 *
	 * @param string     $path API path.
	 * @param array|null $body JSON body.
	 * @return array{url?:string,error?:string}
	 */
	private static function billing_call( $path, $body ) {
		if ( '' === self::key() ) {
			return array( 'error' => 'no_key' );
		}
		$cached = get_transient( self::USAGE_CACHE );
		$plan   = is_array( $cached ) && isset( $cached['plan'] ) ? $cached['plan'] : 'free';
		$code   = 0;
		$reply  = self::request( 'POST', $path, $body, $code, true );

		if ( 200 === $code && is_array( $reply ) && isset( $reply['url'] ) && is_string( $reply['url'] ) ) {
			update_option(
				self::BILLING_OPTION,
				array(
					'at'   => time(),
					'plan' => $plan,
				),
				false
			);
			delete_transient( self::USAGE_CACHE );
			return array( 'url' => $reply['url'] );
		}
		if ( 401 === $code ) {
			return array( 'error' => 'bad_key' );
		}
		if ( 429 === $code ) {
			return array( 'error' => 'rate_limited' );
		}
		if ( 422 === $code ) {
			return array( 'error' => 'bad_interval' );
		}
		$error = is_array( $reply ) && isset( $reply['error'] ) ? sanitize_key( $reply['error'] ) : '';
		if ( in_array( $code, array( 409, 503 ), true ) && in_array( $error, array( 'already_pro', 'pro_unavailable', 'no_subscription', 'site_mismatch' ), true ) ) {
			delete_transient( self::USAGE_CACHE );
			return array( 'error' => $error );
		}
		return array( 'error' => 'unreachable' );
	}

	/**
	 * One JSON call. Returns the decoded 200 body, or null on any fault.
	 *
	 * @param string     $method   GET or POST.
	 * @param string     $path     API path.
	 * @param array|null $body     JSON body for POST.
	 * @param int        $code     Set to the HTTP status (0 on a network error).
	 * @param bool       $any_code Also return the decoded body of a non-200 answer (a billing refusal names its reason).
	 * @return array|null
	 */
	private static function request( $method, $path, $body = null, &$code = 0, $any_code = false ) {
		$args = array(
			'method'      => $method,
			'timeout'     => MSH_SS_TIMEOUT,
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . self::key(),
				'Accept'        => 'application/json',
				// A key serves one site: the hub binds it to the first address it sees.
				'X-MSH-Site'    => esc_url_raw( home_url( '/' ) ),
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( self::base_url() . $path, $args );
		if ( is_wp_error( $response ) ) {
			$code = 0;
			return null;
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : null;
		self::note_site( $code, $decoded );

		if ( 200 !== $code && ! $any_code ) {
			return null;
		}
		return $decoded;
	}

	/**
	 * Remember a 409 site_mismatch from any endpoint; forget it on the next 200.
	 *
	 * @param int        $code HTTP status.
	 * @param array|null $body Decoded body.
	 */
	private static function note_site( $code, $body ) {
		if ( 200 === $code ) {
			if ( false !== get_option( self::SITE_OPTION, false ) ) {
				delete_option( self::SITE_OPTION );
			}
			return;
		}
		if ( 409 !== $code || ! is_array( $body ) || ! isset( $body['error'] ) || 'site_mismatch' !== $body['error'] ) {
			return;
		}
		$host = isset( $body['bound_site'] ) && is_string( $body['bound_site'] ) ? strtolower( trim( $body['bound_site'] ) ) : '';
		if ( ! preg_match( '/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $host ) ) {
			$host = '';
		}
		update_option(
			self::SITE_OPTION,
			array(
				'bound_site' => $host,
				'at'         => time(),
			),
			false
		);
		delete_transient( self::USAGE_CACHE );
	}
}
