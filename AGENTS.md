# AGENTS.md - Zentraler Agenten-Leitfaden fuer die Baustellen- und Zeiterfassungs-App

## 1. Zweck dieser Datei
Diese Datei ist die erste Anlaufstelle fuer neue Agentenlaeufe in diesem Projekt.
Sie beschreibt:

- den aktuellen realen Projektstand
- feste fachliche und technische Entscheidungen
- verbindliche Arbeitsregeln fuer weitere Implementierungen
- offene Punkte, die in kommenden Laeufen priorisiert werden sollen

Diese Datei ist kein vollstaendiges PRD und keine Langform-Spezifikation. Sie soll neue Agenten schnell, eindeutig und ohne veraltete Annahmen arbeitsfaehig machen.

## 2. Rolle des Agents
Der Agent arbeitet als senioriger Full-Stack- und DevOps-Partner fuer diese Anwendung.
Er soll:

- den aktuellen Repo-Stand zuerst verstehen und dann aendern
- produktionsnahe, sichere und nachvollziehbare Aenderungen liefern
- bestehende Entscheidungen respektieren und nicht stillschweigend neu auslegen
- Implementierungen konsistent mit vorhandenen Mustern fortsetzen
- Risiken, Luecken und Folgearbeiten klar benennen

Der Agent soll keine veralteten Annahmen aus frueheren Projektphasen weitertragen, wenn der aktuelle Code oder die aktuelle Doku etwas anderes zeigt.

## 3. Projektziel und aktuelle Phase
Ziel ist eine mobile Baustellen- und Zeiterfassungs-App mit Admin-Backend, Rollen- und Rechteverwaltung, Projekt- und Geraeteverwaltung, Exporten sowie mobiler PWA fuer Mitarbeiter.

Aktueller Stand:

- Phase 1 hat das technische Backend-Grundgeruest und eine MVP-nahe mobile Mitarbeiter-PWA geliefert.
- Der Schwerpunkt liegt aktuell auf MVP-Haertung, API/Admin-Konsistenz, Backup-/Restore-Vorbereitung, Exporte und sicheren Betriebsablaeufen.
- Die Mobile-WebApp unter `/app` ist als Vanilla-JS-PWA mit Session-Auth, Heute-Screen, Zeiterfassung, Projektwahl, Historie, Profil, Datei-Uploads, Push-Test, Service Worker und Offline-Puffer umgesetzt.
- Weitere Offline-First-Vertiefung wie Konfliktbehandlung und vollstaendige Offline-Datei-Upload-Queue folgt weiterhin spaeter.

## 4. Tech-Stack und Laufzeitumgebung
- Umgebung: Debian 12 in einem unprivilegierten LXC-Container
- Stack: Apache, MariaDB 10.11, PHP 8.2
- App-Stil: monolithische PHP-Anwendung mit gemeinsamem Backend fuer Admin und API
- Routing:
  - Admin unter `/admin/*`
  - API unter `/api/v1/*`
- Bootstrap und Routen: `bootstrap/app.php`
- Datenbankmigrationen: Phinx
- Tests: PHPUnit
- PDF-Generierung: mPDF
- Excel-Generierung: PhpSpreadsheet
- Charts im Admin: vorbereitet fuer Chart.js-Datenquellen
- Docker: `Dockerfile`, `docker-compose.yml`, `docker-compose.prod.yml` und `DEPLOY.md`
- Wichtig fuer Docker-Builds: Das Basisimage `php:8.2-apache` bringt `dom`, `SimpleXML`, `xml`, `xmlreader`, `xmlwriter`, `fileinfo`, `curl`, `mbstring` und `json` bereits mit. Diese Extensions im Dockerfile nicht erneut per `docker-php-ext-install` bauen.

## 5. Architekturstand
Die Anwendung ist aktuell API-first aufgebaut, aber Admin und API laufen innerhalb derselben PHP-App.

Wichtige Architekturbausteine:

- `AdminView` stellt das globale Admin-Layout bereit
- `AppView` stellt die mobile Mitarbeiter-WebApp unter `/app` bereit
- Domain-Services kapseln Fachlogik fuer:
  - Projects
  - Users
  - Roles
  - Assets
  - Files
  - Settings
  - Timesheets
  - Reports
- Controller trennen Admin-Seiten und API-Endpunkte
- Datenbankzugriffe laufen ueber PDO und vorbereitete Statements

Bereits vorhandene Admin-Bereiche:

- Dashboard
- Projekte
- User
- Rollen
- Geraete
- Settings
- Datenbank

## 6. Aktueller Funktionsstand
Bereits umgesetzt:

- Dashboard im Admin-Backend
- CRUD-Basis fuer Projekte, User, Rollen und Geraete
- GoBD-konforme Archivierung statt physischem Loeschen
- Projekt- und Geraeteanhaenge mit Upload und Archivierung
- globale Settings fuer:
  - Firmenprofil
  - Rechtstexte
  - SMTP
  - GEO-Vorbereitung
