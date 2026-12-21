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
   foreach ($data['results'] as &$options) {
      foreach ($options as &$option) {
         $raw = $data['foods'][$option['fdcId']] ?? null;
         if ($raw) $option['coverage'] = usda_coverage($raw);
      }
      unset($option);
   }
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
