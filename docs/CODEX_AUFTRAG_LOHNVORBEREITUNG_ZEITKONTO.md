# Codex-Auftrag: Lohnvorbereitung, Monatsabrechnung und einfacher Zeitkontoausgleich

**Auftrag vom 08.12.2026 – PK-WS TimeApp**  
**Priorität:** hoch, produktionsrelevant.  
**Ziel:** vollständige Implementierung einschließlich Bedienoberfläche, Backend, Migrationen, Tests und Dokumentation; kein reiner Plan. Keine automatische Produktivbereitstellung.

## 1. Auftrag und Leitplanken

Die TimeApp wird bereits produktiv genutzt. Erweitere die vorhandene Monatsabrechnung und die Zeitkonten um einen leicht verständlichen, geführten Workflow für Lohnvorbereitung, Plus-/Minusstundenausgleich und gewöhnliche Kontokorrekturen. Bestehende Daten und etablierte Abläufe müssen erhalten bleiben.

Die Bedienbarkeit ist eine verbindliche Abnahmebedingung, nicht eine nachträgliche Verschönerung. Ein Büro-/Lohnbuchhaltungsmitarbeiter ohne Kenntnisse über Datenbank, Vorzeichen, Journalgenerationen oder technische Begriffe muss den gesamten Vorgang von der Monatsübersicht aus durchführen und bei Hindernissen wieder in den Vorgang zurückfinden können.

TimeApp bleibt vorbereitende Zeiterfassungs-/Lohnbuchhaltungssoftware, keine vollständige Brutto-Netto-Lohnabrechnung. Sie führt keine tatsächliche Lohnzahlung, keinen Geldtransfer und keinen automatischen Lohnabzug aus.

Vor Änderungen aktuelle AGENTS.md, PROJECTS.md, DATABASE.md, ACCOUNTING_DOCUMENTS.md, WORK_TIME_WINDOWS.md, AUTOMATIC_PAUSES.md, bootstrap/app.php, config/permissions.php und betroffene Tests lesen. Maßgeblich ist der aktuelle Branch, nicht blind der beim Auftrag gelesene Commit d3a84238411f8420cbe2850295d0c26eae23ed5d. Bei Abweichungen Ist-Stand prüfen und dokumentieren.

## 2. Bestehenden Stand nutzen

- Admin-Abrechnung: /admin/accounting; Admin-Zeitkonten: /admin/time-accounts.
- DailyTargetService: vertragliches und effektives Soll; Feiertage und Betriebsschließungen reduzieren das effektive Soll nach vorhandener Kalenderpolicy.
- TimeAccountService::monthlyAccount: Ist = echte Nettoarbeit; bezahlte Abwesenheiten getrennt über credited_minutes; Monatsdifferenz = Ist + Gutschriften - effektives Soll + bestehende Journalbuchungen. Kumuliertes Konto ab finalisiertem Stichtag.
- AbsencePeriodService / AdminBookingService: bezahlte Krankheit, bezahlter Urlaub und weitere bezahlte Abwesenheiten erhalten Tages-Sollgutschriften; unbezahlte Abwesenheiten nicht. Urlaubskonto bleibt getrennt.
- EmployeeAccountCutoverService, AccountJournalService: aktive Generation, signierte Minutenwerte, Grund, Akteur, Wirksamkeitsdatum, Journal/Gegenbuchung. payout und time_off_compensation sind aktuell nur negativ zulässig. Keine Umdeutung historischer Typen.
- AccountingClosureService, AccountingEmployeeSummaryService, AccountingDocumentExportService: bestehende Zeit-/Dokumentfestschreibung, document_summary_json, Snapshot-Hash, PDF/XLSX/ZIP. Projektbezogene Dokumente sind keine Lohnabrechnung.
- WorkTimePreviewService, Pausen- und Freigabeprozesse: tatsächliche Arbeit, Vorschau der anrechenbaren Fensterzeit und verbindlich freigegebene Anrechnung nicht vermischen. Keine stillschweigende Änderung der heutigen Kontoberechnung.
- Arbeitszeitnachweise, Signaturen, Stichtagshistorie, Urlaubsansprüche, PWA und Wawi-Schnittstelle nicht beschädigen.

## 3. Fachliches Rechenmodell

Alle Stunden intern in ganzzahligen Minuten, keine Float-Arithmetik für Zeitkonten. Anzeige als HH:MM; Excel numerische Dezimalstunden, mit klarer Bezeichnung und unveränderter Semantik vorhandener Spalten.

