<?php
require __DIR__ . '/../preparation.php';
require_once __DIR__ . '/../recipe-preparations.php';

function expect_preparation($expected, $actual, string $label): void
{
   if ($expected !== $actual)
      throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

foreach ([
   'White mushrooms, WHOLE' => ['White mushrooms', 'whole'],
   'Sliced white mushrooms' => ['white mushrooms', 'sliced'],
   'White mushrooms, slices' => ['White mushrooms', 'sliced'],
   'White mushrooms, pieces' => ['White mushrooms', 'pieces'],
   'Tomatoes, cherry, diced' => ['Tomatoes, cherry', 'diced'],
   'Finely chopped red onion' => ['red onion', 'finely chopped'],
   'Grated Parmesan' => ['Parmesan', 'grated'],
   'Carrots, shredded' => ['Carrots', 'shredded'],
   'Brown sugar, firmly packed' => ['Brown sugar', 'firmly packed'],
   'Cooked brown rice' => ['brown rice', 'cooked'],
   'Green lentils, raw' => ['Green lentils', 'raw'],
   'Chopped whole wheat bread' => ['whole wheat bread', 'chopped'],
] as $name => $expected)
   expect_preparation($expected, preparation_split($name), $name);

foreach (['Whole wheat flour', 'Whole white wheat flour', 'Whole-wheat bread', 'Whole milk yogurt',
   'Whole grain mustard', 'Raw cane sugar', 'Ground beef', 'Vanilla yogurt', 'Yogurt, French vanilla',
   'Peppers, red', 'Onions, chopped or diced', 'Chopped or diced onions', 'Chopped onions, diced',
   'Cooked chopped onions', 'Onions, chopped, diced', 'Mushrooms, pieces or slices', 'Diced'] as $name)
   expect_preparation([$name, ''], preparation_split($name), $name);

$mushrooms = ['description' => 'Mushrooms, white, raw', 'foodPortions' => [
   ['gramWeight' => 70, 'amount' => 1, 'modifier' => 'cup, pieces or slices'],
   ['gramWeight' => 96, 'amount' => 1, 'modifier' => 'cup, whole'],
   ['gramWeight' => 18, 'amount' => 1, 'modifier' => 'whole', 'measureUnit' => ['name' => 'item']],
]];
expect_preparation(96 / 28.349523125, preparation_weight($mushrooms, 'whole'), 'whole mushrooms');
expect_preparation(70 / 28.349523125, preparation_weight($mushrooms, 'sliced'), 'sliced mushrooms');
expect_preparation(70 / 28.349523125, preparation_weight($mushrooms, 'pieces'), 'mushroom pieces');
foreach (['', 'chopped', 'diced', 'cooked', 'raw', 'sliced or whole'] as $prep)
   expect_preparation(null, preparation_weight($mushrooms, $prep), 'no matching portion for ' . $prep);
expect_preparation(null, preparation_weight(['foodPortions' => [
   ['gramWeight' => 70, 'portionDescription' => '1 cup'],
   ['gramWeight' => 80, 'portionDescription' => '1 cup, thinly sliced'],
   ['gramWeight' => 90, 'portionDescription' => '1 cup, sliced, drained'],
   ['gramWeight' => 72, 'portionDescription' => '1 cup, sliced', 'modifier' => 'whole'],
   ['gramWeight' => 0, 'portionDescription' => '1 cup, sliced'],
]], 'sliced'), 'unlabeled, different, ambiguous, and invalid portions');

$rice = ['foodPortions' => [
   ['gramWeight' => 12, 'portionDescription' => '1 tbsp, cooked'],
   ['gramWeight' => 100, 'portionDescription' => '½ cup, cooked'],
   ['gramWeight' => 180, 'amount' => 1, 'measureUnit' => ['abbreviation' => 'cup'], 'modifier' => 'raw'],
]];
expect_preparation(200 / 28.349523125, preparation_weight($rice, 'cooked'), 'prefer direct cup, scale fraction');
expect_preparation(180 / 28.349523125, preparation_weight($rice, 'raw'), 'structured cup unit');
$rice['foodPortions'][] = ['gramWeight' => 210, 'portionDescription' => '1 cup, cooked'];
expect_preparation(null, preparation_weight($rice, 'cooked'), 'conflicting cup weights');
expect_preparation(192 / 28.349523125, preparation_weight(['foodPortions' => [$rice['foodPortions'][0]]], 'cooked'),
   'scale a matching smaller measure if no cup is available');

$catalog = ['White mushrooms', 'Sliced white mushrooms', 'Whole cremini mushrooms', 'Whole white mushroom'];
expect_preparation('Whole white mushroom', preparation_identity('white mushrooms', 'whole', $catalog),
   'reuse equivalent prepared name with existing plural normalization');
expect_preparation('Sliced white mushrooms', preparation_identity('white mushrooms', 'slices', $catalog), 'reuse sliced');
expect_preparation('White mushrooms, pieces', preparation_identity('white mushrooms', 'pieces', $catalog),
   'pieces are not an alias for sliced in the catalog');
expect_preparation('White mushrooms, whole', preparation_identity('white mushrooms', 'whole', array_slice($catalog, 0, 3)),
   'canonical new name, not a different variety or form');
expect_preparation('Greek yogurt, packed', preparation_identity('Greek yogurt', 'packed', ['Greek yogurt, vanilla, packed']),
   'do not reuse another flavor');
expect_preparation('Brown rice, raw', preparation_identity('Brown rice', 'raw', ['Cooked brown rice']),
   'do not reuse cooked for raw');
expect_preparation('White mushrooms, whole', preparation_identity('White mushrooms', 'whole',
   ['Whole white mushroom', 'Whole white mushrooms']), 'do not pick between multiple alternative names');
expect_preparation('Whole wheat flour', preparation_identity('Whole wheat flour', 'unknown', []),
   'unknown preparation leaves identity unchanged');

$draft = ['lines' => [
   ['name'=>'white mushrooms', 'preparation'=>'whole', 'unit'=>'cups', 'comment'=>'small, trimmed'],
   ['name'=>'white mushrooms', 'preparation'=>'sliced', 'unit'=>'cups', 'comment'=>''],
   ['name'=>'whole wheat flour', 'preparation'=>'whole', 'unit'=>'cups', 'comment'=>''],
   ['name'=>'rice', 'preparation'=>'cooked', 'unit'=>'cups', 'comment'=>''],
]];
$prepared = prepared_recipe($draft, ['White mushrooms, sliced']);
expect_preparation(['White mushrooms, whole','White mushrooms, sliced','whole wheat flour','Rice, cooked'],
   array_column($prepared['lines'], 'name'), 'do not reuse a different form when the correct one is absent');
expect_preparation(null, usda_food_details(prepared_food($mushrooms, 'grated'))['ounces_cup'],
   'do not silently substitute the first USDA measure for a different cut');
// Model the local search limit: branded products crowd out the raw vegetable
// unless the query specifies raw. USDA measures chopped, not minced, onions.
function usda_rank_options(array $options, array $foods): array
{
   return $options; // At most one candidate per fixture query.
}
function usda_catalog_with_coverage(array $queries, array $ids): array
{
   $onion = ['fdcId'=>1, 'description'=>'Onions, spring or scallions, raw', 'dataType'=>'SR Legacy',
      'foodPortions'=>[['amount'=>1, 'gramWeight'=>100, 'modifier'=>'cup, chopped']]];
   $brand = ['fdcId'=>2, 'description'=>'Scallion cream cheese', 'dataType'=>'Branded'];
   return ['foods'=>[1=>$onion, 2=>$brand], 'results'=>array_map(static fn($q) => match ($q) {
      'scallions raw' => [$onion],
      'scallions', 'scallion cream cheese' => [$brand],
      default => [],
   }, $queries)];
}
$search = preparation_catalog(['Scallions, minced', 'green onion', 'spring onions, chopped',
   'scallion cream cheese', 'scallions, cooked']);
expect_preparation([[1],[1],[1],[2],[]], array_map(static fn($rows) => array_column($rows, 'fdcId'),
   $search['results']), 'raw scallions without changing branded or cooked searches');
expect_preparation(true, str_contains($search['results'][0][0]['coverage'], 'No minced portion'), 'flag missing portion');
expect_preparation(null, usda_food_details(prepared_food($search['foods'][1], 'minced'))['ounces_cup'],
   'do not copy a chopped weight into minced scallions');
expect_preparation(100 / 28.349523125, prepared_food($search['foods'][1], 'chopped')['prepared_ounces'],
   'keep the measured chopped weight');
echo "Preparation tests passed.\n";
