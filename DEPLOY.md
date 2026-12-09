# Produktions-Deploy auf einem Ionos VPS

Arbeitszeitfenster werden standardmaessig mit `WORK_TIME_WINDOWS_ENABLED=false`
ausgeliefert. Zusaetzlich ist eine kuenftige Zuordnung pro Mitarbeiter erforderlich.
`timeapp-worktime-scheduler` fuehrt den separaten Worker minuetlich aus; das
bisherige Push-Reminder-Intervall bleibt erhalten. Dry-Run, Betriebsgrenzen und
gesonderte fachliche Freigabe: [WORK_TIME_WINDOWS.md](WORK_TIME_WINDOWS.md).

Für automatische Check-outs zuerst die Migration
`20261126120000` anwenden und den Minutenworker mit aktivierten
Arbeitszeitfenstern betreiben. Die Mitarbeiter-PWA benötigt für die
Benachrichtigung ein aktives Push-Abonnement.

Erweiterte Abrechnungsdokumente benötigen die additive Migration
`20261127120000` für gespeicherte Urlaubs-, Krankheits- und Arbeitszeitnachweise.
Vor neuen Festschreibungen die Migration mit dem bestehenden Phinx-Betriebszugang
anwenden. Alte Abschlüsse bleiben unverändert. Die Migration ist ausschließlich
vorwärts ausführbar und sperrt einen automatischen Schema-Rollback. Felddefinitionen
stehen in [ACCOUNTING_DOCUMENTS.md](ACCOUNTING_DOCUMENTS.md).

Umfangreiche PHPUnit-, Browser- und Lasttestlaeufe ausschliesslich auf GitHub CI
oder einem getrennten Testsystem ausfuehren. Auf dem produktiv genutzten Container
keine umfangreichen oder parallelen Testlaeufe und keine zusaetzlichen
Browser-Testdienste starten. Gleichzeitige Testlast kann CPU und Arbeitsspeicher
erschoepfen, Prozesse wegen Speichermangel beenden und auch die Codex-Verbindung
unterbrechen. Beim Vorfall vom 27.11.2026 wurden Ressourcenengpaesse und wiederholte
Codex-Verbindungsabbrueche beobachtet.

Lokal nur leichte Syntax- und Quelltextpruefungen nacheinander ausfuehren. Bei
Ressourcenengpaessen gezielt selbst gestartete Testprozesse und Lastgeneratoren
beenden; fehlgeschlagene oder unterbrochene Testlaeufe nicht automatisch lokal
wiederholen oder durch weitere parallele Laeufe ergaenzen. Der isolierte
Realtest-Runner arbeitet mit genau einem Browser-Worker, weil seine Ablaeufe eine
gemeinsame Datenbank, einen Testserver und veraenderliche Fixtures verwenden.

Die isolierten PHP-HTTP-Testserver laufen mit deaktiviertem JIT und weiter
aktiviertem OPcache, passend zur nativen Laufzeit. Der CI-Helfer `setup-php`
konfiguriert sonst einen JIT-Puffer auch für `cli-server`. Bereinigte
Exportdiagnosen sind auf den expliziten Testmodus und `timeapp_ui_*`-Datenbanken
begrenzt; sie enthalten feste Verarbeitungsstufen und Speicherwerte.

Diese Anleitung beschreibt den Docker-Compose-Betrieb fuer die TimeApp hinter
einem Reverse Proxy. Sie enthaelt nur Platzhalter und keine produktiven Secrets.

## Voraussetzungen

- Docker Engine und Docker Compose Plugin sind installiert.
- `curl` ist auf dem Host fuer Smoke-Checks verfuegbar.
- Das Repository liegt auf dem VPS, z. B. unter `/opt/timeapp`.
- Ein Reverse Proxy wie Traefik, Nginx Proxy Manager, Caddy oder ein eigener
  Nginx/Apache-Proxy terminiert TLS.
- Das externe Docker-Netz fuer den Proxy existiert. Standardname: `proxy`.

Proxy-Netz einmalig anlegen, falls es noch nicht existiert:

```bash
docker network create proxy
```

## `.env` vorbereiten

```bash
cp .env.example .env
```

Mindestens diese Werte produktiv setzen:

```bash
APP_URL=https://zeiterfassung.example.de
APP_SECRET=BITTE_LANG_UND_ZUFAELLIG_SETZEN
DOCKER_DB_PASSWORD=BITTE_LANG_UND_ZUFAELLIG_SETZEN
DOCKER_DB_ROOT_PASSWORD=BITTE_ANDERS_UND_ZUFAELLIG_SETZEN
PUSH_VAPID_SUBJECT=mailto:admin@example.de
```

`APP_SECRET` wird fuer verschluesselte Settings-Secrets verwendet, sofern kein
dedizierter `SETTINGS_ENCRYPTION_KEY` gesetzt ist. Fuer beide Werte gilt: nicht
committen, getrennt sichern und nach einem Restore wieder identisch setzen,
damit gespeicherte SMTP-Secrets entschluesselt werden koennen.

Die produktive `.env` schuetzen:

```bash
chmod 600 .env
```

Nur vertrauenswuerdige Administratoren sollten Zugriff auf Docker bzw. die
Docker-Gruppe haben. Compose-Environment-Werte sind fuer Docker-Administratoren
sichtbar; Ausgaben von `docker compose config` deshalb nicht in Tickets oder
Logs kopieren.

VAPID-Keys fuer Browser-Push erzeugen:

```bash
docker compose -f docker-compose.prod.yml --env-file .env build timeapp-web
docker compose -f docker-compose.prod.yml --env-file .env run --rm --no-deps timeapp-web php bin/generate-vapid-keys.php
```

