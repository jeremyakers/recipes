#!/usr/bin/env python3
# /// script
# requires-python = ">=3.10"
# dependencies = []
# ///
# Run: python3 tools/query_usda.py --database PATH < request.json

"""Search a local USDA catalog and return the fields used by usda_food_details."""

from __future__ import annotations

import argparse
from contextlib import closing
from dataclasses import dataclass
import json
from pathlib import Path
import re
import sqlite3
import sys
from typing import Final, NewType, TypedDict
import unicodedata


FdcId = NewType("FdcId", int)
DATA_TYPES: Final = {
    "foundation_food": "Foundation",
    "sr_legacy_food": "SR Legacy",
    "survey_fndds_food": "Survey (FNDDS)",
    "branded_food": "Branded",
    "experimental_food": "Experimental",
}
TYPE_ORDER: Final = ("foundation_food", "sr_legacy_food", "survey_fndds_food",
                     "experimental_food", "branded_food")
COOKED: Final = frozenset({"cooked", "boiled", "steamed", "baked", "roasted", "grilled",
                           "sauteed", "fried", "microwaved"})
OTHER_PREPARATION: Final = frozenset({"dried", "canned", "frozen", "pickled", "puffed"})
SPECIALTY: Final = frozenset({"hot", "chili", "chile", "ultraviolet", "flavored"})
COMMON_MUSHROOM: Final = frozenset({"white", "button"})
RESULT_LIMIT: Final = 10


class _FoodRequired(TypedDict):
    fdcId: FdcId
    description: str
    dataType: str


class FoodSummary(_FoodRequired, total=False):
    brandOwner: str
    ingredients: str
    portions: list[str]


class Nutrient(TypedDict):
    id: int
    name: str
    number: str
    unitName: str


class FoodNutrient(TypedDict):
    id: int
    nutrient: Nutrient
    amount: float | None


class MeasureUnit(TypedDict):
    id: int
    name: str


class Portion(TypedDict):
    id: int
    amount: float | None
    measureUnit: MeasureUnit | None
    portionDescription: str | None
    modifier: str | None
    gramWeight: float | None


class _DetailRequired(FoodSummary):
    foodNutrients: list[FoodNutrient]
    foodPortions: list[Portion]


class FoodDetail(_DetailRequired, total=False):
    servingSize: float | None
    servingSizeUnit: str | None
    householdServingFullText: str | None


class Response(TypedDict):
    results: list[list[FoodSummary]]
    foods: dict[str, FoodDetail]


class RequestError(Exception):
    """The JSON request does not match the CLI input format."""


@dataclass(frozen=True, slots=True)
class Request:
    queries: tuple[str, ...]
    ids: tuple[FdcId, ...]

    @classmethod
    def from_stdin(cls) -> Request:
        payload = json.load(sys.stdin)
        if not isinstance(payload, dict):
            raise RequestError("expected a JSON object")
        queries, ids = payload.get("queries"), payload.get("ids")
        if not isinstance(queries, list) or not all(isinstance(query, str) for query in queries):
            raise RequestError("queries must be an array of strings")
        if not isinstance(ids, list) or not all(type(fdc_id) is int for fdc_id in ids):
            raise RequestError("ids must be an array of integers")
        # No SQLite INTEGER can equal an ID outside the signed 64-bit range.
        return cls(tuple(queries),
                   tuple(dict.fromkeys(FdcId(fdc_id) for fdc_id in ids if 0 < fdc_id < 2**63)))


def words(text: str) -> list[str]:
    folded = "".join(c for c in unicodedata.normalize("NFD", text.casefold())
                     if not unicodedata.category(c).startswith("M"))
    return re.findall(r"[^\W_]+", folded)


def singular(word: str) -> str:
    if len(word) > 4 and word.endswith("ies"):
        return word[:-3] + "y"
    if word in ("tomatoes", "potatoes") or word.endswith(("ches", "shes", "xes", "zzes", "sses")):
        return word[:-2]
    if len(word) > 3 and word.endswith("s") and not word.endswith(("ss", "us", "is")):
        return word[:-1]
    return word


def alternatives(word: str) -> frozenset[str]:
    root = singular(word)
    if root.endswith("y") and len(root) > 1 and root[-2] not in "aeiou":
        plural = root[:-1] + "ies"
    elif root.endswith(("ch", "sh", "x", "zz", "ss")) or root in ("tomato", "potato"):
        plural = root + "es"
    else:
        plural = root + "s"
    if root == "cooked":
        return COOKED
    return frozenset((word, root, plural))


def fts_group(terms: frozenset[str]) -> str:
    # Terms contain only word characters; quoting also keeps words like AND literal.
    return "(" + " OR ".join(f'"{term}"' for term in sorted(terms)) + ")"


