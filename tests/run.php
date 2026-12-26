<?php
/** Tests of the calendar logic without WordPress. Usage: php tests/run.php */
error_reporting(E_ALL);
set_error_handler(function ($no, $msg, $file, $line) {
    throw new ErrorException($msg, 0, $no, $file, $line);
});

define('ABSPATH', __DIR__);
foreach (['exception', 'ics-parser', 'event-filter', 'matcher', 'calendar-url'] as $name) {
    $file = __DIR__ . "/../church-event-import/includes/class-cei-$name.php";
    if (is_file($file)) {
        require_once $file;
    }
}

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void {
    global $passed, $failed;
    try {
        $fn();
        $passed++;
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL  $name\n      " . $e->getMessage() . "\n";
    }
}
function same($expected, $actual): void {
    if ($expected !== $actual) {
        throw new Exception('erwartet ' . var_export($expected, true) . ', erhalten ' . var_export($actual, true));
    }
}
function throws(callable $fn): void {
    try {
        $fn();
    } catch (CEI_Exception $e) {
        return;
    }
    throw new Exception('CEI_Exception erwartet');
}

/* ---------- Parser ---------- */
function ics(string ...$events): string {
    $body = '';
    foreach ($events as $e) {
        $body .= "BEGIN:VEVENT\r\n" . str_replace("\n", "\r\n", $e) . "\r\nEND:VEVENT\r\n";
    }
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n{$body}END:VCALENDAR\r\n";
}
function parse(string $ics): array {
    return (new CEI_Ics_Parser(new DateTimeZone('Europe/Zurich')))->parse($ics);
}
function one(string $event): array {
    return parse(ics($event))['events'][0];
}
const TIMES = "\nDTSTART:20270103T093000\nDTEND:20270103T110000";

