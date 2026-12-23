<?php
require __DIR__.'/header.php';
require_editor();
require_once __DIR__ . '/recipe-lines.php';

$ingredientid = (int) ($_POST['ingredientid'] ?? $_GET['ingredientid'] ?? 0);
$returnrecipe = (int) ($_GET['returnrecipe'] ?? $_POST['returnrecipe'] ?? 0);
if(isset($_POST['new']))
   $ingredientid = 0;

$defaults = array(
   'name' => '', 'size' => '', 'cost' => '', 'units' => 1, 'recipe' => 0,
   'serving_size' => '', 'calories' => '', 'carbs' => '', 'fat' => '',
   'protein' => '', 'fiber' => '', 'ounces_cup' => ''
);
$ingredient = $defaults;
$unit = $weight = 2;
$volume = 6;
$saved = $deleted = false;
$errors = [];
$itemWeight = null; // Posted value, kept when a save fails.
$itemUnit = 2;
$nutritionLabels = ['serving_size' => 'Serving size (g)', 'calories' => 'Calories (kcal)', 'carbs' => 'Carbs (g)',
   'fat' => 'Fat (g)', 'protein' => 'Protein (g)', 'fiber' => 'Fiber (g)'];

if(isset($_POST['save']))
{
   $previousLink = $ingredientid ? (int) dbquery('SELECT recipe FROM ingredients WHERE id = ?', $dbh, [$ingredientid])->fetchColumn() : 0;
   $linkedSave = $previousLink || (int) ($_POST['recipe'] ?? 0);
   $unit = (int) ($_POST['unit'] ?? 2);
   $weight = (int) ($_POST['weight_select'] ?? 2);
   $volume = (int) ($_POST['volume_select'] ?? 6);
   foreach(array_keys($defaults) as $field)
   {
      $value = $_POST[$field] ?? ($field === 'recipe' ? (string)$previousLink : '');
      if ($linkedSave && isset($nutritionLabels[$field])) $value = '';
      $ingredient[$field] = is_string($value) ? $value : '';
      if($field !== 'name' && ($value !== '' && !is_numeric($value)))
         $errors['numbers'] = 'Package, conversion and nutrition values must be numbers.';
   }
   $itemWeight = is_string($_POST['item_weight'] ?? null) ? trim($_POST['item_weight']) : null;
   $itemUnit = (int) ($_POST['item_weight_unit'] ?? 2);
   $itemWas = $_POST['item_weight_was'] ?? '';
   $itemChanged = $itemWeight !== null && ($itemWeight !== $itemWas || ($itemWeight !== '' && $itemUnit !== 2));
   if($itemChanged && $itemWeight !== '' && (!is_numeric($itemWeight) || $itemWeight < 0))
      $errors['numbers'] = 'Package, conversion and nutrition values must be numbers.';
   $name = trim($ingredient['name']);
   $ingredient['cup_estimate'] = (float)$ingredient['ounces_cup'] > 0
      ? recipe_line_cup_estimate($_POST['cup_estimate'] ?? '') : '';
   if($name === '')
      $errors['name'] = 'Enter an ingredient name.';

   if(!$errors)
   {
      $data = $ingredient;
      $data['name'] = $name;
      foreach($data as $field => $value)
      {
         if($value === '' && $field !== 'cup_estimate')
            $data[$field] = $field === 'units' ? 1 : 0;
      }
      if((float) $data['size'] != 0)
      {
         $mult = find_unit_mult($unit);
         if($mult == 0)
            $mult = $ingredientid ? find_count_mult($ingredientid) : 0;
         $data['size'] *= (float) $mult;
      }
      // The weight of one item is stored as package ounces divided by items.
      if($itemChanged)
      {
         $ounces = (float) $itemWeight * (float) find_unit_mult($itemUnit);
         $sizeChanged = isset($_POST['size_was']) && ($_POST['size'] !== $_POST['size_was'] || $unit !== 2);
         $unitsChanged = isset($_POST['units_was']) && $_POST['units'] !== $_POST['units_was'];
         $size = (float) $data['size'];
         $count = (float) $data['units'];
         if(!$ounces)
         {
            // Clearing it removes a bare item weight, but never a priced or counted package.
            if(!$sizeChanged && $count <= 1 && !(float) $data['cost'])
               $data['size'] = 0;
         }
         elseif($sizeChanged && !$unitsChanged && $size > 0)
            $data['units'] = $size / $ounces;
         elseif(!$sizeChanged && !$unitsChanged && $count <= 1 && $size > 0 && (float) $data['cost'] > 0)
            $data['units'] = $size / $ounces; // Keep the priced package; count its items.
         elseif(!($sizeChanged && $unitsChanged))
         {
            $data['units'] = $count > 0 ? $count : 1;
            $data['size'] = $ounces * $data['units'];
         }
      }
      if((float) $data['ounces_cup'] != 0)
         $data['ounces_cup'] *= (float) find_unit_mult($weight) * (float) find_units_cup($volume);

      $params = array_values($data);
      if($ingredientid)
      {
         // Do not overwrite the ingredient's original label when linking,
         // editing package details, or unlinking a recipe.
         if ($linkedSave) {
            $data = array_diff_key($data, $nutritionLabels);
            if (!isset($_POST['ounces_cup'])) unset($data['ounces_cup'], $data['cup_estimate']);
         }
         $assignments = array_map(static fn($field) => "`$field` = ?", array_keys($data));
         $sql = 'UPDATE ingredients SET ' . implode(', ', $assignments) . ' WHERE id = ? AND recipe = ?';
         $params = [...array_values($data), $ingredientid, $previousLink];
      }
      else
         $sql = 'INSERT INTO ingredients (name, "size", cost, units, recipe, serving_size, calories, carbs, fat, protein, fiber, ounces_cup, cup_estimate) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
      try {
         $result = $dbh->prepare($sql);
         $result->execute($params);
         if(!$ingredientid)
            $ingredientid = (int) $dbh->lastInsertId();
         $saved = true;
      } catch(PDOException $error) {
         if(($error->errorInfo[1] ?? null) === 1062)
         {
            http_response_code(409);
            $errors[] = 'That ingredient name is already in use. Choose another name.';
         }
         else
         {
            error_log('Recipes database error: ' . $error->getCode());
            $errors[] = 'Could not save the ingredient. Please try again.';
         }
      }
   }
}
elseif(isset($_POST['delete']))
{
   if(($_POST['deleteconfirm'] ?? '') !== '2')
      $errors[] = 'Choose Yes to confirm deletion.';
   elseif(!$ingredientid)
      $errors[] = 'Ingredient not found.';
   else
   {
      try {
         $result = $dbh->prepare('DELETE FROM ingredients WHERE id = ?');
         $result->execute([$ingredientid]);
         $deleted = true;
      } catch(PDOException $error) {
         if(($error->errorInfo[1] ?? null) === 1451)
         {
            http_response_code(409);
            $errors[] = 'This ingredient is still in use. Remove its links before deleting it.';
         }
         else
         {
            error_log('Recipes database error: ' . $error->getCode());
            $errors[] = 'Could not delete the ingredient. Please try again.';
         }
      }
   }
}

