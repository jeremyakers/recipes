<?php

// Saves one extracted PDF import result into the recipe book, one transaction
// per call. Credible new drafts are saved automatically with import_pending
// and their source pages as private photos. Drafts that match a saved recipe
// are queued for review and the saved recipe is never written. Drafts the
// recipe book cannot accept, or that match several saved recipes, are parked
// as uncertain for manual review. Called by the CLI worker (pdf-worker.php).

require_once __DIR__ . '/recipe-lines.php';
require_once __DIR__ . '/recipe-duplicates.php';
require_once __DIR__ . '/recipe-extract.php';
if (!function_exists('recipe_instructions'))
   require_once __DIR__ . '/header.php';

// Numeric recipe fields. Empty means "not stated" and stores 0, like the editor.
const PDF_SAVE_NUMBERS = ['time' => 'time', 'servings' => 'servings', 'calories' => 'calories',
   'carbs' => 'carbs', 'fat' => 'fat', 'protein' => 'protein', 'fiber' => 'fiber',
   'ed' => 'energy density'];
const PDF_SAVE_NUTRITION_FIELDS = ['size', 'serving_size', 'calories', 'carbs', 'fat',
   'protein', 'fiber', 'ounces_cup'];
const PDF_SAVE_NAME_LIMIT = 255;    // recipes.name and pdf_items.title
const PDF_SAVE_MESSAGE_LIMIT = 500; // pdf_items.message
// recipe_photos.image is MEDIUMBLOB; scanned pages stay far below this.
const PDF_SAVE_PHOTO_LIMIT = 16 * 1024 * 1024;

function pdf_save_item(PDO $dbh, string $job, int $position, array $pages, array $draft,
   array $imagePaths): void
{
   pdf_save_check_args($job, $position, $pages, $imagePaths);
   $listing = pdf_save_listing($draft);
   $normalized = null;
   $dbh->beginTransaction();
   try {
      $normalized = pdf_save_draft($draft);
      if (pdf_save_item_row($dbh, $job, $position, $normalized, $pages)) {
         [$status, $message, $recipeId] = pdf_save_result($dbh, $normalized, $imagePaths);
         pdf_save_finish($dbh, $job, $position, $status, $message, $recipeId);
      }
      $dbh->commit();
   } catch (InvalidArgumentException $error) {
      // A draft the recipe book cannot accept is parked for manual review so
      // one bad page never fails the whole import job.
      $dbh->rollBack();
      pdf_save_uncertain($dbh, $job, $position, $normalized ?? $listing, $pages,
         $error->getMessage());
   } catch (Throwable $error) {
      if ($dbh->inTransaction())
         $dbh->rollBack();
      throw $error;
   }
}

function pdf_save_check_args(string $job, int $position, array $pages, array $imagePaths): void
{
   if (preg_match('/\A[0-9a-f]{32}\z/', $job) !== 1)
      throw new InvalidArgumentException('Invalid PDF import job id.');
   if ($position < 1)
      throw new InvalidArgumentException('Invalid PDF import position.');
   foreach ($pages as $page)
      if (!is_int($page) || $page < 1)
         throw new InvalidArgumentException('Invalid PDF import page list.');
   foreach ($imagePaths as $path)
      if (!is_string($path) || !str_starts_with($path, '/'))
         throw new InvalidArgumentException('Invalid PDF import page image path.');
}

// The scalar draft fields, kept even when the ingredient lines are unusable so
// an uncertain row still shows the extracted title and payload.
function pdf_save_listing($draft): array
{
   $draft = is_array($draft) ? $draft : [];
   $listing = [];
   foreach (['name', 'category', 'time', 'servings', 'instructions', 'calories', 'carbs',
             'fat', 'protein', 'fiber', 'ed'] as $field)
      $listing[$field] = is_string($draft[$field] ?? null) ? trim($draft[$field]) : '';
   if (!empty($draft['full_text']))
      $listing['full_text'] = true; // No second read when the review opens.
   $listing['lines'] = [];
   return $listing;
}

