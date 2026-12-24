<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Veranstaltungen und ihre Verknüpfung zum Kalender bleiben absichtlich erhalten.
delete_option( 'cei_settings' );
