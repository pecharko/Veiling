"""Offline, fail-closed review of the catalog-only snapshot contract.

PR validation ONLY. This module does not provide a deployment controller,
authorization, release manifest, GitHub API client, or OVH/SFTP connection.
The default retains the historical v9 contract. Only offline CI opts into v11.
"""
from pathlib import Path
import re
import sys

TARGET = "private/snapshots.php"
FORMAT = "41lokeren-v9-catalog-only"
STATUS_AUDIT_FORMAT = "41lokeren-v11-catalog-only"
TABLES = ("settings", "lot_categories", "lot_sellers", "lots", "lot_images", "seller_images", "artist_submission_refusals")
FORBIDDEN = ("admins", "login_attempts", "admin_invitations", "admin_password_resets")


def review_source(source: str, *, status_audit: bool = False) -> None:
    format_name = STATUS_AUDIT_FORMAT if status_audit else FORMAT
    tables = TABLES[:3] + ("artist_status_audit",) + TABLES[3:] if status_audit else TABLES
    if not source or len(source) > 500_000:
        raise ValueError("Missing or oversized snapshot source")
    expected = "const SNAP_TABLES = [" + ",".join(repr(table) for table in tables) + "];"
    if source.count(expected) != 1:
        raise ValueError("Unexpected snapshot table scope")
    if source.count("'" + format_name + "'") != 3:
        raise ValueError("Unexpected format declaration or verification")
    if any(candidate != format_name for candidate in re.findall(r"41lokeren-v[0-9]+-[a-z0-9-]+", source)):
        raise ValueError("Legacy format may not be accepted in restore")
    for table in tables:
        if not re.search(r"(?m)^\s*'" + re.escape(table) + r"'\s*=>\s*\[", source):
            raise ValueError("Missing insert column contract: " + table)
    for table in FORBIDDEN:
        if re.search(r"(?m)^\s*'" + re.escape(table) + r"'\s*=>\s*\[", source):
            raise ValueError("Authentication table included in catalog snapshot: " + table)
        if re.search(r"(?i)DELETE\s+FROM\s+`?" + re.escape(table) + r"`?", source):
            raise ValueError("Restore mutates live authentication table: " + table)
    for marker in (
        "foreach(['lot_images','seller_images','lots','lot_sellers','lot_categories','settings'] as $table)",
        "if(($database['format']??null)!=='" + format_name + "')",
        "snap_check_artist_refusals($pdo,$database['tables']);",
        "if ($refused->fetchColumn() || isset($archivedRefusals[$seller['submission_hash']]))",
        "$table==='artist_submission_refusals'?'INSERT IGNORE INTO ':'INSERT INTO '",
        "snap_verified(",
        "snap_require_referenced_photos(",
        "restore_journal_",
    ):
        if marker not in source:
            raise ValueError("Missing restore safety condition: " + marker)


def main() -> None:
    path = Path(TARGET)
    if not path.is_file() or path.is_symlink():
        raise SystemExit("Missing or unsafe protected v11 source")
    if sys.argv[1:] not in ([], ["--status-audit"]):
        raise SystemExit("Unknown snapshot review option")
    status_audit = sys.argv[1:] == ["--status-audit"]
    review_source(path.read_text(encoding="utf-8"), status_audit=status_audit)
    print("PASS: offline catalog snapshot contract; no release authority")


if __name__ == "__main__":
    main()
