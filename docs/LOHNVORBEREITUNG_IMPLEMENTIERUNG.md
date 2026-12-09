# Implementierungsbericht Lohnvorbereitung

## Ausgangsbasis und Änderungen

Der Auftrag liegt in [CODEX_AUFTRAG_LOHNVORBEREITUNG_ZEITKONTO.md](CODEX_AUFTRAG_LOHNVORBEREITUNG_ZEITKONTO.md).
Server und GitHub wurden vor der Umsetzung abgeglichen. Der erste fehlerhafte
GitHub-Lauf stoppte im Composer-Audit. Commit `b106b72` aktualisiert die beiden
betroffenen transitiven Abhängigkeiten auf PHP-8.2-kompatible Patch-Versionen.
Das Composer-Audit und alle vier Jobs der Ausgangsbasis waren erfolgreich.
[GitHub CI 144](https://github.com/pkws100/TimeApp/actions/runs/48258394810)

Die Rechenbasis, das additive Modell und der atomare Lohnworkflow wurden in
`63538cc` eingeführt. Die Monatswerte bauen auf dem vorhandenen Zeitkonto,
dem Tages-Soll und den gespeicherten Abwesenheitsbelegen auf. Die Oberfläche
bindet Klärungswege, Monatskontext, signfreie Korrektur und Bestätigung in den
Abrechnungsbereich ein. Die Lohnnachweise verwenden eigene Revisionen und
berühren bestehende Zeitabschlüsse und Projekt-/WaWi-Ausgaben nicht.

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
Bereits bestätigte Nachweise bleiben geschützt abrufbar. Ein betrieblicher
Rückbau schaltet zuerst das Feature ab. Die unveränderlichen Revisionen,
Journalbuchungen und Nachweise bleiben erhalten. Die Migration ist
vorwärtsgerichtet. Direkte Datenbankrückläufe und Änderungen am aktiven
Journal erfordern eine gesondert abgestimmte Wiederherstellung.

## Prüfungen und fachliche Abnahme

Die Arbeit erfolgte in einem isolierten Git-Arbeitsbaum auf dem Server. Auf
dem produktiven Container wurden nur leichte Syntax- und Quelltextprüfungen
ausgeführt. PHPUnit, MariaDB-Scratch-Tests und Browser-Realtests laufen im
GitHub-Workflow. Die fachliche Abnahme durch die zuständige Lohnstelle und
eine getrennte Entscheidung über die Produktivfreigabe bleiben erforderlich.

Die Abgeltung ist auf die offene Differenz des ausgewählten Mitarbeitermonats
begrenzt. Ein Vortrag ist sichtbar und kann finanzielle Entscheidungen
einschränken. Historisch nicht eindeutig zuordenbare Auszahlungen und
unvollständige Altabschlüsse erfordern Klärung. Die Vergütungsgrundlage und
ein mögliches betriebliches Freizeitausgleichsverfahren bleiben eigenständige
fachliche Entscheidungen. [Anleitung für die Lohnstelle](LOHNVORBEREITUNG_BEDIENUNG.md)
