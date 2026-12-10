#!/usr/bin/env python3
"""Import a personal eBird life list into the station's birds.db.

eBird -> My eBird -> "Download My Data" emails a zip holding MyEBirdData.csv.
Merlin's life list includes eBird checklists, so this one file covers both.

    python3 ~/BirdNET-Pi/scripts/import_ebird_lifelist.py --csv ~/MyEBirdData.csv

Run it as the station user (the one that owns birds.db). It adds two things to
birds.db and never touches the station's own `detections` table:

  ebird_sightings  one row per eBird sighting. Each import replaces the whole
                   table, so re-importing a fresh download is always safe.
                   "Clear data" (createdb.sh) only drops `detections`, so this
                   table survives it.
  sightings        a view of both sources with a `Source` column:
                   'station' rows come from `detections`, 'ebird' rows from
                   `ebird_sightings`.

      SELECT Source, Date, Com_Name FROM sightings ORDER BY Date DESC;

The /LifeList page reads the table through birdnet-api.php?action=ebird, which
publishes species, dates and state codes only. Location names and coordinates
stay in the database.

Yard-lifer check (for cron): prints species the station heard in the last N
hours that are not on the life list, and exits 1 when there are any.

    python3 ~/BirdNET-Pi/scripts/import_ebird_lifelist.py --alert-hours 1
"""
import argparse
import csv
import datetime as dt
import os
import sqlite3
import sys

REPO = os.path.dirname(os.path.dirname(os.path.realpath(__file__)))
DEFAULT_DB = os.path.join(REPO, "scripts", "birds.db")

# eBird scientific name -> BirdNET (V2.4 labels) scientific name, where the two
# taxonomies disagree. Sci_Name is stored under the BirdNET name so it matches
# `detections`; the eBird name is kept in Ebird_Sci_Name. Add a pair here if a
# bird you know the station heard lands in the wrong section of /LifeList.
EBIRD_TO_BIRDNET = {
    "Vireo swainsoni": "Vireo gilvus",  # Western Warbling Vireo split
}

SCHEMA = """
CREATE TABLE IF NOT EXISTS ebird_sightings (
  Submission_ID  TEXT NOT NULL,
  Date           DATE NOT NULL,
  Time           TIME,
  Sci_Name       TEXT NOT NULL,
  Com_Name       TEXT NOT NULL,
  Ebird_Sci_Name TEXT NOT NULL,
  Taxon_Order    REAL,
  Count          TEXT,
  State          TEXT,
  County         TEXT,
  Location       TEXT,
  Lat            REAL,
  Lon            REAL,
  Protocol       TEXT,
  Imported_At    TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS ebird_sightings_Sci_Name ON ebird_sightings (Sci_Name);
CREATE INDEX IF NOT EXISTS ebird_sightings_Date ON ebird_sightings (Date DESC);
DROP VIEW IF EXISTS sightings;
CREATE VIEW sightings AS
  SELECT 'station' AS Source, Date, Time, Sci_Name, Com_Name, Confidence,
         Lat, Lon, NULL AS Location, File_Name AS Reference
    FROM main.detections
  UNION ALL
  SELECT 'ebird' AS Source, Date, Time, Sci_Name, Com_Name, NULL AS Confidence,
         Lat, Lon, Location, Submission_ID AS Reference
    FROM main.ebird_sightings;
"""


def species_name(raw):
    # Drop subspecies/forms ("Junco hyemalis [oreganus Group]" -> "Junco hyemalis").
    parts = (raw or "").split()
    return " ".join(parts[:2]) if len(parts) >= 2 else ""


def clock(raw):
    # eBird writes "06:13 AM"; the station writes "06:13:00".
    raw = (raw or "").strip()
    for fmt in ("%I:%M %p", "%H:%M", "%H:%M:%S"):
        try:
            return dt.datetime.strptime(raw, fmt).strftime("%H:%M:%S")
        except ValueError:
            pass
    return None


def number(raw):
    try:
        return float(raw)
    except (TypeError, ValueError):
        return None


