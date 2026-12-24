<?php
defined( 'ABSPATH' ) || exit;

class CEI_Settings {

	const OPTION = 'cei_settings';

	public static function defaults(): array {
		return array(
			'url'          => '',
			'keyword'      => 'WEB',
			'replacements' => array( 'GD' => 'Gottesdienst' ),
			'locations'    => array(
				'ImPuls, Dorfstrasse, 3622 Homberg',
				'Im Zaun, 3656 Sigriswil',
				'Huckhaus 22, 3622 Homberg',
				'Ried 504-502, 3673 Linden',
				'MZH Homberg, Dorfstrasse 42, 3622 Homberg',
				'Expohalle Thun',
				'Chrösch, 3623 Horrenbach-Buchen',
				'Winteregg, 3622 Homberg',
				'Gappen 46, 3622 Homberg',
			),
			'categories'   => array( 'Gottesdienst', 'Event' ),
		);
	}

	public static function get(): array {
		$saved = get_option( self::OPTION );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/** Bereinigt Formularwerte. Ungültige Angaben behalten den bisherigen Wert. */
	public static function sanitize( $input ): array {
		$result = self::get();
		$input  = is_array( $input ) ? $input : array();

		if ( isset( $input['url'] ) && is_string( $input['url'] ) ) {
			$url = trim( $input['url'] );
			try {
				if ( '' !== $url ) {
					CEI_Calendar_Url::to_export_url( $url );
				}
				$result['url'] = esc_url_raw( $url, array( 'https', 'webcal', 'webcals' ) );
			} catch ( CEI_Exception $e ) {
				self::error( 'Kalender-Link nicht gespeichert: ' . $e->getMessage() );
			}
		}

		if ( isset( $input['keyword'] ) && is_string( $input['keyword'] ) ) {
			$keyword = sanitize_text_field( $input['keyword'] );
			if ( '' !== $keyword ) {
				$result['keyword'] = $keyword;
			} else {
				self::error( 'Das Schlüsselwort darf nicht leer sein. Der bisherige Wert bleibt.' );
			}
		}

		foreach ( array( 'locations' => 'Ort', 'categories' => 'Kategorie' ) as $key => $label ) {
			if ( isset( $input[ $key ] ) ) {
				$lines = self::lines( $input[ $key ] );
				if ( $lines ) {
					$result[ $key ] = $lines;
				} else {
					self::error( sprintf( 'Mindestens ein Eintrag bei «%s» ist nötig. Die bisherigen Werte bleiben.', $label ) );
				}
			}
		}

		if ( isset( $input['replacements'] ) ) {
			$result['replacements'] = self::replacements( $input['replacements'] );
		}
		return $result;
	}

	private static function lines( $value ): array {
		$lines = is_array( $value ) ? $value : preg_split( '/\R/', (string) $value );
		$lines = array_map( 'sanitize_text_field', array_filter( $lines, 'is_string' ) );
		return array_values( array_unique( array_filter( $lines, 'strlen' ) ) );
	}

	private static function replacements( $value ): array {
		// WordPress ruft die Bereinigung beim ersten Speichern zweimal auf, dann ist es schon ein Array.
		if ( is_array( $value ) ) {
			return $value;
		}
		$result = array();
		foreach ( preg_split( '/\R/', (string) $value ) as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$parts  = explode( '=>', $line, 2 );
			$search = sanitize_text_field( $parts[0] );
			if ( 2 === count( $parts ) && '' !== $search ) {
				$result[ $search ] = sanitize_text_field( $parts[1] );
			} else {
				self::error( sprintf( 'Ersetzung «%s» ignoriert. Schreibweise: GD => Gottesdienst', sanitize_text_field( $line ) ) );
			}
		}
		return $result;
	}

	private static function error( string $message ) {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::OPTION, 'cei_' . md5( $message ), $message );
		}
	}
}
