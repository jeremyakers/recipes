<?php require __DIR__ . '/header.php';
   require_once __DIR__ . '/recipe-photos.php';

   $recipe = filter_var($_GET['recipeid'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
   $query = 'SELECT recipes.id, recipes.import_pending, category category_id, categories.name category_name, recipes.name recipe_name, "time", servings, calories, energy_density, carbs, fat, protein, fiber, instructions FROM recipes INNER JOIN categories ON recipes.category = categories.id WHERE recipes.id = ?';
   $result = $recipe === false ? false : dbquery($query, $dbh, array($recipe));
   if(!$result || !($row = db_fetch_array($result)))
   {
      ui_start('Recipe not found', 'recipes');
      ?>
      <div class="page-heading"><h1>Recipe not found</h1></div>
      <section class="panel">
         <p>Choose a recipe from the recipe list.</p>
         <a class="button" href="index.php">Back to recipes</a>
      </section>
      <?php
      ui_end();
      exit;
   }

   $nutrition = [
      'calories' => ['Calories', 'kcal'], 'carbs' => ['Carbs', 'g'], 'fat' => ['Fat', 'g'],
      'protein' => ['Protein', 'g'], 'fiber' => ['Fiber', 'g']
   ];
   $has_nutrition = false;
   foreach(array_keys($nutrition) as $key)
      $has_nutrition = $has_nutrition || (float) $row[$key] != 0;
   $display = filter_var($_POST['idisplay'] ?? null, FILTER_VALIDATE_INT, array('options' => array('min_range' => 0, 'max_range' => 4)));
   $display = $display === false ? 3 : $display;
   ui_start($row['recipe_name'], 'recipes', 'browse.css');
?>
<a class="browse-link" href="index.php">Back to recipes</a>
<?php if ($row['import_pending']) { ?>
   <p class="notice">Imported from PDF · Not yet reviewed. Check quantities and nutrition against the original.</p>
<?php } ?>
<div class="page-heading">
   <div>
      <h1><?= h($row['recipe_name']) ?></h1>
      <div class="browse-nutrition muted">
         <span><?= h($row['category_name']) ?></span>
         <?php if((float) $row['time'] > 0) { ?><span><?= h($row['time']) ?> min</span><?php } ?>
         <?php if((float) $row['servings'] > 0) { ?><span>Servings: <?= h($row['servings']) ?></span><?php } ?>
      </div>
   </div>
   <?php if($can_edit) { ?>
      <div class="actions">
         <?php if (recipe_import_endpoint()) { ?>
            <a class="button" href="editrecipe.php?recipeid=<?= h($recipe) ?>&amp;import=1&amp;review=1#import">Review and complete</a>
         <?php } ?>
         <a class="button primary" href="editrecipe.php?recipeid=<?= h($recipe) ?>">Edit recipe</a>
      </div>
   <?php } ?>
</div>
<section class="panel" aria-labelledby="recipe-nutrition">
   <h2 id="recipe-nutrition">Nutrition per serving</h2>
   <?php if($has_nutrition) { ?>
      <dl class="browse-stats">
         <?php foreach($nutrition as $key => [$label, $unit]) { ?>
            <div><dt><?= h($label) ?></dt><dd><?= $row[$key] === null ? '—' : h($row[$key]) . ' ' . h($unit) ?></dd></div>
         <?php } ?>
         <div><dt>Energy density</dt><dd><?= $row['energy_density'] === null ? '—' : h($row['energy_density']) . ' kcal/g' ?></dd></div>
      </dl>
   <?php } else { ?>
      <p class="muted">Nutrition not available.</p>
   <?php } ?>
</section>
<section class="panel" aria-labelledby="recipe-ingredients">
   <h2 id="recipe-ingredients">Ingredients</h2>
   <div class="table-wrap" tabindex="0" role="region" aria-label="Recipe ingredient table">
      <?php print_ingredients($recipe, false, true, $display); ?>
   </div>
</section>
<section class="panel browse-instructions" aria-labelledby="recipe-instructions">
   <h2 id="recipe-instructions">Instructions</h2>
   <?php if (trim($row['instructions'] ?? '') === '') { ?><p class="muted">No instructions recorded.</p><?php } ?>
   <?php recipe_scan_photo_order($dbh, $recipe); ?>
   <div class="table-wrap"><?php show_recipe_photos($recipe, $row['instructions'] ?? ''); ?></div>
</section>
<?php ui_end(); ?>
