#!/usr/bin/env python3
"""Deliver pending DynDNS account alerts via the host's configured sendmail."""
import json
import re
import subprocess
from datetime import datetime, timezone
from email.message import EmailMessage


def query(sql, *, readonly=True):
    command = ["/usr/bin/docker", "exec", "dyndns-service", "sqlite3", "-bail", "-json"]
    if readonly:
        command.append("-readonly")
    return subprocess.check_output(
        [*command, "/app/var/data/app.db", sql], timeout=15
    )


def deliver(row):
    recipient = row["email"]
    if not re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9._%+-]*@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}", recipient):
        raise ValueError("Invalid security notification address")
    stamp = datetime.fromtimestamp(row["created"], timezone.utc).isoformat()
    mail = EmailMessage()
    mail["Subject"] = "DynDNS – Sicherheitsänderung"
    mail["To"] = recipient
    mail.set_content(
        f'{stamp}\n{row["message"]}\nQuelle: {row["ip"]}\n\n'
        "Falls du das nicht warst, prüfe umgehend dein Konto über den bekannten VPN-Zugang."
    )
    subprocess.run(
        ["/usr/sbin/sendmail", "-i", "--", recipient],
        input=mail.as_bytes(), check=True, timeout=30
    )


def main():
    rows = json.loads(query(
        "SELECT e.id,e.created,e.message,e.ip,a.email FROM security_event e "
        "JOIN admin_user a ON e.admin_id=a.id WHERE e.notify=1 ORDER BY e.id LIMIT 20"
    ) or b"[]")
    failed = False
    for row in rows:
        try:
            deliver(row)
            query(f"UPDATE security_event SET notify=0 WHERE id={int(row['id'])}", readonly=False)
        except (ValueError, subprocess.SubprocessError):
            failed = True
    if failed:
        raise SystemExit("Delivery failed. Pending security notifications will be retried.")


if __name__ == "__main__":
    main()
