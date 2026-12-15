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

## Recipe photos

Run `migrations/recipe-photos.sql` once in the recipes database before
deploying this version. Grant the browsing account SELECT on `recipe_photos`
and the editing account SELECT, INSERT, UPDATE and DELETE. Back up that table
alongside the recipes. No photo files belong in the web directory or Git.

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

For an existing recipe, compare the source with your current draft. Review
missing ingredients and measurements, individual instruction changes, serving
and nutrition differences, and the photos to keep. Choose individual suggestions
or apply them all to the draft, then check the result before saving. A difference
is not necessarily a mistake: keep your own substitutions or notes if intended.
To add ingredients without comparing the other fields, switch to **Ingredients
only**. **Whole recipe** fills empty fields and can replace instructions when
you explicitly choose that option.

Where the source gives no quantity, mark the amount unknown or fill it in.
The existing schema stores an unknown measurement as zero with the count unit;
the editor shows it as unknown, and ingredient-based nutrition remains
incomplete. An ordinary measured ingredient still requires a positive amount.

## USDA FoodData Central

Set `$app_config['usda_api_key']` in the local configuration or set
`RECIPES_USDA_API_KEY` (preferred) or `USDA_API_KEY` in the environment. There
is no default key. With a key, the standalone `getdata.php` page and both the
ingredient editor and recipe editor support USDA lookup. Nutrition can still
be entered manually without a key.

## Development checks

- `php -l header.php` checks PHP syntax; lint any other changed PHP files too.
- `php tests/usda.php` runs the USDA tests.
- `php odbctest.php` runs a CLI-only read from `categories` using the
  configured database. Run it only against a database intended for testing.