Zeige getrennt:
1. Vertragliches Soll und kalenderbereinigtes effektives Soll (Abzüge für Feiertage/Betriebsschließungen transparent).
2. Tatsächliche Nettoarbeitszeit; keine fiktive Arbeitsbuchung für Krankheit/Urlaub/Ausgleich.
3. Bezahlte Krankheit, bezahlter Urlaub, sonstige bezahlte Abwesenheit je als Tage und Gutschriftstunden; unbezahlte Abwesenheiten gesondert (keine Gutschrift). Gutschriften aus gespeicherten Belegen, nicht pauschal Tage * 8.
4. Angerechnete Gesamtzeit = tatsächliche Arbeitszeit + anrechenbare Abwesenheitsgutschrift; bei aktivem Kernzeitmodell klar zwischen tatsächlichen, vorläufig und verbindlich anrechenbaren Zeiten unterscheiden. Verbindliche Ausgleichsbasis muss konsistent mit dem tatsächlich verwendeten Zeitkonto sein; bestehende Kernzeit-/Pausenfreigaben respektieren; unklare Ergebnisse nicht automatisch finanziell ausgleichen.
5. Rohdifferenz des Monats = anrechenbare Basis - effektives Soll.
6. Bereits gebuchte Journalbewegungen und bereits erledigte Ausgleiche des Monats; keine Doppelzählung.
7. Monatssaldo vor neuer Entscheidung = Rohdifferenz + bisherige Journalbewegungen.
8. Vortragsstand vom Vormonat und kumulierter Stand vor neuer Entscheidung, jeweils ab gültiger Kontogeneration.
9. Neue Ausgleichsbewegung, Monatssaldo und kumulierter Stand danach.
10. Lohnrelevante Zusatz-/Abzugsstunden (separat von Arbeits- und Zeitkontostunden); geplante gegenüber bestätigten Lohnpositionen getrennt.

Grundbeispiele bei 40 h/Woche, Mo–Fr, 21 Solltagen ohne Feiertag:
- 168 Soll, 152 Ist, 2 bezahlte Krankheitstage = 16 Gutschrift, 0 Monatssaldo.
- 168 Soll, 128 Ist, 5 bezahlte Urlaubstage = 40 Gutschrift, 0 Monatssaldo, Urlaubskonto -5 Tage.
- 168 Soll, 150 Ist, 16 bezahlte Krankheitsstunden = 2 h Defizit, keinesfalls 18 h.
- 168 Soll, 150 Ist, keine Gutschriften = -18 h.
- 168 Soll, 180 Ist, keine Gutschriften = +12 h.

Nicht jede negative Differenz ist eine vom Arbeitnehmer zu vertretende Fehlzeit. Nicht jedes positive Guthaben ist genehmigte, auszahlbare Überstunde. Keine automatische Umwandlung. Bezahlte Abwesenheiten, Feiertagsvergütung und Arbeitgeberrisiko beachten. Lohnbasis ist nicht pauschal das effektive Soll, insbesondere bei Feiertagen, Monatsfestlohn, Tarif-/Zuschlagsregelungen und Urlaubsentgelt. Wenn keine verlässliche Vergütungsgrundlage existiert, nur Zusatz-/Abzugsstunden exportieren, keinen vermeintlich verbindlichen Gesamtlohn berechnen. Optionaler vom Bediener eingegebener Stundenlohn ausschließlich als klar beschriftete unverbindliche Brutto-Orientierung; keine Pflicht zur Speicherung von Lohnbeträgen in Phase 1. Kein Euro-Betrag als Voraussetzung für eine Stundenkorrektur.

## 4. UX: ein Einstieg, ein geführter Ablauf

### 4.1 Monatsübersicht im bestehenden Abrechnungsbereich

Erweitere /admin/accounting sichtbar um „Lohnvorbereitung“ (Reiter/Abschnitt bzw. direkte Unterseite mit konsistenter Navigation). Keine neue Menü-Odyssee. Von /admin/time-accounts und Mitarbeiteransicht direkt dorthin verlinken; Kontext (Mitarbeiter und Monat) beim Wechsel erhalten.

Standard: letzter abgeschlossener Kalendermonat, Monat frei auswählbar. Laufender Monat als Vorschau bis Standdatum, keine endgültige Monatslohnentscheidung vor Periodenende. Berücksichtige die bisherige Zeitzone Europe/Berlin und Eintrittsdaten.

