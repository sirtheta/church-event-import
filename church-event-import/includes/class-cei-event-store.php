<?php
defined( 'ABSPATH' ) || exit;

/** Reads and writes the events of the theme. Only this class knows its fields. */
class CEI_Event_Store {

	const POST_TYPE = 'event';
	const TAXONOMY  = 'event-category';
	const UID       = '_cei_uid';
	const SOURCE    = '_cei_source';
	const CALENDAR  = '_cei_calendar';
	const KEY       = '_cei_key';
	const ROW       = '_cei_row';
	const STATUSES  = array( 'publish', 'draft', 'pending', 'future', 'private' );

	/** Fixed values as written by the desktop app (GenerateXML.cs). */
	const FIXED_FIELDS = array(
		'imic_strict_no_sidebar'                 => '0',
		'imic_sidebar_columns_layout'            => '3',
		'imic_featured_event'                    => 'no',
		'imic_google_map_track'                  => '0',
		'imic_event_registration'                => '0',
		'imic_custom_event_registration_target'  => '0',
		'imic_event_frequency_type'              => '0',
		'imic_event_day_month'                   => 'first',
		'imic_event_week_day'                    => 'sunday',
		'imic_event_frequency'                   => '35',
		'imic_pages_Choose_slider_display'       => '2',
		'imic_pages_banner_overlay'              => '0',
		'imic_pages_banner_animation'            => '0',
		'imic_pages_select_revolution_from_list' => '2',
		'imic_pages_slider_pagination'           => 'yes',
		'imic_pages_slider_auto_slide'           => 'yes',
		'imic_pages_slider_direction_arrows'     => 'yes',
		'imic_pages_slider_interval'             => '7000',
		'imic_pages_slider_effects'              => 'fade',
		'imic_pages_nivo_effects'                => 'sliceDown',
		'adore_ticket_status'                    => '0',
		'_last_editor_used_jetpack'              => 'classic-editor',
	);

	public static function is_available(): bool {
		return post_type_exists( self::POST_TYPE ) && taxonomy_exists( self::TAXONOMY );
	}

	public static function can_publish(): bool {
		$type = get_post_type_object( self::POST_TYPE );
		return $type && current_user_can( $type->cap->publish_posts );
	}

