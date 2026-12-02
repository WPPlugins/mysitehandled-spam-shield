<?php
/**
 * Contact Form 7 and WPForms: screen each submission before its mail goes out.
 *
 * Contact Form 7 (includes/submission.php): the action `wpcf7_before_send_mail`
 * runs with the submission current, then the filter `wpcf7_skip_mail` decides
 * whether its mail is sent. A skipped mail still shows the visitor success.
 *
 * WPForms (includes/class-process.php): the action `wpforms_process_entry_saved`
 * runs once per submission, then `entry_email()` asks the filter
 * `wpforms_entry_email` whether to send the notifications. Releasing calls
 * `entry_email()` again, so the form's own notifications go out.
 *
 * @package MshSpamShield
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The two form integrations.
 */
class MSH_SS_Forms {

	/**
	 * Field types left out of the message text sent to the hub. The privacy text
	 * and the readme name each one in plain words; a test ties the two together.
	 */
	const SKIPPED_TYPES = array( 'submit', 'file', 'acceptance', 'quiz', 'captchac', 'captchar', 'hidden', 'honeypot' );

	/**
	 * Form ids held in this request, per source.
	 *
	 * @var array<string, array<int, bool>>
	 */
	private static $held = array(
		'cf7'     => array(),
		'wpforms' => array(),
	);

	/**
	 * True while a held WPForms message is being released.
	 *
	 * @var bool
	 */
	private static $releasing = false;

	/**
	 * Hook in. Runs on plugins_loaded.
	 */
	public static function register() {
		add_action( 'wpcf7_before_send_mail', array( __CLASS__, 'cf7_before_send_mail' ), 10, 3 );
		add_filter( 'wpcf7_skip_mail', array( __CLASS__, 'cf7_skip_mail' ), 10, 2 );
		add_action( 'wpforms_process_entry_saved', array( __CLASS__, 'wpforms_entry_saved' ), 10, 4 );
		add_filter( 'wpforms_entry_email', array( __CLASS__, 'wpforms_entry_email' ), 10, 4 );

		MSH_SS_Shield::register_sender( 'cf7', array( __CLASS__, 'send_mails' ) );
		MSH_SS_Shield::register_sender( 'wpforms', array( __CLASS__, 'wpforms_send' ) );
	}

	/**
	 * The form plugins this one screens that are active now, by name.
	 *
	 * The msh_ss_active_form_plugins filter lets the tests stand in for a site
	 * with either, both or neither plugin.
	 *
	 * @return string[] Display names: 'Contact Form 7' and/or 'WPForms'.
	 */
	public static function active_plugins() {
		$active = array();
		if ( function_exists( 'wpcf7_mail_replace_tags' ) ) {
			$active[] = 'Contact Form 7';
		}
		if ( function_exists( 'wpforms' ) ) {
			$active[] = 'WPForms';
		}
		return (array) apply_filters( 'msh_ss_active_form_plugins', $active );
	}

	/**
	 * Contact Form 7: ask the hub, and remember a hold for `wpcf7_skip_mail`.
	 *
	 * @param object $contact_form WPCF7_ContactForm.
	 * @param bool   $abort        Whether another plugin already aborted.
	 * @param object $submission   WPCF7_Submission.
	 */
	public static function cf7_before_send_mail( $contact_form, $abort = false, $submission = null ) {
		// The hold belongs to this submission only: clear any earlier one in this request.
		unset( self::$held['cf7'][ (int) $contact_form->id() ] );
		if ( $abort || ! $submission || ! function_exists( 'wpcf7_mail_replace_tags' ) ) {
			return;
		}

		$mails = array();
		foreach ( array( 'mail', 'mail_2' ) as $name ) {
			$template = $contact_form->prop( $name );
			if ( is_array( $template ) && ( 'mail' === $name || ! empty( $template['active'] ) ) ) {
				$mails[] = self::cf7_compose( $template );
			}
		}

		$fields = array();
		foreach ( $contact_form->scan_form_tags() as $tag ) {
			if ( '' !== $tag->name ) {
				$fields[] = array(
					'type'  => $tag->basetype,
					'label' => $tag->name,
					'value' => $submission->get_posted_data( $tag->name ),
				);
			}
		}

		$message = self::message_from_fields( $fields );
		if ( isset( $mails[0]['reply_to'] ) ) {
			$message['reply_to'] = $mails[0]['reply_to'];
		}

		$form = array(
			'form_id'    => (int) $contact_form->id(),
			'form_title' => (string) $contact_form->title(),
		);
		if ( ! MSH_SS_Shield::screen( 'cf7', $form, $message, array( 'mails' => $mails ) ) ) {
			self::$held['cf7'][ $form['form_id'] ] = true;
		}
	}

