<?php
require __DIR__ . '/../recipe-lines.php';

$unknown = ['name' => 'Carrots', 'amount' => '', 'unit' => '', 'unmeasured' => '1'];
$rows = recipe_line_rows([$unknown, ['name' => 'Salt', 'amount' => '1/2', 'unit' => '4']]);
if ($rows[1]['unit'] !== null || $rows[1]['amount'] !== 0 || $rows[2]['amount'] !== 0.5)
   throw new RuntimeException('Unknown and measured rows must remain distinct.');

foreach ([['amount' => '0'], ['amount' => '1'], ['unit' => '4'], ['unmeasured' => '']] as $change) {
   try {
      recipe_line_rows([$change + $unknown]);
   } catch (InvalidArgumentException $error) {
      continue;
   }
   throw new RuntimeException('A partial measurement or ordinary blank amount was accepted.');
}
echo "Ingredient amount checks passed\n";
$fill = ['complete_existing' => '42', 'nutrition' => ['serving_size' => '10', 'calories' => '0']];
$lines = recipe_line_rows([$unknown + $fill, ['name' => 'Salt', 'amount' => '1', 'unit' => '4'] + $fill, $unknown]);
if ($lines[1]['complete_existing'] !== '42' || $lines[2]['complete_existing'] !== '42'
    || $lines[3]['complete_existing'] !== null)
   throw new RuntimeException('Only opted-in rows may update a library entry.');

$nutrition = recipe_line_nutrition(['serving_size' => '10', 'calories' => '12',
   'ounces_cup'=>'4', 'cup_estimate' => ' finely chopped '], 1);
if ($nutrition[2] !== '12' || $nutrition[8] !== 'finely chopped')
   throw new RuntimeException('A valid cup estimate must survive with the numeric nutrition.');
foreach (['chopped 2', 'Chopped', 'finely-chopped', str_repeat('a', 33), 7, [], null] as $invalid) {
   $nutrition = recipe_line_nutrition(['calories' => '12', 'ounces_cup'=>'4', 'cup_estimate' => $invalid], 1);
   if ($nutrition[2] !== '12' || $nutrition[8] !== '')
      throw new RuntimeException('Invalid cup estimate metadata must be ignored without losing nutrition.');
}
$blank = recipe_line_rows([['name' => '', 'amount' => '', 'unit' => '', 'comment' => '',
   'nutrition' => ['cup_estimate' => '2 cups']]]);
if ($blank !== [])
   throw new RuntimeException('Invalid cup estimate metadata must not turn a blank editor row into an ingredient.');
