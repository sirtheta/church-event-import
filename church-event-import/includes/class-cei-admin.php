<?php
defined( 'ABSPATH' ) || exit;

/** Seiten und Formulare im WordPress-Admin. */
class CEI_Admin {

	const PAGE       = 'cei-import';
	const SETTINGS   = 'cei-settings';
	const CAPABILITY = 'edit_others_posts';

	/** Mehr Zeilen überfordern Browser und Speicher. */
	const MAX_ROWS = 2000;

	const STATUS_LABELS = array(
		'new'       => 'Neu',
		'changed'   => 'Geändert',
		'unchanged' => 'Unverändert',
		'suspected' => 'Vermutlich vorhanden',
		'removed'   => 'Nicht mehr im Kalender',
		'elsewhere' => 'Nicht in diesem Kalender',
		'series'    => 'Jetzt Serientermin',
	);

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'settings_init' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_cei_import', array( __CLASS__, 'handle_import' ) );
	}

	public static function menu() {
		add_menu_page( 'Veranstaltungs-Import', 'Termin-Import', self::CAPABILITY, self::PAGE, array( __CLASS__, 'render_import' ), 'dashicons-calendar-alt', 26 );
		add_submenu_page( self::PAGE, 'Veranstaltungs-Import', 'Importieren', self::CAPABILITY, self::PAGE, array( __CLASS__, 'render_import' ) );
		add_submenu_page( self::PAGE, 'Einstellungen: Veranstaltungs-Import', 'Einstellungen', 'manage_options', self::SETTINGS, array( __CLASS__, 'render_settings' ) );
	}

	public static function settings_init() {
		register_setting( self::SETTINGS, CEI_Settings::OPTION, array( 'sanitize_callback' => array( 'CEI_Settings', 'sanitize' ) ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) && false === strpos( (string) $hook, self::SETTINGS ) ) {
			return;
		}
		wp_enqueue_style( 'cei-admin', plugins_url( 'assets/admin.css', CEI_FILE ), array(), CEI_VERSION );
		wp_enqueue_script( 'cei-admin', plugins_url( 'assets/admin.js', CEI_FILE ), array(), CEI_VERSION, true );
	}

	/* ---------- Import ---------- */

	public static function handle_import() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'Keine Berechtigung.', 403 );
		}
		check_admin_referer( 'cei_import' );

		$rows   = isset( $_POST['rows'] ) && is_string( $_POST['rows'] ) ? json_decode( wp_unslash( $_POST['rows'] ), true ) : null;
		$status = isset( $_POST['event_status'] ) && 'publish' === $_POST['event_status'] ? 'publish' : 'draft';
		$source = isset( $_POST['source'] ) && is_string( $_POST['source'] ) && preg_match( '/^[a-f0-9]{32}$/', $_POST['source'] ) ? $_POST['source'] : 'file';

		if ( ! CEI_Event_Store::is_available() || ! is_array( $rows ) ) {
			$results = array(
				array(
					'ok'      => false,
					'title'   => 'Import',
					'message' => 'Es wurden keine gültigen Daten übermittelt oder der Veranstaltungstyp fehlt.',
					'post_id' => 0,
				),
			);
		} else {
			ignore_user_abort( true );
			$saved = 0;
			$save  = function ( array $results ) use ( $rows, $source, &$saved ) {
				// Zwischenstand höchstens einmal pro Sekunde, damit nach einem Abbruch ein Bericht bleibt.
				if ( time() > $saved ) {
					$saved = time();
					self::save_results( $results, count( $rows ), $source );
				}
			};
			$save( array() );
			$results = CEI_Importer::run( $rows, $status, $source, $save );
		}
		self::save_results( $results, count( $results ), $source );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&done=1' ) );
		exit;
	}

	private static function save_results( array $results, int $total, string $source ) {
		set_transient(
			self::results_key(),
			array(
				'entries' => $results,
				'total'   => $total,
				'source'  => $source,
			),
			10 * MINUTE_IN_SECONDS
		);
	}

	private static function results_key(): string {
		return 'cei_results_' . get_current_user_id();
	}

	public static function render_import() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$settings = CEI_Settings::get();
		$from     = wp_date( 'Y-m-d' );
		$preview  = null;
		$error    = '';

		if ( ! $_POST && isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			// PHP verwirft das ganze Formular, wenn es grösser als post_max_size ist.
			$error = CEI_Calendar_Source::too_large_message();
		} elseif ( isset( $_POST['cei_load'] ) ) {
			check_admin_referer( 'cei_load' );
			$input = isset( $_POST['from'] ) && is_string( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
			$date  = DateTime::createFromFormat( '!Y-m-d', $input );
			if ( $date && $date->format( 'Y-m-d' ) === $input ) {
				$from = $input;
				try {
					$preview = self::build_preview( 'file' === $_POST['cei_load'], $from, $settings );
				} catch ( CEI_Exception $e ) {
					$error = $e->getMessage();
				}
			} else {
				$error = 'Das Startdatum ist ungültig.';
			}
		}

		echo '<div class="wrap cei"><h1>Veranstaltungs-Import</h1>';
		if ( ! CEI_Event_Store::is_available() ) {
			self::notice( 'error', 'Der Veranstaltungstyp «event» fehlt. Bitte prüfen, ob das Theme Adore Church und das Plugin «adorechurch-core» aktiv sind.' );
			echo '</div>';
			return;
		}
		echo '<noscript>';
		self::notice( 'error', 'Diese Seite benötigt JavaScript.' );
		echo '</noscript>';
		if ( ! $preview && ! $error ) {
			$preview = self::render_results();
		}
		if ( $error ) {
			self::notice( 'error', $error . ' Es wurde nichts verändert.' );
		}
		self::render_load_form( $settings, $from );
		self::render_table( $preview, $settings );
		echo '</div>';
	}

	private static function build_preview( bool $is_file, string $from, array $settings ): array {
		if ( $is_file ) {
			$ics    = CEI_Calendar_Source::read_upload( isset( $_FILES['ics'] ) ? $_FILES['ics'] : array() );
			$source = null;
		} else {
			if ( '' === $settings['url'] ) {
				throw new CEI_Exception( 'In den Einstellungen ist noch kein Kalender-Link hinterlegt.' );
			}
			$ics    = CEI_Calendar_Source::fetch( $settings['url'] );
			$source = CEI_Calendar_Source::source_id( $settings['url'] );
		}
		$parsed   = ( new CEI_Ics_Parser( wp_timezone() ) )->parse( $ics );
		$filtered = CEI_Event_Filter::apply( $parsed['events'], $settings['keyword'], $from, $settings['replacements'] );
		if ( count( $filtered['events'] ) > self::MAX_ROWS ) {
			throw new CEI_Exception( sprintf( 'Der Kalender enthält mehr als %d passende Termine. Bitte ein späteres Startdatum wählen.', self::MAX_ROWS ) );
		}
		// Termine mit unlesbarem Beginn stehen noch im Kalender und gelten nicht als gelöscht.
		$filtered['uids'] = array_merge( $filtered['uids'], $parsed['unreadable'] );

		return array(
			'rows'     => CEI_Matcher::match( $filtered, CEI_Event_Store::get_existing( $from ), $from, $source ),
			'warnings' => $parsed['warnings'],
			'series'   => $filtered['series'],
			'source'   => null === $source ? 'file' : $source,
		);
	}

	private static function render_load_form( array $settings, string $from ) {
		$has_url = '' !== $settings['url'];
		?>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>" class="cei-load">
			<?php wp_nonce_field( 'cei_load' ); ?>
			<p>
				<label for="cei-from">Termine ab</label>
				<input type="date" id="cei-from" name="from" value="<?php echo esc_attr( $from ); ?>" required>
				<button class="button button-primary" name="cei_load" value="link" <?php disabled( ! $has_url ); ?>>Termine laden</button>
				<?php if ( ! $has_url ) : ?>
					<span class="description">
						<?php if ( current_user_can( 'manage_options' ) ) : ?>
							Zuerst den <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SETTINGS ) ); ?>">Kalender-Link hinterlegen</a>.
						<?php else : ?>
							Ein Administrator muss zuerst den Kalender-Link hinterlegen.
						<?php endif; ?>
					</span>
				<?php endif; ?>
			</p>
			<p class="description">
				Alle Zeiten gelten in der Zeitzone der Website: <strong><?php echo esc_html( wp_timezone_string() ); ?></strong> (änderbar unter «Einstellungen → Allgemein»).
			</p>
			<details <?php echo $has_url ? '' : 'open'; ?>>
				<summary>Stattdessen eine ICS-Datei verwenden</summary>
				<p>
					<input type="file" name="ics" accept=".ics,text/calendar" aria-label="ICS-Datei">
					<button class="button" name="cei_load" value="file">Datei laden</button>
				</p>
			</details>
		</form>
		<?php
	}

	private static function render_table( $preview, array $settings ) {
		$rows = $preview ? $preview['rows'] : array();
		if ( $preview ) {
			foreach ( array_slice( $preview['warnings'], 0, 20 ) as $warning ) {
				self::notice( 'warning', $warning );
			}
			if ( count( $preview['warnings'] ) > 20 ) {
				self::notice( 'warning', sprintf( 'Dazu kommen %d weitere Hinweise dieser Art.', count( $preview['warnings'] ) - 20 ) );
			}
			if ( $preview['series'] ) {
				self::notice( 'warning', 'Serientermine werden nicht importiert. Bitte bei Bedarf von Hand erfassen: ' . implode( ', ', array_slice( $preview['series'], 0, 50 ) ) . ( count( $preview['series'] ) > 50 ? ' …' : '' ) );
			}
			if ( ! $rows ) {
				self::notice( 'info', sprintf( 'Keine Termine gefunden, deren Beschreibung mit «%s» beginnt.', $settings['keyword'] ) );
			}
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="cei-import-form" data-token="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
			<?php wp_nonce_field( 'cei_import' ); ?>
			<input type="hidden" name="action" value="cei_import">
			<input type="hidden" name="source" value="<?php echo esc_attr( $preview ? $preview['source'] : 'file' ); ?>">
			<input type="hidden" name="rows" value="[]">
			<table class="widefat cei-table" <?php echo $rows ? '' : 'hidden'; ?>>
				<thead>
					<tr>
						<td class="check-column"><input type="checkbox" id="cei-all" aria-label="Alle auswählen"></td>
						<th scope="col">Status</th>
						<th scope="col">Titel und Text</th>
						<th scope="col">Beginn und Ende</th>
						<th scope="col">Ort und Kategorie</th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( $rows as $row ) {
						self::render_row( $row, $settings );
					}
					?>
				</tbody>
			</table>
			<p id="cei-message" class="cei-message" role="alert"></p>
			<p class="cei-actions">
				<button type="button" class="button" id="cei-add">Zeile hinzufügen</button>
				<span class="cei-submit" <?php echo $rows ? '' : 'hidden'; ?>>
					<button class="button button-primary" name="event_status" value="publish">Übernehmen und veröffentlichen</button>
					<button class="button" name="event_status" value="draft">Übernehmen, Neue als Entwurf</button>
					<span id="cei-count" aria-live="polite"></span>
				</span>
			</p>
		</form>
		<template id="cei-row-template">
			<?php
			$today = wp_date( 'Y-m-d' );
			self::render_row(
				array(
					'status'    => 'new',
					'uid'       => '',
					'title'     => '',
					'raw_title' => '',
					'start'     => "$today 09:30",
					'end'       => "$today 12:00",
					'raw_start' => "$today 09:30",
					'raw_end'   => "$today 12:00",
					'post_id'   => 0,
					'old'       => null,
					'current'   => null,
				),
				$settings
			);
			?>
		</template>
		<?php
	}

	private static function render_row( array $row, array $settings ) {
		$status   = $row['status'];
		$actions  = array(
			'new'       => 'create',
			'changed'   => 'update',
			'suspected' => 'link',
			'removed'   => 'trash',
			'elsewhere' => 'trash',
			'series'    => '',
			'unchanged' => '',
		);
		$editable = in_array( $status, array( 'new', 'changed', 'suspected' ), true );
		$with_all = in_array( $status, array( 'new', 'suspected' ), true );
		$name     = '' !== $row['title'] ? $row['title'] : 'neue Zeile';
		$data     = array(
			'uid'     => $row['uid'],
			'post_id' => $row['post_id'],
			'action'  => $actions[ $status ],
			'origin'  => $status,
			'cal'     => array(
				'title' => $row['raw_title'],
				'start' => $row['raw_start'],
				'end'   => $row['raw_end'],
			),
		);
		if ( ! empty( $row['key'] ) ) {
			$data['key'] = $row['key'];
		}
		// Nach einem Fehler sind die Zeilen wieder angewählt, ausser es geht um eine Löschung.
		$checked = ( 'new' === $status && empty( $row['conflict'] ) ) || ( ! empty( $row['retry'] ) && 'trash' !== $actions[ $status ] );
		$current = $row['current'];
		?>
		<tr class="cei-row cei-<?php echo esc_attr( $status ); ?>" data-row="<?php echo esc_attr( wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) ); ?>">
			<th scope="row" class="check-column">
				<?php if ( '' !== $actions[ $status ] ) : ?>
					<input type="checkbox" class="cei-select" <?php checked( $checked ); ?> aria-label="<?php echo esc_attr( "Auswählen: $name" ); ?>">
				<?php endif; ?>
			</th>
			<td>
				<span class="cei-badge"><?php echo esc_html( self::STATUS_LABELS[ $status ] ); ?></span>
				<?php if ( 'suspected' === $status ) : ?>
					<select class="cei-action" aria-label="Aktion">
						<option value="link">Verknüpfen</option>
						<option value="create">Als neu anlegen</option>
					</select>
					<?php if ( $current && $current['end'] !== $row['raw_end'] ) : ?>
						<small>Das Ende weicht ab. Verknüpfen ändert die Zeiten nicht, danach erscheint der Termin als «Geändert».</small>
					<?php endif; ?>
				<?php elseif ( 'removed' === $status ) : ?>
					<small>Auswahl legt die Veranstaltung in den Papierkorb.</small>
				<?php elseif ( 'elsewhere' === $status ) : ?>
					<small>Über einen anderen Link oder eine Datei importiert. Auswahl legt die Veranstaltung in den Papierkorb.</small>
				<?php elseif ( 'series' === $status ) : ?>
					<small>Im Kalender ist daraus eine Serie geworden. Bitte die Veranstaltung von Hand prüfen.</small>
				<?php elseif ( 'changed' === $status ) : ?>
					<small>Auswahl aktualisiert Titel und Zeiten.</small>
				<?php endif; ?>
				<?php if ( $row['post_id'] ) : ?>
					<a href="<?php echo esc_url( (string) get_edit_post_link( $row['post_id'], 'raw' ) ); ?>" target="_blank">Veranstaltung öffnen</a>
				<?php endif; ?>
			</td>
			<?php if ( $editable ) : ?>
				<td>
					<input type="text" data-field="title" value="<?php echo esc_attr( $row['title'] ); ?>" aria-label="Titel" placeholder="Titel">
					<?php if ( $current && $current['title'] !== $row['title'] ) : ?>
						<small>In WordPress: <?php echo esc_html( $current['title'] ); ?></small>
					<?php endif; ?>
					<?php if ( $with_all ) : ?>
						<textarea data-field="content" rows="2" aria-label="Text" placeholder="Text (optional)"><?php echo esc_textarea( isset( $row['content'] ) ? $row['content'] : '' ); ?></textarea>
					<?php endif; ?>
				</td>
				<td>
					<?php foreach ( array( 'start' => 'Beginn', 'end' => 'Ende' ) as $field => $label ) : ?>
						<input type="datetime-local" data-field="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( str_replace( ' ', 'T', $row[ $field ] ) ); ?>" aria-label="<?php echo esc_attr( $label ); ?>">
						<?php if ( $current && $current[ $field ] !== $row[ $field ] ) : ?>
							<small>In WordPress: <?php echo esc_html( self::format_date( $current[ $field ] ) ); ?></small>
						<?php endif; ?>
						<?php if ( 'changed' === $status && $row[ "raw_$field" ] !== $row[ $field ] ) : ?>
							<small>Im Kalender: <?php echo esc_html( self::format_date( $row[ "raw_$field" ] ) ); ?></small>
						<?php endif; ?>
					<?php endforeach; ?>
				</td>
			<?php else : ?>
				<td><strong><?php echo esc_html( $row['title'] ); ?></strong></td>
				<td><?php echo esc_html( self::format_date( $row['start'] ) ); ?><br><?php echo esc_html( self::format_date( $row['end'] ) ); ?></td>
			<?php endif; ?>
			<td>
				<?php if ( $with_all ) : ?>
					<?php self::select( 'location', 'Ort', $settings['locations'], isset( $row['location'] ) ? $row['location'] : '' ); ?>
					<?php self::select( 'category', 'Kategorie', $settings['categories'], isset( $row['category'] ) ? $row['category'] : '' ); ?>
				<?php else : ?>
					<small>bleibt wie in WordPress</small>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	private static function select( string $field, string $label, array $options, string $selected ) {
		printf( '<select data-field="%s" aria-label="%s">', esc_attr( $field ), esc_attr( $label ) );
		foreach ( $options as $option ) {
			printf( '<option value="%1$s"%2$s>%1$s</option>', esc_attr( $option ), selected( $option, $selected, false ) );
		}
		echo '</select>';
	}

	private static function format_date( string $value ): string {
		if ( ! CEI_Importer::is_date( $value ) ) {
			return '' !== $value ? $value : '(leer)';
		}
		$date = DateTime::createFromFormat( '!Y-m-d H:i', $value );
		return $date->format( 'd.m.Y H:i' );
	}

	/** Zeigt den letzten Bericht. Liefert fehlgeschlagene Zeilen samt Eingaben zum Wiederholen, sonst null. */
	private static function render_results() {
		$saved = get_transient( self::results_key() );
		if ( ! is_array( $saved ) || ! isset( $saved['entries'], $saved['total'], $saved['source'] ) ) {
			return null;
		}
		if ( count( $saved['entries'] ) < $saved['total'] && CEI_Lock::is_busy() ) {
			self::notice( 'info', sprintf( 'Ein Import läuft noch (%d von %d Zeilen). Bitte diese Seite in einer Minute neu laden.', count( $saved['entries'] ), $saved['total'] ) );
			return null;
		}
		delete_transient( self::results_key() );
		$results = $saved['entries'];
		if ( count( $results ) < $saved['total'] ) {
			self::notice( 'error', sprintf( 'Der letzte Import wurde unterbrochen: Für %d von %d Zeilen liegt kein Ergebnis vor. Bitte die Termine neu laden und prüfen, Handeinträge unter «Veranstaltungen» kontrollieren.', $saved['total'] - count( $results ), $saved['total'] ) );
		}
		$failed = count( array_filter( $results, function ( $r ) { return ! $r['ok']; } ) );

		printf( '<div class="notice notice-%s"><p><strong>%d erledigt, %d fehlgeschlagen</strong></p><ul class="cei-results">', $failed ? 'warning' : 'success', count( $results ) - $failed, (int) $failed );
		foreach ( $results as $result ) {
			$title = '' !== $result['title'] ? $result['title'] : '(ohne Titel)';
			$link  = $result['post_id'] && 'trash' !== get_post_status( $result['post_id'] ) ? get_edit_post_link( $result['post_id'], 'raw' ) : '';
			printf(
				'<li>%s: %s%s</li>',
				$link ? sprintf( '<a href="%s">%s</a>', esc_url( $link ), esc_html( $title ) ) : esc_html( $title ),
				$result['ok'] ? '' : '<strong>Fehler</strong> – ',
				esc_html( $result['message'] )
			);
		}
		echo '</ul></div>';

		$rows = self::retry_rows( $results );
		return $rows ? array(
			'rows'     => $rows,
			'warnings' => array(),
			'series'   => array(),
			'source'   => $saved['source'],
		) : null;
	}

	private static function retry_rows( array $results ): array {
		$statuses = array(
			'create' => 'new',
			'update' => 'changed',
			'link'   => 'suspected',
			'trash'  => 'removed',
		);
		$rows     = array();
		foreach ( $results as $result ) {
			if ( $result['ok'] || ! isset( $result['row'], $statuses[ $result['row']['action'] ] ) ) {
				continue;
			}
			$row    = $result['row'];
			$rows[] = array(
				'status'    => 'elsewhere' === $row['origin'] && 'trash' === $row['action'] ? 'elsewhere' : $statuses[ $row['action'] ],
				'raw_title' => $row['cal']['title'],
				'raw_start' => $row['cal']['start'],
				'raw_end'   => $row['cal']['end'],
				'old'       => null,
				'current'   => null,
				'retry'     => empty( $row['conflict'] ),
			) + $row;
		}
		return $rows;
	}

	private static function notice( string $type, string $message ) {
		printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $type ), esc_html( $message ) );
	}

	/* ---------- Einstellungen ---------- */

	public static function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s            = CEI_Settings::get();
		$replacements = array();
		foreach ( $s['replacements'] as $search => $replace ) {
			$replacements[] = "$search => $replace";
		}
		$name = CEI_Settings::OPTION;
		?>
		<div class="wrap cei">
			<h1>Einstellungen: Veranstaltungs-Import</h1>
			<?php settings_errors(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( self::SETTINGS ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="cei-url">Kalender-Link</label></th>
						<td>
							<input type="text" inputmode="url" class="large-text code" id="cei-url" name="<?php echo esc_attr( $name ); ?>[url]" value="<?php echo esc_attr( $s['url'] ); ?>" placeholder="https://cloud.example.org/apps/calendar/p/…">
							<p class="description">In Nextcloud beim Kalender «Teilen» wählen, den öffentlichen Link erstellen und hier einfügen.<br>
							Achtung: Wer diesen Link kennt, kann den ganzen geteilten Kalender lesen, auch Termine ohne Schlüsselwort.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="cei-keyword">Schlüsselwort</label></th>
						<td>
							<input type="text" id="cei-keyword" name="<?php echo esc_attr( $name ); ?>[keyword]" value="<?php echo esc_attr( $s['keyword'] ); ?>" required>
							<p class="description">Geladen werden nur Termine, deren Beschreibung damit beginnt. Gross- und Kleinschreibung zählt.</p>
						</td>
					</tr>
					<?php
					self::textarea( 'replacements', 'Ersetzungen im Titel', $replacements, 'Eine pro Zeile, nur ganze Wörter: GD => Gottesdienst' );
					self::textarea( 'locations', 'Orte', $s['locations'], 'Einer pro Zeile. Der erste ist vorausgewählt.' );
					self::textarea( 'categories', 'Kategorien', $s['categories'], 'Eine pro Zeile. Die erste ist vorausgewählt. Fehlende Kategorien werden beim Import angelegt.' );
					?>
				</table>
				<?php submit_button( 'Einstellungen speichern' ); ?>
			</form>
		</div>
		<?php
	}

	private static function textarea( string $key, string $label, array $lines, string $help ) {
		printf(
			'<tr><th scope="row"><label for="cei-%1$s">%2$s</label></th><td><textarea class="large-text" rows="%3$d" id="cei-%1$s" name="%4$s[%1$s]">%5$s</textarea><p class="description">%6$s</p></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			max( 3, count( $lines ) + 1 ),
			esc_attr( CEI_Settings::OPTION ),
			esc_textarea( implode( "\n", $lines ) ),
			esc_html( $help )
		);
	}
}