test('liest Titel, UID und Beschreibung', function () {
    $e = one("UID:a1\nSUMMARY:GD Berg\nDESCRIPTION:WEB" . TIMES);
    same(['a1', 'GD Berg', 'WEB'], [$e['uid'], $e['title'], $e['description']]);
});
test('setzt gefaltete Zeilen zusammen', function () {
    same('Gottesdienst', one("UID:a\nSUMMARY:Gottes\n dienst" . TIMES)['title']);
});
test('loest Maskierungen auf', function () {
    same("A, B; C\\n\nD", one("UID:a\nSUMMARY:A\\, B\\; C\\\\n\\nD" . TIMES)['title']);
});
test('Zeit ohne Zone gilt als Website-Zeit', function () {
    $e = one("UID:a" . TIMES);
    same(['2027-01-03 09:30', '2027-01-03 11:00'], [$e['start'], $e['end']]);
});
test('rechnet UTC im Winter um', function () {
    same('2027-01-03 09:30', one("UID:a\nDTSTART:20270103T083000Z\nDTEND:20270103T100000Z")['start']);
});
test('rechnet UTC im Sommer um', function () {
    same('2027-07-04 09:30', one("UID:a\nDTSTART:20270704T073000Z\nDTEND:20270704T100000Z")['start']);
});
test('rechnet fremde Zeitzone um', function () {
    same('2027-01-03 10:30', one("UID:a\nDTSTART;TZID=\"Europe/London\":20270103T093000")['start']);
});
test('kennt Windows-Zeitzone von Outlook', function () {
    $r = parse(ics("UID:a\nDTSTART;TZID=W. Europe Standard Time:20270103T093000"));
    same(['2027-01-03 09:30', []], [$r['events'][0]['start'], $r['warnings']]);
});
test('unbekannte Zeitzone: Website-Zeit mit Hinweis', function () {
    $r = parse(ics("UID:a\nSUMMARY:X\nDTSTART;TZID=Mars/Base:20270103T093000"));
    same('2027-01-03 09:30', $r['events'][0]['start']);
    same(1, count($r['warnings']));
});
test('ganztaegig eintaegig', function () {
    $e = one("UID:a\nDTSTART;VALUE=DATE:20270103\nDTEND;VALUE=DATE:20270104");
    same(['2027-01-03 00:00', '2027-01-03 23:59'], [$e['start'], $e['end']]);
});
test('ganztaegig mehrtaegig endet am letzten Tag', function () {
    same('2027-01-05 23:59', one("UID:a\nDTSTART;VALUE=DATE:20270103\nDTEND;VALUE=DATE:20270106")['end']);
});
test('ganztaegig ohne Ende und mit Ende gleich Beginn', function () {
    same('2027-01-03 23:59', one("UID:a\nDTSTART;VALUE=DATE:20270103")['end']);
    same('2027-01-03 23:59', one("UID:a\nDTSTART;VALUE=DATE:20270103\nDTEND;VALUE=DATE:20270103")['end']);
});
test('Ende aus DURATION', function () {
    same('2027-01-03 11:00', one("UID:a\nDTSTART:20270103T093000\nDURATION:PT1H30M")['end']);
    same('2027-01-04 23:59', one("UID:a\nDTSTART;VALUE=DATE:20270103\nDURATION:P2D")['end']);
});
test('fehlendes Ende gleich Beginn', function () {
    same('2027-01-03 09:30', one("UID:a\nDTSTART:20270103T093000")['end']);
});
test('Erinnerung ueberschreibt Termin nicht', function () {
    $e = one("UID:a\nDESCRIPTION:WEB\nSUMMARY:X\nDTSTART:20270103T093000\nBEGIN:VALARM\nDESCRIPTION:Alarm\nSUMMARY:Y\nDURATION:PT5M\nEND:VALARM");
    same(['WEB', 'X', '2027-01-03 09:30'], [$e['description'], $e['title'], $e['end']]);
});
test('erkennt Serien und deren Ende', function () {
    $e = one("UID:a\nRRULE:FREQ=WEEKLY;UNTIL=20270301T000000Z" . TIMES);
    same([true, '2027-03-01'], [$e['recurring'], $e['series_until']]);
    same(true, one("UID:a\nRECURRENCE-ID:20270103T093000" . TIMES)['recurring']);
    same(false, one("UID:a" . TIMES)['recurring']);
});
test('erkennt abgesagte Termine', function () {
    same(true, one("UID:a\nSTATUS:CANCELLED" . TIMES)['cancelled']);
});
test('Termin ohne gueltigen Beginn wird mit Hinweis ausgelassen', function () {
    $r = parse(ics("UID:a\nSUMMARY:Kaputt\nDTSTART:20271399T093000", "UID:b" . TIMES));
    same([1, 1], [count($r['events']), count($r['warnings'])]);
});
test('fehlende UID ergibt stabile Ersatz-ID', function () {
    $a = one("SUMMARY:X" . TIMES)['uid'];
    same(true, $a !== '');
    same($a, one("SUMMARY:X" . TIMES)['uid']);
});
test('HTML und abgeschnittener Kalender werden abgelehnt', function () {
    throws(function () { parse('<html>Login</html>'); });
    throws(function () { parse("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:a\r\n"); });
});
test('leerer Kalender mit BOM ist gueltig', function () {
    same([], parse("\xEF\xBB\xBF" . ics())['events']);
});

test('liest Dateien in Windows-Kodierung', function () {
    same('Gebet für Zürich', one("UID:a\nSUMMARY:Gebet f\xFCr Z\xFCrich" . TIMES)['title']);
});

