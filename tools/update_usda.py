#!/usr/bin/env python3
# /// script
# requires-python = ">=3.10"
# dependencies = []
# ///
# Run: python3 tools/update_usda.py --database PATH [--archive PATH]
"""Build and atomically refresh the local USDA FoodData Central database."""

from __future__ import annotations

import argparse
import csv
import fcntl
import hashlib
import io
import os
import re
import shutil
import sqlite3
import sys
import tempfile
import zipfile
from contextlib import closing
from html.parser import HTMLParser
from pathlib import Path, PurePosixPath
from typing import BinaryIO, Final
from urllib.parse import urljoin, urlsplit
from urllib.request import urlopen

DATASETS_PAGE: Final = "https://fdc.nal.usda.gov/download-datasets/"
ARCHIVE_PATH: Final = re.compile(r"/fdc-datasets/FoodData_Central_csv_\d{4}-\d{2}-\d{2}\.zip")
CORE_TABLES: Final = frozenset({"food", "branded_food", "food_portion", "food_nutrient", "nutrient", "measure_unit"})


class UpdateError(Exception):
    """The USDA dataset could not be found or imported."""


class ArchiveLinks(HTMLParser):
    """Collect links to full CSV releases on the dataset listing."""

    def __init__(self) -> None:
        super().__init__()
        self.links: list[str] = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        if tag != "a":
            return
        origin = urlsplit(DATASETS_PAGE)
        for name, href in attrs:
            if name == "href" and href:
                url = urljoin(DATASETS_PAGE, href)
                target = urlsplit(url)
                if (target.scheme, target.netloc) == (origin.scheme, origin.netloc) and ARCHIVE_PATH.fullmatch(
                    target.path,
                ):
                    self.links.append(url)


def latest_archive_url() -> str:
    with urlopen(DATASETS_PAGE, timeout=60) as response:
        listing = response.read().decode("utf-8")
    parser = ArchiveLinks()
    parser.feed(listing)
    if not parser.links:
        raise UpdateError("No full CSV archive found on the USDA downloads page.")
    return max(parser.links, key=lambda url: urlsplit(url).path)


def sql_identifier(name: str) -> str:
    return '"' + name.replace('"', '""') + '"'


def import_csv(db: sqlite3.Connection, source: BinaryIO, table: str) -> None:
    """Stream a table; only the indexed USDA IDs get numeric affinity."""
    with io.TextIOWrapper(source, encoding="utf-8-sig", newline="") as text:
        reader = csv.reader(text, strict=True)
        columns = next(reader, [])
        if not columns:
            raise UpdateError(f"{table}.csv has no header.")
        indexed_column = None
        if "fdc_id" in columns:
            indexed_column = "fdc_id"
        if table in {"nutrient", "measure_unit"} and "id" in columns:
            indexed_column = "id"
        definitions = ", ".join(
            f"{sql_identifier(column)} {'INTEGER' if column == indexed_column else 'TEXT'}"
            for column in columns
        )
        db.execute(f"CREATE TABLE {sql_identifier(table)} ({definitions})")
        placeholders = ", ".join("?" for _ in columns)
        try:
            db.executemany(
                f"INSERT INTO {sql_identifier(table)} VALUES ({placeholders})",
                (row for row in reader if row),
            )
        except (csv.Error, UnicodeError, sqlite3.ProgrammingError) as error:
            raise UpdateError(f"{table}.csv, near line {reader.line_num}: {error}") from error
        if indexed_column is not None:
            index = sql_identifier(f"idx_{table}_{indexed_column}")
            db.execute(f"CREATE INDEX {index} ON {sql_identifier(table)} ({sql_identifier(indexed_column)})")


