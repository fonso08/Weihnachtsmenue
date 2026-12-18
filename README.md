# Weihnachtsmenue – Weihnachtsessen 2026

Mobilfreundliche, deutschsprachige Abstimmung für Vorspeise, Hauptgericht und Nachtisch.

## Ablauf

| Phase | Zeitraum (Europe/Berlin / MEZ) |
| --- | --- |
| Vorschläge | bis Samstag, 19.12.2026, 15:00 Uhr |
| Abstimmung | ab Samstag, 19.12.2026, 15:00 Uhr bis Montag, 21.12.2026, 10:00 Uhr |
| Ergebnis | ab Montag, 21.12.2026, 10:00 Uhr |

* Beim ersten Besuch registriert sich jede Person mit eindeutigem Namen und einer selbst gewählten persönlichen PIN (4–12 Ziffern). Danach **Anmelden** auswählen. Keine E-Mail erforderlich.
* In der Vorschlagsphase beliebig mehrere Vorschläge pro Gang einreichen (maximal 300 insgesamt), Notizen ergänzen und eigene Vorschläge entfernen.
* Während der Abstimmungsphase je eine Stimme für jeden Gang vergeben oder sich enthalten. Stimmen können bis zum Ende geändert werden; die letzte gespeicherte Wahl zählt. Zwischenstände sind nicht sichtbar.
* Ab Montag 10 Uhr: Stimmen je Vorschlag und prozentuale Verteilung, Gewinner bzw. Gleichstand. Kein neuer Teilnehmer mehr möglich. Bestehende Teilnehmer können sich weiterhin anmelden.
* Serverzeit entscheidet, nicht die Uhr des Smartphones. Die Seite wechselt automatisch bei Fristablauf.
* Namen, PIN-Hashes und Stimmen werden ausschließlich auf dem Webserver gespeichert, nicht in GitHub.

## Installation auf STRATO (PHP)

Benötigt PHP 8.1 oder neuer (PHP 8.5 geeignet), HTTPS, Schreibrechte für das Datenverzeichnis. Keine MySQL-Datenbank oder Composer-Abhängigkeiten.

1. Repository als ZIP herunterladen oder klonen. Dateien einschließlich Unterordner `private-data` und dessen versteckter `.htaccess` entpacken.
2. Auf dem Webspace einen eigenen Ordner erstellen, z. B. `weihnachtsmenue`. `index.php`, `config.example.php`, `app.js`, `style.css` und den Ordner `private-data` per SFTP/FTP übertragen. Andere Anwendungen (z. B. Sternsinger) bleiben unverändert.
3. **Empfohlen:** `config.example.php` als `config.php` kopieren. Dort einen gemeinsamen, nur den Gästen bekannten Einladungscode setzen. Keine persönlichen PINs in die Konfiguration schreiben. Die Datendatei kann in einem schreibbaren Verzeichnis außerhalb des Webroots abgelegt werden (Option `data_directory`); anderenfalls schützt die mitgelieferte `.htaccess` den Ordner, zusätzlich sind die Datendateien als PHP-Dateien mit sofortigem Abbruch gespeichert. Prüfen, dass ein HTTPS-Aufruf von `private-data/.htaccess` bzw. `private-data/state.php` keine Daten zurückliefert.
4. Über HTTPS die URL des Ordners öffnen, z. B. `https://<deine-domain>/weihnachtsmenue/`. Falls eine 503-Meldung erscheint, muss das Datenverzeichnis für PHP schreibbar sein. Kein `chmod 777` nötig.
5. Link (und ggf. Einladungscode) privat an die Teilnehmer schicken.

Die Anwendung ist eine kleine Abstimmung für eine vertraute Gruppe. Ohne Einladungscode kann sich jede Person, die die URL kennt, bis zum Ende der Wahl registrieren. Die Anwendung verhindert Mehrfachstimmen je angemeldetem Namen, kann aber nicht erkennen, wenn eine Person sich mit mehreren Namen anmeldet. Die Namen der Vorschlagenden werden in der Vorschlagsphase anderen angemeldeten Teilnehmern angezeigt; individuelle Stimmabgaben werden nicht veröffentlicht. PINs werden gehasht gespeichert, ein PIN-Reset ist nicht vorgesehen.

## Konfiguration und Sicherung

Standardfristen stehen in `config.example.php`. Zum Ändern der Fristen, des Einladungscodes oder des Datenpfades ausschließlich die lokale `config.php` verwenden. Die Laufzeitdatei `private-data/state.php` (oder die Datei im konfigurierten Datenverzeichnis) sichern und bei Updates **nicht überschreiben oder löschen**. Aktive Stimmen und Vorschläge werden dort gemeinsam und mit Dateisperre gespeichert.

## Manuelle Funktionsprüfung

Nur für eine gesonderte Testinstallation (eigener Datenordner, nicht die produktive Abstimmung):
1. Fristen in `config.php` so setzen, dass die Vorschlagsphase geöffnet ist. Zwei verschiedene Namen registrieren, Vorschläge hinzufügen; den identischen Vorschlag pro Gang erneut einzugeben muss scheitern.
2. Mit Person A abmelden, Person B anmelden; sehen, dass alle Vorschläge vorhanden sind und fremde Vorschläge nicht entfernt werden können.
3. Vorschlagsfrist auf jetzt minus eine Minute, Abstimmungsfrist auf jetzt plus einige Minuten stellen. Nach Neuladen und Anmelden müssen Vorschlagsformulare fehlen und die Wahl geöffnet sein. Je Gang abstimmen; erneut anmelden und Auswahl ändern.
4. Abstimmungsfrist in die Vergangenheit setzen (nach der Vorschlagsfrist). Prüfen, dass das Ergebnis nur die zuletzt gespeicherte Auswahl pro Person zählt, Gleichstände klar markiert werden und bei Ergebnis keine weitere Stimme gespeichert werden kann.
5. Auf dem Smartphone Darstellung, Anmeldedialog und Eingabefelder prüfen.
