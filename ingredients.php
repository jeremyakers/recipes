<?php require __DIR__ . '/header.php';
   if(($_GET['clear'] ?? null) === '1')
   {
      unset($_SESSION['ingredient_search']);
      header('Location: ingredients.php');
      exit;
   }

   $sort_columns = array('name' => 'name', 'cost_oz' => 'cost_oz', 'size' => '"size"', 'cost' => 'cost', 'cals_serv' => 'cals_serv');
   $sort = $_SESSION['ingredient_sort'] ?? '';
   $sort = is_string($sort) && isset($sort_columns[$sort]) ? $sort : 'name';
   $sort_order = ($_SESSION['ingredient_sort_order'] ?? '') === 'DESC' ? 'DESC' : 'ASC';
   $requested_sort = $_GET['sort'] ?? null;
   if(is_string($requested_sort) && isset($sort_columns[$requested_sort]))
   {
      $sort_order = $sort === $requested_sort && $sort_order === 'ASC' ? 'DESC' : 'ASC';
      $_SESSION['ingredient_sort'] = $sort = $requested_sort;
      $_SESSION['ingredient_sort_order'] = $sort_order;
   }

   if(in_array($_GET['format_select'] ?? null, array('Wide', 'Mobile'), true))
      $_SESSION['format_select'] = $_GET['format_select'];
   if(is_string($_GET['ingredient_search'] ?? null))
      $_SESSION['ingredient_search'] = $_GET['ingredient_search'];

   $format = $_SESSION['format_select'] ?? null;
   if(!in_array($format, array('Wide', 'Mobile'), true))
      $format = !empty($mobile) ? 'Mobile' : 'Wide';
   $ingredient = is_string($_SESSION['ingredient_search'] ?? null) ? $_SESSION['ingredient_search'] : '';
   $dbsort = $sort_columns[$sort];
   $query = "SELECT id, name, ROUND(cost / \"size\", 3) cost_oz, ROUND(\"size\", 1) \"size\", ROUND(cost, 2) cost,
      ROUND(serving_size, 2) serving_size, ROUND(calories, 1) calories, ROUND(carbs, 2) carbs,
      ROUND(fat, 2) fat, ROUND(protein, 2) protein, ROUND(fiber, 2) fiber, ROUND(calories / serving_size, 2) cals_serv
      FROM ingredients WHERE name LIKE ? ORDER BY $dbsort $sort_order, id";
   $result = dbquery($query, $dbh, array('%' . $ingredient . '%'));
   $row = $result ? db_fetch_array($result) : false;
   $columns = ['name' => 'Ingredient', 'cost_oz' => '$/oz'];
   if($format === 'Wide')
      $columns += ['size' => 'Size (oz)', 'cost' => 'Cost ($)', 'cals_serv' => 'Energy density (kcal/g)'];
   $nutrition = [
      'calories' => ['Calories', 'kcal'], 'carbs' => ['Carbs', 'g'], 'fat' => ['Fat', 'g'],
      'protein' => ['Protein', 'g'], 'fiber' => ['Fiber', 'g']
   ];
   ui_start('Ingredients', 'ingredients', 'browse.css');
?>
<div class="page-heading">
   <h1>Ingredients</h1>
   <?php if($can_edit) { ?>
       <div class="actions">
          <a href="pricereport.php">Update prices</a>
          <a class="button" href="link-recipes.php">Link recipes</a>
          <a class="button" id="ingredient-repair" href="repair.php">Fill missing data</a>
          <a class="button primary" href="editingredient.php">New ingredient</a>
      </div>
   <?php } ?>
</div>
<form class="panel browse-filter" method="get" action="ingredients.php" aria-label="Filter ingredients">
   <div class="grid">
      <label class="field">Ingredient name
         <input type="search" name="ingredient_search" value="<?= h($ingredient) ?>">
      </label>
      <label class="field">Format
         <select name="format_select"><?php print_format_options($format); ?></select>
      </label>
   </div>
   <div class="actions">
      <button class="button" type="submit" name="search" value="Search">Search</button>
      <a class="button" href="ingredients.php?clear=1">Clear filters</a>
   </div>
</form>
<section class="panel" aria-labelledby="ingredient-results">
   <h2 id="ingredient-results">Ingredient results</h2>
   <?php if(!$result) { ?>
      <p class="error">Error searching for ingredients.</p>
   <?php } elseif(!$row) { ?>
      <p class="muted">No ingredients match these filters.</p>
   <?php } else { ?>
      <div class="table-wrap" tabindex="0" role="region" aria-label="Ingredient results table">
         <table>
            <thead><tr>
               <?php foreach($columns as $key => $label) { ?>
                  <th scope="col"<?= $sort === $key ? ' aria-sort="' . ($sort_order === 'ASC' ? 'ascending' : 'descending') . '"' : '' ?>>
                     <a href="ingredients.php?sort=<?= h($key) ?>#ingredient-results"><?= h($label) ?></a>
                  </th>
               <?php } ?>
            </tr></thead>
            <tbody>
            <?php do {
               $has_nutrition = (float) $row['serving_size'] > 0;
            ?>
               <tr>
                  <td>
                     <?php if($can_edit) { ?>
                        <a class="browse-link" href="editingredient.php?ingredientid=<?= h($row['id']) ?>"><?= h($row['name']) ?></a>
                     <?php } else { ?>
                        <strong><?= h($row['name']) ?></strong>
                     <?php } ?>
                     <div class="browse-nutrition muted">
                        <?php if(!$has_nutrition) { ?>
                           Nutrition not available
                        <?php } else { ?>
                           <strong>Per <?= h($row['serving_size']) ?> g serving:</strong>
                           <?php foreach($nutrition as $key => [$label, $unit]) { ?>
                              <span><?= h($label) ?>: <?= $row[$key] === null ? '—' : h($row[$key]) . ' ' . h($unit) ?></span>
                           <?php } ?>
                        <?php } ?>
                     </div>
                  </td>
                  <?php foreach(array_slice(array_keys($columns), 1) as $key) { ?>
                     <td><?= $key === 'cals_serv' && !$has_nutrition ? '—' : h($row[$key] ?? '—') ?></td>
                  <?php } ?>
               </tr>
            <?php } while($row = db_fetch_array($result)); ?>
            </tbody>
         </table>
      </div>
   <?php } ?>
</section>
<?php ui_end(); ?>
