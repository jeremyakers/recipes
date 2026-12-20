#!/usr/bin/env python3
# /// script
# requires-python = ">=3.10"
# dependencies = []
# ///
# ─── How to run ───
# RECIPES_BASE_URL=https://YOUR-HOME-HOST/recipes python3 .sisyphus/smoke_baseline.py

import os
import re
import sys
from contextlib import ExitStack
from dataclasses import dataclass, field
from html.parser import HTMLParser
from http.cookiejar import CookieJar
from typing import Final
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode, urljoin, urlsplit
from urllib.request import HTTPCookieProcessor, Request, build_opener
from uuid import uuid4


class SmokeFailure(AssertionError):
    """An HTTP or HTML check failed."""


def require(condition: bool, label: str) -> None:
    if not condition:
        raise SmokeFailure(label)


@dataclass(slots=True)  # noqa: MUTABLE_OK
class Form:
    """Collect the editor controls and available select choices."""

    action: str
    fields: dict[str, str] = field(default_factory=dict)
    buttons: dict[str, str] = field(default_factory=dict)
    choices: dict[str, list[str]] = field(default_factory=dict)


class Forms(HTMLParser):
    def __init__(self, body: str) -> None:
        super().__init__()
        self.forms: list[Form] = []
        self.current: Form | None = None
        self.select = ""
        self.in_template = False
        self.disabled_fieldsets: list[bool] = []
        self.feed(body)
        self.close()

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        values = dict(attrs)
        if tag == "template":
            self.in_template = True
        if self.in_template:
            return
        if tag == "form" and values.get("method") == "post":
            self.current = Form(values.get("action") or "")
            self.forms.append(self.current)
        if tag == "fieldset":
            self.disabled_fieldsets.append("disabled" in values)
        if self.current is None or "disabled" in values or any(self.disabled_fieldsets):
            return
        name, value = values.get("name") or "", values.get("value") or ""
        if tag == "input" and name and values.get("type") != "checkbox":
            self.current.fields[name] = value
        if tag == "button" and name and values.get("type") == "submit":
            self.current.buttons[name] = value
        if tag == "select":
            self.select = name
        if tag == "option" and self.select:
            self.current.choices.setdefault(self.select, []).append(value)
            if self.select not in self.current.fields or "selected" in values:
                self.current.fields[self.select] = value

    def handle_endtag(self, tag: str) -> None:
        if tag == "template":
            self.in_template = False
            return
        if self.in_template:
            return
        if tag == "fieldset":
            self.disabled_fieldsets.pop()
        if tag == "select":
            self.select = ""
        if tag == "form":
            self.current = None


@dataclass(frozen=True, slots=True)
class Page:
    status: int
    url: str
    body: str

    def check(self, label: str, text: str, status: int = 200) -> None:
        require(self.status == status, f"{label}: expected HTTP {status}, got {self.status} at {self.url}")
        require(text in self.body, f"{label}: missing {text!r}")
        print(f"PASS {label}", flush=True)

    def form(self, submit: str) -> Form:
        for form in Forms(self.body).forms:
            if submit in form.buttons or submit in form.fields:
                require(bool(form.fields.get("recipe_token")), f"{self.url}: missing CSRF token")
                return form
        raise SmokeFailure(f"{self.url}: missing {submit!r} form (HTTP {self.status})")


class Site:
    def __init__(self, base: str) -> None:
        self.base = base.rstrip("/") + "/"
        self.client = build_opener(HTTPCookieProcessor(CookieJar()))

    def request(self, path: str, fields: dict[str, str] | None = None) -> Page:
        url = urljoin(self.base, path)
        payload = urlencode(fields).encode() if fields is not None else None
        try:
            response = self.client.open(Request(url, data=payload), timeout=20)
        except HTTPError as error:
            with error:
                return Page(error.code, error.geturl(), error.read().decode(errors="replace"))
        with response:
            return Page(response.status, response.geturl(), response.read().decode(errors="replace"))

    def submit(self, page: Page, button: str, edits: dict[str, str]) -> Page:
        form = page.form(button)
        fields = form.fields | ({button: form.buttons[button]} if button in form.buttons else {})
        return self.request(urljoin(page.url, form.action), fields | edits)

    def delete(self, path: str, kind: str) -> None:
        page = self.request(path)
        if page.status != 404:
            self.submit(page, "delete", {"deleteconfirm": "2"}).check(
                f"delete_{kind}", f"{kind.capitalize()} deleted."
            )
        self.request(path).check(f"deleted_{kind}_not_found", f"{kind.capitalize()} not found", 404)


