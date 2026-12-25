# DynDNS für FRITZ!Box und Hetzner DNS

[English](README.md) · [WireGuard am iPhone](README-VPN.md) · [Änderungen in v1.1.0](CHANGELOG.md) · [Lizenz](LICENSE)

Dieser selbst gehostete Dienst aktualisiert A- und AAAA-Einträge bei Hetzner, wenn die FRITZ!Box eine neue öffentliche IP-Adresse meldet. Im deutschsprachigen Admin-Bereich kannst du die DNS-Zone konfigurieren, Updates prüfen und nachvollziehen, welche IP zu einem Zeitpunkt oder in einem Zeitraum gültig war.

**Neu in v1.1.0** sind Passkeys, eine optionale Authenticator-App, druckbare Notfallcodes und die Verwaltung aktiver Sitzungen. Bestehende Konten behalten ihre Anmeldemethode.

## Docker-Schnellstart

Du brauchst Docker mit Compose, ein Hetzner-Projekt mit DNS-Zone und einen API-Token aus der Hetzner Console mit Schreibzugriff auf DNS. Der Container verwendet PHP 8.6, Symfony 8.2 und SQLite. Die Assets werden beim Image-Build mit Node.js 26 erstellt.

1. Lege für eine neue Installation das Datenverzeichnis und die lokale Konfiguration an. Der Container läuft als `www-data` mit UID und GID 33.

   ```bash
   umask 077
   sudo install -d -o 33 -g 33 -m 0750 var
   test -e .env.local || cp .env.example .env.local
   chmod 600 .env.local
   ```

2. Trage die Werte in `.env.local` ein. Erzeuge für `APP_SECRET` und `TOTP_KEY` jeweils einen eigenen Wert mit `openssl rand -hex 32`. Sichere beide getrennt von SQLite. Behalte vorhandene Schlüssel bei einem Update bei.

   | Variable | Verwendung |
   | --- | --- |
   | `APP_SECRET` | Pflichtwert für Symfony |
   | `HETZNER_DNS_API_TOKEN` | Pflichtwert für die Hetzner Cloud API, ausschließlich als Umgebungsvariable |
   | `TOTP_KEY` | Verschlüsselung der Authenticator-Schlüssel, vor der ersten Aktivierung setzen |
   | `TRUSTED_PROXIES` | IP-Adresse des Reverse Proxys aus Sicht des Containers |

3. Starte den Dienst. Docker führt die Datenbankmigrationen automatisch aus. Erstelle das erste Admin-Konto mit deiner E-Mail-Adresse und gib das Passwort verdeckt ein.

   ```bash
   docker compose --env-file .env.local up -d --build
   curl -fsS --retry 10 --retry-connrefused --retry-delay 1 http://127.0.0.1:9099/healthz
   docker compose --env-file .env.local exec dyndns php bin/console app:create-admin-user admin@example.org
   ```

4. Richte HTTPS am Reverse Proxy für `127.0.0.1:9099` ein. Gib öffentlich nur den exakten Pfad `/update` frei. Stelle die übrigen Seiten über das VPN bereit. Die Trennung erfolgt am Proxy.
5. Melde dich über `/login` an. Wähle unter **Konfiguration** die Zone, Subdomain und Adressfamilien. Vergib eigene DynDNS-Zugangsdaten für die FRITZ!Box. Trage die unten beschriebene Update-URL im Router ein.

## Update auf v1.1.0

Sichere vor dem Update die Umgebungsdatei und erstelle eine konsistente SQLite-Sicherung. Prüfe bei vorhandenen Installationen die Schreibrechte für UID 33 unter `var/data`, `var/log` und `var/cache`. Prüfe außerdem die Proxy-IP und die Zugriffslogs. Die [Versionshinweise](CHANGELOG.md) beschreiben den Umstieg von v1.0.2.

## FRITZ!Box-Update-URL

Die FRITZ!Box ersetzt die Platzhalter dieser Vorlage beim Update.

```text
https://ddns.example.org/update?username=<username>&password=<pass>&domain=<domain>&ipaddr=<ipaddr>&ipv6=<ipv6>
```

Verarbeitete Query-Parameter:

