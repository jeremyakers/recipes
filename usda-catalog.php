<?php

function usda_catalog_database(): string
{
   return app_config_value('usda_database', ['RECIPES_USDA_DATABASE']);
}

function usda_catalog_script(): string
{
   return app_config_value('usda_query_script', ['RECIPES_USDA_QUERY_SCRIPT'], __DIR__ . '/tools/query_usda.py');
}

function usda_catalog_available(): bool
{
   return is_readable(usda_catalog_database()) && is_readable(usda_catalog_script());
}

function usda_available(): bool
{
   return usda_catalog_available() || usda_api_key() !== '';
}

// Preserve the search engine's relevance order as a tiebreaker. A usable
// conversion outweighs a single omitted nutrient, not a different food.
function usda_rank_options(array $options, array $foods): array
{
   $scores = [];
   foreach ($options as $position => &$option) {
      $raw = $foods[$option['fdcId']] ?? null;
      $details = $raw ? usda_food_details($raw) : null;
      $score = 0;
      if ($details) {
         $option['coverage'] = usda_coverage($raw);
         $count = 0;
         foreach (['calories','carbs','fat','protein','fiber'] as $key)
            if ($details[$key] !== null && ($details['assumed_zero'] ?? '') !== $key) ++$count;
         $score = [0, 1, 2, 4, 7, 8][$count] + ($details['ounces_cup'] > 0 ? 4 : 0);
      }
      $scores[$option['fdcId']] = $score - $position * 0.15;
   }
   unset($option);
   usort($options, static fn($a, $b) => $scores[$b['fdcId']] <=> $scores[$a['fdcId']]);
   return $options;
}

// Read all candidates in one local batch, never one remote API request per option.
function usda_catalog_with_coverage(array $queries, array $ids = []): array
{
   $data = usda_catalog($queries, $ids);
   $wanted = [];
   foreach ($data['results'] as $options)
      foreach ($options as $option)
         $wanted[$option['fdcId']] = $option['fdcId'];
   if (!$wanted) return $data;
   try {
      $data['foods'] += usda_catalog([], $wanted)['foods'];
   } catch (RuntimeException $error) {
      return $data;
   }
   foreach ($data['results'] as &$options)
      $options = usda_rank_options($options, $data['foods']);
   return $data;
}

// Pass the whole recipe to one local reader. Ingredient names never enter a shell command.
function usda_catalog(array $queries, array $ids = []): array
{
   if (!usda_catalog_available())
      throw new RuntimeException('The local USDA catalog is not available.');
   $request = json_encode(['queries' => array_values($queries), 'ids' => array_values($ids)], JSON_THROW_ON_ERROR);
   $reader = proc_open(['python3', '-I', usda_catalog_script(), '--database', usda_catalog_database()],
      [['pipe', 'r'], ['pipe', 'w']], $pipes);
   if (!is_resource($reader))
      throw new RuntimeException('Cannot start the local USDA reader.');
   $written = fwrite($pipes[0], $request);
   fclose($pipes[0]);
   $output = stream_get_contents($pipes[1]);
   fclose($pipes[1]);
   $exit = proc_close($reader);
   $data = json_decode((string) $output, true);
   if ($exit !== 0 || $written !== strlen($request) || !is_array($data['foods'] ?? null)
       || !is_array($data['results'] ?? null))
      throw new RuntimeException('The local USDA catalog could not be read.');
   return $data;
}