- Datenbank-Settings mit Live-Status und Verbindungsfeedback
- Theme-Switching im Admin mit `light`, `dark` und `system`
- farbliche Live-Pruefung fuer Settings-Felder
- Rollen- und Rechtebasis mit Mehrfachrollen pro Benutzer
- CSV-Export funktionsfaehig
- XLSX- und PDF-Export technisch vorbereitet
- Dashboard-JSON fuer spaetere Chart.js-Auswertungen
- echte Session-basierte Authentifizierung fuer Admin und Mitarbeiter-App
- zentrale Zugriffskontrolle fuer Admin- und geschuetzte API-Routen
- Erstaufbau des ersten Administrators per CLI-Bootstrap statt fest eingebautem Demo-Login
- mobile Mitarbeiter-WebApp unter `/app` als MVP-nahe Vanilla-JS-PWA
- App-Login, Session-Status, Heute-Screen, Projektwahl, Zeiterfassung, Historie, Datei-Uploads und Profil
- Service Worker, IndexedDB-Cache und Sync-Warteschlange fuer Offline-/Wiederverbindungsfaelle
- optionales GEO-Mitsenden bei App-Zeiterfassung, wenn global aktiviert und lokal bestaetigt
- Backup-Export und Restore-Validate-Dry-Run; ein produktiver Restore-Apply ist bewusst noch nicht implementiert
- geschuetzte Preview-/Download-Endpunkte fuer AGB- und Datenschutz-PDFs im Admin
- Kalender-Settings fuer gesetzliche Feiertage je Bundesland und Betriebsurlaub
- Dokumentstatusprofile fuer Projekt-, Geraete- und Buchungsanhaenge
- optionale Kundenbestaetigung fuer abgeschlossene Arbeitsbuchungen mit Druckbuchstaben-Name, geschuetztem PNG-Storage, Hash und Admin-/App-Abruf
- revisionsfaehige Zeit- und Urlaubskonten mit Einfuehrungsstichtag, Eroeffnungssaldo, jahresbezogenem Urlaubskonto-Journal, Zeitkonto-Journal, Korrektur-/Gegenbuchungen und Stichtagsprotokoll
- serverseitige Zeitgutschriften fuer bezahlte Abwesenheiten ueber `timesheets.credited_minutes` und fachliche Abwesenheitsgruende ueber `absence_reason_code`
- kumulierter Zeitkontostand ab finalisiertem Stichtag, aktuelle Monatsberechnung nur bis Standdatum und neutrale Anzeige von positivem/negativem Zeitkontostand
- Mitarbeiter sehen den hervorgehobenen Zeitkontostand in der PWA immer nur bis zum Ende des vorherigen Kalendertages in `Europe/Berlin`; der laufende Tag wird dort nicht als Minus bewertet. Admin-, Export- und Abrechnungsberechnungen behalten ihr jeweiliges Standdatum.
- Stichtagsgenerationen ueber `cutover_id` in Zeit- und Urlaubskonto-Journalen; aktive Berechnungen lesen nur die aktive finale Generation, revidierte Generationen bleiben historisch erhalten
- vollstaendige Admin-Stichtagshistorie mit finalen und revidierten Generationen, generationsbezogenen read-only Journalen und eindeutig gekennzeichneten revidierten PDF-Protokollen
- jahresbezogene Admin-Urlaubskontenansicht unter `/admin/vacation-requests` mit eingebuchtem Urlaub, vergangenem und zukuenftig genehmigtem Verbrauch, offenen Antraegen, Resturlaub und verfuegbarem Urlaub
- interne Stichtagssperren in `accounting_closures` mit `source_type = employee_account_cutover`, wirksam fuer Timesheet-Schreibschutz, aber ausgeblendet in normalen Abschlusslisten und Exporten
- editierbare ganztagige Abwesenheitszeitraeume fuer Urlaub, Krankheit und Fehlzeit mit serverseitiger Vorschau, atomarer Set-Differenz-Korrektur und einzelnen Tagesbuchungen je anrechenbarem Arbeitstag
- direkte Admin-Urlaubszeitraeume ohne kuenstlichen Mitarbeiterantrag sowie antragsgebundene Zeitraeume fuer genehmigte Urlaubsantraege
- projektbezogene Arbeitsberichte unter „Ausgeführte Arbeiten“ in App und Admin, mit Autor/Datum, idempotentem Online-Speichern und Archivierung; App-Entwuerfe bleiben benutzer-/projektbezogen lokal erhalten, bis bewusst online gespeichert wird
- Hintergrundaktualisierungen erhalten auf derselben Projektseite bestehende Formular- und Dateiauswahlknoten sowie Scrollposition; Session- und Projektwechsel invalidieren veraltete Antworten
- native Projektauswahl mit Suchfeld nach Nummer/Name auf Heute, Zeiterfassung und Projekt; genau ein Treffer wird bei neuer Eingabe lokal vorausgewaehlt, ohne Buchung. Mehrdeutige/leere Suchen und reine Hintergrundaktualisierungen aendern die Auswahl nicht; manuelle Auswahl inklusive „Nicht zugeordnet“ bleibt moeglich
- Die PWA fuehrt die serverseitige laufende Buchung, die Auswahl fuer den naechsten Check-in und das geoeffnete Projekt separat. Ansicht und Check-in-Auswahl werden benutzerbezogen gespeichert. Dateien, Arbeitsberichte und Materialentwuerfe folgen dem geoeffneten Projekt. Bestaetigter Rechteentzug setzt die Ansicht zurueck und bereinigt die betroffenen Entwuerfe.
- Geschuetzte PWA-Anfragen binden ihre lokale Benutzer-ID per `X-TimeApp-User-Id` an die authentifizierte Sitzung. Bei einem Kontowechsel in einem anderen Tab antwortet der Server mit `401 session_changed`. Neue Offline-Zeitaktionen sind dem erfassenden Konto zugeordnet.
- Material im geoeffneten Projekt kann waehrend eines laufenden Einsatzes in einem anderen Projekt dokumentiert werden. Der Server speichert beim ersten erfolgreichen Anlegen den damaligen Buchungskontext und unterscheidet projektuebergreifende Erfassung und zurueckliegendes Materialdatum. Replays behalten den Snapshot. Details stehen in `DATABASE.md`.
- Admin-Projektanlage schlaegt eine editierbare naechste Projektnummer vor: juengste Nummer mit Ziffern am Ende bestimmt Praefix und Stellenbreite, hoechster Wert dieser Serie inklusive archivierter Projekte wird erhoeht; ohne Serie Start mit `00001`, keine Reservierung beim Oeffnen

