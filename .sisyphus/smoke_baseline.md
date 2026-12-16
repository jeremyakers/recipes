# Integrated app smoke test

Run from the repository root, on the home network, against the deployed app
where editing is authorized. Set the URL to the directory containing `index.php`
(including the app's path if it is not at the host root):

```bash
RECIPES_BASE_URL='https://YOUR-HOME-HOST/recipes' python3 .sisyphus/smoke_baseline.py
```

Requires Python 3.10 or newer. No local PHP server, database credentials, SQL
utility, or browser is needed. The script keeps an HTTP session and submits the
app's editor forms with their CSRF tokens and saved ingredient snapshot.

- Checks recipe and ingredient browse labels and opens existing samples when
  browse results provide links.
- Creates, reads, updates and deletes uniquely named smoke recipes and
  ingredients; adds and removes an ingredient in the integrated recipe form.
- Checks an invalid ingredient amount, rejected CSRF token, missing delete
  confirmations, invalid recipe ID, and the old ingredient editor's missing-ID
  redirect. Does not test browser JavaScript or layout.

Output labels each check `PASS`, `SKIP`, or `FAIL`. The script tries to delete
both identified fixtures even after a failure, recipe first, and checks that the
editors report them missing. If a save response is lost before the script learns
the new ID, or cleanup cannot reach the site, search for the printed fixture
names (including the ` Updated` variants) and delete any leftovers using the app.
