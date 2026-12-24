<?php
/** Tests der Kalender-Logik ohne WordPress. Aufruf: php tests/run.php */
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

/* ---------- Abgleich ---------- */
function known(array $o = []): array {
    return $o + ['post_id' => 7, 'uid' => 'u1', 'source' => 'S', 'title' => 'Gottesdienst Berg', 'start' => '2027-01-03 09:30',
        'cal_title' => 'GD Berg', 'cal_start' => '2027-01-03 09:30', 'cal_end' => '2027-01-03 11:00'];
}
function match_rows(array $events, array $existing, ?string $source = 'S'): array {
    $f = filter($events);
    return CEI_Matcher::match($f['events'], $existing, $f['uids'], '2027-01-01', $source);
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
    same(['changed', 7, '2027-01-03 11:00'], [$r[0]['status'], $r[0]['post_id'], $r[0]['old']['end']]);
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
test('verschoben vor das Startdatum gilt nicht als geloescht', function () {
    same([], match_rows([ev(['start' => '2026-12-01 09:30'])], [known()]));
});
test('Vergangenes, Datei-Import und anderer Kalender melden nichts als geloescht', function () {
    same([], match_rows([], [known(['cal_start' => '2026-01-03 09:30'])]));
    same([], match_rows([], [known()], null));
    same([], match_rows([], [known(['source' => 'file'])]));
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
