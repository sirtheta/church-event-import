<?php
/** Test gegen echtes WordPress mit Theme: docker compose run --rm cli eval-file /tests/integration.php */
$GLOBALS['cei_fail'] = 0;
$GLOBALS['cei_pass'] = 0;
function check( $name, $expected, $actual ) {
	if ( $expected === $actual ) {
		$GLOBALS['cei_pass']++;
		return;
	}
	$GLOBALS['cei_fail']++;
	echo "FAIL  $name\n      erwartet " . wp_json_encode( $expected ) . ', erhalten ' . wp_json_encode( $actual ) . "\n";
}
/** Bis PHP 8.0 nötig, ab 8.5 veraltet. */
function open_method( ReflectionMethod $method ) {
	if ( PHP_VERSION_ID < 80100 ) {
		$method->setAccessible( true );
	}
}
function row( array $o = array() ) {
	return $o + array(
		'action' => 'create', 'uid' => 'it-1', 'title' => 'Gottesdienst "Berg" & Tal \\o/', 'content' => "Zeile 1\n<strong>fett</strong><script>x</script>",
		'start' => '2031-01-05 09:30', 'end' => '2031-01-05 11:00', 'location' => 'Expohalle Thun', 'category' => 'Gottesdienst',
		'post_id' => 0, 'cal' => array( 'title' => 'GD \\o/', 'start' => '2031-01-05 09:30', 'end' => '2031-01-05 11:00' ),
	);
}
function run_one( array $row, $status = 'publish', $source = 'file' ) {
	return CEI_Importer::run( array( $row ), $status, $source )[0];
}
function cleanup() {
	foreach ( get_posts( array( 'post_type' => array( 'event', 'post' ), 'post_status' => array( 'any', 'trash' ), 'numberposts' => -1, 'meta_key' => '_cei_test' ) ) as $p ) {
		wp_delete_post( $p->ID, true );
	}
}
// Früh markieren, damit auch absichtlich abgebrochene Veranstaltungen aufgeräumt werden.
add_action( 'save_post', function ( $id ) { add_post_meta( $id, '_cei_test', 1, true ); }, 1 );

cleanup();
$old_settings = get_option( 'cei_settings' );
delete_option( 'cei_settings' );
wp_set_current_user( get_users( array( 'role' => 'administrator' ) )[0]->ID );
check( 'Theme-Typ vorhanden', true, CEI_Event_Store::is_available() );

/* Anlegen: Felder wie in der Desktop-App */
$r  = run_one( row(), 'draft' );
$id = $r['post_id'];
check( 'angelegt', true, $r['ok'] );
$post = get_post( $id );
check( 'Typ und Status', array( 'event', 'draft' ), array( $post->post_type, $post->post_status ) );
check( 'Titel mit Sonderzeichen', 'Gottesdienst "Berg" & Tal \\o/', html_entity_decode( $post->post_title ) );
$text = $post->post_content; // Ältere WordPress-Versionen lassen den Inhalt von <script> als Text stehen.
check( 'Text bereinigt', true, 0 === strpos( $text, "Zeile 1\n<strong>fett</strong>" ) && false === stripos( $text, '<script' ) );
check( 'Kategorie', array( 'Gottesdienst' ), wp_get_object_terms( $id, 'event-category', array( 'fields' => 'names' ) ) );

preg_match_all( '/WriteElementString\("((?:_|imic_|adore_)\w+)", (.+?)\);/', file_get_contents( '/fixtures/GenerateXML.cs' ), $m, PREG_SET_ORDER );
check( '26 Felder in der Desktop-App', 26, count( $m ) );
$dynamic = array(
	'imic_event_start_dt' => '2031-01-05 09:30', 'imic_event_end_dt' => '2031-01-05 11:00',
	'imic_event_frequency_end' => '2031-01-05', 'imic_event_address2' => 'Expohalle Thun',
);
foreach ( $m as $f ) {
	$expected = isset( $dynamic[ $f[1] ] ) ? $dynamic[ $f[1] ] : trim( $f[2], '"' );
	check( "Feld $f[1]", array( $expected ), get_post_meta( $id, $f[1] ) );
}

