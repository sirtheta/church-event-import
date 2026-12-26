<?php
/**
 * Plugin Name:       Veranstaltungs-Import
 * Description:       Lädt Termine aus einem Nextcloud-Kalender oder einer ICS-Datei und legt sie nach Prüfung als Veranstaltungen des Themes Adore Church an.
 * x-release-please-start-version
 * Version:           1.1.1
 * x-release-please-end
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            nemicomp
 * License:           MIT
 * Update URI:        https://github.com/sirtheta/church-event-import
 */

defined( 'ABSPATH' ) || exit;

define( 'CEI_VERSION', '1.1.1' ); // x-release-please-version
define( 'CEI_FILE', __FILE__ );

foreach ( array( 'exception', 'ics-parser', 'event-filter', 'matcher', 'calendar-url', 'settings', 'calendar-source', 'event-store', 'lock', 'importer', 'updater', 'admin' ) as $cei_name ) {
	require_once __DIR__ . "/includes/class-cei-$cei_name.php";
}
unset( $cei_name );

CEI_Updater::register(); // Also outside the admin area: automatic updates run in WP-Cron.

if ( is_admin() ) {
	CEI_Admin::register();
}