Die ausgegebenen Werte als `PUSH_VAPID_PUBLIC_KEY` und
`PUSH_VAPID_PRIVATE_KEY` in `.env` eintragen.

## Pre-Deploy-Checks

Vor einem produktiven Build sollten die lokalen Tests gruen sein:

```bash
composer validate --strict
composer check-platform-reqs --no-interaction
COMPOSER_ALLOW_SUPERUSER=1 composer test
docker compose -f docker-compose.prod.yml --env-file .env config >/dev/null
```

## Dockerfile-Hinweis

Das Image basiert auf `php:8.2-apache`. Dieses Basisimage bringt mehrere
Core-Extensions bereits mit, darunter `dom`, `SimpleXML`, `xml`, `xmlreader`,
`xmlwriter`, `fileinfo`, `curl`, `mbstring` und `json`. Diese Extensions nicht
erneut im Dockerfile kompilieren, weil das bei XML/DOM zu Build-Fehlern wie
`fatal error: ext/dom/dom_ce.h: No such file or directory` fuehren kann.

Das Dockerfile baut aktuell nur die fehlenden Extensions `gd` (inklusive JPEG-,
PNG- und WebP-Unterstuetzung), `pdo_mysql` und `zip`.

## Start

```bash
docker compose -f docker-compose.prod.yml --env-file .env config >/dev/null
docker compose -f docker-compose.prod.yml --env-file .env build
docker compose -f docker-compose.prod.yml --env-file .env up -d
```

Die Dienste heissen:

- `timeapp-web`: Apache/PHP-App, im Proxy-Netz und auf `127.0.0.1:${APP_PORT}`
- `timeapp-db`: MariaDB im privaten internen DB-Netz, ohne oeffentliche Ports
- `timeapp-scheduler`: Push-Reminder-Loop mit Zugriff auf DB und Storage

Persistente Volumes:

- `timeapp_timeapp-db-data`
- `timeapp_timeapp-storage`

Upload-Grenzen:

- Im Docker-Image setzt `docker/php/custom.ini` `upload_max_filesize=32M` und
  `post_max_size=40M`.
- `UPLOAD_MAX_FILESIZE` muss dazu passen; Standard in `.env.example` und Compose
  ist `33554432` Byte.
- Bei nativen Apache/PHP-Installationen ausserhalb von Docker muessen diese
  PHP-INI-Werte separat in der Apache-SAPI gesetzt und Apache neu geladen
  werden, sonst greifen oft die PHP-Defaults `2M`/`8M` und Handyfotos werden vor
  der Anwendung abgelehnt.

## Erstsetup und Updates

Die Lohnvorbereitung verwendet `PAYROLL_PREPARATION_ENABLED=false` als
Standard. Vor einer separaten Freigabe den geschützten Datenbanksicherungspunkt
prüfen, die additive Phinx-Migration `20261209100000` anwenden und die
Lohnrechte ausdrücklich an zuständige Rollen vergeben. Den neuen Ablauf zuerst
mit synthetischen Konten in der Testumgebung abnehmen. Mit ausgeschaltetem Flag
bleiben bereits bestätigte Nachweise für Berechtigte lesbar. Ein Schema-Rücklauf
ist gesperrt. Systembackups mit Lohnhistorie benötigen zusätzlich
`payroll.view`, `time_accounts.view` und `reports.accounting.export`.

Fuer wiederkehrende Updates ist `bin/update-prod.sh` der Standardpfad. Das
Skript validiert Compose, baut das Image, stellt den Datenbankdienst bereit,
fuehrt Migrationen und den idempotenten Referenz-Seeder mit dem neuen Web-Image
aus, prueft danach kritische Schema- und Rechte-Backfills und startet erst dann
den aktualisierten Stack. Anschliessend prueft es den Push-Scheduler per
Dry-Run:

```bash
bin/update-prod.sh
```

Dieser Docker-Pfad fuehrt `vendor/bin/phinx migrate -c phinx.php` und den
`InitialReferenceSeeder` automatisch aus. Neue Felder, Tabellen und Rechte
werden dadurch beim Update nachgezogen.

Nuetzliche Varianten:

```bash
bin/update-prod.sh --no-build
bin/update-prod.sh --skip-migrations
bin/update-prod.sh --skip-seed
bin/update-prod.sh --skip-migrations --skip-seed
```

Die `--skip-*` Optionen sind fuer Diagnose- und Wiederholungsläufe gedacht. Die
abschliessende Post-Update-Pruefung laeuft trotzdem und bricht ab, wenn fuer den
ausgerollten Code notwendige Migrationen oder Referenzdaten fehlen.

Bei nativen Apache/PHP-Installationen ohne Docker ist `bin/update-native.sh`
der entsprechende Standardpfad nach einem Code-Update:

```bash
bin/update-native.sh
```

Das Script fuehrt Composer-Install, Phinx-Migrationen, den idempotenten
Referenz-Seeder und die Post-Update-Pruefung direkt im Repository aus.

Die Einzelschritte bleiben fuer Erstsetup und Fehlerdiagnose verfuegbar. Phinx
laedt dabei die `.env` ueber `phinx.php`, damit Migrationen, Seeder und
Post-Update-Pruefung dieselbe Datenbankkonfiguration verwenden.

Native Einzelschritte:

```bash
composer install --no-dev --optimize-autoloader
vendor/bin/phinx migrate -c phinx.php
vendor/bin/phinx seed:run -c phinx.php -s InitialReferenceSeeder
php bin/verify-update.php
```

Docker-Einzelschritte:

Migrationen manuell ausfuehren:

