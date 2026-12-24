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
add_action( 'wp_insert_post', function ( $id ) { add_post_meta( $id, '_cei_test', 1, true ); } );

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
check( 'nicht doppelt verknüpfen', false, run_one( row( array( 'action' => 'link', 'uid' => 'it-3', 'post_id' => $legacy ) ) )['ok'] );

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
$render->setAccessible( true );
$raw = 'A &amp; "B" <i> \'C\'';
ob_start();
$render->invoke( null, array( 'status' => 'new', 'uid' => 'x', 'title' => $raw, 'raw_title' => $raw, 'start' => '2031-01-05 09:30', 'end' => '2031-01-05 11:00', 'post_id' => 0, 'old' => null ), CEI_Settings::get() );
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