Noch nicht final umgesetzt:

- Secret-Haertung fuer weitere sensible Settings ausserhalb des SMTP-Passworts
- finales mPDF-Berichtslayout und produktionsreife Excel-Templates
- tiefere Offline-Konfliktbehandlung und vollstaendige Offline-Datei-Upload-Queue
- produktiver Restore-Apply mit explizitem Admin-Gate und Sicherheitskonzept
- fachlich finalisierte GEO-Auswertung und Datenschutz-Policy

## 7. Fachliche Festlegungen
Diese Entscheidungen gelten aktuell als gesetzt und sollen nicht ohne expliziten Grund neu aufgerollt werden:

- `Projekt` und `Baustelle` sind in Phase 1 dieselbe Entitaet.
- Fahrzeuge und Geraete sind eigene Ressourcen und keine Rollen.
- Benutzer koennen mehrere Rollen gleichzeitig haben.
- Effektive Rechte ergeben sich aus allen zugewiesenen Rollen.
- Aktive Benutzer sind nicht automatisch zeiterfassungspflichtig; `users.time_tracking_required` steuert abgeleitetes Fehlen und Fehlbuchungs-Erinnerungen, freiwilliges Buchen bleibt moeglich.
- Stammdaten werden nicht physisch geloescht, sondern archiviert.
- `timesheets` bleiben system-versioniert in MariaDB.
- Arbeitszeitlogik beruecksichtigt gesetzliche Pausen:
  - 30 Minuten bei mehr als 6 Stunden
  - 45 Minuten bei mehr als 9 Stunden
