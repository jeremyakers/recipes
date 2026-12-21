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
            foreach ($uses[$id] as $parent => $_) $graph[$parent][$target] = true;
         }
         $result[] = ['ingredient'=>$row, 'target'=>$match, 'auto'=>$auto];
         if ($writing || $auto) break;
      }
   }
   return $result;
}
