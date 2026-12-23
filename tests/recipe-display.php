<?php
define('RECIPES_FUNCTIONS_ONLY', true);
require __DIR__ . '/../header.php';

function expect_display($expected, $actual, string $label): void
{
   if ($expected !== $actual)
      throw new RuntimeException("$label: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
}

foreach (['0.25'=>'1/4', '1.5'=>'1 1/2', '0.33'=>'1/3', '0.33333333333333'=>'1/3', '0.67'=>'2/3', '0.13'=>'1/8',
          '0.0625'=>'1/16', '2.999'=>'3', '2'=>'2', '16'=>'16', '0.2'=>'0.2', '1.43'=>'1.43'] as $amount => $text)
   expect_display($text, recipe_fraction($amount), "fraction $amount");

// [name, amount, unit, comment] => [measure, comment, weight notes]
foreach ([
   'singular cup' => [['lime juice', 0.25, 'cups', ''], ['1/4 cup', '', []]],
   'singular pound' => [['Fish', 0.5, 'lbs', ''], ['1/2 lb', '', []]],
   'one cup' => [['Milk', 1, 'cups', ''], ['1 cup', '', []]],
   'plural' => [['Tomatoes', 1.5, 'lbs', '4 medium; about 1 1/2 pounds'], ['1 1/2 lbs', '4 medium; about 1 1/2 pounds', []]],
   'pinch' => [['Black pepper', 0.0625, 'tsp', 'Pinch freshly ground (estimated at 1/16 tsp per pinch)'], ['pinch', 'freshly ground', []]],
   'two pinches' => [['Salt', 0.125, 'tsp', '2 pinches (estimated at 1/16 tsp per pinch)'], ['1/8 tsp', '2 pinches', []]],
   'measured sixteenth' => [['Salt', 0.0625, 'tsp', ''], ['1/16 tsp', '', []]],
   'repeated preparation' => [['Garlic, minced', 2, 'tsp', 'minced'], ['2 tsp', '', []]],
   'kept preparation' => [['Carrots, shredded', 1, 'cups', 'peeled, shredded'], ['1 cup', 'peeled', []]],
   'preparation in name' => [['minced garlic', 4, 'tsp', 'minced'], ['4 tsp', '', []]],
   'weight estimate' => [['shrimp', 16, '', 'shelled — Estimated weight: 10 g each (USDA small)'], ['16', 'shelled', ['10 g each (USDA small)']]],
   'range' => [['basil leaves', 18, '', 'Range: 18 to 20 — Estimated weight: 0.5 g each'], ['18 to 20', '', ['0.5 g each']]],
   'fraction range' => [['Sugar', 0.25, 'cups', 'divided — Range: 1/4 to 1/3 cup'], ['1/4 to 1/3 cup', 'divided', []]],
   'stale range' => [['Sugar', 2, 'cups', 'Range: 1/4 to 1/3 cup'], ['2 cups', '', []]],
   'batch' => [['Mango Salsa', 1, '', '(page 88) — Assumed full batch'], ['1', '(page 88)', []]],
   'substitute' => [['Red peppers, chopped', 1, 'cups', 'chopped — Substitute: green, chopped'], ['1 cup', 'Substitute: green, chopped', []]],
] as $label => [$input, $expected])
   expect_display($expected, recipe_display_line(...$input), $label);
expect_display('1/2 cup', recipe_display_line('Sugar', 0.5, 'cups', 'Range: 1 to 2 cups', true)[0], 'scaled range');
echo "Recipe display checks passed\n";