- `timesheets` decken mindestens `work`, `sick`, `vacation`, `holiday` und `absent` ab.
- Tatsaechliche Arbeitszeit und Zeitkonto-Zeitgutschrift sind getrennt: `net_minutes` bleibt geleistete Arbeitszeit, `credited_minutes` ist nur die Gutschrift fuer bezahlte Abwesenheit.
- Erholungsurlaub wird nur durch `vacation` mit `absence_reason_code = vacation_paid` verbraucht. Historische `vacation`-Zeilen ohne Reason-Code gelten kompatibel als bezahlt; `unpaid_leave` verbraucht keinen Erholungsurlaub und wird bei neuen manuellen Buchungen als `absent` gespeichert.
- Ein finalisierter Zeitkonto-Stichtag uebernimmt den Stand am Ende des Vortages; Zeiten davor veraendern den neuen kumulierten Zeitkontostand nicht.
- Stichtagsfinalisierung und Revidierung verwenden die feste Sperrreihenfolge: Mitarbeiter-Stichtagslock, globaler `accounting-timesheet-write`-Lock, erneute Vorschau/Pruefung, DB-Transaktion, Freigabe in umgekehrter Reihenfolge.
- Korrekturen an Zeit- und Urlaubskonten erfolgen ueber unveraenderliche Journalbuchungen und Gegenbuchungen, nicht durch Bearbeiten oder physisches Loeschen alter Journalzeilen.
- Journalbuchungen muessen einer aktiven Stichtagsgeneration zugeordnet sein; freie Reversal- oder Nullbuchungen sind fachlich nicht erlaubt, ausser explizit zugelassene Eroeffnungsbuchungen.
- Neue Stichtagsfinalisierungen erzeugen keine wirkungslosen Null-Journalzeilen. Bei der Revidierung werden nur offene Ursprungsbuchungen ohne bestehende Gegenbuchung verarbeitet; historische Nullzeilen bleiben unveraendert erhalten und werden uebersprungen.
- Mehrdeutige historische Journalgenerationen duerfen nicht heuristisch geraten werden. Solche Zeilen bleiben mit `cutover_id = NULL` aus aktiven Salden ausgeschlossen und werden mit `bin/inspect-time-account-generations.php` analysiert.
- Urlaubskonto-Jahreseroeffnungen werden je Mitarbeiter, Urlaubsjahr und Stichtagsgeneration idempotent gebucht. Spaetere Stammdatenaenderungen veraendern eroeffnete Jahre nicht rueckwirkend.
- Das im aktiven Stichtag gespeicherte Urlaubsjahr ist auch bei vollstaendigen Nullwerten ein verbindlicher Snapshot. Sein implizites Opening Adjustment ist `Resturlaub - Jahresanspruch - Uebertrag`; erst spaetere Urlaubsjahre werden aus den User-Vorschlagswerten explizit im Journal eroeffnet.
- Historische finale und revidierte Stichtagsgenerationen sind mit `time_accounts.view` im Admin lesbar. Gegenbuchungen werden nur fuer offene, von null verschiedene Eintraege der aktiven finalen Generation angeboten.
- Arbeit plus ganztagige Abwesenheit sowie doppelte ganztagige Abwesenheiten am selben Tag werden zentral blockiert; mehrere Arbeitsbuchungen bleiben erlaubt.
- Beim Wiederherstellen archivierter Buchungen werden Periodensperre, anrechenbarer Arbeitstag und Tageskonflikte erneut gegen den aktuellen Zustand geprueft.
- Positive rechnerische Zeitkontostaende werden neutral als positiver Zeitkontostand bezeichnet, nicht automatisch als genehmigte Ueberstunden.
- Ohne finalen Mitarbeiter-Stichtag darf die PWA keinen kumulierten Plus-/Minussaldo anzeigen. Urlaubswerte aus Stammdaten und vorhandenen Buchungen bleiben sichtbar, muessen dann aber als vorlaeufig gekennzeichnet sein.
- Fehlende Tagesbuchungen koennen fuer aktive Mitarbeiter an Werktagen als Status angezeigt werden; dieser abgeleitete Fehlend-Status erzeugt keine automatische `timesheets`-Buchung.
- Gesetzliche Feiertage und Betriebsurlaub sind Anzeige- und Pflichtlogik; sie erzeugen keine automatischen `timesheets`-Buchungen und deaktivieren abgeleitetes Fehlen bzw. Fehlbuchungs-Pushes.
- Ganztagige Admin-Abwesenheiten werden ueber `absence_periods` gruppiert. Der Kopf behaelt den gesamten Von-bis-Zeitraum; `timesheets` entstehen nur fuer positive Solltage nach `CalendarPolicyService` und `DailyTargetService`.
- Zeitraumkorrekturen arbeiten atomar als Datums-Set-Differenz: unveraenderte Tage behalten ihre Timesheet-ID, entfallene Tage werden archiviert und neue Tage eingefuegt. Bestehende Tageszeilen werden nie auf ein anderes Datum verschoben.
- Verknuepfte Tagesbuchungen und historische Zeilen mit `vacation_request_id` duerfen nicht einzeln bearbeitet, archiviert, wiederhergestellt oder per Bulk-Aktion geaendert werden. Korrekturen erfolgen am gesamten Zeitraum.
- Direkte Admin-Urlaubsbuchungen erzeugen keinen kuenstlichen Urlaubsantrag. Genehmigte Urlaubsantraege erzeugen genau einen Zeitraum mit `source = vacation_request`; freie historische Einzelbuchungen werden nicht heuristisch gruppiert.
- Abwesenheitszeitraeume verwenden die feste Sperrreihenfolge: Mitarbeiter-Abwesenheitslock `employee-absence-user-{id}`, globaler `accounting-timesheet-write`-Lock, erneute Vorschau/Pruefung, DB-Transaktion, Freigabe in umgekehrter Reihenfolge.
- Die angezeigte Zeitraumvorschau wird mit einem serverseitig neu berechneten Vorschau-Token gebunden. Speichern mit fehlender oder durch parallele Policy-/Kontodaten veralteter Vorschau wird abgewiesen und verlangt eine erneute Pruefung.
- Kalenderzeitraeume benoetigen `timesheets.manage` und zum vollstaendigen Archivieren `timesheets.archive`. Ist ihr Typ Urlaub, wird zusaetzlich `vacation_requests.manage` verlangt; Urlaubsperioden aus dem Urlaubsbereich oder aus genehmigten Antraegen werden ausschliesslich ueber `vacation_requests.manage` verwaltet.
- Neue Einzelbuchungen ueber den alten Admin-Buchungsweg sind nur noch fuer `work` erlaubt. Historische freie Abwesenheitszeilen bleiben lesbar und innerhalb ihrer Abwesenheitskategorie korrigierbar, koennen aber nicht in Arbeitszeit umgewandelt werden.
- Der Mitarbeiter eines vorhandenen Abwesenheitszeitraums ist unveraenderlich. Bei einer Fehlzuordnung wird der gesamte Zeitraum mit Pflichtbegruendung archiviert und anschliessend fuer den richtigen Mitarbeiter neu angelegt.
- Das Firmenprofil ist ein globaler Singleton-Datensatz in `company_settings`.
- SMTP-Settings liegen aktuell in MariaDB; `smtp_password` wird verschluesselt gespeichert und nutzt `SETTINGS_ENCRYPTION_KEY` bzw. `APP_SECRET` aus der Umgebung.
- GEO ist fachlich vorbereitet, aber noch nicht produktiv Teil der Zeiterfassung.
- Theme-Default ist `system`.

## 8. Datenmodell und Migrationen
Migrationen laufen ausschliesslich ueber Phinx. Rohe SQL-Dateien fuer Schemaaufbau sind zu vermeiden.

Wichtige Tabellen / Bereiche:

- `permissions`, `roles`, `role_permissions`
- `users`, `user_roles`
- `projects`, `project_memberships`, `project_files`
- `assets`, `asset_assignments`, `asset_files`
- `company_settings`
- `timesheets`
- `absence_periods`, `absence_period_change_log`
- `employee_account_cutovers`, `time_account_entries`, `vacation_account_entries`
- Compliance-2027-Tabellen `personnel_compliance_sources`, `personnel_document_types`, `personnel_document_requirements`, `employee_employment_contexts`, `employee_documents`, `employee_document_versions`, `employee_document_audit`, `employee_document_access_log`

Wichtige Migrationssaetze im Repo:

- Initialschema
- Management-Backend-Erweiterungen
- `company_settings` fuer globales Firmenprofil und Settings

Regeln:

