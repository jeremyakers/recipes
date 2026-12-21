<?php
require_once __DIR__ . '/usda.php';

// A prepared food can lose water or solids. Use its finished serving, not
// the weight of everything that went into it.
function linked_profile(array $recipe): ?array
{
   if ($recipe['calories'] <= 0 || $recipe['energy_density'] <= 0 || $recipe['servings'] <= 0)
      return null;
   $text = html_entity_decode(strip_tags($recipe['instructions']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
   $volume = null;
   if (preg_match('/\byield\s*:\s*(\d+)\s+servings?\s+of\s+([^,\r\n]+)/iu', $text, $match)
       && (int)$match[1] === (int)$recipe['servings']) {
      $volume = usda_cup_measure($match[2])[0] ?? null;
   }
   $profile = array_intersect_key($recipe, array_flip(['servings','calories','carbs','fat','protein','fiber']));
   $profile['serving_size'] = $recipe['calories'] / $recipe['energy_density'];
   $profile['cups_per_serving'] = $volume;
   return $profile;
}

function linked_portions(array $profile, array $line, float $scale): ?float
{
   $amount = $line['amount'] * $scale;
   if ($line['sname'] === 'count' && $amount > 0)
      return $amount * $profile['servings'];
   if ($profile['cups_per_serving'] && $line['in_cup'] > 0)
      return $amount / $line['in_cup'] / $profile['cups_per_serving'];
   return null;
}

function linked_profiles(PDO $db): array
{
   $profiles = [];
   $query = $db->query('SELECT id, instructions, servings, calories, energy_density, carbs, fat, protein, fiber
      FROM recipes WHERE id IN (SELECT recipe FROM ingredients WHERE recipe > 0)');
   foreach ($query as $row)
      $profiles[$row['id']] = linked_profile($row);
   return $profiles;
}

function estimate_ingredients(PDO $db): array
{
   $profiles = linked_profiles($db);
   $rows = $db->query('SELECT id, name, "size", units, recipe, serving_size, calories, carbs, fat, protein, fiber, ounces_cup, cup_estimate FROM ingredients ORDER BY name, id')->fetchAll();
   foreach ($rows as &$row)
      $row['linked'] = $profiles[$row['recipe']] ?? null;
   return $rows;
}
