<?php
defined( 'ABSPATH' ) || exit;

/** Gets the ICS text from the web or from an uploaded file. */
class CEI_Calendar_Source {

	const MAX_BYTES = 5242880;

	/** Identifies the calendar an imported event came from. */
	public static function source_id( string $url ): string {
		return md5( CEI_Calendar_Url::to_export_url( $url ) );
	}

	/** @throws CEI_Exception */
	public static function fetch( string $url ): string {
		$response = self::request( CEI_Calendar_Url::to_export_url( $url ) );
		if ( is_wp_error( $response ) ) {
			throw new CEI_Exception( 'Der Kalender ist nicht erreichbar: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 300 && $code < 400 ) {
			throw new CEI_Exception( 'Der Kalender-Server leitet auf eine andere Adresse weiter. Bitte in den Einstellungen den Link eintragen, der nach dem Öffnen im Browser in der Adresszeile steht.' );
		}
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

	/** @return array|WP_Error */
	private static function request( string $url ) {
		// cURL already decompresses within the size limit. WordPress would then decompress again without
		// a limit. Removing this header prevents that.
		$no_second_unzip = function ( &$response ) {
			$parts    = explode( "\r\n\r\n", (string) $response, 2 );
			$parts[0] = rtrim( (string) preg_replace( '/^Content-Encoding:.*\r?\n?/mi', '', $parts[0] ) );
			$response = implode( "\r\n\r\n", $parts );
		};
		add_action( 'requests-requests.before_parse', $no_second_unzip );
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 20,
				'limit_response_size' => self::MAX_BYTES + 1,
				'redirection'         => 0, // Otherwise the secret link could be passed on over http.
				'headers'             => array(
					'Accept'          => 'text/calendar',
					'Accept-Encoding' => 'identity',
				),
			)
		);
		remove_action( 'requests-requests.before_parse', $no_second_unzip );
		return $response;
	}

	public static function too_large_message(): string {
		return sprintf( 'Die Datei ist zu gross. Diese Website erlaubt höchstens %s.', size_format( min( self::MAX_BYTES, wp_max_upload_size() ) ) );
	}

	/**
	 * @param array $file Entry from $_FILES.
	 * @throws CEI_Exception
	 */
	public static function read_upload( array $file ): string {
		if ( isset( $file['error'] ) && in_array( $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			throw new CEI_Exception( self::too_large_message() );
		}
		if ( ! isset( $file['error'], $file['tmp_name'], $file['size'] ) || UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			throw new CEI_Exception( 'Die Datei konnte nicht hochgeladen werden.' );
		}
		if ( $file['size'] > self::MAX_BYTES ) {
			throw new CEI_Exception( 'Die Datei ist grösser als 5 MB.' );
		}
		return (string) file_get_contents( $file['tmp_name'] );
	}
}
