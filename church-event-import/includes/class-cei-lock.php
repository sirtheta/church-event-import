<?php
defined( 'ABSPATH' ) || exit;

/** Datenbank-Sperre, damit zwei Importe nie gleichzeitig laufen. Endet spätestens mit der Verbindung. */
class CEI_Lock {

	public static function name(): string {
		global $wpdb;
		return 'cei_' . md5( DB_NAME . $wpdb->prefix );
	}

	/** Wartet auf einen laufenden Import. false, wenn dieser nicht rechtzeitig fertig wird. */
	public static function acquire(): bool {
		global $wpdb;
		$timeout = (int) apply_filters( 'cei_lock_timeout', 30 );
		// null heisst: Die Datenbank kennt keine Sperren. Dann schützt nur die Prüfung je Zeile.
		return '0' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::name(), $timeout ) );
	}

	/** Läuft gerade ein Import? */
	public static function is_busy(): bool {
		global $wpdb;
		return '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', self::name() ) );
	}

	public static function release() {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name() ) );
	}
}