RECIPE: Final = "editrecipe.php"
INGREDIENT: Final = "editingredient.php"


def editor_path(page: Page, kind: str, name: str) -> str:
    fields = page.form("save").fields
    item_id = fields.get(f"{kind}id", "")
    require(item_id.isdecimal() and int(item_id) > 0 and fields.get("name") == name,
            f"create_{kind}: could not identify created fixture {name!r}")
    return f"edit{kind}.php?{kind}id={item_id}"


def main() -> None:
    base = os.environ.get("RECIPES_BASE_URL", "")
    parsed = urlsplit(base)
    require(parsed.scheme in {"http", "https"} and bool(parsed.hostname)
            and not (parsed.query or parsed.fragment), "Set RECIPES_BASE_URL to the authorized home app URL")
    site = Site(base)
    index = site.request("index.php")
    index.check("index_page", 'aria-label="Filter recipes"')
    ingredients = site.request("ingredients.php")
    ingredients.check("ingredients_page", 'aria-label="Filter ingredients"')
    for page, pattern, label, text in (
        (index, r'showrecipe\.php\?recipeid=\d+', "sample_recipe", 'id="recipe-instructions"'),
        (ingredients, r'editingredient\.php\?ingredientid=\d+', "sample_ingredient", "Ingredient name"),
    ):
        link = re.search(r'href="(' + pattern + r')"', page.body)
        if link:
            site.request(link[1]).check(label, text)
        else:
            print(f"SKIP {label}: no sample link in browse results", flush=True)

    missing = site.request("editrecipeingredients.php")
    require(urlsplit(missing.url).path.endswith("/index.php"), "missing_recipe_guard: did not return to recipe list")
    missing.check("missing_recipe_guard", "Recipe results")
    new_recipe = site.request(RECIPE)
    new_recipe.check("recipe_editor", "Save recipe")
    new_ingredient = site.request(INGREDIENT)
    new_ingredient.check("ingredient_editor", "Save ingredient")
    suffix = uuid4().hex[:12]
    recipe_name, ingredient_name = f"Smoke Recipe ½ {suffix}", f"Smoke Ingredient café {suffix}"
    print(f"Temporary fixtures: {recipe_name}; {ingredient_name} (updates append ' Updated')", flush=True)
    recipe_fields = {"name": recipe_name, "time": "15", "servings": "2", "calories": "100",
                     "ed": "1", "carbs": "10", "fat": "2", "protein": "5", "fiber": "1",
                     "instructions": "Smoke test instructions."}
    ingredient_fields = {"name": ingredient_name, "size": "8", "cost": "4.25", "serving_size": "100",
                         "calories": "150", "ounces_cup": "8", "carbs": "12", "fat": "7",
                         "protein": "3", "fiber": "1"}
    require(bool(new_recipe.form("save").fields.get("category")), "recipe editor: no category available")

    with ExitStack() as cleanup:
        ingredient = site.submit(new_ingredient, "save", ingredient_fields)
        ingredient_path = editor_path(ingredient, "ingredient", ingredient_name)
        cleanup.callback(site.delete, ingredient_path, "ingredient")
        ingredient.check("create_ingredient", f"Saved {ingredient_name}.")
        ingredient_name += " Updated"
        ingredient = site.submit(site.request(ingredient_path), "save", ingredient_fields | {
            "name": ingredient_name, "cost": "5.25", "calories": "175",
        })
        ingredient.check("update_ingredient", f"Saved {ingredient_name}.")
        require(site.request(ingredient_path).form("save").fields.get("name") == ingredient_name,
                "update_ingredient: saved name did not persist")

        recipe = site.submit(new_recipe, "save", recipe_fields)
        recipe_path = editor_path(recipe, "recipe", recipe_name)
        cleanup.callback(site.delete, recipe_path, "recipe")
        recipe.check("create_recipe", "Recipe saved.")
        detail_path = recipe_path.replace("editrecipe.php", "showrecipe.php", 1)
        site.request(detail_path).check("read_created_recipe", recipe_fields["instructions"])
        site.request("index.php?needs_review=1").check("review_missing_ingredients", detail_path)
        recipe_name += " Updated"
        recipe_fields |= {"name": recipe_name, "time": "20", "servings": "4",
                          "instructions": "Cook’s note: add ¼ cup, then ⅓ cup. 🍞"}
        recipe = site.submit(recipe, "save", recipe_fields)
        recipe.check("update_recipe", "Recipe saved.")
        updated = site.request(detail_path)
        updated.check("read_updated_recipe", f"<h1>{recipe_name}</h1>")
        updated.check("unicode_instructions", recipe_fields["instructions"])

        form = recipe.form("save")
        unit = next((value for value in form.choices.get("lines[0][unit]", []) if value), "")
        require(bool(unit), "recipe editor: no ingredient unit available")
        row = {"lines[0][name]": ingredient_name, "lines[0][amount]": "1/2",
               "lines[0][unit]": unit, "lines[0][comment]": "Slice ½-inch thick — chilled"}
        site.submit(recipe, "save", recipe_fields | row | {"lines[0][amount]": "0"}).check(
            "invalid_ingredient_amount", "enter a positive amount", 422
        )
        require(row["lines[0][comment]"] not in site.request(detail_path).body,
                "invalid_ingredient_amount: invalid row was persisted")
        recipe = site.submit(recipe, "save", recipe_fields | row)
        recipe.check("save_added_ingredient", "Recipe saved.")
        detail = site.request(detail_path)
        detail.check("add_recipe_ingredient", row["lines[0][comment]"])
        require(ingredient_name in detail.body, "add_recipe_ingredient: missing ingredient name")
        require(detail_path not in site.request("index.php").body, "complete recipe still in review list")
        for field, empty in (("instructions", "<p>&nbsp;<br></p>"), ("nutrition", "")):
            edits = {"instructions": empty} if field == "instructions" else {
                key: "0" for key in ("calories", "ed", "carbs", "fat", "protein", "fiber")
            }
            recipe = site.submit(recipe, "save", recipe_fields | row | edits)
            recipe.check(f"clear_{field}", "Recipe saved.")
            site.request("index.php").check(f"review_missing_{field}", detail_path)
        site.request("index.php?clear=1").check("clear_review", "Recipe results")
        # The browser's Remove button leaves no controls for this row in the POST.
        form = recipe.form("save")
        fields = {name: value for name, value in form.fields.items() if not name.startswith("lines[")}
        site.request(urljoin(recipe.url, form.action), fields | recipe_fields).check(
            "save_removed_ingredient", "Recipe saved."
        )
        detail = site.request(detail_path)
        require(detail.status == 200 and ingredient_name not in detail.body
                and row["lines[0][comment]"] not in detail.body, "remove_recipe_ingredient: row still visible or detail unavailable")
        print("PASS remove_recipe_ingredient", flush=True)

        recipe = site.request(recipe_path)
        site.submit(recipe, "delete", {"recipe_token": ""}).check(
            "csrf_rejected", "Please reload the editor and try again.", 403
        )
        site.submit(recipe, "delete", {}).check(
            "recipe_delete_confirmation", "Confirm deletion before deleting a recipe.", 422
        )
        site.submit(site.request(ingredient_path), "delete", {}).check(
            "ingredient_delete_confirmation", "Choose Yes to confirm deletion."
        )
        site.request(RECIPE + "?recipeid=invalid").check("invalid_recipe_id", "Recipe not found", 404)


if __name__ == "__main__":
    try:
        main()
    except (SmokeFailure, URLError, TimeoutError, ValueError) as error:
        print(f"FAIL {error}", file=sys.stderr)
        sys.exit(1)
