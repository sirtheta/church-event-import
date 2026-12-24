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
	 * @param callable|null $progress Erhält nach jeder Zeile alle bisherigen Ergebnisse.
	 * @return array[] Je Zeile ok, title, message, post_id; bei Fehlern auch die bereinigte «row».
	 */
	public static function run( array $rows, string $status, string $source, $progress = null ): array {
		$locked = CEI_Lock::acquire();
		try {
			return self::run_rows( $rows, $status, $source, $progress, $locked );
		} finally {
			if ( $locked ) {
				CEI_Lock::release();
			}
		}
	}

	private static function run_rows( array $rows, string $status, string $source, $progress, bool $locked ): array {
		$settings = CEI_Settings::get();
		$results  = array();
		$no_right = 'publish' === $status && ! CEI_Event_Store::can_publish();
		$status   = $no_right ? 'draft' : $status;
		foreach ( $rows as $raw ) {
			$row   = self::clean( is_array( $raw ) ? $raw : array() );
			$entry = array(
				'ok'      => true,
				'title'   => $row['title'],
				'post_id' => 0,
			);
			try {
				if ( ! $locked ) {
					throw new CEI_Exception( 'Ein anderer Import läuft noch. Bitte in einer Minute nochmals versuchen.' );
				}
				self::validate( $row, $settings );
				switch ( $row['action'] ) {
					case 'create':
						$entry['post_id'] = CEI_Event_Store::find_by_key( $row['key'] );
						if ( $entry['post_id'] ) {
							if ( ! CEI_Event_Store::is_same_row( $entry['post_id'], $row, $status ) ) {
								// Ohne Schlüssel lässt sich die Zeile bewusst als eigene Veranstaltung anlegen.
								$row['key']      = '';
								$row['conflict'] = true;
								throw new CEI_Exception( 'Aus dieser Zeile entstand bereits die verlinkte Veranstaltung. Die neuen Angaben wurden nicht übernommen. Bitte dort ändern, oder die Zeile unten anwählen, um eine zusätzliche Veranstaltung anzulegen.' );
							}
							$entry['message'] = 'war bereits angelegt';
							break;
						}
						$entry['post_id'] = CEI_Event_Store::create( $row, $status, $source );
						$entry['message'] = 'publish' === $status ? 'veröffentlicht' : 'als Entwurf angelegt';
						if ( $no_right ) {
							$entry['message'] .= ' (das Recht zum Veröffentlichen fehlt)';
						}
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
				$entry['row']     = $row;
			} catch ( Throwable $e ) {
				// Zum Beispiel ein Fehler in einem anderen Plugin. Die übrigen Zeilen sollen trotzdem laufen.
				error_log( 'Veranstaltungs-Import: ' . $e );
				$entry['ok']      = false;
				$entry['message'] = 'Unerwarteter Fehler. Einzelheiten stehen im Fehlerprotokoll der Website. Die Zeile kann nochmals übernommen werden.';
				$entry['row']     = $row;
			}
			$results[] = $entry;
			if ( $progress ) {
				$progress( $results );
			}
		}
		return $results;
	}

	private static function clean( array $raw ): array {
		$cal = isset( $raw['cal'] ) && is_array( $raw['cal'] ) ? $raw['cal'] : array();
		return array(
			'action'   => self::str( $raw, 'action' ),
			'uid'      => self::str( $raw, 'uid' ),
			'key'      => preg_match( '/^[A-Za-z0-9-]{1,64}$/D', self::str( $raw, 'key' ) ) ? self::str( $raw, 'key' ) : '',
			'origin'   => 'elsewhere' === self::str( $raw, 'origin' ) ? 'elsewhere' : '',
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
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? trim( CEI_Ics_Parser::strip_control( $data[ $key ] ) ) : '';
	}

	private static function validate( array $row, array $settings ) {
		if ( ! in_array( $row['action'], array( 'create', 'update', 'link', 'trash' ), true ) ) {
			throw new CEI_Exception( 'Unbekannte Aktion.' );
		}
		if ( 'trash' !== $row['action'] && '' !== $row['uid'] && ( ! self::is_date( $row['cal']['start'] ) || ! self::is_date( $row['cal']['end'] ) ) ) {
			throw new CEI_Exception( 'Die Kalenderdaten sind ungültig. Bitte die Termine neu laden.' );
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

	public static function is_date( string $value ): bool {
		if ( ! preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d$/D', $value ) ) {
			return false;
		}
		$date = DateTime::createFromFormat( '!Y-m-d H:i', $value );
		return $date && $date->format( 'Y-m-d H:i' ) === $value;
	}
}
