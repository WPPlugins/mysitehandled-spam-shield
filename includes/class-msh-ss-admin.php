<?php
/**
 * Settings → Spam Shield (key, usage, Blocked messages), the dashboard widget
 * and the admin notices. Every action needs manage_options and a nonce.
 *
 * @package MshSpamShield
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screens.
 */
class MSH_SS_Admin {

	const PAGE       = 'mysitehandled-spam-shield';
	const CAP        = 'manage_options';
	const KEY_FORMAT = '/^msh_spam_[A-Za-z0-9]{40}$/';
	// The free-key form on mysitehandled.com; the query says the visit came from this screen.
	const KEY_PATH   = '/spam-shield?utm_source=wordpress-plugin&utm_medium=plugin-settings#get-key';

	/**
	 * Hook in.
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'settings' ) );
		add_action( 'admin_post_msh_ss_release', array( __CLASS__, 'handle_release' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MSH_SS_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'after_plugin_row_' . plugin_basename( MSH_SS_FILE ), array( __CLASS__, 'plugin_row' ), 10, 0 );
	}

	/**
	 * The only screens a Spam Shield admin notice shows on: the dashboard, the
	 * Plugins list and Settings → Spam Shield (WordPress.org Guideline 11: a
	 * plugin does not take over the whole admin with its notices).
	 *
	 * @return bool
	 */
	public static function on_a_notice_screen() {
		$screen = get_current_screen();
		return $screen && in_array( $screen->id, array( 'dashboard', 'plugins', 'settings_page_' . self::PAGE ), true );
	}

	/**
	 * Settings → Spam Shield.
	 */
	public static function menu() {
		$hook = add_options_page( __( 'Spam Shield', 'mysitehandled-spam-shield' ), __( 'Spam Shield', 'mysitehandled-spam-shield' ), self::CAP, self::PAGE, array( __CLASS__, 'render_page' ) );
		add_action( 'admin_print_styles-' . $hook, array( __CLASS__, 'styles' ) );
	}

