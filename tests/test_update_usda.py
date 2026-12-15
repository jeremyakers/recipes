"""Fixture-only tests for the USDA updater."""

from __future__ import annotations

import fcntl
import io
import sqlite3
import subprocess
import sys
import tempfile
import unittest
import zipfile
from contextlib import closing
from pathlib import Path
from unittest.mock import patch

from tools import update_usda

UPDATER = Path(__file__).resolve().parents[1] / "tools" / "update_usda.py"


class UpdaterTests(unittest.TestCase):
    def setUp(self) -> None:
        scratch = tempfile.TemporaryDirectory()
        self.addCleanup(scratch.cleanup)
        self.folder = Path(scratch.name)
        self.archive = self.folder / "fixture.zip"
        self.database = self.folder / "usda # cache.sqlite"

    def write_archive(self, nutrient_rows: str = "27,1003,07.50") -> None:
        with zipfile.ZipFile(self.archive, "w") as archive:
            for name, contents in {
                "food": 'fdc_id,data_type,description\r\n27,branded_food,"Café, ""cold""\r\nbrew"\r\n'
                "81,foundation_food,Apple\r\n",
                "branded_food": "fdc_id,brand_owner,brand_name,gtin_upc\n27,North,Roasters,0000123\n",
                "food_portion": "fdc_id,measure_unit_id\n81,3\n",
                "food_nutrient": f"fdc_id,nutrient_id,amount\n{nutrient_rows}\n",
                "nutrient": "id,nutrient_nbr\n1003,0203\n",
                "measure_unit": "id,name\n3,cup\n",
                "extra-table": '\ufeffFDC ID,ingredient code,"a""b"\n27,0007,value\n',
            }.items():
                archive.writestr(f"release/{name}.csv", contents)
            archive.writestr("release/ignored.xlsx", "not a CSV")

    def run_updater(self) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            [sys.executable, str(UPDATER), "--archive", str(self.archive), "--database", str(self.database)],
            capture_output=True,
            text=True,
            check=False,
        )

    def build_fixture_database(self) -> None:
        self.write_archive()
        result = self.run_updater()
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_import_preserves_csv_data_and_builds_search_and_indexes(self) -> None:
        # Given a nested ZIP with the required tables and an additional table.
        self.write_archive()

        # When it is imported through the CLI.
        result = self.run_updater()

        # Then text survives unchanged, and both foods have searchable FTS rows.
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.database.stat().st_mode & 0o777, 0o664)
        with closing(sqlite3.connect(self.database)) as db:
            self.assertEqual(db.execute("SELECT gtin_upc FROM branded_food").fetchone(), ("0000123",))
            self.assertEqual(db.execute("SELECT amount FROM food_nutrient").fetchone(), ("07.50",))
            self.assertEqual(db.execute("SELECT nutrient_nbr FROM nutrient").fetchone(), ("0203",))
            self.assertEqual(
                db.execute('SELECT "FDC ID", "ingredient code", "a""b" FROM "extra-table"').fetchone(),
                ("27", "0007", "value"),
            )
            self.assertEqual(
                db.execute("SELECT rowid, description, brand FROM food_search WHERE food_search MATCH ?",
                           ("cafe brand:north brand:roasters",)).fetchall(),
                [(27, 'Café, "cold"\r\nbrew', "North Roasters")],
            )
            self.assertEqual(db.execute("SELECT brand FROM food_search WHERE rowid = 81").fetchone(), ("",))
            for table, column in (
                ("food", "fdc_id"), ("branded_food", "fdc_id"), ("food_portion", "fdc_id"),
                ("food_nutrient", "fdc_id"), ("nutrient", "id"), ("measure_unit", "id"),
            ):
                with self.subTest(table=table):
                    self.assertEqual(db.execute(f"SELECT typeof({column}) FROM {table} LIMIT 1").fetchone(),
                                     ("integer",))
                    plan = db.execute(f"EXPLAIN QUERY PLAN SELECT * FROM {table} WHERE {column} = 27").fetchone()
                    self.assertIn("INDEX", plan[3])

    def test_unchanged_archive_is_not_rebuilt(self) -> None:
        # Given an imported fixture.
        self.build_fixture_database()
        before = self.database.stat().st_ino

        # When the same archive is imported again.
        result = self.run_updater()

        # Then the original database remains in place.
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.database.stat().st_ino, before)

    def test_changed_archive_replaces_database_for_new_readers(self) -> None:
        # Given an open reader of the old database and a new archive.
        self.build_fixture_database()
        self.write_archive("27,1003,8.10")
        with closing(sqlite3.connect(self.database)) as old_reader:
            old_reader.execute("SELECT amount FROM food_nutrient").fetchone()

            # When the new archive is imported.
            result = self.run_updater()

            # Then only new readers see the refresh.
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertEqual(old_reader.execute("SELECT amount FROM food_nutrient").fetchone(), ("07.50",))
            with closing(sqlite3.connect(self.database)) as new_reader:
                self.assertEqual(new_reader.execute("SELECT amount FROM food_nutrient").fetchone(), ("8.10",))

    def test_bad_csv_leaves_published_database_intact(self) -> None:
        # Given an existing database and an archive with a short CSV row.
        self.build_fixture_database()
        before = self.database.read_bytes()
        self.write_archive("27,1003")
        files = set(self.folder.iterdir())

        # When the damaged archive is imported.
        result = self.run_updater()

        # Then nothing replaces the database or leaves staged files behind.
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.database.read_bytes(), before)
        self.assertEqual(set(self.folder.iterdir()), files)

    def test_refresh_does_not_start_while_another_holds_the_lock(self) -> None:
        # Given a refresh already holding the database's lock file.
        self.write_archive()
        with self.database.with_name(self.database.name + ".lock").open("ab") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)

            # When another CLI process attempts a refresh.
            result = self.run_updater()

            # Then it does not begin building the database.
            self.assertNotEqual(result.returncode, 0)
            self.assertFalse(self.database.exists())

    def test_download_selects_latest_full_csv_and_skips_unchanged_url(self) -> None:
        # Given a listing with older, non-full, and alternative-format releases.
        self.write_archive()
        listing_url = "https://fdc.nal.usda.gov/download-datasets/"
        archive_url = "https://fdc.nal.usda.gov/fdc-datasets/FoodData_Central_csv_2026-10-29.zip"
        listing = b"""
            <a href="/fdc-datasets/FoodData_Central_csv_2026-04-30.zip">Older</a>
            <a href="/fdc-datasets/FoodData_Central_csv_2026-10-29.zip">Current</a>
            <a href="/fdc-datasets/FoodData_Central_json_2027-04-29.zip">JSON</a>
            <a href="/fdc-datasets/FoodData_Central_branded_food_csv_2027-04-29.zip">Branded</a>
        """
        responses = {listing_url: listing, archive_url: self.archive.read_bytes()}
        requested: list[str] = []

        def open_fixture(url: str, *, timeout: int) -> io.BytesIO:
            requested.append(url)
            return io.BytesIO(responses[url])

        # When the updater runs twice against the same listed release.
        with patch.object(update_usda, "urlopen", side_effect=open_fixture):
            self.assertTrue(update_usda.refresh(self.database, None))
            before = self.database.stat().st_ino
            self.assertFalse(update_usda.refresh(self.database, None))

        # Then it downloads the newest full CSV once and leaves the first DB in place.
        self.assertEqual(requested, [listing_url, archive_url, listing_url])
        self.assertEqual(self.database.stat().st_ino, before)


if __name__ == "__main__":
    unittest.main()
