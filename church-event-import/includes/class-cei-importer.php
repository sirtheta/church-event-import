<?php
defined( 'ABSPATH' ) || exit;

/** Prüft die Zeilen aus der Vorschau und führt sie einzeln aus. */
class CEI_Importer {

	const DONE = array(
		'update' => 'aktualisiert',
		'link'   => 'verknüpft',
		'trash'  => 'in den Papierkorb gelegt',
	);

	/**
	 * @param array  $rows   Zeilen aus dem Formular (ungeprüft).
	 * @param string $status «publish» oder «draft», gilt nur für neue Veranstaltungen.
	 * @param string $source Kennung des Kalenders oder «file».
	 * @return array[] Je Zeile ok, title, message, post_id.
	 */
	public static function run( array $rows, string $status, string $source ): array {
		$settings = CEI_Settings::get();
		$results  = array();
		foreach ( $rows as $raw ) {
			$row   = self::clean( is_array( $raw ) ? $raw : array() );
			$entry = array(
				'ok'      => true,
				'title'   => $row['title'],
				'post_id' => 0,
			);
			try {
				self::validate( $row, $settings );
				switch ( $row['action'] ) {
					case 'create':
						$entry['post_id'] = CEI_Event_Store::create( $row, $status, $source );
						$entry['message'] = 'publish' === $status ? 'veröffentlicht' : 'als Entwurf angelegt';
						break;
					case 'update':
						$entry['post_id'] = CEI_Event_Store::update( $row, $source );
						break;
					case 'link':
						$entry['post_id'] = CEI_Event_Store::link( $row, $source );
						break;
					case 'trash':
						$entry['post_id'] = CEI_Event_Store::trash( $row );
						break;
				}
				if ( isset( self::DONE[ $row['action'] ] ) ) {
					$entry['message'] = self::DONE[ $row['action'] ];
				}
			} catch ( CEI_Exception $e ) {
				$entry['ok']      = false;
				$entry['message'] = $e->getMessage();
			}
			$results[] = $entry;
		}
		return $results;
	}

	private static function clean( array $raw ): array {
		$cal = isset( $raw['cal'] ) && is_array( $raw['cal'] ) ? $raw['cal'] : array();
		return array(
			'action'   => self::str( $raw, 'action' ),
			'uid'      => self::str( $raw, 'uid' ),
			'title'    => sanitize_text_field( self::str( $raw, 'title' ) ),
			'content'  => wp_kses_post( self::str( $raw, 'content' ) ),
			'start'    => str_replace( 'T', ' ', self::str( $raw, 'start' ) ),
			'end'      => str_replace( 'T', ' ', self::str( $raw, 'end' ) ),
			'location' => self::str( $raw, 'location' ),
			'category' => self::str( $raw, 'category' ),
			'post_id'  => isset( $raw['post_id'] ) && is_scalar( $raw['post_id'] ) ? (int) $raw['post_id'] : 0,
			'cal'      => array(
				'title' => self::str( $cal, 'title' ),
				'start' => self::str( $cal, 'start' ),
				'end'   => self::str( $cal, 'end' ),
			),
		);
	}

	private static function str( array $data, string $key ): string {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? trim( $data[ $key ] ) : '';
	}

	private static function validate( array $row, array $settings ) {
		if ( ! in_array( $row['action'], array( 'create', 'update', 'link', 'trash' ), true ) ) {
			throw new CEI_Exception( 'Unbekannte Aktion.' );
		}
		if ( 'create' !== $row['action'] && 'update' !== $row['action'] ) {
			return;
		}
		if ( '' === $row['title'] ) {
			throw new CEI_Exception( 'Der Titel fehlt.' );
		}
		if ( ! self::is_date( $row['start'] ) || ! self::is_date( $row['end'] ) ) {
			throw new CEI_Exception( 'Beginn oder Ende ist kein gültiges Datum.' );
		}
		if ( $row['end'] < $row['start'] ) {
			throw new CEI_Exception( 'Das Ende liegt vor dem Beginn.' );
		}
		if ( 'create' === $row['action'] ) {
			if ( ! in_array( $row['location'], $settings['locations'], true ) ) {
				throw new CEI_Exception( 'Der Ort steht nicht in den Einstellungen.' );
			}
			if ( ! in_array( $row['category'], $settings['categories'], true ) ) {
				throw new CEI_Exception( 'Die Kategorie steht nicht in den Einstellungen.' );
			}
		}
	}

	private static function is_date( string $value ): bool {
		$date = DateTime::createFromFormat( '!Y-m-d H:i', $value );
		return $date && $date->format( 'Y-m-d H:i' ) === $value;
	}
}
