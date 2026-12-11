#!/usr/bin/env python3
"""Static structure counts, not a PHP parser or a test runner."""
import argparse
import io
import json
import re
import subprocess
import tarfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
# Literal keys/prefixes, including keys composed through constants or variables.
# Keep this inventory current when introducing a new property or state setting.
PROPERTIES = """
saved_ notice_ method_ duplicate_ removal_ save_sequence setup customer_create
invoice_binding_ subscription_ auto_pay_default auto_pay_card auto_pay_gen
auto_pay_consent_ auto_pay_pending dispute_suspended dispute_paid_through
dispute_bill dispute_evidence_due payment_alert_ renewal_ checkout_
""".split()
STATE = "notice_cursor_ webhook_continuity webhook_claim webhook_events".split()
COLUMN_TYPES = set("""
id increments bigIncrements integer bigInteger smallInteger tinyInteger
unsignedBigInteger unsignedInteger unsignedTinyInteger unsignedSmallInteger
boolean string char text longText mediumText json jsonb date dateTime timestamp
decimal float double binary uuid foreignId foreignUuid enum time
""".split())


def sources(rev):
    if rev is None:
        return {str(p.relative_to(ROOT)): p.read_text()
                for directory in ("extension/AeStripe", "tests")
                for p in (ROOT / directory).rglob("*")
                if p.is_file() and p.suffix in (".php", ".mjs", ".py", ".json")}
    archive = subprocess.check_output(
        ["git", "archive", rev, "extension/AeStripe", "tests"], cwd=ROOT)
    with tarfile.open(fileobj=io.BytesIO(archive)) as tar:
        return {m.name: tar.extractfile(m).read().decode()
                for m in tar if m.isfile() and Path(m.name).suffix
                in (".php", ".mjs", ".py", ".json")}


def schema(migrations):
    """Replay Blueprint operations in up(), excluding native tables.

    A table may be named by a literal, a class constant or a local variable assigned a literal in the same file."""
    tables = {}
    for _, source in sorted(migrations.items()):
        up = re.split(r"\bfunction\s+down\s*\(", source, maxsplit=1)[0]
        aliases = {f"self::{k}": v for k, v in re.findall(r"\bconst\s+(\w+)\s*=\s*['\"]([^'\"]+)['\"]", source)}
        aliases.update((f"${k}", v) for k, v in re.findall(r"\$(\w+)\s*=\s*['\"]([^'\"]+)['\"]", up))
        # A new Schema operation ends the previous Blueprint's scope.
        chunks = re.split(r"Schema::(create|table|dropIfExists|drop|rename)\s*\(\s*(['\"][^'\"]+['\"]|self::\w+|\$\w+)", up)
        for action, name, body in zip(chunks[1::3], chunks[2::3], chunks[3::3]):
            name = name.strip("'\"") if name[0] in "'\"" else aliases.get(name, "")
            if action == "rename":
                target = re.match(r"\s*,\s*['\"]([^'\"]+)['\"]", body)
                if name in tables and target:
                    tables[target[1]] = tables.pop(name)
                continue
            if not name.startswith("ae_stripe_"):
                continue
            if action in ("drop", "dropIfExists"):
                tables.pop(name, None)
                continue
            columns = tables.setdefault(name, set())
            for method, args in re.findall(r"\$table->(\w+)\(([^)]*)\)", body):
                names = re.findall(r"['\"]([^'\"]+)['\"]", args)
                if method in COLUMN_TYPES:
                    columns.add(names[0] if names else "id")
                elif method in ("timestamps", "timestampsTz", "nullableTimestamps"):
                    columns.update(("created_at", "updated_at"))
                elif method == "softDeletes":
                    columns.add(names[0] if names else "deleted_at")
                elif method == "dropColumn":
                    columns.difference_update(names)
                elif method == "renameColumn":
                    columns.discard(names[0])
                    columns.add(names[1])
                elif method == "dropTimestamps":
                    columns.difference_update(("created_at", "updated_at"))
                elif method == "dropSoftDeletes":
                    columns.discard(names[0] if names else "deleted_at")
    return tables


