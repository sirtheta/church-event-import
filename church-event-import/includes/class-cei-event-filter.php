<?php
defined( 'ABSPATH' ) || exit;

/** Selects the events for the website and prepares their titles. */
class CEI_Event_Filter {

	/**
	 * @param array[]              $events       Events from the parser.
	 * @param string               $keyword      Start of the description.
	 * @param string               $from         Start date, Y-m-d.
	 * @param array<string,string> $replacements Whole words in the title.
	 * @return array{events: array[], earlier: array[], series: string[], series_uids: string[], uids: string[]}
	 *         «earlier» are single events before the start date, «uids» contains all events and series.
	 */
	public static function apply( array $events, string $keyword, string $from, array $replacements ): array {
		$selected    = array();
		$earlier     = array();
		$series      = array();
		$series_uids = array();
		$uids        = array();

		foreach ( $events as $event ) {
			if ( $event['cancelled'] || 0 !== strncmp( ltrim( $event['description'] ), $keyword, strlen( $keyword ) ) ) {
				continue;
			}
			$uids[]             = $event['uid'];
			$event['raw_title'] = $event['title'];
			$event['title']     = self::replace_words( $event['title'], $replacements );

			if ( $event['recurring'] ) {
				$series_uids[] = $event['uid'];
				if ( null === $event['series_until'] || $event['series_until'] >= $from ) {
					$series[] = $event['title'];
				}
			} elseif ( $event['start'] >= $from ) {
				$selected[ $event['uid'] ] = $event;
			} else {
				$earlier[ $event['uid'] ] = $event;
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
			'events'      => $selected,
			'earlier'     => array_values( $earlier ),
			'series'      => array_values( array_unique( $series ) ),
			'series_uids' => array_values( array_unique( $series_uids ) ),
			'uids'        => array_values( array_unique( $uids ) ),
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
			// null means invalid UTF-8: keep the title as it is.
			$title = $result ?? $title;
		}
		return $title;
	}
}
