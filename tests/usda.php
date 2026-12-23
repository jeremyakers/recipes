<?php
require __DIR__ . '/../usda.php';
require_once __DIR__ . '/../usda-catalog.php';

function expect_usda($expected, $actual, string $label): void
{
   $matches = is_float($expected)
      ? is_numeric($actual) && abs($expected - $actual) < 0.000001
      : $expected === $actual;
   if (!$matches)
      throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

$grain = [
   'dataType' => 'Branded',
   'description' => 'Rolled oats',
   'servingSize' => 40,
   'servingSizeUnit' => 'g',
   'householdServingFullText' => '1/2 cup (40 g)',
   'foodNutrients' => [
      ['nutrient' => ['id' => 1062, 'number' => '268', 'unitName' => 'kJ'], 'amount' => 1550],
      ['nutrient' => ['id' => 1008, 'number' => '208', 'unitName' => 'kcal'], 'amount' => 375],
      ['nutrient' => ['id' => 1005, 'number' => '205', 'unitName' => 'g'], 'amount' => 65],
      ['nutrient' => ['id' => 1004, 'number' => '204', 'unitName' => 'g'], 'amount' => 5],
      ['nutrient' => ['id' => 1003, 'number' => '203', 'unitName' => 'g'], 'amount' => 12.5],
      ['nutrient' => ['id' => 1079, 'number' => '291', 'unitName' => 'g'], 'amount' => 0],
      ['id' => 1005, 'nutrient' => ['id' => 2000, 'number' => '269', 'unitName' => 'g'], 'amount' => 42],
   ],
   'labelNutrients' => ['calories' => ['value' => 150]],
];
$details = usda_food_details($grain);
$ranked = usda_rank_options([['fdcId'=>1], ['fdcId'=>2], ['fdcId'=>3], ['fdcId'=>4]], [
   1 => ['householdServingFullText' => ''] + $grain,
   2 => ['foodNutrients' => array_slice($grain['foodNutrients'], 0, 5)] + $grain,
   3 => $grain,
   4 => ['servingSizeUnit' => 'ml'] + $grain,
]);
expect_usda([3, 2, 1, 4], array_column($ranked, 'fdcId'), 'full and near-complete measured foods first');
expect_usda('80 g/cup · Full nutrition', usda_coverage($grain), 'zero fiber is available');
expect_usda('No cup weight · Full nutrition', usda_coverage(['householdServingFullText' => ''] + $grain), 'serving without volume');
expect_usda('80 g/cup · 4/5 nutrients', usda_coverage(['foodNutrients' => array_slice($grain['foodNutrients'], 0, 5)] + $grain), 'absent fiber');
$partial = usda_food_details(['foodNutrients' => array_slice($grain['foodNutrients'], 0, 5)] + $grain);
expect_usda('fiber', $partial['assumed_zero'], 'distinguish absent fiber from label zero');
expect_usda(0.0, $partial['fiber'], 'use zero in draft');
expect_usda(false, isset($details['assumed_zero']), 'reported zero needs no estimate');
$noEnergy = usda_food_details(['foodNutrients' => array_slice($grain['foodNutrients'], 2)] + $grain);
expect_usda(null, $noEnergy['calories'], 'do not fabricate a zero calorie count');
expect_usda('No cup weight · No usable nutrition', usda_coverage(['servingSizeUnit' => 'ml'] + $grain), 'volume is not mass');
foreach (['description' => 'Rolled oats', 'serving_size' => 40.0, 'calories' => 150.0, 'carbs' => 26.0,
   'fat' => 2.0, 'protein' => 5.0, 'fiber' => 0.0, 'ounces_cup' => 2.821916955966] as $field => $expected) {
   expect_usda($expected, $details[$field], "branded oats $field");
}
$estimated = $grain;
$estimated['prepared_ounces'] = 100 / 28.349523125;
$estimated['cup_estimate'] = 'chopped';
expect_usda('chopped', usda_food_details($estimated)['cup_estimate'], 'details expose only the estimate source cut');
expect_usda('Estimated 100 g/cup from chopped · Full nutrition', usda_coverage($estimated), 'estimated coverage');
expect_usda(false, isset($details['cup_estimate']), 'exact details have no estimate flag');

$egg = [
   'description' => 'Whole egg',
   'foodNutrients' => [
      ['nutrientNumber' => '268', 'unitName' => 'KJ', 'amount' => 627.6],
      ['nutrientNumber' => '203', 'unitName' => 'G', 'value' => 12.62],
      ['nutrientNumber' => '1005', 'unitName' => 'G', 'value' => 18],
      ['nutrient' => ['id' => 1079, 'number' => '291', 'unitName' => 'G']],
   ],
   'foodPortions' => [
      ['amount' => 1, 'modifier' => 'large', 'portionDescription' => '1 large egg', 'gramWeight' => 50],
   ],
];
$details = usda_food_details($egg);
foreach (['serving_size' => 100, 'calories' => 150.0, 'protein' => 12.62,
   'carbs' => null, 'fat' => null, 'fiber' => null, 'ounces_cup' => null] as $field => $expected) {
   expect_usda($expected, $details[$field], "egg without a volume portion: $field");
}

$salad = usda_food_details([
   'description' => 'Chopped greens',
   'dataType' => 'Foundation',
   'foodNutrients' => [
      ['nutrient' => ['id' => 2047, 'unitName' => 'kcal'], 'amount' => 28],
      ['nutrient' => ['id' => 2048, 'unitName' => 'kcal'], 'amount' => 23],
   ],
   'foodPortions' => [
      ['amount' => 1, 'modifier' => 'tablespoon', 'gramWeight' => 8],
      ['portionDescription' => '1 1/2 cups, chopped', 'gramWeight' => 150, 'measureUnit' => ['name' => 'undetermined']],
   ],
]);
expect_usda(23.0, $salad['calories'], 'Foundation food uses Atwater kcal');
expect_usda(3.527396194958, $salad['ounces_cup'], 'real cup measure preferred over spoon measure');

$sauce = usda_food_details([
   'description' => 'Sauce',
   'foodPortions' => [
      ['amount' => 2, 'measureUnit' => ['name' => 'tablespoon'], 'gramWeight' => 30],
   ],
]);
expect_usda(8.465750867899, $sauce['ounces_cup'], 'tablespoons converted to US cup when no cup portion exists');

$drink = [
   'description' => 'Branded drink',
   'dataType' => 'Branded',
   'servingSize' => 125,
   'servingSizeUnit' => 'mL',
   'householdServingFullText' => '1/2 cup',
   'foodNutrients' => [
      ['nutrientId' => 1008, 'nutrientNumber' => '208', 'unitName' => 'KCAL', 'value' => 60],
   ],
];
$details = usda_food_details($drink);
foreach (['serving_size', 'calories', 'ounces_cup'] as $field)
   expect_usda(null, $details[$field], "milliliter basis without measured mass: $field");
$drink['foodPortions'] = [['amount' => 1, 'measureUnit' => ['name' => 'cup'], 'gramWeight' => 200]];
$details = usda_food_details($drink);
expect_usda(105.6688209432, $details['serving_size'], 'milliliter serving converted with measured cup weight');
expect_usda(75.0, $details['calories'], 'milliliter nutrients scaled with the resulting gram serving');

expect_usda([['fdcId' => 123, 'description' => 'Oats', 'brandOwner' => 'Example'],
   ['fdcId' => 456, 'description' => 'Grains']], usda_search_results(['foods' => [
   ['fdcId' => 123, 'description' => 'Oats', 'brandOwner' => 'Example', 'foodNutrients' => []],
   ['fdcId' => 456, 'description' => 'Grains'],
]]), 'search response exposes only display fields');
expect_usda([], usda_search_results(['foods' => []]), 'empty search is successful');
expect_usda(null, usda_search_results(['status' => 'error']), 'upstream failure is not an empty search');
expect_usda(null, usda_food_details(['status' => 'error']), 'upstream error is not a food');

expect_usda(8 * 29.4, usda_grams_per_cup(['foodPortions'=>[['amount'=>1, 'modifier'=>'fl oz', 'gramWeight'=>29.4]]], null), 'fluid ounces are a volume');
expect_usda(null, usda_grams_per_cup(['foodPortions'=>[['amount'=>1, 'modifier'=>'oz', 'gramWeight'=>28.35]]], null), 'plain ounces are not');
echo "USDA fixture tests passed\n";