	/**
	 * Contact Form 7: skip the mail of a held submission.
	 *
	 * @param bool   $skip         Already skipped.
	 * @param object $contact_form WPCF7_ContactForm.
	 * @return bool
	 */
	public static function cf7_skip_mail( $skip, $contact_form ) {
		return $skip || isset( self::$held['cf7'][ (int) $contact_form->id() ] );
	}

	/**
	 * Contact Form 7: build one mail as WPCF7_Mail would, while the submission is current.
	 *
	 * @param array $template A CF7 mail template.
	 * @return array{to:string,subject:string,message:string,headers:array,reply_to?:string}
	 */
	private static function cf7_compose( array $template ) {
		$template = wp_parse_args(
			$template,
			array(
				'subject'            => '',
				'sender'             => '',
				'body'               => '',
				'recipient'          => '',
				'additional_headers' => '',
			)
		);
		$html     = ! empty( $template['use_html'] );
		$body     = wpcf7_mail_replace_tags(
			$template['body'],
			array(
				'html'          => $html,
				'exclude_blank' => ! empty( $template['exclude_blank'] ),
			)
		);

		$headers = array( 'From: ' . str_replace( array( "\r", "\n" ), '', wpcf7_mail_replace_tags( $template['sender'] ) ) );
		if ( $html ) {
			$headers[] = 'Content-Type: text/html';
			if ( ! preg_match( '%<html[>\s].*</html>%is', $body ) ) {
				$body = "<!doctype html>\n<html>\n<body>\n" . $body . "\n</body>\n</html>";
			}
		}
		$mail = array();
		foreach ( explode( "\n", str_replace( "\r\n", "\n", wpcf7_mail_replace_tags( $template['additional_headers'] ) ) ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$headers[] = $line;
			if ( preg_match( '/^Reply-To:\s*(?:.*<)?([^<>\s]+@[^<>\s]+)>?\s*$/i', $line, $match ) && is_email( $match[1] ) ) {
				$mail['reply_to'] = $match[1];
			}
		}

		return array_merge(
			$mail,
			array(
				'to'      => str_replace( array( "\r", "\n" ), '', wpcf7_mail_replace_tags( $template['recipient'] ) ),
				'subject' => str_replace( array( "\r", "\n" ), '', wpcf7_mail_replace_tags( $template['subject'] ) ),
				'message' => $body,
				'headers' => $headers,
			)
		);
	}

	/**
	 * WPForms: ask the hub once per submission, before its notifications.
	 *
	 * @param array $fields    Processed fields.
	 * @param array $entry     Raw submission.
	 * @param array $form_data Form settings.
	 * @param int   $entry_id  Entry id (0 in WPForms Lite).
	 */
	public static function wpforms_entry_saved( $fields, $entry, $form_data, $entry_id = 0 ) {
		// The hold belongs to this submission only: clear any earlier one in this request.
		unset( self::$held['wpforms'][ isset( $form_data['id'] ) ? (int) $form_data['id'] : 0 ] );
		if ( empty( $form_data['settings']['notification_enable'] ) ) {
			return;
		}

		$list = array();
		foreach ( (array) $fields as $field ) {
			$list[] = array(
				'type'  => isset( $field['type'] ) ? $field['type'] : '',
				'label' => isset( $field['name'] ) ? $field['name'] : '',
				'value' => isset( $field['value'] ) ? $field['value'] : '',
			);
		}

		$form_id = isset( $form_data['id'] ) ? (int) $form_data['id'] : 0;
		$form    = array(
			'form_id'    => $form_id,
			'form_title' => isset( $form_data['settings']['form_title'] ) ? $form_data['settings']['form_title'] : '',
		);
		$payload = array(
			'fields'    => $fields,
			'entry'     => $entry,
			'form_data' => $form_data,
			'entry_id'  => (int) $entry_id,
		);
		if ( ! MSH_SS_Shield::screen( 'wpforms', $form, self::message_from_fields( $list ), $payload ) ) {
			self::$held['wpforms'][ $form_id ] = true;
		}
	}

	/**
	 * WPForms: send no notification for a held submission.
	 *
	 * @param bool  $send      Whether to send.
	 * @param array $fields    Fields.
	 * @param array $entry     Raw submission.
	 * @param array $form_data Form settings.
	 * @return bool
	 */
	public static function wpforms_entry_email( $send, $fields = array(), $entry = array(), $form_data = array() ) {
		if ( self::$releasing || ! $send ) {
			return $send;
		}
		$form_id = isset( $form_data['id'] ) ? (int) $form_data['id'] : 0;
		return ! isset( self::$held['wpforms'][ $form_id ] );
	}

	/**
	 * WPForms release: run its own notification sender with the stored submission.
	 *
	 * @param array $payload fields, entry, form_data, entry_id.
	 * @return bool False when WPForms is gone or WordPress reported a failed mail.
	 */
	public static function wpforms_send( array $payload ) {
		$process = function_exists( 'wpforms' ) ? wpforms()->obj( 'process' ) : null;
		if ( ! $process || ! method_exists( $process, 'entry_email' ) || empty( $payload['form_data'] ) ) {
			return false;
		}
		self::$releasing = true;
		try {
			return self::sent_without_mail_failure(
				function () use ( $process, $payload ) {
					$process->entry_email( (array) $payload['fields'], (array) $payload['entry'], (array) $payload['form_data'], (int) $payload['entry_id'], 'entry' );
				}
			);
		} finally {
			self::$releasing = false;
		}
	}

	/**
	 * Run a send that reports no result (WPForms' entry_email()) and say whether
	 * WordPress reported a failed mail during it (`wp_mail_failed`). Only an
	 * explicit failure counts: WPForms may queue its mail, and some mailers
	 * replace wp_mail(), so a missing success signal is not a failure.
	 *
	 * @param callable $send The send.
	 * @return bool
	 */
	public static function sent_without_mail_failure( callable $send ) {
		$failed = false;
		$listen = function () use ( &$failed ) {
			$failed = true;
		};
		add_action( 'wp_mail_failed', $listen );
		try {
			call_user_func( $send );
		} finally {
			remove_action( 'wp_mail_failed', $listen );
		}
		return ! $failed;
	}

	/**
	 * Contact Form 7 release: send the mails composed at submission.
	 *
	 * @param array $payload mails.
	 * @return bool Whether the first (owner) mail went out.
	 */
	public static function send_mails( array $payload ) {
		$mails = isset( $payload['mails'] ) ? (array) $payload['mails'] : array();
		if ( empty( $mails ) ) {
			return false;
		}
		$sent = false;
		foreach ( array_values( $mails ) as $i => $mail ) {
			$ok = wp_mail( $mail['to'], $mail['subject'], $mail['message'], $mail['headers'] );
			if ( 0 === $i ) {
				$sent = $ok;
			}
		}
		return $sent;
	}

	/**
	 * Turn a form's fields into what the hub reads.
	 *
	 * @param array $fields Each: type, label, value.
	 * @return array from_email, from_name, subject, body, phone.
	 */
	public static function message_from_fields( array $fields ) {
		$message = array(
			'from_email' => '',
			'from_name'  => '',
			'subject'    => '',
			'body'       => '',
			'phone'      => '',
		);
		$lines   = array();
		foreach ( $fields as $field ) {
			$type  = (string) $field['type'];
			$label = (string) $field['label'];
			$value = is_array( $field['value'] ) ? implode( ', ', array_map( 'strval', array_filter( $field['value'], 'is_scalar' ) ) ) : (string) $field['value'];
			$value = trim( $value );
			if ( '' === $value || in_array( $type, self::SKIPPED_TYPES, true ) ) {
				continue;
			}

			if ( 'email' === $type && '' === $message['from_email'] ) {
				$message['from_email'] = sanitize_email( $value );
			} elseif ( 'tel' === $type || 'phone' === $type ) {
				$message['phone'] = '' === $message['phone'] ? $value : $message['phone'];
			} elseif ( '' === $message['from_name'] && ( 'name' === $type || ( 'text' === $type && false !== stripos( $label, 'name' ) ) ) ) {
				$message['from_name'] = $value;
			} elseif ( '' === $message['subject'] && false !== stripos( $label, 'subject' ) ) {
				$message['subject'] = $value;
			} elseif ( 'textarea' === $type ) {
				$lines[] = $value;
			} else {
				$lines[] = $label . ': ' . $value;
			}
		}
		$message['body'] = implode( "\n", $lines );
		return $message;
	}
}
