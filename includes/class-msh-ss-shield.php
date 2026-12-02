<?php
/**
 * Decide, hold, deliver: the rules every form integration follows.
 *
 * - The hub answers deliver: the form's mail goes out as normal.
 * - The hub answers spam or drop: the message is held, no mail is sent, nobody is told.
 * - Any hub fault, or a hold that cannot be stored: the mail goes out. Nothing is lost.
 *
 * @package MshSpamShield
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The form-independent core.
 */
class MSH_SS_Shield {

	/**
	 * Per-source senders that send a held message's original form mail.
	 *
	 * @var array<string, callable>
	 */
	private static $senders = array();

	/**
	 * Register how a source re-sends its mail on release.
	 *
	 * @param string   $source Source slug (cf7, wpforms).
	 * @param callable $sender Receives the stored payload, returns bool sent.
	 */
	public static function register_sender( $source, callable $sender ) {
		self::$senders[ $source ] = $sender;
	}

	/**
	 * Check one submission. True: send the form's mail now. False: it was held.
	 *
	 * @param string $source  Source slug.
	 * @param array  $form    form_id, form_title.
	 * @param array  $message from_email, from_name, subject, body, phone, reply_to.
	 * @param array  $payload What the source needs to send the mail later.
	 * @return bool
	 */
	public static function screen( $source, array $form, array $message, array $payload ) {
		try {
			return self::screen_or_throw( $source, $form, $message, $payload );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/**
	 * The body of screen(); any exception it throws means deliver.
	 *
	 * @param string $source  Source slug.
	 * @param array  $form    form_id, form_title.
	 * @param array  $message Message fields.
	 * @param array  $payload Mail payload.
	 * @return bool
	 */
	private static function screen_or_throw( $source, array $form, array $message, array $payload ) {
		$verdict = MSH_SS_Hub::check( $message );
		if ( 'deliver' === $verdict['action'] ) {
			return true;
		}

		$held = MSH_SS_Store::hold(
			array(
				'source'     => $source,
				'form_id'    => isset( $form['form_id'] ) ? $form['form_id'] : 0,
				'form_title' => isset( $form['form_title'] ) ? $form['form_title'] : '',
				'from_email' => isset( $message['from_email'] ) ? $message['from_email'] : '',
				'from_name'  => isset( $message['from_name'] ) ? $message['from_name'] : '',
				'subject'    => isset( $message['subject'] ) ? $message['subject'] : '',
				'body'       => isset( $message['body'] ) ? $message['body'] : '',
				'hub_action' => $verdict['action'],
				'reason'     => $verdict['reason'],
				'check_id'   => $verdict['check_id'],
				'payload'    => $payload,
			)
		);

		return 0 === $held;
	}

	/**
	 * "Not spam: deliver it". Sends the original mail, then tells the hub.
	 *
	 * @param int $id Held message id.
	 * @return string released | released_hub_failed | already | busy | failed | missing
	 */
	public static function release( $id ) {
		$row = MSH_SS_Store::find( $id );
		if ( null === $row ) {
			return 'missing';
		}
		if ( null !== $row['released_at'] ) {
			return 'already';
		}
		if ( ! MSH_SS_Store::claim_release( $id ) ) {
			return 'busy';
		}

		$sender = isset( self::$senders[ $row['source'] ] ) ? self::$senders[ $row['source'] ] : null;
		$sent   = false;
		if ( null !== $sender ) {
			try {
				$sent = (bool) call_user_func( $sender, $row['payload'] );
			} catch ( \Throwable $e ) {
				$sent = false;
			}
		}
		if ( ! $sent ) {
			MSH_SS_Store::unclaim_release( $id );
			return 'failed';
		}

		MSH_SS_Store::finish_release( $id );
		return MSH_SS_Hub::unmark( $row['from_email'] ) ? 'released' : 'released_hub_failed';
	}
}
