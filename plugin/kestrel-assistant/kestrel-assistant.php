<?php
/**
 * Plugin Name: Kestrel Assistant
 * Description: Website chat that answers from the published pages of this site and links to the page it used, and a request form that sends requests to the CRM and to Slack. Runs on the AI Client of WordPress core.
 * Version: 0.3.1
 * Requires at least: 7.2
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 * Text Domain: kestrel-assistant
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'KESTREL_ASSISTANT_VERSION', '0.3.1' );
define( 'KESTREL_ASSISTANT_FILE', __FILE__ );
define( 'KESTREL_ASSISTANT_DIR', __DIR__ );

require_once __DIR__ . '/includes/class-kestrel-assistant-db.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-texts.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-usage.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-chunker.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-ai.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-index.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-search.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-guard.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-answer.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-dialogs.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-limits.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-form.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-leads.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-outbound.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-crm.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-slack.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-queue.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-rest.php';
require_once __DIR__ . '/includes/class-kestrel-assistant-widget.php';

register_activation_hook( __FILE__, array( 'Kestrel_Assistant_DB', 'install' ) );
register_deactivation_hook( __FILE__, array( 'Kestrel_Assistant_Dialogs', 'unschedule' ) );

add_action( 'plugins_loaded', array( 'Kestrel_Assistant_DB', 'maybe_upgrade' ) );
add_action( 'init', array( 'Kestrel_Assistant_AI', 'hook' ) );
add_action( 'init', array( 'Kestrel_Assistant_Index', 'hook' ) );
add_action( 'init', array( 'Kestrel_Assistant_Dialogs', 'hook' ) );
add_action( 'init', array( 'Kestrel_Assistant_Leads', 'hook' ) );

Kestrel_Assistant_REST::hook();

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-kestrel-assistant-admin.php';
	Kestrel_Assistant_Admin::hook();
} else {
	Kestrel_Assistant_Widget::hook();
	Kestrel_Assistant_Form::hook();
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-kestrel-assistant-selftest.php';
	require_once __DIR__ . '/includes/class-kestrel-assistant-cli.php';
	WP_CLI::add_command( 'kestrel-assistant', 'Kestrel_Assistant_CLI' );
}