/* Dublette und Vorhandenes */
check( 'zweites Absenden legt nichts an', false, run_one( row() )['ok'] );
$existing = array_values( array_filter( CEI_Event_Store::get_existing( '2030-01-01' ), function ( $e ) use ( $id ) { return $e['post_id'] === $id; } ) );
check( 'Kalenderwerte gespeichert', array( 'it-1', 'file', 'GD \\o/', '2031-01-05 09:30' ), array( $existing[0]['uid'], $existing[0]['source'], $existing[0]['cal_title'], $existing[0]['cal_start'] ) );
check( 'Titel lesbar', 'Gottesdienst "Berg" & Tal \\o/', $existing[0]['title'] );

/* Aktualisieren */
$r = run_one( row( array( 'action' => 'update', 'post_id' => $id, 'title' => 'Neu', 'content' => 'ANDERS', 'location' => 'Winteregg, 3622 Homberg', 'category' => 'Event',
	'start' => '2031-01-06 10:00', 'end' => '2031-01-07 12:00', 'cal' => array( 'title' => 'Neu', 'start' => '2031-01-06 10:00', 'end' => '2031-01-07 12:00' ) ) ), 'publish' );
$post = get_post( $id );
check( 'aktualisiert', array( true, 'Neu', 'draft' ), array( $r['ok'], $post->post_title, $post->post_status ) );
check( 'Zeiten aktualisiert', array( '2031-01-06 10:00', '2031-01-07 12:00', '2031-01-07' ), array( get_post_meta( $id, 'imic_event_start_dt', true ), get_post_meta( $id, 'imic_event_end_dt', true ), get_post_meta( $id, 'imic_event_frequency_end', true ) ) );
check( 'Text, Ort, Kategorie bleiben', array( $text, 'Expohalle Thun', array( 'Gottesdienst' ) ), array( $post->post_content, get_post_meta( $id, 'imic_event_address2', true ), wp_get_object_terms( $id, 'event-category', array( 'fields' => 'names' ) ) ) );
check( 'falsche UID wird abgelehnt', false, run_one( row( array( 'action' => 'update', 'uid' => 'fremd', 'post_id' => $id ) ) )['ok'] );

/* Verknüpfen */
$legacy = wp_insert_post( array( 'post_type' => 'event', 'post_status' => 'publish', 'post_title' => 'Alt', 'post_content' => 'alt', 'meta_input' => array( 'imic_event_start_dt' => '2031-02-01 09:30', 'imic_event_end_dt' => '2031-02-01 11:00' ) ) );
check( 'Datei-Import ohne UID ist sichtbar', 1, count( array_filter( CEI_Event_Store::get_existing( '2031-02-01' ), function ( $e ) use ( $legacy ) { return $e['post_id'] === $legacy && '' === $e['uid']; } ) ) );
check( 'verknüpft', true, run_one( row( array( 'action' => 'link', 'uid' => 'it-2', 'post_id' => $legacy ) ) )['ok'] );
check( 'Verknüpfen ändert Inhalt nicht', array( 'Alt', 'alt', 'it-2' ), array( get_post( $legacy )->post_title, get_post( $legacy )->post_content, get_post_meta( $legacy, '_cei_uid', true ) ) );
check( 'nicht mit zweitem Termin verknüpfen', false, run_one( row( array( 'action' => 'link', 'uid' => 'it-3', 'post_id' => $legacy ) ) )['ok'] );

/* Schutz fremder Beiträge */
$foreign = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Blog', 'meta_input' => array( '_cei_uid' => 'it-1' ) ) );
foreach ( array( 'update', 'trash', 'link' ) as $action ) {
	check( "Blogbeitrag geschützt: $action", false, run_one( row( array( 'action' => $action, 'post_id' => $foreign ) ) )['ok'] );
}
$plain = wp_insert_post( array( 'post_type' => 'event', 'post_status' => 'publish', 'post_title' => 'Handarbeit' ) );
check( 'nicht verwaltete Veranstaltung bleibt', array( false, 'publish' ), array( run_one( row( array( 'action' => 'trash', 'uid' => '', 'post_id' => $plain ) ) )['ok'], get_post_status( $plain ) ) );

