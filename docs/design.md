# WordPress-Plugin «Veranstaltungs-Import» – Spezifikation

Datum: 2026-12-24

## Ziel

Das Plugin ersetzt den Ablauf «Desktop-App → ZIP → WP All Import». Termine aus
einem Nextcloud-Kalender werden direkt im WordPress-Admin geladen, geprüft und
als Veranstaltungen des Themes Adore Church (imithemes) angelegt.

**Erfolg heisst:** Ein importierter Termin erscheint auf der Website gleich wie
ein bisher über WP All Import angelegter, und erneutes Laden erzeugt keine Dubletten.

**Nicht enthalten:** automatischer Abgleich ohne Klick, Auflösen von
Serienterminen, Schreiben nach Nextcloud, Änderungen an der Desktop-App.

## Rahmenbedingungen

- Eigenständiges Plugin in `church-event-import/`, ohne externe Bibliotheken.
- Annahme: WordPress ab 6.0, PHP ab 7.4. Die Website läuft mit PHP 8.5.
- Oberfläche auf Deutsch.
- Zieltyp `event`, Taxonomie `event-category`. Fehlt eines davon, zeigt das
  Plugin eine Fehlermeldung und sperrt den Import.

## Bausteine

| Baustein | Aufgabe | Abhängig von |
|---|---|---|
| ICS-Parser | ICS-Text → Liste von Terminen (UID, Titel, Beschreibung, Beginn, Ende, Serie, abgesagt) | nur PHP |
| Terminfilter | Schlüsselwort, Startdatum, Ersetzungen, Sortierung | nur PHP |
| Abgleich | Kalendertermine + vorhandene Veranstaltungen → Status je Termin | nur PHP |
| Kalenderquelle | Link umwandeln und abrufen, Upload lesen | WordPress HTTP |
| Veranstaltungsspeicher | Veranstaltungen suchen, anlegen, aktualisieren, verknüpfen, in den Papierkorb legen | WordPress |
| Einstellungen | Werte lesen, prüfen, speichern | WordPress |
| Admin-Seiten | Import- und Einstellungsseite | alle oben |

## Einstellungen (nur Administratoren, `manage_options`)

| Einstellung | Startwert |
|---|---|
| Kalender-Link | leer |
| Schlüsselwort | `WEB` |
| Ersetzungen (ganze Wörter) | `GD` → `Gottesdienst` |
| Orte (erster = Standard) | die 9 Orte aus `App.config`, gleiche Reihenfolge |
| Kategorien (erste = Standard) | `Gottesdienst`, `Event` |

Akzeptiert werden ein Nextcloud-Teilen-Link (`…/apps/calendar/p/<TOKEN>`, auch
mit `index.php`, Unterverzeichnis oder angehängter Ansicht) und eine direkte
ICS-Adresse. Teilen-Links werden zu
`…/remote.php/dav/public-calendars/<TOKEN>?export` umgewandelt. Nur `https`.
Die Seite weist darauf hin, dass der Link den ganzen geteilten Kalender lesbar macht.

## Importseite (Recht `edit_others_posts`, ab Redakteur)

1. Startdatum wählen (Vorgabe heute), «Termine laden» oder ICS-Datei hochladen.
2. Tabelle mit Auswahl, Status, Titel, Text, Beginn, Ende, Ort, Kategorie.
   «Zeile hinzufügen» legt einen Termin von Hand an (heute, 09:30–12:00).
3. «Veröffentlichen» oder «Als Entwurf speichern» für die gewählten Zeilen.
4. Ergebnis je Zeile: angelegt, aktualisiert, verknüpft, in den Papierkorb
   gelegt oder Fehler mit Grund. Angelegte Einträge sind verlinkt.

Laden ändert nie Daten. Die Tabelle wird als ein JSON-Feld gesendet, damit
grosse Listen nicht an `max_input_vars` scheitern; die Seite benötigt JavaScript.

## Einlesen

- Übernommen werden Termine, deren Beschreibung mit dem Schlüsselwort beginnt
  (Gross-/Kleinschreibung zählt, wie heute) und die am oder nach dem Startdatum beginnen.
- Aus dem Kalender kommen nur Titel, Beginn und Ende. Text ist leer, Ort und
  Kategorie erhalten den Standardwert.
- Zeiten mit `TZID` oder UTC werden in die Zeitzone der Website umgerechnet.
  Zeiten ohne Zone gelten als Website-Zeit. Unbekannte Zone: Hinweis, Behandlung als Website-Zeit.
- Ganztägig: 00:00 bis 23:59 des letzten Tages. Fehlendes Ende: aus `DURATION`,
  sonst gleich Beginn.
- Serientermine (`RRULE`, `RDATE`, `RECURRENCE-ID`) werden nicht importiert,
  sondern mit Titel in einem Hinweis aufgeführt.
- Abgesagte Termine (`STATUS:CANCELLED`) gelten als nicht mehr im Kalender.

## Abgleich

Jede importierte Veranstaltung speichert die UID, die Quelle (Link, Datei) sowie Titel, Beginn und
Ende so, wie sie zuletzt aus dem Kalender kamen. Verglichen wird mit diesen
Werten, nicht mit späteren Bearbeitungen in WordPress.

