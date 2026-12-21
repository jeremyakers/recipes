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
