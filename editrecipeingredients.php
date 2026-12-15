<?php
require __DIR__ . '/header.php';
require_editor();

// Keep bookmarks and submissions from the previous ingredient screen working.
$id = filter_var($_POST['recipeid'] ?? $_GET['recipeid'] ?? null, FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
   header('Location: index.php', true, 303);
   exit;
}
if (isset($_POST['addingredient'])) {
   $name = $_POST['searchterm'] ?? '';
   $amount = $_POST['amount'] ?? '';
   if (is_string($name) && is_numeric($amount) && $amount > 0) {
      $ingredient = dbquery('SELECT id FROM ingredients WHERE name = ?', $dbh, [$name])->fetchColumn();
      if (!$ingredient)
         exit('Ingredient not found: ' . h($name));
      dbquery('INSERT INTO recipe_ingredients (recipe, ingredient, amount, unit, comment, pos) VALUES (?, ?, ?, ?, ?, ?)',
         $dbh, [$id, $ingredient, $amount, (int) ($_POST['unit'] ?? 0), $_POST['comment'] ?? '', (int) ($_POST['count'] ?? 0)]);
   }
} elseif (isset($_POST['remingredient'])) {
   dbquery('DELETE FROM recipe_ingredients WHERE recipe = ? AND ingredient = ?', $dbh,
      [$id, (int) ($_POST['ingredient'] ?? 0)]);
}
header('Location: editrecipe.php?recipeid=' . $id . '#ingredients', true, 303);
exit;