Je Mitarbeiter Zeile/Karte:
- Name / Personalnummer, Soll, Ist, bezahlte Krankheit/Urlaub/sonstige Gutschrift, angerechnete Gesamtzeit.
- Monatsdifferenz vor/nach Ausgleich und kumulierter Stand; bestehende Vorträge nicht verstecken.
- Verständlicher Status: „Zu prüfen“, „Klärung nötig“, „Bereit“, „Zur Lohnabrechnung vorbereitet“, „Ausgleich bestätigt“, „Festgeschrieben“ bzw. „Korrigiert“ (präzise an tatsächlichen Zustand binden).
- Aktion „Abrechnung prüfen“ / „Ausgleich bearbeiten“ / „Nachweis ansehen“. Suche, Filter nach Status, Monat und Mitarbeitern; Übersicht auch für aktive zeiterfassungspflichtige Mitarbeiter ohne Buchungen, ggf. archivierte Mitarbeiter mit historischen Abrechnungen.
- Zusammenfassung oben mit Anzahl offen, Klärungsbedarf, vorbereitet, erledigt; keine unübersichtliche Spaltenwüste. Wichtige Werte zuerst, Details ausklappbar, auf Handy/Tablet Karten statt horizontaler Bedienfalle.

### 4.2 Mitarbeiter-Abrechnungsdialog / Detailseite

Ein durchgängiger Workflow in drei verständlichen Schritten:
1. „Zeiten prüfen“: Rechenübersicht in Worten (z.B. 150 h Arbeit + 16 h Krankheit - 168 h Soll = -2 h). Abwesenheiten und bestehende Korrekturen aufklappbar, Datenstand sichtbar.
2. „Stunden behandeln“: passende Auswahl je nach Saldo; verständliche Begriffe, Betragseingabe mit immer positivem Stunden-/Minutenwert, Vorzeichen berechnet der Server. Vollständigen und teilweisen Ausgleich ermöglichen. Standard sichere neutrale Option „Auf Zeitkonto übertragen“; niemals einen Lohnabzug oder eine Auszahlung vorauswählen. Die Entscheidung selbst ausdrücklich bestätigen. Auswahl „Übertragen“ ist keine rechtliche Erlaubnis zur Belastung; bei unklarer Rechtsgrundlage oder fehlenden Buchungen erst klären.
3. „Prüfen und übernehmen“: Gegenüberstellung vorher/nachher, verbleibende Zeitdifferenz, separate lohnrelevante Stunden, Wirksamkeitsdatum und Begründung; eindeutige Buttons, keine Nebenwirkungen bei Vorschau/Abbrechen. „Als Entwurf speichern“ ohne Journalwirkung, „Für Lohnabrechnung vorbereiten“, nach externer Abrechnung „Lohnausgleich bestätigen“ mit Nachweis/Referenz. Expliziter Abschluss bzw. bestehende Abrechnungsfestschreibung bleibt als eigener klar beschrifteter Schritt sichtbar.

Nach erfolgreicher Aktion Bestätigung mit Ergebnis, Link zum Journal/Nachweis, „Zurück zur Monatsübersicht“ und „Nächsten Mitarbeiter prüfen“. Kein Zurückspringen auf Startmonat. Alle Schritte bei Fehlern nachvollziehbar und wiederholbar; kein stilles Verwerfen von Eingaben.

### 4.3 Auswahl bei negativem Saldo
- „Auf Zeitkonto übertragen“: keine neue Journalbuchung, verbleibendes Defizit ausweisen; Lohnabzug nicht implizieren.
- „Minusstunden in der Lohnabrechnung abziehen“: Auswahl nur nach dokumentierter Prüfung der Zulässigkeit; positive Zeitkontobuchung erst bei bestätigtem tatsächlichen externen Abzug, negative Lohnposition in Stunden.
- „Minusstunden bei voller Vergütung ausgleichen“: ausdrückliche Entscheidung mit Grund (z.B. arbeitgeberbedingter Ausfall/keine Nacharbeitspflicht oder freiwilliger Erlass); positive Zeitkontobuchung, keine negative Lohnposition. Nicht als erfundene Arbeitszeit buchen.
- Teilausgleich, Rest klar sichtbar.