def build_database(
    database: Path,
    archive: zipfile.ZipFile,
    metadata: tuple[tuple[str, str], ...],
) -> None:
    csv.field_size_limit(sys.maxsize)
    with closing(sqlite3.connect(database)) as db:
        # This database is disposable until the complete build is published.
        db.execute("PRAGMA journal_mode = OFF")
        db.execute("PRAGMA temp_store = MEMORY")
        with db:
            db.execute("BEGIN")
            tables: set[str] = set()
            for member in archive.infolist():
                path = PurePosixPath(member.filename)
                if not member.is_dir() and path.suffix.lower() == ".csv":
                    with archive.open(member) as source:
                        import_csv(db, source, path.stem)
                    tables.add(path.stem)
            missing = CORE_TABLES - tables
            if missing:
                raise UpdateError("USDA archive is missing tables: " + ", ".join(sorted(missing)))
            if db.execute("SELECT 1 FROM food LIMIT 1").fetchone() is None:
                raise UpdateError("The USDA food table is empty.")

            db.execute("CREATE VIRTUAL TABLE food_search USING fts5(description, brand, tokenize='unicode61')")
            db.execute("""
                INSERT INTO food_search(rowid, description, brand)
                SELECT f.fdc_id, f.description,
                       trim(coalesce(b.brand_owner, '') || ' ' || coalesce(b.brand_name, ''))
                FROM food AS f
                LEFT JOIN branded_food AS b ON b.fdc_id = f.fdc_id
            """)
            db.execute("CREATE TABLE usda_metadata (key TEXT PRIMARY KEY, value TEXT NOT NULL)")
            db.executemany("INSERT INTO usda_metadata (key, value) VALUES (?, ?)", metadata)


def refresh(database: Path, archive_path: Path | None) -> bool:
    """Return whether a new database was installed."""
    lock_path = database.with_name(database.name + ".lock")
    # Keep the lock file so restarts never lock different inodes for the same DB.
    with lock_path.open("ab") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError as error:
            raise UpdateError(f"Another USDA refresh is already running for {database}.") from error

        previous: dict[str, str] = {}
        if database.exists():
            try:
                with closing(sqlite3.connect(database.as_uri() + "?mode=ro", uri=True)) as existing:
                    previous = dict(existing.execute("SELECT key, value FROM usda_metadata"))
            except sqlite3.DatabaseError:
                # An older or unreadable database cannot establish freshness.
                previous = {}
        archive_url = latest_archive_url() if archive_path is None else ""
        if archive_url and previous.get("archive_url") == archive_url:
            return False

        with tempfile.TemporaryDirectory(prefix=".usda-", dir=database.parent) as staging:
            stage = Path(staging)
            if archive_path is None:
                download = stage / "download.zip"
                with urlopen(archive_url, timeout=60) as response, download.open("wb") as output:
                    shutil.copyfileobj(response, output, length=1024 * 1024)
                source_path = download
            else:
                source_path = archive_path

            replacement = stage / "usda.sqlite"
            with source_path.open("rb") as source:
                digest = hashlib.sha256()
                for block in iter(lambda: source.read(1024 * 1024), b""):
                    digest.update(block)
                checksum = digest.hexdigest()
                if archive_path is not None and previous.get("archive_sha256") == checksum:
                    return False
                with zipfile.ZipFile(source) as archive:
                    build_database(replacement, archive, (("archive_url", archive_url), ("archive_sha256", checksum)))

            replacement.chmod(0o664)  # USDA data is public; directory access is managed separately.
            with replacement.open("rb") as built:
                os.fsync(built.fileno())
            replacement.replace(database)
            return True


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--database", type=Path, required=True, help="SQLite database to publish")
    parser.add_argument("--archive", type=Path, help="use a local USDA full CSV ZIP instead of downloading")
    args = parser.parse_args()
    try:
        database: Path = args.database.resolve()
        archive: Path | None = args.archive
        changed = refresh(database, archive)
    except (OSError, UpdateError, UnicodeError, csv.Error, sqlite3.Error, zipfile.BadZipFile) as error:
        print(f"USDA update failed: {error}", file=sys.stderr)
        return 1
    print(f"{'Updated' if changed else 'Already up to date:'} {database}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
