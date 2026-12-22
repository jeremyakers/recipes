<?php

require_once __DIR__ . '/ingredient-match.php';

// A food may have several cup portions for different preparations. Do not
// use the first one as a repair if the other measured portions disagree.
function repair_cup_weight(array $food, float $ounces, string $name): ?float
{
   $clear = true;
   $specific = [];
   foreach ($food['foodPortions'] ?? [] as $portion) {
      $grams = usda_grams_per_cup(['foodPortions' => [$portion]], null);
      if ($grams === null) continue;
      $label = trim($portion['portionDescription'] ?? '') ?: trim($portion['modifier'] ?? '');
      $variety = preg_replace('/^(?:1\s+)?cups?[ ,]+/i', '', $label);
      if (recipe_extract_name_key($variety) === recipe_extract_name_key($name))
         $specific[] = $grams / 28.349523125;
      // Smaller measures magnify ordinary rounding when scaled to a cup.
      if (abs($grams / 28.349523125 - $ounces) > 0.1 * $ounces)
         $clear = false;
   }
   if (count($specific) === 1) return $specific[0];
   return $clear ? $ounces : null;
}

function repair_plan(array $ingredient, array $foods, array $line): array
{
   if (!is_numeric($ingredient['recipe']) || (float) $ingredient['recipe'] !== 0.0
       || trim($line['name']) === '' || ingredient_match_is_reference($line))
      return [];

   $fields = ['serving_size', 'calories', 'carbs', 'fat', 'protein', 'fiber'];
   $saved = [];
   foreach ($fields as $field) {
      $value = $ingredient[$field];
      if (!is_numeric($value) || !is_finite((float) $value) || $value < 0)
         return [];
      $saved[$field] = (float) $value;
   }
   $blank = !array_filter($saved);
   // Without a serving mass, a nonzero saved nutrient can't be compared.
   if (!$blank && $saved['serving_size'] === 0.0)
      return [];

   $unit = $line['unit'];
   $cup = ($unit === 'count' || $unit === 'tbs' || usda_cup_multiplier($unit) !== null)
      && is_numeric($ingredient['ounces_cup']) && (float) $ingredient['ounces_cup'] === 0.0;
   $units = usda_positive_number($ingredient['units']);
   $count = $unit === 'count' && $units !== null
      && is_numeric($ingredient['size']) && (float) $ingredient['size'] === 0.0;
   if (!$blank && !$cup && !$count)
      return [];

   $candidates = [];
   foreach ($foods as $id => $food) {
      if (!is_int($id) || $id <= 0 || !is_array($food) || ($food['fdcId'] ?? $id) !== $id)
         continue;
      $details = usda_food_details($food);
      [, $form] = preparation_split($line['name']);
      if ($details && $form)
         $details = usda_food_details(prepared_food($food, $form));
      if ($details === null
          || !ingredient_match_preserves_pepper_color($line['name'], $details['description'])
          || usda_positive_number($details['serving_size']) === null)
         continue;

      $changes = $blank ? ['serving_size' => $details['serving_size']] : [];
      $assumed = $details['assumed_zero'] ?? null;
      $score = $assumed === null ? 0.0 : 0.1;
      foreach (array_slice($fields, 1) as $field) {
         $value = $details[$field];
         if ($value === null || !is_finite($value))
            continue 2;
         if ($blank) {
            $changes[$field] = $value;
         } elseif ($field !== $assumed) {
            // Compare at the saved serving mass, not at USDA's serving mass.
            // Allow label rounding for small values and a 15% difference for
            // larger ones; any single incompatible nutrient rejects the food.
            $expected = $value / $details['serving_size'] * $saved['serving_size'];
            $delta = abs($expected - $saved[$field]);
            $tolerance = max($field === 'calories' ? 5.0 : 0.5, 0.15 * $saved[$field]);
            if ($delta > $tolerance)
               continue 2;
            $score += $delta / $tolerance;
         }
      }

      if ($cup && ($ounces = usda_positive_number($details['ounces_cup'])) !== null
          && (!empty($details['cup_estimate']) || preparation_weight($food, $form) !== null ||
              ($ounces = repair_cup_weight($food, $ounces, $line['name'])) !== null))
         $changes['ounces_cup'] = $ounces;
      if ($count && ($ounces = ingredient_match_count_size($food, $line)) !== null) {
         $size = $units * $ounces;
         if (usda_positive_number($size) !== null)
            $changes['size'] = $size;
      }
      if ($blank && $count && !isset($changes['size'])) $score += 2;
      if ($blank && $cup && !isset($changes['ounces_cup'])) $score += 1;
      if ($changes) {
         $candidate = ['fdcId' => $id, 'changes' => $changes, 'score' => $score];
         if (isset($changes['ounces_cup']) && !empty($details['cup_estimate'])) {
            $candidate['cup_estimate'] = $details['cup_estimate'];
            $candidate['score'] += 0.5;
         }
         $candidates[] = $candidate;
      }
   }
   usort($candidates, static fn($a, $b) => $a['score'] <=> $b['score']);
   return $candidates;
}