### 4.4 Auswahl bei positivem Saldo
- „Stunden auf Zeitkonto belassen“.
- „Genehmigte Stunden auszahlen“: negative Journalbuchung erst bei bestätigter externer Auszahlung; positive Lohnposition in Stunden.
- Teilauszahlung, Rest sichtbar. Keine Auszahlung unbestätigter/ungeklärter Stunden, kein automatisches Zuschlagsmodell.
- Freizeitausgleich als vorhandener fachlicher Prozess separat erklären; nicht gleichzeitig eine bezahlte Abwesenheitsgutschrift, ein reduziertes Ist und einen doppelten Guthabenabgang für denselben Sachverhalt erzeugen. Falls vorhandener Freizeitausgleichspfad fachlich nicht eindeutig ist, als offenen Punkt dokumentieren und keine neue automatische Urlaubs-/Freizeitausgleichslogik erfinden.

### 4.5 Normale Korrekturbuchungen erleichtern

Von derselben Mitarbeiterdetailseite und /admin/time-accounts aus „Zeitkonto korrigieren“ anbieten. Bestehendes Journal als einzige Quelle nutzen. Zwei explizite Aktionen „Stunden hinzufügen“ / „Stunden abziehen“ mit positivem Betrag, Datum (sinnvoller Vorschlag bei offenem Monat, klar sichtbar), Pflichtgrund, Vorher-/Nachher-Saldo. Backend bestimmt Vorzeichen. Allgemeine Korrektur hat keine Lohnwirkung. „Auszahlung“ und „Lohnabzug“ führen in den geführten Lohnworkflow, nicht in eine unbeschriftete manuelle Buchung. Historische payout-Einträge erhalten; bisherige Schnittstellen und Berechtigungen prüfen, keine stille Umdeutung. Historische Vorzeichenanzeigen behalten.

Journal mit lesbaren Bezeichnungen, Datum, Grund, Akteur, Quelle und Verlinkung zur Abrechnung; normale Korrektur per vorhandener Gegenbuchung. Lohngebundene Einträge ausschließlich über verknüpften Korrekturworkflow stornieren, keine unabhängige Gegenbuchung, die Lohn und Zeitkonto auseinanderlaufen lässt.

### 4.6 Hindernisse ohne Sackgasse

Bei fehlendem Kontostichtag direkt verständlicher Hinweis „Zeitkonto noch nicht eingerichtet“, Aktion „Zeitkonto einrichten“, Rückkehrlink mit identischem Monat/Mitarbeiter und erhaltenem Entwurf. Keine automatische Stichtagsfinalisierung, keine erfundenen Eröffnungswerte. Bei fehlenden Rechten Hinweis, an wen/welche Rolle der Vorgang weiterzugeben ist; kein Rechte-Bypass.

Bei fehlenden Tagesbuchungen, offenen Stempelungen, Überschneidungen, ungeklärten Pausen/Kernzeitfreigaben oder falscher Abwesenheitsart: konkrete Tage, Grund, passende Aktion/Link in bestehende Buchungs-, Abwesenheits- oder Freigabemaske. Rückkehr in denselben Abrechnungskontext. Keine automatische Interpretation fehlender Buchungen als unentschuldigte Fehlzeit. Unbezahlte Abwesenheiten und sonstige Ursachen müssen explizit geprüft werden.

Bei gesperrtem Monat/Altabschluss: verständlich erklären, was gesperrt ist; Nachweis ansehen und zulässige Berichtigung in offenem Zeitraum anbieten. Keine Umgehung des Schreibschutzes. Bei veralteter Vorschau: Eingaben erhalten, neu berechnen, Änderungen erklären, erneut bestätigen. Bei Netzwerkfehler: Eingaben erhalten, sicheren Wiederholungsweg anbieten. Doppel-Submit visuell und serverseitig absichern.

Theme light/dark/system, Vanilla JS, bestehende Admin-Komponenten, Tastaturbedienung, eindeutige Feldlabels, sichtbarer Fokus, verständliche Inline-Fehler, nicht nur Farbe als Status, mobile Touch-Ziele, keine unnötigen Pflichtfelder.

## 5. Ausgleich fachlich und technisch absichern

### 5.1 Umfang der Abgeltung und Vorträge

Phase 1: Ausgleich eines abgeschlossenen Mitarbeitermonats auf Basis seiner noch nicht abgegoltenen Monatsdifferenz. Vorträge werden sichtbar gezeigt, aber nicht stillschweigend mitausgezahlt/abgezogen. Ein expliziter separater kumulierter Ausgleich kann nur ergänzt werden, wenn fachlich sicher abgrenzbar; nicht Voraussetzung dieses Auftrags.

