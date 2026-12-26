<?php
/**
 * Removes the tables and options of the plugin when it is deleted.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-kestrel-assistant-db.php';

Kestrel_Assistant_DB::uninstall();
