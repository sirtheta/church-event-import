<?php
defined( 'ABSPATH' ) || exit;

/** Vergleicht Kalendertermine mit den vorhandenen Veranstaltungen. */
class CEI_Matcher {

	/**
	 * @param array       $filtered Ergebnis von CEI_Event_Filter::apply().
	 * @param array[]     $existing Veranstaltungen aus dem Speicher.
	 * @param string      $from     Startdatum, Y-m-d.
	 * @param string|null $source   Kennung des Kalender-Links; null bei Datei-Upload.
	 * @return array[] Zeilen für die Vorschau. «title», «start» und «end» sind die vorgeschlagenen Werte,
	 *                 «raw_…» die Kalenderwerte, «old» die zuletzt bekannten Kalenderwerte, «current» die Werte in WordPress.
	 */
	public static function match( array $filtered, array $existing, string $from, $source ): array {
		$by_uid    = array();
		$unmanaged = array();
		foreach ( $existing as $post ) {
			if ( '' !== $post['uid'] ) {
				$by_uid[ $post['uid'] ] = $post;
			} else {
				$unmanaged[ self::key( $post['title'], $post['start'] ) ][] = $post;
			}
		}

		$rows   = array();
		$series = array_flip( $filtered['series_uids'] );
		foreach ( $filtered['events'] as $event ) {
			$key = self::key( $event['title'], $event['start'] );
			if ( isset( $series[ $event['uid'] ] ) && isset( $by_uid[ $event['uid'] ] ) ) {
				continue; // Wird unten als Serie gemeldet.
			}
			if ( isset( $by_uid[ $event['uid'] ] ) ) {
				$rows[] = self::known_row( $event, $by_uid[ $event['uid'] ] );
			} elseif ( ! empty( $unmanaged[ $key ] ) ) {
				$rows[] = self::row( 'suspected', $event, array_shift( $unmanaged[ $key ] ) );
			} else {
				$rows[] = self::row( 'new', $event, null );
			}
		}

		// Vor das Startdatum verschoben, auf der Website aber noch am späteren Datum.
		foreach ( $filtered['earlier'] as $event ) {
			$post = isset( $by_uid[ $event['uid'] ] ) ? $by_uid[ $event['uid'] ] : null;
			if ( $post && $post['cal_start'] >= $from && ! isset( $series[ $event['uid'] ] ) ) {
				$rows[] = self::known_row( $event, $post );
			}
		}

		$present = array_flip( $filtered['uids'] );
		foreach ( $by_uid as $uid => $post ) {
			if ( $post['cal_start'] < $from ) {
				continue;
			}
			if ( isset( $series[ $uid ] ) ) {
				$rows[] = self::stored_row( 'series', $post );
			} elseif ( null !== $source && ! isset( $present[ $uid ] ) ) {
				$rows[] = self::stored_row( $post['source'] === $source ? 'removed' : 'elsewhere', $post );
			}
		}
		return $rows;
	}

	/** Bekannter Termin: Was im Kalender gleich blieb, behält den Wert aus WordPress. */
	private static function known_row( array $event, array $post ): array {
		$changed = array(
			'title' => $post['cal_title'] !== $event['raw_title'],
			'start' => $post['cal_start'] !== $event['start'],
			'end'   => $post['cal_end'] !== $event['end'],
		);
		$row     = self::row( in_array( true, $changed, true ) ? 'changed' : 'unchanged', $event, $post );
		foreach ( $changed as $field => $is_changed ) {
			if ( ! $is_changed && '' !== $post[ $field ] ) {
				$row[ $field ] = $post[ $field ];
			}
		}
		return $row;
	}

	/** Zeile nur aus gespeicherten Werten, weil der Kalender keinen passenden Einzeltermin mehr hat. */
	private static function stored_row( string $status, array $post ): array {
		return self::row(
			$status,
			array(
				'uid'       => (string) $post['uid'],
				'title'     => $post['title'],
				'raw_title' => $post['cal_title'],
				'start'     => $post['cal_start'],
				'end'       => $post['cal_end'],
			),
			$post
		);
	}

	private static function row( string $status, array $event, $post ): array {
		return array(
			'status'    => $status,
			'uid'       => $event['uid'],
			'title'     => $event['title'],
			'start'     => $event['start'],
			'end'       => $event['end'],
			'raw_title' => $event['raw_title'],
			'raw_start' => $event['start'],
			'raw_end'   => $event['end'],
			'post_id'   => $post ? $post['post_id'] : 0,
			'old'       => $post ? array(
				'title' => $post['cal_title'],
				'start' => $post['cal_start'],
				'end'   => $post['cal_end'],
			) : null,
			'current'   => $post ? array(
				'title' => $post['title'],
				'start' => $post['start'],
				'end'   => $post['end'],
			) : null,
		);
	}

	private static function key( string $title, string $start ): string {
		$title = trim( (string) preg_replace( '/\s+/', ' ', $title ) );
		$title = function_exists( 'mb_strtolower' ) ? mb_strtolower( $title, 'UTF-8' ) : strtolower( $title );
		return $start . '|' . $title;
	}
}
