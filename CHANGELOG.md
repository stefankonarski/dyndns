# Changelog

## v1.1.1 · 2026-12-31

### Maintenance and build fixes

- Update the passkey library to WebAuthn 6.0.0 and the QR code library to 6.4.1.
- Fix the webpack CLI version conflict by letting Symfony Webpack Encore select a compatible CLI. The lockfile now pins webpack 5.114.4 and webpack-cli 7.3.4.
- Refresh the PHP 8.6 Apache image digest and update PHPUnit to 13.5.7.
- Keep Composer constraints stable during dependency updates and require passing CI checks for automatic Renovate merges.

### Upgrading from v1.1.0

Rebuild and restart the container using your existing configuration. This release requires no database migration or changes to DNS settings.

## v1.1.0 · 2026-12-25

### Admin sign-in and recovery

- Choose passwords, passkeys or both for each administrator. Register and name multiple passkeys per domain and see when each was last used.
- Enable an authenticator app for a separate, six-digit second step after either sign-in method.
- Print ten single-use recovery codes. Recovery requires one code plus a password or enabled passkey. The password works for recovery even in passkey-only mode. Replacing a lost key requires explicit confirmation and revokes all previous keys.
- Review security events, revoke individual sessions and receive optional email notifications. Sessions expire after 30 minutes of inactivity. A new interactive console command supports emergency recovery.

### DNS and deployment

- Validate public IPv4 and IPv6 addresses and apply the update limit per client IP before writing to SQLite or contacting Hetzner.
- Omit query strings from container access logs, protect admin forms with session-backed CSRF tokens and run the container as an unprivileged user with Linux capabilities dropped.
- Add an internal database check at `/healthz`. Keep the admin UI, recovery and health check behind the VPN.
- Update Docker to PHP 8.6 and Node.js 26 for asset builds, upgrade Symfony to 8.2 and refresh Composer and npm dependencies. CI now runs PHPStan at level 10, validates the database schema and scans the release image.

### Upgrading from v1.0.2

1. Back up the SQLite database and environment file. Keep any existing encryption keys. Ensure UID 33 can write the mounted `var` directory and its data, cache and log files.
2. Set `TRUSTED_PROXIES` to the actual reverse proxy address as seen by the container. Expose only `/update` publicly and omit query strings from upstream logs.
3. Before first enabling an authenticator, configure a dedicated `TOTP_KEY` and store a separate backup. Rebuild and start the container. Migrations run at startup.
4. Sign in with your existing password. New sign-in methods are optional. Register and test a backup passkey and print recovery codes before relying on passkey-only access.

[English guide](README.md) · [Deutsche Anleitung](README.de.md) · [Changes since v1.0.2](https://github.com/stefankonarski/dyndns/compare/v1.0.2...v1.1.0)
