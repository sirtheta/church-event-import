<?php
defined( 'ABSPATH' ) || exit;

/** Turns a Nextcloud share link into the address of the ICS export. */
class CEI_Calendar_Url {

	/** @throws CEI_Exception If the address is invalid or insecure. */
	public static function to_export_url( string $url ): string {
		$url   = preg_replace( '#^webcals?://#i', 'https://', trim( $url ) );
		$parts = parse_url( $url );
		if ( ! $parts || empty( $parts['host'] ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) ) {
			throw new CEI_Exception( 'Bitte eine vollständige Adresse angeben, die mit https:// beginnt.' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			throw new CEI_Exception( 'Die Adresse darf keine Zugangsdaten enthalten. Bitte den öffentlichen Link des Kalenders verwenden.' );
		}

		$path = $parts['path'] ?? '';
		if ( preg_match( '#^(.*?)(?:/index\.php)?/apps/calendar/(?:p|embed)/([A-Za-z0-9]+)(?:/.*)?$#', $path, $m )
			|| preg_match( '#^(.*?)/remote\.php/dav/public-calendars/([A-Za-z0-9]+)/?$#', $path, $m ) ) {
			$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
			return "https://{$parts['host']}{$port}{$m[1]}/remote.php/dav/public-calendars/{$m[2]}?export";
		}
		return $url;
	}
}
