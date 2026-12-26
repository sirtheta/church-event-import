# Veranstaltungs-Import für WordPress

Lädt Termine aus einem Nextcloud-Kalender (oder einer ICS-Datei) und legt sie nach
einer Vorschau als Veranstaltungen des Themes **Adore Church** an. Ersetzt den Weg
über die Desktop-App, das ZIP und WP All Import.

Voraussetzungen: WordPress ab 6.0, PHP ab 7.4, Theme Adore Church mit aktivem Plugin `adorechurch-core`
(die dem Theme 3.9.6 beiliegende Version braucht selbst WordPress ab 6.5).

## Einrichten

1. Die Datei `church-event-import.zip` beim
   [neusten Release](https://github.com/sirtheta/church-event-import/releases/latest) herunterladen.
2. In WordPress unter *Plugins → Installieren → Plugin hochladen* die ZIP-Datei
   wählen, installieren und aktivieren.
3. In Nextcloud beim Kalender *Teilen* wählen und den öffentlichen Link kopieren.
4. In WordPress unter *Termin-Import → Einstellungen* den Link einfügen und speichern.
5. Unter *Einstellungen → Allgemein* prüfen, ob die Zeitzone stimmt (z. B. Zürich).

Wer den Nextcloud-Link kennt, kann den **ganzen** geteilten Kalender lesen, auch
Termine ohne Schlüsselwort. Für interne Termine besser einen eigenen Kalender führen.

Leitet der Kalender-Server auf eine andere Adresse weiter, lehnt das Plugin den Link ab. Dann die
Adresse eintragen, die nach dem Öffnen im Browser in der Adresszeile steht.

## Benutzen

1. *Termin-Import* öffnen, Startdatum wählen, *Termine laden*.
2. Termine auswählen und Titel, Text, Zeiten, Ort und Kategorie anpassen.
3. *Übernehmen und veröffentlichen* oder *Übernehmen, Neue als Entwurf*.

Geladen werden Termine, deren Beschreibung mit dem Schlüsselwort (`WEB`) beginnt.

| Status | Auswahl bewirkt |
|---|---|
| Neu | Veranstaltung anlegen |
| Geändert | Titel und Zeiten aktualisieren, alles andere bleibt. Eigene Anpassungen in WordPress bleiben vorgeschlagen, solange sich der Wert im Kalender nicht geändert hat |
| Unverändert | nichts zu tun |
| Vermutlich vorhanden | mit der früher importierten Veranstaltung verknüpfen oder neu anlegen |
| Nicht mehr im Kalender | in den Papierkorb legen |
| Nicht in diesem Kalender | über einen früheren Link oder eine Datei importiert: in den Papierkorb legen |
| Jetzt Serientermin | keine Auswahl möglich, Veranstaltung bitte von Hand prüfen |

«Alle auswählen» wählt nie Löschungen aus. Fehlgeschlagene Zeilen erscheinen nach dem Import mit
allen Eingaben wieder und lassen sich nochmals übernehmen. Wer eine Veranstaltung in WordPress von Hand
in den Papierkorb legt, sieht den Termin beim nächsten Laden wieder als «Neu», solange er im Kalender steht.

Serientermine werden nur gemeldet, nicht importiert. Ganztägige Termine laufen von 00:00 bis 23:59.

## Updates

WordPress sucht etwa alle 12 Stunden nach neuen
[Releases](https://github.com/sirtheta/church-event-import/releases/latest) und zeigt sie wie bei jedem anderen
Plugin an. Einmalig unter *Plugins* beim Veranstaltungs-Import «Automatische Aktualisierungen aktivieren» wählen,
dann installiert WordPress sie selbst. Sofort geht es unter *Dashboard → Aktualisierungen*.
Einstellungen und Veranstaltungen bleiben erhalten.

Dafür muss dieses Repository öffentlich bleiben und die Datei am Release `church-event-import.zip` heissen.

## Entwickeln

Aufbau und Entscheide stehen in [docs/design.md](docs/design.md). `tests/fixtures/GenerateXML.cs` stammt aus der
Desktop-App [EventXMLGenerator](https://github.com/sirtheta/EventXMLGenerator) und dient dem Feldvergleich im Test.

```
php tests/run.php    # Kalender-Logik, ohne WordPress
git archive --format=zip -o church-event-import.zip HEAD church-event-import    # ZIP aus dem letzten Commit
```

### Release

Nach jedem Push auf `main` pflegt [Release Please](https://github.com/googleapis/release-please) einen
Pull Request mit neuer Version und `CHANGELOG.md`. Wird er gemergt, entsteht das Release mit dem ZIP.
Die Version folgt aus den Commits: `fix:` erhöht 1.1.0 auf 1.1.1, `feat:` auf 1.2.0, `feat!:` auf 2.0.0.
Andere Commits wie `docs:` oder `chore:` lösen kein Release aus. Die Versionsnummer nie von Hand ändern.

### Test-WordPress

Test-WordPress mit Theme: `adorechurch.zip` nach `.local/themes/` und
`adorechurch-core.zip` (im Theme unter `framework/tgm/plugins/`) nach `.local/plugins/`
entpacken. Diese Dateien sind lizenzpflichtig und gehören nicht ins Repository.

```
docker compose up -d
docker compose run --rm cli core install --url=http://localhost:8089 --title=Test --admin_user=admin --admin_password=local-test --admin_email=admin@example.test --skip-email
docker compose run --rm cli theme activate AdoreChurch
docker compose run --rm cli plugin activate adorechurch-core church-event-import
docker compose run --rm cli eval-file /tests/integration.php
```
