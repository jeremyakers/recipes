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
$mincedDraft = ['lines' => [['name'=>'Scallions, minced', 'preparation'=>'', 'unit'=>'cups', 'comment'=>'']]];
expect_preparation('Scallions, minced', prepared_recipe($mincedDraft, ['Scallions, chopped'])['lines'][0]['name'],
   'a related-cut estimate never changes preparation identity');
expect_preparation(null, usda_food_details(prepared_food($mushrooms, 'grated'))['ounces_cup'],
   'do not silently substitute the first USDA measure for a different cut');

$cuts = ['description' => 'Carrots, raw', 'foodPortions' => [
   ['gramWeight' => 90, 'amount' => 1, 'modifier' => 'cup, finely chopped'],
   ['gramWeight' => 100, 'amount' => 1, 'modifier' => 'cup, chopped'],
   ['gramWeight' => 110, 'amount' => 1, 'modifier' => 'cup, diced'],
   ['gramWeight' => 120, 'amount' => 1, 'modifier' => 'cup, sliced'],
   ['gramWeight' => 160, 'amount' => 1, 'modifier' => 'cup, whole'],
]];
$apple = ['foodPortions'=>[['amount'=>1, 'modifier'=>'cup, quartered or chopped', 'gramWeight'=>125]]];
expect_preparation(125 / 28.349523125, preparation_weight($apple, 'chopped'), 'combined apple portion');
expect_preparation('chopped', prepared_food($apple, 'finely chopped')['cup_estimate'], 'apple estimate source');
expect_preparation(null, preparation_weight($apple, 'sliced'), 'apple slices have a different weight');
$minced = prepared_food($cuts, 'minced');
expect_preparation(90 / 28.349523125, $minced['prepared_ounces'], 'minced prefers finely chopped');
expect_preparation('finely chopped', $minced['cup_estimate'], 'estimated raw food records only its source cut');
expect_preparation('finely chopped', usda_food_details($minced)['cup_estimate'], 'estimated details retain source cut');
expect_preparation('Estimated 90 g/cup from finely chopped · 0/5 nutrients', usda_coverage($minced),
   'coverage labels the estimated grams and source');
$exact = prepared_food($cuts, 'finely chopped');
expect_preparation(false, isset($exact['cup_estimate']) || isset(usda_food_details($exact)['cup_estimate']),
   'exact portions are not estimates');
foreach ([
   'minced' => [100, 'chopped', 1],
   'finely chopped' => [100, 'chopped', 1],
   'coarsely chopped' => [100, 'chopped', 0],
   'diced' => [100, 'chopped', 0],
   'thinly sliced' => [120, 'sliced', 0],
] as $form => [$grams, $source, $remove]) {
   $food = $cuts;
   if ($remove) array_shift($food['foodPortions']);
   if ($form === 'diced') $food['foodPortions'] = array_values(array_filter($food['foodPortions'],
      static fn($portion) => !str_contains($portion['modifier'], 'diced')));
   $estimated = prepared_food($food, $form);
   expect_preparation([$grams / 28.349523125, $source], [$estimated['prepared_ounces'], $estimated['cup_estimate']],
      "related fresh cut for $form");
}
$chopped = $cuts;
$chopped['foodPortions'] = array_values(array_filter($chopped['foodPortions'],
   static fn($portion) => $portion['modifier'] !== 'cup, chopped'));
$choppedEstimate = prepared_food($chopped, 'chopped');
expect_preparation([110 / 28.349523125, 'diced'], [$choppedEstimate['prepared_ounces'], $choppedEstimate['cup_estimate']],
   'chopped can use a diced weight');
$whole = ['description' => 'Carrots, raw', 'foodPortions' => [$cuts['foodPortions'][4]]];
expect_preparation(null, usda_food_details(prepared_food($whole, 'minced'))['ounces_cup'],
   'whole is not a cut estimate');
