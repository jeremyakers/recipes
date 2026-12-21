<?php
require __DIR__.'/header.php';
require_editor();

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

if(isset($_POST['save']))
{
   $unit = (int) ($_POST['unit'] ?? 2);
   $weight = (int) ($_POST['weight_select'] ?? 2);
   $volume = (int) ($_POST['volume_select'] ?? 6);
   foreach(array_keys($defaults) as $field)
   {
      $value = $_POST[$field] ?? '';
      $ingredient[$field] = is_string($value) ? $value : '';
      if($field !== 'name' && ($value !== '' && !is_numeric($value)))
         $errors['numbers'] = 'Package, conversion and nutrition values must be numbers.';
   }
   $name = trim($ingredient['name']);
   if($name === '')
      $errors['name'] = 'Enter an ingredient name.';

   if(!$errors)
   {
      $data = $ingredient;
      $data['name'] = $name;
      foreach($data as $field => $value)
      {
         if($value === '')
            $data[$field] = $field === 'units' ? 1 : 0;
      }
      if((float) $data['size'] != 0)
      {
         $mult = find_unit_mult($unit);
         if($mult == 0)
            $mult = $ingredientid ? find_count_mult($ingredientid) : 0;
         $data['size'] *= (float) $mult;
      }
      if((float) $data['ounces_cup'] != 0)
         $data['ounces_cup'] *= (float) find_unit_mult($weight) * (float) find_units_cup($volume);

      $params = array_values($data);
      if($ingredientid)
      {
         $sql = 'UPDATE ingredients SET name = ?, "size" = ?, cost = ?, units = ?, recipe = ?, serving_size = ?, calories = ?, carbs = ?, fat = ?, protein = ?, fiber = ?, ounces_cup = ? WHERE id = ?';
         $params[] = $ingredientid;
      }
      else
         $sql = 'INSERT INTO ingredients (name, "size", cost, units, recipe, serving_size, calories, carbs, fat, protein, fiber, ounces_cup) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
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
   $result = dbquery('SELECT name, "size", cost, recipe, serving_size, calories, carbs, fat, protein, fiber, units, ounces_cup FROM ingredients WHERE id = ?', $dbh, [$ingredientid]);
   $ingredient = db_fetch_array($result);
   if(!$ingredient)
   {
      http_response_code(404);
      $errors[] = 'Ingredient not found.';
      $missing = true;
      $saved = false;
   }
   $unit = $weight = 2;
   $volume = 6;
   if ($ingredient && !$ingredient['serving_size'] && !$ingredient['calories']
       && !$ingredient['carbs'] && !$ingredient['fat'] && !$ingredient['protein'] && !$ingredient['fiber']) {
      foreach (['serving_size', 'calories', 'carbs', 'fat', 'protein', 'fiber'] as $field)
         $ingredient[$field] = '';
   }
}

$title = $deleted ? 'Ingredient deleted' : ($ingredientid ? 'Edit ingredient' : 'New ingredient');
$usdaAvailable = !$deleted && !$missing && usda_available();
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
         <p class="muted">Only the name is required. You can add the rest later.</p>
         <section aria-labelledby="nutrition-heading">
             <h2 id="nutrition-heading">Nutrition per serving</h2>
             <p class="muted">Use the serving size and nutrients from the package label. A serving weight is needed for recipe calculations. Blank nutrients are stored as zero.</p>
             <?php if ($usdaAvailable) { ?>
                <div class="usda-lookup" data-usda></div>
             <?php } else { ?>
                <p class="muted">USDA lookup is not configured. Enter nutrition manually.</p>
             <?php } ?>
             <div class="grid">
                <?php foreach(['serving_size' => 'Serving size (g)', 'calories' => 'Calories (kcal)', 'carbs' => 'Carbs (g)', 'fat' => 'Fat (g)', 'protein' => 'Protein (g)', 'fiber' => 'Fiber (g)'] as $field => $label) { ?>
                   <label class="field"><?= h($label) ?> <input type="text" inputmode="decimal" name="<?= h($field) ?>" value="<?= h($ingredient[$field]) ?>" data-ingredient-nutrient="<?= h($field) ?>"></label>
               <?php } ?>
            </div>
         </section>
         <details <?= $saveFailed ? 'open' : '' ?>>
            <summary>Package and price</summary>
            <div class="grid">
               <label class="field">Package size <input type="text" inputmode="decimal" name="size" value="<?= h($ingredient['size']) ?>"></label>
               <label class="field">Size unit <select name="unit"><?php print_unit_options($unit, ''); ?></select></label>
               <label class="field">Package price ($) <input type="text" inputmode="decimal" name="cost" value="<?= h($ingredient['cost']) ?>"></label>
               <label class="field">Units per package <input type="text" inputmode="decimal" name="units" value="<?= h($ingredient['units']) ?>"></label>
            </div>
         </details>
         <details <?= $saveFailed || isset($_GET['estimate']) ? 'open' : '' ?>>
             <summary>Weight and volume conversion</summary>
             <p class="muted">Enter the weight of one selected volume unit, for example 4 ounces per cup.</p>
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
         <details <?= $saveFailed ? 'open' : '' ?>>
            <summary>Linked recipe</summary>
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