Vorzeichenbeispiele:
- -18 h Monat, Abzug 18 h extern bestätigt => Lohnposition -18 h, Journal +18 h, Monatsrest 0.
- -18 h Monat, Abzug 10 h => Lohnposition -10 h, Journal +10 h, Monatsrest -8 h.
- -18 h Monat, volle Vergütung mit ausdrücklichem Erlass => Lohnposition 0, Journal +18 h, Monatsrest 0.
- +12 h Monat, Auszahlung 7 h => Lohnposition +7 h, Journal -7 h, Monatsrest +5 h.
- +20 h Vortrag, -18 h Monatsdifferenz => kumuliert +2 h vor Entscheidung. Niemals standardmäßig 18 h abziehen, ohne die Wechselwirkung zu klären. Kontoguthaben und Verrechnungsgrundlage anzeigen; finanziellen Abzug bei widersprüchlichem/kumuliert positivem Saldo in Phase 1 sperren, Übertrag oder Klärung ermöglichen. Umgekehrt bei positivem Monat und kumuliert negativem Stand keine automatische Auszahlung.
- -5 h Vortrag, -18 h Monat, zulässiger/extern bestätigter Abzug 18 h => Monatsrest 0, kumuliert -5 h, nicht automatisch alles auf null.
- +20 h Vortrag, Krankheit mit Gutschrift und Monatssaldo 0 => +20 h bleibt.

Bereits vorhandene manuelle Korrekturen und alte Auszahlungseinträge müssen als solche sichtbar sein und in der Restbasis berücksichtigt werden. Wenn historische Bewegungen nicht eindeutig zuordenbar sind, Abgeltung bis zur manuellen Klärung sperren; nicht erraten, ob sie bereits finanziell erledigt sind. Keine Auszahlung/Abzug über die zulässige Restbasis hinaus. Keine direkte Änderung von Soll/Ist/Abwesenheit zur Simulation finanzieller Ausgleiche.

### 5.2 Zustände und atomare Buchung

Ergänze einen nachvollziehbaren Lohnvorbereitungsdatensatz pro Mitarbeiter, Monat und aktiver Stichtagsgeneration mit revisionsfähiger Historie (Entwurf, vorbereitet, extern bestätigt, storniert/berichtigt; ggf. dokumentierter Übertrag ohne Journal). Nutze vorhandene Architektur und Journal, keine zweite unabhängige Zeitkontosumme.

