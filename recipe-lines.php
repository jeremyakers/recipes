<?php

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
      if (!is_string($name) || !is_string($comment)
          || !(is_string($amount) || is_int($amount) || is_float($amount))) {
         throw new InvalidArgumentException("Ingredient line $line is invalid.");
      }

      $name = trim($name);
      $amount = trim((string) $amount);
      // A blank editor row may already have a unit selected.
      if ($name === '' && $amount === '' && trim($comment) === ''
          && is_array($nutrition) && !array_filter($nutrition, static function ($value) {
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
            'nutrition' => $nutrition,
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
         'nutrition' => $nutrition,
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
   return $values;
}

// The caller checks for stale edits inside the transaction and commits or rolls back.
function save_recipe_lines($dbh, $recipeid, $rows)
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
      serving_size, calories, carbs, fat, protein, fiber, ounces_cup)
      VALUES (?, 0, 1, 0, ?, ?, ?, ?, ?, ?, ?, ?)');
   $assignments = [];
   foreach ($lines as $line => $row) {
      $findIngredient->execute([$row['name']]);
      $ingredient = $findIngredient->fetch(PDO::FETCH_ASSOC);
      if ($ingredient) {
         $id = $ingredient['id'];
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
}
