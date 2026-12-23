<?php
require_once __DIR__ . '/recipe-links.php';

// The legacy library stores missing values as zero. A positive serving size
// or any recorded nutrient means this is not a blank import.
const EMPTY_INGREDIENT_SQL = 'recipe = 0 AND serving_size <= 0 AND calories = 0
   AND carbs = 0 AND fat = 0 AND protein = 0 AND fiber = 0';

function recipe_lines($dbh, $recipeid)
{
   $query = $dbh->prepare('SELECT i.name, ri.amount, ri.unit, ri.comment, u.sname
      FROM recipe_ingredients AS ri JOIN ingredients AS i ON i.id = ri.ingredient
      JOIN units AS u ON u.id = ri.unit
      WHERE ri.recipe = ? ORDER BY ri.pos, ri.ingredient');
   $query->execute([$recipeid]);
   $lines = [];
   while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
      // The legacy schema requires both columns. Zero count means explicitly unmeasured.
      if ((float) $row['amount'] === 0.0 && $row['sname'] === 'count') {
         $row['amount'] = $row['unit'] = '';
         $row['unmeasured'] = '1';
      }
      unset($row['sname']);
      $lines[] = $row;
   }
   return $lines;
}

function recipe_line_amount($value, $line)
{
   if (is_numeric($value)) {
      $amount = (float) $value;
   } elseif (preg_match('~\A(?:(\d+)\s+)?(\d+)\s*/\s*(\d+)\z~', $value, $parts)
             && (float) $parts[3] > 0) {
      $amount = (float) $parts[1] + (float) $parts[2] / (float) $parts[3];
   } else {
      $amount = 0;
   }
   if (!is_finite($amount) || $amount <= 0) {
      throw new InvalidArgumentException("Ingredient line $line: enter a positive amount, such as 0.5, 1/2 or 1 1/2.");
   }
   return $amount;
}

// Optional source cut for a cup conversion (for example, "chopped"). Bad
// metadata is ignored rather than making an otherwise usable line unsavable.
function recipe_line_cup_estimate($value): string
{
   if (!is_string($value))
      return '';
   $value = trim($value);
   return preg_match('/^[a-z ]{1,32}$/D', $value) === 1 ? $value : '';
}

function recipe_line_rows($rows)
{
   if (!is_array($rows)) {
      throw new InvalidArgumentException('Enter ingredients as a list of lines.');
   }

   $lines = [];
   $line = 0;
   foreach ($rows as $row) {
      ++$line;
      if (!is_array($row)) {
         throw new InvalidArgumentException("Ingredient line $line is invalid.");
      }
      $name = $row['name'] ?? '';
      $amount = $row['amount'] ?? '';
      $unit = $row['unit'] ?? '';
      $comment = $row['comment'] ?? '';
      $nutrition = $row['nutrition'] ?? [];
      $complete = $row['complete_existing'] ?? null;
      if (!is_string($name) || !is_string($comment)
          || !(is_string($amount) || is_int($amount) || is_float($amount))) {
         throw new InvalidArgumentException("Ingredient line $line is invalid.");
      }

      $name = trim($name);
      $amount = trim((string) $amount);
      // A blank editor row may already have a unit selected.
      if ($name === '' && $amount === '' && trim($comment) === ''
          && is_array($nutrition) && !array_filter(array_diff_key($nutrition, ['cup_estimate'=>true]), static function ($value) {
             return $value !== null && (!is_string($value) || trim($value) !== '');
          })) {
         continue;
      }
      if ($name === '') {
         throw new InvalidArgumentException("Ingredient line $line: enter an ingredient name.");
      }
      if (($row['unmeasured'] ?? '') === '1' && $amount === '' && $unit === '') {
         $lines[$line] = [
            'name' => $name, 'amount' => 0, 'unit' => null, 'comment' => $comment,
            'nutrition' => $nutrition, 'complete_existing' => $complete, 'weight' => [],
         ];
         continue;
      }
      $amount = recipe_line_amount($amount, $line);
      $unit = is_string($unit) || is_int($unit)
         ? filter_var($unit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])
         : false;
      if ($unit === false) {
         throw new InvalidArgumentException("Ingredient line $line: choose a unit.");
      }
      $lines[$line] = [
         'name' => $name, 'amount' => $amount, 'unit' => $unit, 'comment' => $comment,
         'nutrition' => $nutrition, 'complete_existing' => $complete,
         'weight' => is_array($row['weight'] ?? null) ? $row['weight'] : [],
      ];
   }
   return $lines;
}

function recipe_line_nutrition($nutrition, $line)
{
   if (!is_array($nutrition)) {
      throw new InvalidArgumentException("Ingredient line $line: enter valid nutrition values.");
   }
   $values = [];
   foreach (['size' => 'size', 'serving_size' => 'serving size', 'calories' => 'calories',
      'carbs' => 'carbs', 'fat' => 'fat', 'protein' => 'protein', 'fiber' => 'fiber',
      'ounces_cup' => 'ounces per cup'] as $field => $label) {
      $value = $nutrition[$field] ?? '';
      $value = is_string($value) ? trim($value) : $value;
      if ($value !== '' && (!is_numeric($value) || !is_finite((float) $value))) {
         throw new InvalidArgumentException("Ingredient line $line: $label must be a number.");
      }
      $values[] = $value === '' ? 0 : $value;
   }
   $values[] = $values[7] > 0 ? recipe_line_cup_estimate($nutrition['cup_estimate'] ?? null) : '';
   return $values;
}

