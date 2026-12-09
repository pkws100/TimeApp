# Implementierungsbericht Lohnvorbereitung

## Ausgangsbasis und Änderungen

Der Servercheckout wurde vor der Umsetzung auf den GitHub-Stand `62f27f0`
mit der neuen Auftragsdatei vorgezogen. Der native Aufruf von
`bin/verify-update.php` als `www-data` war erfolgreich. Die letzten 200
protokollierten WorkTime-Läufe enthielten keine Workerfehler.
[Auftrag](CODEX_AUFTRAG_LOHNVORBEREITUNG_ZEITKONTO.md)

Der fehlerhafte GitHub-Lauf stoppte im Composer-Audit. `b106b72` aktualisiert
`spomky-labs/pki-framework` und `web-token/jwt-library` im Lockfile auf
PHP-8.2-kompatible Versionen. Composer-Audit und alle vier Jobs liefen
erfolgreich. GitHub `main` und der Arbeitsbranch basieren auf dieser Reparatur.
[GitHub CI 144](https://github.com/pkws100/TimeApp/actions/runs/48258394810)

| Commit | Änderung |
| --- | --- |
| `63538cc` | Rechenbasis, additive Migration und atomarer Lohnworkflow |
| `25b20f6` | Admin-Workflow, Klärungswege, Nachweise, Rechte und geschützte Exporte |
| `c6d1ff5` | Realbrowser-Workflow, zusätzliche Regressionen und Betriebsdokumentation |
| `5b536c3` | Berichtigung von Überträgen, geschützte CSV-Auswahl, CI-Fixtures und zusätzliche Abnahmetests |
| `482e042` | Prüfung offener Arbeitszeitnachweise im Vortrag und Abnahme von Festschreibung, CSV und Übertragsberichtigung |
| `bb3e27e` | Eigene Anfragekennung beim Fortsetzen eines gespeicherten Entwurfs |

Die Monatswerte bauen auf dem vorhandenen Zeitkonto, dem Tages-Soll und den
gespeicherten Abwesenheitsbelegen auf. Der Abrechnungsbereich führt durch
Klärung, Entscheidung, Korrektur und Bestätigung. Lohnnachweise verwenden
eigene Revisionen. Projekt- und WaWi-Ausgaben beziehen ihre Buchungswerte
aus der Zeitabrechnung.

## Migration und Betrieb

`20261209100000_create_payroll_revisions` legt die unveränderlichen Revisionen,
Quellbezüge und eindeutigen Auftrags-IDs an. Eine gespeicherte Vorbereitung
erzeugt keine Zeitkontoänderung. Erst die autorisierte Bestätigung fügt die
verknüpfte Journalzeile hinzu. Jede Gegenbuchung erfolgt über die dokumentierte
Berichtigung und ein offenes Wirksamkeitsdatum. Die formale Festschreibung
verwendet den bestätigten Snapshot und kann einen passenden unveränderlichen
Zeitabschluss referenzieren.

Rechte für Lohnvorgänge sind `payroll.view`, `payroll.prepare`,
`payroll.confirm` und `payroll.correct`. Für Sicht, Schreibvorgänge,
Festschreibung und Export kommen die einschlägigen Zeitkonto- und
Abrechnungsrechte hinzu. Ein allgemeines Wildcard-Recht ersetzt die
ausdrückliche Lohnfreigabe nicht. Nur die Systemadministratorrolle erhält
die Rechte automatisch. Systembackups mit Lohndaten brauchen zusätzlich
die Lohnlese-, Zeitkontoles- und Abrechnungsexportrechte.

Mit `PAYROLL_PREPARATION_ENABLED=false` bleibt die Bedienung deaktiviert.
Bereits bestätigte Nachweise bleiben geschützt abrufbar. Für das getrennt
freizugebende Upgrade wird zuerst der bestehende Sicherungsablauf
ausgeführt. Danach folgen Code und Phinx-Migration mit ausgeschaltetem
Featureflag, die Betriebsprüfung und erst nach Abnahme die Aktivierung.
Ein betrieblicher Rückbau schaltet zuerst das Feature ab und erhält die
unveränderlichen Revisionen, Journalbuchungen und Nachweise. Die Migration
ist vorwärtsgerichtet. Direkte Datenbankrückläufe und Änderungen am aktiven
Journal erfordern eine gesondert abgestimmte Wiederherstellung. [Betriebsanleitung](../DEPLOY.md)

## Prüfungen und fachliche Abnahme

Die Arbeit erfolgte in einem isolierten Git-Arbeitsbaum auf dem Server. Auf
dem produktiven Container wurden nur leichte Syntax- und Quelltextprüfungen
ausgeführt. Der Abgleich des produktiven Checkouts endete bei `62f27f0`.
Die Composer-Reparatur ist auf GitHub `main` und in der Entwicklungsbasis
enthalten. Die Lohnvorbereitung liegt zur Abnahme im Branch
`codex/payroll-preparation`.

Im Workflow-Review wurde die Berichtigung bestätigter Überträge ergänzt.
Der Code-Review führte zur erneuten Autorisierungsprüfung unter den
Schreibsperren, zur Prüfung veralteter Lohnpositions-CSV und zur Reduktion
von Lohnmetadaten in fremden Berechtigungskontexten. Offene Arbeitszeitnachweise
im Vortrag verhindern eine finanzielle Abgeltung bis zur Klärung. Beim
Browser-Review der gerenderten Monatsübersicht und Teilabzugsvorschau
stimmten die getrennten Beträge für Lohnposition, Zeitkonto und Monatsrest.
Der zweite Browserablauf deckte die Wiederverwendung einer Anfragekennung
beim Fortsetzen eines gespeicherten Entwurfs auf. Jede nächste Aktion
beginnt jetzt mit einer eigenen Kennung. [Realbrowser-Review mit Testdaten](https://github.com/pkws100/TimeApp/actions/runs/48265375208)

Für den Implementierungsstand `bb3e27e` waren alle vier GitHub-Jobs erfolgreich.
Der Lauf umfasste 985 PHPUnit-Tests mit 7.391 Assertions, 156 Chromium-Smokes,
67 WebKit-Smokes und 27 isolierte Chromium-Realtests. Die beiden neuen
Lohnabläufe prüften Teilabzug, Auszahlung, Festschreibung, PDF und CSV,
Wiederaufnahme eines Entwurfs, Buchungskorrektur, veraltete Vorschau,
vorzeichenfreie Korrekturen und die Berichtigung eines Übertrags. Die
Browserprüfung umfasste auch Tastaturbedienung sowie Ansichten mit 390 und
768 Pixeln und Hell-/Dunkelmodus. [Vollständiger GitHub-CI-Lauf](https://github.com/pkws100/TimeApp/actions/runs/48267338673)

Die gerenderte Dunkelansicht bei 390 Pixeln zeigte die Werte vollständig.
Längere Beschriftungen brachen um und die aufklappbaren Abschnitte blieben
sichtbar. [UI-Screenshots mit Testdaten](https://github.com/pkws100/TimeApp/actions/runs/48267338673/artifacts/16266553543)

Die fachliche Abnahme durch die zuständige Lohnstelle und eine getrennte
Entscheidung über die Produktivfreigabe bleiben erforderlich.

Die Abgeltung ist auf die offene Differenz des ausgewählten Mitarbeitermonats
begrenzt. Ein Vortrag ist sichtbar und kann finanzielle Entscheidungen
einschränken. Ungeklärte Pausen oder Außenzeiten im Vortrag werden bei
finanziellen Vorgängen geprüft. Historisch nicht eindeutig zuordenbare
Auszahlungen und unvollständige Altabschlüsse erfordern Klärung. Die
Vergütungsgrundlage und ein mögliches betriebliches Freizeitausgleichsverfahren
bleiben eigenständige fachliche Entscheidungen. [Anleitung für die Lohnstelle](LOHNVORBEREITUNG_BEDIENUNG.md)