function pdf_save_draft($draft): array
{
   $draft = is_array($draft) ? $draft : [];
   $result = pdf_save_listing($draft);
   foreach (is_array($draft['lines'] ?? null) ? $draft['lines'] : [] as $line) {
      if (!is_array($line))
         throw new InvalidArgumentException('The extracted recipe has an invalid ingredient line.');
      $row = [];
      foreach (['name', 'amount', 'unit', 'comment'] as $field) {
         if (!is_string($line[$field] ?? null))
            throw new InvalidArgumentException('The extracted recipe has an invalid ingredient line.');
         $row[$field] = trim($line[$field]);
      }
      if (is_string($line['suggested_amount'] ?? null))
         $row['suggested_amount'] = trim($line['suggested_amount']);
      if (is_array($line['range'] ?? null))
         $row['range'] = $line['range'];
      $row = recipe_extract_range($row, $result['instructions']);
      // Handwritten margin notes travel with the draft for the editor review.
      if (is_string($line['handwritten'] ?? null))
         $row['handwritten'] = trim($line['handwritten']);
      if (!empty($line['preparation']))
         $row['preparation'] = $line['preparation'];
      if (is_array($line['nutrition'] ?? null)) {
         $nutrition = [];
         foreach (PDF_SAVE_NUTRITION_FIELDS as $field) {
            $value = $line['nutrition'][$field] ?? '';
            if (is_string($value))
               $value = trim($value);
            // Missing or blank values store as 0; only real numbers pass through.
            if ($value === '' || $value === null || is_array($value))
               continue;
            if (!is_int($value) && !is_float($value) && !is_string($value))
               throw new InvalidArgumentException('The extracted recipe has an invalid nutrition value.');
            $nutrition[$field] = $value;
         }
         $cupEstimate = recipe_line_cup_estimate($line['nutrition']['cup_estimate'] ?? null);
         if ($cupEstimate !== '')
            $nutrition['cup_estimate'] = $cupEstimate;
         $row['nutrition'] = $nutrition;
      }
      $result['lines'][] = $row;
   }
   return $result;
}