test('ein ungueltiges Byte verfaelscht andere Zeilen nicht', function () {
    $e = one("UID:a\nSUMMARY:Gebet für Zürich\nDESCRIPTION:WEB f\xFCr" . TIMES);
    same(['Gebet für Zürich', 'WEB für'], [$e['title'], $e['description']]);
});
test('Steuerzeichen bringen den Parser nicht zum Absturz', function () {
    same('2030-01-01 10:00', one("UID:a\nDTSTART;TZID=a\0b:20300101T100000")['start']);
    same(['ab', 'Titel'], [one("UID:a\0b\nSUMMARY:Ti\x07tel" . TIMES)['uid'], one("UID:a\nSUMMARY:Ti\x07tel" . TIMES)['title']]);
    same('2027-01-03 09:30', one("UID:a\nDTSTART:20270103T093000\nDURATION:P\0T1X")['end']);
});
test('CET, MET und EET kennen die Sommerzeit', function () {
    same('2027-07-04 09:30', one("UID:a\nDTSTART;TZID=CET:20270704T093000")['start']);
    same('2027-01-03 09:30', one("UID:a\nDTSTART;TZID=CET:20270103T093000")['start']);
    same('2027-07-04 09:30', one("UID:a\nDTSTART;TZID=MET:20270704T093000")['start']);
    same('2027-07-04 08:30', one("UID:a\nDTSTART;TZID=EET:20270704T093000")['start']);
});
test('DURATION ueber die Zeitumstellung', function () {
    same('2027-03-28 04:00', one("UID:a\nDTSTART:20270328T010000\nDURATION:PT2H")['end']);
    same('2027-03-28 20:00', one("UID:a\nDTSTART:20270327T200000\nDURATION:P1D")['end']);
    same('2027-01-17 09:30', one("UID:a\nDTSTART:20270103T093000\nDURATION:P2W")['end']);
});
test('unlesbarer Termin bleibt als vorhanden bekannt', function () {
    same(['a'], parse(ics("UID:a\nDTSTART:20271399T093000", "UID:b" . TIMES))['unreadable']);
});
test('viele Leerzeilen brauchen wenig Speicher', function () {
    $ics = "BEGIN:VCALENDAR\r\n" . str_repeat("\n", 4000000) . "END:VCALENDAR";
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
    $before = memory_get_usage();
    same([], parse($ics)['events']);
    same(true, memory_get_peak_usage() - $before < 40 * 1024 * 1024);
});
test('Ende von Serien mit COUNT und von einzelnen Ausnahmen', function () {
    $until = function (string $rule, string $start = '20270103T093000') {
        return one("UID:a\nRRULE:$rule\nDTSTART:$start")['series_until'];
    };
    same('2027-02-07', $until('FREQ=WEEKLY;COUNT=5'));
    same('2027-01-11', $until('FREQ=DAILY;INTERVAL=2;COUNT=5'));
    same('2027-05-03', $until('FREQ=MONTHLY;COUNT=5'));
    same('2031-01-03', $until('FREQ=YEARLY;COUNT=5'));
    // Not every month has a 31st: end unknown, so better report it.
    same(null, $until('FREQ=MONTHLY;COUNT=5', '20270131T093000'));
    same(null, $until('FREQ=YEARLY;COUNT=5', '20280229T093000'));
    same(null, $until('FREQ=DAILY;BYMONTH=1;COUNT=50'));
    same(null, $until('FREQ=WEEKLY;COUNT=99999999999999999999'));
    same(null, $until('FREQ=WEEKLY'));
    same('2027-01-03', one("UID:a\nRECURRENCE-ID:20270103T093000" . TIMES)['series_until']);
    same(null, one("UID:a\nRRULE:FREQ=WEEKLY;UNTIL=20270301\nRDATE:20290101T090000" . TIMES)['series_until']);
});

/* ---------- Filter ---------- */
function ev(array $o = []): array {
    return $o + ['uid' => 'u1', 'title' => 'GD Berg', 'description' => 'WEB', 'start' => '2027-01-03 09:30',
        'end' => '2027-01-03 11:00', 'recurring' => false, 'series_until' => null, 'cancelled' => false];
}
function filter(array $events, string $kw = 'WEB'): array {
    return CEI_Event_Filter::apply($events, $kw, '2027-01-01', ['GD' => 'Gottesdienst']);
}
test('nimmt nur Beschreibung mit Schluesselwort am Anfang', function () {
    $r = filter([ev(), ev(['uid' => 'u2', 'description' => 'web']), ev(['uid' => 'u3', 'description' => 'intern WEB'])]);
    same(['u1'], array_column($r['events'], 'uid'));
});
test('Startdatum schliesst den Tag selbst ein', function () {
    $r = filter([ev(['uid' => 'a', 'start' => '2027-01-01 00:00']), ev(['uid' => 'b', 'start' => '2026-12-31 23:59'])]);
    same(['a'], array_column($r['events'], 'uid'));
    same(['a', 'b'], $r['uids']);
});
test('ersetzt nur ganze Woerter und behaelt Originaltitel', function () {
    $e = filter([ev(['title' => 'GD GDX ÄGD GD-Berg'])])['events'][0];
    same('Gottesdienst GDX ÄGD Gottesdienst-Berg', $e['title']);
    same('GD GDX ÄGD GD-Berg', $e['raw_title']);
});
test('sortiert nach Beginn', function () {
    $r = filter([ev(['uid' => 'b', 'start' => '2027-02-01 09:00']), ev(['uid' => 'a'])]);
    same(['a', 'b'], array_column($r['events'], 'uid'));
});
test('Serien nur als Hinweis, abgelaufene gar nicht', function () {
    $r = filter([ev(['recurring' => true, 'start' => '2020-01-01 09:00']),
        ev(['uid' => 'alt', 'title' => 'Alt', 'recurring' => true, 'series_until' => '2025-01-01'])]);
    same([[], ['Gottesdienst Berg'], ['u1', 'alt']], [$r['events'], $r['series'], $r['uids']]);
});
test('abgesagte Termine fehlen ueberall', function () {
    $r = filter([ev(['cancelled' => true])]);
    same([[], []], [$r['events'], $r['uids']]);
});