```bash
docker compose -f docker-compose.prod.yml --env-file .env exec -T timeapp-web vendor/bin/phinx migrate -c phinx.php
```

Referenzdaten manuell einspielen. Der Seeder ist idempotent und darf mehrfach
laufen; ein Lauf reicht im Normalfall aus:

```bash
docker compose -f docker-compose.prod.yml --env-file .env exec -T timeapp-web vendor/bin/phinx seed:run -c phinx.php -s InitialReferenceSeeder
```

Post-Update-Pruefung manuell ausfuehren:

```bash
docker compose -f docker-compose.prod.yml --env-file .env exec -T timeapp-web php bin/verify-update.php
```

Ersten Administrator anlegen:

```bash
docker compose -f docker-compose.prod.yml --env-file .env exec timeapp-web php bin/bootstrap-admin.php --email=admin@example.de --password='BITTE_SICHER_SETZEN' --first-name=Admin --last-name=Benutzer
```

Push-Scheduler pruefen:

```bash
docker compose -f docker-compose.prod.yml --env-file .env exec -T timeapp-web php bin/send-push-reminders.php --dry-run
docker compose -f docker-compose.prod.yml --env-file .env exec -T timeapp-web php bin/send-personnel-event-reminders.php --dry-run
```

## PHP-Sicherheitsupdates

PHP-Sicherheitsupdates sind ein eigener Betriebsschritt. `bin/update-native.sh`
aktualisiert die Anwendung, installiert aber keine PHP-Systempakete.