/* Papierkorb */
add_filter( 'cei_trash_enabled', '__return_false' );
check( 'ohne Papierkorb wird nicht endgültig gelöscht', array( false, 'draft' ), array( run_one( row( array( 'action' => 'trash', 'post_id' => $id ) ) )['ok'], get_post_status( $id ) ) );
remove_filter( 'cei_trash_enabled', '__return_false' );
check( 'in den Papierkorb', array( true, 'trash' ), array( run_one( row( array( 'action' => 'trash', 'post_id' => $id ) ) )['ok'], get_post_status( $id ) ) );
$r = run_one( row() );
check( 'nach Papierkorb wieder neu möglich', true, $r['ok'] );

/* Vorschau: Werte überstehen den Weg durch das HTML */
$render = new ReflectionMethod( 'CEI_Admin', 'render_row' );
open_method( $render );
$raw = 'A &amp; "B" <i> \'C\'';
ob_start();
$render->invoke( null, array( 'status' => 'new', 'uid' => 'x', 'title' => $raw, 'raw_title' => $raw, 'start' => '2031-01-05 09:30', 'end' => '2031-01-05 11:00', 'raw_start' => '2031-01-05 09:30', 'raw_end' => '2031-01-05 11:00', 'post_id' => 0, 'old' => null, 'current' => null ), CEI_Settings::get() );
preg_match( '/data-row="([^"]*)"/', ob_get_clean(), $m );
check( 'Originaltitel bleibt exakt erhalten', $raw, json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true )['cal']['title'] );

/* Prüfungen je Zeile */
$bad = array(
	'ohne Titel' => array( 'title' => ' ' ), 'ungültiger Beginn' => array( 'start' => '2031-02-31 10:00' ), 'Ende vor Beginn' => array( 'end' => '2031-01-05 09:00' ),
	'unbekannter Ort' => array( 'location' => 'Mond' ), 'unbekannte Kategorie' => array( 'category' => 'Mond' ), 'unbekannte Aktion' => array( 'action' => 'boom' ), 'Array statt Text' => array( 'title' => array( 'x' ) ),
);
foreach ( $bad as $name => $o ) {
	check( $name, false, run_one( row( $o + array( 'uid' => 'bad' ) ) )['ok'] );
}
$rs = CEI_Importer::run( array( row( array( 'uid' => 'bad', 'title' => '' ) ), row( array( 'uid' => '' ) ), row( array( 'uid' => '' ) ) ), 'publish', 'file' );
check( 'Fehlerzeile stoppt andere nicht; Handeinträge ohne UID erlaubt', array( false, true, true ), array_column( $rs, 'ok' ) );
check( 'Handeintrag ist nicht verwaltet', '', get_post_meta( $rs[1]['post_id'], '_cei_uid', true ) );

/* Doppeltes Absenden: gleiche Zeile, gleicher Schlüssel */
$twice = row( array( 'uid' => '', 'key' => 'seite-1' ) );
$a     = run_one( $twice );
$b     = run_one( $twice );
check( 'Handeintrag doppelt gesendet: nur eine Veranstaltung', array( true, $a['post_id'] ), array( $b['ok'], $b['post_id'] ) );
$twice = row( array( 'uid' => 'it-key', 'key' => 'seite-2' ) );
$a     = run_one( $twice );
$b     = run_one( $twice );
check( 'Kalendertermin doppelt gesendet: kein Fehler, keine Dublette', array( true, $a['post_id'] ), array( $b['ok'], $b['post_id'] ) );
check( 'anderer Schlüssel, gleiche UID: abgelehnt', false, run_one( row( array( 'uid' => 'it-key', 'key' => 'seite-3' ) ) )['ok'] );
$trash = row( array( 'action' => 'trash', 'uid' => 'it-key', 'post_id' => $a['post_id'] ) );
check( 'Papierkorb doppelt gesendet', array( true, true ), array( run_one( $trash )['ok'], run_one( $trash )['ok'] ) );