- `username`
- `password` (`pass` wird ebenfalls unterstützt)
- `domain`
- `ipaddr` (`ipv4` wird ebenfalls unterstützt)
- `ipv6` (`ip6addr` wird ebenfalls unterstützt)

Wenn IPv6 in der Admin-Konfiguration aktiv ist, muss im Update-Request eine gültige öffentliche IPv6 mitgesendet werden.

Unveränderte Einträge werden übersprungen. Eine Sperre koordiniert parallele Updates. Über dem Limit pro IP antwortet der Dienst mit HTTP 429 vor jedem SQLite-Schreibzugriff und DNS-Aufruf.

## Reverse Proxy Beispiel

Extern TLS-Termination, intern HTTP:

- Öffentlich: `https://ddns.example.org`
- Internes Upstream-Ziel: `http://127.0.0.1:9099`

Setze `TRUSTED_PROXIES` auf die tatsächliche Proxy-IP aus Sicht des Containers. Prüfe bei einem Proxy auf dem Docker-Host die Gateway-Adresse nach einem Netzwerkwechsel. Der Proxy muss den Host erhalten und die Header `X-Forwarded-For`, `X-Forwarded-Proto` und `X-Forwarded-Port` selbst setzen. Das Limit für `/update` gilt pro Client-IP.

Das Container-Image lässt den Query-String im Zugriffslog weg. Jeder vorgeschaltete Proxy benötigt eine eigene Konfiguration. Ersetze in jedem Apache-VHost die bisherige `CustomLog`-Zeile und behalte den jeweiligen Dateipfad bei.

```apache
CustomLog ${APACHE_LOG_DIR}/dyndns_access.log "%a %t \"%m %U %H\" %>s %B"
```

Prüfe auch rotierte Logs und Backups. Falls Passwörter protokolliert wurden, beschränke den Zugriff und wechsle nach der Korrektur das DynDNS-Passwort in der Anwendung und der FRITZ!Box gemeinsam.

Für Nginx gehört `log_format` in den `http`-Block und `location` in den HTTPS-Server.

```nginx
log_format main_no_query '$remote_addr [$time_local] "$request_method $uri $server_protocol" $status $body_bytes_sent';

location = /update {
    access_log /var/log/nginx/dyndns_access.log main_no_query;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-Port $server_port;
    proxy_pass http://127.0.0.1:9099;
}

location / { return 403; }
```

Prüfen, dass keine Query-Strings für `/update` im Access-Log landen:

```bash
./ops/check-proxy-update-logging.sh /var/log/nginx/dyndns_access.log
```

## Anmeldung und VPN

Unter **Sicherheit** (`/admin/security`) verwaltet jeder Admin seine eigenen Anmeldeverfahren. Die gewählte Anmeldemethode bleibt bei einer Wiederherstellung erhalten.

- **Authenticator-App** aktivieren, den lokal erzeugten QR-Code scannen und die Einrichtung mit Passwort und App-Code bestätigen. Den manuellen Schlüssel vorher geschützt sichern. Jeder Code gilt einmal.
- **Passkey** im HTTPS-Browser für die aktuelle Domain hinzufügen. Die App fragt den Code erst auf einer eigenen Seite ab, wenn das Passwort oder der Passkey geprüft und die Authenticator-App aktiviert ist.
- **Anmeldemethode** legt fest, ob Passwort, Passkey oder beides erlaubt ist. „Nur Passkey“ erfordert einen registrierten Passkey für die aktuelle Domain. Die Einstellung gilt für das Konto auf allen Domains. Das Passwort bleibt für Änderungen der Sicherheitseinstellungen erforderlich.
- Zum Entfernen eines Verfahrens sind das Passwort und bei aktiver App ein frischer Code nötig. Änderungen der Anmeldeverfahren beenden andere angemeldete Sitzungen.

Setze `TOTP_KEY` vor der ersten Aktivierung auf einen eigenen zufälligen Wert (z. B. aus `openssl rand -hex 32`) und sichere ihn getrennt von SQLite. Ohne eigenen Schlüssel verwendet die Anwendung `APP_SECRET`. Ein Wechsel des verwendeten Schlüssels erfordert vorheriges Deaktivieren und anschließendes Neueinrichten der App.