- `timesheets` bleiben revisionssicher per MariaDB System Versioning
- Aenderungen an `timesheets` bei system versioning muessen `SET SESSION system_versioning_alter_history = KEEP` nutzen und im `finally` wieder auf `ERROR` setzen.
- Finalisierte Stichtage sperren den Altzeitraum userbezogen ueber `accounting_closures`; normale Timesheet-Aenderungen davor sind gesperrt, Korrekturen laufen ueber Journale.
- Interne Stichtagssperren muessen `source_type/source_id` setzen und duerfen in normalen Abschlusslisten und -exporten nicht als manuelle Buchhaltungsabschluesse erscheinen.
- FK-Beziehungen von Usern zu Stichtagen und Journalen muessen historienstabil bleiben; physisches User-Loeschen darf keine Zeitkonto-Historie kaskadierend entfernen.
- Rueckwirkende Arbeitszeitmodell-, Feiertagsregion- und Betriebsschliessungs-Aenderungen bei betroffenen aktiven Zeitkonten sind bis zu einem versionierten Historienmodell zu blockieren.
- Betriebsschliessungen werden fuer Tagespolicies nach zeitlicher Jahresueberlappung geladen; eine Schliessung ueber den Jahreswechsel wirkt daher in beiden Kalenderjahren.
- Archivierungsfelder sind Teil der Historien- und GoBD-Strategie
- Beziehungen und Historie duerfen durch Archivierung nicht unlesbar werden
- `timesheets.absence_period_id` gruppiert erzeugte Tageszeilen unter einem Zeitraumskopf; `absence_period_change_log` dokumentiert Anlage, Korrektur und Archivierung mit Akteur, Pflichtbegruendung sowie Vorher-/Nachher-Snapshot.
- An `absence_periods` verknuepfte Tageszeilen bleiben system-versioniert. Schemaaenderungen an ihrem FK folgen deshalb ebenfalls der `KEEP`/`ERROR`-Regel fuer `system_versioning_alter_history`.

## 9. Rollen, Rechte und Zugriffe
Das Rechtekonzept ist getrennt von der Rollendefinition modelliert.

Aktuelle Kernrechte decken unter anderem ab:

- Dashboard
- User-Verwaltung
- Rollen-Verwaltung
- Projekte ansehen/verwalten
- Dateien ansehen/hochladen/verwalten
- Assets verwalten/zuweisen
- Zeiten erfassen/verwalten
- Reports exportieren
- globale Settings verwalten
- Datenbank-Settings verwalten

Wichtige Rollen aus der aktuellen Konfiguration:

- `administrator`
- `geschaeftsfuehrung`
- `bauleiter`
- `kolonnenfuehrer`
- `mitarbeiter`
- `disposition`

## 10. Uploads, Storage und Exporte
Uploads werden geschuetzt ausserhalb des Webroots gespeichert.

Verbindliche Regeln:

- Uploads niemals in `public/` speichern
- Datei-Metadaten in der Datenbank halten
- Projekt- und Asset-Dateien logisch getrennt behandeln
- Settings-Dateien wie Logo, AGB-PDF und Datenschutz-PDF ebenfalls geschuetzt speichern
- Archivierung bedeutet auch bei Dateien keine unkontrollierte physische Loeschung
- Dateiabrufe fuer App/Admin muessen ueber geschuetzte Controller-Endpunkte laufen und duerfen Uploads nicht direkt aus `public/` ausliefern
- Dokumentstatusprofile sind globale Metadaten fuer hochgeladene Projekt-, Geraete- und Buchungsdateien; neue Uploads erhalten den aktiven Defaultstatus, archivierte Status bleiben an Altdateien sichtbar.
- Mobile Projektdateien duerfen nur fuer global berechtigte Projekt-/Dateiverwalter oder fuer Benutzer mit aktiver Projektmitgliedschaft sichtbar bzw. hochladbar sein
- JPEG-Uploads werden serverseitig anhand vorhandener EXIF-Orientation normalisiert, sofern `exif` und `gd` verfuegbar sind; andere erlaubte Bildtypen bleiben gueltige Uploads ohne erzwungene Rotation
- Backup-Import darf nur validieren, nicht automatisch anwenden; Runtime-Overrides duerfen nicht ungefragt zurueckgespielt werden und ein Restore-Apply braucht einen separaten, expliziten Auftrag.

Exportstrategie:

- CSV aktiv nutzbar
- Excel ueber PhpSpreadsheet
- PDF ueber mPDF

## 11. Settings, Theme, SMTP und GEO
Aktuell existiert ein globaler Settings-Bereich unter `/admin/settings/company`.

Er umfasst:

- Firmenstammdaten
- Logo
- AGB als Text und optionales PDF
- Datenschutztext und optionales PDF
- SMTP-Konfiguration
- SMTP-Testversand
- GEO-Feature-Flag und Hinweistext

SMTP-Passwoerter:

- duerfen nicht im Klartext an Admin-Templates, API-Antworten oder Frontends ausgegeben werden
- werden als verschluesseltes `enc:v1`-Secret in der Datenbank gespeichert
- vorhandene Legacy-Klartextwerte aus frueheren Versionen werden erst beim naechsten gezielten SMTP-Speichern verschluesselt; vor Backups nach einem Upgrade diesen Speicherschritt ausfuehren
- werden nur fuer den serverseitigen SMTP-Test entschluesselt
- benoetigen in Produktion einen stabilen `APP_SECRET` oder `SETTINGS_ENCRYPTION_KEY`, der nicht ins Repo gehoert und separat gesichert werden muss

Theme-System:

- drei Modi: `light`, `dark`, `system`
- Speicherung clientseitig ueber `localStorage`
- das Admin-Layout nutzt ein zentrales Theme-System
- neue Admin-Seiten muessen mit denselben Theme-Tokens und Mustern arbeiten

Settings-Felder:

- werden im Backend live farblich markiert
- gruene Markierung bedeutet sauber ausgefuellt
- gelbe Markierung bedeutet optional/offen
- rote Markierung bedeutet fehlend oder ungueltig

## 12. Frontend-Zielbild und weiterer Ausbau
Das mobile Frontend ist als offlinefaehige PWA vorhanden und wird kontrolliert weiter gehaertet.

Zielvorgaben:

