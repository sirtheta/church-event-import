<?php
/**
 * Plugin Name:       Veranstaltungs-Import
 * Description:       Lädt Termine aus einem Nextcloud-Kalender oder einer ICS-Datei und legt sie nach Prüfung als Veranstaltungen des Themes Adore Church an.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            nemicomp
 * License:           MIT
 */

defined( 'ABSPATH' ) || exit;

define( 'CEI_VERSION', '1.1.0' );
define( 'CEI_FILE', __FILE__ );

foreach ( array( 'exception', 'ics-parser', 'event-filter', 'matcher', 'calendar-url', 'settings', 'calendar-source', 'event-store', 'lock', 'importer', 'admin' ) as $cei_name ) {
	require_once __DIR__ . "/includes/class-cei-$cei_name.php";
}
unset( $cei_name );

if ( is_admin() ) {
	CEI_Admin::register();
}