- Vorschau/Entwurf/Export „vorbereitet“ erzeugen keine verbindliche Journalwirkung.
- Für externe Lohnabrechnung Stundenpositionen mit stabiler Referenz ausgeben. Export darf nicht als Zahlung/Abzug gelten. Wiederholte Downloads markieren denselben Vorgang und erzeugen keine neuen Positionen.
- Ein finanzieller Ausgleich wird erst nach expliziter Bestätigung, dass die externe Lohnabrechnung tatsächlich umgesetzt wurde, mit Pflichtbegründung und externer Referenz/Bestätigung (Abrechnungsmonat, Belegnummer oder nachvollziehbarer Nachweis) wirksam. Beim nichtfinanziellen Erlass/Übertrag genügt ausdrückliche autorisierte Bestätigung.
- Benutzer muss vor Bestätigung exakt sehen, welche Stunden lohnseitig und kontoseitig bewegt werden. Die App darf keine faktische Zahlung behaupten, nur die dokumentierte Bestätigung des Bedieners.
- Journal und Bestätigungszustand in einer DB-Transaktion atomar verknüpfen; eindeutiger Source-Key/DB-Constraint und stabile Idempotenz-ID je Vorgang/Revision; Parallelität und Replay prüfen. Keine doppelte Wirkung bei erneutem POST oder Retry.
- Server berechnet alles erneut unter den vorhandenen Locks; verbindlicher Vorschau-Token/Snapshot mit Mitarbeiter, Zeitraum, Generation, relevanten Timesheet-/Policy-/Journal-/Abschlussständen und Entscheidung. Veraltete Entscheidungen ablehnen; kein Vertrauen in Clientwerte.
- Bestehende Sperrreihenfolge aus AGENTS.md respektieren: Mitarbeiter-Stichtagslock vor globalem accounting-timesheet-write vor Transaktion. Bei Integration in AccountingClosureService niemals denselben Lock rekursiv über inkompatible Wege beziehen, Lock-Reihenfolge und Rollback testen.
- Implementiere semantisch eindeutige Journaltypen, insbesondere payroll_deduction (nur positive Minuten für bestätigten Lohnabzug), payroll_payout (nur negative Minuten für bestätigte Auszahlung, alternativ bestehendes payout mit eindeutiger neuer Quelle) sowie klar unterscheidbaren Defiziterlass, falls erforderlich. Aktualisiere alle Journalvalidierungen, Labels, Export-/Historienpfade und Migrationen; bestehende Typen unverändert lassen. Keine freien manuellen POSTs mit neuen Systemtypen. Quelle/Quell-ID, cutover_id, Wirksamkeitsdatum, Grund, Ersteller, Bestätiger, Erstell-/Bestätigungszeit und verknüpfte Revision unveränderlich.
- Gegenbuchung bei fehlerhafter bestätigter Abgeltung nur über autorisierten, nachvollziehbaren Korrekturprozess: externe Korrektur/Status und Bezug auf Ursprung, atomare Gegenbuchung, keine Löschung und keine doppelte Erstattung. Original und Korrektur bleiben sichtbar. Bereits finalisierte Belege nicht umschreiben. Korrektur in zulässigem offenem Zeitraum ausweisen, historische Referenz beibehalten.
- Stichtagsrevidierung, manuelle Journal-Gegenbuchungen und andere Schreibwege dürfen bestätigte Lohnvorgänge nicht unbemerkt auflösen. Bei Konflikten sauber blockieren und Lösungsweg zeigen. Bestehende Altgenerationen bleiben read-only.
- Kein pauschales „Zeitkonto auf Null setzen“, kein rückwirkendes Anpassen früherer Daten. Alle neuen Tabellen/Constraints ausschließlich über additive Phinx-Migrationen, keine destruktiven Datenänderungen.

### 5.3 Festschreibung

Bestehende Zeitabrechnungsfestschreibung ist nicht automatisch eine externe Lohnabrechnung. Bewahre bisherige Monats-/Mitarbeiter-/Projekt-/Datumsabschlussfunktionen und Wawi-Exporte. Verknüpfe bestätigte Lohnvorbereitung eindeutig mit Mitarbeitermonat und geeigneter Abschlussreferenz. Verhindere doppelte finanzielle Abgeltung über unterschiedliche Abschlussfilter oder überlappende Dokumente.

Empfohlener Workflow: Zeitwerte prüfen und für Lohnabrechnung vorbereiten, extern abrechnen, Ausgleich bestätigen, verknüpften Lohnnachweis festschreiben. Wenn ein bestehender Zeitnachweis bereits festgeschrieben ist, verwende dessen unveränderliche Basis und eine separate nachgelagerte Lohnrevision, sofern die sichere kontoseitige Wirksamkeit möglich ist; sonst erläutere Korrekturweg im offenen Zeitraum. Niemals einen alten Snapshot überschreiben. Ein neuer Zeitabschluss darf auch ohne Lohnabgeltung weiterhin möglich sein. Projektabschluss und PDF/Excel-Vorschau dürfen niemals automatisch einen Lohn-/Journalvorgang auslösen.

Versionierte Abschluss-Snapshots mit Ausgangszahlen, Rechenbasis, Entscheidungen, verknüpften Journalreferenzen, Rest- und Vortragsständen, Akteuren und Status/Version. Hash und bestehende historisch lesbare Exportsemantik beibehalten. Altabschlüsse ohne neue Daten ausdrücklich „nicht verfügbar“, nie aus aktuellen Daten nachfüllen. Nutze ggf. separaten versionierten Lohn-Snapshot statt document_summary_json nachträglich zu mutieren.

## 6. Rechte und Arbeitsrecht

Serverseitige Prüfung auf jeder Route einschließlich Vorschau, Bestätigung, Storno und Export; bestehende time_accounts.view/manage, accounting.finalize und reports.accounting.export berücksichtigen. Neue sensible Lohnrechte bei Bedarf explizit getrennt (view, prepare, confirm, correct), standardmäßig nur autorisierte Admin-Rolle, keine automatische Rechteausweitung an Bauleiter/Projektleiter/Mitarbeiter. Mitarbeiterbereich zeigt nur eigenes Zeitkonto und verständlichen Ausgleich ohne fremde Personaldaten oder vertrauliche Abrechnungsinformationen. Projektbezogene Dokumente/Feeds enthalten keine Lohnvorbereitung, Krankheits-/Personalkontoübersichten oder Gründe fremder Mitarbeiter.

