<?php
$json = ($_GET['format'] ?? '') === 'json';
if ($json) {
   header('Content-Type: application/json; charset=utf-8');
   // The shared bootstrap and editor check can end the request with a plain-text error.
   ob_start(static function ($body) {
      if ($body === '')
         return '';
      $error = http_response_code() === 403
         ? 'Editing is available only on the home network.'
         : 'Recipe lookup is temporarily unavailable.';
      return json_encode(['error' => $error]);
   });
}
require __DIR__ . '/header.php';
require_editor();
if ($json)
   ob_end_clean();

require_once __DIR__ . '/usda.php';
require_once __DIR__ . '/recipe-preparations.php';

$query = $_GET['query'] ?? '';
$fdcId = $_GET['fdc_id'] ?? '';
$response = [];
$status = 200;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
   header('Allow: GET');
   $status = 405;
   $response = ['error' => 'Use GET to look up USDA foods.'];
} elseif (!is_string($query) || !is_string($fdcId)
   || ($fdcId !== '' && !preg_match('/\A0*[1-9][0-9]*\z/', $fdcId))) {
   $status = 400;
   $response = ['error' => 'Enter a search term or a valid FoodData Central ID.'];
} elseif ($fdcId !== '' || trim($query) !== '') {
   $key = usda_api_key();
   if (usda_catalog_available()) {
      try {
         if ($fdcId !== '') {
            $id = (int) $fdcId;
            $entry = usda_catalog([], [$id])['foods'][$id] ?? null;
            if ($entry && is_string($query)) $entry = prepared_food($entry, preparation_split($query)[1]);
            if ($entry && ($food = usda_food_details($entry)))
               $response = ['food' => $food + ['fdcId' => $id], 'source' => 'local'];
            else {
               $status = 404;
               $response = ['error' => 'This food is not in the current USDA release. Search again.'];
            }
         } else {
            $response = ['foods' => preparation_catalog([trim($query)])['results'][0], 'source' => 'local'];
         }
      } catch (RuntimeException $e) {
         $status = 503;
         $response = ['error' => 'The local USDA catalog is unavailable. Try again later or enter nutrition manually.'];
      }
   } elseif (!$key) {
      $status = 503;
      $response = ['error' => 'USDA lookup is not configured. Enter nutrition manually.'];
   } elseif ($fdcId !== '') {
      $data = usda_request('food/' . ltrim($fdcId, '0'), [], $key);
      $food = $data !== null ? usda_food_details($data) : null;
      if ($food !== null)
         $response = ['food' => $food];
   } else {
      $data = usda_request('foods/search', ['query' => trim($query), 'pageSize' => 10], $key);
      $foods = $data !== null ? usda_search_results($data) : null;
      if ($foods !== null)
         $response = ['foods' => $foods];
   }
   if (!$response) {
      $status = 502;
      $response = ['error' => 'Could not retrieve USDA data. Check the food ID or try again later.'];
   }
} elseif ($json) {
   $status = 400;
   $response = ['error' => 'Enter a search term or a FoodData Central ID.'];
}

http_response_code($status);
if ($json) {
   echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE);
   exit;
}

ui_start('USDA FoodData Central Lookup', 'ingredients');
?>
<h1>USDA FoodData Central Lookup</h1>
<form method="get">
   <label class="field">Search foods <input type="search" name="query" value="<?= h(is_string($query) ? $query : '') ?>"></label>
   <button type="submit">Search</button>
</form>
<?php if (isset($response['error'])): ?>
   <p><?= h($response['error']) ?></p>
<?php elseif (isset($response['food'])): ?>
   <h2><?= h($response['food']['description']) ?></h2>
   <?php if (!empty($response['food']['cup_estimate'])): ?>
      <p>Estimated <?= round($response['food']['ounces_cup'] * 28.349523125, 2) ?> g/cup from <?= h($response['food']['cup_estimate']) ?>.</p>
   <?php endif ?>
   <dl>
      <?php foreach (['serving_size' => 'Serving size (g)', 'calories' => 'Calories (kcal)', 'carbs' => 'Carbs (g)',
         'fat' => 'Fat (g)', 'protein' => 'Protein (g)', 'fiber' => 'Fiber (g)', 'ounces_cup' => 'Weight per cup (oz)'] as $field => $label): ?>
         <dt><?= h($label) ?></dt>
         <dd><?= h($response['food'][$field] ?? 'Not available') ?><?= ($response['food']['assumed_zero'] ?? '') === $field ? ' (assumed)' : '' ?></dd>
      <?php endforeach ?>
   </dl>
<?php elseif (isset($response['foods'])): ?>
   <?php if ($response['foods']): ?>
      <ul>
         <?php foreach ($response['foods'] as $item): ?>
            <li><?= h($item['coverage'] ?? 'Details not checked') ?> —
               <a href="?fdc_id=<?= h($item['fdcId']) ?>&amp;query=<?= rawurlencode($query) ?>"><?= h($item['description']) ?></a>
               <?php if (isset($item['brandOwner'])): ?> (<?= h($item['brandOwner']) ?>)<?php endif ?>
            </li>
         <?php endforeach ?>
      </ul>
   <?php else: ?>
      <p>No USDA matches found.</p>
   <?php endif ?>
<?php endif ?>
<?php ui_end(); ?>