def metrics(files):
    prod = {p.removeprefix("extension/AeStripe/"): s for p, s in files.items()
            if p.startswith("extension/AeStripe/") and p.endswith(".php")}
    migrations = {p: s for p, s in prod.items() if p.startswith("database/migrations/")}
    tests = {p: s for p, s in files.items() if p.startswith("tests/")
             and "/fixtures/" not in p and p.endswith((".php", ".mjs", ".py"))}
    rows = {}
    lines = lambda s: len(s.splitlines())
    rows["Production lines"] = sum(map(lines, prod.values()))
    rows["Production files"] = len(prod)
    folders = sorted({p.split("/")[0] if "/" in p else "(root)" for p in prod})
    for folder in folders:
        owned = [s for p, s in prod.items()
                 if (p.split("/")[0] if "/" in p else "(root)") == folder]
        rows[f"Owner {folder} (lines / files)"] = f"{sum(map(lines, owned))} / {len(owned)}"
    large = {p: lines(s) for p, s in prod.items() if lines(s) > 400}
    rows["Files over 400 lines"] = len(large)
    for path, count in sorted(large.items()):
        rows[f"Large {path}"] = count
    rows["Traits"] = sum(len(re.findall(r"^\s*trait\s+\w+", s, re.M)) for s in prod.values())
    tables = schema(migrations)
    rows["Migrations"] = len(migrations)
    rows["Own tables"] = len(tables)
    rows["Own columns"] = sum(map(len, tables.values()))
    for name, columns in sorted(tables.items()):
        rows[f"Columns {name}"] = len(columns)
    source = "\n".join(s for p, s in prod.items() if p not in migrations)
    # A key prefix may end at a separator or a LIKE wildcard: 'ae_stripe_notice_%', 'ae_stripe_dispute_bill:'.
    find = lambda text: set(re.findall(r"['\"]((?:ae_stripe_|stripe_|has_stripe_)[a-z_]+)[:%]?['\"]", text))
    literals = find(source)
    props = sorted(literals & {"ae_stripe_" + key for key in PROPERTIES})
    # Families that only migrations still name: old keys they copy or delete, not current owners.
    old = sorted(find("\n".join(migrations.values())) & {"ae_stripe_" + key for key in PROPERTIES} - literals)
    state = sorted(literals & {"ae_stripe_" + key for key in STATE})
    settings = sorted(set(re.findall(r"['\"]name['\"]\s*=>\s*['\"](stripe_\w+)['\"]", source)))
    bundled = sorted(literals & {"stripe_id", "has_stripe_subscription"})
    # Settings are the visible config fields only, not internal or legacy reads.
    for name, keys in [("Own properties", props), ("Migration-only properties", old), ("Bundled properties", bundled),
                       ("Gateway settings", settings), ("Gateway state", state)]:
        rows[name] = len(keys)
        rows[f"{name} families"] = ", ".join(keys)
    rows["Test files (excluding fixtures)"] = len(tests)
    rows["Test lines (excluding fixtures)"] = sum(map(lines, tests.values()))
    rows["Fixture lines"] = sum(lines(s) for p, s in files.items() if p.startswith("tests/fixtures/"))
    rows["PHP check/assert call sites"] = sum(len(re.findall(r"\b(?:check|assert\w*)\s*\(", s))
                                             for p, s in tests.items() if p.endswith(".php"))
    rows["JS assert/expect call sites"] = sum(len(re.findall(r"\b(?:assert\.\w+|expect)\s*\(", s))
                                            for p, s in tests.items() if p.endswith(".mjs"))
    # Duplicate-owner patterns skip the one file that owns the access.
    for label, pattern, owner in [
        # The property key in a query or write, as tests/architecture.php guards it; audit fields share the name.
        ("Customer Stripe id property access", r"['\"]key['\"]\s*(?:,|=>)\s*['\"]stripe_id['\"]", "Cards/Customers.php"),
        ("Direct gateway lookups", r"Gateway::where\(\s*['\"]extension['\"]\s*,\s*['\"]AeStripe['\"]", "Stripe/Settings.php"),
        ("Idempotency window literals", r"\b23\s*\*\s*3600\b", "Stripe/Claim.php"),
        ("Direct user locks", r"ExtensionLocks::transaction\(\s*['\"]user:", None),
        ("Direct outbox access", r"DB::table\(\s*['\"]ae_stripe_outbox['\"]", "Notices/Outbox.php"),
        ("Payment lock calls", r"PaymentLock::withPaymentLock\(", None),
        ("Row locks", r"->lockForUpdate\(", None),
    ]:
        counts = [len(re.findall(pattern, s)) for p, s in prod.items() if p != owner]
        rows[f"{label} (sites / files)"] = f"{sum(counts)} / {sum(c > 0 for c in counts)}"
    return rows


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--json", action="store_true", help="output JSON instead of a table")
    parser.add_argument("--diff", metavar="REV", help="compare a git revision to the working checkout")
    args = parser.parse_args()
    current = metrics(sources(None))
    data = {args.diff: metrics(sources(args.diff)), "checkout": current} if args.diff else {"checkout": current}
    if args.json:
        print(json.dumps(data, indent=2))
        return
    keys = dict.fromkeys(k for rows in data.values() for k in rows)
    width = max(map(len, keys))
    columns = [max(len(label), *(len(str(v)) for v in rows.values())) for label, rows in data.items()]
    print(f"{'Metric':<{width}}  " + "  ".join(f"{label:<{w}}" for label, w in zip(data, columns)))
    for key in keys:
        print(f"{key:<{width}}  " + "  ".join(f"{str(rows.get(key, '-')):<{w}}"
                                             for rows, w in zip(data.values(), columns)))


if __name__ == "__main__":
    main()
