<?php
defined( 'ABSPATH' ) || exit;

/** Vergleicht Kalendertermine mit den vorhandenen Veranstaltungen. */
class CEI_Matcher {

	/**
	 * @param array[]     $events   Termine aus dem Filter.
	 * @param array[]     $existing Veranstaltungen aus dem Speicher.
	 * @param string[]    $uids     Alle UIDs, die noch im Kalender stehen.
	 * @param string      $from     Startdatum, Y-m-d.
	 * @param string|null $source   Kennung des Kalender-Links; null bei Datei-Upload.
	 * @return array[] Termine mit «status», «post_id» und «old».
	 */
	public static function match( array $events, array $existing, array $uids, string $from, $source ): array {
		$by_uid    = array();
		$unmanaged = array();
		foreach ( $existing as $post ) {
			if ( '' !== $post['uid'] ) {
				$by_uid[ $post['uid'] ] = $post;
			} else {
				$unmanaged[ self::key( $post['title'], $post['start'] ) ][] = $post;
			}
		}

		$rows = array();
		foreach ( $events as $event ) {
			$status = 'new';
			$post   = null;
			$key    = self::key( $event['title'], $event['start'] );

			if ( isset( $by_uid[ $event['uid'] ] ) ) {
				$post   = $by_uid[ $event['uid'] ];
				$same   = $post['cal_title'] === $event['raw_title']
					&& $post['cal_start'] === $event['start']
					&& $post['cal_end'] === $event['end'];
				$status = $same ? 'unchanged' : 'changed';
			} elseif ( ! empty( $unmanaged[ $key ] ) ) {
				$post   = array_shift( $unmanaged[ $key ] );
				$status = 'suspected';
			}
			$rows[] = self::row( $status, $event, $post );
		}

		if ( null !== $source ) {
			$present = array_flip( $uids );
			foreach ( $by_uid as $uid => $post ) {
				if ( $post['source'] === $source && $post['cal_start'] >= $from && ! isset( $present[ $uid ] ) ) {
					$rows[] = self::row(
						'removed',
						array(
							'uid'       => (string) $uid,
							'title'     => $post['title'],
							'raw_title' => $post['cal_title'],
							'start'     => $post['cal_start'],
							'end'       => $post['cal_end'],
						),
						$post
					);
				}
			}
		}
		return $rows;
	}

	private static function row( string $status, array $event, $post ): array {
		return array(
			'status'    => $status,
			'uid'       => $event['uid'],
			'title'     => $event['title'],
			'raw_title' => $event['raw_title'],
			'start'     => $event['start'],
			'end'       => $event['end'],
			'post_id'   => $post ? $post['post_id'] : 0,
			'old'       => $post ? array(
				'title' => $post['cal_title'],
				'start' => $post['cal_start'],
				'end'   => $post['cal_end'],
			) : null,
		);
	}

	private static function key( string $title, string $start ): string {
		$title = trim( (string) preg_replace( '/\s+/', ' ', $title ) );
		$title = function_exists( 'mb_strtolower' ) ? mb_strtolower( $title, 'UTF-8' ) : strtolower( $title );
		return $start . '|' . $title;
	}
}