| Status | Bedingung | Vorauswahl | Aktion |
|---|---|---|---|
| Neu | UID unbekannt, kein Treffer nach Titel und Beginn | ja | anlegen |
| Geändert | UID bekannt, Kalenderwerte weichen ab | nein | Titel und Zeiten aktualisieren; Text, Ort, Kategorie, Status bleiben |
| Unverändert | UID bekannt, Werte gleich | nicht wählbar | keine |
| Vermutlich vorhanden | UID unbekannt, Veranstaltung ohne UID mit gleichem Titel und Beginn | nein | verknüpfen (nur UID und Kalenderwerte speichern) oder als neu anlegen |
| Nicht mehr im Kalender | über diesen Link importierte Veranstaltung ab Startdatum, UID fehlt | nein | in den Papierkorb |
| Nicht in diesem Kalender | über einen anderen Link oder eine Datei importiert, UID fehlt | nein | in den Papierkorb |
| Jetzt Serientermin | UID bekannt, Termin ist im Kalender jetzt eine Serie | nicht wählbar | keine, Hinweis |

- «Nicht mehr im Kalender» wird nur beim Laden per Link ermittelt und gegen alle
  Schlüsselwort-Termine geprüft, auch gegen frühere und Serien. So gilt ein
  verschobener Termin nicht als gelöscht. Ein Termin mit unlesbarem Beginn gilt als vorhanden.
- Ein vor das Startdatum verschobener Termin erscheint als «Geändert», solange die
  Veranstaltung ab dem Startdatum importiert war.
- Bei «Geändert» behalten Titel, Beginn und Ende je den Wert aus WordPress, wenn der
  Kalenderwert gleich blieb. Weicht der Vorschlag ab, zeigt die Tabelle den Wert aus WordPress.
- Beim Verknüpfen wird das Ende der Veranstaltung als bekannter Wert gespeichert. Weicht
  es vom Kalender ab, erscheint der Termin danach als «Geändert».
- Einträge im Papierkorb zählen nicht als vorhanden.
- Doppeltes Absenden erzeugt keine Dublette: Eine Datenbank-Sperre lässt nur einen Import
  gleichzeitig zu, UID und Zeilenschlüssel (`_cei_key`) werden vor dem Anlegen gesucht.
  Eine schon ausgeführte Zeile gilt als erledigt, ausser ihre Angaben
  wurden geändert: Dann erscheint ein Hinweis mit Link auf die bestehende Veranstaltung.

## Gespeicherte Felder

Titel, Inhalt, Kategorie (wird bei Bedarf angelegt) und dieselben 26 Meta-Felder
wie in `GenerateXML.cs` und `Template.json`. Variabel sind:

- `imic_event_start_dt`, `imic_event_end_dt`: `JJJJ-MM-TT HH:MM`
- `imic_event_frequency_end`: Datum des Endes, `JJJJ-MM-TT`
- `imic_event_address2`: Ort

Alle anderen behalten die festen Werte aus `GenerateXML.cs`.

### Am Theme geprüft (AdoreChurch 3.9.6 mit `adorechurch-core`)

- Typ `event` und Taxonomie `event-category` registriert das Plugin
  `adorechurch-core`, nicht das Theme. Beide müssen aktiv sein.
- Das Datumsfeld verwendet `JJJJ-MM-TT HH:MM` in Website-Zeit.
- Die Liste kommender Veranstaltungen filtert nach `imic_event_frequency_end`
  und `imic_featured_event`. Beide Felder sind für jede Veranstaltung zwingend.
- Die Speicherfunktionen von `adorechurch-core` reagieren nur auf eigene
  Formular-Nonces und überschreiben die Werte des Imports nicht.
- Beim Öffnen einer Veranstaltung zum Bearbeiten berechnet das Theme
  `imic_event_frequency_end` neu. Der Abgleich nutzt dieses Feld deshalb nicht.

## Fehler und Sicherheit

- Nicht erreichbar, HTTP-Fehler, über 5 MB oder kein gültiger Kalender: Meldung, keine Änderung.
- Pflicht: Titel, gültiger Beginn, gültiges Ende, Ende nicht vor Beginn. Eine
  fehlerhafte Zeile wird gemeldet, die übrigen werden verarbeitet.
- Jede Aktion prüft Nonce und Berechtigung; Eingaben werden bereinigt, Ausgaben maskiert.
  Aktualisieren und Löschen sind nur bei vom Plugin verwalteten Einträgen des Typs `event` möglich.
- Abruf über `wp_safe_remote_get` mit Zeitlimit, ohne Weiterleitungen. Die Grenze von 5 MB gilt für den entpackten Inhalt.
- Höchstens 2000 passende Termine je Vorschau. Steuerzeichen werden entfernt.
- Veröffentlichen verlangt das Recht `publish_posts` des Typs `event`, sonst entsteht ein Entwurf.
- Unerwartete Fehler stoppen die übrigen Zeilen nicht. Fehlgeschlagene Zeilen erscheinen mit den
  Eingaben wieder, ein abgebrochener Import wird gemeldet.
- Deinstallation löscht nur die Einstellungen. Veranstaltungen bleiben.

## Tests

- **Automatisiert, ohne WordPress:** Parser (Zeilenumbrüche, Maskierung,
  Zeitzonen, Sommerzeit, ganztägig, Serien), Filter, Abgleich, Link-Umwandlung.
- **Lokales WordPress in Docker mit dem Theme Adore Church** und seinen
  mitgelieferten Plugins: kompletter Ablauf für jeden Status, Rechte und Fehlerfälle.
  Geprüft wird auch die Anzeige in Liste und Einzelansicht des Themes sowie der
  Feldvergleich mit einer im Theme von Hand angelegten Veranstaltung.
- Theme-Dateien sind lizenzpflichtig. Das ZIP und der entpackte Inhalt in
  `.local/` sind von Git ausgeschlossen und gelangen weder ins Repository noch ins Plugin-ZIP.
- **Auf der Website:** erster Import als einzelner Entwurf.

## Lieferung

Installierbares `church-event-import.zip` und kurze deutsche Anleitung in `README.md`.
