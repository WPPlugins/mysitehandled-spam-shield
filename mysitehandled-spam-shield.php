<?php
/**
 * Plugin Name:       MySiteHandled Spam Shield
 * Plugin URI:        https://mysitehandled.com/spam-shield
 * Description:       Checks Contact Form 7 and WPForms messages for spam before their email goes out. Suspected spam is held for you to review, then removed.
 * Version:           0.2.6
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            MySiteHandled
 * Author URI:        https://mysitehandled.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mysitehandled-spam-shield
 *
 * @package MshSpamShield
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * The old msh-spam-shield/ copy is loaded in this request (it loads first): its
 * classes and constants have the same names as these, so loading this file would
 * be a fatal error. Switch the old copy off (never delete it) and stop here; the
 * next request loads this plugin and brings the old copy's data across.
 */
if ( defined( 'MSH_SS_FILE' ) && MSH_SS_FILE !== __FILE__ ) {
	if ( ! class_exists( 'MSH_SS_Legacy', false ) ) {
		require_once __DIR__ . '/includes/class-msh-ss-legacy.php';
	}
	MSH_SS_Legacy::deactivate();
	return;
}

define( 'MSH_SS_VERSION', '0.2.6' );
define( 'MSH_SS_FILE', __FILE__ );

/*
 * Every promise the plugin makes to the site owner reads from here.
 * MSH_SS_HOLD_DAYS: how long a held message stays on the Blocked messages page.
 * MSH_SS_HUB_TEXT_DAYS: how long mysitehandled.com keeps a message's text (docs/spam-hub-api.md).
 * MSH_SS_HUB_RECORD_DAYS: how long it keeps the record that a check happened, without the text.
 * MSH_SS_HUB_BACKUP_DAYS: within how long its database backups and one-off copies, which can still hold a deleted copy, are deleted.
 * MSH_SS_HUB_BLOCK_DAYS: how long it keeps a sender it blocked as spam with no further message.
 * MSH_SS_TIMEOUT: seconds to wait for the hub before delivering unscreened.
 * MSH_SS_STATEMENT_DESCRIPTOR: what a Pro payment reads as on the card statement (the Stripe account's descriptor).
 */
define( 'MSH_SS_HOLD_DAYS', 30 );
define( 'MSH_SS_HUB_TEXT_DAYS', 30 );
define( 'MSH_SS_HUB_RECORD_DAYS', 90 );
define( 'MSH_SS_HUB_BLOCK_DAYS', 365 );
define( 'MSH_SS_HUB_BACKUP_DAYS', 100 );
define( 'MSH_SS_TIMEOUT', 5 );
define( 'MSH_SS_STATEMENT_DESCRIPTOR', 'MYSITEHANDLED.COM' );
define( 'MSH_SS_USAGE_CACHE_SECONDS', 300 );

require_once __DIR__ . '/includes/class-msh-ss-hub.php';
require_once __DIR__ . '/includes/class-msh-ss-legacy.php';
require_once __DIR__ . '/includes/class-msh-ss-store.php';
require_once __DIR__ . '/includes/class-msh-ss-shield.php';
require_once __DIR__ . '/includes/class-msh-ss-forms.php';

register_activation_hook( __FILE__, array( 'MSH_SS_Legacy', 'deactivate' ) );
register_activation_hook( __FILE__, array( 'MSH_SS_Store', 'install' ) );
register_deactivation_hook( __FILE__, array( 'MSH_SS_Store', 'unschedule' ) );

add_action( 'plugins_loaded', array( 'MSH_SS_Store', 'maybe_upgrade' ) );
add_action( MSH_SS_Store::CRON_HOOK, array( 'MSH_SS_Store', 'prune' ) );
add_action( 'plugins_loaded', array( 'MSH_SS_Forms', 'register' ) );

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-msh-ss-billing.php';
	require_once __DIR__ . '/includes/class-msh-ss-admin.php';
	require_once __DIR__ . '/includes/class-msh-ss-site.php';
	require_once __DIR__ . '/includes/class-msh-ss-privacy.php';
	MSH_SS_Billing::register();
	MSH_SS_Admin::register();
	MSH_SS_Site::register();
	MSH_SS_Legacy::register();
	MSH_SS_Privacy::register();
}