	/**
	 * The key setting.
	 */
	public static function settings() {
		register_setting(
			self::PAGE,
			MSH_SS_Hub::KEY_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_key_input' ),
				'show_in_rest'      => false,
				'default'           => '',
			)
		);
	}

	/**
	 * Keep the old key on an empty or malformed paste.
	 *
	 * @param mixed $value Posted value.
	 * @return string
	 */
	public static function sanitize_key_input( $value ) {
		$old   = MSH_SS_Hub::key();
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' === $value || $value === $old ) {
			return $old;
		}
		if ( ! preg_match( self::KEY_FORMAT, $value ) ) {
			add_settings_error( MSH_SS_Hub::KEY_OPTION, 'msh_ss_bad_key', __( 'That does not look like a Spam Shield key. It starts with msh_spam_. Copy it again from your email.', 'mysitehandled-spam-shield' ) );
			return $old;
		}
		delete_transient( MSH_SS_Hub::USAGE_CACHE );
		delete_option( MSH_SS_Hub::QUOTA_OPTION );
		delete_option( MSH_SS_Hub::SITE_OPTION );
		return $value;
	}

	/**
	 * A few rules for the page, inline (no external assets).
	 *
	 * The first rule turns off WordPress 7's cross-fade between admin pages for this
	 * screen: switching tabs is a page load, and the fade painted the old tab's text
	 * under the new one for a quarter of a second.
	 */
	public static function styles() {
		wp_register_style( 'mysitehandled-spam-shield', false, array(), MSH_SS_VERSION );
		wp_enqueue_style( 'mysitehandled-spam-shield' );
		wp_add_inline_style( 'mysitehandled-spam-shield', '@view-transition{navigation:none}.msh-ss p.msh-ss-intro{max-width:42em;font-size:14px}.msh-ss-status{font-size:15px;font-weight:600}.msh-ss-card{background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:12px 16px;margin:0 0 12px;max-width:52em}.msh-ss-card h3{margin:0 0 4px;font-size:15px;word-break:break-word}.msh-ss-meta{color:#50575e;margin:0 0 8px}.msh-ss-subject{margin:0 0 8px;word-break:break-word}.msh-ss-card pre{white-space:pre-wrap;word-break:break-word;background:#f6f7f7;padding:8px;max-height:20em;overflow:auto}.msh-ss-key{width:100%;max-width:28em}.msh-ss-disclosure{max-width:52em;margin:0 0 12px}.msh-ss-disclosure summary{cursor:pointer;font-weight:600}.msh-ss-disclosure p.msh-ss-intro{margin:8px 0 0}' );
	}

	/**
	 * Which tab is open.
	 *
	 * @return string
	 */
	private static function tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab switch.
		return ( isset( $_GET['tab'] ) && 'blocked' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) ? 'blocked' : 'settings';
	}

	/**
	 * Link to a tab.
	 *
	 * @param string $tab settings or blocked.
	 * @return string
	 */
	public static function url( $tab = 'settings' ) {
		$args = array( 'page' => self::PAGE );
		if ( 'blocked' === $tab ) {
			$args['tab'] = 'blocked';
		}
		return add_query_arg( $args, admin_url( 'options-general.php' ) );
	}

	/**
	 * The page.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tab = self::tab();
		echo '<div class="wrap msh-ss"><h1>' . esc_html__( 'Spam Shield', 'mysitehandled-spam-shield' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( array(
			'settings' => __( 'Settings', 'mysitehandled-spam-shield' ),
			'blocked'  => __( 'Blocked messages', 'mysitehandled-spam-shield' ),
		) as $slug => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( $slug ) ), $slug === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		if ( 'blocked' === $tab ) {
			self::render_blocked();
		} else {
			self::render_settings();
		}
		echo '</div>';
	}

	/**
	 * What it does, the key field and the usage line.
	 */
	private static function render_settings() {
		settings_errors( MSH_SS_Hub::KEY_OPTION );
		MSH_SS_Legacy::render_notice();

		$key = MSH_SS_Hub::key();

		echo '<p class="msh-ss-status">' . esc_html( self::status_line() ) . '</p>';

		$protected = MSH_SS_Forms::active_plugins();
		if ( empty( $protected ) ) {
			printf( '<div class="notice notice-warning inline"><p>%s</p></div>', esc_html( self::no_forms_text() ) );
		} else {
			/* translators: %s: names of the active form plugins, such as "Contact Form 7 and WPForms". */
			echo '<p>' . esc_html( sprintf( __( 'Protecting: %s', 'mysitehandled-spam-shield' ), wp_sprintf( '%l', $protected ) ) ) . '</p>';
		}

		MSH_SS_Billing::render_error();
		MSH_SS_Billing::render_pro_box( MSH_SS_Hub::usage( false ) );

		self::render_disclosure( '' === $key );

		echo '<form method="post" action="options.php">';
		settings_fields( self::PAGE );
		echo '<p><label for="msh-ss-key"><strong>' . esc_html__( 'Paste your key', 'mysitehandled-spam-shield' ) . '</strong></label><br>';
		echo '<input type="password" id="msh-ss-key" class="msh-ss-key" name="' . esc_attr( MSH_SS_Hub::KEY_OPTION ) . '" value="" autocomplete="off" spellcheck="false"></p>';
		if ( '' !== $key ) {
			/* translators: %s: last four characters of the saved key. */
			echo '<p class="description">' . esc_html( sprintf( __( 'A key ending in %s is saved. Paste a new one to replace it.', 'mysitehandled-spam-shield' ), substr( $key, -4 ) ) ) . '</p>';
		} else {
			printf( '<p><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>', esc_url( MSH_SS_Hub::base_url() . self::KEY_PATH ), esc_html__( 'Get a free key', 'mysitehandled-spam-shield' ) );
		}
		submit_button( __( 'Save', 'mysitehandled-spam-shield' ) );
		echo '</form>';
	}

	/**
	 * What is sent, and where: always on the page, open until a key is saved (the
	 * owner reads it before pasting one), a one-line summary after that.
	 *
	 * @param bool $open Whether the block starts open.
	 */
	private static function render_disclosure( $open ) {
		echo '<details class="msh-ss-disclosure"' . ( $open ? ' open' : '' ) . '><summary>' . esc_html__( 'What is sent, and where', 'mysitehandled-spam-shield' ) . '</summary>';
		echo '<p class="msh-ss-intro">';
		echo esc_html__( 'Spam Shield checks every Contact Form 7 and WPForms message before its email reaches you.', 'mysitehandled-spam-shield' ) . ' ';
		echo esc_html__( 'To check it, the sender\'s name, email, phone, subject and message (with any other answers on the form, and its Reply-To address if it has one) are sent to mysitehandled.com. Its own rules go first; when they cannot decide, its server sends all of it except the Reply-To address, and that it came from a contact form, to Anthropic\'s AI model (Claude) to classify. No description of your business goes with it unless MySiteHandled staff add one to your key.', 'mysitehandled-spam-shield' ) . ' ';
		/* translators: %d: number of days mysitehandled.com keeps a message. */
		echo esc_html( sprintf( __( 'It keeps the name, email, subject and message for %d days, not the phone number.', 'mysitehandled-spam-shield' ), MSH_SS_HUB_TEXT_DAYS ) ) . ' ';
		/* translators: %d: number of days a blocked message is kept on this site. */
		echo esc_html( sprintf( __( 'Anything that looks like spam is held on the Blocked messages page for %d days instead of emailed, so you can deliver it with one click.', 'mysitehandled-spam-shield' ), MSH_SS_HOLD_DAYS ) ) . ' ';
		echo esc_html__( 'When you press an upgrade button, the plugin sends mysitehandled.com your key, month or year and the address of this settings page, so checkout can bring you back here.', 'mysitehandled-spam-shield' );
		echo '</p></details>';
	}

	/**
	 * "Connected · free plan · 0 of 50 checks used this month", or what is wrong.
	 *
	 * @return string
	 */
	public static function status_line() {
		$usage = MSH_SS_Hub::usage();
		switch ( $usage['status'] ) {
			case 'ok':
				$line = empty( MSH_SS_Forms::active_plugins() )
					/* translators: 1: plan name, 2: checks used, 3: checks allowed this month. */
					? __( 'Connected, but nothing is being checked · %1$s plan · %2$s of %3$s checks used this month', 'mysitehandled-spam-shield' )
					/* translators: 1: plan name, 2: checks used, 3: checks allowed this month. */
					: __( 'Connected · %1$s plan · %2$s of %3$s checks used this month', 'mysitehandled-spam-shield' );
				return sprintf( $line, 'free' === $usage['plan'] ? __( 'free', 'mysitehandled-spam-shield' ) : ucfirst( $usage['plan'] ), number_format_i18n( $usage['used'] ), number_format_i18n( $usage['quota'] ) );
			case 'bad_key':
				return __( 'That key was not recognised, so messages are delivered unscreened. Paste the key from your email again.', 'mysitehandled-spam-shield' );
			case 'site_mismatch':
				$state = MSH_SS_Hub::mismatch();
				if ( null !== $state && '' !== $state['bound_site'] ) {
					/* translators: %s: the address of the site the key is in use on. */
					return sprintf( __( 'This key is in use on %s, so messages here are delivered unscreened.', 'mysitehandled-spam-shield' ), $state['bound_site'] );
				}
				return __( 'This key is in use on another site, so messages here are delivered unscreened.', 'mysitehandled-spam-shield' );
			case 'unreachable':
				return __( 'Could not reach mysitehandled.com just now, so messages are delivered unscreened until it answers.', 'mysitehandled-spam-shield' );
			default:
				return __( 'Not connected yet: messages are delivered as normal, unscreened.', 'mysitehandled-spam-shield' );
		}
	}

	/**
	 * Plain words for the hub's reason code.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function reason_text( $reason ) {
		$map = array(
			'seo_pitch'                    => __( 'Selling SEO', 'mysitehandled-spam-shield' ),
			'web_design_pitch'             => __( 'Selling web design', 'mysitehandled-spam-shield' ),
			'marketing_pitch'              => __( 'Selling marketing', 'mysitehandled-spam-shield' ),
			'lead_list'                    => __( 'Selling contact lists', 'mysitehandled-spam-shield' ),
			'financing_pitch'              => __( 'Offering business loans', 'mysitehandled-spam-shield' ),
			'phishing'                     => __( 'Looks like a scam', 'mysitehandled-spam-shield' ),
			'other_solicitation'           => __( 'A sales pitch', 'mysitehandled-spam-shield' ),
			'owner_marked'                 => __( 'This sender was marked as spam before', 'mysitehandled-spam-shield' ),
			'rule_link_in_name_or_subject' => __( 'A web link in the name or subject', 'mysitehandled-spam-shield' ),
			'rule_repeated_token'          => __( 'Contains a code that spam robots add', 'mysitehandled-spam-shield' ),
			'rule_throwaway_domain'        => __( 'Sent from a throwaway email address', 'mysitehandled-spam-shield' ),
		);
		return isset( $map[ $reason ] ) ? $map[ $reason ] : __( 'Looks like spam', 'mysitehandled-spam-shield' );
	}

	/**
	 * The held messages, newest first, each with "Not spam: deliver it".
	 */
	private static function render_blocked() {
		$notice = get_transient( 'msh_ss_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'msh_ss_notice_' . get_current_user_id() );
			$texts = array(
				'released'            => array( 'success', __( 'Delivered. The email went out as if it had never been blocked, and this sender will not be blocked again.', 'mysitehandled-spam-shield' ) ),
				'released_hub_failed' => array( 'warning', __( 'Delivered. We could not reach mysitehandled.com to unblock the sender, so a later message from them may be held too.', 'mysitehandled-spam-shield' ) ),
				'already'             => array( 'info', __( 'That message was already delivered.', 'mysitehandled-spam-shield' ) ),
				/* translators: %d: minutes before a stuck delivery can be retried. */
				'busy'                => array( 'info', sprintf( __( 'That message is being delivered right now. If it does not show as Delivered, try again in %d minutes.', 'mysitehandled-spam-shield' ), MSH_SS_Store::CLAIM_TTL / MINUTE_IN_SECONDS ) ),
				'failed'              => array( 'error', __( 'The email could not be sent. Please try again.', 'mysitehandled-spam-shield' ) ),
				'missing'             => array( 'error', __( 'That message is no longer here.', 'mysitehandled-spam-shield' ) ),
			);
			if ( isset( $texts[ $notice ] ) ) {
				printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $texts[ $notice ][0] ), esc_html( $texts[ $notice ][1] ) );
			}
		}

		/* translators: %d: number of days a blocked message is kept. */
		echo '<p class="msh-ss-intro">' . esc_html( sprintf( __( 'Messages held instead of emailed, and nobody was told. Each one is kept for %d days, then removed.', 'mysitehandled-spam-shield' ), MSH_SS_HOLD_DAYS ) ) . '</p>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging.
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$rows = MSH_SS_Store::latest( $page );
		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'Nothing has been blocked yet.', 'mysitehandled-spam-shield' ) . '</p>';
		}
		foreach ( $rows as $row ) {
			self::render_card( $row );
		}
		if ( count( $rows ) === MSH_SS_Store::PER_PAGE ) {
			printf( '<p><a class="button" href="%s">%s</a></p>', esc_url( add_query_arg( 'paged', $page + 1, self::url( 'blocked' ) ) ), esc_html__( 'Older messages', 'mysitehandled-spam-shield' ) );
		}
	}

	/**
	 * One held message.
	 *
	 * @param array $row Store row.
	 */
	private static function render_card( array $row ) {
		$when = strtotime( $row['created_at'] . ' UTC' );
		$from = '' !== $row['from_name'] ? $row['from_name'] . ' <' . $row['from_email'] . '>' : $row['from_email'];
		echo '<div class="msh-ss-card">';
		echo '<h3>' . esc_html( '' !== $from ? $from : __( '(no email address)', 'mysitehandled-spam-shield' ) ) . '</h3>';
		echo '<p class="msh-ss-meta">';
		/* translators: 1: how long ago, 2: form name. */
		echo esc_html( sprintf( __( '%1$s ago · %2$s', 'mysitehandled-spam-shield' ), human_time_diff( $when ), '' !== $row['form_title'] ? $row['form_title'] : $row['source'] ) );
		echo '<br><strong>' . esc_html__( 'Why:', 'mysitehandled-spam-shield' ) . '</strong> ' . esc_html( self::reason_text( $row['reason'] ) ) . '</p>';
		// The subject is what tells a pitch from an enquiry at a glance, so it sits outside "Show message".
		if ( '' !== $row['subject'] ) {
			echo '<p class="msh-ss-subject"><strong>' . esc_html( $row['subject'] ) . '</strong></p>';
		}
		echo '<details><summary>' . esc_html__( 'Show message', 'mysitehandled-spam-shield' ) . '</summary>';
		echo '<pre>' . esc_html( $row['body'] ) . '</pre></details>';
		if ( null !== $row['released_at'] ) {
			echo '<p><strong>' . esc_html__( 'Delivered', 'mysitehandled-spam-shield' ) . '</strong></p>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="msh_ss_release"><input type="hidden" name="id" value="' . esc_attr( $row['id'] ) . '">';
			wp_nonce_field( 'msh_ss_release_' . $row['id'] );
			submit_button( __( 'Not spam: deliver it', 'mysitehandled-spam-shield' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		echo '</div>';
	}

	/**
	 * POST admin-post.php?action=msh_ss_release.
	 */
	public static function handle_release() {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'mysitehandled-spam-shield' ), 403 );
		}
		check_admin_referer( 'msh_ss_release_' . $id );
		set_transient( 'msh_ss_notice_' . get_current_user_id(), MSH_SS_Shield::release( $id ), MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( 'blocked' ) );
		exit;
	}

	/**
	 * The dashboard widget.
	 */
	public static function dashboard() {
		if ( current_user_can( self::CAP ) ) {
			wp_add_dashboard_widget( 'msh_spam_shield', __( 'Spam Shield', 'mysitehandled-spam-shield' ), array( __CLASS__, 'render_widget' ) );
		}
	}

	/**
	 * "N spam blocked this week · every one kept for you to check".
	 */
	public static function render_widget() {
		if ( '' === MSH_SS_Hub::key() ) {
			printf( '<p>%s <a href="%s">%s</a></p>', esc_html__( 'Spam Shield is not connected yet.', 'mysitehandled-spam-shield' ), esc_url( self::url() ), esc_html__( 'Paste your key', 'mysitehandled-spam-shield' ) );
			return;
		}
		if ( null !== MSH_SS_Hub::mismatch() ) {
			printf( '<p>%s <a href="%s">%s</a></p>', esc_html__( 'Spam Shield is not checking messages on this site: your key is in use on another site.', 'mysitehandled-spam-shield' ), esc_url( self::url() ), esc_html__( 'Move it here', 'mysitehandled-spam-shield' ) );
			return;
		}
		$count = MSH_SS_Store::count_since( time() - WEEK_IN_SECONDS );
		/* translators: %s: number of messages blocked in the last 7 days. */
		echo '<p style="font-size:15px"><strong>' . esc_html( sprintf( __( '%s spam blocked this week', 'mysitehandled-spam-shield' ), number_format_i18n( $count ) ) ) . '</strong> · ' . esc_html__( 'every one kept for you to check', 'mysitehandled-spam-shield' ) . '</p>';
		/* translators: %d: number of days a blocked message is kept. */
		echo '<p>' . esc_html( sprintf( __( 'Blocked messages are removed after %d days.', 'mysitehandled-spam-shield' ), MSH_SS_HOLD_DAYS ) ) . '</p>';
		printf( '<p><a href="%s">%s</a></p>', esc_url( self::url( 'blocked' ) ), esc_html__( 'See what was blocked', 'mysitehandled-spam-shield' ) );
	}

	/**
	 * Quota and not-connected notices.
	 */
	public static function notices() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		MSH_SS_Billing::quota_notice();
		$screen = get_current_screen();
		if ( '' === MSH_SS_Hub::key() && $screen && 'plugins' === $screen->id ) {
			printf( '<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>', esc_html__( 'Spam Shield is on but not connected, so messages are not screened yet.', 'mysitehandled-spam-shield' ), esc_url( self::url() ), esc_html__( 'Paste your key', 'mysitehandled-spam-shield' ) );
		}
	}

	/**
	 * What to tell a site with neither form plugin active.
	 *
	 * @return string
	 */
	private static function no_forms_text() {
		return __( 'Spam Shield needs Contact Form 7 or WPForms. Neither is active, so nothing is being checked.', 'mysitehandled-spam-shield' );
	}

	/**
	 * A row under Spam Shield on the Plugins screen when no form plugin is active.
	 */
	public static function plugin_row() {
		if ( ! current_user_can( self::CAP ) || ! empty( MSH_SS_Forms::active_plugins() ) ) {
			return;
		}
		$columns = _get_list_table( 'WP_Plugins_List_Table' )->get_column_count();
		printf(
			'<tr class="plugin-update-tr active"><td colspan="%d" class="plugin-update colspanchange"><div class="notice inline notice-warning notice-alt"><p>%s</p></div></td></tr>',
			(int) $columns,
			esc_html( self::no_forms_text() )
		);
	}

	/**
	 * "Settings" on the Plugins list.
	 *
	 * @param array $links Action links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'mysitehandled-spam-shield' ) ) );
		return $links;
	}
}