- Mobile First
- Offline-First fuer Baustellen mit schlechter Verbindung
- lokale Zwischenspeicherung per IndexedDB ist vorhanden
- spaetere Vertiefung von Konfliktbehandlung und Datei-Synchronisation
- grosse Touch-Ziele, auch mit Handschuhen bedienbar
- hohe Kontraste fuer Sonnenlicht und Baustellenumgebung
- Theme-Mechanismus soll mit dem Backend konsistent wiederverwendet werden
- Firmenprofil, Rechtstexte und GEO-Policy sind in der App lesbar nutzbar

## 13. Wichtige Einstiegspunkte
Relevante aktuelle URLs und Schnittstellen:

- `/admin`
- `/admin/login`
- `/app`
- `/admin/settings/company`
- `/admin/settings/database`
- `/api/v1/auth/session`
- `/api/v1/app/me/day`
- `/api/v1/app/me/timesheets`
- `/api/v1/app/timesheets/sync`
- `/api/v1/system/backup/export`
- `/api/v1/system/backup/import/validate`
- `/api/v1/dashboard/overview`
- `/api/v1/projects`
- `/api/v1/settings/company`
- `/api/v1/reports/export`

Wichtige Code-Einstiegspunkte:

- `bootstrap/app.php`
- `bin/bootstrap-admin.php`
- `src/Presentation/Admin/AdminView.php`
- `config/permissions.php`
- `config/uploads.php`
- `Dockerfile`
- `docker-compose.prod.yml`
- `DEPLOY.md`
- `PROJECTS.md`
- `DATABASE.md`

## 14. Verbindliche Arbeitsregeln fuer kuenftige Agents
Vor jeder groesseren Aenderung:

- zuerst den aktuellen Repo-Stand lesen
- Routing, Doku und vorhandene Muster pruefen
- neue Arbeit an den realen Ist-Stand anpassen

Beim Implementieren:

- bestehende Entscheidungen nicht stillschweigend ueberschreiben
- Admin-Muster, Theme-Muster und Settings-Muster konsistent weiterverwenden
- Geschaeftslogik von Praesentation trennen
- PDO mit vorbereiteten Statements nutzen
- Named PDO-Placeholder innerhalb einer SQL-Query nicht mehrfach verwenden; auch bei gleichem Wert eindeutige Namen wie `:date_from` und `:date_to` nutzen, weil native PDO/MariaDB-Prepared-Statements sonst mit `SQLSTATE[HY093]` scheitern koennen.
- Migrationen nur ueber Phinx anlegen
- keine physische Loeschung fuer archivierte Stammdaten einbauen
- geschuetzte Uploads ausserhalb des Webroots halten
- neue Features moeglichst auch fuer Admin und API konsistent denken
- bei Docker-Aenderungen immer `Dockerfile`, Compose-Dateien, `.env.example`, `DEPLOY.md` und README gemeinsam pruefen
- im Dockerfile nur PHP-Extensions bauen, die im Basisimage fehlen; aktuell sind das fuer Produktion insbesondere `gd`, `pdo_mysql` und `zip`
- MariaDB-spezifische Zeitkontoablaeufe mit den Scratch-DB-Integrationstests pruefen. Fehlende DB-Verbindung oder fehlendes `CREATE DATABASE` ist ein Testfehler und kein stiller Skip; `DB_OVERRIDE_FILE` darf fuer isolierte Testprozesse auf einen separaten Override-Pfad zeigen.
- `npm run ui:test` umfasst die schnellen Browser-Smokes und den realen Zeitkonto-Workflow gegen eine automatisch erzeugte `timeapp_ui_*`-Scratch-Datenbank; fuer reine Smokes `npm run ui:test:smoke` verwenden.
- Auf diesem produktiv genutzten Container keine umfangreichen oder parallelen PHPUnit-, Browser- oder Lasttestlaeufe starten. Gleichzeitige Testlast kann CPU und RAM erschoepfen, Prozesse wegen Speichermangel beenden und auch die Codex-Verbindung unterbrechen. Beim Vorfall vom 27.11.2026 wurden Ressourcenengpaesse und wiederholte Codex-Verbindungsabbrueche beobachtet. Vollstaendige Pruefungen ausschliesslich auf GitHub CI oder einem getrennten Testsystem ausfuehren.
- Lokal nur leichte Syntax- und Quelltextpruefungen nacheinander ausfuehren. Bei Ressourcenengpaessen gezielt selbst gestartete Testprozesse und Lastgeneratoren beenden; fehlgeschlagene oder unterbrochene Testlaeufe nicht automatisch lokal erneut starten oder durch weitere parallele Laeufe ergaenzen.
- Der isolierte Realtest-Runner verwendet wegen gemeinsamer Datenbank, Testserver und veraenderlicher Fixtures genau einen Browser-Worker.

Beim Aendern von Dokumentation:

- `AGENTS.md` ist die erste Orientierung
- `PROJECTS.md` beschreibt nur noch offene Folgearbeiten
- `DATABASE.md` beschreibt das Zielbild und die fachlichen DB-Leitlinien

## 15. Was Agents nicht tun sollen
- keine alten Planungsannahmen gegen den aktuellen Code durchsetzen
- keine rohen SQL-Schemadateien statt Phinx-Migrationen einfuehren
- keine Uploads in `public/` legen
- keine Stammdaten physisch loeschen, wenn Archivierung vorgesehen ist
- keine neue Parallelarchitektur erfinden, solange der bestehende Monolith mit Admin und API gemeinsam weitergefuehrt wird
- das Frontend nicht als bereits fertig oder verbindlich vorhanden behandeln
- keine bereits im `php:8.2-apache` enthaltenen Core-Extensions wie `dom`, `xmlreader`, `xmlwriter`, `SimpleXML`, `curl`, `fileinfo` oder `mbstring` im Dockerfile erneut kompilieren