/* Gleicher Schlüssel, aber andere Angaben: nicht als Erfolg melden */
$first = row( array( 'uid' => '', 'key' => 'seite-9' ) );
$a     = run_one( $first );
$b     = run_one( array( 'title' => 'Ganz anders' ) + $first );
check( 'geänderte Zeile wird nicht still verworfen', array( false, $a['post_id'] ), array( $b['ok'], $b['post_id'] ) );
check( 'anderer Status zählt als Änderung', false, run_one( $first, 'draft' )['ok'] );
check( 'Veranstaltung bleibt unverändert', $first['title'], html_entity_decode( get_post( $a['post_id'] )->post_title ) );
$c = run_one( $b['row'] );
check( 'bewusst nochmals gesendet entsteht eine eigene Veranstaltung', array( true, true ), array( $c['ok'], $c['post_id'] !== $a['post_id'] ) );
wp_set_object_terms( $a['post_id'], array(), 'event-category' );
run_one( $first );
check( 'fehlende Kategorie wird beim Wiederholen ergänzt', array( 'Gottesdienst' ), wp_get_object_terms( $a['post_id'], 'event-category', array( 'fields' => 'names' ) ) );

/* Sperre: Ein zweiter Import wartet und gibt dann auf */
$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$lock  = class_exists( 'CEI_Lock' ) ? CEI_Lock::name() : 'fehlt';
$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
add_filter( 'cei_lock_timeout', '__return_zero' );
$r = run_one( row( array( 'uid' => 'it-lock' ) ) );
check( 'gesperrt: nichts angelegt', array( false, 0 ), array( $r['ok'], $r['post_id'] ) );
$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
check( 'nach Freigabe geht es weiter', true, run_one( row( array( 'uid' => 'it-lock' ) ) )['ok'] );
check( 'Sperre wird freigegeben', '1', $other->get_var( $other->prepare( 'SELECT IS_FREE_LOCK(%s)', $lock ) ) );
remove_filter( 'cei_lock_timeout', '__return_zero' );

/* Verknüpfen: abweichendes Ende bleibt sichtbar */
$legacy2 = wp_insert_post( array( 'post_type' => 'event', 'post_status' => 'publish', 'post_title' => 'Alt2', 'meta_input' => array( 'imic_event_start_dt' => '2031-02-02 09:30', 'imic_event_end_dt' => '2031-02-02 11:00' ) ) );
$link    = row( array( 'action' => 'link', 'uid' => 'it-end', 'post_id' => $legacy2, 'cal' => array( 'title' => 'Alt2', 'start' => '2031-02-02 09:30', 'end' => '2031-02-02 12:00' ) ) );
check( 'verknüpft trotz anderem Ende', true, run_one( $link )['ok'] );
check( 'bekanntes Ende ist das der Website', '2031-02-02 11:00', get_post_meta( $legacy2, '_cei_calendar', true )['end'] );
check( 'Verknüpfen doppelt gesendet', true, run_one( $link )['ok'] );
$found = array_values( array_filter( CEI_Event_Store::get_existing( '2031-02-02' ), function ( $e ) use ( $legacy2 ) { return $e['post_id'] === $legacy2; } ) );
check( 'Ende der Website wird gelesen', '2031-02-02 11:00', $found[0]['end'] );

/* Datei-Import nimmt einem Termin nicht die Zuordnung zum Link */
$md5 = md5( 'x' );
$r   = run_one( row( array( 'uid' => 'it-src' ) ), 'publish', $md5 );
run_one( row( array( 'action' => 'update', 'uid' => 'it-src', 'post_id' => $r['post_id'] ) ), 'publish', 'file' );
check( 'Quelle bleibt der Link', $md5, get_post_meta( $r['post_id'], '_cei_source', true ) );
run_one( row( array( 'action' => 'update', 'uid' => 'it-src', 'post_id' => $r['post_id'] ) ), 'publish', md5( 'y' ) );
check( 'neuer Link übernimmt', md5( 'y' ), get_post_meta( $r['post_id'], '_cei_source', true ) );