// Estimated weights for a library ingredient that has none. A recorded weight always wins.
function recipe_line_weight($dbh, $id, array $weight): void
{
   $ounces = static fn($field) => is_numeric($weight[$field] ?? null) && is_finite((float) $weight[$field])
      ? max(0, (float) $weight[$field]) : 0;
   if ($size = $ounces('size'))
      $dbh->prepare('UPDATE ingredients SET units = IF(units > 0, units, 1), `size` = ? * units
         WHERE id = ? AND recipe = 0 AND `size` <= 0')->execute([$size, $id]);
   if ($cup = $ounces('ounces_cup'))
      $dbh->prepare('UPDATE ingredients SET ounces_cup = ?, cup_estimate = ?
         WHERE id = ? AND recipe = 0 AND ounces_cup <= 0')
         ->execute([$cup, recipe_line_cup_estimate($weight['cup_estimate'] ?? null), $id]);
}

// The caller checks for stale edits inside the transaction and commits or rolls back.
function save_recipe_lines($dbh, $recipeid, $rows, bool $import = false)
{
   $lines = recipe_line_rows($rows);
   $current = $dbh->prepare('SELECT ingredient FROM recipe_ingredients WHERE recipe = ?');
   $current->execute([$recipeid]);
   $existing = [];
   while ($row = $current->fetch(PDO::FETCH_ASSOC)) {
      $existing[$row['ingredient']] = true;
   }

   $findUnit = $dbh->prepare('SELECT id FROM units WHERE id = ?');
   $countUnit = null;
   foreach ($lines as $line => $row) {
      if ($row['unit'] === null) {
         $countUnit ??= $dbh->query("SELECT id FROM units WHERE sname = 'count'")->fetchColumn();
         if (!$countUnit)
            throw new InvalidArgumentException("Ingredient line $line: this database has no count unit.");
         $lines[$line]['unit'] = $countUnit;
         continue;
      }
      $findUnit->execute([$row['unit']]);
      if (!$findUnit->fetch(PDO::FETCH_ASSOC)) {
         throw new InvalidArgumentException("Ingredient line $line: choose a valid unit.");
      }
   }

   $findIngredient = $dbh->prepare('SELECT id FROM ingredients WHERE name = ? ORDER BY id LIMIT 1');
   $createIngredient = $dbh->prepare('INSERT INTO ingredients (name, cost, units, recipe, `size`,
      serving_size, calories, carbs, fat, protein, fiber, ounces_cup, cup_estimate)
      VALUES (?, 0, 1, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
   $assignments = [];
   foreach ($lines as $line => $row) {
      $findIngredient->execute([$row['name']]);
      $ingredient = $findIngredient->fetch(PDO::FETCH_ASSOC);
      if ($row['complete_existing'] !== null) {
         $id = filter_var($row['complete_existing'], FILTER_VALIDATE_INT);
         if (!$ingredient || !$id || $id !== (int) $ingredient['id'])
            throw new InvalidArgumentException("Ingredient line $line: the library entry changed. Check the name before applying nutrition.");
         $nutrition = $row['nutrition'];
         $values = recipe_line_nutrition($nutrition, $line);
         $entered = false;
         foreach (['calories', 'carbs', 'fat', 'protein', 'fiber'] as $key)
            $entered = $entered || trim((string) ($nutrition[$key] ?? '')) !== '';
         if ($values[1] <= 0 || !$entered)
            throw new InvalidArgumentException("Ingredient line $line: enter a serving weight and nutrition, or uncheck the library update.");
         // Never overwrite another editor's work, or an existing conversion or estimate.
         $update = $dbh->prepare('UPDATE ingredients SET `size` = IF(`size` > 0, `size`, ?),
            serving_size = ?, calories = ?, carbs = ?, fat = ?, protein = ?, fiber = ?,
            cup_estimate = IF(ounces_cup > 0, cup_estimate, ?),
            ounces_cup = IF(ounces_cup > 0, ounces_cup, ?)
            WHERE id = ? AND name = ? AND ' . EMPTY_INGREDIENT_SQL);
         // Check the old weight before assigning it, so a manual weight stays unflagged.
         [$values[7], $values[8]] = [$values[8], $values[7]];
         $update->execute([...$values, $id, $row['name']]);
         if (!$update->rowCount())
            throw new InvalidArgumentException("Ingredient line $line: nutrition has already changed. Nothing was overwritten. Reload to use the latest values.");
      } elseif ($ingredient) {
         $id = $ingredient['id'];
         recipe_line_weight($dbh, $id, $row['weight']);
      } else {
         $createIngredient->execute([$row['name'], ...recipe_line_nutrition($row['nutrition'], $line)]);
         $id = $dbh->lastInsertId();
      }
      if (isset($assignments[$id])) {
         throw new InvalidArgumentException("Ingredient line $line repeats an ingredient. Use each ingredient only once.");
      }
      $assignments[$id] = [$row['amount'], $row['unit'], $row['comment'], count($assignments), $recipeid, $id];
   }

   // Delete only links we read, never a link added after that read.
   $remove = $dbh->prepare('DELETE FROM recipe_ingredients WHERE recipe = ? AND ingredient = ?');
   foreach (array_diff_key($existing, $assignments) as $id => $unused) {
      $remove->execute([$recipeid, $id]);
   }
   $update = $dbh->prepare('UPDATE recipe_ingredients SET amount = ?, unit = ?, comment = ?, pos = ?
      WHERE recipe = ? AND ingredient = ?');
   $insert = $dbh->prepare('INSERT INTO recipe_ingredients (amount, unit, comment, pos, recipe, ingredient)
      VALUES (?, ?, ?, ?, ?, ?)');
   foreach ($assignments as $id => $assignment) {
      (isset($existing[$id]) ? $update : $insert)->execute($assignment);
   }
   if ($import)
      recipe_assume_full_batches($dbh, null, (int)$recipeid);
   recipe_links($dbh, (int)$recipeid);
}
