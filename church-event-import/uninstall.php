<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Events and their link to the calendar are kept on purpose.
delete_option( 'cei_settings' );