	/** All managed events, plus unmanaged ones from the start date on. */
	public static function get_existing( string $from ): array {
		$posts = get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => self::STATUSES,
				'numberposts' => -1,
				'meta_query'  => array(
					'relation' => 'OR',
					array(
						'key'     => self::UID,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => 'imic_event_start_dt',
						'value'   => $from,
						'compare' => '>=',
					),
				),
			)
		);

		$result = array();
		foreach ( $posts as $post ) {
			$calendar = get_post_meta( $post->ID, self::CALENDAR, true );
			$calendar = is_array( $calendar ) ? $calendar : array();
			$result[] = array(
				'post_id'   => $post->ID,
				'uid'       => (string) get_post_meta( $post->ID, self::UID, true ),
				'source'    => (string) get_post_meta( $post->ID, self::SOURCE, true ),
				'title'     => html_entity_decode( $post->post_title, ENT_QUOTES, 'UTF-8' ),
				'start'     => self::time( $post->ID, 'imic_event_start_dt' ),
				'end'       => self::time( $post->ID, 'imic_event_end_dt' ),
				'cal_title' => isset( $calendar['title'] ) && is_string( $calendar['title'] ) ? $calendar['title'] : '',
				'cal_start' => isset( $calendar['start'] ) && is_string( $calendar['start'] ) ? $calendar['start'] : '',
				'cal_end'   => isset( $calendar['end'] ) && is_string( $calendar['end'] ) ? $calendar['end'] : '',
			);
		}
		return $result;
	}

	private static function time( int $id, string $field ): string {
		$value = get_post_meta( $id, $field, true );
		return is_string( $value ) ? substr( $value, 0, 16 ) : '';
	}

	/** @throws CEI_Exception */
	public static function create( array $row, string $status, string $source ): int {
		if ( '' !== $row['uid'] && self::find( self::UID, $row['uid'] ) ) {
			throw new CEI_Exception( 'Dieser Termin wurde bereits importiert.' );
		}
		$term = self::term_id( $row['category'] );
		$meta = self::FIXED_FIELDS + self::time_fields( $row ) + array( 'imic_event_address2' => $row['location'] );
		if ( '' !== $row['uid'] ) {
			$meta += self::link_fields( $row, $source );
		}
		if ( '' !== $row['key'] ) {
			$meta[ self::KEY ] = $row['key'];
			$meta[ self::ROW ] = self::fingerprint( $row, $status );
		}
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => self::POST_TYPE,
					'post_status'  => 'publish' === $status ? 'publish' : 'draft',
					'post_title'   => $row['title'],
					'post_content' => $row['content'],
					'meta_input'   => $meta,
					// Set here already, so the category exists even if another plugin fails afterwards.
					'tax_input'    => array( self::TAXONOMY => array( $term ) ),
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			throw new CEI_Exception( $id->get_error_message() );
		}
		// tax_input only works with the permission to assign categories.
		self::set_category( $id, $term );
		return $id;
	}

	/** Only updates title and times. @throws CEI_Exception */
	public static function update( array $row, string $source ): int {
		$id     = self::managed_post( $row );
		$known  = (string) get_post_meta( $id, self::SOURCE, true );
		$source = 'file' === $source && '' !== $known ? $known : $source; // A file import does not remove the assignment to the link.
		$result = wp_update_post(
			wp_slash(
				array(
					'ID'         => $id,
					'post_title' => $row['title'],
					'meta_input' => self::time_fields( $row ) + self::link_fields( $row, $source ),
				)
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			throw new CEI_Exception( $result->get_error_message() );
		}
		return $id;
	}

	/** Connects a previously imported event with the calendar event. @throws CEI_Exception */
	public static function link( array $row, string $source ): int {
		$id  = self::event_post( $row['post_id'] );
		$uid = (string) get_post_meta( $id, self::UID, true );
		if ( '' !== $uid && $uid === $row['uid'] ) {
			return $id; // Doppelt gesendet.
		}
		if ( '' === $row['uid'] || '' !== $uid || self::find( self::UID, $row['uid'] ) ) {
			throw new CEI_Exception( 'Der Termin oder die Veranstaltung ist bereits verknüpft.' );
		}
		// Remember the end from the website: if it differs from the calendar, the event then shows up as «Geändert».
		$row['cal']['end'] = self::time( $id, 'imic_event_end_dt' );
		foreach ( self::link_fields( $row, $source ) as $key => $value ) {
			update_post_meta( $id, $key, wp_slash( $value ) );
		}
		return $id;
	}

	/** @throws CEI_Exception */
	public static function trash( array $row ): int {
		$post = get_post( $row['post_id'] );
		if ( $post && self::POST_TYPE === $post->post_type && 'trash' === $post->post_status && '' !== $row['uid']
			&& (string) get_post_meta( $post->ID, self::UID, true ) === $row['uid'] && current_user_can( 'delete_post', $post->ID ) ) {
			return $post->ID; // Doppelt gesendet.
		}
		$id = self::managed_post( $row );
		// If the trash is disabled, WordPress would delete permanently.
		if ( ! apply_filters( 'cei_trash_enabled', (bool) EMPTY_TRASH_DAYS ) ) {
			throw new CEI_Exception( 'Der Papierkorb ist auf dieser Website abgeschaltet. Bitte die Veranstaltung von Hand löschen.' );
		}
		if ( ! current_user_can( 'delete_post', $id ) || ! wp_trash_post( $id ) ) {
			throw new CEI_Exception( 'Die Veranstaltung konnte nicht in den Papierkorb gelegt werden.' );
		}
		return $id;
	}

	private static function event_post( int $id ): int {
		$post = get_post( $id );
		if ( ! $post || self::POST_TYPE !== $post->post_type || ! in_array( $post->post_status, self::STATUSES, true ) || ! current_user_can( 'edit_post', $id ) ) {
			throw new CEI_Exception( 'Die Veranstaltung wurde nicht gefunden oder darf nicht bearbeitet werden.' );
		}
		return $id;
	}

	private static function managed_post( array $row ): int {
		$id = self::event_post( $row['post_id'] );
		if ( '' === $row['uid'] || (string) get_post_meta( $id, self::UID, true ) !== $row['uid'] ) {
			throw new CEI_Exception( 'Die Veranstaltung gehört nicht zu diesem Kalendertermin.' );
		}
		return $id;
	}

	/** Event created from exactly this row of the preview, otherwise 0. */
	public static function find_by_key( string $key ): int {
		return '' !== $key ? self::find( self::KEY, $key ) : 0;
	}

	/** Was the event created with exactly these values? If so, adds a missing category. @throws CEI_Exception */
	public static function is_same_row( int $id, array $row, string $status ): bool {
		if ( (string) get_post_meta( $id, self::ROW, true ) !== self::fingerprint( $row, $status ) ) {
			return false;
		}
		if ( ! wp_get_object_terms( $id, self::TAXONOMY, array( 'fields' => 'ids' ) ) ) {
			self::set_category( $id, self::term_id( $row['category'] ) );
		}
		return true;
	}

	private static function fingerprint( array $row, string $status ): string {
		return md5( serialize( array( $row['title'], $row['content'], $row['start'], $row['end'], $row['location'], $row['category'], $status ) ) );
	}

	/** @throws CEI_Exception */
	private static function set_category( int $id, int $term ) {
		if ( is_wp_error( wp_set_object_terms( $id, array( $term ), self::TAXONOMY ) ) ) {
			throw new CEI_Exception( 'Die Veranstaltung wurde angelegt, aber die Kategorie fehlt. Bitte in WordPress ergänzen.' );
		}
	}

	private static function find( string $meta_key, string $value ): int {
		$ids = get_posts(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => self::STATUSES,
				'numberposts' => 1,
				'fields'      => 'ids',
				'meta_key'    => $meta_key,
				'meta_value'  => $value,
				// Always fresh from the database: a parallel import may have just finished.
				'cache_results' => false,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	private static function time_fields( array $row ): array {
		return array(
			'imic_event_start_dt'      => $row['start'],
			'imic_event_end_dt'        => $row['end'],
			'imic_event_frequency_end' => substr( $row['end'], 0, 10 ),
		);
	}

	private static function link_fields( array $row, string $source ): array {
		return array(
			self::UID      => $row['uid'],
			self::SOURCE   => $source,
			self::CALENDAR => $row['cal'],
		);
	}

	private static function term_id( string $name ): int {
		$term = term_exists( $name, self::TAXONOMY );
		if ( ! $term ) {
			$term = wp_insert_term( wp_slash( $name ), self::TAXONOMY );
		}
		if ( is_wp_error( $term ) ) {
			throw new CEI_Exception( $term->get_error_message() );
		}
		return (int) $term['term_id'];
	}
}
