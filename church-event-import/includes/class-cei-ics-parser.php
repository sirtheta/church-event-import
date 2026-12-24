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

	/** PHP versteht diese Kürzel als feste Zeit ohne Sommerzeit. */
	const ZONE_ABBREVIATIONS = array(
		'CET'  => 'Europe/Paris',
		'CEST' => 'Europe/Paris',
		'MET'  => 'Europe/Paris',
		'MEST' => 'Europe/Paris',
		'EET'  => 'Europe/Helsinki',
		'EEST' => 'Europe/Helsinki',
		'WET'  => 'Europe/Lisbon',
		'WEST' => 'Europe/Lisbon',
	);

	/** @var DateTimeZone */
	private $site_zone;

	/** @var string[] */
	private $warnings = array();

	/** @var string[] */
	private $unreadable = array();

	public function __construct( DateTimeZone $site_zone ) {
		$this->site_zone = $site_zone;
	}

	/**
	 * @return array{events: array[], warnings: string[], unreadable: string[]} «unreadable» sind UIDs von Terminen ohne lesbaren Beginn.
	 * @throws CEI_Exception Wenn der Text kein vollständiger Kalender ist.
	 */
	public function parse( string $ics ): array {
		$ics = trim( self::strip_control( (string) preg_replace( '/^\xEF\xBB\xBF/', '', $ics ) ) );
		if ( ! preg_match( '/^BEGIN:VCALENDAR\s/i', $ics ) || ! preg_match( '/\nEND:VCALENDAR$/i', $ics ) ) {
			throw new CEI_Exception( 'Die Antwort ist kein gültiger oder vollständiger Kalender (ICS).' );
		}

		$this->warnings   = array();
		$this->unreadable = array();
		$events           = array();
		$props            = null;
		$nested           = 0;

		// Fortsetzungszeilen beginnen mit Leerzeichen oder Tabulator.
		$ics = preg_replace( '/\r?\n[ \t]/', '', $ics );
		// strtok statt preg_split: braucht auch bei Millionen Zeilen kaum Speicher.
		for ( $line = strtok( $ics, "\n" ); false !== $line; $line = strtok( "\n" ) ) {
			$line  = self::to_utf8( rtrim( $line, "\r" ) );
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
			'events'     => $events,
			'warnings'   => array_values( array_unique( $this->warnings ) ),
			'unreadable' => $this->unreadable,
		);
	}

	/** Entfernt Steuerzeichen ausser Tabulator und Zeilenumbruch. PHP wirft bei NUL-Bytes sonst Fehler. */
	public static function strip_control( string $text ): string {
		return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
	}

	/** Ältere Programme speichern in Windows-Kodierung statt UTF-8. */
	private static function to_utf8( string $line ): string {
		if ( preg_match( '//u', $line ) ) {
			return $line;
		}
		$converted = @iconv( 'Windows-1252', 'UTF-8//IGNORE', $line );
		return false !== $converted ? $converted : (string) preg_replace( '/[\x80-\xFF]/', '?', $line );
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
		$uid   = trim( $this->text( $props, 'UID' ) );
		$start = isset( $props['DTSTART'] ) ? $this->date( $props['DTSTART'], $title ) : null;
		if ( ! $start ) {
			$this->warnings[] = sprintf( 'Termin «%s» hat keinen gültigen Beginn und wurde ausgelassen.', $title );
			if ( '' !== $uid ) {
				$this->unreadable[] = $uid;
			}
			return null;
		}
		$end = $this->end( $props, $start, $title );


		return array(
			'uid'          => '' !== $uid ? $uid : 'cei-' . md5( $title . '|' . $start->format( self::FORMAT ) ),
			'title'        => $title,
			'description'  => $this->text( $props, 'DESCRIPTION' ),
			'start'        => $start->format( self::FORMAT ),
			'end'          => $end->format( self::FORMAT ),
			'recurring'    => isset( $props['RRULE'] ) || isset( $props['RDATE'] ) || isset( $props['RECURRENCE-ID'] ),
			'series_until' => $this->series_until( $props, $start ),
			'cancelled'    => 'CANCELLED' === strtoupper( trim( $this->text( $props, 'STATUS' ) ) ),
		);
	}

	/** Spätestes Datum der Serie, Y-m-d. null, wenn es unbekannt oder unbegrenzt ist. */
	private function series_until( array $props, DateTimeImmutable $start ) {
		if ( isset( $props['RDATE'] ) ) {
			return null;
		}
		if ( ! isset( $props['RRULE'] ) ) {
			// Einzelne Ausnahme einer Serie: zählt nur für ihren eigenen Tag.
			return isset( $props['RECURRENCE-ID'] ) ? $start->format( 'Y-m-d' ) : null;
		}
		$rule = strtoupper( $props['RRULE']['value'] );
		if ( preg_match( '/UNTIL=(\d{4})(\d{2})(\d{2})/', $rule, $m ) ) {
			return "$m[1]-$m[2]-$m[3]";
		}
		$units = array(
			'DAILY'   => 'days',
			'WEEKLY'  => 'weeks',
			'MONTHLY' => 'months',
			'YEARLY'  => 'years',
		);
		if ( ! preg_match( '/(?:^|;)COUNT=(\d{1,4})(?:;|$)/', $rule, $count )
			|| ! preg_match( '/(?:^|;)FREQ=(\w+)/', $rule, $freq )
			|| ! isset( $units[ $freq[1] ] ) ) {
			return null;
		}
		// Nur einfache Regeln: Andere überspringen Zeiträume und enden später als berechnet.
		if ( preg_match( 'WEEKLY' === $freq[1] ? '/;BY(?!DAY=)/' : '/;BY/', ";$rule" )
			|| ( in_array( $freq[1], array( 'MONTHLY', 'YEARLY' ), true ) && (int) $start->format( 'j' ) > 28 ) ) {
			return null;
		}
		$interval = preg_match( '/;INTERVAL=(\d+)/', ";$rule", $m ) ? (int) $m[1] : 1;
		if ( $interval > 999 ) {
			return null;
		}
		$last = $start->modify( sprintf( '+%d %s', max( 0, $count[1] - ( 'WEEKLY' === $freq[1] ? 0 : 1 ) ) * $interval, $units[ $freq[1] ] ) );
		return (int) $last->format( 'Y' ) <= 9999 ? $last->format( 'Y-m-d' ) : null;
	}

	private function end( array $props, DateTimeImmutable $start, string $title ): DateTimeImmutable {
		$all_day = $this->is_date_only( $props['DTSTART'] );
		$end     = isset( $props['DTEND'] ) ? $this->date( $props['DTEND'], $title ) : null;

		if ( ! $end && isset( $props['DURATION'] ) ) {
			try {
				$interval = new DateInterval( ltrim( trim( $props['DURATION']['value'] ), '+' ) );
				// Tage zählen nach Kalender, Stunden nach verstrichener Zeit (wichtig bei der Zeitumstellung).
				$end = $start->modify( "+{$interval->d} days" )->setTimezone( new DateTimeZone( 'UTC' ) )
					->modify( "+{$interval->h} hours +{$interval->i} minutes +{$interval->s} seconds" )->setTimezone( $this->site_zone );
			} catch ( Throwable $e ) {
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
		$known = self::WINDOWS_ZONES + self::ZONE_ABBREVIATIONS;
		$name  = isset( $known[ $id ] ) ? $known[ $id ] : $id;
		try {
			return new DateTimeZone( $name );
		} catch ( Throwable $e ) {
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
