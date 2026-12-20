# Recipe book development

This is a flat, procedural PHP app with no router or framework. Keep new
queries parameterized and escape values rendered into HTML.

| Area | Files |
| --- | --- |
| Recipe and ingredient browsing | `index.php`, `showrecipe.php`, `ingredients.php` |
| Editing | `editrecipe.php`, `editingredient.php`, `editrecipeingredients.php`, `pricereport.php` |
| Recipe ingredient lines | `recipe-lines.php`, `recipe-editor.js` |
| PDO, configuration, sessions and shared UI | `header.php` |
| Lookup entry points | `server.php`, `getdata.php` |

- Preserve the home-network editor restriction, session token checks, and
  separate default database accounts. Configure editor credentials separately
  when browsing with a read-only account.
- USDA lookup is optional in the standalone `getdata.php` page and both
  editors. Use the existing `usda_api_key()` configuration and do not add a
  default key or put a key in browser code.
- Keep `.git`, local configuration, tests and dev tools out of web access.
  Never commit real credentials. See the README for local settings.
- Lint changed PHP with `php -l FILE` and run `php tests/usda.php` for USDA
  changes. `odbctest.php` is a CLI-only connectivity check; it requires a
  configured database. The old ODBC C sources are not used by the app.
