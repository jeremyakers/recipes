<?php
require __DIR__ . '/header.php';
require_editor();
require_once __DIR__ . '/ingredient-match.php';
require_once __DIR__ . '/repair-plan.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
function repair_reply(array $result, int $status = 200): void
{
   http_response_code($status);
   echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
   exit;
}

function repair_start(PDO $db, string $job): array
{
   $scope = '';
   $params = [];
   if ($job !== '') {
      $check = $db->prepare('SELECT id FROM pdf_jobs WHERE id=?');
      $check->execute([$job]);
      if (!$check->fetchColumn()) repair_reply(['error'=>'Import not found.'], 404);
      $scope = ' WHERE i.id IN (SELECT ri.ingredient FROM recipe_ingredients ri
         JOIN pdf_items p ON p.recipe=ri.recipe WHERE p.job=?)';
      $params[] = $job;
   }
   $query = $db->prepare('SELECT i.*, COUNT(DISTINCT r.recipe) AS uses_count,
      MAX(u.sname=\'count\') AS by_count,
      MAX(CASE WHEN u.sname=\'count\' THEN r.comment END) AS count_note,
      MAX(CASE WHEN r.comment REGEXP \'page[[:space:]]+[0-9]\' THEN r.comment END) AS reference_note
      FROM ingredients i LEFT JOIN recipe_ingredients r ON r.ingredient=i.id
      LEFT JOIN units u ON r.unit=u.id' . $scope . ' GROUP BY i.id ORDER BY i.id');
   $query->execute($params);
   $all = $query->fetchAll();
   $pending = [];
   foreach ($all as $row) {
      if ($row['recipe'] > 0) continue;
      if ($row['serving_size'] <= 0 || $row['ounces_cup'] <= 0 ||
          ($row['by_count'] && $row['size'] <= 0)) $pending[] = $row;
   }
   return ['scanned'=>count($all), 'pending'=>$pending, 'processed'=>0, 'plans'=>[], 'job'=>$job];
}

function repair_search_names(string $name): array
{
   $simple = trim(preg_replace('/\([^)]*\)|\[[^]]*\]|\d+%|,.*$/', '', $name));
   $variants = [$name, $simple];
   if (preg_match('/\bground\b/i', $name)) $variants[] = "ground $simple";
   if (preg_match('/\b(\w+ mix|chicken breast|monterey jack cheese)\b/i', $name, $m))
      $variants[] = $m[1];
   return array_unique(array_filter($variants));
}

function repair_batch(PDO $db, array $rows): array
{
   $draft = ['name'=>'Ingredient library', 'instructions'=>'', 'usdaOnly'=>true, 'lines'=>[]];
   $options = $plans = $items = [];
   $titles = array_map('strtolower', $db->query('SELECT name FROM recipes')->fetchAll(PDO::FETCH_COLUMN));
   $names = array_column($rows, 'name');
   $queries = array_values(array_unique(array_merge(...array_map('repair_search_names', $names))));
   $catalog = preparation_catalog($queries);
   $byName = array_combine($queries, $catalog['results']);
   foreach ($rows as $i => $row) {
      $name = $row['name'];
      $line = ['name'=>$name, 'amount'=>'1', 'unit'=>$row['by_count'] ? 'count' : 'cups',
         'comment'=>$row['reference_note'] ?: ($row['count_note'] ?? '')];
      $draft['lines'][] = $line;
      $items[$i] = ['id'=>$row['id'], 'name'=>$name, 'recipes'=>(int)$row['uses_count'],
         'source'=>'', 'fdcId'=>null, 'changes'=>[], 'reason'=>'No compatible USDA data found.'];
      $options[$i] = [];
      if (ingredient_match_is_reference($line) || in_array(strtolower($name), $titles, true)) {
         $items[$i]['reason'] = 'Recipe reference. Check the referenced recipe instead.';
         continue;
      }
      $choices = [];
      foreach (repair_search_names($name) as $query)
         $choices += array_column($byName[$query], null, 'fdcId');
      $foods = array_intersect_key($catalog['foods'], $choices);
      foreach (repair_plan($row, $foods, $line) as $candidate) {
         $id = $candidate['fdcId'];
         $plans[$i][$id] = $candidate;
         $options[$i][] = $choices[$id] + ['nutritionDifference'=>round($candidate['score'], 3)];
      }
   }
   if (!$plans) return $items;
   $prompt = ingredient_match_prompt($draft, [], $titles, $options);
   $prompt['messages'][0]['content'] .= "\nCandidates are sorted by nutritionDifference (lower is better, accounting for rounding). Select the first equivalent food. Do not change the identity or preparation to match nutrients. Reject unclear package mixes, prepared dishes, and different meat fat percentages.";
   $decisions = ingredient_match_qwen(recipe_import_endpoint(), $prompt);
   $matches = ingredient_match_decisions($draft, [], $options, $decisions, null);
   foreach ($matches as $i => $match) {
      if (!$options[$i]) continue;
      $id = $match['food']['fdcId'] ?? null;
      if ($match['status'] !== 'matched' || !isset($plans[$i][$id])) {
         $items[$i]['reason'] = $match['reason'];
         continue;
      }
      $food = $catalog['foods'][$id];
      // Equivalent records may have identical descriptions. Prefer the best
      // measured/nutritional fit, without substituting a different food.
      foreach ($plans[$i] as $alternative => $plan) {
         if ($plan['score'] >= $plans[$i][$id]['score']) break;
         $other = $catalog['foods'][$alternative];
         if ($food['dataType'] !== 'Branded' && $other['dataType'] !== 'Branded'
             && strcasecmp($other['description'], $food['description']) === 0) {
            $id = $alternative;
            $food = $other;
            $match['reason'] = 'Same food with a closer nutrition or portion match.';
            break;
         }
      }
      $items[$i]['fdcId'] = $id;
      $items[$i]['source'] = $food['description'];
      $items[$i]['changes'] = $plans[$i][$id]['changes'];
      $items[$i]['reason'] = $match['reason'];
      if (isset($plans[$i][$id]['cup_estimate'])) {
         $source = $plans[$i][$id]['cup_estimate'];
         $items[$i]['cup_estimate'] = $source;
         $grams = round($items[$i]['changes']['ounces_cup'] * 28.349523125, 2);
         $items[$i]['reason'] .= " Estimated $grams g/cup from $source.";
      }
      if (!$rows[$i]['ounces_cup'] && !isset($items[$i]['changes']['ounces_cup']))
         $items[$i]['reason'] .= ' No unambiguous cup weight; left blank.';
      $details = usda_food_details($food);
      if (isset($details['assumed_zero'], $items[$i]['changes'][$details['assumed_zero']]))
         $items[$i]['reason'] .= ' Estimated zero for ' . $details['assumed_zero'] . '.';
   }
   return $items;
}

function repair_apply(PDO $db, array $plans, array $ids): array
{
   $updated = $recipes = [];
   $db->beginTransaction();
   try {
      $lock = $db->prepare('SELECT * FROM ingredients WHERE id=? FOR UPDATE');
      $usage = $db->prepare('SELECT recipe FROM recipe_ingredients WHERE ingredient=?');
      foreach (array_unique($ids) as $id) {
         if (!isset($plans[$id])) continue;
         [$before, $changes] = $plans[$id];
         $lock->execute([$id]);
         $now = $lock->fetch();
         if (!$now || array_intersect_key($before, $now) != $now) continue;
         $assign = [];
         foreach ($changes as $field => $value) {
            if (!in_array($field, ['serving_size','calories','carbs','fat','protein','fiber','ounces_cup','size'], true)
                || (float)$now[$field] !== 0.0 || !is_numeric($value) || $value < 0)
               continue 2;
            $assign[] = "`$field`=?";
         }
         if (!$assign) continue;
         if (isset($changes['ounces_cup'], $plans[$id][2])) {
            $assign[] = 'cup_estimate=?';
            $changes['cup_estimate'] = $plans[$id][2];
         }
         $write = $db->prepare('UPDATE ingredients SET ' . implode(', ', $assign) . ' WHERE id=?');
         $write->execute([...array_values($changes), $id]);
         if (!$write->rowCount()) continue;
         $updated[] = $id;
         $usage->execute([$id]);
         foreach ($usage->fetchAll(PDO::FETCH_COLUMN) as $recipe) $recipes[$recipe] = true;
      }
      $db->commit();
   } catch (Throwable $e) {
      $db->rollBack();
      throw $e;
   }
   return ['updated'=>count($updated), 'recipes'=>count($recipes), 'skipped'=>count($ids)-count($updated)];
}

$input = json_decode(file_get_contents('php://input'), true);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($input['recipe_token'] ?? null)
    || !isset($_SESSION['recipe_token']) || !hash_equals($_SESSION['recipe_token'], $input['recipe_token']))
   repair_reply(['error'=>'Reload the page before trying again.'], 403);
try {
   if (($input['action'] ?? '') === 'start') {
      $run = bin2hex(random_bytes(12));
      if (isset($input['job']) && !is_string($input['job']))
         repair_reply(['error'=>'Invalid import.'], 400);
      $state = repair_start($dbh, $input['job'] ?? '');
      $_SESSION['nutrition_repair'] = [$run => $state];
      repair_reply(['run'=>$run, 'total'=>count($state['pending']), 'scanned'=>$state['scanned']]);
   }
   $run = $input['run'] ?? '';
   if (!is_string($run) || !isset($_SESSION['nutrition_repair'][$run]))
      repair_reply(['error'=>'This preview expired. Start a fresh scan.'], 409);
   $state = &$_SESSION['nutrition_repair'][$run];
   if ($input['action'] === 'next') {
      $batch = array_slice($state['pending'], $state['processed'], 5);
      $items = $batch ? repair_batch($dbh, $batch) : [];
      foreach ($items as $i => $item)
         if ($item['changes']) $state['plans'][$item['id']] = [$batch[$i], $item['changes'], $item['cup_estimate'] ?? null];
      $state['processed'] += count($batch);
      repair_reply(['done'=>$state['processed'] === count($state['pending']), 'processed'=>$state['processed'], 'items'=>$items]);
   }
   if ($input['action'] === 'apply' && is_array($input['ids'] ?? null)) {
      $summary = repair_apply(recipe_connection('recipes_edit'), $state['plans'], $input['ids']);
      unset($_SESSION['nutrition_repair'][$run]);
      repair_reply($summary);
   }
   repair_reply(['error'=>'Unknown request.'], 400);
} catch (Throwable $e) {
   error_log('Nutrition repair: ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
   repair_reply(['error'=>'Could not complete the request. Check the local catalog and model, then try again.'], 503);
}
