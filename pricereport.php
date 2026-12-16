<?php
require __DIR__.'/header.php';
require_editor();

$updated = false;
$entries = $errors = [];
if(isset($_POST['update']))
{
   foreach((array) ($_POST['id'] ?? []) as $id)
   {
      $id = (int) $id;
      $size = $_POST['size'][$id] ?? '';
      $cost = $_POST['cost'][$id] ?? '';
      if(($size !== '' && !is_numeric($size)) || ($cost !== '' && !is_numeric($cost)))
         $errors[$id] = true;
      $entries[$id] = [is_string($size) ? $size : '', is_string($cost) ? $cost : ''];
   }
}

$saveError = false;
if($entries && !$errors)
{
   try {
      $dbh->beginTransaction();
      $statement = $dbh->prepare('UPDATE ingredients SET "size" = ?, cost = ? WHERE id = ?');
      foreach($entries as $id => [$size, $cost])
         $statement->execute([$size === '' ? 0 : $size, $cost === '' ? 0 : $cost, $id]);
      $dbh->commit();
      $updated = true;
   } catch(PDOException $error) {
      if($dbh->inTransaction())
         $dbh->rollBack();
      error_log('Recipes database error: ' . $error->getCode());
      $saveError = true;
   }
}

$result = dbquery('SELECT id, name, "size", cost FROM ingredients WHERE cost = 0 ORDER BY name, id', $dbh);
$row = db_fetch_array($result);
ui_start('Ingredient prices', 'ingredients', 'ingredient.css');
?>
<div class="page-heading">
   <h1>Ingredient prices</h1>
   <a class="button" href="ingredients.php">Back to ingredients</a>
</div>
<?php if($updated) { ?>
   <p class="notice" role="status">Ingredient prices saved.</p>
<?php } elseif($errors) { ?>
   <p class="error" role="alert">Enter numbers for package size and price in the marked rows. No changes were saved.</p>
<?php } elseif($saveError) { ?>
   <p class="error" role="alert">Could not save ingredient prices. Please try again.</p>
<?php } ?>
<?php if($row) { ?>
   <form method="post" class="panel price-report">
      <?= csrf_field() ?>
      <p class="muted" id="price-report-help">Only ingredients without a price are listed. Enter the size and price for the whole package. Leave the price blank if it is still unknown.</p>
      <div class="table-wrap" tabindex="0" role="region" aria-label="Ingredients without a price">
         <table aria-describedby="price-report-help">
            <thead>
               <tr><th scope="col">Ingredient</th><th scope="col">Package size (oz)</th><th scope="col">Package price ($)</th></tr>
            </thead>
            <tbody>
               <?php do {
                  $id = $row['id'];
                  [$size, $cost] = !$updated && isset($entries[$id])
                     ? $entries[$id]
                     : [$row['size'] ?: '', $row['cost'] ?: ''];
               ?>
                  <tr>
                     <th scope="row">
                        <input type="hidden" name="id[]" value="<?= h($id) ?>">
                        <?= h($row['name']) ?>
                        <?php if(isset($errors[$id])) { ?><div class="price-error">Check size and price</div><?php } ?>
                     </th>
                     <td><input type="text" inputmode="decimal" name="size[<?= h($id) ?>]" value="<?= h($size) ?>" aria-label="<?= h($row['name']) ?> package size in ounces"></td>
                     <td><input type="text" inputmode="decimal" name="cost[<?= h($id) ?>]" value="<?= h($cost) ?>" aria-label="<?= h($row['name']) ?> package price in dollars"></td>
                  </tr>
               <?php } while($row = db_fetch_array($result)); ?>
            </tbody>
         </table>
      </div>
      <div class="actions"><button class="button primary" type="submit" name="update" value="1">Save prices</button></div>
   </form>
<?php } else { ?>
   <p class="panel">No ingredients are missing a price.</p>
<?php } ?>
<?php ui_end(); ?>