Pflicht: CSRF, POST für Writes, parametrisierte SQL, Scope-Prüfung, sichere HTML-Ausgabe, keine personenbezogenen Daten in ungeeigneten Logs/URLs, keine produktiven Beispieldaten. Angemessene Auditnachweise; keine Diagnosen erheben. Bei fehlender Rechtsgrundlage, Arbeitgeberausfall, Urlaub/Krankheit mit Vergütungsanspruch oder nicht geprüfter Verrechnung kein automatischer Abzug.

Bei finanzieller Bestätigung explizit dokumentieren: „Ich habe die arbeitsvertraglichen, tariflichen und gesetzlichen Voraussetzungen geprüft und den Ausgleich in der externen Lohnabrechnung bestätigt.“ Ein Checkbox-Häkchen ersetzt keine Rechtsprüfung; die Anwendung entscheidet nicht über arbeitsrechtliche Zulässigkeit. Orientierung: Entgeltfortzahlungsgesetz §§ 3/4, BUrlG §§ 1/11, BGB § 615; BAG 21.03.2012, 5 AZR 676/11 (https://www.bundesarbeitsgericht.de/entscheidung/5-azr-676-11/). Fachliche Abnahme durch verantwortliche Lohnstelle vor produktiver Aktivierung.

## 7. Exporte und verständliche Nachweise

PDF/XLSX und ggf. CSV für Mitarbeiter-Lohnvorbereitung: Zeitraum, Stand, Mitarbeiter/Personalnummer, Soll (vertraglich/effektiv), echte Istzeit, bezahlte Abwesenheiten je Kategorie, angerechnete Gesamtzeit, Rohdifferenz, Vorträge, bisherige und neue Ausgleiche, Monatsrest, kumulierter Rest, Lohn-Zusatz-/Abzugsstunden, Status und Referenz. Lohnpositions-CSV nur für berechtigte Lohnstelle, stabile ID, keine Diagnosen, keine unbelegten Eurobeträge. Bestehende Formate/Spalten nicht still umdeuten oder integrationskritische Spalten umsortieren. Kennzeichnung Entwurf/vorbereitet/bestätigt/festgeschrieben. Historische Nachweise reproduzierbar.

Mitarbeitenden-Nachweis: „18 Stunden über Lohnabrechnung ausgeglichen, verbleibende Monatsdifferenz 0“ statt generischer unverständlicher +18-Korrektur. Keine Vermischung von geleisteter Arbeit und Zeitkontoausgleich.

## 8. Umsetzung in kontrollierten Etappen

A. Fachlogik/Modell: Ist-Analyse, Rechenbasis inklusive Kernzeit-/Pausenfällen, additive Migration, Berechtigungen, zentrale Ausgleichs-/Validierungslogik, Unit- und MariaDB-Tests.
B. Vollständiger Admin-Workflow: Monatsübersicht, Mitarbeiterdialog, normale Korrekturen, verlinkte Klärungswege, Vorschau/Entwurf/Bestätigung/Korrektur, UI-Tests.
C. Exporte, Snapshots, Journal/Abschlussintegration, Rechte, Rückwärtskompatibilität, End-to-End-Abnahme und Doku.

Etappen als nachvollziehbare Commits; nicht nach Etappe A oder B als erledigt erklären. Feature kontrolliert aktivierbar, bei nicht vollständig getesteter Migration/Integration keine produktive Freischaltung. Bestehendes Verhalten bei deaktivierter Erweiterung erhalten, historische bestätigte Nachweise bleiben geschützt/lesbar.

## 9. Verbindliche Abnahmetests

Mindestens folgende fachliche und technische Fälle automatisiert testen:
- Alle Rechenbeispiele aus Abschnitt 3 und 5.1, volle und teilweise Abgeltung, Plus-/Minus-Vortrag, 0-Differenz ohne Nulljournal, mehrere nachvollziehbare Teilvorgänge ohne Überbuchung, korrekte Vorzeichen für manuelle Korrektur und Lohnposition.
- Feiertag, Betriebsschließung, individueller Arbeitstag/Teilzeit, Monatsstundenmodell mit Rundungsresten, Eintritt im Monat, Krankheit/Urlaub an Wochenende oder Feiertag, unbezahlte Abwesenheit. Keine Doppelgutschrift bei historischen fehlerhaften Daten; vorhandene Inkonsistenzen explizit melden, nicht still korrigieren.
- Kernzeitfenster an/aus, vorläufige und freigegebene Abweichungen, automatische/manuelle Pausen, offene/unvollständige/überlappende Buchungen, fehlender Stichtag, laufender Monat.
- Entwurf/Preview/Export ohne Journal, Bestätigung genau einmal, wiederholte POSTs, parallele Bestätigungen, veralteter Vorschautoken, atomarer Rollback bei DB-Fehler, Storno/Reversal genau einmal, Systemtypen nicht über alte freie Endpunkte buchbar.
- Bestehende manuelle Korrektur, alte payout-Einträge, überlappende Abschlussselektion, Projektabschluss ohne Lohnwirkung, unveränderte historische Snapshots/Hash, Stichtagswechsel/-revision, gesperrte Zeiträume, Berechtigungsentzug, unautorisierte ID/CSRF, keine Lohninformationen in Projekt-/Wawi-Feeds.
- Browser-Realtests mit normaler Bürobedienung: Monatsübersicht -> Mitarbeiter -> -18 h -> Teilabzug 10 h -> externe Bestätigung -> Rest -8 h -> zurück zur Übersicht -> nächster Mitarbeiter. Plusstunden auszahlen. Korrektur hinzufügen/abziehen ohne Vorzeicheneingabe. Blocker anklicken, korrigieren und zum ursprünglichen Vorgang zurückkehren. Entwurf nach Fehler erhalten. Doppelklick, veraltete Vorschau, verständliche Fehler, Mobil-/Tabletansicht, Light/Dark, Tastaturbedienung.
- UI-Agent prüft real gerenderte Oberfläche; Workflow-Agent spielt typische Lohnstelle ohne Entwicklerwissen durch; Code-Review prüft fachliche Berechnung, Datenschutz, Rechte, Locking, Idempotenz, Abschlüsse und Regressionen. Findings im Auftrag beheben, nicht nur auflisten.

Vor vorhandenen produktiven Kundeninstanzen schützen: AGENTS.md strikt beachten. Keine umfangreichen/parallelen Tests im produktiv genutzten Container. Volle PHPUnit/MariaDB-Scratch- und Browser-Läufe ausschließlich GitHub CI oder isoliertes Testsystem; lokal nur leichte sequenzielle Prüfungen. Keine Tests gegen Kundendaten, keine automatische Migration oder Deployment auf produktiven Systemen. Fehlende Testvoraussetzungen/CI-Fehler offen melden; keine erfundene erfolgreiche Abnahme.

## 10. Fertigstellung und Dokumentation

Aktualisiere AGENTS.md, DATABASE.md, ACCOUNTING_DOCUMENTS.md, relevante Betriebs-/Featureflag-Doku und PROJECTS.md gemäß tatsächlichem Ergebnis. Ergänze eine kurze deutschsprachige Bedienungsanleitung für die Lohnstelle (ein bis zwei Seiten, Screens/Navigation, Beispiele Krankheit, Urlaub, Teilabzug, Auszahlung, Korrektur und Rücknahme) z.B. docs/LOHNVORBEREITUNG_BEDIENUNG.md. Erstelle Abschlussbericht docs/LOHNVORBEREITUNG_IMPLEMENTIERUNG.md mit Commits, Migrationen, Rechte-/Flag-Konfiguration, Testnachweisen, UI-/Workflow-Review, offenen fachlichen Entscheidungen, Risiken und sicheren Upgrade-/Freischalt-/Rollback-Hinweisen. Kein automatischer produktiver Rollback, der bestätigte Nachweise zerstört.

Definition of Done: Ein autorisierter Büroanwender kann ohne manuelles Rechnen, Vorzeichenkenntnisse oder Suche über mehrere Menüs den Monat prüfen, Krankheit/Urlaub verstehen, gewöhnliche Korrektur buchen, Lohnpositionen vorbereiten, externe Abgeltung bestätigen und verknüpften Nachweis anzeigen/exportieren; bei jedem Hindernis existiert ein verständlicher nächster Schritt. Keine doppelte finanzielle oder kontoseitige Wirkung. Bestehende produktive Funktionen unverändert, fachlich und technisch isoliert getestet. Produktivfreigabe erst nach Review und gesonderter Entscheidung des Betreibers.
