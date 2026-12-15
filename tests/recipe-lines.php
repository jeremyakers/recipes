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