test('fruehere Termine und Serien-UIDs werden getrennt geliefert', function () {
    $r = filter([ev(['uid' => 'alt', 'start' => '2026-12-31 09:00']), ev(['uid' => 's', 'recurring' => true])]);
    same([['alt'], ['s'], []], [array_column($r['earlier'], 'uid'), $r['series_uids'], $r['events']]);
});

/* ---------- Matching ---------- */
function known(array $o = []): array {
    return $o + ['post_id' => 7, 'uid' => 'u1', 'source' => 'S', 'title' => 'Gottesdienst Berg', 'start' => '2027-01-03 09:30', 'end' => '2027-01-03 11:00',
        'cal_title' => 'GD Berg', 'cal_start' => '2027-01-03 09:30', 'cal_end' => '2027-01-03 11:00'];
}
function match_rows(array $events, array $existing, ?string $source = 'S'): array {
    $f = filter($events);
    return CEI_Matcher::match($f, $existing, '2027-01-01', $source);
}
function statuses(array $rows): array {
    return array_column($rows, 'status');
}
test('unbekannter Termin ist neu', function () {
    same(['new'], statuses(match_rows([ev()], [])));
});
test('gleiche Kalenderwerte sind unveraendert, auch nach Bearbeitung in WordPress', function () {
    same(['unchanged'], statuses(match_rows([ev()], [known(['title' => 'Anders', 'start' => '2027-01-03 10:00'])])));
});
test('geaenderte Zeit und geaenderter Titel werden erkannt', function () {
    $r = match_rows([ev(['end' => '2027-01-03 12:00'])], [known()]);
    same(['changed', 7, '2027-01-03 11:00'], [$r[0]['status'], $r[0]['post_id'], $r[0]['current']['end']]);
    same(['changed'], statuses(match_rows([ev(['title' => 'Neu'])], [known()])));
});
test('gleicher Titel und Beginn ohne UID ist vermutlich vorhanden', function () {
    $r = match_rows([ev()], [known(['uid' => '', 'title' => ' gottesdienst  berg'])]);
    same(['suspected', 7], [$r[0]['status'], $r[0]['post_id']]);
});
test('eine alte Veranstaltung wird nur einem Termin zugeordnet', function () {
    same(['suspected', 'new'], statuses(match_rows([ev(), ev(['uid' => 'u2'])], [known(['uid' => ''])])));
});
test('fehlender Termin ist nicht mehr im Kalender', function () {
    same(['removed'], statuses(match_rows([], [known()])));
});
test('verschoben vor das Startdatum gilt als geaendert', function () {
    $r = match_rows([ev(['start' => '2026-12-01 09:30'])], [known()]);
    same([['changed'], '2026-12-01 09:30'], [statuses($r), $r[0]['start']]);
});
test('frueherer Termin, der auch auf der Website frueher war, fehlt in der Liste', function () {
    same([], match_rows([ev(['start' => '2026-12-01 09:30'])], [known(['cal_start' => '2026-12-02 09:30'])]));
    same([], match_rows([ev(['start' => '2026-12-01 09:30'])], []));
});
test('Einzeltermin wurde zur Serie', function () {
    $r = match_rows([ev(['recurring' => true])], [known()]);
    same([['series'], 7], [statuses($r), $r[0]['post_id']]);
    same([], match_rows([ev(['recurring' => true])], [known(['cal_start' => '2026-01-03 09:30'])]));
});
test('aus anderer Quelle importiert und nicht im Kalender', function () {
    same(['elsewhere'], statuses(match_rows([], [known(['source' => 'alter Link'])])));
    same(['elsewhere'], statuses(match_rows([], [known(['source' => 'file'])])));
    same(['unchanged'], statuses(match_rows([ev()], [known(['source' => 'alter Link'])])));
});
test('Bearbeitungen in WordPress bleiben, wenn der Kalenderwert gleich blieb', function () {
    $wp = known(['title' => 'Mit Taufe', 'start' => '2027-01-03 09:00', 'end' => '2027-01-03 10:45']);
    $r = match_rows([ev(['end' => '2027-01-03 12:00'])], [$wp])[0];
    same(['Mit Taufe', '2027-01-03 09:00', '2027-01-03 12:00'], [$r['title'], $r['start'], $r['end']]);
    same(['GD Berg', '2027-01-03 09:30', '2027-01-03 12:00'], [$r['raw_title'], $r['raw_start'], $r['raw_end']]);
    same(['title' => 'Mit Taufe', 'start' => '2027-01-03 09:00', 'end' => '2027-01-03 10:45'], $r['current']);
    same('Gottesdienst Tal', match_rows([ev(['title' => 'GD Tal'])], [$wp])[0]['title']);
});
test('fehlende Werte in WordPress werden aus dem Kalender ergaenzt', function () {
    $r = match_rows([ev(['end' => '2027-01-03 12:00'])], [known(['title' => '', 'start' => ''])])[0];
    same(['Gottesdienst Berg', '2027-01-03 09:30'], [$r['title'], $r['start']]);
});
test('vermutlich vorhandene zeigt die Werte aus WordPress', function () {
    $r = match_rows([ev(['end' => '2027-01-03 12:00'])], [known(['uid' => ''])])[0];
    same(['suspected', '2027-01-03 12:00', '2027-01-03 11:00'], [$r['status'], $r['end'], $r['current']['end']]);
});
test('Vergangenes und Datei-Upload melden nichts als geloescht', function () {
    same([], match_rows([], [known(['cal_start' => '2026-01-03 09:30'])]));
    same([], match_rows([], [known()], null));
    same([], match_rows([], [known(['uid' => ''])]));
});