// Creates the item row on first sight and reports whether this result still
// needs saving. A committed row is a finished result or a reviewed import:
// repeating the call never saves the same recipe twice.
function pdf_save_item_row(PDO $dbh, string $job, int $position, array $draft, array $pages): bool
{
   $query = $dbh->prepare('SELECT recipe, status FROM pdf_items WHERE job = ? AND position = ? FOR UPDATE');
   $query->execute([$job, $position]);
   if ($query->fetch())
      return false;

   $insert = $dbh->prepare("INSERT INTO pdf_items (job, position, title, pages, payload, status, message)
      VALUES (?, ?, ?, ?, ?, 'new', '')");
   $insert->bindValue(1, $job);
   $insert->bindValue(2, $position, PDO::PARAM_INT);
   $insert->bindValue(3, pdf_save_clip($draft['name'], PDF_SAVE_NAME_LIMIT));
   $insert->bindValue(4, substr(implode(',', $pages), 0, PDF_SAVE_NAME_LIMIT));
   $insert->bindValue(5, pdf_save_payload($draft));
   $insert->execute();
   return true;
}

// Suggests saved recipes for the draft title: fuzzy matches plus a literal
// SQL check. A single candidate is queued for review; several candidates are
// ambiguous and parked as uncertain.
function pdf_save_matches(PDO $dbh, string $title): array
{
   $saved = $dbh->query('SELECT r.id, r.name, r.servings, c.name AS category FROM recipes r
      LEFT JOIN categories c ON c.id = r.category ORDER BY r.name')->fetchAll();
   $ids = $names = [];
   $exact = false;
   foreach (recipe_title_matches($title, $saved) as $match) {
      $ids[(int) $match['id']] = true;
      $names[(int) $match['id']] = (string) $match['name'];
      if ($match['exact'])
         $exact = true;
   }
   if (trim($title) !== '') {
      $query = $dbh->prepare('SELECT id, name FROM recipes WHERE name = ?');
      $query->execute([trim($title)]);
      foreach ($query->fetchAll() as $row) {
         $ids[(int) $row['id']] = true;
         $names[(int) $row['id']] = (string) $row['name'];
         $exact = true;
      }
   }
   $matches = [];
   foreach ($ids as $id => $unused)
      $matches[$id] = $names[$id];
   ksort($matches);
   return [$matches, $exact];
}

// Resolves the draft category or the best real fallback, excluding the test
// category. Returns [id, name, note]; the note reports a fallback, empty means
// the draft named a real category.
function pdf_save_category(PDO $dbh, string $name): array
{
   $name = trim($name);
   if ($name !== '' && strcasecmp($name, 'Test Category') !== 0) {
      $query = $dbh->prepare('SELECT id, name FROM categories WHERE name = ?');
      $query->execute([$name]);
      if (($row = $query->fetch()))
         return [(int) $row['id'], (string) $row['name'], ''];
      $note = "The extracted category \"$name\" is not in the recipe book. ";
   } elseif ($name !== '') {
      $note = 'The extracted category "Test Category" is not usable. ';
   } else {
      $note = 'The source does not name a category. ';
   }
   $fallback = $dbh->query("SELECT c.id, c.name FROM categories c
      LEFT JOIN recipes r ON r.category = c.id
      WHERE c.name <> 'Test Category'
      GROUP BY c.id, c.name
      ORDER BY COUNT(r.id) DESC, c.id
      LIMIT 1")->fetch();
   if (!$fallback)
      throw new InvalidArgumentException('No recipe book category is available for this recipe.');
   $note .= "Saved under the category \"{$fallback['name']}\". Check the category before keeping the recipe.";
   return [(int) $fallback['id'], (string) $fallback['name'], $note];
}

function pdf_save_result(PDO $dbh, array $draft, array $imagePaths): array
{
   [$matches, $exact] = pdf_save_matches($dbh, $draft['name']);
   if ($matches) {
      if (count($matches) > 1) {
         $listed = [];
         foreach ($matches as $id => $name)
            $listed[] = "\"$name\" (#$id)";
         return ['uncertain', 'The title matches several saved recipes: ' . implode(', ', $listed)
            . '. Review manually.', null];
      }
      $id = array_key_first($matches);
      $message = $exact
         ? "Matches the saved recipe \"{$matches[$id]}\" (#$id). Review before merging; nothing was changed."
         : "Possible match with the saved recipe \"{$matches[$id]}\" (#$id). Review before saving; nothing was changed.";
      return ['existing', $message, $id];
   }

   $name = $draft['name'];
   if ($name === '')
      throw new InvalidArgumentException('The extracted recipe has no usable title. Review it manually.');
   if (pdf_save_length($name) > PDF_SAVE_NAME_LIMIT)
      throw new InvalidArgumentException('The extracted title is too long to save. Review it manually.');
   $category = pdf_save_category($dbh, $draft['category']);
   $ingredients = 0;
   foreach ($draft['lines'] as $line) {
      if ($line['name'] !== '')
         ++$ingredients;
   }
   if (!$ingredients)
      throw new InvalidArgumentException('The extracted recipe has no ingredient list. Review it manually.');

   $insert = $dbh->prepare('INSERT INTO recipes (name, "time", category, servings, calories,
      energy_density, carbs, fat, protein, fiber, instructions, import_pending)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)');
   $insert->execute([
      $name,
      pdf_save_number($draft, 'time'),
      $category[0],
      pdf_save_number($draft, 'servings'),
      pdf_save_number($draft, 'calories'),
      pdf_save_number($draft, 'ed'),
      pdf_save_number($draft, 'carbs'),
      pdf_save_number($draft, 'fat'),
      pdf_save_number($draft, 'protein'),
      pdf_save_number($draft, 'fiber'),
      recipe_instructions($draft['instructions']),
   ]);
   $recipeId = (int) $dbh->lastInsertId();
   // Ingredient matching may already have replaced line names and attached
   // USDA nutrition; save_recipe_lines applies nutrition to new lines only.
   save_recipe_lines($dbh, $recipeId, pdf_save_rows($draft, pdf_save_unit_map($dbh)), true);
   pdf_save_photos($dbh, $recipeId, $imagePaths);
   return ['new', $category[2], $recipeId];
}

function pdf_save_number(array $draft, string $field): string
{
   $value = $draft[$field];
   if ($value === '')
      return '0';
   if (!is_numeric($value))
      throw new InvalidArgumentException('The extracted ' . PDF_SAVE_NUMBERS[$field]
         . " value \"$value\" is not a number. Review it manually.");
   return $value;
}

function pdf_save_unit_map(PDO $dbh): array
{
   $units = [];
   foreach ($dbh->query('SELECT id, sname FROM units') as $row)
      $units[$row['sname']] = (int) $row['id'];
   return $units;
}

function pdf_save_rows(array $draft, array $units): array
{
   $rows = [];
   foreach ($draft['lines'] as $line) {
      if ($line['unit'] !== '') {
         if (!isset($units[$line['unit']]))
            throw new InvalidArgumentException("The extracted unit \"{$line['unit']}\" is not in the recipe book. Review it manually.");
         $row = ['name' => $line['name'], 'amount' => $line['amount'],
            'unit' => $units[$line['unit']], 'comment' => $line['comment']];
      } else {
         // No supported measure: keep the line unmeasured and preserve the
         // original quantity in the comment.
         $comment = trim($line['amount'] . ($line['comment'] !== '' ? ' ' . $line['comment'] : ''));
         $row = ['name' => $line['name'], 'amount' => '', 'unit' => '', 'comment' => $comment,
            'unmeasured' => '1'];
      }
      if (isset($line['nutrition']))
         $row['nutrition'] = $line['nutrition'];
      $rows[] = $row;
   }
   return $rows;
}

// Stores the scanned source pages as private photos on new auto saves only.
function pdf_save_photos(PDO $dbh, int $recipeId, array $imagePaths): void
{
   $insert = $dbh->prepare("INSERT INTO recipe_photos (id, recipe, mime, caption, is_public, image)
      VALUES (?, ?, 'image/jpeg', '', 0, ?)");
   foreach ($imagePaths as $path) {
      $image = @file_get_contents($path, false, null, 0, PDF_SAVE_PHOTO_LIMIT + 1);
      if ($image === false || $image === '')
         throw new RuntimeException('Could not read the scanned page image.');
      if (strlen($image) > PDF_SAVE_PHOTO_LIMIT)
         throw new RuntimeException('The scanned page image is too large to store.');
      $size = @getimagesizefromstring($image);
      if (!$size || ($size['mime'] ?? null) !== 'image/jpeg')
         throw new RuntimeException('The scanned page image is not a readable JPEG.');
      $insert->bindValue(1, bin2hex(random_bytes(16)));
      $insert->bindValue(2, $recipeId, PDO::PARAM_INT);
      $insert->bindValue(3, $image, PDO::PARAM_LOB);
      $insert->execute();
   }
}

function pdf_save_finish(PDO $dbh, string $job, int $position, string $status, string $message,
   ?int $recipeId): void
{
   $update = $dbh->prepare('UPDATE pdf_items SET status = ?, message = ?, recipe = ?
      WHERE job = ? AND position = ?');
   $update->bindValue(1, $status);
   $update->bindValue(2, pdf_save_clip($message, PDF_SAVE_MESSAGE_LIMIT));
   if ($recipeId === null)
      $update->bindValue(3, null, PDO::PARAM_NULL);
   else
      $update->bindValue(3, $recipeId, PDO::PARAM_INT);
   $update->bindValue(4, $job);
   $update->bindValue(5, $position, PDO::PARAM_INT);
   $update->execute();
}

// Parks an unusable draft in its own transaction after the failed save rolled back.
function pdf_save_uncertain(PDO $dbh, string $job, int $position, array $draft, array $pages,
   string $message): void
{
   $dbh->beginTransaction();
   try {
      if (pdf_save_item_row($dbh, $job, $position, $draft, $pages))
         pdf_save_finish($dbh, $job, $position, 'uncertain', $message, null);
      $dbh->commit();
   } catch (Throwable $error) {
      if ($dbh->inTransaction())
         $dbh->rollBack();
      throw $error;
   }
}

function pdf_save_payload(array $draft): string
{
   $payload = json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
   return $payload === false ? '' : $payload;
}

function pdf_save_length(string $value): int
{
   if (function_exists('mb_strlen'))
      return mb_strlen($value);
   return (int) preg_match_all('/./us', $value);
}

function pdf_save_clip(string $value, int $limit): string
{
   if (function_exists('mb_substr'))
      return mb_substr($value, 0, $limit);
   preg_match_all('/./us', $value, $parts);
   return implode('', array_slice($parts[0], 0, $limit));
}