@dataclass(frozen=True, slots=True)
class SearchHit:
    fdc_id: FdcId
    description: str
    data_type: str
    owner: str | None
    brand: str

    def summary(self) -> FoodSummary:
        result: FoodSummary = {
            "fdcId": self.fdc_id, "description": self.description,
            "dataType": DATA_TYPES.get(self.data_type, self.data_type),
        }
        if self.owner:
            result["brandOwner"] = self.owner
        return result

    def relevance(self, groups: tuple[frozenset[str], ...]) -> tuple[int, ...]:
        description = set(words(self.description))
        head = set(words(self.description.split(",", 1)[0]))
        brand = set(words(self.brand))
        brand_only = sum(bool(group & brand) and not group & description for group in groups)
        explicit_brand = len(groups) > 1 and 0 < brand_only < len(groups)
        requested = frozenset().union(*groups)
        processing = COOKED | OTHER_PREPARATION
        if requested & processing:
            preparation = 0 if requested & description & processing else 2
        else:
            preparation = 2 if description & processing else 0
        # Unqualified mushrooms in a recipe usually mean white button mushrooms.
        mushroom_variety = int(bool(requested & {"mushroom", "mushrooms"})
                               and not description & COMMON_MUSHROOM)
        return (
            -int(explicit_brand),
            -sum(bool(group & description) for group in groups),
            -int(any(group & head for group in groups)),
            preparation,
            len((description & SPECIALTY) - requested),
            mushroom_variety,
            TYPE_ORDER.index(self.data_type),
            len(description - requested),
            -self.fdc_id,
        )


def search_foods(db: sqlite3.Connection, name: str) -> list[FoodSummary]:
    groups = tuple(dict.fromkeys(alternatives(word) for word in words(name)))
    if not groups:
        return []
    expression = " AND ".join(fts_group(group) for group in groups)
    # Keep separate FTS shortlists so the much larger branded collection cannot
    # push basic ingredients out of the candidates before semantic ranking.
    generic = db.execute("""
        SELECT f.fdc_id, f.description, f.data_type, NULL, ''
        FROM food_search CROSS JOIN food AS f ON f.fdc_id = food_search.rowid
        WHERE food_search MATCH ?
          AND f.data_type IN ('foundation_food', 'sr_legacy_food', 'survey_fndds_food',
                              'experimental_food')
        ORDER BY rank LIMIT 100
    """, (f"description : ({expression})",))
    hits = [SearchHit(*row) for row in generic]
    # Bound the branded shortlist before looking up labels. The description
    # condition prevents searches for a company from matching its whole catalog
    # solely on the brand field.
    branded = db.execute("""
        SELECT f.fdc_id, f.description, f.data_type, b.brand_owner, hits.brand
        FROM (
            SELECT rowid, brand FROM food_search WHERE food_search MATCH ? ORDER BY rank LIMIT 100
        ) AS hits JOIN food AS f ON f.fdc_id = hits.rowid
        LEFT JOIN branded_food AS b ON b.fdc_id = f.fdc_id
        WHERE f.data_type = 'branded_food'
    """, (f"({expression}) AND description : {fts_group(frozenset().union(*groups))}",))
    hits.extend(SearchHit(*row) for row in branded)
    # A brand plus a plural can rank a hundred singular near-matches (e.g.
    # Quaker oat snacks) above the actual product. Include literal hits too.
    terms = words(name)
    if len(terms) > 1 and any(singular(term) != term for term in terms):
        literal = " AND ".join(f'"{term}"' for term in terms)
        exact = db.execute("""
            SELECT f.fdc_id, f.description, f.data_type, b.brand_owner, hits.brand
            FROM (
                SELECT rowid, brand FROM food_search WHERE food_search MATCH ? ORDER BY rank LIMIT 100
            ) AS hits JOIN food AS f ON f.fdc_id = hits.rowid
            JOIN branded_food AS b ON b.fdc_id = f.fdc_id
        """, (f"({literal}) AND description : {fts_group(frozenset(terms))}",))
        hits.extend(SearchHit(*row) for row in exact)
    # Avoid offering multiple publication years of the same labeled food.
    latest: dict[tuple[str, str, str], SearchHit] = {}
    for hit in hits:
        key = hit.description, hit.brand, hit.data_type
        if key not in latest or latest[key].fdc_id < hit.fdc_id:
            latest[key] = hit
    hits = list(latest.values())
    hits.sort(key=lambda hit: hit.relevance(groups))
    # Leave a choice from the other collections when they also matched.
    chosen = hits[:RESULT_LIMIT - 4]
    for data_type in ("foundation_food", "sr_legacy_food", "survey_fndds_food", "branded_food"):
        if not any(hit.data_type == data_type for hit in chosen):
            alternative = next((hit for hit in hits if hit.data_type == data_type), None)
            if alternative is not None:
                chosen.append(alternative)
    chosen.extend(hit for hit in hits if hit not in chosen)
    # Some varieties are identified by USDA's portion label, not the food
    # description (e.g. "cup cherry tomatoes" under raw red tomatoes).
    if len(terms) > 1 and not any(hit.data_type != "branded_food" for hit in hits):
        for row in db.execute("""
            SELECT DISTINCT f.fdc_id, f.description, f.data_type, NULL, ''
            FROM food_portion AS p JOIN food AS f ON f.fdc_id = p.fdc_id
            WHERE instr(lower(p.modifier), ?) > 0
              AND f.data_type IN ('foundation_food', 'sr_legacy_food')
            LIMIT 3
        """, (" ".join(terms),)):
            hit = SearchHit(*row)
            if set(words(hit.description)) & frozenset().union(*groups):
                chosen.insert(0, hit)
    summaries = [hit.summary() for hit in chosen[:RESULT_LIMIT]]
    for food in summaries:
        if food["dataType"] == "Branded":
            label = db.execute("SELECT ingredients FROM branded_food WHERE fdc_id=?", (food["fdcId"],)).fetchone()
            if label and label[0]:
                food["ingredients"] = label[0][:140]
        else:
            portions = [label for (label,) in db.execute("""
                SELECT coalesce(nullif(p.modifier, ''), nullif(p.portion_description, ''), m.name)
                FROM food_portion p LEFT JOIN measure_unit m ON m.id=p.measure_unit_id
                WHERE p.fdc_id=? AND p.gram_weight > 0 ORDER BY CAST(p.seq_num AS INTEGER) LIMIT 10
            """, (food["fdcId"],)) if label]
            if portions:
                food["portions"] = portions
    return summaries


