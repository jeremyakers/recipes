# Recipe book

A PHP and MySQL app for browsing recipes and ingredients. Search recipes by
name, category or ingredient, see nutrition totals and instructions, or
review ingredient prices. The home-network editors can update recipes, their
ingredient lists, ingredient nutrition and prices.

## Setup

1. Use PHP 8 or later with `pdo_mysql` and an existing MySQL `recipes` schema.
2. Use environment variables or a private `config.local.php` based on
   `config.local.example.php`. Never commit real credentials or API keys.
3. Publish only the app's PHP files and CSS/JavaScript assets. Keep the
   repository (especially `.git`), local configuration, examples, tests, CLI
   tools and old ODBC sources out of web access. If the runtime needs a
   `config.local.php` next to `header.php`, explicitly deny HTTP access to it
   and restrict its filesystem permissions to the people and PHP process that
   need it.

Without overrides, the app uses the MySQL `localhost` socket, the `recipes`
database and passwordless `recipes_web` and `recipes_edit` accounts. Use a
read-only account for browsing and reserve write privileges for the editor
account. Editing is allowed only for `192.168.0.0/24` addresses as reported in
`REMOTE_ADDR` by the web server. Behind a proxy, the web server must be set up
to receive the real client address from a trusted proxy. The app does not use
client-supplied forwarded headers to authorize edits. Editor submissions also
require a token from the user's session.

Nonempty values in `$db_config` take priority over environment variables.
For each setting, the environment names below are tried left to right:

| Local key | Environment variables |
| --- | --- |
| `host` | `RECIPES_DB_HOST`, `DB_HOST`, `MYSQL_HOST` |
| `port` | `RECIPES_DB_PORT`, `DB_PORT`, `MYSQL_PORT` |
| `database` | `RECIPES_DB_NAME`, `DB_NAME`, `DB_DATABASE`, `MYSQL_DATABASE` |
| `username` | `RECIPES_DB_USER`, `DB_USER`, `DB_USERNAME`, `MYSQL_USER` |
| `password` | `RECIPES_DB_PASS`, `DB_PASS`, `DB_PASSWORD`, `MYSQL_PASSWORD` |
| `editor_username` | `RECIPES_DB_EDITOR_USER` |
| `editor_password` | `RECIPES_DB_EDITOR_PASS` |

Editor-specific credentials override the shared username and password for
writes. If no credentials are configured, the two accounts remain separate.

## Bulk PDF import

From home, choose **Import PDF**. Keep the browser open until the file has
uploaded. Then you can close the browser and return to **Recent imports**.
The worker reads pages locally with Poppler and the configured Qwen model.
Each Qwen request, including page detection, recipe extraction and ingredient
matching, can wait up to 30 minutes including time in the model queue.
It groups consecutive pages by title and checks for existing recipes before
creating anything. New recipes have public text like other recipes; only
upload recipes you intend to publish. Source page pictures are home-only.

New recipes stay in **Needs review** until you confirm review. **Use these
changes and save** applies the ticked changes, fills in nutrition and weights,
saves, and marks the recipe reviewed. It stops and names an ingredient it
could not work out. Changes to amounts, nutrition, numbers in the directions or
the category you already saved start unticked. Weights and nutrition the model
estimates are listed under **What was estimated** on the recipe.
**Apply to draft** lets you check first; tick **Mark reviewed** when you save. The import list distinguishes
saved edits from reviewed items. You can also mark a row reviewed there
without applying suggestions.
Missing ingredients, instructions or nutrition independently keep a recipe in
that list. Existing matches are proposals: open the result, compare it with
the saved recipe, choose changes, and save. Check quantities, page boundaries
and nutrition against the source. Recognition can miss recipes and titles.

Setup:

1. Apply `migrations/pdf-import.sql` after the photo and Unicode migrations.
   Give the browsing account SELECT on `pdf_jobs` and `pdf_items`, and the
   editing account SELECT, INSERT, UPDATE and DELETE on those tables.
2. Install `pdfinfo` and `pdftoppm` (Poppler), PHP CLI with the site's
   extensions and the same database access as the web process. Configure
   `$app_config['pdf_root']` or `RECIPES_PDF_ROOT` as a private directory
   **outside** the web root writable by the site and worker. Configure the
   local model as below. Include the directory in your private backups.
3. Run `php pdf-worker.php` periodically as the website user, or install
   `deploy/recipes-pdf.service` and `deploy/recipes-pdf.timer` under
   `/etc/systemd/system`, adjusting the path and service account as needed.
   Run `systemctl daemon-reload` and `systemctl enable --now recipes-pdf.timer`.
   The database lock prevents concurrent processing. An interrupted run
   resumes at the next scan or recipe not yet completed. After a reported
   failure, correct the problem and choose **Retry import**.

