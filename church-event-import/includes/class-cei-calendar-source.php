<?php
defined( 'ABSPATH' ) || exit;

/** Holt den ICS-Text aus dem Netz oder aus einer hochgeladenen Datei. */
class CEI_Calendar_Source {

	const MAX_BYTES = 5242880;

	/** Kennung, an der importierte Termine ihrem Kalender zugeordnet werden. */
	public static function source_id( string $url ): string {
		return md5( CEI_Calendar_Url::to_export_url( $url ) );
	}

	/** @throws CEI_Exception */
	public static function fetch( string $url ): string {
		$response = wp_safe_remote_get(
			CEI_Calendar_Url::to_export_url( $url ),
			array(
				'timeout'             => 20,
				'limit_response_size' => self::MAX_BYTES + 1,
				'headers'             => array( 'Accept' => 'text/calendar' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new CEI_Exception( 'Der Kalender ist nicht erreichbar: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			$hint = in_array( $code, array( 401, 403, 404 ), true ) ? ' Ist der Kalender in Nextcloud noch per Link geteilt?' : '';
			throw new CEI_Exception( sprintf( 'Der Kalender-Server antwortet mit Fehler %d.%s', $code, $hint ) );
		}
		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX_BYTES ) {
			throw new CEI_Exception( 'Der Kalender ist grösser als 5 MB.' );
		}
		return $body;
	}

	/**
	 * @param array $file Eintrag aus $_FILES.
	 * @throws CEI_Exception
	 */
	public static function read_upload( array $file ): string {
		if ( ! isset( $file['error'], $file['tmp_name'], $file['size'] ) || UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			throw new CEI_Exception( 'Die Datei konnte nicht hochgeladen werden.' );
		}
		if ( $file['size'] > self::MAX_BYTES ) {
			throw new CEI_Exception( 'Die Datei ist grösser als 5 MB.' );
		}
		return (string) file_get_contents( $file['tmp_name'] );
	}
}
