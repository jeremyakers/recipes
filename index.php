<?php
require __DIR__ . '/header.php';
require_once __DIR__ . '/pdf-common.php';
require_once __DIR__ . '/recipe-lines.php';

if(($_GET['clear'] ?? null) === '1')
{
   unset($_SESSION['recipe_search'], $_SESSION['category_select'], $_SESSION['recipe_ingredients_filter'], $_SESSION['adv_search'], $_SESSION['needs_review']);
   header('Location: index.php');
   exit;
}

$sort_columns = array(
   'mycategory' => 'mycategory', 'category_name' => 'category_name',
   'recipe_name' => 'recipe_name', 'recipe_time' => 'recipe_time',
   'servings' => 'servings', 'calories' => 'calories',
   'energy_density' => 'energy_density', 'carbs' => 'carbs',
   'fat' => 'fat', 'protein' => 'protein', 'fiber' => 'fiber',
   'COUNT(ingredient)' => 'ing_count'
);
$sort = $_SESSION['sort'] ?? '';
$sort = is_string($sort) && isset($sort_columns[$sort]) ? $sort : 'mycategory';
$sort_order = ($_SESSION['sort_order'] ?? '') === 'DESC' ? 'DESC' : 'ASC';
$requested_sort = $_GET['sort'] ?? null;
if(is_string($requested_sort) && isset($sort_columns[$requested_sort]))
{
   $sort_order = $sort === $requested_sort && $sort_order === 'ASC' ? 'DESC' : 'ASC';
   $_SESSION['sort'] = $sort = $requested_sort;
   $_SESSION['sort_order'] = $sort_order;
}

if(in_array($_GET['adv_search'] ?? null, array('0', '1'), true))
   $_SESSION['adv_search'] = $_GET['adv_search'];

if(in_array($_GET['format_select'] ?? null, array('Wide', 'Mobile'), true))
   $_SESSION['format_select'] = $_GET['format_select'];

if(is_string($_GET['recipe_search'] ?? null))
   $_SESSION['recipe_search'] = $_GET['recipe_search'];

$id_options = array('options' => array('min_range' => 0));
$requested_category = filter_var($_GET['category_select'] ?? null, FILTER_VALIDATE_INT, $id_options);
if($requested_category !== false)
   $_SESSION['category_select'] = $requested_category;

$format = $_SESSION['format_select'] ?? null;
if(!in_array($format, array('Wide', 'Mobile'), true))
   $format = !empty($mobile) ? 'Mobile' : 'Wide';
$recipe = is_string($_SESSION['recipe_search'] ?? null) ? $_SESSION['recipe_search'] : '';
$category = filter_var($_SESSION['category_select'] ?? null, FILTER_VALIDATE_INT, $id_options);
$category = $category === false ? 0 : $category;
$adv_search = ($_SESSION['adv_search'] ?? '0') === '1';
$dbsort = $sort_columns[$sort];

