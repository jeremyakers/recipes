<?php
require_once __DIR__ . '/recipe-duplicates.php';

function recipe_link_would_loop(array $graph, array $parents, int $target): bool
{
   $todo = [$target];
   $seen = [];
   while ($todo) {
      $recipe = array_pop($todo);
      if (isset($parents[$recipe])) return true;
      if (isset($seen[$recipe])) continue;
      $seen[$recipe] = true;
      foreach ($graph[$recipe] ?? [] as $child => $_) $todo[] = $child;
   }
   return false;
}

function recipe_assumed_batch_comment(string $comment): ?string
{
   $comment = trim($comment);
   // Match recipe-editor.js: only a blank note or a source page reference is
   // conservative enough to replace an unknown amount with one full batch.
   if (preg_match('~\A(?:\(?\s*(?:page|p\.?)\s*\d+\s*\)?)?\z~i', $comment) !== 1)
      return null;
   return ($comment === '' ? '' : $comment . ' — ') . 'Assumed full batch';
}

// Default only newly imported lines or lines affected by a newly created link.
// Zero with the count unit is the schema's explicit unknown-measure value.
function recipe_assume_full_batches(PDO $db, ?int $ingredient = null, ?int $recipe = null): void
{
   $sql = 'SELECT ri.recipe, ri.ingredient, ri.unit, ri.comment FROM recipe_ingredients ri
      JOIN ingredients i ON i.id = ri.ingredient JOIN units u ON u.id = ri.unit
      WHERE ri.amount = 0 AND u.sname = \'count\' AND i.recipe > 0';
   $params = [];
   if ($ingredient !== null) {
      $sql .= ' AND ri.ingredient = ?';
      $params[] = $ingredient;
   }
   if ($recipe !== null) {
      $sql .= ' AND ri.recipe = ?';
      $params[] = $recipe;
   }
   $lines = $db->prepare($sql);
   $lines->execute($params);
   $update = $db->prepare('UPDATE recipe_ingredients SET amount = 1, comment = ?
      WHERE recipe = ? AND ingredient = ? AND amount = 0 AND unit = ? AND comment = ?');
   while ($line = $lines->fetch(PDO::FETCH_ASSOC)) {
      $comment = recipe_assumed_batch_comment((string) $line['comment']);
      if ($comment !== null)
         $update->execute([$comment, $line['recipe'], $line['ingredient'], $line['unit'], $line['comment']]);
   }
}

// Only consider empty ingredient records used in recipes. A link changes
// the calculation in every parent, so never replace a link or nutrition.
function recipe_links(PDO $db, ?int $saved = null, array $approved = []): array
{
   $writing = $db->inTransaction();
   $recipes = $db->query('SELECT id, name, servings, category FROM recipes ORDER BY id')->fetchAll();
   $edges = $db->query('SELECT r.recipe AS parent, i.id, i.recipe AS child FROM recipe_ingredients r
      JOIN ingredients i ON i.id=r.ingredient')->fetchAll();
   $graph = $uses = [];
   foreach ($edges as $edge) {
      $uses[$edge['id']][$edge['parent']] = true;
      if ($edge['child']) $graph[$edge['parent']][$edge['child']] = true;
   }
   $rows = $db->query('SELECT id, name FROM ingredients WHERE ' . EMPTY_INGREDIENT_SQL . ' ORDER BY id')->fetchAll();
   $result = [];
   foreach ($rows as $row) {
      $id = (int)$row['id'];
      if (empty($uses[$id])) continue;
      $matches = recipe_title_matches($row['name'], $recipes);
      $exact = array_filter($matches, static fn($m) => $m['exact']);
      foreach ($matches as $match) {
         $target = $match['id'];
         if ($saved && !isset($uses[$id][$saved]) && $saved !== $target) continue;
         if (recipe_link_would_loop($graph, $uses[$id], $target)) continue;
         $auto = $match['exact'] && count($exact) === 1;
         if ($saved && !$auto) continue;
         if ($writing) {
            if (!$saved && (int)($approved[$id] ?? 0) !== $target) continue;
            $update = $db->prepare('UPDATE ingredients SET recipe=? WHERE id=? AND name=? AND ' . EMPTY_INGREDIENT_SQL);
            $update->execute([$target, $id, $row['name']]);
            if (!$update->rowCount()) break;
            recipe_assume_full_batches($db, $id);
            foreach ($uses[$id] as $parent => $_) $graph[$parent][$target] = true;
         }
         $result[] = ['ingredient'=>$row, 'target'=>$match, 'auto'=>$auto];
         if ($writing || $auto) break;
      }
   }
   return $result;
}
