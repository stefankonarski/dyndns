# DynDNS for FRITZ!Box and Hetzner DNS

[Deutsch](README.de.md) · [What's new in v1.1.0](CHANGELOG.md) · [License](LICENSE)

This self-hosted service updates Hetzner DNS A and AAAA records when your FRITZ!Box reports a new public IP address. Use the German-language admin UI to configure your DNS zone, review update requests and look up which IP address was active at a given time or across an interval.

**New in v1.1.0** are passkeys, optional authenticator codes, printable recovery codes and session management. Existing accounts keep their sign-in settings.

## Docker quick start

You need Docker with Compose, a Hetzner project with a DNS zone and a Hetzner Console API token with DNS write access. The container runs PHP 8.6, Symfony 8.2 and SQLite. The image build compiles frontend assets with Node.js 26.

1. For a new installation, prepare the data directory and local configuration. The container runs as `www-data` with UID and GID 33.

   ```bash
   umask 077
   sudo install -d -o 33 -g 33 -m 0750 var
   test -e .env.local || cp .env.example .env.local
   chmod 600 .env.local
   ```

2. Edit `.env.local`. Run `openssl rand -hex 32` separately for `APP_SECRET` and `TOTP_KEY`. Back up both values separately from SQLite. Preserve existing keys on upgrades.

   | Variable | Purpose |
   | --- | --- |
   | `APP_SECRET` | Required Symfony application secret |
   | `HETZNER_DNS_API_TOKEN` | Required Hetzner Cloud API token, supplied only through the environment |
   | `TOTP_KEY` | Encrypts authenticator secrets. Set before first enrolment |
   | `TRUSTED_PROXIES` | Reverse proxy IP address as seen by the container |

3. Start the service. Database migrations run automatically. Create the first admin account using your email address and enter the password at the hidden prompt.

   ```bash
   docker compose --env-file .env.local up -d --build
   curl -fsS --retry 10 --retry-connrefused --retry-delay 1 http://127.0.0.1:9099/healthz
   docker compose --env-file .env.local exec dyndns php bin/console app:create-admin-user admin@example.org
   ```

4. Terminate HTTPS at the reverse proxy for `127.0.0.1:9099`. Expose only the exact path `/update` publicly. Serve the remaining routes over the VPN. The proxy enforces this separation.
5. Open `/login`. Under **Konfiguration**, choose a zone, subdomain and address families. Set dedicated DynDNS credentials for the FRITZ!Box and configure the update URL below on the router.

## Upgrade to v1.1.0

Back up the environment file and take a consistent SQLite backup first. On existing installations, ensure UID 33 can write to `var/data`, `var/log` and `var/cache`. Review the proxy IP and access logs. See the [release notes](CHANGELOG.md) for the upgrade from v1.0.2.

## FRITZ!Box update URL

Use this template in the router. Each placeholder is filled by the FRITZ!Box.

```text
https://ddns.example.org/update?username=<username>&password=<pass>&domain=<domain>&ipaddr=<ipaddr>&ipv6=<ipv6>
```

Processed query parameters:

- `username`
- `password` (`pass` also supported)
- `domain`
- `ipaddr` (`ipv4` also supported)
- `ipv6` (`ip6addr` also supported)

If IPv6 is enabled in the admin config, a valid public IPv6 must be sent with the update request.

The service skips unchanged records and serializes concurrent updates. Requests over the per-IP limit return HTTP 429 before any SQLite write or DNS call.

## Reverse Proxy Example

External TLS termination, internal HTTP:

- Public: `https://ddns.example.org`
- Internal upstream target: `http://127.0.0.1:9099`

Set `TRUSTED_PROXIES` to the actual proxy IP as seen by the container. For a proxy on the Docker host, check the gateway address after network changes. Preserve the Host and overwrite `X-Forwarded-For`, `X-Forwarded-Proto` and `X-Forwarded-Port` at the proxy. The `/update` rate limit applies per client IP.

The container omits query strings from its access log. Configure each upstream proxy separately. Replace the existing `CustomLog` directive in each Apache virtual host, keeping its own log path.

```apache
CustomLog ${APACHE_LOG_DIR}/dyndns_access.log "%a %t \"%m %U %H\" %>s %B"
```

Check rotated logs and backups too. If passwords were logged, restrict access and rotate the DynDNS password in both the application and the FRITZ!Box after fixing the logs.

For Nginx, put `log_format` in the `http` block and `location` in the HTTPS server.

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

Verify `/update` query strings are not written to access logs:

```bash
./ops/check-proxy-update-logging.sh /var/log/nginx/dyndns_access.log
```

## Sign-in and VPN

Each admin manages their own sign-in methods under **Sicherheit** (`/admin/security`). Recovery preserves the configured sign-in policy.

- **Authenticator app** — scan the locally generated QR code and confirm with your password and an app code. Store a protected copy of the manual setup key first. Each code works once.
- **Passkey** — register in an HTTPS browser on the current domain. If the authenticator is enabled, a separate page asks for its code after password or passkey verification.
- **Anmeldemethode** lets each admin allow passwords, passkeys or both for sign-in across all domains. Passkey-only mode requires a registered passkey on the current domain. Security settings still require the account password.
- Removing a method requires the password and a fresh code if the app is enabled. Changes to sign-in methods invalidate other sessions.

Before enabling an authenticator, set `TOTP_KEY` to an independent random value (e.g. from `openssl rand -hex 32`) and back it up separately from SQLite. The application falls back to `APP_SECRET` when unset. Disable and re-enrol authenticators when rotating the encryption key.

Only proxy the exact `/update` path publicly. Serve the full application on a separate VPN HTTPS virtual host. Configure VPN clients to resolve the same hostname to the VPN address. The internal `/healthz` endpoint checks database access.

### Recovery and sessions

- Register a second passkey on a separate device for the same domain. Name and test both keys. The last-use time reflects passkey verification, including attempts awaiting the app code.
- In **Sicherheit**, generate ten single-use recovery codes with your password and, if enabled, a fresh app code. Print them immediately and store separately from the password. Replacing the list revokes all old codes. A warning appears below three remaining codes. Regenerate after restoring a database backup, which can restore consumed codes.
- Choose **Konto wiederherstellen** over VPN. Use one code and an enabled passkey or the password, including in passkey-only mode. Redemption ends all sessions and starts a ten-minute setup window. Re-enrol the authenticator if active. Password-based recovery in passkey-only mode also requires a replacement key. Confirming replacement revokes every previous passkey across all domains. Existing factors stay in place until completion. Sign in again using the unchanged login policy.
- **Aktive Sitzungen** supports individual revocation. Sessions expire after 30 idle minutes. The security history shows the latest 50 events and prunes events older than 90 days on the next write, except pending alerts.

**Emergency access via SSH** — run `docker exec -it dyndns-service php bin/console app:recover-admin EMAIL` to set a new password interactively, close all sessions and replace all codes with a single 15-minute emergency code. Use it with the new password at `/login/recovery`, then print a new list. For password-only accounts without an app use `app:change-admin-password EMAIL`.

**Change notifications** are queued in SQLite. On a systemd host with Python 3, Docker, a configured `/usr/sbin/sendmail` and the project at `/opt/dyndns`, copy `ops/dyndns-security-notify.{service,timer}` to `/etc/systemd/system/`. Run `systemctl daemon-reload` and `systemctl enable --now dyndns-security-notify.timer`. The timer sends pending alerts to the account email every minute, without passwords or codes. Without the timer, alerts remain queued.

## Admin Area

- Login: `/login`
- Security and recovery codes: `/admin/security`
- Recovery: `/login/recovery`
- Dashboard: `/admin`
- Configuration: `/admin/config`
- Logs: `/admin/logs`
- History/Search: `/admin/history`

Configurable:

- Domain from Hetzner zones
- Subdomain (default `home`)
- DynDNS username + DynDNS password
- TTL
- IPv4/IPv6 enabled/disabled
- Delete AAAA record
- Force sync

## Operations and backups

Compose mounts `./var` at `/app/var`. The database is stored in `var/data/app.db`. To back it up while the service is running, use SQLite's online backup on the Docker host with the SQLite CLI installed.

```bash
umask 077
backup_dir=$(mktemp -d "$HOME/dyndns-backup.XXXXXXXX")
sudo sqlite3 -readonly var/data/app.db ".backup $backup_dir/app.db"
sudo sqlite3 -readonly "$backup_dir/app.db" 'PRAGMA integrity_check;'
```

Keep a protected copy off the host. The archive helper `ops/backup-var-data.sh` copies the data directory and should be run with writes paused. Review [the cron example](ops/cron.example) and merge the desired entries into your existing crontab. Adjust `PROJECT_DIR` and set `ENV_FILE` for `ops/maintenance-cron.sh` if needed.

Run the following console commands inside the container with `docker compose --env-file .env.local exec dyndns` or from a local checkout. Manual sync changes live DNS records.

### Migrations

```bash
php bin/console doctrine:migrations:migrate --no-interaction
```

### Test Hetzner DNS

```bash
php bin/console app:test-hetzner-dns
```

### Manual DNS Sync

```bash
php bin/console app:sync-dns --force
php bin/console app:sync-dns --ipv4="$PUBLIC_IPV4"
```

### Cleanup Old Logs

```bash
php bin/console app:cleanup-ddns-logs --days=90
```

Daily cron entrypoint:

```bash
./ops/maintenance-cron.sh
```

## Local Setup (without Docker)

Local requirement for frontend build: Node.js `>=22.18.0`. Use PHP 8.5 or later with SQLite support and Composer. Configure local paths and secrets in `.env.local`.

```bash
composer install
npm ci --ignore-scripts
npm run build
mkdir -p var/data var/log
php bin/console doctrine:migrations:migrate --no-interaction
```

Both admin commands prompt for a hidden password to keep it out of shell history and process listings.

Create admin user:

```bash
php bin/console app:create-admin-user admin@example.org
```

Change admin password:

```bash
php bin/console app:change-admin-password admin@example.org
```

Development server:

```bash
symfony server:start
```

## Tests

Recommended (always with PHP 8.6 in container):

```bash
docker compose -f docker-compose.test.yml run --build --rm dyndns-test
```

Local (only if your host also uses PHP 8.6):

```bash
php bin/phpunit
```

Covered core cases:

- successful FRITZ!Box request
- auth failure
- invalid/private IPv4
- domain mismatch
- unchanged/created/updated/delete scenarios
- log writing + secret redaction
- IP history IPv4/IPv6 switching
- search by timestamp/interval
- lock protection for parallel updates
- sign-in methods, CSRF, code reuse, recovery, throttling and session expiry

Run `bash ops/ci.sh` from a Git checkout with Bash, Docker and npm to test the committed tree. It runs Composer and npm audits, Symfony checks, PHPStan level 10, PHPUnit, migration and production image checks, and Trivy. High and critical findings with available fixes block the build, as do high and critical secret and configuration findings. Review the report for remaining issues.

## License

[MIT](LICENSE).