def food_detail(db: sqlite3.Connection, fdc_id: FdcId) -> FoodDetail | None:
    row = db.execute("""
        SELECT f.description, f.data_type, b.brand_owner,
               CAST(NULLIF(b.serving_size, '') AS REAL),
               b.serving_size_unit, b.household_serving_fulltext
        FROM food AS f LEFT JOIN branded_food AS b USING (fdc_id)
        WHERE f.fdc_id = ?
    """, (fdc_id,)).fetchone()
    if row is None:
        return None
    description, data_type, owner, size, unit, household = row
    detail: FoodDetail = {
        "fdcId": fdc_id, "description": description,
        "dataType": DATA_TYPES.get(data_type, data_type),
        "foodNutrients": [
            {"id": entry_id, "amount": amount, "nutrient": {
                "id": nutrient_id, "name": name, "number": str(number), "unitName": unit_name,
            }}
            for entry_id, amount, nutrient_id, name, number, unit_name in db.execute("""
                SELECT CAST(fn.id AS INTEGER), CAST(NULLIF(fn.amount, '') AS REAL),
                       n.id, n.name, n.nutrient_nbr,
                       n.unit_name
                FROM food_nutrient AS fn JOIN nutrient AS n ON n.id = fn.nutrient_id
                WHERE fn.fdc_id = ? ORDER BY CAST(fn.id AS INTEGER)
            """, (fdc_id,))
        ],
        "foodPortions": [
            {"id": portion_id, "amount": amount, "portionDescription": text,
             "modifier": modifier, "gramWeight": grams,
             "measureUnit": {"id": unit_id, "name": name} if name is not None else None}
            for portion_id, amount, text, modifier, grams, unit_id, name in db.execute("""
                SELECT CAST(p.id AS INTEGER), CAST(NULLIF(p.amount, '') AS REAL),
                       p.portion_description, p.modifier,
                       CAST(NULLIF(p.gram_weight, '') AS REAL), m.id, m.name
                FROM food_portion AS p LEFT JOIN measure_unit AS m ON m.id = p.measure_unit_id
                WHERE p.fdc_id = ? ORDER BY CAST(p.seq_num AS INTEGER), CAST(p.id AS INTEGER)
            """, (fdc_id,))
        ],
    }
    if data_type == "branded_food":
        if owner:
            detail["brandOwner"] = owner
        detail["servingSize"] = size
        detail["servingSizeUnit"] = unit
        detail["householdServingFullText"] = household
    return detail


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--database", required=True, type=Path)
    path: Path = parser.parse_args().database
    try:
        request = Request.from_stdin()
        with closing(sqlite3.connect(f"{path.resolve().as_uri()}?mode=ro", uri=True)) as db:
            results = {name: search_foods(db, name) for name in dict.fromkeys(request.queries)}
            response: Response = {
                "results": [results[name] for name in request.queries],
                "foods": {str(fdc_id): detail for fdc_id in request.ids
                          if (detail := food_detail(db, fdc_id)) is not None},
            }
        print(json.dumps(response, allow_nan=False))
    except (RequestError, OSError, sqlite3.Error, ValueError) as error:
        print(f"USDA catalog: {error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
