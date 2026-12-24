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
		// cURL entpackt schon innerhalb der Grössengrenze. WordPress würde danach nochmals ohne Grenze
		// entpacken; ohne diese Kopfzeile unterbleibt das.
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
				'redirection'         => 0, // Sonst könnte der geheime Link über http weitergehen.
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
	 * @param array $file Eintrag aus $_FILES.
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
