<?php
require __DIR__ . '/../recipe-duplicates.php';

$saved = [];
foreach (['Vegetable Party Platter', 'Vegetable Party Platters', "Mel's Fresh Lemon Hummus",
          'Chicken Soup', 'Chicken Salad', 'Tex-Mex Salsa', 'Mac & Cheese', 'Pie'] as $id => $title) {
   $saved[] = ['id' => $id + 1, 'name' => $title, 'category' => 'Test', 'servings' => 4];
}
function check_titles(string $name, array $expected, bool $exact = false): void
{
   global $saved;
   $matches = recipe_title_matches($name, $saved);
   if (array_column($matches, 'id') !== $expected || ($matches[0]['exact'] ?? false) !== $exact)
      throw new RuntimeException("Unexpected suggestions for $name: " . json_encode($matches));
}

check_titles('  VEGETABLE   PARTY PLATTER ', [1, 2], true);
check_titles('Vegetable Party Plater', [1, 2]);
check_titles('Party Vegetable Platter', [1]);
check_titles('Mel’s Fresh Lemon Hummus', [3], true);
check_titles('Tex Mex Salsa', [6], true);
check_titles('Mac and Cheese', [7], true);
check_titles('Pie', [8], true);
check_titles('Pea', []);
check_titles('Chicken Curry', []);
check_titles('Onion and Vegetable Soup', []);
check_titles('', []);
check_titles('…', []);
echo "Recipe title matching checks passed\n";