/* Unerwarteter Fehler in einer Zeile */
$boom  = function ( $id, $post ) { if ( 'BUMM' === $post->post_title ) { throw new Error( 'geheimer Pfad' ); } };
$saved = array();
add_action( 'save_post', $boom, 10, 2 );
$batch = array( row( array( 'uid' => 'b1' ) ), row( array( 'uid' => 'b2', 'key' => 'k-b2', 'title' => 'BUMM' ) ), row( array( 'uid' => 'b3' ) ) );
$log   = ini_set( 'error_log', '/dev/null' );
$rs    = CEI_Importer::run( $batch, 'publish', 'file', function ( $results ) use ( &$saved ) { $saved[] = count( $results ); } );
ini_set( 'error_log', $log );
remove_action( 'save_post', $boom );
check( 'übrige Zeilen laufen weiter', array( true, false, true ), array_column( $rs, 'ok' ) );
check( 'Zwischenstand nach jeder Zeile', array( 1, 2, 3 ), $saved );
check( 'Meldung verrät keine Interna', false, strpos( $rs[1]['message'], 'geheim' ) );
check( 'Eingaben der Fehlerzeile bleiben', 'BUMM', $rs[1]['row']['title'] );
check( 'erfolgreiche Zeile wird nicht zurückgegeben', false, isset( $rs[0]['row'] ) );
$again = run_one( $batch[1] );
check( 'Wiederholen findet die halbfertige Veranstaltung', true, $again['ok'] );
check( 'halbfertige Veranstaltung hat Kategorie', array( 'Gottesdienst' ), wp_get_object_terms( $again['post_id'], 'event-category', array( 'fields' => 'names' ) ) );

/* Manipulierte Anfragen */
foreach ( array( 'end' => "2090\0x", 'start' => 'kein Datum' ) as $field => $value ) {
	$cal = array( $field => $value ) + row()['cal'];
	check( "Kalenderwert $field wird geprüft", false, run_one( row( array( 'uid' => 'evil', 'cal' => $cal ) ) )['ok'] );
}
$r = run_one( row( array( 'uid' => 'nul', 'start' => "2031-01-05\0 09:30" ) ) );
check( 'NUL im Datum wird entfernt', '2031-01-05 09:30', get_post_meta( $r['post_id'], 'imic_event_start_dt', true ) );
check( 'unvollständige Uhrzeit', false, run_one( row( array( 'uid' => 'evil', 'cal' => array( 'title' => 'x', 'start' => '2031-01-05 09:30', 'end' => '2031-01-05 9:30' ) ) ) )['ok'] );
$poison = wp_insert_post( array( 'post_type' => 'event', 'post_status' => 'publish', 'post_title' => 'Gift', 'meta_input' => array( '_cei_uid' => 'gift', '_cei_source' => 'S', '_cei_calendar' => array( 'title' => array( 'x' ), 'start' => "2090-01-01", 'end' => "2090\0x" ) ) ) );

/* Rechte: Rolle ohne «Veröffentlichen» */
add_role( 'cei_test', 'Test', array( 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'edit_published_posts' => true ) );
$admin = get_current_user_id();
$user  = wp_insert_user( array( 'user_login' => 'cei_test_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'cei_test' ) );
wp_set_current_user( $user );
$r = run_one( row( array( 'uid' => 'it-role' ) ), 'publish' );
check( 'ohne Recht nur Entwurf', array( true, 'draft' ), array( $r['ok'], get_post_status( $r['post_id'] ) ) );
check( 'Meldung nennt Entwurf', true, false !== strpos( $r['message'], 'Entwurf' ) );
wp_set_current_user( $admin );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $user );
remove_role( 'cei_test' );

/* Kalender abrufen */
$response = null;
$requested = '';
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$response, &$requested ) { $requested = $url; return $response; }, 10, 3 );
function fetch_fails() {
	try { CEI_Calendar_Source::fetch( 'https://example.org/apps/calendar/p/T1' ); } catch ( CEI_Exception $e ) { return true; }
	return false;
}
$ok = array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => 200, 'message' => 'OK' ) );
$response = array( 'body' => 'INHALT' ) + $ok;
check( 'Abruf liefert Inhalt', 'INHALT', CEI_Calendar_Source::fetch( 'https://example.org/apps/calendar/p/T1' ) );
check( 'Export-Adresse verwendet', 'https://example.org/remote.php/dav/public-calendars/T1?export', $requested );
$response = array( 'body' => 'x', 'response' => array( 'code' => 404, 'message' => 'Not Found' ) ) + $ok;
check( 'HTTP 404', true, fetch_fails() );
$response = new WP_Error( 'http', 'timeout' );
check( 'Zeitüberschreitung', true, fetch_fails() );
$response = array( 'body' => str_repeat( 'x', 5 * 1024 * 1024 + 1 ) ) + $ok;
check( 'zu gross', true, fetch_fails() );

