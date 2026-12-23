<?php
require __DIR__ . '/../ingredient-match.php';

function expect_match($expected, $actual, string $label): void
{
   if ($expected !== $actual)
      throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

function match_decision(int $row, string $status, ?string $existing = null, ?int $id = null): object
{
   return (object) ['row' => $row, 'status' => $status, 'existing' => $existing, 'fdcId' => $id,
      'reason' => 'Fixture decision.'];
}

$draft = ingredient_match_input(json_decode('{"name":"Vegetable platter","instructions":"Serve with dips.",
   "lines":[{"name":"red bell peppers","amount":"1","unit":"count","comment":""},
            {"name":"celery","comment":"chopped"},{"name":"eggs","comment":"large"},
            {"name":"White Bean Dip","comment":"see p. 89"},{"name":"herbs"},
            {"name":"Lemon Dip"}]}'));
$ingredients = ['Peppers, bell, green, raw', 'Celery, raw, stalk'];
$recipes = ['Lemon Dip', 'White Bean Dip'];
$green = ['fdcId' => 10, 'description' => 'Peppers, bell, green, raw', 'dataType' => 'Foundation'];
$red = ['fdcId' => 11, 'description' => 'Peppers, bell, red, raw', 'dataType' => 'Foundation'];
$celery = ['fdcId' => 20, 'description' => 'Celery, raw', 'dataType' => 'Foundation'];
$egg = ['fdcId' => 30, 'description' => 'Egg, whole, raw', 'dataType' => 'SR Legacy'];
$dip = ['fdcId' => 40, 'description' => 'LEMON DIP', 'dataType' => 'Branded', 'brandOwner' => 'Example'];
$results = [[$green, $red], [$celery], [$egg], [], [], [$dip]];
$eggDetails = $egg + [
   'foodNutrients' => [['nutrient' => ['id' => 1003, 'unitName' => 'G'], 'amount' => 12.5]],
   'foodPortions' => [
      ['amount' => 1, 'portionDescription' => '1 cup', 'gramWeight' => 220],
      ['amount' => 1, 'portionDescription' => '1 small egg', 'gramWeight' => 37],
      ['amount' => 2, 'portionDescription' => '2 large eggs', 'gramWeight' => 100],
   ],
];
$catalogCalls = [];
$catalog = static function ($queries, $ids) use (&$catalogCalls, $results, $eggDetails) {
   $catalogCalls[] = [$queries, $ids];
   return $ids ? ['results' => [], 'foods' => [30 => $eggDetails]] : ['results' => $results, 'foods' => []];
};
$modelCalls = 0;
$model = static function ($body) use (&$modelCalls, $ingredients, $recipes, $red) {
   $modelCalls++;
   $payload = json_decode($body['messages'][1]['content'], true);
   expect_match([$ingredients[1]], $payload['lines'][1]['existingIngredients'], 'equivalent long catalog names offered for this row');
   expect_match($recipes, $payload['lines'][3]['knownRecipes'], 'known recipes offered for reference');
   expect_match($red, $payload['lines'][0]['usda'][1], 'raw USDA candidate offered with data type');
   return [
      match_decision(2, 'matched', null, 30),
      match_decision(5, 'recipe'),
      match_decision(1, 'existing', 'Celery, raw, stalk'),
      match_decision(0, 'matched', null, 10), // Same food, wrong color.
      match_decision(3, 'matched', null, 30), // Explicit recipe reference wins regardless of the model.
      match_decision(4, 'matched', null, 20), // Offered on another row only.
   ];
};
$matches = match_recipe_ingredients($draft, $ingredients, $recipes, $catalog, $model);
expect_match(1, $modelCalls, 'one model call for the entire recipe');
expect_match([[['red bell peppers', 'celery', 'eggs', '', 'herbs', 'Lemon Dip'], []], [[], [30]]],
   $catalogCalls, 'one batch search and one batch for accepted details');
expect_match(['review', 'existing', 'matched', 'recipe', 'review', 'recipe'], array_column($matches, 'status'),
   'ordered rows with explicit reference, wrong color and cross-row ID rejected');
expect_match('Celery, raw, stalk', $matches[1]['existing'], 'equivalent existing ingredient preserves catalog spelling');
expect_match($red, $matches[0]['choices'][1], 'choice includes its USDA collection for review');
expect_match($dip['brandOwner'], $matches[5]['choices'][0]['brandOwner'], 'brand preserved in manual choices');
expect_match(30, $matches[2]['food']['fdcId'], 'catalog food ID');
expect_match(12.5, $matches[2]['food']['protein'], 'nutrition comes from catalog details');
expect_match(null, $matches[2]['food']['fiber'], 'no invented fiber');
expect_match(50 / 28.349523125, $matches[2]['food']['size'], 'explicit large egg portion converted to oz per egg');
expect_match(null, $matches[3]['food'], 'no nutrition for a recipe reference');
expect_match(null, $matches[5]['food'], 'no nutrition for a named dip');
expect_match(null, ingredient_match_count_size($eggDetails, ['name' => 'eggs', 'comment' => '']),
   'different count portion weights require a size, not a guess');
expect_match(null, ingredient_match_count_size(['servingSize' => 40, 'servingSizeUnit' => 'g',
   'foodPortions' => [['amount' => 1, 'portionDescription' => '1 cup', 'gramWeight' => 40]]],
   ['name' => 'eggs', 'comment' => 'large']), 'a gram serving or cup is not a count portion');

$single = ingredient_match_input(json_decode('{"name":"Celery","usdaOnly":true,"lines":[{"name":"Celery"}]}'));
expect_match(['name' => 'Celery', 'amount' => '', 'unit' => '', 'comment' => ''], $single['lines'][0], 'name-only lookup');
expect_match(null, ingredient_match_input(json_decode('{"name":"Celery","lines":{}}')), 'lines must be a list');
$singleCatalog = static fn($queries, $ids) => ['results' => [[$celery]], 'foods' => [20 => $celery]];
$matched = match_recipe_ingredients($single, $ingredients, $recipes, $singleCatalog, static function ($body) {
   $payload = json_decode($body['messages'][1]['content'], true);
   expect_match(true, $payload['usdaOnly'], 'manual USDA mode sent to model');
   expect_match([], $payload['lines'][0]['existingIngredients'], 'manual mode does not offer existing ingredients');
   return [match_decision(0, 'matched', null, 20)];
})[0];
expect_match('matched', $matched['status'], 'manual USDA match');
expect_match(20, $matched['food']['fdcId'], 'manual USDA food identifier');
expect_match('review', match_recipe_ingredients($single, $ingredients, $recipes, $singleCatalog,
   static fn($body) => [match_decision(0, 'existing', 'Celery, raw, stalk')])[0]['status'],
   'manual mode cannot return existing even if the model suggests it');

$single['usdaOnly'] = false;
foreach (['celery, raw, stalk', 'Celery made up by the model'] as $unoffered)
   expect_match(null, match_recipe_ingredients($single, $ingredients, $recipes, $singleCatalog,
      static fn($body) => [match_decision(0, 'existing', $unoffered)])[0]['existing'],
      'existing result requires the exact offered name');
expect_match('review', match_recipe_ingredients($single, $ingredients, $recipes, $singleCatalog,
   static fn($body) => [match_decision(0, 'matched', null, 20), match_decision(0, 'unmatched')])[0]['status'],
   'conflicting decisions for the same row require review');

$unavailable = static function () { throw new RuntimeException('Internal service error.'); };
$degraded = match_recipe_ingredients($single, $ingredients, $recipes, $singleCatalog, $unavailable)[0];
expect_match('review', $degraded['status'], 'model outage leaves the row for review');
expect_match(20, $degraded['choices'][0]['fdcId'], 'model outage keeps raw USDA choices');
expect_match('review', match_recipe_ingredients($single, $ingredients, $recipes, $unavailable,
   static fn($body) => [match_decision(0, 'unmatched')])[0]['status'], 'USDA outage is not a conclusive miss');
$missingDetails = static fn($queries, $ids) => ['results' => $ids ? [] : [[$celery]], 'foods' => []];
$degraded = match_recipe_ingredients($single, $ingredients, $recipes, $missingDetails,
   static fn($body) => [match_decision(0, 'matched', null, 20)])[0];
expect_match('review', $degraded['status'], 'missing details require review');
expect_match(null, $degraded['food'], 'missing details never produce a food object');
expect_match(20, $degraded['choices'][0]['fdcId'], 'missing details keep the USDA choice');

$reply = static fn($finish, $content) => json_encode(['choices' => [[
   'finish_reason' => $finish, 'message' => ['content' => json_encode($content)],
]]]);
expect_match('matched', ingredient_match_model_result($reply('stop',
   ['matches' => [match_decision(0, 'matched', null, 20)]]))[0]->status, 'Qwen response envelope');
foreach (['not JSON', $reply('length', ['matches' => []]), $reply('stop', ['matches' => (object) []])] as $invalid) {
   try {
      ingredient_match_model_result($invalid);
   } catch (RuntimeException $error) {
      continue;
   }
   throw new RuntimeException('An invalid Qwen response should not be used.');
}

$raw = ['fdcId' => 41, 'description' => 'Cauliflower, raw', 'dataType' => 'Foundation'];
$measured = ['fdcId' => 42, 'dataType' => 'SR Legacy'] + $raw;
$other = ['fdcId' => 43, 'description' => 'Cauliflower, cooked', 'dataType' => 'SR Legacy'];
$portion = ['foodPortions' => [['amount' => 1, 'modifier' => 'cup chopped', 'gramWeight' => 107]]];
$catalog = static fn($queries, $ids) => [
   'results' => [[$raw, $other, $measured]],
   'foods' => array_intersect_key([41 => $raw, 42 => $measured + $portion, 43 => $other + $portion], array_flip($ids)),
];
foreach (['cups' => 42, 'tbs' => 42, 'tsp' => 42, 'g' => 41, 'count' => 41] as $unit => $expected) {
   $single['lines'][0] = ['name' => 'cauliflower', 'amount' => '3', 'unit' => $unit, 'comment' => ''];
   $result = match_recipe_ingredients($single, [], [], $catalog, static fn() => [match_decision(0, 'matched', null, 41)])[0];
   expect_match($expected, $result['food']['fdcId'], "same raw food with usable measure for $unit");
   if ($expected === 42)
      expect_match(107.0, round($result['food']['ounces_cup'] * 28.349523125, 3), 'measured cup weight');
}
$stalks = ['foodPortions' => [
   ['portionDescription' => '1 piece', 'gramWeight' => 4],
   ['portionDescription' => '1 stalk', 'gramWeight' => 40],
]];
$line = ['name' => 'celery', 'comment' => 'stalks', 'unit' => 'count', 'amount' => '4'];
expect_match(40 / 28.349523125, ingredient_match_count_size($stalks, $line), 'use stalk, not piece');
$line['comment'] = 'large stalks';
expect_match(null, ingredient_match_count_size($stalks, $line), 'no generic weight for explicitly large stalk');
$sized = ['foodPortions' => [
   ['modifier' => 'stalk, large (11"-12" long)', 'amount' => 1, 'gramWeight' => 64],
   ['modifier' => 'stalk, small (5" long)', 'amount' => 1, 'gramWeight' => 17],
]];
expect_match(64 / 28.349523125, ingredient_match_count_size($sized, $line), 'large stalk');
$line['comment'] = 'stalks';
expect_match(null, ingredient_match_count_size($sized, $line), 'never guess between sizes');
$mushrooms = ['fdcId'=>169251, 'description'=>'Mushrooms, white, raw', 'dataType'=>'SR Legacy',
   'foodPortions'=>[
      ['amount'=>1,'modifier'=>'cup, pieces or slices','gramWeight'=>70],
      ['amount'=>1,'modifier'=>'cup, whole','gramWeight'=>96],
   ]];
$pair = ['name'=>'Mixed platter', 'instructions'=>'Serve chilled.', 'usdaOnly'=>false, 'lines'=>[]];
foreach (['whole','sliced'] as $prep)
   $pair['lines'][] = ['name'=>"White mushrooms, $prep",'amount'=>'1','unit'=>'cups','comment'=>''];
$both = match_recipe_ingredients($pair, [], [], static fn()=>[
   'results'=>[[$mushrooms],[$mushrooms]], 'foods'=>[169251=>$mushrooms]],
   static fn()=>[match_decision(0,'matched',null,169251),match_decision(1,'matched',null,169251)]);
expect_match([96.0,70.0], array_map(static fn($m)=>round($m['food']['ounces_cup']*28.349523125), $both),
   'one USDA ID supplies separate whole and sliced cup weights');
$wrong = ingredient_match_decisions($pair, ['White mushrooms, sliced'], [], [
   match_decision(0, 'existing','White mushrooms, sliced')], null);
expect_match('review', $wrong[0]['status'], 'never substitute sliced for whole');

$scallion = ['fdcId'=>170005, 'description'=>'Onions, spring or scallions (includes tops and bulb), raw',
   'dataType'=>'SR Legacy', 'foodPortions'=>[['amount'=>1, 'modifier'=>'cup, chopped', 'gramWeight'=>100]]];
$mincedLine = ['name'=>'Scallions, minced', 'amount'=>'1', 'unit'=>'cups', 'comment'=>''];
$mincedDraft = ['name'=>'Minced scallions', 'instructions'=>'', 'usdaOnly'=>true, 'lines'=>[$mincedLine]];
$mincedCatalog = static fn()=>['results'=>[[$scallion]], 'foods'=>[170005=>$scallion]];
$estimated = match_recipe_ingredients($mincedDraft, [], [], $mincedCatalog,
   static fn()=>[match_decision(0, 'matched', null, 170005)])[0];
expect_match(100.0, round($estimated['food']['ounces_cup'] * 28.349523125, 3), 'minced scallion estimated weight');
expect_match('chopped', $estimated['food']['cup_estimate'], 'match exposes the estimate source cut');
expect_match(true, str_contains($estimated['reason'], 'Estimated USDA weight: 100 g per cup from chopped.'),
   'match reason distinguishes estimated grams per cup');
$exactScallion = ['fdcId'=>170006, 'dataType'=>'Foundation'] + $scallion;
$exactScallion['foodPortions'] = [['amount'=>1, 'modifier'=>'cup, minced', 'gramWeight'=>90]];
$exactCatalog = static fn()=>['results'=>[[$scallion, $exactScallion]],
   'foods'=>[170005=>$scallion, 170006=>$exactScallion]];
$exact = match_recipe_ingredients($mincedDraft, [], [], $exactCatalog,
   static fn()=>[match_decision(0, 'matched', null, 170005)])[0];
expect_match(170006, $exact['food']['fdcId'], 'exact equivalent candidate replaces an estimated one');
expect_match(90.0, round($exact['food']['ounces_cup'] * 28.349523125, 3), 'exact candidate weight');
expect_match(false, isset($exact['food']['cup_estimate']) || str_contains($exact['reason'], 'Estimated'),
   'exact match has no estimate flag');

// Cook's wording, unusable first choices and counted slices.
$nutrients = static fn($fiber = 1) => array_map(static fn($id, $n) => ['nutrient'=>['id'=>$id,
   'unitName'=>$id === 1008 ? 'KCAL' : 'G'], 'amount'=>$n], [1008, 1003, 1004, 1005, 1079], [100, 1, 1, 1, $fiber]);
$evoo = ['fdcId'=>50, 'description'=>'Oil, olive, extra virgin', 'dataType'=>'Foundation'];
$oil = ['fdcId'=>51, 'description'=>'Oil, olive, salad or cooking', 'dataType'=>'SR Legacy', 'foodNutrients'=>$nutrients(),
   'foodPortions'=>[['amount'=>1, 'modifier'=>'cup', 'gramWeight'=>216]]];
$brandLoaf = ['fdcId'=>52, 'description'=>'BAGUETTE', 'dataType'=>'Branded', 'foodNutrients'=>$nutrients()];
$loaf = ['fdcId'=>53, 'description'=>'Bread, French or Vienna', 'dataType'=>'Survey (FNDDS)', 'foodNutrients'=>$nutrients(),
   'foodPortions'=>[['portionDescription'=>'1 slice, snack-size', 'modifier'=>'62014', 'gramWeight'=>10],
      ['portionDescription'=>'1 baguette (about 22" long)', 'modifier'=>'63986', 'gramWeight'=>324],
      ['portionDescription'=>'1 cup, NFS', 'modifier'=>'10010', 'gramWeight'=>45],
      ['portionDescription'=>'1 NLEA serving', 'gramWeight'=>50],
      ['portionDescription'=>'Quantity not specified', 'modifier'=>'90000', 'gramWeight'=>64]]];
expect_match([0=>['label'=>'slice, snack-size','grams'=>10.0], 1=>['label'=>'baguette (about 22" long)','grams'=>324.0]],
   ingredient_match_portions($loaf), 'only whole items are offered for a count');
$bread = ['name'=>'Bruschetta', 'instructions'=>'', 'usdaOnly'=>false, 'lines'=>[
   ['name'=>'extra-virgin olive oil', 'amount'=>'1', 'unit'=>'tbs', 'comment'=>''],
   ['name'=>'Baguette, sliced', 'amount'=>'16', 'unit'=>'count', 'comment'=>'slices, 1/4-inch thick'],
]];
$pantry = [50=>$evoo, 51=>$oil, 52=>$brandLoaf, 53=>$loaf];
$pantryCatalog = static fn($queries, $ids) => ['foods'=>$pantry, 'results'=>array_map(static fn($q)=>match ($q) {
   'extra-virgin olive oil' => [$evoo], 'olive oil' => [$oil], 'Baguette, sliced' => [$brandLoaf, $loaf],
   'bread french' => [$loaf], default => [] }, $queries)];
$steps = [];
$clerk = static function ($body) use (&$steps) {
   $payload = json_decode($body['messages'][1]['content'], true);
   $steps[] = $payload;
   $portion = static fn($row, $id, $key) => (object) ((array) match_decision($row, 'matched', null, $id) + ['portion'=>$key]);
   return match (count($steps)) {
      1 => [(object) ['row'=>0, 'searches'=>['olive oil']], (object) ['row'=>1, 'searches'=>['bread french']]],
      2 => [match_decision(0, 'matched', null, 50), $portion(1, 53, 0)],
      default => [match_decision(0, 'matched', null, 51)],
   };
};
$filled = match_recipe_ingredients($bread, [], [], $pantryCatalog, $clerk, true);
expect_match(3, count($steps), 'search names, match, then retry only what is unusable');
expect_match([51, 50], array_column($steps[1]['lines'][0]['usda'], 'fdcId'), 'complete food offered before an empty one');
expect_match([['extra-virgin olive oil'], [51]], [array_column($steps[2]['lines'], 'name'),
   array_column($steps[2]['lines'][0]['usda'], 'fdcId')], 'retry offers complete options for the failed row alone');
expect_match(51, $filled[0]['food']['fdcId'], 'an empty first choice is replaced');
expect_match(216.0, round($filled[0]['food']['ounces_cup'] * 28.349523125, 3), 'oil has its cup weight');
expect_match([53, 10.0, 'Estimated weight: 10 g each (USDA slice, snack-size)'], [$filled[1]['food']['fdcId'],
   round($filled[1]['food']['size'] * 28.349523125, 3), $filled[1]['food']['size_note']], 'slice weight is a flagged estimate');
$steps = [];
$unsure = match_recipe_ingredients($bread, [], [], $pantryCatalog, static function ($body) use (&$steps) {
   $steps[] = 1;
   return count($steps) === 1 ? [] : [match_decision(0, 'review'), match_decision(1, 'review')];
}, true);
expect_match([3, 'review', 'review'], [count($steps), $unsure[0]['status'], $unsure[1]['status']], 'an unsure answer is not pushed into a match');
$steps = [];
$refusing = static function ($body) use (&$steps) {
   $steps[] = 1;
   if (count($steps) === 1) throw new RuntimeException('No names.');
   return count($steps) === 2 ? [match_decision(0, 'matched', null, 50),
      (object) ((array) match_decision(1, 'matched', null, 53) + ['portion'=>99])] : [match_decision(0, 'unmatched')];
};
$kept = match_recipe_ingredients($bread, [], [], $pantryCatalog, $refusing, true);
expect_match([50, 53, null], [$kept[0]['food']['fdcId'], $kept[1]['food']['fdcId'], $kept[1]['food']['size']],
   'without better names the original choice stays, with no invented portion');

// A saved bulb is offered for one clove only with its weight; weightless entries are not.
$clove = ['name'=>'Soup', 'instructions'=>'', 'usdaOnly'=>false,
   'lines'=>[['name'=>'garlic clove', 'amount'=>'1', 'unit'=>'count', 'comment'=>'']]];
$row = json_decode(ingredient_match_prompt($clove, ['Garlic, raw', 'Garlic, cloves', 'garlic powder'], [], [],
   ['Garlic, raw'=>56.7, 'Garlic, cloves'=>3.15])['messages'][1]['content'], true)['lines'][0];
expect_match([['Garlic, raw', 'Garlic, cloves'], ['Garlic, raw'=>56.7, 'Garlic, cloves'=>3.15]],
   [$row['existingIngredients'], $row['existingItemGrams']], 'counted rows see saved item weights');
// A missing cut weight never makes generic ginger lose to a rounded branded label.
$gingerRoot = ['fdcId'=>60, 'description'=>'Ginger root, raw', 'dataType'=>'SR Legacy', 'foodNutrients'=>$nutrients()];
$gingerJar = ['fdcId'=>61, 'description'=>'GINGER MINCED', 'dataType'=>'Branded', 'servingSize'=>5, 'servingSizeUnit'=>'g',
   'householdServingFullText'=>'1 tsp', 'foodNutrients'=>$nutrients()];
$gingerLine = ['name'=>'Fresh ginger, minced', 'amount'=>'2', 'unit'=>'tsp', 'comment'=>''];
expect_match([60, 61], array_column(ingredient_match_offers($gingerLine, [[['fdcId'=>61, 'dataType'=>'Branded'],
   ['fdcId'=>60, 'dataType'=>'SR Legacy']]], [60=>$gingerRoot, 61=>$gingerJar]), 'fdcId'), 'generic offered before a tiny branded serving');

// Everything left unfilled comes from one more model call, range-checked.
$lines = [['Fresh ginger, minced','2','tsp',''], ['nonfat, sugarfree, strawberry yogurt','1','cups',''],
   ['crushed ice','3','cups',''], ['Balsamic Dressing','','','(page 152)'], ['Eggs, hard-cooked','2','count','']];
$import = ingredient_match_input((object) ['name'=>'Mix', 'instructions'=>'Drizzle 1 tablespoon dressing over each salad.', 'servings'=>'6',
   'lines'=>array_map(static fn($l) => (object) (array_combine(['name','amount','unit','comment'], $l)
      + ($l[0] === 'Eggs, hard-cooked' ? ['weightOnly'=>true] : [])), $lines)]);
expect_match(['6', true], [$import['servings'], $import['lines'][4]['weightOnly']], 'servings and weight-only rows accepted');
$sweet = ['fdcId'=>62, 'description'=>'Yogurt, strawberry, nonfat', 'dataType'=>'SR Legacy', 'foodNutrients'=>$nutrients(),
   'foodPortions'=>[['amount'=>1, 'modifier'=>'cup', 'gramWeight'=>245]]];
$shelf = static fn($queries, $ids) => ['foods'=>[60=>$gingerRoot, 62=>$sweet],
   'results'=>array_map(static fn($q) => match ($q) {'Fresh ginger, minced'=>[$gingerRoot],
      'nonfat, sugarfree, strawberry yogurt'=>[$sweet], default=>[]}, $queries)];
$estimate = static fn(array $values) => (object) ($values + array_fill_keys(['itemGrams','cupGrams','calories','carbs','fat',
   'protein','fiber','amount','unit','note'], null));
$asked = [];
$cook = static function ($body) use (&$asked, $estimate) {
   $payload = json_decode($body['messages'][1]['content'], true);
   if (isset($payload['lines'][0]['need'])) {
      $asked[] = $payload;
      return [$estimate(['row'=>0, 'cupGrams'=>96]),
         $estimate(['row'=>1, 'cupGrams'=>245, 'calories'=>50, 'carbs'=>8, 'fat'=>0, 'protein'=>4, 'fiber'=>0]),
         $estimate(['row'=>2, 'cupGrams'=>140, 'calories'=>0, 'carbs'=>0, 'fat'=>0, 'protein'=>0, 'fiber'=>0]),
         $estimate(['row'=>3, 'amount'=>6, 'unit'=>'tbs', 'note'=>'1 tablespoon per serving']),
         $estimate(['row'=>4, 'itemGrams'=>50])];
   }
   if (isset($payload['lines'][0]['usda'])) {
      expect_match([0,1,2,3], array_column($payload['lines'], 'row'), 'weight-only rows are not matched');
      return [match_decision(0, 'matched', null, 60), match_decision(1, 'matched', null, 62), match_decision(2, 'unmatched')];
   }
   return [];
};
$out = match_recipe_ingredients($import, [], [], $shelf, $cook, true);
expect_match([1, '6'], [count($asked), $asked[0]['servings']], 'one estimate call with servings');
expect_match([['cupWeight'], ['nutrition','cupWeight'], ['nutrition','cupWeight'], ['amount'], ['itemWeight']],
   array_column($asked[0]['lines'], 'need'), 'only missing values are asked for');
expect_match(['matched','matched','matched','recipe','weight'], array_column($out, 'status'), 'every row is filled');
$grams = static fn($oz) => round($oz * 28.349523125, 2);
expect_match([60, 96.0, 'typical weight'], [$out[0]['food']['fdcId'], $grams($out[0]['food']['ounces_cup']),
   $out[0]['food']['cup_estimate']], 'generic ginger with an estimated cup weight');
expect_match([null, 'Estimate: nonfat, sugarfree, strawberry yogurt', 50.0, 100, true], [$out[1]['food']['fdcId'],
   $out[1]['food']['description'], $out[1]['food']['calories'], $out[1]['food']['serving_size'],
   $out[1]['food']['nutrition_estimate']], 'sweetened yogurt rejected for a sugar-free row');
expect_match([true, 0.0, 140.0], [str_starts_with($out[2]['reason'], 'Estimated'), $out[2]['food']['calories'],
   $grams($out[2]['food']['ounces_cup'])], 'ice is estimated');
expect_match([['amount'=>'6', 'unit'=>'tbs', 'note'=>'1 tablespoon per serving'], null, null],
   [$out[3]['measure'], $out[3]['food'], $out[0]['measure']], 'stated amount on a reference row');
expect_match([50.0, 'Estimated weight: 50 g each'], [$grams($out[4]['food']['size']), $out[4]['food']['size_note']], 'weight only');

// Implausible values and a failed call leave rows as they were.
$iceOnly = ['lines'=>[$import['lines'][2]]] + $import;
foreach ([['calories'=>0, 'carbs'=>50, 'cupGrams'=>140], ['calories'=>950, 'carbs'=>0, 'cupGrams'=>140],
   ['calories'=>0, 'carbs'=>0, 'cupGrams'=>900]] as $bad) {
   $calls = 0;
   $left = match_recipe_ingredients($iceOnly, [], [], $shelf, static function ($body) use (&$calls, $estimate, $bad) {
      $payload = json_decode($body['messages'][1]['content'], true);
      return isset($payload['lines'][0]['need']) ? [$estimate($bad + ['row'=>0, 'fat'=>0, 'protein'=>0, 'fiber'=>0])]
         : (isset($payload['lines'][0]['usda']) ? [match_decision(0, 'unmatched')] : []);
   }, true)[0];
   expect_match(['unmatched', null], [$left['status'], $left['food']], 'implausible estimate ignored');
}
$left = match_recipe_ingredients($iceOnly, [], [], $shelf, static function ($body) {
   $payload = json_decode($body['messages'][1]['content'], true);
   if (isset($payload['lines'][0]['need'])) throw new RuntimeException('Busy.');
   return isset($payload['lines'][0]['usda']) ? [match_decision(0, 'unmatched')] : [];
}, true)[0];
expect_match(['unmatched', null, null], [$left['status'], $left['food'], $left['measure']], 'failed estimate keeps the match result');
echo "Ingredient matching fixture tests passed.\n";