$saveFailed = isset($_POST['save']) && !$saved;
$missing = false;
if($ingredientid && !$deleted && !$saveFailed)
{
   $result = dbquery('SELECT name, "size", cost, recipe, serving_size, calories, carbs, fat, protein, fiber, units, ounces_cup, cup_estimate FROM ingredients WHERE id = ?', $dbh, [$ingredientid]);
   $ingredient = db_fetch_array($result);
   if(!$ingredient)
   {
      http_response_code(404);
      $errors[] = 'Ingredient not found.';
      $missing = true;
      $saved = false;
   }
   $unit = $weight = $itemUnit = 2;
   $volume = 6;
   $itemWeight = null;
   if ($ingredient && !$ingredient['serving_size'] && !$ingredient['calories']
       && !$ingredient['carbs'] && !$ingredient['fat'] && !$ingredient['protein'] && !$ingredient['fiber']) {
      foreach (['serving_size', 'calories', 'carbs', 'fat', 'protein', 'fiber'] as $field)
         $ingredient[$field] = '';
   }
}

$title = $deleted ? 'Ingredient deleted' : ($ingredientid ? 'Edit ingredient' : 'New ingredient');
$linkedId = !$deleted && !$missing ? (int)$ingredient['recipe'] : 0;
$linkedRecipe = $linkedId ? dbquery('SELECT name, instructions, servings, calories, energy_density, carbs, fat, protein, fiber FROM recipes WHERE id = ?', $dbh, [$linkedId])->fetch() : null;
$profile = $linkedRecipe ? linked_profile($linkedRecipe) : null;
$cupGrams = !empty($profile['cups_per_serving']) ? $profile['serving_size'] / $profile['cups_per_serving'] : null;
$usdaAvailable = !$deleted && !$missing && !$linkedId && usda_available();
$itemStored = !$saveFailed && !$deleted && !$missing && (float) $ingredient['size'] > 0 && (float) $ingredient['units'] > 0
   ? (string) round($ingredient['size'] / $ingredient['units'], 4) : '';