def read_csv(path, imported_at):
    rows = []
    with open(path, encoding="utf-8-sig", newline="") as f:
        reader = csv.DictReader(f)
        need = {"Submission ID", "Common Name", "Scientific Name", "Date"}
        if not need.issubset(reader.fieldnames or []):
            sys.exit(f"{path} does not look like an eBird 'Download My Data' file")
        for r in reader:
            raw_sci = r["Scientific Name"]
            ebird_sci = species_name(raw_sci)
            # Skip spuhs ("Empidonax sp."), slashes and hybrids: not countable species.
            if not ebird_sci or ebird_sci.endswith(" sp.") or "/" in raw_sci or " x " in raw_sci:
                continue
            rows.append((
                r["Submission ID"], r["Date"], clock(r.get("Time")),
                EBIRD_TO_BIRDNET.get(ebird_sci, ebird_sci), r["Common Name"], ebird_sci,
                number(r.get("Taxonomic Order")), r.get("Count") or None,
                r.get("State/Province") or None, r.get("County") or None,
                r.get("Location") or None, number(r.get("Latitude")),
                number(r.get("Longitude")), r.get("Protocol") or None, imported_at,
            ))
    return rows


def connect(db_path, readonly=False):
    if not os.path.isfile(db_path):
        sys.exit(f"Station database not found: {db_path}")
    uri = f"file:{db_path}" + ("?mode=ro" if readonly else "")
    con = sqlite3.connect(uri, uri=True, timeout=15)  # the station may be mid-insert
    return con


def import_csv(db_path, csv_path):
    imported_at = dt.datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    rows = read_csv(csv_path, imported_at)
    if not rows:
        sys.exit("No species rows found in the CSV; nothing imported")
    con = connect(db_path)
    con.isolation_level = None  # manage the transaction by hand
    try:
        # One transaction: the page never sees a half-imported list, and a
        # failure leaves the previous import in place.
        con.execute("BEGIN IMMEDIATE")
        try:
            for statement in SCHEMA.split(";"):
                if statement.strip():
                    con.execute(statement)
            con.execute("DELETE FROM ebird_sightings")
            con.executemany(
                "INSERT INTO ebird_sightings (Submission_ID, Date, Time, Sci_Name, Com_Name, "
                "Ebird_Sci_Name, Taxon_Order, Count, State, County, Location, Lat, Lon, "
                "Protocol, Imported_At) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)", rows)
            con.execute("COMMIT")
        except BaseException:
            con.execute("ROLLBACK")
            raise
        species = con.execute("SELECT COUNT(DISTINCT Sci_Name) FROM ebird_sightings").fetchone()[0]
    finally:
        con.close()
    print(f"Imported {len(rows)} eBird sightings ({species} species) into {db_path}")


def yard_lifers(db_path, hours, min_conf):
    con = connect(db_path, readonly=True)
    try:
        has_table = con.execute(
            "SELECT 1 FROM sqlite_master WHERE type='table' AND name='ebird_sightings'").fetchone()
        if not has_table:
            sys.exit("No eBird list in the database yet; run with --csv first")
        since = (dt.datetime.now() - dt.timedelta(hours=hours)).strftime("%Y-%m-%d %H:%M:%S")
        return con.execute(
            "SELECT d.Sci_Name, d.Com_Name, COUNT(*), MAX(d.Confidence), MAX(d.Date||' '||d.Time) "
            "FROM detections d WHERE d.Confidence >= ? "
            "AND DATETIME(d.Date||' '||d.Time) >= DATETIME(?) "
            "AND d.Sci_Name NOT IN (SELECT Sci_Name FROM ebird_sightings) "
            "GROUP BY d.Sci_Name ORDER BY COUNT(*) DESC", (min_conf, since)).fetchall()
    finally:
        con.close()


def main():
    ap = argparse.ArgumentParser(description=__doc__,
                                 formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--csv", help="MyEBirdData.csv from eBird 'Download My Data'")
    ap.add_argument("--db", default=DEFAULT_DB, help=f"station database (default {DEFAULT_DB})")
    ap.add_argument("--alert-hours", type=float,
                    help="report station species from the last N hours not on the life list")
    ap.add_argument("--min-conf", type=float, default=0.7,
                    help="ignore detections below this confidence for alerts (default 0.7)")
    a = ap.parse_args()
    if not a.csv and not a.alert_hours:
        ap.error("give --csv to import, --alert-hours to check, or both")

    if a.csv:
        import_csv(a.db, os.path.expanduser(a.csv))

    if a.alert_hours:
        hits = yard_lifers(a.db, a.alert_hours, a.min_conf)
        for sci, com, n, conf, last in hits:
            print(f"Possible yard lifer: {com} ({sci}), {n} detection(s), "
                  f"best {conf:.2f}, last {last}")
        sys.exit(1 if hits else 0)


if __name__ == "__main__":
    main()