## Recipe photos

Run `migrations/recipe-photos.sql` once in the recipes database before
deploying this version. Grant the browsing account SELECT on `recipe_photos`
and the editing account SELECT, INSERT, UPDATE and DELETE. Back up that table
alongside the recipes. No photo files belong in the web directory or Git.

For the legacy ASCII database, run `migrations/recipe-unicode.sql` after
creating the photos table. The editor sends Unicode text, including fractions
like ¼ and curly quotes decoded from older HTML. The database columns as well
as the connection must support these characters for edits to save.

Pictures attached to a recipe can also appear within the instructions.
They are home-only unless you explicitly make a photo public. For example,
you can keep a reference page private while sharing a photo of your dish.
Deleting the recipe deletes its attachments.

## Import from a photo, screenshot or text

Set `$app_config['recipe_import_endpoint']` or `RECIPES_QWEN_ENDPOINT` to the
full chat completions URL on your private network. PHP needs the cURL extension.
The server needs to serve
`qwen3.8-flash-next-nvfp4-sglang` with image input and structured output.
Without a configured endpoint you can still create and edit recipes manually.

On the home network, start with **Import recipe** or open a saved recipe and
choose **Review and complete**. Use the existing directions, paste a recipe or
provide one or more pictures. The app sends the input to your configured
model, not to an external AI service. Check the draft
before saving, especially measurements and nutrition. Only **Save recipe**
writes the recipe and any new ingredient names.

When importing a whole recipe into **New recipe**, the editor compares the title
read from the page with saved titles. It recognizes differences in punctuation,
word order and small spelling errors. If a title matches, choose the saved
recipe to review its changes without uploading the pictures again. If the
source is a different recipe, continue as new and give it a distinct name.
No match is applied automatically. An untitled page cannot be matched by name.

For annotated cookbook pages, the importer asks the model to read the printed
amounts separately from pencil notes. Check both against the page; handwriting
can be misread. **Scale ingredients** lets you set the amount of one ingredient
and preview proportional quantities for the others. Uncheck anything that should
stay as written. This changes the draft only and does not rewrite servings,
nutrition labels or instructions. For example, scaling from 1½ cups to 4 cups
turns ½ teaspoon into 1⅓ teaspoons.

For an existing recipe, compare the source with your current draft. Review
missing ingredients and measurements, individual instruction changes, serving
and nutrition differences, and the photos to keep. Choose individual suggestions
or apply them all to the draft, then check the result before saving. A difference
is not necessarily a mistake: keep your own substitutions or notes if intended.
To add ingredients without comparing the other fields, switch to **Ingredients
only**. **Whole recipe** fills empty fields and can replace instructions when
you explicitly choose that option.

For an ingredient range, the import uses the amount called for in the
directions or the model's best choice within the range. When neither gives
a usable choice, it starts at the lower end. The note keeps the full range.
For example, “¼ to ⅓ cup” with “Puree ¼ cup” starts at ¼ cup. Review can
also suggest correcting a range in the saved recipe text separately from
adding or updating the ingredient.

When the recipe offers a choice, the importer uses one ingredient for
nutrition and lists the other as a substitute in the note. For example,
“red or green bell peppers” can become red bell peppers with the note
“Substitute: green bell peppers.” The recipe text keeps both options.

Matching asks the local model for USDA's own names first, so “extra-virgin
olive oil” finds olive oil and “baguette” finds French bread. Foods with
every nutrient and a weight for the recipe's unit are offered first. If the
model still picks one without them, it is asked again with only complete
foods. Counted items such as bread slices use the closest USDA portion, with
“Estimated weight” in the note.

For a linked recipe, **1 count** means one full batch (all its servings).
Use **1/2 count** for half a batch, or enter a specific weight or volume.
When an import names a linked recipe without a quantity, it defaults to one
batch and notes the assumption. Explicit measurements take precedence.
For other missing quantities, mark the amount unknown or fill it in.
The existing schema stores an unknown measurement as zero with the count unit;
the editor shows it as unknown, and ingredient-based nutrition remains
incomplete. An ordinary measured ingredient still requires a positive amount.

## USDA FoodData Central

Apply `migrations/cup-estimate.sql` before deploying this version. When USDA
has no exact portion for a cut, the importer can use a similar cut of the
same food. For example, minced scallions use the chopped weight of 100 g/cup.
The estimate and its source appear with the ingredient. Enter your own
weight to replace the estimate.

When a recipe specifies a preparation that affects measurement, imports
distinguish entries such as **White mushrooms, whole** and **White mushrooms,
sliced**. The model reads the preparation at measurement time, not just the
finished dish. One USDA food can supply different cup weights for each form.
Check the proposed name and portion before saving, especially if the recipe
doesn't explicitly state when the food is cut.