$response = array( 'body' => '', 'response' => array( 'code' => 302, 'message' => 'Found' ) ) + $ok;
check( 'Weiterleitung wird abgelehnt', true, fetch_fails() );
$args = array();
$grab = function ( $pre, $a ) use ( &$args ) { $args = $a; return $pre; };
add_filter( 'pre_http_request', $grab, 5, 2 );
fetch_fails();
remove_filter( 'pre_http_request', $grab, 5 );
check( 'folgt keinen Weiterleitungen', 0, $args['redirection'] );

/* Updates von GitHub */
$plugin = 'church-event-import/church-event-import.php';
$header = get_plugin_data( WP_PLUGIN_DIR . "/$plugin", false, false );
$zip    = 'https://github.com/sirtheta/church-event-import/releases/download/v99.0.1/church-event-import.zip';
$update = function ( $headers = array() ) use ( $header, $plugin ) { return apply_filters( 'update_plugins_github.com', false, $headers + $header, $plugin, array() ); };
$response = array( 'headers' => array( 'location' => $zip ), 'body' => '', 'response' => array( 'code' => 302, 'message' => 'Found' ) ) + $ok;
check( 'neues Release', array( 'church-event-import', '99.0.1', $zip ), array( $update()['slug'], $update()['version'], $update()['package'] ) );
check( 'fremdes Plugin bleibt unberührt', false, $update( array( 'UpdateURI' => 'https://github.com/andere/plugin' ) ) );
$response['headers']['location'] = 'https://example.org/v99.0.1/church-event-import.zip';
check( 'fremde Paket-Adresse wird ignoriert', array( $header['Version'], '' ), array( $update()['version'], $update()['package'] ) );
$response = new WP_Error( 'http', 'timeout' );
check( 'GitHub nicht erreichbar', array( $header['Version'], '' ), array( $update()['version'], $update()['package'] ) );
$response = $ok;

/* Echter lokaler Server: Weiterleitung und Kompression */
$server = proc_open( array( PHP_BINARY, '-S', '127.0.0.1:9911', '/tests/http-server.php' ), array( 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ), $pipes );
usleep( 700000 );
$open  = function () { return true; };
$ports = function () { return array( 9911 ); };
$mock  = $GLOBALS['wp_filter']['pre_http_request'];
unset( $GLOBALS['wp_filter']['pre_http_request'] );
add_filter( 'http_request_host_is_external', $open );
add_filter( 'http_allowed_safe_ports', $ports );
$request = new ReflectionMethod( 'CEI_Calendar_Source', 'request' );
open_method( $request );
$size = function ( $query ) use ( $request ) {
	$r = $request->invoke( null, "http://127.0.0.1:9911/?$query" );
	return is_wp_error( $r ) ? $r->get_error_message() : strlen( wp_remote_retrieve_body( $r ) );
};
check( 'unkomprimiert', 1000, $size( 'n=1000' ) );
check( 'einfach komprimiert', 1000, $size( 'n=1000&z=1' ) );
check( 'Grenze gilt auch entpackt', 5 * 1024 * 1024 + 1, $size( 'n=9000000&z=1' ) );
check( 'doppelt komprimiert umgeht die Grenze nicht', true, $size( 'n=9000000&z=2' ) < 100000 );
check( 'Weiterleitung wird nicht verfolgt', 302, wp_remote_retrieve_response_code( $request->invoke( null, 'http://127.0.0.1:9911/?r=1' ) ) );
remove_filter( 'http_request_host_is_external', $open );
remove_filter( 'http_allowed_safe_ports', $ports );
$GLOBALS['wp_filter']['pre_http_request'] = $mock;
proc_terminate( $server );

