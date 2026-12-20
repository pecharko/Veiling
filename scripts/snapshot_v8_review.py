"""Offline, fail-closed review of the catalog-only snapshot contract.

PR validation ONLY. This module does not provide a deployment controller,
authorization, release manifest, GitHub API client, or OVH/SFTP connection.
The default retains the historical v9 contract. Only offline CI opts into newer formats.
"""
from pathlib import Path
import re
import sys

TARGET = "private/snapshots.php"
FORMAT = "41lokeren-v9-catalog-only"
STATUS_AUDIT_FORMAT = "41lokeren-v11-catalog-only"
PRIVATE_PHOTOS_FORMAT = "41lokeren-v12-catalog-only"
MARKETPLACE_FORMAT = "41lokeren-v13-catalog-only"
TABLES = ("settings", "lot_categories", "lot_sellers", "lots", "lot_images", "seller_images", "artist_submission_refusals")
FORBIDDEN = ("admins", "login_attempts", "admin_invitations", "admin_password_resets")


def review_source(source: str, *, status_audit: bool = False, private_photos: bool = False, marketplace: bool = False) -> None:
    private_photos = private_photos or marketplace
    format_name = MARKETPLACE_FORMAT if marketplace else (PRIVATE_PHOTOS_FORMAT if private_photos else (STATUS_AUDIT_FORMAT if status_audit else FORMAT))
    tables = TABLES[:3] + ("artist_status_audit",) + TABLES[3:] if status_audit or private_photos else TABLES
    if marketplace:
        tables += ("marketplace_sale_events",)
    if not source or len(source) > 500_000:
        raise ValueError("Missing or oversized snapshot source")
    expected = "const SNAP_TABLES = [" + ",".join(repr(table) for table in tables) + "];"
    if source.count(expected) != 1:
        raise ValueError("Unexpected snapshot table scope")
    format_expr = "SNAP_FORMAT" if private_photos else repr(format_name)
    if source.count(repr(format_name)) != (1 if private_photos else 3):
        raise ValueError("Unexpected format declaration or verification")
    if any(candidate != format_name for candidate in re.findall(r"41lokeren-v[0-9]+-[a-z0-9-]+", source)):
        raise ValueError("Legacy format may not be accepted in restore")
    for table in tables:
        if not re.search(r"(?m)^\s*'" + re.escape(table) + r"'\s*=>\s*\[", source):
            raise ValueError("Missing insert column contract: " + table)
    for table in (*FORBIDDEN, "marketplace_access"):
        if re.search(r"(?m)^\s*'" + re.escape(table) + r"'\s*=>\s*\[", source):
            raise ValueError("Authentication table included in catalog snapshot: " + table)
        if re.search(r"(?i)DELETE\s+FROM\s+`?" + re.escape(table) + r"`?", source):
            raise ValueError("Restore mutates live authentication table: " + table)
    if private_photos:
        if "const SNAP_FORMAT = " + repr(format_name) not in source or "submission_webp" in source:
            raise ValueError("Invalid private-photo snapshot source")
        for marker in ("snap_artist_photo_entry(", "artist_private_photo_write(", "$format=SNAP_FORMAT;"):
            if marker not in source:
                raise ValueError("Missing private-photo contract: " + marker)
    restore_tables = "'lot_images','seller_images','lots','lot_sellers','lot_categories','settings'"
    if marketplace:
        restore_tables = "'marketplace_sale_events'," + restore_tables
        if "'marketplace_sale_events'=>['id','lot_id','lot_number','event_type','previous_price','sale_price','actor_id','actor_name','occurred_at']" not in source:
            raise ValueError("Missing sale event restore column contract")
    for marker in (
        "foreach([" + restore_tables + "] as $table)",
        "if(($database['format']??null)!==" + format_expr + ")",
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
        raise SystemExit("Missing or unsafe protected snapshot source")
    if sys.argv[1:] not in ([], ["--status-audit"], ["--private-photos"], ["--marketplace"]):
        raise SystemExit("Unknown snapshot review option")
    status_audit = sys.argv[1:] == ["--status-audit"]
    review_source(path.read_text(encoding="utf-8"), status_audit=status_audit,
                  private_photos=sys.argv[1:] == ["--private-photos"], marketplace=sys.argv[1:] == ["--marketplace"])
    print("PASS: offline catalog snapshot contract; no release authority")


if __name__ == "__main__":
    main()