Trenne am Reverse Proxy den öffentlichen und den VPN-Zugang. Öffentlich nur exakt `/update` weiterleiten. Den kompletten Dienst über einen separaten HTTPS-VHost auf der VPN-Adresse anbieten. Verbundene Geräte müssen denselben Domainnamen auf diese Adresse auflösen. Für internes Monitoring prüft `/healthz` den Zugriff auf die Datenbank.

### Wiederherstellung und Sitzungen

1. Registriere über **Sicherheit** auf derselben Domain einen zweiten Passkey auf einem unabhängigen Gerät, vergib Namen und teste beide Geräte. „Zuletzt verwendet“ zeigt die letzte erfolgreiche Passkey-Prüfung, auch wenn der App-Code noch aussteht.
2. Erzeuge unter **Wiederherstellungscodes** mit Passwort und gegebenenfalls frischem App-Code zehn Einmalcodes. Drucke sie sofort aus und bewahre sie getrennt vom Passwort auf. Neue Codes ersetzen alle alten. Unter drei verfügbaren Codes erscheint eine Warnung. Nach einer Datenbankwiederherstellung neue Codes erzeugen, da ein Backup frühere Codes wieder gültig machen kann.
3. Bei Geräteverlust über das VPN **Konto wiederherstellen** öffnen. Ein Code und ein aktiver Passkey oder das Passwort sind erforderlich. Das Passwort funktioniert hier auch bei „Nur Passkey“. Der Code wird sofort verbraucht und alle Sitzungen werden beendet. Innerhalb von zehn Minuten die aktive Authenticator-App neu einrichten. Bei „Nur Passkey“ mit Passwort ist zusätzlich ein neuer Passkey erforderlich. Der bestätigte Ersatz widerruft alle bisherigen Passkeys auf allen Domains. Bis zum Abschluss bleiben die bisherigen Anmeldeverfahren bestehen. Danach regulär anmelden.
4. Über **Aktive Sitzungen** einzelne fremde Sitzungen beenden. Nach 30 Minuten Inaktivität endet die Sitzung. Das Sicherheitsprotokoll zeigt die letzten 50 Ereignisse. Zugestellte Ereignisse werden nach 90 Tagen beim nächsten Eintrag bereinigt.

**Notfall über SSH** bei Verlust aller Verfahren. Mit `docker exec -it dyndns-service php bin/console app:recover-admin EMAIL` interaktiv ein neues Passwort setzen. Der Befehl beendet alle Sitzungen und ersetzt sämtliche Codes durch einen Einmalcode für 15 Minuten. Diesen mit dem neuen Passwort unter `/login/recovery` verwenden. Anschließend neue Codes drucken. Bei reiner Passwortanmeldung ohne App genügt `app:change-admin-password EMAIL`.

**Benachrichtigungen** werden bei Änderungen an Sicherheitsverfahren in SQLite vorgemerkt. Auf einem systemd-Host mit Python 3, Docker, konfiguriertem `/usr/sbin/sendmail` und dem Projekt in `/opt/dyndns` die beiden Dateien `ops/dyndns-security-notify.{service,timer}` nach `/etc/systemd/system/` kopieren. Dann `systemctl daemon-reload` und `systemctl enable --now dyndns-security-notify.timer` ausführen. Der Dienst verarbeitet jede Minute offene Einträge und informiert die hinterlegte Admin-Adresse ohne Codes oder Passwörter. Ohne Timer bleibt die Warteschlange offen.

## Admin-Bereich

- Login: `/login`
- Sicherheit und Notfallcodes: `/admin/security`
- Wiederherstellung: `/login/recovery`
- Dashboard: `/admin`
- Konfiguration: `/admin/config`
- Logs: `/admin/logs`
- Historie/Suche: `/admin/history`

Konfigurierbar:

- Domain aus Hetzner-Zonen
- Subdomain (Default `home`)
- DynDNS-Username + DynDNS-Passwort
- TTL
- IPv4/IPv6 aktiv/inaktiv
- AAAA-Record löschen
- Force-Sync

## Betrieb und Sicherung

