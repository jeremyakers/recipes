<?php

require __DIR__ . '/../repair-plan.php';

function expect_repair($expected, $actual, string $label): void
{
   if ($expected !== $actual)
      throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

function repair_food(int $id, array $values, array $portions): array
{
   $nutrients = [];
   foreach ($values as $nutrient => $value)
      $nutrients[] = ['nutrient' => ['id' => $nutrient], 'amount' => $value];
   return ['fdcId' => $id, 'description' => 'Egg, whole, raw', 'dataType' => 'Foundation',
      'foodNutrients' => $nutrients, 'foodPortions' => $portions];
}

$blank = ['name' => 'Eggs', 'recipe' => '0', 'units' => '12', 'size' => '0', 'ounces_cup' => '0',
   'serving_size' => '0', 'calories' => '0', 'carbs' => '0', 'fat' => '0', 'protein' => '0', 'fiber' => '0'];
$profile = [1008 => 140, 1005 => 1, 1004 => 10, 1003 => 12, 1079 => 0];
$portions = [
   ['portionDescription' => '1 cup', 'gramWeight' => 225],
   ['portionDescription' => '1 small egg', 'gramWeight' => 38],
   ['portionDescription' => '2 large eggs', 'gramWeight' => 100],
];
$egg = repair_food(11, $profile, $portions);
$count = ['name' => 'Eggs', 'amount' => '2', 'unit' => 'count', 'comment' => 'large'];
$cup = ['unit' => 'cups', 'amount' => '1/2', 'comment' => ''] + $count;
$weight = ['unit' => 'g', 'amount' => '60'] + $cup;

$nutrition = ['serving_size' => 100, 'calories' => 140.0, 'carbs' => 1, 'fat' => 10, 'protein' => 12, 'fiber' => 0];
$saved = ['serving_size' => '50', 'calories' => '70', 'carbs' => '0.5',
   'fat' => '5', 'protein' => '6', 'fiber' => '0'] + $blank;
$size = 12 * (50 / 28.349523125);
$ounces = 225 / 28.349523125;
expect_repair([['fdcId' => 11, 'changes' => $nutrition + ['ounces_cup' => $ounces, 'size' => $size], 'score' => 0.0]],
   repair_plan($blank, [11 => $egg], $count), 'fill blank nutrition, cup weight, and package size from two eggs per USDA portion');
expect_repair([['fdcId' => 11, 'changes' => $nutrition, 'score' => 0.0]],
   repair_plan(['ounces_cup' => 9] + $blank, [11 => $egg], $cup), 'preserve an existing cup weight');
expect_repair([['fdcId' => 11, 'changes' => $nutrition, 'score' => 0.0]],
   repair_plan($blank, [11 => $egg], $weight), 'do not add an unrelated conversion to a weighed line');

$brandedServing = ['servingSize' => 30, 'servingSizeUnit' => 'g'] + $egg;
$rounded = repair_food(12, [1008 => 146, 1005 => 0, 1004 => 9.8, 1003 => 11.8, 1079 => 0.4], $portions);
$wrongFiber = repair_food(13, [1079 => 3] + $profile, $portions);
$wrongCalories = repair_food(14, [1008 => 180] + $profile, $portions);
$wrongProtein = repair_food(15, [1003 => 5] + $profile, $portions);
$noFiber = repair_food(16, array_diff_key($profile, [1079 => true]), $portions);
$candidates = repair_plan($saved, [12 => $rounded, 13 => $wrongFiber, 14 => $wrongCalories,
   15 => $wrongProtein, 16 => $noFiber, 11 => $brandedServing], $cup);
expect_repair([11, 16, 12], array_column($candidates, 'fdcId'), 'compare reported nutrients at the saved mass and rank within tolerance');
expect_repair(array_fill(0, 3, ['ounces_cup' => $ounces]), array_column($candidates, 'changes'),
   'conversion-only repairs preserve saved nutrition including fiber zero');
expect_repair(true, $candidates[0]['score'] < $candidates[1]['score'], 'closer nutrient values score lower');

$ambiguousCup = repair_food(17, $profile, [
   ['portionDescription' => '1 cup, chopped', 'gramWeight' => 160], $portions[0],
]);
expect_repair([], repair_plan($saved, [17 => $ambiguousCup], $cup), 'conflicting cup weights are not interchangeable');
$withCup = ['ounces_cup' => '8'] + $saved;
expect_repair([], repair_plan($withCup, [11 => $egg], ['comment' => ''] + $count), 'different item sizes need a size hint');
expect_repair([], repair_plan(['size' => '12'] + $withCup, [11 => $egg], $count), 'never replace saved package size');
expect_repair([], repair_plan(['units' => '0'] + $withCup, [11 => $egg], $count), 'cannot determine package size without units');
expect_repair([], repair_plan(['recipe' => '2'] + $blank, [11 => $egg], $cup), 'linked ingredients are not repaired');
expect_repair([], repair_plan($blank, [11 => $egg], ['comment' => 'see p. 21'] + $cup), 'recipe reference is ambiguous');
expect_repair([], repair_plan(['calories' => '70'] + $blank, [11 => $egg], $cup), 'partial nutrition with no serving mass is not repaired');
$incomplete = repair_food(19, array_diff_key($profile, [1079 => true, 1003 => true]), $portions);
expect_repair([], repair_plan($blank, [19 => $incomplete], $cup), 'two missing nutrients cannot fill the group');
$candidates = repair_plan($blank, [16 => $noFiber, 11 => $egg], $cup);
expect_repair([11, 16], array_column($candidates, 'fdcId'), 'rank explicit nutrient coverage above an assumed zero');
expect_repair(0.0, $candidates[1]['changes']['fiber'], 'fill a single missing gram nutrient using the USDA helper');
expect_repair([['fdcId' => 16, 'changes' => ['ounces_cup' => $ounces], 'score' => 0.1]],
   repair_plan(['fiber' => '2'] + $saved, [16 => $noFiber], $cup), 'an assumed nutrient is not evidence against a saved value');

$zeroProfile = array_fill_keys(array_keys($profile), 0);
$water = ['description' => 'Water, plain'] + repair_food(18, $zeroProfile, $portions);
$waterLine = ['name' => 'Water'] + $cup;
expect_repair([['fdcId' => 18, 'changes' => ['ounces_cup' => $ounces], 'score' => 0.0]],
   repair_plan(['serving_size' => '100'] + $blank, [18 => $water], $waterLine), 'zero nutrition with a serving is saved nutrition');

$tomatoes = repair_food(21, $profile, [
   ['modifier'=>'cup cherry tomatoes', 'amount'=>1, 'gramWeight'=>149],
   ['modifier'=>'cup, chopped', 'amount'=>1, 'gramWeight'=>180],
]);
expect_repair(149 / 28.349523125, repair_cup_weight($tomatoes, 180 / 28.349523125, 'cherry tomatoes'), 'named variety wins');
expect_repair(null, repair_cup_weight($tomatoes, 180 / 28.349523125, 'tomatoes'), 'ambiguous generic cup');
$mushroom = repair_food(22, $profile, [
   ['amount'=>1, 'modifier'=>'cup, pieces or slices', 'gramWeight'=>70],
   ['amount'=>1, 'modifier'=>'cup, whole', 'gramWeight'=>96],
]);
$mushroom['description'] = 'Mushrooms, white, raw';
foreach (['whole'=>96, 'sliced'=>70] as $form => $grams) {
   $name = "White mushrooms, $form";
   $plans = repair_plan(['name'=>$name] + $saved, [22=>$mushroom], ['name'=>$name] + $cup);
   expect_repair(['ounces_cup'=>$grams / 28.349523125], $plans[0]['changes'], "repair only the $form conversion");
}
$scallions = ['description'=>'Onions, spring or scallions, raw'] + repair_food(23, $profile, [
   ['amount'=>1, 'modifier'=>'cup, chopped', 'gramWeight'=>100],
]);
$minced = ['name'=>'Scallions, minced'] + $cup;
$plan = repair_plan(['name'=>$minced['name']] + $saved, [23=>$scallions], $minced);
expect_repair(['ounces_cup'=>100 / 28.349523125], $plan[0]['changes'], 'only fill missing conversion');
expect_repair('chopped', $plan[0]['cup_estimate'], 'identify estimated cut in repair');
expect_repair([], repair_plan(['name'=>$minced['name']] + $withCup, [23=>$scallions], $minced),
   'never substitute an estimate for a saved weight');
echo "repair plan tests passed\n";