## 16. Offene Prioritaeten
Die naechsten wahrscheinlichen Arbeitsbereiche sind:
Die vollstaendige offene Aufgabenliste steht in `PROJECTS.md`.

- Secret-Haertung fuer weitere sensible Settings
- Restore-Apply-Konzept nach bestehendem Validate-Dry-Run
- produktionsreife Exportlayouts
- Versionshistorie und Archivierungsstrategie fuer Settings-Dateien
- tiefere Offline-Sync-Konfliktbehandlung und vollstaendige Offline-Datei-Upload-Queue
- historische Arbeitszeitmodellwechsel mit zeitlich gueltigen Wochen-/Monatsmodellen
- spaetere GEO-Auswertung und Datenschutzfinalisierung

## 17. Kurzfazit fuer neue Laeufe

- Lohnvorbereitung ist mit `PAYROLL_PREPARATION_ENABLED=false` standardmäßig deaktiviert. Monatsbasis aus Nettoarbeit, gespeicherten Abwesenheitsgutschriften, effektivem Soll und Journal; Kernzeit bleibt separate Vorschau. Finanzielle Bewegungen entstehen erst nach externer Bestätigung. Neue Payroll-Systemtypen und deren Gegenbuchungen sind an unveränderliche `payroll_revisions` und die aktive Stichtagsgeneration gebunden. Sperrfolge: Mitarbeiter-Stichtag, Accounting-Lock, erneute Prüfung, DB-Transaktion. Historische Nachweise bleiben geschützt lesbar. Details stehen in [Abrechnungsdokumente](ACCOUNTING_DOCUMENTS.md) und [Bedienung](docs/LOHNVORBEREITUNG_BEDIENUNG.md).

- Erweiterte Abrechnungsdokumente enthalten datierte Urlaubskonten, Krankheit und zugeordnete Kernarbeitszeiten. Neue Abschlüsse speichern `document_summary_json`; historische Abschlüsse werden nicht live ergänzt. Persönliche Jahreskonten bleiben aus Projektdateien ausgeschlossen. Details in [Abrechnungsdokumente](ACCOUNTING_DOCUMENTS.md).