/* Vorschau aus dem Kalender */
function preview( $vevents ) {
	$GLOBALS['response']['body']     = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n{$vevents}END:VCALENDAR";
	$GLOBALS['response']['response'] = array( 'code' => 200, 'message' => 'OK' );
	$build = new ReflectionMethod( 'CEI_Admin', 'build_preview' );
	open_method( $build );
	$settings = array( 'url' => 'https://example.org/apps/calendar/p/T1' ) + CEI_Settings::get();
	try {
		$p = $build->invoke( null, false, '2031-01-01', $settings );
	} catch ( CEI_Exception $e ) {
		return $e->getMessage();
	}
	ob_start();
	$render = new ReflectionMethod( 'CEI_Admin', 'render_table' );
	open_method( $render );
	$render->invoke( null, $p, $settings );
	return array( $p, ob_get_clean() );
}
function vevent( $uid, $more = "DTSTART:20310301T093000\r\nDTEND:20310301T110000\r\n" ) {
	return "BEGIN:VEVENT\r\nUID:$uid\r\nSUMMARY:T $uid\r\nDESCRIPTION:WEB\r\n{$more}END:VEVENT\r\n";
}
$GLOBALS['response'] = &$response;
list( $p, $html ) = preview( vevent( 'neu-1' ) );
check( 'manipulierte Altdaten stürzen nicht ab', true, false !== strpos( $html, 'Gift' ) );
$managed = run_one( row( array( 'uid' => 'kaputt' ) ), 'publish', CEI_Calendar_Source::source_id( 'https://example.org/apps/calendar/p/T1' ) );
$status  = function ( $p, $uid ) { foreach ( $p['rows'] as $r ) { if ( $r['uid'] === $uid ) { return $r['status']; } } return null; };
check( 'fehlt im Kalender', 'removed', $status( preview( '' )[0], 'kaputt' ) );
check( 'unlesbar ist nicht gelöscht', null, $status( preview( vevent( 'kaputt', "DTSTART:20319999T093000\r\n" ) )[0], 'kaputt' ) );
list( $p, $html ) = preview( vevent( 'kaputt', "DTSTART:20310105T093000\r\nRRULE:FREQ=WEEKLY\r\n" ) );
check( 'Serie wird bei der Veranstaltung gemeldet', array( 'series', true ), array( $status( $p, 'kaputt' ), false !== strpos( $html, 'cei-series' ) ) );
$many = '';
for ( $i = 0; $i < 2001; $i++ ) {
	$many .= vevent( "m$i" );
}
check( 'zu viele Termine werden abgelehnt', true, is_string( preview( $many ) ) );
$bad = '';
for ( $i = 0; $i < 300; $i++ ) {
	$bad .= vevent( "w$i", "DTSTART:99\r\n" );
}
check( 'viele Hinweise werden gekürzt', true, substr_count( preview( $bad )[1], 'notice-warning' ) <= 25 );

