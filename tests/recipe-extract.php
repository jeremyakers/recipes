<?php
require __DIR__ . '/../recipe-extract.php';
// pdf-save loads the web header only when this function is absent. These pure
// normalization tests must not load configuration or connect to a database.
if (!function_exists('recipe_instructions')) {
   function recipe_instructions($html) { return $html; }
}
require_once __DIR__ . '/../pdf-save.php';

function expect_extraction($expected, $actual, string $label): void
{
   if ($expected !== $actual)
      throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

function extraction_reply(array $draft, string $finish = 'stop'): string
{
   return json_encode(['choices' => [['finish_reason' => $finish, 'message' => ['content' => json_encode($draft)]]]]);
}

function expect_extraction_error(callable $call, string $message): void
{
   try {
      $call();
   } catch (RuntimeException $error) {
      expect_extraction($message, $error->getMessage(), 'safe extraction error');
      return;
   }
   throw new RuntimeException('Expected extraction to fail.');
}

$draft = [
   'name' => 'Carrot Soup', 'category' => 'Soups', 'servings' => '', 'time' => '25',
   'instructions' => 'Simmer for 25 minutes.', 'calories' => '', 'carbs' => '', 'fat' => '',
   'protein' => '', 'fiber' => '', 'ed' => '',
   'lines' => [['name' => 'Carrots', 'amount' => '1 1/2', 'unit' => 'cups', 'comment' => 'chopped',
      'handwritten' => '', 'preparation' => 'chopped']],
];
$categories = ['', 'Soups'];
$pepper = ['name' => 'Black pepper', 'amount' => '', 'unit' => '', 'comment' => 'Pinch freshly ground'];
$sample = $draft;
$sample['lines'] = [$pepper];
$line = recipe_extract_result(extraction_reply($sample), $categories)['lines'][0];
expect_extraction('1/16', $line['amount'], 'one pinch');
expect_extraction('tsp', $line['unit'], 'pinch unit');
expect_extraction(true, str_contains($line['comment'], 'estimate') && str_contains($line['comment'], 'freshly ground'), 'estimate and preparation');
expect_extraction($line, recipe_estimate_pinch($line), 'reopening an estimated PDF draft');
foreach (['to taste', 'a generous pinch', 'pinch the edges closed', 'a pinch or two'] as $note) {
   $input = ['comment' => $note] + $pepper;
   expect_extraction($input, recipe_estimate_pinch($input), 'ambiguous or non-measure');
}
$explicit = ['amount' => '1/8', 'unit' => 'tsp'] + $pepper;
expect_extraction($explicit, recipe_estimate_pinch($explicit), 'explicit measure wins');
expect_extraction('1/8', recipe_estimate_pinch(['comment' => '2 pinches'] + $pepper)['amount'], 'two pinches');
expect_extraction($draft, recipe_extract_result(extraction_reply($draft), $categories), 'draft shape and fraction');
$blank = array_map(static fn($value) => is_array($value) ? [] : '', $draft);
expect_extraction($blank, recipe_extract_result(extraction_reply($blank), $categories), 'blank draft');

$rangeInstructions = '1. Puree ¼ cup lemon juice with the rest of the ingredients in a blender or food processor until the texture is slightly chunky. Taste and, if desired, stir in more lemon juice.';
$rangeDraft = $draft;
$rangeDraft['instructions'] = $rangeInstructions;
$rangeDraft['lines'] = [['name' => 'freshly squeezed lemon juice', 'amount' => '1/4 to 1/3',
   'unit' => 'cups', 'comment' => '', 'suggested_amount' => '1/3', 'handwritten' => '', 'preparation' => '']];
$rangeResult = recipe_extract_result(extraction_reply($rangeDraft), $categories);
$rangeLine = ['name' => 'freshly squeezed lemon juice', 'amount' => '1/4', 'unit' => 'cups',
   'comment' => 'Range: 1/4 to 1/3 cup', 'handwritten' => '', 'preparation' => '',
   'range' => ['min' => '1/4', 'max' => '1/3']];
expect_extraction($rangeLine, $rangeResult['lines'][0], 'explicit instruction amount wins inside the source range');
expect_extraction($rangeInstructions, $rangeResult['instructions'], 'range normalization leaves instructions unchanged');
expect_extraction($rangeLine, recipe_extract_range($rangeLine, $rangeInstructions),
   'reopening a normalized PDF draft is idempotent');
$legacyRange = $rangeDraft['lines'][0];
unset($legacyRange['suggested_amount']);
expect_extraction($rangeLine, recipe_extract_range($legacyRange, $rangeInstructions),
   'a legacy PDF range uses a clear instruction amount');
$savedRange = pdf_save_draft($rangeDraft);
expect_extraction($rangeLine['range'], $savedRange['lines'][0]['range'],
   'pdf_save_draft retains structured range endpoints');
expect_extraction($rangeLine['amount'], $savedRange['lines'][0]['amount'], 'pdf_save_draft normalizes amount');
expect_extraction($rangeLine['comment'], $savedRange['lines'][0]['comment'], 'pdf_save_draft retains range note');
expect_extraction($savedRange, pdf_save_draft($savedRange), 'saving a normalized range draft is idempotent');

foreach ([
   [['name'=>'Red or green bell peppers, chopped', 'comment'=>'seeded, chopped'],
      'Red bell peppers, chopped', 'seeded, chopped — Substitute: green bell peppers'],
   [['name'=>'Fresh cilantro or fresh flat-leaf parsley, chopped', 'comment'=>'chopped'],
      'Fresh cilantro, chopped', 'chopped — Substitute: fresh flat-leaf parsley'],
   [['name'=>'Salt and pepper', 'comment'=>''], 'Salt and pepper', ''],
   [['name'=>'Butter or olive oil', 'comment'=>'softened'], 'Butter', 'softened — Substitute: olive oil'],
   [['name'=>'half or whole', 'comment'=>''], 'half or whole', ''],
   [['name'=>'salt or to taste', 'comment'=>''], 'salt or to taste', ''],
   [['name'=>'chopped or sliced onions', 'comment'=>''], 'chopped or sliced onions', ''],
   [['name'=>'Butter', 'comment'=>'Substitute: oil'], 'Butter', 'Substitute: oil'],
] as [$input, $name, $comment]) {
   $alt = recipe_extract_alternative($input);
   expect_extraction([$name, $comment], [$alt['name'], $alt['comment']], 'alternative ' . $input['name']);
   expect_extraction($alt, recipe_extract_alternative($alt), 'alternative is stable ' . $input['name']);
}
$choiceDraft = $draft;
$choiceDraft['lines'] = [['name'=>'fresh cilantro or fresh flat-leaf parsley', 'amount'=>'1/4 to 1/2',
   'suggested_amount'=>'1/2', 'unit'=>'cups', 'comment'=>'finely chopped', 'preparation'=>'finely chopped',
   'handwritten'=>'3/4']];
$choice = pdf_save_draft(recipe_extract_result(extraction_reply($choiceDraft), $categories))['lines'][0];
expect_extraction(['fresh cilantro','1/2','cups','finely chopped','3/4'],
   [$choice['name'],$choice['amount'],$choice['unit'],$choice['preparation'],$choice['handwritten']],
   'one chosen ingredient with its original preparation and margin note');
expect_extraction('finely chopped — Substitute: fresh flat-leaf parsley — Range: 1/4 to 1/2 cup',
   $choice['comment'], 'keep both substitute and range in a saved PDF proposal');

$modelRange = recipe_extract_range(['name' => 'lemon juice', 'amount' => '1/4–1/3', 'unit' => 'cups',
   'comment' => 'divided', 'suggested_amount' => '1/3']);
expect_extraction('1/3', $modelRange['amount'], 'valid model choice is used without a clear instruction amount');
expect_extraction('divided — Range: 1/4 to 1/3 cup', $modelRange['comment'], 'range note preserves existing notes');
expect_extraction(['min'=>'1/4', 'max'=>'1/3'], $modelRange['range'], 'en-dash range endpoints');
$fallbackRange = recipe_extract_range(['name' => 'lemon juice', 'amount' => '¼—⅓', 'unit' => 'cups',
   'comment' => '', 'suggested_amount' => '2']);
expect_extraction('1/4', $fallbackRange['amount'], 'out-of-bounds model choice falls back to the lower endpoint');
expect_extraction(['min'=>'1/4', 'max'=>'1/3'], $fallbackRange['range'], 'unicode fractions and em dash');
$unrelatedRange = recipe_extract_range(['name' => 'lemon juice', 'amount' => '1/4 to 1/3', 'unit' => 'cups',
   'comment' => '', 'suggested_amount' => '1/3'], 'Add 1/4 cup orange juice.');
expect_extraction('1/3', $unrelatedRange['amount'], 'another ingredient does not override the model choice');
$middle = recipe_extract_range(['name'=>'water', 'amount'=>'1½–2½', 'unit'=>'cups',
   'comment'=>'', 'suggested_amount'=>'2'], 'Blend 1½ cups flour with water.');
expect_extraction('2', $middle['amount'], 'choose a model-suggested interior amount, not the amount of flour');
expect_extraction('Range: 1 1/2 to 2 1/2 cups', $middle['comment'], 'mixed fraction range');
$ambiguousInstructions = recipe_extract_range(['name' => 'lemon juice', 'amount' => '1/4 to 1/3', 'unit' => 'cups',
   'comment' => '', 'suggested_amount' => '1/3'], 'Use 1/4 cup lemon juice, or use 1/3 cup lemon juice.');
expect_extraction('1/3', $ambiguousInstructions['amount'], 'different instruction mentions defer to the model choice');
$countRange = recipe_extract_range(['name' => 'eggs', 'amount' => '1-2', 'unit' => 'count',
   'comment' => '', 'suggested_amount' => '2'], 'Add 1 egg.');
expect_extraction('1', $countRange['amount'], 'count range uses the explicit singular ingredient mention');
expect_extraction('Range: 1 to 2', $countRange['comment'], 'count range note omits the internal count unit');
foreach (['1/4 or 1/3', '1-1/2', '2 to 1'] as $amount) {
   $ambiguous = recipe_extract_range(['name' => 'lemon juice', 'amount' => $amount, 'unit' => 'cups',
      'comment' => '', 'suggested_amount' => '1/4']);
   expect_extraction($amount, $ambiguous['amount'], "ambiguous or invalid range $amount stays unchanged");
   expect_extraction(false, isset($ambiguous['range']), "ambiguous or invalid range $amount has no metadata");
}

$marginAnnotation = array_replace($draft, ['lines' => [['name' => 'Flour', 'amount' => '1 1/4', 'unit' => 'cups',
   'comment' => '', 'handwritten' => '3 1/3', 'preparation' => '']]]);
expect_extraction($marginAnnotation, recipe_extract_result(extraction_reply($marginAnnotation), $categories),
   'handwritten margin annotation kept separate from printed amount');
$handwrittenCard = $draft;
$handwrittenCard['lines'] = [['name' => 'Flour', 'amount' => '3 1/3', 'unit' => 'cups', 'comment' => '',
   'handwritten' => '', 'preparation' => '']];
expect_extraction($handwrittenCard, recipe_extract_result(extraction_reply($handwrittenCard), $categories),
   'entirely handwritten recipe keeps its amounts as usual');
$badUnit = $draft;
$badUnit['lines'][0]['unit'] = 'liters';
$missingField = $draft;
unset($missingField['time']);
$missingHandwritten = $draft;
unset($missingHandwritten['lines'][0]['handwritten']);
expect_extraction($draft, recipe_extract_result(extraction_reply($missingHandwritten), $categories),
   'a missing annotation does not discard an otherwise valid recipe');
$platterDraft = $draft;
$platterDraft['lines'] = [['name' => 'white mushrooms', 'amount' => '1', 'unit' => 'cups',
   'comment' => 'small, trimmed', 'handwritten' => '1/2', 'preparation' => 'whole']];
$paddedPreparation = $platterDraft;
$paddedPreparation['lines'][0]['preparation'] = ' whole ';
expect_extraction($platterDraft, recipe_extract_result(extraction_reply($paddedPreparation), $categories),
   'preparation is trimmed without changing name, comment or amounts');
$legacyDraft = $draft;
unset($legacyDraft['lines'][0]['preparation']);
$unknownPreparation = $draft;
$unknownPreparation['lines'][0]['preparation'] = '';
$malformedPreparation = $draft;
$malformedPreparation['lines'][0]['preparation'] = ['chopped'];
foreach ([$legacyDraft, $unknownPreparation, $malformedPreparation] as $replyDraft)
   expect_extraction($unknownPreparation, recipe_extract_result(extraction_reply($replyDraft), $categories),
      'unknown, missing or non-string preparation stays empty without replacing the comment');
$badLines = $draft;
$badLines['lines'] = (object) [];
foreach (['private response body', '{"choices":{}}', extraction_reply($draft, 'length'),
   extraction_reply(array_replace($draft, ['category' => 'Not in catalog'])),
   extraction_reply($missingField),
   extraction_reply($badLines), extraction_reply($badUnit)] as $reply) {
   expect_extraction_error(static fn() => recipe_extract_result($reply, $categories),
      'The recipe extraction service did not return a valid recipe draft.');
}
if (function_exists('curl_init')) {
   expect_extraction_error(static fn() => extract_recipe('file:///nonexistent', 'Carrot Soup', [], [], []),
      'Could not get a response from the recipe extraction service.');
}
expect_extraction_error(static fn() => extract_recipe('http://localhost', '', ['https://example.test/image.png'], [], []),
   'Could not prepare the recipe image for extraction.');
$catalog = ['red bell pepper', 'yellow bell pepper', 'green bell pepper', 'red peppers, canned',
   'tomatoes', 'Cherry Tomato Salsa', 'Lemon Hummus'];
foreach ([
   'Red Bell Peppers' => 'red bell pepper',
   'Yellow Bell Peppers' => 'yellow bell pepper',
   'Green Bell Peppers' => 'green bell pepper',
   'orange bell peppers' => 'orange bell peppers',
   'cherry tomatoes' => 'cherry tomatoes',
   'Fresh Lemon Hummus' => 'Fresh Lemon Hummus',
] as $source => $expected)
   expect_extraction($expected, recipe_extract_catalog_name($source, $catalog), "safe catalog match for $source");
echo "Recipe extraction response tests passed.\n";

// Optional pancakes margin-note integration: php tests/recipe-extract.php ENDPOINT pancakes PAGE0 PAGE1
if ($argc === 1)
   exit;
if ($argc === 5 && $argv[2] === 'pancakes') {
   [, $endpoint, , $page0, $page1] = $argv;
   $pages = [];
   foreach ([$page0, $page1] as $path) {
      $page = file_get_contents($path);
      if ($page === false)
         throw new RuntimeException("Cannot read the pancake page fixture $path.");
      $pages[] = 'data:image/jpeg;base64,' . base64_encode($page);
   }
   $pancakes = extract_recipe($endpoint, '', $pages,
      ['whole-wheat flour', 'low-fat buttermilk', 'egg', 'sugar', 'baking powder', 'baking soda', 'salt',
         'raspberry sauce', 'blueberries'], ['Breakfast']);
   if (!str_contains($pancakes['name'], 'Pancakes'))
      throw new RuntimeException('Pancake image title: got ' . var_export($pancakes['name'], true));
   $byName = static function (string $name) use ($pancakes) {
      foreach ($pancakes['lines'] as $line)
         if (strcasecmp($line['name'], $name) === 0)
            return $line;
      throw new RuntimeException("Pancake image line $name: missing from " .
         var_export(array_column($pancakes['lines'], 'name'), true));
   };
   foreach ([
      'whole-wheat flour' => ['1 1/4', 'cups', '3 1/3'],
      'low-fat buttermilk' => ['1 1/2', 'cups', '4'],
      'baking soda' => ['1/2', 'tsp', '1 1/3'],
   ] as $name => [$amount, $unit, $handwritten]) {
      $line = $byName($name);
      expect_extraction($amount, $line['amount'], "$name printed amount stays canonical");
      expect_extraction($unit, $line['unit'], "$name printed unit");
      expect_extraction($handwritten, $line['handwritten'], "$name handwritten margin quantity");
   }
   foreach ([
      'baking powder' => ['1', 'tsp'], 'salt' => ['1/4', 'tsp'], 'sugar' => ['1', 'tbs'],
      'egg' => ['1', 'count'],
   ] as $name => [$amount, $unit]) {
      $line = $byName($name);
      expect_extraction($amount, $line['amount'], "$name printed amount");
      expect_extraction($unit, $line['unit'], "$name count unit");
   }
   foreach ($pancakes['lines'] as $line)
      if (!is_string($line['handwritten']))
         throw new RuntimeException('Handwritten margin values must stay strings.');
   $described = array_map(static fn($line) => $line['name'] .
      ($line['amount'] !== '' || $line['handwritten'] !== ''
         ? ' ' . $line['amount'] . ' ' . $line['unit'] .
            ($line['handwritten'] !== '' ? ' (handwritten ' . $line['handwritten'] . ')' : '')
         : ''), $pancakes['lines']);
   echo 'Pancake images: printed amounts canonical, margins kept separate: ' . implode('; ', $described) . ".\n";
   exit;
}
if ($argc !== 4)
   throw new RuntimeException('Supply the local endpoint, public recipe 7 URL, and soup PNG path.');
[, $endpoint, $recipeUrl, $imagePath] = $argv;
$image = file_get_contents($imagePath);
if ($image === false)
   throw new RuntimeException('Cannot read the soup image fixture.');
$soup = extract_recipe($endpoint, '', ['data:image/png;base64,' . base64_encode($image)],
   ['Carrots', 'Salt'], ['Soups']);
expect_extraction('Carrot Soup', $soup['name'], 'image title');
expect_extraction('25', $soup['time'], 'image time');
expect_extraction('Simmer for 25 minutes.', $soup['instructions'], 'image instructions');
$soupLines = array_column($soup['lines'], null, 'name');
expect_extraction(2, count($soup['lines']), 'image ingredient count');
foreach (['Carrots' => ['2', 'cups'], 'Salt' => ['1', 'tsp']] as $name => [$amount, $unit]) {
   expect_extraction($amount, $soupLines[$name]['amount'] ?? null, "$name image amount");
   expect_extraction($unit, $soupLines[$name]['unit'] ?? null, "$name image unit");
}
foreach (['servings', 'calories', 'carbs', 'fat', 'protein', 'fiber', 'ed'] as $field)
   expect_extraction('', $soup[$field], "unknown image $field");
echo "Image: Carrot Soup, 2 cups Carrots, 1 tsp Salt, 25 minutes, no invented servings or nutrition.\n";

$page = file_get_contents($recipeUrl);
if ($page === false || !preg_match('~<h1>(.*?)</h1>~s', $page, $name)
   || !preg_match('~aria-labelledby="recipe-instructions".*?<div class="table-wrap">(.*?)</div>~s', $page, $instructions))
   throw new RuntimeException('Cannot read the public recipe title and instructions.');
$text = html_entity_decode(strip_tags($name[1] . "\n\n" . preg_replace('~<br\s*/?>~i', "\n", $instructions[1])),
   ENT_QUOTES | ENT_HTML5, 'UTF-8');
$names = ['Cucumber', 'Squash', 'Bell Pepper', 'Celery', 'Carrots', 'Asparagus', 'House Dressing', 'Hummus', 'Salsa'];
$platter = extract_recipe($endpoint, $text, [], $names, ['Appetizers, Starters, and Snacks']);
expect_extraction('Vegetable Party Platter', $platter['name'], 'public recipe title');
expect_extraction('16', $platter['servings'], 'public recipe yield');
$actualNames = array_column($platter['lines'], 'name');
sort($actualNames);
sort($names);
expect_extraction($names, $actualNames, 'public recipe foods, including dips, excluding blanching water');
foreach ($platter['lines'] as $line) {
   expect_extraction('', $line['amount'], $line['name'] . ' has no amount');
   expect_extraction('', $line['unit'], $line['name'] . ' has no unit');
}
echo 'Public recipe 7: ' . implode(', ', $actualNames) . "; no quantities or units.\n";

$notes = extract_recipe($endpoint, "Oat Porridge\nServes 2\n1 1/2 cups rolled oats\n"
   . "Stir the oats and cook for 10 minutes.\nWhole batch: 450 calories, 8 g fat.\n"
   . 'Per serving: 6 g protein.', [], ['Rolled Oats'], []);
$oatLine = $notes['lines'][0] ?? [];
unset($oatLine['preparation']);
expect_extraction(['name' => 'Rolled Oats', 'amount' => '1 1/2', 'unit' => 'cups', 'comment' => '', 'handwritten' => ''],
   $oatLine, 'fraction and equivalent catalog name');
expect_extraction('6', $notes['protein'], 'per-serving protein');
expect_extraction('', $notes['calories'], 'whole-batch calories not copied or calculated');
expect_extraction('', $notes['fat'], 'whole-batch fat not copied or calculated');
foreach ([['baguette','16','count','slices, toasted','Baguette, sliced'], ['baguette','1','count','','baguette'],
   ['baguette','2','cups','sliced','baguette'], ['light bread','2','count','slices','light bread'],
   ['Baguette, sliced','4','count','slices','Baguette, sliced']] as [$name, $amount, $unit, $comment, $expected])
   expect_extraction($expected, recipe_sliced_loaf(compact('name','amount','unit','comment'))['name'], "slices of $name, $unit");
$bunch = ['name'=>'scallions', 'amount'=>'2', 'unit'=>'count', 'comment'=>'bunches; large; about 10'];
$sample['lines'] = [$bunch + ['handwritten'=>'', 'preparation'=>'']];
$counted = recipe_extract_result(extraction_reply($sample), $categories)['lines'][0];
expect_extraction(['10', '2 bunches, about 10; large'], [$counted['amount'], $counted['comment']], 'bunched items counted');
expect_extraction($counted, recipe_bunch_count($counted), 'reopening a counted bunch');
foreach ([['comment'=>'bunches, about 1 pound'], ['unit'=>'lbs'], ['comment'=>'large; about 10']] as $change)
   expect_extraction($change + $bunch, recipe_bunch_count($change + $bunch), 'bunch count left alone');
$reread = recipe_extract_text_result(extraction_reply(['instructions'=>"Intro.\n1. Chill.\n\nYIELD: 2", 'minutes'=>480]));
expect_extraction(['instructions'=>"Intro.\n\n1. Chill.\n\nYIELD: 2", 'minutes'=>480], $reread, 'page text and time');
expect_extraction_error(fn() => recipe_extract_text_result(extraction_reply(['instructions'=>'', 'minutes'=>5])),
   'The recipe extraction service did not return a valid recipe draft.');
echo "Porridge: source fraction preserved; only explicitly per-serving nutrition copied.\n";
