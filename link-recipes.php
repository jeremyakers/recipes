<?php
require __DIR__ . '/header.php';
require_editor();
require_once __DIR__ . '/recipe-lines.php';

if (isset($_POST['save'])) {
   $dbh->beginTransaction();
   try {
      $linked = recipe_links($dbh, null, $_POST['link'] ?? []);
      $dbh->commit();
   } catch (PDOException $e) {
      $dbh->rollBack();
      recipe_database_error($e);
   }
   $_SESSION['linked_count'] = count($linked);
   header('Location: link-recipes.php', true, 303);
   exit;
}
$matches = recipe_links($dbh);
$counts = array_count_values(array_map(static fn($item) => $item['ingredient']['id'], $matches));
ui_start('Link recipes', 'ingredients');
?>
<div class="page-heading"><h1>Link recipes</h1><a href="ingredients.php">Back to ingredients</a></div>
<?php if (isset($_SESSION['linked_count'])) { ?>
   <p class="notice" role="status">Recipe links saved: <?= (int) $_SESSION['linked_count'] ?>.</p>
   <?php unset($_SESSION['linked_count']); ?>
<?php } ?>
<section class="panel">
   <p>Exact title matches link automatically when saving recipes. For similar titles, check the recipe before linking. A link affects every recipe using that ingredient.</p>
   <?php if (!$matches) { ?>
      <p>No pending matches for ingredients without nutrition.</p>
   <?php } else { ?>
      <form method="post">
         <?= csrf_field() ?>
         <?php foreach ($matches as $match) {
            $target = $match['target'];
            $ingredient = $match['ingredient'];
         ?>
            <p><label><input type="<?= $counts[$ingredient['id']] > 1 ? 'radio' : 'checkbox' ?>" name="link[<?= (int)$ingredient['id'] ?>]" value="<?= $target['id'] ?>" <?= $match['auto'] ? 'checked' : '' ?>>
               <?= h($ingredient['name']) ?> → <?= h($target['name']) ?></label>
               <br><?= $match['auto'] ? 'Exact title' : 'Possible match' ?> ·
               <a target="_blank" rel="noopener" href="showrecipe.php?recipeid=<?= $target['id'] ?>">View recipe</a></p>
         <?php } ?>
         <button class="primary" name="save" value="1">Link selected recipes</button>
      </form>
   <?php } ?>
</section>
<?php ui_end(); ?>