/* Bericht nach Fehlern und Abbruch */
function page() {
	ob_start();
	CEI_Admin::render_import();
	return ob_get_clean();
}
$save = new ReflectionMethod( 'CEI_Admin', 'save_results' );
open_method( $save );
$rs = CEI_Importer::run( array( row( array( 'uid' => 'rep-1', 'key' => 'rep-1' ) ), row( array( 'uid' => 'rep-2', 'key' => 'rep-2', 'title' => 'Mein "Titel" <b>', 'content' => 'Mein Text', 'location' => 'Expohalle Thun', 'end' => '2030-01-01 10:00' ) ) ), 'draft', md5( 'q' ) );
$save->invoke( null, $rs, 2, md5( 'q' ) );
$html = page();
check( 'Bericht zählt', true, false !== strpos( $html, '1 erledigt, 1 fehlgeschlagen' ) );
check( 'Fehlerzeile kommt mit Eingaben zurück', array( 2, true, true, true, true ), array( substr_count( $html, 'data-row=' ), false !== strpos( $html, 'value="Mein &quot;Titel&quot;"' ), false !== strpos( $html, '>Mein Text</textarea>' ), 1 === preg_match( '/value="Expohalle Thun"\s+selected/', $html ), false !== strpos( $html, 'name="source" value="' . md5( 'q' ) ) ) );
check( 'Bericht erscheint nur einmal', false, strpos( page(), 'fehlgeschlagen' ) );
$save->invoke( null, array_slice( $rs, 0, 1 ), 5, 'file' );
check( 'Abbruch wird gemeldet', true, false !== strpos( page(), 'Für 4 von 5 Zeilen' ) );
$save->invoke( null, array_slice( $rs, 0, 1 ), 5, 'file' );
$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
$html = page();
check( 'laufender Import gilt nicht als unterbrochen', array( false, true ), array( strpos( $html, 'unterbrochen' ), false !== strpos( $html, 'läuft noch' ) ) );
$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
check( 'Zwischenstand bleibt bis zum Ende erhalten', true, false !== strpos( page(), 'unterbrochen' ) );
$conflict = array( array( 'ok' => false, 'title' => 'K', 'message' => 'm', 'post_id' => 0, 'row' => $b['row'] ) );
$save->invoke( null, $conflict, 1, 'file' );
check( 'Konfliktzeile ist nicht vorausgewählt', 0, preg_match( '/class="cei-select"\s+checked/', explode( '<template', page() )[0] ) );
$bad_trash = run_one( row( array( 'action' => 'trash', 'uid' => 'gibtsnicht', 'origin' => 'elsewhere' ) ) );
$save->invoke( null, array( $bad_trash ), 1, 'file' );
check( 'Herkunft bleibt nach Fehler richtig', true, false !== strpos( page(), 'cei-row cei-elsewhere' ) );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array();
check( 'zu grosser Upload wird gemeldet', true, false !== strpos( page(), 'Die Datei ist zu gross' ) );
unset( $_SERVER['REQUEST_METHOD'] );

/* Einstellungen */
$s = CEI_Settings::get();
check( 'Startwerte', array( 'WEB', array( 'GD' => 'Gottesdienst' ), 9, 'ImPuls, Dorfstrasse, 3622 Homberg', array( 'Gottesdienst', 'Event' ) ), array( $s['keyword'], $s['replacements'], count( $s['locations'] ), $s['locations'][0], $s['categories'] ) );
$n = CEI_Settings::sanitize( array( 'url' => 'https://example.org/apps/calendar/p/T1', 'keyword' => ' WEB ', 'replacements' => "GD => Gottesdienst\nmüll\nAT=>Alphatreff", 'locations' => "A, B\n\n A, B \nC<b>", 'categories' => '' ) );
check( 'Einstellungen bereinigt', array( 'WEB', array( 'GD' => 'Gottesdienst', 'AT' => 'Alphatreff' ), array( 'A, B', 'C' ) ), array( $n['keyword'], $n['replacements'], $n['locations'] ) );
check( 'leere Kategorien behalten bisherigen Wert', array( 'Gottesdienst', 'Event' ), $n['categories'] );
check( 'unsicherer Link behält bisherigen', '', CEI_Settings::sanitize( array( 'url' => 'http://example.org' ) )['url'] );
check( 'nochmaliges Bereinigen ändert nichts', $n, CEI_Settings::sanitize( $n ) );

if ( false !== $old_settings ) {
	update_option( 'cei_settings', $old_settings );
}
cleanup();
echo "{$GLOBALS['cei_pass']} bestanden, {$GLOBALS['cei_fail']} fehlgeschlagen\n";
exit( $GLOBALS['cei_fail'] ? 1 : 0 );
