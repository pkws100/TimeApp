# Automatischer Pausenabzug nach Modell

## Aktivierung

Im Admin unter **Kernarbeitszeit > Pausenmodelle** eine neue Regelversion mit
Erfassungsmodus **Automatischer Abzug nach Pausenmodell** anlegen. Die bisherigen
Modi **Start und Ende stempeln** und **Bestaetigte manuelle Erfassung** bleiben
unveraendert. Eine neue Mitarbeiterzuordnung gilt fruehestens ab morgen; sie
ersetzt keine vorhandenen Buchungssnapshots und aendert keine Altbuchungen.
Die benoetigte Migration ist `20261203123000`.

## Berechnung

- Ein Modellabzug entsteht nach abgeschlossenen Kommen-/Gehen-Buchungen einmal
  je Mitarbeiter und Arbeitsdatum, nicht je Projekt oder Buchung.
- Die Schwellen verwenden die gesamte abgeschlossene Bruttozeit: mehr als sechs
  bzw. neun Stunden. Konfigurierte Mindest- und Zusatzminuten werden verwendet.
  Die Schwelle wird nicht nach ihrem eigenen Abzug erneut ausgewertet.
- Dokumentierte Pausen werden angerechnet: Gesamtpause ist mindestens die
  Modellvorgabe, aber niemals weniger als die dokumentierte Dauer. Beispiel:
  45 Minuten Modell und 30 Minuten dokumentiert ergeben 15 Minuten Modellabzug.
- Die Verteilung bevorzugt Buchungen mit Kern-Innenzeit in chronologischer
  Reihenfolge. In der Fensterberechnung mindert der Modellanteil nur Innenzeit;
  Aussenintervalle und Freigabeentscheidungen bleiben unveraendert. Reicht die
  Innenzeit einer betroffenen Buchung nicht aus, bleibt ihre Fensteraufteilung
  klaerungsbeduerftig. Es wird keine Aussenzeitverteilung geraten.
- Offene Buchungen erhalten keinen Modellabzug. Wieder oeffnen, Korrekturen,
  Pausennachtraege sowie Archivieren/Wiederherstellen berechnen den Tag atomar neu.

## Herkunft und Schutz

`timesheets.break_minutes` enthaelt die gesamte Pause, `modelled_break_minutes`
nur den rechnerischen Anteil und `net_minutes` die Bruttozeit abzueglich der
Gesamtpause. Der unveraenderliche Policy-Snapshot kennzeichnet den Modus und die
Regelversion. Modellabzuege erzeugen weder Stempelintervalle noch manuelle
Pausennachweise. PWA, Admin und Abrechnungsdateien weisen die Modellbasis separat
aus. Ein Modellabzug belegt weder die Uhrzeit einer Pause noch die Einhaltung
einer maximalen ununterbrochenen Arbeitszeit.

Alle Tagesneuberechnungen laufen unter Accounting-Lock und DB-Transaktion.
Umverteilungen ueber Periodensperren, aktive Kundenbestaetigungen oder geschuetzte
Pausennachweise werden abgewiesen; es gibt keine teilweise Tageskorrektur.
Jede Aenderung wird in `timesheet_change_log` protokolliert und bleibt durch
MariaDB System Versioning historisch erhalten. Gemischte Snapshot-Modi in einer
zusammenhaengenden Arbeitsperiode werden als Klaerungsfall ausgewiesen.

## Rueckwirkende Einfuehrung

Ein pauschales Zurueckdatieren oder Umschreiben historischer Pausensnapshots ist
nicht Bestandteil dieser Erweiterung. Dafuer ist eine getrennte, begruendete
Auswirkungsvorschau mit ausdruecklicher Freigabe und unveraenderlichem Audit
notwendig. Alte Excel-Dateien werden nicht nachtraeglich veraendert.