Compose bindet `./var` als `/app/var` ein. Die Datenbank liegt in `var/data/app.db`. Für eine Sicherung im laufenden Betrieb kannst du auf dem Docker-Host mit installiertem SQLite die Online-Sicherung verwenden.

```bash
umask 077
backup_dir=$(mktemp -d "$HOME/dyndns-backup.XXXXXXXX")
sudo sqlite3 -readonly var/data/app.db ".backup $backup_dir/app.db"
sudo sqlite3 -readonly "$backup_dir/app.db" 'PRAGMA integrity_check;'
```

Bewahre eine geschützte Kopie außerhalb des Hosts auf. Das Archivskript `ops/backup-var-data.sh` kopiert das Datenverzeichnis. Pausiere dafür die Schreibzugriffe. Prüfe die [Cron-Vorlage](ops/cron.example) und übernimm gewünschte Einträge in die vorhandene Crontab. Passe `PROJECT_DIR` an und setze bei Bedarf `ENV_FILE` für `ops/maintenance-cron.sh`.

Führe die folgenden Befehle im Container mit vorangestelltem `docker compose --env-file .env.local exec dyndns` oder in der lokalen Installation aus. Die manuelle Synchronisierung ändert echte DNS-Einträge.

### Migrationen

```bash
php bin/console doctrine:migrations:migrate --no-interaction
```

### Hetzner DNS testen

```bash
php bin/console app:test-hetzner-dns
```

### DNS Sync manuell

```bash
php bin/console app:sync-dns --force
php bin/console app:sync-dns --ipv4="$PUBLIC_IPV4"
```

### Alte Logs aufräumen

```bash
php bin/console app:cleanup-ddns-logs --days=90
```

Als täglicher Cron-Job:

```bash
./ops/maintenance-cron.sh
```

## Lokale Installation (ohne Docker)

Voraussetzung lokal für Frontend-Build: Node.js `>=22.18.0`. Verwende PHP ab 8.5 mit SQLite-Unterstützung und Composer. Setze lokale Pfade und Schlüssel in `.env.local`.

```bash
composer install
npm ci --ignore-scripts
npm run build
mkdir -p var/data var/log
php bin/console doctrine:migrations:migrate --no-interaction
```

Beide Admin-Befehle fragen das Passwort verdeckt ab. So bleibt es aus der Shell-Historie und der Prozessliste.

Admin-User erstellen:

```bash
php bin/console app:create-admin-user admin@example.org
```

Admin-Passwort ändern:

```bash
php bin/console app:change-admin-password admin@example.org
```

Entwicklungsserver:

```bash
symfony server:start
```

## Tests

Empfohlen (immer mit PHP 8.6 im Container):

```bash
docker compose -f docker-compose.test.yml run --build --rm dyndns-test
```

Lokal (nur wenn dein Host ebenfalls PHP 8.6 nutzt):

```bash
php bin/phpunit
```

Abgedeckte Kernfälle:

- erfolgreicher FRITZ!Box-Request
- Auth-Fehler
- ungültige/private IPv4
- Domain-Mismatch
- Unchanged/Created/Updated/Delete-Szenarien
- Log-Schreiben + Secret-Redaction
- IP-Historie IPv4/IPv6 Wechsel
- Suche nach Timestamp/Intervall
- Lock-Schutz für parallele Updates
- Anmeldemethoden, CSRF, Code-Wiederverwendung, Wiederherstellung, Versuchslimits und Sitzungsablauf

## Lizenz

MIT (siehe `LICENSE`).

## Gitea Actions

Bei Push, Pull Request, manuellem Start und täglich um 04:17 Uhr (Cron auf dem Gitea-Server) läuft `bash ops/ci.sh`. Das Skript baut den eingecheckten Stand mit Docker. Es benötigt außerdem Git, Bash und npm. Es prüft Composer, npm, Symfony, PHPStan (Stufe 10), PHPUnit und den Start des Produktionsimages mit einer temporären SQLite-Datenbank.

Trivy zeigt hohe und kritische Schwachstellen an. Mit verfügbarer Korrektur blockieren sie den Lauf. Hohe und kritische Geheimnis- und Konfigurationsfunde blockieren ihn ebenfalls. Die Pipeline führt kein Deployment aus.
