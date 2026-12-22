<?php
require_once __DIR__ . '/../linked-nutrition.php';

$recipe = ['servings'=>16, 'calories'=>15, 'energy_density'=>0.9, 'carbs'=>2,
   'fat'=>0, 'protein'=>2, 'fiber'=>0, 'instructions'=>'YIELD: 16 servings of 1 tablespoon each, about 1 cup total'];
$profile = linked_profile($recipe);
foreach ([[1, 1, 240], [0.5, 1, 120], [2, 0.25, 120]] as [$amount, $scale, $calories]) {
   $line = ['amount'=>$amount, 'sname'=>'count', 'in_cup'=>0];
   if (linked_portions($profile, $line, $scale) * $profile['calories'] != $calories)
      throw new RuntimeException('A count must include all servings of the linked recipe.');
}
if (linked_portions($profile, ['amount'=>2, 'sname'=>'tbs', 'in_cup'=>16], 1) !== 2.0
   || linked_portions($profile, ['amount'=>0, 'sname'=>'count', 'in_cup'=>0], 1) !== null)
   throw new RuntimeException('Measured volumes and unknown amounts must not become batches.');
if ($profile['cups_per_serving'] !== 1/16 || $profile['calories'] / $profile['cups_per_serving'] !== 240.0)
   throw new RuntimeException('Expected a cup to contain 16 servings and 240 kcal.');
foreach (['YIELD: 12 servings of 1 tablespoon each', 'Add 1 cup milk.', 'YIELD: 16 servings'] as $text) {
   if (linked_profile(['instructions'=>$text] + $recipe)['cups_per_serving'] !== null)
      throw new RuntimeException('Do not guess an unknown or conflicting serving volume.');
}
if (linked_profile(['energy_density'=>0] + $recipe) !== null)
   throw new RuntimeException('Missing density cannot supply mass.');
echo "Linked serving checks passed\n";
