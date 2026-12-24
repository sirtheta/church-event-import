<?php
defined( 'ABSPATH' ) || exit;

/** Wählt die Termine für die Website aus und bereitet ihre Titel auf. */
class CEI_Event_Filter {

	/**
	 * @param array[]              $events       Termine aus dem Parser.
	 * @param string               $keyword      Beginn der Beschreibung.
	 * @param string               $from         Startdatum, Y-m-d.
	 * @param array<string,string> $replacements Ganze Wörter im Titel.
	 * @return array{events: array[], series: string[], uids: string[]} «uids» enthält auch frühere Termine und Serien.
	 */
	public static function apply( array $events, string $keyword, string $from, array $replacements ): array {
		$selected = array();
		$series   = array();
		$uids     = array();

		foreach ( $events as $event ) {
			if ( $event['cancelled'] || 0 !== strncmp( ltrim( $event['description'] ), $keyword, strlen( $keyword ) ) ) {
				continue;
			}
			$uids[]             = $event['uid'];
			$event['raw_title'] = $event['title'];
			$event['title']     = self::replace_words( $event['title'], $replacements );

			if ( $event['recurring'] ) {
				if ( null === $event['series_until'] || $event['series_until'] >= $from ) {
					$series[] = $event['title'];
				}
			} elseif ( $event['start'] >= $from ) {
				$selected[ $event['uid'] ] = $event;
			}
		}

		$selected = array_values( $selected );
		usort(
			$selected,
			function ( $a, $b ) {
				return strcmp( $a['start'], $b['start'] );
			}
		);

		return array(
			'events' => $selected,
			'series' => array_values( array_unique( $series ) ),
			'uids'   => array_values( array_unique( $uids ) ),
		);
	}

	private static function replace_words( string $title, array $replacements ): string {
		foreach ( $replacements as $search => $replace ) {
			$pattern = '/(?<![\p{L}\p{N}_])' . preg_quote( (string) $search, '/' ) . '(?![\p{L}\p{N}_])/u';
			$result  = preg_replace_callback(
				$pattern,
				function () use ( $replace ) {
					return $replace;
				},
				$title
			);
			// null bei ungültigem UTF-8: Titel dann unverändert lassen.
			$title = null === $result ? $title : $result;
		}
		return $title;
	}
}