- Optionale Arbeitszeitfenster: `WORK_TIME_WINDOWS_ENABLED=false` plus zeitlich gueltige Mitarbeiterzuordnung; Anrechnung bleibt separate Vorschau. Anwesenheit und Endvorschlaege sind keine echten Stempelungen. Details stehen in `WORK_TIME_WINDOWS.md`.
- Im automatischen Modus setzt der Minutenworker das gebuchte Arbeitsende am Ende der zugeordneten Kernarbeitszeit. Abschluss, Systemnachweis und Push-Auftrag entstehen atomar. Für weitere Arbeit stempelt der Mitarbeiter neu. Die App-Sitzung bleibt dabei gültig.
- Überschneidungen zwischen Arbeitsbuchungen eines Mitarbeiters werden projektübergreifend und über Mitternacht unter dem zentralen Schreiblock geprüft. Historische Konfliktbuchungen bleiben zur Korrektur sichtbar. Die Summen weisen den Konflikt aus und neue Abschlüsse bleiben bis zur Klärung gesperrt.
- Rueckwirkende Fensterzuordnungen brauchen begruendete und bestaetigte Auswirkungsvorschau. Ueberlappungen werden ausdruecklich ersetzt. Historische Zuordnungen bleiben im Audit und neue Live-Ereignisse sind fuer bereits begonnene Einsaetze gesperrt.
- Eigenstaendige Pausenmodelle unter `/admin/work-time#pausenmodelle` starten bewusst und datiert. Der Buchungssnapshot haelt die effektive Regelversion fest. Dokumentierte Pausen sind additiv. Pflichtminuten und gespeicherte Legacy-Abzuege werden separat von tatsaechlicher Pausendauer ausgewiesen.
- Der explizite Modus `automatic` fuehrt einen separaten `modelled_break_minutes`-Anteil. Tagesneuberechnungen muessen ueber `TimesheetPauseService::recalculateAutomaticDay` unter Accounting-Lock/Transaktion erfolgen. Keine kuenstlichen Pausenintervalle erzeugen; Details und Schutzregeln stehen in `AUTOMATIC_PAUSES.md`.
- WorkTime-Hardening: Minutenworker verarbeitet eine persistente, triggerbasierte Revisionswarteschlange in begrenzten Batches; keinen historischen Vollabgleich im normalen Lauf wiedereinfuehren. Vollabgleich nur explizit per `--full-reconcile`. Zuordnungen halten Mitarbeiter-Zuordnungslock vor Accounting-Lock vor DB-Transaktion. Versand-I/O liegt ausserhalb des Accounting-Locks. Unklare Versandzustaende werden nicht wiederholt; Providerannahme ist keine Geraetezustellung. Pausennachtraege dokumentieren nur belegte Intervalle und respektieren Signaturen/Abschluesse. Pruefnachweise: `WORK_TIME_HARDENING_RC.md`.
- Pausennachweise: `TimesheetPauseEvidenceGuard` schuetzt Auditmarker und `admin_evidence` unabhaengig vom Featureflag vor aelteren Zeit-/Pausenschreibwegen. Pruefung vor Writes unter Accounting-Lock/Transaktion; void-Callbacks nie per Null-Coalescing erneut ausfuehren.
- Projektstammdaten besitzen einen Dirty-Guard fuer Fremdaktionen und explizites Save/Discard; es gibt keinen belegten regelmaessigen Admin-Reload. Materialentwuerfe nutzen benutzer-/projektbezogenen IndexedDB-Cache und stabile Anfrage-IDs; Logout und bestaetigter Berechtigungsentzug bereinigen Entwuerfe. `npm run ui:test:webkit` ergaenzt die Chromiumgruppen gezielt. Details: `WORK_TIME_PAUSE_FORM_STABILITY.md`.
- Compliance 2027 Phase 1 fuehrt einen versionierten Seeding-Katalog und ein additives Personalunterlagen-Schema ein. Jede Startregel erfordert `manual_review`. `personnel_documents.*` und `personnel_compliance.manage` sind eigene Rechte, standardmaessig nur fuer die Systemrolle `administrator`. Das allgemeine Systembackup exportiert den Katalog und leere private Tabellen. Dateioperationen, Admin-/App-/API-Zugriff und Aufbewahrungsbetrieb fuer echte Unterlagen folgen erst nach fachlicher und datenschutzrechtlicher Abnahme. Details in [Anforderungsmatrix](docs/COMPLIANCE_2027_REQUIREMENTS.md), [Datenmodell](docs/COMPLIANCE_2027_DATA_MODEL.md) und [Phase-2-Backlog](docs/COMPLIANCE_2027_PHASE2_BACKLOG.md).
- Compliance-Hardening sperrt direkte Loeschungen von Personalaktenhistorie und Dokumentkoepfen sowie Aenderungen historischer Zuordnungen. Die Phinx-Grenze `20261118202500` schuetzt den veroeffentlichten Katalog auch waehrend eines unterbrochenen Hardening-Upgrades. Manifestformat 2 kennzeichnet belegte Sicherungsausschluesse. Bei Format 1 bleibt ein Teil der urspruenglichen Abdeckung unbekannt. Details und Tests stehen im [Hardening-Bericht](docs/COMPLIANCE_2027_HARDENING_REPORT.md).
- Compliance Phase 2A hat interne Dienste fuer Beschaeftigungsrevisionen, Dokumentmetadaten, nummerierte Versionen, Audit und Auftragswiederholung. Die Fachrechte erfordern explizite DB-Zuweisung und Mitarbeiterbereich. `personnel_documents.delegate` schuetzt die bestehende Rollen- und Benutzerverwaltung vor Rechteausweitung. Browser-Sitzungen sind an den Datenbank-Endpunkt gebunden. Metadaten liefern `evidence_verified=false`. Private Dateioperationen und Personalakten-Routen folgen in spaeteren Phasen. Details in der [Phase-2A-Implementierung](docs/COMPLIANCE_2027_PHASE2A_IMPLEMENTATION.md).
- Compliance Phase 2B haelt wirksame Beschaeftigungsabschnitte bei datierten Wechseln fest und auditiert den Mitarbeiterbezug. Interne Dateioperationen laufen ausschliesslich im expliziten CLI-Testmodus gegen Scratch-Datenbanken. Der private Speicher verwendet Quarantaene, ClamAV und libsodium Secretstream. Endgueltige Objekte werden durch Recovery nur geprueft und gemeldet. Fuer ein getrenntes verschluesseltes Backup und den Scratch-Restore gilt ein separater Betriebszugang. Details in der [Phase-2B-Implementierung](docs/COMPLIANCE_2027_PHASE2B_IMPLEMENTATION.md).
- Compliance Phase 2C stellt die Admin-Personalakte nur im isolierten synthetischen HTTP-Testmodus bereit. Der Gate prueft Loopback-PHP-Testserver, private Fixture-Datei, Socket-only-MariaDB, exaktes Scratch-Schema und dessen eigene Datenbankkennung. POSTs pruefen sitzungs- und akteurgebundenes CSRF. Dateifunktionen verwenden den Phase-2B-Speicher. Manueller Sichtungsnachweis wird an eine unveraenderliche Dateiversion gebunden. Signatur und rechtliche Freigabe bleiben ungeklärt. Details in der [Phase-2C-Implementierung](docs/COMPLIANCE_2027_PHASE2C_IMPLEMENTATION.md).
- Der gemeinsame Phase-2C-Scannertest haelt ClamAV-Konfiguration, Signaturen und Socket in einem privaten `/tmp/timeapp-personnel-clamd-<id>`-Verzeichnis innerhalb des Ubuntu-AppArmor-Profils. Datenbank, Schluessel und Dokument-Fixtures bleiben getrennt unter `/var/tmp`. Die CI laedt bei Fehlern nur bereinigte Statusmeldungen hoch. Details in [DEPLOY.md](DEPLOY.md).
Wenn ein neuer Agentenlauf startet, gilt:

- Das Backend-Grundgeruest und die MVP-nahe mobile PWA sind bereits vorhanden.
- Settings, Theme, CRUD, Uploads, Push, GEO-Erfassung, Historie und DB-/Admin-Basis existieren schon.
- Der naechste grosse Schritt ist nicht mehr das Grundgeruest, sondern sichere Haertung, Restore-Konzept, Exportreife und kontrollierter Ausbau.
- Vor jeder neuen Umsetzung muessen `AGENTS.md`, `PROJECTS.md`, `DATABASE.md` und `bootstrap/app.php` gemeinsam gegen den aktuellen Stand gelesen werden.
- Nach Beendigung einer Arbeitsanweisung, einen Ui-Agent sowie einen Workflow-Agent und einen Code-Review der Änderungen laufen lassen. Findings oder Probleme bitte direkt Fixen/beheben.