if(isset($_GET['ingredients']) || isset($_GET['search']))
{
   $_SESSION['recipe_ingredients_filter'] = array();
   foreach(is_array($_GET['ingredients'] ?? null) ? $_GET['ingredients'] : array() as $ingredient)
   {
      $id = filter_var($ingredient, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
      if($id !== false)
         $_SESSION['recipe_ingredients_filter'][$id] = $id;
   }
}
if(isset($_GET['ingredients']) && !empty($_SESSION['recipe_ingredients_filter']))
{
   $_SESSION['adv_search'] = '1';
   $adv_search = true;
}
if(!$adv_search)
   unset($_SESSION['recipe_ingredients_filter']);
$ingredients = array_values($_SESSION['recipe_ingredients_filter'] ?? array());
if (in_array($_GET['needs_review'] ?? null, ['0', '1'], true))
   $_SESSION['needs_review'] = $_GET['needs_review'];
$needsReview = ($_SESSION['needs_review'] ?? '0') === '1';
?>
<?php ui_start('Recipes', 'recipes', 'browse.css'); ?>
<?php if ($can_edit && ($_GET['deleted'] ?? '') === '1') { ?>
   <p class="notice" role="status">Recipe deleted.</p>
<?php } ?>
<div class="page-heading">
   <h1>Recipes</h1>
   <?php if($can_edit) { ?>
      <div class="actions">
         <?php if (pdf_root() && recipe_import_endpoint()) { ?><a class="button" href="pdf-import.php">Import PDF</a><?php } ?>
         <?php if (recipe_import_endpoint()) { ?><a class="button" href="editrecipe.php?import=1#import">Import recipe</a><?php } ?>
         <a class="button primary" href="editrecipe.php">New recipe</a>
      </div>
   <?php } ?>
</div>
<form class="panel browse-filter" method="get" action="index.php" aria-label="Filter recipes">
   <input type="hidden" name="search" value="Search">
   <button type="submit" hidden>Search</button>
   <div class="actions review-filter" role="group" aria-label="Recipe completeness">
      <button name="needs_review" value="0" aria-pressed="<?= $needsReview ? 'false' : 'true' ?>">All recipes</button>
      <button name="needs_review" value="1" aria-pressed="<?= $needsReview ? 'true' : 'false' ?>">Needs review</button>
   </div>
   <div class="grid">
      <label class="field">Recipe name
         <input type="search" name="recipe_search" value="<?= h($recipe) ?>">
      </label>
      <label class="field">Category
         <select name="category_select">
            <option value="0">All categories</option>
            <?php print_category_options($category); ?>
         </select>
      </label>
      <label class="field">Format
         <select name="format_select"><?php print_format_options($format); ?></select>
      </label>
   </div>
   <details<?= $adv_search ? ' open' : '' ?>>
      <summary>Filter by ingredients<?= $ingredients ? ' (' . count($ingredients) . ' selected)' : '' ?></summary>
      <label class="field">Ingredients
         <select multiple name="ingredients[]" size="5" aria-describedby="ingredient-filter-help"><?php print_ingredient_options($ingredients); ?></select>
      </label>
      <p class="muted" id="ingredient-filter-help">Matches recipes with any selected ingredient. Use Ctrl or Command to select more than one on a computer.</p>
   </details>
   <div class="actions">
      <button class="button" type="submit" name="needs_review" value="<?= $needsReview ? '1' : '0' ?>">Search</button>
      <a class="button" href="index.php?clear=1">Clear filters</a>
   </div>
</form>
<section class="panel" aria-labelledby="recipe-results">
<h2 id="recipe-results"><?= $needsReview ? 'Needs review' : 'Recipe results' ?></h2>
<?php
   $where = 'recipes.name LIKE ?';
   $params = array('%' . $recipe . '%');
   if($category > 0)
   {
      $where .= ' AND recipes.category = ?';
      $params[] = $category;
   }
   if($ingredients)
   {
      $where .= ' AND EXISTS (SELECT 1 FROM recipe_ingredients matches_
                    WHERE matches_.recipe = recipes.id AND matches_.ingredient IN (' . implode(', ', array_fill(0, count($ingredients), '?')) . '))';
      $params = array_merge($params, $ingredients);
   }
   $instructions = $needsReview ? 'MAX(recipes.instructions) AS instructions,
       MAX(recipe_ingredients.ingredient IN (SELECT id FROM ingredients WHERE ' . EMPTY_INGREDIENT_SQL . ')) AS blank_ingredient,' : '';
   $query = "SELECT recipes.id id, $instructions MAX(recipes.import_pending) AS pending, MAX(category) mycategory,
       MAX(categories.name) category_name, MAX(recipes.name) recipe_name,
       MAX(\"time\") recipe_time, MAX(servings) servings, MAX(calories) calories,
       MAX(energy_density) energy_density, MAX(carbs) carbs, MAX(fat) fat,
       MAX(protein) protein, MAX(fiber) fiber, COUNT(ingredient) AS ing_count
    FROM categories
    INNER JOIN recipes ON recipes.category = categories.id
    LEFT JOIN recipe_ingredients ON recipe_ingredients.recipe = recipes.id
    WHERE $where
    GROUP BY recipes.id
    ORDER BY $dbsort $sort_order, recipes.id";
   $result = dbquery($query, $dbh, $params);
   $reviewRows = [];
   if ($needsReview && $result) {
      while ($row = db_fetch_array($result)) {
         $missing = [];
         if (!$row['ing_count'])
            $missing[] = 'ingredients';
         $text = html_entity_decode(strip_tags($row['instructions'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
         $text = preg_replace('/\[\[photo:[a-f0-9]{32}\]\]/i', '', $text);
         if (!preg_match('/[^\s\p{Z}\p{Cf}]/u', $text))
            $missing[] = 'instructions';
         $hasNutrition = false;
         foreach (['calories', 'carbs', 'fat', 'protein', 'fiber', 'energy_density'] as $field)
            $hasNutrition = $hasNutrition || (float) $row[$field] != 0;
         if (!$hasNutrition)
            $missing[] = 'nutrition';
         if ($row['blank_ingredient'])
            $missing[] = 'ingredient nutrition';
         if ($missing || $row['pending'])
            $reviewRows[] = ['id' => $row['id'], 'name' => $row['recipe_name'], 'pending' => $row['pending'], 'missing' => implode(', ', $missing)];
      }
   }
   $row = !$needsReview && $result ? db_fetch_array($result) : false;
   $nutrition = [
      'calories' => ['Calories', 'kcal'], 'carbs' => ['Carbs', 'g'], 'fat' => ['Fat', 'g'],
      'protein' => ['Protein', 'g'], 'fiber' => ['Fiber', 'g']
   ];
   $columns = ['category_name' => 'Category', 'recipe_name' => 'Recipe'];
   if($format === 'Wide') {
      if($can_edit)
         $columns['edit'] = 'Edit';
      $columns += ['recipe_time' => 'Time (min)', 'servings' => 'Servings'];
      foreach($nutrition as $key => [$label, $unit])
         $columns[$key] = "$label ($unit)";
      $columns += ['energy_density' => 'Energy density (kcal/g)', 'COUNT(ingredient)' => 'Ingredients'];
   }
?>
<?php if(!$result) { ?>
   <p class="error">Error searching for recipes.</p>
<?php } elseif ($needsReview) { ?>
   <p class="muted"><?= $reviewRows ? count($reviewRows) . (count($reviewRows) === 1 ? ' recipe' : ' recipes') : 'No incomplete recipes match these filters.' ?></p>
   <ul class="review-list">
      <?php foreach ($reviewRows as $item) { ?>
         <li>
            <div>
               <a href="showrecipe.php?recipeid=<?= h($item['id']) ?>"><?= h($item['name']) ?></a>
               <?php if ($item['pending']) { ?><div>PDF import · Not yet reviewed</div><?php } ?>
               <?php if ($item['missing']) { ?><div class="muted">Missing: <?= h($item['missing']) ?></div><?php } ?>
            </div>
            <?php if ($can_edit) { ?>
               <?php if ($item['pending']) { ?>
                  <a class="button" href="editrecipe.php?recipeid=<?= h($item['id']) ?>">Check import</a>
               <?php } elseif (recipe_import_endpoint()) { ?>
                  <a class="button" href="editrecipe.php?recipeid=<?= h($item['id']) ?>&amp;review=1#import">Review &amp; add photos</a>
               <?php } else { ?>
                  <a class="button" href="editrecipe.php?recipeid=<?= h($item['id']) ?>">Edit recipe</a>
               <?php } ?>
            <?php } ?>
         </li>
      <?php } ?>
   </ul>
<?php } elseif(!$row) { ?>
   <p class="muted">No recipes match these filters.</p>
<?php } else { ?>
   <p class="muted" id="recipe-units">Nutrition is per serving unless noted. A dash means no data.</p>
   <div class="table-wrap" tabindex="0" role="region" aria-label="Recipe results table">
      <table class="browse-recipes <?= $format === 'Wide' ? 'wide' : '' ?>" aria-describedby="recipe-units">
         <thead><tr>
            <?php foreach($columns as $key => $label) { ?>
               <th scope="col"<?= $sort === $key ? ' aria-sort="' . ($sort_order === 'ASC' ? 'ascending' : 'descending') . '"' : '' ?>>
                  <?php if($key === 'edit') { echo h($label); } else { ?>
                     <a href="index.php?sort=<?= h($key) ?>#recipe-results"><?= h($label) ?></a>
                  <?php } ?>
               </th>
            <?php } ?>
         </tr></thead>
         <tbody>
         <?php do {
            $has_nutrition = false;
            foreach(array_keys($nutrition) as $key)
               $has_nutrition = $has_nutrition || (float) $row[$key] != 0;
         ?>
            <tr>
               <td><?= h($row['category_name']) ?></td>
               <td>
                  <a class="browse-link" href="showrecipe.php?recipeid=<?= h($row['id']) ?>"><?= h($row['recipe_name']) ?></a>
                  <?php if ($row['pending']) { ?><div>PDF import · Not yet reviewed</div><?php } ?>
                  <div class="<?= $format === 'Wide' ? 'browse-phone' : '' ?> browse-nutrition muted">
                     <?php if(!$has_nutrition) { ?>
                        Nutrition not available
                     <?php } else { ?>
                        <?php foreach($nutrition as $key => [$label, $unit]) { ?>
                           <span><?= h($label) ?>: <?= $row[$key] === null ? '—' : h($row[$key]) . ' ' . h($unit) ?></span>
                        <?php } ?>
                     <?php } ?>
                  </div>
               </td>
               <?php if($format === 'Wide') {
                  foreach(array_slice(array_keys($columns), 2) as $key) { ?>
                     <td>
                        <?php if($key === 'edit') { ?>
                           <a class="button" href="editrecipe.php?recipeid=<?= h($row['id']) ?>&amp;edit=Edit">Edit</a>
                        <?php } elseif(isset($nutrition[$key]) || $key === 'energy_density') { ?>
                           <?= $has_nutrition ? h($row[$key] ?? '—') : '—' ?>
                        <?php } else { ?>
                           <?= h($row[$sort_columns[$key]]) ?>
                        <?php } ?>
                     </td>
                  <?php }
               } ?>
            </tr>
         <?php } while($row = db_fetch_array($result)); ?>
         </tbody>
      </table>
   </div>
<?php } ?>
</section>
<?php ui_end(); ?>