/* ---------- Link ---------- */
const EXPORT = 'https://cloud.example.org/remote.php/dav/public-calendars/AbC123?export';
test('wandelt Nextcloud-Links um', function () {
    foreach (['https://cloud.example.org/index.php/apps/calendar/p/AbC123', 'https://cloud.example.org/apps/calendar/p/AbC123/',
        'https://cloud.example.org/apps/calendar/p/AbC123/dayGridMonth/now', 'https://cloud.example.org/apps/calendar/embed/AbC123',
        'webcal://cloud.example.org/remote.php/dav/public-calendars/AbC123/?export', EXPORT, ' ' . EXPORT . ' ',
        'https://cloud.example.org/remote.php/dav/public-calendars/AbC123'] as $url) {
        same(EXPORT, CEI_Calendar_Url::to_export_url($url));
    }
});
test('behaelt Port und Unterverzeichnis', function () {
    same('https://example.org:8443/cloud/remote.php/dav/public-calendars/T1?export',
        CEI_Calendar_Url::to_export_url('https://example.org:8443/cloud/index.php/apps/calendar/p/T1'));
});
test('laesst andere ICS-Adressen unveraendert', function () {
    same('https://example.org/kalender.ics?key=1', CEI_Calendar_Url::to_export_url('https://example.org/kalender.ics?key=1'));
});
test('lehnt unsichere und ungueltige Adressen ab', function () {
    foreach (['http://example.org/a.ics', 'example.org', '', 'file:///etc/passwd', 'https://user:pw@example.org/a.ics'] as $url) {
        throws(function () use ($url) { CEI_Calendar_Url::to_export_url($url); });
    }
});

echo "$passed bestanden, $failed fehlgeschlagen\n";
exit($failed ? 1 : 0);