$cooked = $cuts;
$cooked['description'] = 'Carrots, cooked';
expect_preparation(null, usda_food_details(prepared_food($cooked, 'minced'))['ounces_cup'],
   'do not change cooking state for an estimate');
$conflicting = $cuts;
array_shift($conflicting['foodPortions']);
$conflicting['foodPortions'][] = ['gramWeight' => 105, 'amount' => 1, 'modifier' => 'cup, chopped'];
expect_preparation(null, usda_food_details(prepared_food($conflicting, 'minced'))['ounces_cup'],
   'conflicting related-cut weights are not an estimate');
$exactConflict = $cuts;
$exactConflict['foodPortions'][] = ['gramWeight' => 90, 'amount' => 1, 'modifier' => 'cup, minced'];
$exactConflict['foodPortions'][] = ['gramWeight' => 95, 'amount' => 1, 'modifier' => 'cup, minced'];
expect_preparation(null, usda_food_details(prepared_food($exactConflict, 'minced'))['ounces_cup'],
   'conflicting exact weights cannot be bypassed with a related cut');
// Model the local search limit: branded products crowd out the raw vegetable
// unless the query specifies raw. USDA measures chopped, not minced, onions.
function usda_rank_options(array $options, array $foods): array
{
   foreach ($options as &$option)
      $option['coverage'] = usda_coverage($foods[$option['fdcId']]);
   return $options; // Preserve candidate order within exact and estimated groups.
}
function usda_catalog_with_coverage(array $queries, array $ids): array
{
   $onion = ['fdcId'=>1, 'description'=>'Onions, spring or scallions, raw', 'dataType'=>'SR Legacy',
      'foodPortions'=>[['amount'=>1, 'gramWeight'=>100, 'modifier'=>'cup, chopped']]];
   $brand = ['fdcId'=>2, 'description'=>'Scallion cream cheese', 'dataType'=>'Branded'];
   $exact = ['fdcId'=>3, 'description'=>'Carrots, raw', 'dataType'=>'SR Legacy',
      'foodPortions'=>[['amount'=>1, 'gramWeight'=>90, 'modifier'=>'cup, minced']]];
   $related = ['fdcId'=>4, 'description'=>'Carrots, raw', 'dataType'=>'SR Legacy',
      'foodPortions'=>[['amount'=>1, 'gramWeight'=>100, 'modifier'=>'cup, chopped']]];
   return ['foods'=>[1=>$onion, 2=>$brand, 3=>$exact, 4=>$related], 'results'=>array_map(static fn($q) => match ($q) {
      'scallions raw' => [$onion],
      'scallions', 'scallion cream cheese' => [$brand],
      'Carrots' => [$related, $exact],
      default => [],
   }, $queries)];
}
$search = preparation_catalog(['Scallions, minced', 'green onion', 'spring onions, chopped',
   'scallion cream cheese', 'scallions, cooked', 'Carrots, minced']);
expect_preparation([[1],[1],[1],[2],[],[3,4]], array_map(static fn($rows) => array_column($rows, 'fdcId'),
   $search['results']), 'raw scallions and exact portions before related-cut estimates');
expect_preparation('Estimated 100 g/cup from chopped · 0/5 nutrients', $search['results'][0][0]['coverage'],
   'flag minced scallion estimate with its measured weight and source');
$minced = prepared_food($search['foods'][1], 'minced');
expect_preparation(100 / 28.349523125, $minced['prepared_ounces'], 'approximate minced scallions from chopped');
expect_preparation('chopped', $minced['cup_estimate'], 'minced scallions cite chopped, not an exact portion');
$chopped = prepared_food($search['foods'][1], 'chopped');
expect_preparation(100 / 28.349523125, $chopped['prepared_ounces'], 'keep the measured chopped weight');
expect_preparation(false, isset($chopped['cup_estimate']), 'exact chopped scallions are not flagged');
echo "Preparation tests passed.\n";
