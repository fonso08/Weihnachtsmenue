# Weihnachtsmenue – Weihnachtsessen 2026

Mobilfreundliche, deutschsprachige Abstimmung für Vorspeise, Hauptgericht mit Beilagen und Nachtisch.

## Ablauf

| Phase | Zeitraum (Europe/Berlin / MEZ) |
| --- | --- |
| Vorschläge | bis Sonntag, 20.12.2026, 16:00 Uhr |
| Abstimmung | ab Sonntag, 20.12.2026, 16:00 Uhr bis Montag, 21.12.2026, 10:00 Uhr |
| Ergebnis | ab Montag, 21.12.2026, 10:00 Uhr |

* Ein gemeinsamer Zugang: Name und persönliche PIN (4–12 Ziffern) eingeben und **Mitmachen** wählen. Ein neuer Name wird automatisch registriert; bei einem bestehenden Namen wird die PIN geprüft. Für weitere Besuche genau denselben Namen und dieselbe PIN verwenden. Keine E-Mail und kein Einladungscode erforderlich.
* In der Vorschlagsphase beliebig mehrere Vorschläge pro Gang einreichen (maximal 300 insgesamt), Notizen ergänzen und eigene Vorschläge entfernen.
* Während der Abstimmungsphase je eine Stimme pro Gang und bis zu zwei Stimmen für verschiedene Beilagen vergeben (oder sich enthalten). Stimmen können bis zum Ende geändert werden; die letzte gespeicherte Wahl zählt. Zwischenstände sind nicht sichtbar.
* Ab Montag 10 Uhr: Stimmen je Vorschlag und prozentuale Verteilung, Gewinner je Gang und bis zu zwei Beilagen mit den meisten Stimmen; bei Gleichstand um einen noch offenen Platz wird dieser gekennzeichnet. Kein neuer Teilnehmer mehr möglich. Bestehende Teilnehmer können sich weiterhin anmelden.
* Serverzeit entscheidet, nicht die Uhr des Smartphones. Die Seite wechselt automatisch bei Fristablauf.
* Namen, PIN-Hashes und Stimmen werden ausschließlich auf dem Webserver gespeichert, nicht in GitHub.

## Installation auf STRATO (PHP)

Benötigt PHP 8.1 oder neuer (PHP 8.5 geeignet), HTTPS, Schreibrechte für das Datenverzeichnis. Keine MySQL-Datenbank oder Composer-Abhängigkeiten.

1. Repository als ZIP herunterladen oder klonen. Dateien einschließlich Unterordner `private-data` und dessen versteckter `.htaccess` entpacken.
2. Auf dem Webspace einen eigenen Ordner erstellen, z. B. `weihnachtsmenue`. `index.php`, `config.example.php`, `app.js`, `style.css` und den Ordner `private-data` per SFTP/FTP übertragen. Andere Anwendungen (z. B. Sternsinger) bleiben unverändert.
3. **Optional:** `config.example.php` als `config.php` kopieren. Keine persönlichen PINs in die Konfiguration schreiben. Die Datendatei kann in einem schreibbaren Verzeichnis außerhalb des Webroots abgelegt werden (Option `data_directory`); anderenfalls schützt die mitgelieferte `.htaccess` den Ordner, zusätzlich sind die Datendateien als PHP-Dateien mit sofortigem Abbruch gespeichert. Prüfen, dass ein HTTPS-Aufruf von `private-data/.htaccess` bzw. `private-data/state.php` keine Daten zurückliefert.
4. Über HTTPS die URL des Ordners öffnen, z. B. `https://<deine-domain>/weihnachtsmenue/`. Falls eine 503-Meldung erscheint, muss das Datenverzeichnis für PHP schreibbar sein. Kein `chmod 777` nötig.
5. Link privat an die Teilnehmer schicken.

Die Anwendung ist eine kleine Abstimmung für eine vertraute Gruppe. Jede Person, die die URL kennt, kann sich bis zum Ende der Wahl registrieren. Deshalb den Link nur in der vorgesehenen Gruppe teilen. Die Anwendung verhindert Mehrfachstimmen je angemeldetem Namen, kann aber nicht erkennen, wenn eine Person sich mit mehreren Namen anmeldet. Die Namen der Vorschlagenden werden in der Vorschlagsphase anderen angemeldeten Teilnehmern angezeigt; individuelle Stimmabgaben werden nicht veröffentlicht. PINs werden gehasht gespeichert, ein PIN-Reset ist nicht vorgesehen.

## Konfiguration und Sicherung

Standardfristen stehen in `config.example.php`. Wenn du bereits eine eigene `config.php` verwendest, stelle dort die neue Vorschlagsfrist auf `2026-12-20 16:00:00` – diese Datei überschreibt die Standardwerte. Zum Ändern der Fristen oder des Datenpfades ausschließlich die lokale `config.php` verwenden. Die Laufzeitdatei `private-data/state.php` (oder die Datei im konfigurierten Datenverzeichnis) sichern und bei Updates **nicht überschreiben oder löschen**. Aktive Stimmen und Vorschläge werden dort gemeinsam und mit Dateisperre gespeichert. Vorhandene Vorschläge, Namen und Stimmen sind mit der Beilagen-Erweiterung kompatibel; eine Migration oder Neuinstallation ist nicht nötig.

## Manuelle Funktionsprüfung

Nur für eine gesonderte Testinstallation (eigener Datenordner, nicht die produktive Abstimmung):
1. Fristen in `config.php` so setzen, dass die Vorschlagsphase geöffnet ist. Zwei verschiedene Namen mit je einer PIN über **Mitmachen** registrieren, Vorschläge hinzufügen; den identischen Vorschlag pro Gang erneut einzugeben muss scheitern. Einen bereits registrierten Namen mit falscher PIN verwenden – der Zugang muss verweigert werden. Mit korrekter PIN erneut teilnehmen – vorhandene Vorschläge müssen erhalten bleiben.
2. Mit Person A abmelden, Person B anmelden; sehen, dass alle Vorschläge vorhanden sind und fremde Vorschläge nicht entfernt werden können.
3. Vorschlagsfrist auf jetzt minus eine Minute, Abstimmungsfrist auf jetzt plus einige Minuten stellen. Nach Neuladen und Anmelden müssen Vorschlagsformulare fehlen und die Wahl geöffnet sein. Je Gang abstimmen, bis zu zwei Beilagen auswählen; bei drei angekreuzten Beilagen darf die Wahl nicht gespeichert werden. Erneut anmelden und Auswahl ändern.
4. Abstimmungsfrist in die Vergangenheit setzen (nach der Vorschlagsfrist). Prüfen, dass das Ergebnis nur die zuletzt gespeicherte Auswahl pro Person zählt, die zwei beliebtesten Beilagen angezeigt werden, ein Gleichstand um den letzten Platz klar markiert wird und bei Ergebnis keine weitere Stimme gespeichert werden kann.
5. Auf dem Smartphone Darstellung, Anmeldedialog und Eingabefelder prüfen.
