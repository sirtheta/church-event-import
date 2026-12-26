<?php
defined( 'ABSPATH' ) || exit;

/** Database lock so that two imports never run at the same time. Ends with the connection at the latest. */
class CEI_Lock {

	public static function name(): string {
		global $wpdb;
		return 'cei_' . md5( DB_NAME . $wpdb->prefix );
	}

	/** Waits for a running import. false if it does not finish in time. */
	public static function acquire(): bool {
		global $wpdb;
		$timeout = (int) apply_filters( 'cei_lock_timeout', 30 );
		// null means the database does not support locks. Then only the check per row protects.
		return '0' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::name(), $timeout ) );
	}

	/** Is an import running right now? */
	public static function is_busy(): bool {
		global $wpdb;
		return '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', self::name() ) );
	}

	public static function release() {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name() ) );
	}
}
