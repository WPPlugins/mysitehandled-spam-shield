<?php
/**
 * The text Spam Shield adds to Settings → Privacy → Policy Guide, so a site
 * owner can paste into their privacy policy what happens to a visitor's
 * message. Every number reads from the MSH_SS_* constants in the main file;
 * the server side is config/spam.php and docs/spam-hub-api.md in the
 * MySiteHandled repository.
 *
 * @package MshSpamShield
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Privacy policy content.
 */
class MSH_SS_Privacy {

	const PRIVACY_URL = 'https://mysitehandled.com/privacy#spam-shield';
	const TERMS_URL   = 'https://mysitehandled.com/terms';

	/**
	 * Anthropic's own published retention text for API inputs and outputs, and the
	 * number it gives: "we automatically delete inputs and outputs on our backend
	 * within 30 days of receipt or generation" (read 2026-11-10; page dated
	 * July 1, 2026). Re-read the page before changing either.
	 */
	const ANTHROPIC_RETENTION_URL  = 'https://privacy.claude.com/en/articles/7996866-how-long-do-you-store-my-organization-s-data';
	const ANTHROPIC_RETENTION_DAYS = 30;

	/**
	 * Hook in.
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'add_content' ) );
	}

	/**
	 * Hand the suggested text to WordPress.
	 */
	public static function add_content() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'MySiteHandled Spam Shield', wp_kses_post( self::content() ) );
		}
	}

	/**
	 * The suggested policy text, as HTML.
	 *
	 * @return string
	 */
	public static function content() {
		$paragraphs = array(
			'<h2>' . esc_html__( 'Contact form messages checked for spam', 'mysitehandled-spam-shield' ) . '</h2>',
			'<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text. Check it against how you use the plugin and edit it to suit your site.', 'mysitehandled-spam-shield' ) . '</p>',
			'<h3>' . esc_html__( 'What is sent, and when', 'mysitehandled-spam-shield' ) . '</h3>',
			'<p>' . esc_html__( 'When someone sends a message through a Contact Form 7 or WPForms form on this site, the name, email address, phone number, subject and message they entered, any other answers on the form (not file uploads, hidden fields, spam-trap fields, consent checkboxes, quiz answers, captcha answers or the submit button) added to the message, and the Reply-To email address when the form\'s email has one, are sent to MySiteHandled (mysitehandled.com) to check whether the message is spam. This happens once for each message, before the form\'s email is sent. If a site administrator presses "Not spam: deliver it" on a held message, the sender\'s email address is sent too.', 'mysitehandled-spam-shield' ) . '</p>',
			'<p>' . esc_html__( 'Nothing else about the visitor is sent: not their IP address, browser or device details, or the page they were on. The request comes from this site\'s server, so MySiteHandled\'s server sees that server\'s IP address, never the visitor\'s, and does not save it with the message or the record of the check.', 'mysitehandled-spam-shield' ) . '</p>',
			'<h3>' . esc_html__( 'Who checks the message', 'mysitehandled-spam-shield' ) . '</h3>',
			'<p>' . esc_html__( 'MySiteHandled checks the message with its own rules and sender lists first. When they cannot decide, the MySiteHandled server sends the sender\'s name, email address, phone number, subject and message text, with any other answers from the form, and that it came from a contact form, to Anthropic\'s API, together with a one-line description of the business if MySiteHandled has set one for this site (it is empty unless MySiteHandled staff add one, and nothing a visitor sends can change it), so the model can tell a real enquiry from a sales pitch. Anthropic\'s AI model (Claude) reads them to decide whether the message is spam. The Reply-To address is not sent to Anthropic. Under Anthropic\'s commercial terms, Anthropic may not train its models on this content.', 'mysitehandled-spam-shield' ) . '</p>',
			'<p>' . sprintf(
				/* translators: 1: number of days, 2: link to Anthropic's data retention page. */
				esc_html__( 'Anthropic\'s published policy says it automatically deletes API inputs and outputs from its systems within %1$d days of receipt or generation, with exceptions, for example where it needs them to enforce its Usage Policy or to comply with the law. See %2$s.', 'mysitehandled-spam-shield' ),
				(int) self::ANTHROPIC_RETENTION_DAYS,
				'<a href="' . esc_url( self::ANTHROPIC_RETENTION_URL ) . '">' . esc_html__( 'Anthropic\'s data retention policy', 'mysitehandled-spam-shield' ) . '</a>'
			) . '</p>',
			'<h3>' . esc_html__( 'How long it is kept', 'mysitehandled-spam-shield' ) . '</h3>',
			'<ul>',
			/* translators: %d: number of days. */
			'<li>' . esc_html( sprintf( __( 'On this site: a message that looks like spam is held for %d days so an administrator can deliver it, then deleted.', 'mysitehandled-spam-shield' ), MSH_SS_HOLD_DAYS ) ) . '</li>',
			/* translators: %d: number of days. */
			'<li>' . esc_html( sprintf( __( 'At MySiteHandled: the sender\'s name, email address, subject and message text are kept for %d days, then deleted. The phone number is used for the check and is not kept.', 'mysitehandled-spam-shield' ), MSH_SS_HUB_TEXT_DAYS ) ) . '</li>',
			/* translators: %d: number of days. */
			'<li>' . esc_html( sprintf( __( 'A record that the check happened, without any of that text, is kept for %d days.', 'mysitehandled-spam-shield' ), MSH_SS_HUB_RECORD_DAYS ) ) . '</li>',
			/* translators: %d: number of days. */
			'<li>' . esc_html( sprintf( __( 'When a message is judged to be spam, the sender\'s email address is added to a block list for this site. It is deleted after %d days with no further message from that address. An address an administrator marks as not spam stays on this site\'s allow list until it is removed.', 'mysitehandled-spam-shield' ), MSH_SS_HUB_BLOCK_DAYS ) ) . '</li>',
			/* translators: %d: number of days. */
			'<li>' . esc_html( sprintf( __( 'MySiteHandled\'s routine database backups and one-off copies are deleted within %d days, so deleted information can remain in a backup until then.', 'mysitehandled-spam-shield' ), MSH_SS_HUB_BACKUP_DAYS ) ) . '</li>',
			'</ul>',
			'<h3>' . esc_html__( 'Who can read it', 'mysitehandled-spam-shield' ) . '</h3>',
			'<p>' . esc_html__( 'At MySiteHandled, only its staff can read the kept copy, so they can see what was held as spam and put right a wrong call. Anthropic\'s model reads a message at the moment it is checked, as described above. Other sites that use Spam Shield cannot see it.', 'mysitehandled-spam-shield' ) . '</p>',
			'<h3>' . esc_html__( 'Pro', 'mysitehandled-spam-shield' ) . '</h3>',
			'<p>' . esc_html__( 'If a site administrator upgrades to Pro, Stripe (stripe.com) takes the payment. MySiteHandled receives the administrator\'s billing email, the plan and whether the payment went through, and never the card number.', 'mysitehandled-spam-shield' ) . '</p>',
			'<p>' . esc_html( MSH_SS_Billing::statement_line() ) . '</p>',
			'<p>' . sprintf(
				/* translators: 1: link to the MySiteHandled privacy policy, 2: link to its terms. */
				esc_html__( 'More: MySiteHandled %1$s and %2$s.', 'mysitehandled-spam-shield' ),
				'<a href="' . esc_url( self::PRIVACY_URL ) . '">' . esc_html__( 'privacy policy', 'mysitehandled-spam-shield' ) . '</a>',
				'<a href="' . esc_url( self::TERMS_URL ) . '">' . esc_html__( 'terms', 'mysitehandled-spam-shield' ) . '</a>'
			) . '</p>',
		);

		return implode( "\n", $paragraphs );
	}
}
