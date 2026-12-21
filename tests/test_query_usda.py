"""Fixture-only checks: python3 -m unittest discover -s tests -p test_query_usda.py."""

from contextlib import closing
import json
from pathlib import Path
import sqlite3
import subprocess
import sys
from tempfile import TemporaryDirectory
import unittest


SCRIPT = Path(__file__).resolve().parents[1] / "tools" / "query_usda.py"


class QueryUSDATest(unittest.TestCase):
    def setUp(self) -> None:
        directory = TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.database = Path(directory.name) / "catalog #1?.sqlite"
        with closing(sqlite3.connect(self.database)) as db, db:
            db.executescript("""
                CREATE TABLE food (
                    fdc_id INTEGER PRIMARY KEY, data_type TEXT, description TEXT
                );
                CREATE TABLE branded_food (
                    fdc_id INTEGER PRIMARY KEY, brand_owner TEXT, brand_name TEXT,
                    serving_size TEXT, serving_size_unit TEXT, household_serving_fulltext TEXT, ingredients TEXT
                );
                CREATE TABLE food_nutrient (
                    id TEXT, fdc_id INTEGER, nutrient_id TEXT, amount TEXT
                );
                CREATE TABLE nutrient (
                    id INTEGER PRIMARY KEY, name TEXT, nutrient_nbr TEXT, unit_name TEXT
                );
                CREATE TABLE food_portion (
                    id TEXT, fdc_id INTEGER, seq_num TEXT, amount TEXT,
                    measure_unit_id TEXT, portion_description TEXT, modifier TEXT,
                    gram_weight TEXT
                );
                CREATE TABLE measure_unit (id INTEGER PRIMARY KEY, name TEXT);
                CREATE VIRTUAL TABLE food_search USING fts5(description, brand, tokenize='unicode61');
                INSERT INTO food VALUES
                    (1, 'foundation_food', 'Celery, raw'),
                    (2, 'sr_legacy_food', 'Celery, cooked, boiled, drained, without salt'),
                    (3, 'branded_food', 'FRESH CELERY'),
                    (4, 'survey_fndds_food', 'Celery, cooked'),
                    (5, 'sr_legacy_food', 'Soup, cream of celery'),
                    (6, 'foundation_food', 'Squash, summer, yellow, includes skin, raw'),
                    (7, 'foundation_food', 'Peppers, bell, yellow, raw'),
                    (8, 'foundation_food', 'Peppers, bell, red, raw'),
                    (9, 'sr_legacy_food', 'Peppers, hot chili, red, raw'),
                    (10, 'foundation_food', 'Mushrooms, white button'),
                    (11, 'branded_food', 'CHERRY TOMATOES'),
                    (12, 'foundation_food', 'Oats, whole grain, rolled, old fashioned'),
                    (13, 'branded_food', 'ROLLED OATS'),
                    (14, 'branded_food', 'OATS, HONEY GRANOLA'),
                    (15, 'sr_legacy_food', 'Sauce, cherry tomato'),
                    (16, 'branded_food', 'CELERY, COOKED'),
                    (17, 'foundation_food', 'Mushroom, oyster');
                INSERT INTO branded_food VALUES
                    (3, 'Example Foods', 'Harvest', 85, 'g', '1 cup', ''),
                    (11, '', 'Harvest', NULL, '', '', 'Tomatoes, oil'),
                    (13, 'Example Mills LLC', 'Oatfield', 40, 'GRM', '1/2 cup', ''),
                    (14, 'Another Company', 'Another', 32, 'g', '1/3 cup', ''),
                    (16, '', '', NULL, '', '', '');
                INSERT INTO food_search(rowid, description, brand)
                    SELECT f.fdc_id, f.description, coalesce(b.brand_owner || ' ' || b.brand_name, '')
                    FROM food f LEFT JOIN branded_food b USING (fdc_id);
                INSERT INTO nutrient VALUES
                    (1003, 'Protein', '203', 'G'),
                    (2047, 'Energy (Atwater General Factors)', '957', 'KCAL');
                INSERT INTO food_nutrient VALUES
                    (99, 1, 1003, 0.69), (98, 1, 2047, 16), (101, 13, 1003, 12.5),
                    (102, 4, 1003, 0.82);
                INSERT INTO measure_unit VALUES (1000, 'cup'), (9999, 'undetermined');
                INSERT INTO food_portion VALUES
                    (105, 1, 1, 1, 1000, '', 'chopped', 101),
                    (104, 1, 10, 1, 9999, '', 'stalk', 40),
                    (107, 1, 2, 1, 9999, '', 'leaf', 2),
                    (106, 4, 1, NULL, 9999, '1/2 cup, diced', '', 75);
            """)

    def run_reader(self, request: str) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            [sys.executable, "-I", str(SCRIPT), "--database", str(self.database)],
            input=request, text=True, capture_output=True, check=False,
        )

    def test_search_prefers_relevant_generic_food_and_preserves_order(self) -> None:
        response = self.run_reader(json.dumps({"queries": [
            "celery", "cooked celery", "yellow squash", "yellow pepper", "red peppers",
            "mushroom", "cherry tomato", "oats", "ZZZxyz", '"***"', "celery",
        ], "ids": []}))
        self.assertEqual(response.returncode, 0, response.stderr)
        results = json.loads(response.stdout)["results"]
        self.assertEqual([matches[0]["fdcId"] if matches else None for matches in results],
                         [1, 2, 6, 7, 8, 10, 11, 12, None, None, 1])
        self.assertIn({"fdcId": 4, "description": "Celery, cooked", "portions": ["1/2 cup, diced"],
                       "dataType": "Survey (FNDDS)"}, results[1])
        self.assertIn({"fdcId": 3, "description": "FRESH CELERY",
                       "dataType": "Branded", "brandOwner": "Example Foods"}, results[0])

    def test_brand_name_or_owner_can_identify_a_product(self) -> None:
        response = self.run_reader(json.dumps(
            {"queries": ["Oatfield oats", "Example Mills oats"], "ids": []},
        ))
        self.assertEqual(response.returncode, 0, response.stderr)
        results = json.loads(response.stdout)["results"]
        self.assertEqual([matches[0]["fdcId"] for matches in results], [13, 13])

    def test_flavored_products_cannot_crowd_out_plain_scallions(self) -> None:
        with closing(sqlite3.connect(self.database)) as db, db:
            db.execute("INSERT INTO food VALUES (100,'sr_legacy_food','Onions, spring or scallions, raw')")
            db.execute("INSERT INTO food_search(rowid,description,brand) VALUES (100,'Onions, spring or scallions, raw','')")
            for number in range(101, 115):
                label = f"Scallion cream cheese {number}"
                db.execute("INSERT INTO food VALUES (?, 'branded_food', ?)", (number, label))
                db.execute("INSERT INTO food_search(rowid,description,brand) VALUES (?, ?, '')", (number, label))
        result = self.run_reader('{"queries":["scallions"],"ids":[]}')
        self.assertIn(100, [entry["fdcId"] for entry in json.loads(result.stdout)["results"][0]])

    def test_plural_brand_query_keeps_the_named_food_among_many_singular_variants(self) -> None:
        with closing(sqlite3.connect(self.database)) as db, db:
            for food_id in range(100, 230):
                db.execute("INSERT INTO food VALUES (?, 'branded_food', 'OAT FLOUR')", (food_id,))
                db.execute("INSERT INTO branded_food VALUES (?, 'Example', 'Oatfield', 40, 'g', '', '')", (food_id,))
                db.execute("INSERT INTO food_search(rowid,description,brand) VALUES (?, 'OAT FLOUR', 'Oatfield')",
                           (food_id,))
        response = self.run_reader('{"queries":["Oatfield oats"],"ids":[]}')
        foods = json.loads(response.stdout)["results"][0]
        self.assertIn(13, [food["fdcId"] for food in foods])
        self.assertEqual(sum(food["description"] == "OAT FLOUR" for food in foods), 1)

    def test_variety_in_measured_portion_and_packaged_ingredients_are_visible(self) -> None:
        with closing(sqlite3.connect(self.database)) as db, db:
            db.execute("DELETE FROM food_search WHERE rowid=15")
            db.execute("INSERT INTO food VALUES (20,'sr_legacy_food','Tomatoes, raw')")
            db.execute("INSERT INTO food_portion VALUES (120,20,1,1,9999,'','cup cherry tomatoes',149)")
        response = self.run_reader('{"queries":["cherry tomatoes"],"ids":[]}')
        options = json.loads(response.stdout)["results"][0]
        self.assertEqual(options[0]['portions'], ['cup cherry tomatoes'])
        self.assertEqual(options[1]['ingredients'], 'Tomatoes, oil')

    def test_detail_preserves_nutrient_ids_portions_and_serving(self) -> None:
        response = self.run_reader('{"queries":[],"ids":[1,4,13,99999,1]}')
        self.assertEqual(response.returncode, 0, response.stderr)
        foods = json.loads(response.stdout)["foods"]
        self.assertEqual(set(foods), {"1", "4", "13"})
        self.assertEqual(foods["1"]["dataType"], "Foundation")
        self.assertEqual({entry["nutrient"]["id"]: (entry["nutrient"]["number"], entry["amount"])
                          for entry in foods["1"]["foodNutrients"]},
                         {1003: ("203", 0.69), 2047: ("957", 16)})
        self.assertEqual([portion["id"] for portion in foods["1"]["foodPortions"]], [105, 107, 104])
        self.assertEqual(foods["1"]["foodPortions"][0]["measureUnit"]["name"], "cup")
        self.assertEqual(foods["1"]["foodPortions"][0]["gramWeight"], 101)
        self.assertEqual(foods["4"]["foodPortions"][0]["portionDescription"], "1/2 cup, diced")
        self.assertEqual((foods["13"]["servingSize"], foods["13"]["servingSizeUnit"],
                          foods["13"]["householdServingFullText"]), (40, "GRM", "1/2 cup"))
        self.assertEqual(foods["13"]["foodPortions"], [])

    def test_missing_database_fails_without_creating_a_file(self) -> None:
        self.database.unlink()
        response = self.run_reader('{"queries":["celery"],"ids":[]}')
        self.assertNotEqual(response.returncode, 0)
        self.assertIn("unable to open database file", response.stderr)
        self.assertFalse(self.database.exists())
        self.assertEqual(response.stdout, "")

    def test_invalid_request_does_not_publish_a_result(self) -> None:
        response = self.run_reader('{"queries":[],"ids":[true]}')
        self.assertNotEqual(response.returncode, 0)
        self.assertIn("ids must be an array of integers", response.stderr)
        self.assertEqual(response.stdout, "")
