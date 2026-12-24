<?php
defined( 'ABSPATH' ) || exit;

/** Liest ICS-Text und liefert Termine mit Zeiten in der Zeitzone der Website. */
class CEI_Ics_Parser {

	const FORMAT = 'Y-m-d H:i';

	const WINDOWS_ZONES = array(
		'W. Europe Standard Time'       => 'Europe/Zurich',
		'Central Europe Standard Time'  => 'Europe/Budapest',
		'Central European Standard Time' => 'Europe/Warsaw',
		'Romance Standard Time'         => 'Europe/Paris',
		'GMT Standard Time'             => 'Europe/London',
	);

	/** @var DateTimeZone */
	private $site_zone;

	/** @var string[] */
	private $warnings = array();

	public function __construct( DateTimeZone $site_zone ) {
		$this->site_zone = $site_zone;
	}

	/**
	 * @return array{events: array[], warnings: string[]}
	 * @throws CEI_Exception Wenn der Text kein vollständiger Kalender ist.
	 */
	public function parse( string $ics ): array {
		$ics = trim( preg_replace( '/^\xEF\xBB\xBF/', '', $ics ) );
		if ( ! preg_match( '/^BEGIN:VCALENDAR\s/i', $ics ) || ! preg_match( '/\nEND:VCALENDAR$/i', $ics ) ) {
			throw new CEI_Exception( 'Die Antwort ist kein gültiger oder vollständiger Kalender (ICS).' );
		}

		$this->warnings = array();
		$events         = array();
		$props          = null;
		$nested         = 0;

		// Fortsetzungszeilen beginnen mit Leerzeichen oder Tabulator.
		$ics = preg_replace( '/\r?\n[ \t]/', '', $ics );
		if ( ! preg_match( '//u', $ics ) ) {
			// Ältere Programme speichern in Windows-Kodierung statt UTF-8.
			$ics = (string) iconv( 'Windows-1252', 'UTF-8//IGNORE', $ics );
		}
		foreach ( preg_split( '/\r?\n/', $ics ) as $line ) {
			$upper = strtoupper( rtrim( $line ) );
			if ( null === $props ) {
				if ( 'BEGIN:VEVENT' === $upper ) {
					$props = array();
				}
				continue;
			}
			if ( 'END:VEVENT' === $upper ) {
				$event = $this->build_event( $props );
				if ( $event ) {
					$events[] = $event;
				}
				$props  = null;
				$nested = 0;
			} elseif ( 0 === strpos( $upper, 'BEGIN:' ) ) {
				$nested++;
			} elseif ( 0 === strpos( $upper, 'END:' ) ) {
				$nested--;
			} elseif ( 0 === $nested ) {
				$this->read_property( $line, $props );
			}
		}

		return array(
			'events'   => $events,
			'warnings' => array_values( array_unique( $this->warnings ) ),
		);
	}

	private function read_property( string $line, array &$props ) {
		// Name;PARAM=Wert;PARAM="Wert:mit;Zeichen":Inhalt
		if ( ! preg_match( '/^([A-Za-z0-9-]+)((?:;[^=:;]+=(?:"[^"]*"|[^";:])*)*):(.*)$/s', $line, $m ) ) {
			return;
		}
		$params = array();
		preg_match_all( '/;([^=]+)=("[^"]*"|[^;]*)/', $m[2], $found, PREG_SET_ORDER );
		foreach ( $found as $param ) {
			$params[ strtoupper( $param[1] ) ] = trim( $param[2], '"' );
		}
		$props[ strtoupper( $m[1] ) ] = array(
			'value'  => $m[3],
			'params' => $params,
		);
	}

	private function build_event( array $props ) {
		$title = trim( $this->text( $props, 'SUMMARY' ) );
		$start = isset( $props['DTSTART'] ) ? $this->date( $props['DTSTART'], $title ) : null;
		if ( ! $start ) {
			$this->warnings[] = sprintf( 'Termin «%s» hat keinen gültigen Beginn und wurde ausgelassen.', $title );
			return null;
		}
		$end = $this->end( $props, $start, $title );

		$until = null;
		if ( isset( $props['RRULE'] ) && preg_match( '/UNTIL=(\d{4})(\d{2})(\d{2})/i', $props['RRULE']['value'], $m ) ) {
			$until = "$m[1]-$m[2]-$m[3]";
		}
		$uid = trim( $this->text( $props, 'UID' ) );

		return array(
			'uid'          => '' !== $uid ? $uid : 'cei-' . md5( $title . '|' . $start->format( self::FORMAT ) ),
			'title'        => $title,
			'description'  => $this->text( $props, 'DESCRIPTION' ),
			'start'        => $start->format( self::FORMAT ),
			'end'          => $end->format( self::FORMAT ),
			'recurring'    => isset( $props['RRULE'] ) || isset( $props['RDATE'] ) || isset( $props['RECURRENCE-ID'] ),
			'series_until' => $until,
			'cancelled'    => 'CANCELLED' === strtoupper( trim( $this->text( $props, 'STATUS' ) ) ),
		);
	}

	private function end( array $props, DateTimeImmutable $start, string $title ): DateTimeImmutable {
		$all_day = $this->is_date_only( $props['DTSTART'] );
		$end     = isset( $props['DTEND'] ) ? $this->date( $props['DTEND'], $title ) : null;

		if ( ! $end && isset( $props['DURATION'] ) ) {
			try {
				$end = $start->add( new DateInterval( ltrim( trim( $props['DURATION']['value'] ), '+' ) ) );
			} catch ( Exception $e ) {
				$end = null;
			}
		}
		if ( ! $all_day ) {
			return $end ? $end : $start;
		}
		// Ganztägig: Das Ende im Kalender ist der Tag NACH dem letzten Tag.
		if ( ! $end || $end <= $start ) {
			$end = $start->modify( '+1 day' );
		}
		return $end->modify( '-1 minute' );
	}

	private function is_date_only( array $prop ): bool {
		return 1 === preg_match( '/^\d{8}$/', trim( $prop['value'] ) );
	}

	private function date( array $prop, string $title ) {
		if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})\d{2}(Z?))?$/', trim( $prop['value'] ), $m )
			|| ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		$zone = $this->site_zone;
		if ( ! empty( $m[6] ) ) {
			$zone = new DateTimeZone( 'UTC' );
		} elseif ( isset( $m[4] ) && ! empty( $prop['params']['TZID'] ) ) {
			$zone = $this->zone( $prop['params']['TZID'], $title );
		}
		$time = isset( $m[4] ) ? "$m[4]:$m[5]" : '00:00';
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', "$m[1]-$m[2]-$m[3] $time", $zone );
		return $date ? $date->setTimezone( $this->site_zone ) : null;
	}

	private function zone( string $id, string $title ): DateTimeZone {
		$name = isset( self::WINDOWS_ZONES[ $id ] ) ? self::WINDOWS_ZONES[ $id ] : $id;
		try {
			return new DateTimeZone( $name );
		} catch ( Exception $e ) {
			$this->warnings[] = sprintf( 'Unbekannte Zeitzone «%s» bei «%s»: Bitte die Uhrzeit prüfen.', $id, $title );
			return $this->site_zone;
		}
	}

	private function text( array $props, string $name ): string {
		if ( ! isset( $props[ $name ] ) ) {
			return '';
		}
		return strtr(
			$props[ $name ]['value'],
			array(
				'\\\\' => '\\',
				'\\n'  => "\n",
				'\\N'  => "\n",
				'\\,'  => ',',
				'\\;'  => ';',
			)
		);
	}
}