Die Luecken CVE-2026-109618 und CVE-2026-109619 sind fuer Debian 12 ab
`8.2.35-1~deb12u1` korrigiert. Massgeblich sind der
[Debian-Sicherheitsstatus](https://security-tracker.debian.org/tracker/DLA-4848-1)
und der [PHP-Sicherheitshinweis vom 21.10.2026](https://www.php.net/archive/2026.php#2026-10-21-5).
Reine INI-Aenderungen schliessen diese Luecken nicht vollstaendig.

Bei der nativen Debian-12-Installation alle installierten PHP-8.2-Pakete aus
dem signierten `bookworm-security`-Repository aktualisieren. Fuer die hier
verwendete Apache/mod_php-Installation als root:

```bash
apt-get update
apt-get --simulate --only-upgrade install \
  php8.2 libapache2-mod-php8.2 php8.2-cli php8.2-common php8.2-curl \
  php8.2-gd php8.2-intl php8.2-mbstring php8.2-mysql php8.2-opcache \
  php8.2-readline php8.2-xml php8.2-zip
apt-get --only-upgrade install \
  php8.2 libapache2-mod-php8.2 php8.2-cli php8.2-common php8.2-curl \
  php8.2-gd php8.2-intl php8.2-mbstring php8.2-mysql php8.2-opcache \
  php8.2-readline php8.2-xml php8.2-zip
apache2ctl configtest
systemctl restart apache2
systemctl is-active apache2
php -v
```

Vorher die PHP-/Apache-Konfiguration sichern und den simulierten Paketplan
pruefen. Zusaetzlich installierte PHP-Pakete bzw. SAPIs ebenfalls
aktualisieren und deren Dienste neu starten. Ein vollstaendiger Apache-Neustart
ist bei mod_php notwendig: Ein blosses Reload kann das alte Modul im Speicher
behalten. `php -v` belegt nur die CLI-Version. Fuer den Abschluss auch die
Version im echten Webprozess ueber einen kurzzeitig angelegten, ausschliesslich
lokal abrufbaren Versionscheck pruefen und diesen sofort wieder entfernen.
Kein oeffentliches `phpinfo()` bereitstellen. Alte Worker duerfen danach nicht
weiterlaufen; Login, `/app` und API-Zugriffsschutz anschliessend pruefen.

Im Docker-Betrieb das Basisimage vor dem Neubau aktualisieren und Webdienst
sowie Scheduler aus dem neuen Image neu erstellen:

```bash
docker compose -f docker-compose.prod.yml --env-file .env build --pull timeapp-web
docker compose -f docker-compose.prod.yml --env-file .env up -d --no-build --force-recreate timeapp-web timeapp-scheduler timeapp-worktime-scheduler
docker compose -f docker-compose.prod.yml --env-file .env exec -T timeapp-web php -v
docker compose -f docker-compose.prod.yml --env-file .env exec -T timeapp-scheduler php -v
docker compose -f docker-compose.prod.yml --env-file .env exec -T timeapp-worktime-scheduler php -v
```

Auch dort die tatsaechlich laufende PHP-Version pruefen; der bewegliche Tag
`php:8.2-apache` allein belegt keinen installierten Sicherheitsfix.

Am 23.10.2026 wurden auf der nativen Installation alle 13 installierten
PHP-8.2-Pakete von `8.2.31-1~deb12u1` auf `8.2.35-1~deb12u1` aktualisiert.
Der zuvor noch geladene Webprozess meldete PHP 8.2.30; nach vollstaendigem
Neustart meldeten 20 lokale HTTP-Pruefungen PHP 8.2.35 mit `apache2handler`.
Alle alten Apache-Prozesse waren beendet und alle neuen Prozesse verwendeten
die installierte Moduldatei. Dieser Befund gilt fuer diesen Server und diesen
Pruefzeitpunkt; separat betriebene Dockerhosts wurden dabei nicht aktualisiert.

## Smoke-Checks

```bash
curl -I http://127.0.0.1:${APP_PORT:-18080}/app
curl -I http://127.0.0.1:${APP_PORT:-18080}/admin/login
docker compose -f docker-compose.prod.yml --env-file .env logs --tail=100 timeapp-web
docker compose -f docker-compose.prod.yml --env-file .env logs --tail=100 timeapp-db
docker compose -f docker-compose.prod.yml --env-file .env logs --tail=100 timeapp-scheduler
```

Das Repo-Skript fuehrt standardmaessig nur read-only Checks aus:

```bash
bin/deploy-prod-check.sh
```

Migrationen und den idempotenten Seeder fuehrt es nur mit explizitem Apply-Gate
aus:

```bash
bin/deploy-prod-check.sh --apply
```

## PK-WS Connect (optional)

TimeApp kann technische Prüfsignale an den PK-WS System Monitor melden.
Der separate Connect-Client wird je Installation ausdrücklich gekoppelt und
aktiviert. Er fragt das vorhandene `/app/login` ohne Anmeldung ab und prüft die
TimeApp-Seitenstruktur. Der reguläre Arbeitszeitjob hinterlegt in einem privaten
Nachweisordner das Ergebnis von `SELECT 1` und den Zustand seines Arbeitszyklus.
Ein erfolgreicher leerer Zyklus zählt ebenfalls. Dry-Runs und Wartungsläufe
schreiben keine Nachweise. Sind Arbeitszeitfenster deaktiviert, bleibt ihr
Arbeitszeitworker `not_applicable`, während ein frischer regulärer Lauf den
Scheduler bestätigt. Nachweise älter als 180 Sekunden ergeben eine Warnung.

Reguläre Erinnerungsjobs erfassen nur Zeitpunkt und technischen Zustand.
Setzen Sie `TIMEAPP_CONNECT_REMINDER_WORKERS` auf `push`, `personnel`,
`push,personnel` oder bei deaktivierten Erinnerungen auf `disabled`.
Der Push-Nachweis altert nach 900 Sekunden, der Personal-Nachweis nach
48 Stunden. Für deaktivierte Arbeitszeitfenster oder Erinnerungen bestätigen
Sie die zugehörigen Prüffelder bei der Monitor-Registrierung als `not_applicable`.
Das Overlay gibt dem optionalen regulären Push-Job den bisherigen
Nachweisordner. Ein separat geplanter Personal-Erinnerungsjob benötigt
denselben Ordner und `TIMEAPP_CONNECT_WORKER_STATUS_DIR`.

### Docker

1. Bauen Sie das gemeinsame Image aus dem Firmware-Stand mit dem
   produktübergreifenden Client. Führen Sie im Firmware-Checkout
   `docker build -f deploy/pkws-connect/Dockerfile -t pkws-connect-product:1 .`
   aus oder stellen Sie dasselbe geprüfte Image lokal bereit.
2. Richten Sie je TimeApp-Instanz zwei getrennte Pfade außerhalb des Webroots
   und des App-Volumes ein. Der Zustandsordner gehört der UID/GID
   `10001:10001` mit Modus `0700`. Den Nachweisordner stellen Sie für den
   standardmäßig als Root gestarteten Docker-Arbeitszeitworker mit Besitzer
   `root:10001` und Modus `2750` bereit. Der Connect-Client hat darauf
   nur Lesezugriff. Setzen Sie `TIMEAPP_CONNECT_STATE_HOST_DIR`,
   `TIMEAPP_CONNECT_WORKER_STATUS_HOST_DIR` und die feste HTTPS-Empfängeradresse
   `PKWS_CONNECT_CLIENT_RECEIVER_URL` in der lokalen Compose-Umgebung.
3. Registrieren Sie die Installation am Empfänger als **TimeApp** und
   übernehmen Sie Installations-ID, Umgebung und Intervall. Legen Sie den
   einmaligen Kopplungscode außerhalb des Webroots und der Compose-Umgebung
   in eine eigene Datei mit Modus `0400` und Besitzer `10001:10001`. Nutzen
   Sie für den einmaligen Pairing-Aufruf nur den Dateipfad.
4. Prüfen Sie die zusammengeführte Compose-Konfiguration. Die Ergänzung bindet
   den Webdienst an ein internes Prüfnetz und gibt dem Arbeitszeitworker seinen
   Nachweisordner. Planen Sie die nötige Neuerstellung dieser beiden Container
   in Ihrem Entwicklungsfenster ein. Das Prüfnetz verbindet Webdienst und
   Connect-Client. Meldungen laufen über das getrennte Ausgangsnetz und
   verwenden den individuellen Installationsschlüssel.

```bash
connect_compose() {
    docker compose -f docker-compose.prod.yml -f docker-compose.connect.yml --profile connect-client "$@"
}
connect_compose config --quiet
connect_compose up -d timeapp-web timeapp-worktime-scheduler
connect_compose run --rm --no-deps \
  -e PKWS_CONNECT_CLIENT_PAIRING_CODE_FILE=/run/pkws-connect-pairing-code \
  -v /run/timeapp-connect/pairing-code:/run/pkws-connect-pairing-code:ro \
  timeapp-connect pair "$installation_id" test 60
connect_compose run --rm --no-deps timeapp-connect status
connect_compose run --rm --no-deps timeapp-connect enable
connect_compose up -d --no-deps timeapp-connect
```

Ersetzen Sie die Installations-ID, Umgebung und das Intervall durch die Werte
aus dem Instanzregister. Entfernen Sie die lokale Code-Datei nach der
Kopplung. Bestätigen Sie im System Monitor den ersten Heartbeat. Falls die
Auslieferung die tatsächliche Git-Quellrevision des laufenden App-Builds
belegt, kann sie `revision` im Nachweisordner hinterlegen. Die Datei muss
`root` gehören, Modus `0444` haben und genau den vollständigen
kleingeschriebenen Git-SHA mit abschließendem LF enthalten. Ohne diesen
Nachweis meldet der Client **Unbekannt**.

Stoppen Sie zuerst den laufenden Dienst und schalten Sie danach den Versand
im lokalen Zustand aus. Prüfen Sie den Zustand vor einem späteren Start.

```bash
connect_compose stop timeapp-connect
connect_compose run --rm --no-deps timeapp-connect disable
connect_compose run --rm --no-deps timeapp-connect status
```

Mit `forget` trennen Sie optional die lokale Kopplung. Der Betreiber kann den
Zugang im System Monitor widerrufen.

### Native Installation

Der gemeinsame CLI-Client läuft getrennt von Apache unter einem eigenen
Dienstkonto. Hinterlegen Sie in einer privaten Dienstumgebung
`PKWS_CONNECT_PRODUCT=timeapp`, die feste HTTPS-Empfängeradresse
`PKWS_CONNECT_CLIENT_RECEIVER_URL`, `PKWS_CONNECT_CLIENT_STATE_DIR` (privater
Ordner des Dienstkontos mit Modus `0700`) und den absoluten, für das Konto
lesbaren Pfad `PKWS_CONNECT_PRODUCT_HEALTH_FILE` zu `ops/connect/probe.php`.
Setzen Sie `TIMEAPP_CONNECT_APP_ORIGIN` auf die lokale TimeApp-Origin am
Loopback-Listener, z. B. `http://127.0.0.1:18080`. Verwenden Sie die Basis
ohne Pfad. Der Prüfer akzeptiert auch `[::1]`.

Führen Sie `php /opt/pkws-connect/tools/pkws-connect-product.php pair "$installation_id" test 60`
mit denselben Variablen und der kurzlebigen Datei
`PKWS_CONNECT_CLIENT_PAIRING_CODE_FILE` aus. Die Datei muss dem Dienstkonto
gehören. Aktivieren Sie anschließend über `enable`. Ein eigener Job ruft
`php /opt/pkws-connect/tools/pkws-connect-product.php tick` regelmäßig auf,
etwa alle 30 Sekunden per Service-Timer. Der Client entscheidet, wann ein
Heartbeat fällig ist. Pausieren Sie zum Abschalten zuerst den Timer, warten
Sie einen laufenden Aufruf ab und führen Sie dann `disable` und `status` aus.

Für den optionalen Arbeitszeitworker-Nachweis setzen Sie
`TIMEAPP_CONNECT_WORKER_STATUS_DIR` im regulären Arbeitszeitworker und im
Connect-Job. Der Ordner gehört dem Arbeitszeitworker und der Gruppe des
Connect-Jobs, hat Modus `2750` und liegt getrennt von App, Webroot und
Client-Zustand. Der Worker schreibt den Nachweis atomar. Optional kann
`PKWS_CONNECT_PRODUCT_REVISION_FILE` auf die attestierte Revision in einem
eigenen, root-eigenen Ordner zeigen.

Der leichte synthetische Prüftest verwendet einen lokalen HTTP-Fixture-Server
und temporäre Nachweise. Führen Sie `node --test tests/Support/pkws-connect-probe.test.mjs`
mit verfügbarem PHP 8.2 oder neuer samt cURL aus.

## Freigegebene Zeiten an die WaWi (Phase 2A)

Die Zeitübertragung verwendet einen eigenen Fachzugang. Vor der Aktivierung
müssen Mandant, TimeApp-Quelle und die WaWi-Zuordnungen für Kunden, Projekte
und Aufträge im WaWi-Empfänger eingerichtet sein. Verwenden Sie die Kennung
einer Quelle dauerhaft für genau dieselbe TimeApp-Datenbank.

### TimeApp-Quelle aktivieren

1. Sichern Sie die Datenbank und führen Sie die Phinx-Migrationen aus.
   `20261129190000` legt die Freigabe- und Revisionshistorie
   `wawi_approved_time_events` an. Vorhandene Abschlüsse werden erst nach
   einer ausdrücklichen Freigabe übertragen.
2. Erzeugen Sie zwei unabhängige Zufallsschlüssel mit je 32 Byte. Die
   Klartextwerte werden als genau 64 klein geschriebene Hexzeichen hinterlegt.
   TimeApp speichert nur den SHA-256-Hash des Lese-Tokens. Der WaWi-Empfänger
   erhält den Hash des getrennten Import-Tokens. Legen Sie den Hash aus der
   Hexzeichenfolge des Tokens an, ohne abschließenden Zeilenumbruch.
3. Hinterlegen Sie die Quellkonfiguration außerhalb aller Webroots und
   beschränken Sie den Lesezugriff auf den TimeApp-Dienst. Setzen Sie
   `TIMEAPP_WAWI_APPROVED_TIMES_CONFIG_FILE` im Webprozess auf den
   absoluten Pfad. In Docker binden Sie die Datei beispielsweise
   schreibgeschützt als `/run/pkws-wawi/source.json` ein und setzen die
   Variable über ein lokales Compose-Override für `timeapp-web`.
   `database` muss exakt der verwendeten Datenbank entsprechen.

```json
{
  "tenant": "mandant-1",
  "source": "timeapp-1",
  "database": "zeiterfassung",
  "token_sha256": "HIER_SHA256_DES_LESE_TOKENS"
}
```

### Optionale WaWi-Fach-API v2

Für v2 vor dem Wechsel koordiniert den Dispatcher pausieren und die additive
Phinx-Migration `20261130120000` in TimeApp sowie das WaWi-Fachschema anwenden.
Beide Schnittstellen verwenden die bestehenden Schlüssel und Cursor. Mit
`"protocol_version": 2` in der privaten Dispatcher-Datei liest der Dispatcher
`/api/v2/integrations/wawi/approved-times` und schreibt in den v2-Import der
WaWi. Ohne Einstellung bleibt v1 aktiv. Den Cursor weder vorziehen noch
zurücksetzen. Bestehende Ereignisse ändern sich beim Wechsel nicht.

Der neue Nachweis bezieht sich auf eine einzelne Buchung aus einem neuen,
finalen Abschluss. Buchungs-Nettozeit bleibt im Feld `minutes`. Der
Nachweis berücksichtigt dokumentierte Pausen. Ein ungeklärter rechnerischer
Pausenabzug liefert keinen tatsächlichen Minutenwert. Die betriebliche
Anrechnung bleibt unbekannt, da TimeApp Arbeitszeitfenster als Vorschau
führt. Historische Abschlüsse und manuelle Netto-Korrekturen werden
rückwirkend nicht als Zeitnachweise umgedeutet.

Der Leseendpunkt `GET /api/v1/integrations/wawi/approved-times` prüft
`Authorization: Bearer`, `X-PKWS-Tenant` und `X-PKWS-Source`. Er verwendet
keine Benutzersitzung. Bei vorgelagertem TLS kann die Quellkonfiguration
`trusted_proxy` auf genau die IP des HTTPS-Proxys setzen. Der Proxy muss
`X-Forwarded-Proto` selbst setzen und eingehende Werte überschreiben. Bei
direkter TLS-Annahme verwendet die Anwendung das vom Webserver gesetzte
`HTTPS`. `allow_loopback_http: true` ist für isolierte Tests am echten
Loopback des Webprozesses vorgesehen.

### Freigeben und korrigieren

- Wenn die Verbindung eingerichtet ist, werden neu festgeschriebene Monats-
  und Projektabschlüsse mit ihren gültigen projektbezogenen Arbeitszeiten
  in derselben TimeApp-Transaktion für die WaWi vorgemerkt.
- Für frühere Abschlüsse öffnen Sie **Abrechnung → WaWi-Zeitfreigabe → Für WaWi freigeben**.
  Die Aktion erfordert `accounting.finalize` und eine
  Bestätigung. Vorschauen, laufende Buchungen, Abwesenheiten und interne
  Stichtagssperren bleiben außerhalb der Freigabe.
- Auf derselben Seite können Berechtigte die freigegebenen Minuten
  korrigieren oder den Eintrag für die WaWi stornieren. Die Bestätigung
  erzeugt eine neue Revision mit Akteur und Begründung. Festgeschriebene
  TimeApp-Buchungen und der Abschluss bleiben dabei erhalten. Übertragen
  werden nur Referenzen, Arbeitstag, Minuten und Revisionsdaten.

### Dispatcher ausführen

Legen Sie die folgende Konfiguration für den Dispatcher in einer separaten
Datei außerhalb des TimeApp-Installationsverzeichnisses ab. Auf Linux muss
die Datei dem CLI-Dienstkonto gehören und Modus `0600` haben. In Docker
kann sie getrennt und schreibgeschützt eingebunden werden. Setzen Sie
`PKWS_WAWI_SYNC_CONFIG_FILE` für den CLI-Prozess auf ihren absoluten Pfad.

```json
{
  "tenant": "mandant-1",
  "source": "timeapp-1",
  "source_base_url": "https://timeapp.example.invalid",
  "receiver_base_url": "https://wawi.example.invalid/timeapp-import",
  "source_token": "HIER_KLARTEXT_DES_TIMEAPP_LESE_TOKENS",
  "import_token": "HIER_KLARTEXT_DES_WAWI_IMPORT_TOKENS"
}
```

Ersetzen Sie die Beispielwerte durch die Betreiberkonfiguration. Die
Basisadresse des WaWi-Empfängers enthält bei Bedarf dessen Installationspfad,
jedoch ohne `/api/timeapp/v1`. Beide HTTPS-Verbindungen prüfen Zertifikat
und Hostname. Wenn eine interne PKI nötig ist, geben Sie optional mit
`ca_file` den absoluten Pfad zu einer vertrauenswürdigen CA-Datei an.
Isolierte Tests dürfen den Quellabruf per `allow_loopback_source_http: true`
über `http://127.0.0.1` ausführen, wenn auch TimeApp dessen Loopback-Option
aktiviert hat. Die Verbindung zur WaWi bleibt HTTPS.

```bash
php bin/wawi-approved-times-sync.php
```

Der Befehl ist für einen geplanten CLI-Lauf geeignet. Er liest den bestätigten
Cursor aus der WaWi und bearbeitet eine begrenzte Zahl von Seiten pro Lauf.
Ein Konflikt hält den Import an. Korrigieren Sie die Zuordnung oder klären
Sie den Konflikt in der WaWi und starten Sie denselben Lauf erneut. Ein
erneuter Abruf übernimmt dieselbe Revision nur einmal.

### Deaktivierung und Rückbau

Stoppen Sie den Dispatcher, entfernen Sie den Konfigurationspfad der
TimeApp-Quelle und widerrufen Sie den Import-Schlüssel beim Empfänger. Der
Leseendpunkt liefert ohne aktivierte Quellkonfiguration HTTP 404. Bewahren
Sie abgeschlossene Freigaben, veröffentlichte Revisionen und den bestätigten
Import-Cursor bei einem Code-Rückbau auf. Nach erneutem Aktivieren können
Sie zwischenzeitlich festgeschriebene Abschlüsse gezielt freigeben.

## Backup-Hinweise

### Personalaktendateien in Phase 2B

Der Standardmodus ist `PERSONNEL_FILE_MODE=disabled`. `docker-compose.prod.yml` setzt ihn ausdrücklich. Die interne Dateiablage lässt sich für einen CLI-Prozess über `APP_ENV=test` und `PERSONNEL_FILE_MODE=synthetic` mit einer dafür benannten MariaDB-Scratch-Datenbank prüfen. Die Entwicklungsfreigabe erzeugt keine HTTP-Routen.

- Einen eigenen lokalen Linux-Speicher für Objekte und Quarantäne sowie ein getrenntes Sicherungsverzeichnis mit `0700` und passendem Betriebs-UID anlegen. Dateimodus ist `0600`. Schreibrechte für fremde Prozesse sind auszuschließen. Ein Bind-Mount, Symlink, Apache-Alias oder allgemeiner Sicherungsjob darf die privaten Bereiche nicht veröffentlichen. Für Debian den eigenen privaten Pfad im Apache-VHost mit `Require all denied` absichern. Das Docker-VHost schützt `/var/lib/timeapp-personnel` und deaktiviert Symlink-Folgen im Webroot. Im normalen Produktions-Compose sind dort keine privaten Volumes eingebunden.
- PHP 8.2 benötigt Sodium, POSIX, Fileinfo, GD und Zlib. Für PDF sind `qpdf` ab Version 11 und `/usr/bin/prlimit` erforderlich. Das Docker-Image installiert `qpdf` und `util-linux` und prüft Sodium beim Build. Debian stellt diese Pakete direkt bereit. Parser und Scanner verarbeiten ausschließlich die unveränderten Originalbytes.
- `PERSONNEL_FILE_ROOT`, `PERSONNEL_FILE_KEYRING`, `PERSONNEL_CLAMD_SOCKET` und `PERSONNEL_QPDF` konfigurieren. `PersonnelFileRuntime::fromConfiguration()` prüft Pfade, Schlüssel, Parser und Scanner. Für ClamAV einen lokalen Unix-Socket in einem vom Dienst verwalteten Verzeichnis und ein separates privates `TemporaryDirectory` bereitstellen. Die Quarantäne und das Scanner-Arbeitsverzeichnis für den Pilot auf geschütztem verschlüsseltem oder flüchtigem Speicher betreiben. Für 16 MiB Uploads müssen `StreamMaxLength`, `MaxFileSize` und `MaxScanSize` mindestens die freigegebene Größe abdecken. `AlertExceedsMax yes` verhindert einen positiven Bericht bei überschrittenen Scanlimits. Signaturstand, Aktualisierung, Erreichbarkeit und bekannte Prüfmuster müssen überwacht werden. Die lokal geprüfte synthetische Signaturdatenbank dient dem technischen Test.
- Datei- und Backup-Schlüsselbestände getrennt bereitstellen. Jeder enthält `active` und `keys` mit den unabhängig erzeugten Base64-Schlüsseln. Schlüssel und Betriebsdateien außerhalb von App-, Web-, Daten-, Upload- und Sicherungspfaden speichern. Bei Rotation eine neue Kennung hinzufügen, aktiv setzen und alte Kennungen für ältere Versionen und Wiederherstellungen erhalten. Der aktuelle Schlüsselstand muss in einer eigenen geschützten Schlüsselverwahrung gesichert werden.

Die Datei `bin/personnel-private-backup.php` verwendet eine private JSON-Betriebskonfiguration (`0400` oder `0600`) mit `mode` gleich `synthetic`, dem numerischen `operator_uid`, `archive_root`, `storage_keyring` und `backup_keyring`. `create` liest `source_storage` und `source_database`. `validate` und `restore-scratch` verwenden `scratch_storage` und `scratch_database`. Die Datenbankobjekte verwenden die üblichen Verbindungsfelder aus `config/database.php`. Weitere verbotene Pfade können über `forbidden_roots` eingebunden werden. Das Limit `max_object_bytes` beträgt ohne Konfiguration 16 MiB.

```bash
php bin/personnel-private-backup.php create /geschuetzt/operator.json
# backup_id mit der Sicherungskennung aus dem JSON-Bericht von create belegen.
php bin/personnel-private-backup.php validate /geschuetzt/operator.json "$backup_id"
php bin/personnel-private-backup.php restore-scratch /geschuetzt/operator.json "$backup_id"
```

Das Ziel hat das Namensmuster `timeapp_personnel_restore_<12-hex>` und eine eigene Kennung `timeapp_pr_<12-hex>` mit gleichem Suffix. MariaDB darf ihr nur `SELECT, INSERT` auf das exakt eingegrenzte Schema gewähren. Unterstriche müssen bei einem Schema-Grant als Literal maskiert sein. Verwende einen separat gemigrierten Scratch-Stand mit passendem Katalog und Mitarbeiter-/Akteurbezug aus der Basissicherung. Der Fachbestand und Zielordner sind für den ersten Restore leer. Ein separat abgesicherter betrieblicher Wiederanlauf bleibt Voraussetzung für echte Unterlagen. Der CLI-Bericht liefert Sicherungskennung, Schema, Prüfsummen und Zähler. Ein Fehler bricht mit technischem Code ab. [Phase-2B-Implementierung](docs/COMPLIANCE_2027_PHASE2B_IMPLEMENTATION.md)

### Admin-HTTP-Test der Personalakte in Phase 2C

`PERSONNEL_HTTP_MODE=disabled` ist der Standard. Der [native Apache-BETA-Betrieb](ops/personnel-beta/README.md) verwendet den getrennten Modus `production_beta`. Der isolierte Test läuft über den PHP-Entwicklungsserver auf `127.0.0.1`, MariaDB ohne Netzwerklistener und ClamAV über einen eigenen Unix-Socket. Der Test legt seine eigene Datenbank, Sessions, temporären Uploads, Testschlüssel und private Objekte in getrennten Verzeichnissen an.

```bash
bash tests/Support/run-personnel-admin-ui.sh
```

Die Pakete PHP 8.2 mit Sodium und GD, MariaDB 10.11, qpdf ab Version 11, `util-linux`, ClamAV und die installierten Playwright-Browser werden vorausgesetzt. `PERSONNEL_TEST_QPDF` und `PERSONNEL_TEST_CLAMD` können auf verfügbare Testbinaries zeigen. Die Testvorrichtung erzeugt alle freigegebenen PDF-, JPEG- und PNG-Muster selbst. Die geschützte Fixture-Datei erlaubt Uploads ausschließlich mit den Hashes dieser Muster. Einen Internetzugang oder eine Weiterleitung für den Testserver nicht bereitstellen. Ablage und Browserablauf mit realen Unterlagen benötigen einen gesondert freigegebenen Betriebsadapter. [Phase-2C-Implementierung](docs/COMPLIANCE_2027_PHASE2C_IMPLEMENTATION.md)

PHPUnit und Playwright verwenden denselben isolierten ClamAV-Start. Konfiguration, synthetische Signaturdatenbank, Scanner-Temp und Unix-Socket liegen in `/tmp/timeapp-personnel-clamd-<id>`, einem privaten Verzeichnis innerhalb der vom Ubuntu-AppArmor-Profil erlaubten Pfade. Die HTTP-Fixture mit Datenbank, Testschlüsseln und Akten bleibt unter `/var/tmp/timeapp-personnel-http-<id>`. Vor dem Browserstart muss der Scanner auf `PING` antworten, ein sauberes PNG akzeptieren und ein synthetisches Prüfmuster mit hinterlegter ClamAV-Signatur erkennen. Für PHPUnit mit echtem Scanner lässt sich `PERSONNEL_TEST_QPDF=/usr/bin/qpdf bash tests/Support/run-with-personnel-scanner.sh composer test` gegen eine Scratch-Datenbank ausführen.

`PERSONNEL_TEST_DIAGNOSTICS_FILE` kann auf eine Ausgabedatei für den bereinigten Fehlerbericht zeigen. GitHub Actions lädt nur diese Datei mit Fehlerphase, Exitcode und standardisierten Scanner-Meldungen hoch. Beide temporären Verzeichnisse werden auch beim regulär abgefangenen Fehlschlag entfernt.

### Allgemeine Sicherungen

Regelmaessig sichern:

- MariaDB-Daten aus `timeapp_timeapp-db-data`
- Runtime-Dateien aus `timeapp_timeapp-storage`
- die produktive `.env` getrennt vom Git-Repository, insbesondere `APP_SECRET`
  bzw. `SETTINGS_ENCRYPTION_KEY`

Beispiel fuer einen Datenbank-Dump:

```bash
docker compose -f docker-compose.prod.yml --env-file .env exec timeapp-db mariadb-dump -u root -p zeiterfassung > timeapp-db.sql
```

Uploads und Konfigurationsdateien liegen im Storage-Volume. Dieses Volume nicht
loeschen, wenn nur ein neues Image deployed wird.

SMTP-Passwoerter liegen in der Datenbank verschluesselt. Das Backup enthaelt
verschluesselte `enc:v1`-Werte, aber nicht den benoetigten Settings-Key aus `.env`.
Nach einem Upgrade von einer Version mit Klartext-SMTP-Passwort die
SMTP-Settings einmal mit gesetztem Key speichern, bevor ein Backup erstellt
wird; dabei wird ein vorhandener Legacy-Wert verschluesselt. Falls dennoch ein
Legacy-Klartextwert im Backup-Export gefunden wird, wird er im Datenbank-JSON
redigiert und im Manifest unter `security.redacted_database_fields` ausgewiesen.
Betriebsnotwendiges Credential-Material wie Passwort-Hashes und Push-Subscription-
Daten bleibt fuer einen spaeteren Restore erhalten, wird aber im Manifest unter
`security.retained_sensitive_database_fields` klassifiziert. App-Backup-ZIPs sind
deshalb insgesamt wie Secrets zu behandeln.

`storage/config/database.override.php` kann lokale DB-Zugangsdaten enthalten und
wird deshalb nicht mehr in App-Backup-ZIPs aufgenommen. Der Export vermerkt eine
vorhandene Override-Datei nur im Manifest unter `runtime` und `security.warnings`.
Die produktive `.env`, der stabile `APP_SECRET` bzw. `SETTINGS_ENCRYPTION_KEY`
und notwendige Runtime-Konfigurationen muessen getrennt gesichert werden.

## Restore-Status

Die App besitzt aktuell einen geschuetzten Validate-Endpunkt fuer Backup-ZIPs.
Dieser prueft das Archiv als Dry-Run, fuehrt aber keinen produktiven Restore aus.
Ein Backup-Upload darf daher nicht als Wiederherstellung verstanden werden.

Validiert werden insbesondere:

- `manifest.json`
- `backup_version`
- `schema_version`
- deklarierte Tabellen und JSON-Struktur
- unsichere Archivpfade wie `../`
- Upload-Kandidaten ohne Extraktion
- Runtime-Hinweise ohne automatisches Zurueckspielen
- Security-Hinweise zu ausgeschlossenen Runtime-Overrides und redigierten
  Secret-Feldern

Ein produktiver Restore-Apply braucht einen separaten Auftrag mit explizitem
Admin-Gate, Wartungs-/Rollback-Konzept und klarer Freigabe. Runtime-Overrides
wie `storage/config/database.override.php` duerfen nicht ungefragt aus einem
Backup zurueckgespielt werden.