When saving or importing recipes, an ingredient without nutrition can link
to a recipe with a unique matching title. This also works if the referenced
recipe is added later. Use **Ingredients → Link recipes** to confirm similar
titles. Existing links and recorded nutrients are preserved. A link is not
a serving measurement: estimates still require amounts and usable weights.

From **Ingredients → Fill missing data**, preview changes across the library.
The same action on a PDF results page limits the scan to ingredients used in
saved recipes linked to that import. Changes still apply to shared library
records. No PDF needs to be uploaded or scanned again.

For ingredients with saved nutrition, only missing conversions are eligible.
USDA nutrients are rescaled to your serving weight and compared with
allowances for label rounding. The local model chooses among compatible
records. Recipe references and uncertain matches are left for manual review.
Uncheck any suggestions you do not want before applying. An entry edited
since the preview is skipped, not overwritten.

The dropdown and local model share the same ranking. A measured cup weight
can outweigh one missing nutrient. If USDA lists calories and three of the
four gram values, the fourth starts at an editable **0 (assumed)**. The list
still says 4/5. A missing calorie count or serving weight is not inferred.
New and incomplete ingredients trigger matching when applied from an import.
Confident matches for newly added ingredients fill the draft automatically.
The draft estimate shows when matching is in progress. Check any remaining
gaps in the ingredient list. Updates to shared library entries still require
your approval, and nothing is saved until you save the recipe.

The recipe editor warns before adding an ingredient without the data needed
to estimate nutrition. Match the ingredients, enter label values in Details,
or choose **Save anyway** to finish later. **Needs review** includes recipes
with blank ingredient records even if the book already lists recipe calories.

**Match all ingredients** can also suggest USDA data for an existing, empty
library entry. Check the source and portion first. Applying a match stages
the change; **Save recipe** writes it to the shared ingredient library, which
affects every recipe using that ingredient. Saving a recipe without opting
in does not replace existing library data. Entries with a serving weight or
any nonzero nutrient are protected from this bulk update. Use the individual
ingredient editor to correct those entries.

**Match all ingredients** compares recipe ingredients against existing entries
and the local USDA catalog. The local model chooses candidates; the nutrition
values come from the selected records, not the model. Check the suggestions
before applying them to the draft, particularly prepared foods, volume and item
weights. A named dressing or dip may need its own recipe rather than a generic
food. Use the individual USDA search to choose a different record.

### Local catalog

The catalog is a separate SQLite database outside the web root. It uses the
[USDA FoodData Central full CSV release](https://fdc.nal.usda.gov/download-datasets/).
Allow space for the current database, the incoming release and a replacement
database. Python 3 with SQLite FTS5 and PHP's `proc_open` are needed for local
search. Run `python3 tools/update_usda.py --database /path/to/foods.sqlite`
as the account that will maintain the catalog. Set `usda_database` in
`config.local.php` or `RECIPES_USDA_DATABASE` to the same absolute path.
Set `usda_query_script` or `RECIPES_USDA_QUERY_SCRIPT` to the deployed absolute
path of `tools/query_usda.py` if the tools are kept separately. Give the web
server read access to the database and reader, not write access.

For monthly checks, copy both `deploy/recipes-usda.*` files to
`~/.config/systemd/user/`. Put `USDA_UPDATER=/absolute/path/to/update_usda.py`
and `RECIPES_USDA_DATABASE=/absolute/path/to/foods.sqlite` on separate lines
in `~/.config/recipes-usda.env`. Run `systemctl --user daemon-reload` and
`systemctl --user enable --now recipes-usda.timer`. Check the next run with
`systemctl --user list-timers recipes-usda.timer`. The updater skips an
unchanged release and replaces the database only after a successful build.

The standalone `getdata.php` page and both editors use the local catalog when
available. Without a catalog, manual search can use `$app_config['usda_api_key']`,
`RECIPES_USDA_API_KEY` or `USDA_API_KEY`. No key is included. Nutrition can
still be entered manually without either source. Automatic selection uses
the same local model endpoint as recipe imports.

Source: U.S. Department of Agriculture, Agricultural Research Service.
[FoodData Central](https://fdc.nal.usda.gov/), public domain.

## Development checks

- `php -l header.php` checks PHP syntax; lint any other changed PHP files too.
- `php tests/usda.php` runs the USDA tests.
- `php tests/ingredient-match.php` checks model selections and fallback behavior.
- `php tests/recipe-duplicates.php` checks title suggestions for new imports.
- `python3 -m unittest discover -s tests -p 'test_*usda.py'` tests local
  search, nutrition data and replacement of the catalog with small fixtures.
- `php odbctest.php` runs a CLI-only read from `categories` using the
  configured database. Run it only against a database intended for testing.