$itemWas = $saveFailed ? (string) ($_POST['item_weight_was'] ?? '') : $itemStored;
ui_start($title, 'ingredients', 'ingredient.css');
?>
<div class="editor ingredient-editor">
   <div class="page-heading"><h1><?= h($title) ?></h1></div>
   <div class="actions">
      <?php if($returnrecipe) { ?>
         <a class="button" href="editrecipe.php?recipeid=<?= h($returnrecipe) ?>#ingredients">Return to recipe ingredients</a>
      <?php } ?>
      <a class="button" href="ingredients.php">Back to ingredients</a>
   </div>
   <?php if($errors) { ?>
      <div class="error" role="alert">
         <?php foreach($errors as $error) { ?><p><?= h($error) ?></p><?php } ?>
      </div>
   <?php } ?>
   <?php if($deleted) { ?>
      <p class="notice" role="status">Ingredient deleted.</p>
   <?php } elseif(!$missing) { ?>
      <?php if($saved) { ?>
         <p class="notice" role="status">Saved <?= h($ingredient['name']) ?>.</p>
         <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="returnrecipe" value="<?= h($returnrecipe) ?>">
            <button class="button" type="submit" name="new" value="1">Add another</button>
         </form>
      <?php } ?>
       <form method="post" class="panel ingredient-form" data-usda-editor>
         <?= csrf_field() ?>
         <input type="hidden" name="ingredientid" value="<?= h($ingredientid) ?>">
         <input type="hidden" name="returnrecipe" value="<?= h($returnrecipe) ?>">
         <label class="field">Ingredient name
             <input type="text" name="name" value="<?= h($ingredient['name']) ?>" data-usda-name required <?= !$ingredientid || isset($errors['name']) ? 'autofocus' : '' ?>>
         </label>
         <?php if (!$linkedId) { ?><p class="muted">Only the name is required. You can add the rest later.</p><?php } ?>
         <section aria-labelledby="nutrition-heading">
             <h2 id="nutrition-heading">Nutrition per serving</h2>
             <?php if ($linkedRecipe) { ?>
                <p>Read-only · From the linked recipe <a href="showrecipe.php?recipeid=<?= $linkedId ?>"><?= h($linkedRecipe['name']) ?></a>.</p>
                <dl class="grid linked-values">
                   <?php foreach ($nutritionLabels + ['energy_density' => 'Energy density (kcal/g)'] as $field => $label) { ?>
                      <div><dt><?= h($field === 'serving_size' ? 'Estimated serving weight' : $label) ?></dt>
                         <dd><?= $field === 'serving_size' ? ($profile ? h(round($profile['serving_size'], 1)) . ' g' : 'Unknown') : h($linkedRecipe[$field]) ?></dd>
                      </div>
                   <?php } ?>
                </dl>
                <?php if ($profile) { ?>
                   <p class="muted">1 count = 1 full batch (<?= h($linkedRecipe['servings']) ?> servings). Estimated batch weight: <?= h(round($profile['serving_size'] * $linkedRecipe['servings'], 1)) ?> g, based on calories and energy density.</p>
                <?php } ?>
                <?php if ($cupGrams) { ?>
                   <p class="muted">Estimated weight per cup: <?= h(round($cupGrams, 1)) ?> g (<?= h(round($cupGrams / 28.349523125, 2)) ?> oz). Based on the recipe’s yield, calories and energy density.</p>
                <?php } ?>
                <a class="button" href="editrecipe.php?recipeid=<?= $linkedId ?>#nutrition">Edit nutrition in recipe</a>
             <?php } elseif ($linkedId) { ?>
                <p class="notice">The linked recipe is unavailable. Choose a different recipe or unlink it below.</p>
             <?php } else { ?>
             <p class="muted">Use the serving size and nutrients from the package label. A serving weight is needed for recipe calculations. Blank nutrients are stored as zero.</p>
             <?php if ($usdaAvailable) { ?>
                <div class="usda-lookup" data-usda></div>
             <?php } else { ?>
                <p class="muted">USDA lookup is not configured. Enter nutrition manually.</p>
             <?php } ?>
             <div class="grid">
                <?php foreach($nutritionLabels as $field => $label) { ?>
                   <label class="field"><?= h($label) ?> <input type="text" inputmode="decimal" name="<?= h($field) ?>" value="<?= h($ingredient[$field]) ?>" data-ingredient-nutrient="<?= h($field) ?>"></label>
               <?php } ?>
            </div>
            <?php } ?>
         </section>
         <details <?= $saveFailed ? 'open' : '' ?>>
            <summary>Package and price</summary>
            <div class="grid">
               <label class="field">Package size <input type="text" inputmode="decimal" name="size" value="<?= h($ingredient['size']) ?>"></label>
               <label class="field">Size unit <select name="unit"><?php print_unit_options($unit, ''); ?></select></label>
               <label class="field">Package price ($) <input type="text" inputmode="decimal" name="cost" value="<?= h($ingredient['cost']) ?>"></label>
               <label class="field">Units per package <input type="text" inputmode="decimal" name="units" value="<?= h($ingredient['units']) ?>"></label>
            </div>
            <input type="hidden" name="size_was" value="<?= h($saveFailed ? ($_POST['size_was'] ?? '') : $ingredient['size']) ?>">
            <input type="hidden" name="units_was" value="<?= h($saveFailed ? ($_POST['units_was'] ?? '') : $ingredient['units']) ?>">
         </details>
         <?php if (!$cupGrams) { ?>
         <input type="hidden" name="cup_estimate" data-cup-estimate value="<?= h($ingredient['cup_estimate'] ?? '') ?>">
         <p class="muted" data-cup-estimate-note <?= empty($ingredient['cup_estimate']) ? 'hidden' : '' ?>>
            <?php if (!empty($ingredient['cup_estimate'])) { ?>
               Estimated <?= round((float)$ingredient['ounces_cup'] * 28.349523125, 2) ?> g/cup from <?= h($ingredient['cup_estimate']) ?>.
            <?php } ?>
         </p>
         <details <?= $saveFailed || isset($_GET['estimate']) ? 'open' : '' ?>>
             <summary>Weight and volume conversion</summary>
             <?php if (!$linkedId) { ?>
             <p class="muted">For ingredients you count, such as eggs or tortillas. A priced package keeps its size and price, and its number of items adjusts. With several units per package already set, the package size adjusts instead.</p>
             <div class="grid">
                <label class="field">Weight of one item <input type="text" inputmode="decimal" name="item_weight" value="<?= h($itemWeight ?? $itemStored) ?>"></label>
                <label class="field">Item weight unit
                   <select name="item_weight_unit"><?php print_unit_options($itemUnit, 'w'); ?></select>
                </label>
             </div>
             <input type="hidden" name="item_weight_was" value="<?= h($itemWas) ?>">
             <?php } ?>
             <p class="muted" style="margin-top: 16px">Enter the weight of one selected volume unit, for example 4 ounces per cup.</p>
             <div class="grid">
                <label class="field">Weight <input type="text" inputmode="decimal" name="ounces_cup" value="<?= h($ingredient['ounces_cup']) ?>" data-ingredient-nutrient="ounces_cup"></label>
                <?php
                $conversionUnits = dbquery('SELECT id, sname, "type", multiplier, in_cup FROM units WHERE "type" IN (\'w\', \'v\') ORDER BY id', $dbh)->fetchAll();
                foreach (['w' => ['Weight unit', 'weight_select', $weight, 'multiplier'],
                   'v' => ['Per volume unit', 'volume_select', $volume, 'in_cup']] as $type => [$label, $field, $selected, $factor]) { ?>
                   <label class="field"><?= h($label) ?>
                      <select name="<?= h($field) ?>" data-usda-unit>
                         <?php foreach ($conversionUnits as $option) {
                            if ($option['type'] !== $type) continue; ?>
                            <option value="<?= h($option['id']) ?>" data-factor="<?= h($option[$factor]) ?>"<?= $option['id'] == ($selected ?: 6) ? ' selected' : '' ?>><?= h($option['sname']) ?></option>
                         <?php } ?>
                      </select>
                   </label>
                <?php } ?>
            </div>
         </details>
         <?php } ?>
         <details <?= $saveFailed ? 'open' : '' ?>>
            <summary>Linked recipe</summary>
            <p class="muted">Save to switch nutrition sources. Linking uses the recipe’s values; choosing None restores the ingredient’s own values.</p>
            <label class="field">Recipe
               <select name="recipe">
                  <option value="0">None</option>
                  <?php print_recipe_options($ingredient['recipe']); ?>
               </select>
            </label>
         </details>
         <div class="actions"><button class="button primary" type="submit" name="save" value="1">Save ingredient</button></div>
      </form>
      <?php if($ingredientid) { ?>
         <details class="panel" <?= isset($_POST['delete']) ? 'open' : '' ?>>
            <summary>Delete ingredient</summary>
            <form method="post">
               <?= csrf_field() ?>
               <input type="hidden" name="ingredientid" value="<?= h($ingredientid) ?>">
               <input type="hidden" name="returnrecipe" value="<?= h($returnrecipe) ?>">
               <label class="field">Permanently delete this ingredient?
                  <select name="deleteconfirm"><option value="1">No</option><option value="2">Yes</option></select>
               </label>
               <div class="actions"><button class="button danger" type="submit" name="delete" value="1">Delete ingredient</button></div>
            </form>
         </details>
      <?php } ?>
   <?php } ?>
</div>
<?php if ($usdaAvailable) { ?><script src="usda.js?v=<?= filemtime(__DIR__ . '/usda.js') ?>" defer></script><?php } ?>
<?php ui_end(); ?>
