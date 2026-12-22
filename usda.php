<?php

function usda_request(string $path, array $params, string $key): ?array
{
   $url = 'https://api.nal.usda.gov/fdc/v1/' . $path . '?'
      . http_build_query(['api_key' => $key] + $params, '', '&', PHP_QUERY_RFC3986);
   $context = stream_context_create(['http' => [
      'timeout' => 15,
      'follow_location' => 0,
      'header' => "Accept: application/json\r\n",
   ]]);
   // A stream warning can contain the URL with the key. Never print or log it.
   $body = @file_get_contents($url, false, $context);
   $data = $body === false ? null : json_decode($body, true);
   return is_array($data) ? $data : null;
}

function usda_search_results(array $data): ?array
{
   if (!is_array($data['foods'] ?? null))
      return null;

   $results = [];
   foreach ($data['foods'] as $food) {
      $id = filter_var($food['fdcId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
      if (!$id || !is_string($food['description'] ?? null))
         continue;
      $result = ['fdcId' => $id, 'description' => $food['description']];
      if (is_string($food['brandOwner'] ?? null) && $food['brandOwner'] !== '')
         $result['brandOwner'] = $food['brandOwner'];
      $results[] = $result;
   }
   return $results;
}

// Use the same conversions as Copy nutrition. A serving in mL alone is
// not a weight, and an explicit zero is different from a missing nutrient.
function usda_coverage(array $raw): string
{
   $details = usda_food_details($raw);
   if (!$details) return 'Details unavailable';
   $grams = $details['ounces_cup'] * 28.349523125;
   $weight = $grams > 0 ? round($grams, 2) . ' g/cup' : 'No cup weight';
   if ($grams > 0 && !empty($details['cup_estimate']))
      $weight = "Estimated $weight from {$details['cup_estimate']}";
   $available = 0;
   foreach (['calories', 'carbs', 'fat', 'protein', 'fiber'] as $key)
      if ($details[$key] !== null && ($details['assumed_zero'] ?? '') !== $key) ++$available;
   $nutrition = $available === 5 ? 'Full nutrition' : "$available/5 nutrients";
   if (!$details['serving_size']) $nutrition = 'No usable nutrition';
   return "$weight · $nutrition";
}

function usda_extract_nutrients(array $food): array
{
   $values = ['calories' => null, 'carbs' => null, 'fat' => null, 'protein' => null, 'fiber' => null];
   // IDs and traditional USDA nutrient numbers are different namespaces.
   $ids = [1003 => 'protein', 1004 => 'fat', 1005 => 'carbs', 1079 => 'fiber',
      1008 => 'kcal', 1062 => 'kj', 2047 => 'general', 2048 => 'specific'];
   $numbers = ['203' => 'protein', '204' => 'fat', '205' => 'carbs', '291' => 'fiber',
      '208' => 'kcal', '268' => 'kj'];
   $energy = [];

   foreach ($food['foodNutrients'] ?? [] as $entry) {
      $nutrient = $entry['nutrient'] ?? [];
      $id = $nutrient['id'] ?? $entry['nutrientId'] ?? null;
      $number = $nutrient['number'] ?? $entry['nutrientNumber'] ?? $entry['number'] ?? null;
      $field = $id !== null ? ($ids[$id] ?? null) : ($numbers[$number] ?? null);
      $amount = $entry['amount'] ?? $entry['value'] ?? null;
      if ($field === null || !is_numeric($amount) || !is_finite((float) $amount) || $amount < 0)
         continue;

      $unit = strtoupper(trim($nutrient['unitName'] ?? $entry['unitName'] ?? ''));
      if (array_key_exists($field, $values)) {
         $factor = match ($unit) {
            '', 'G' => 1,
            'MG' => 0.001,
            'UG', 'µG', 'μG' => 0.000001,
            default => null,
         };
         if ($factor !== null)
            $values[$field] ??= $amount * $factor;
      } elseif ($unit === 'KJ' || ($unit === '' && $field === 'kj')) {
         $energy['kj'] ??= $amount / 4.184;
      } elseif (($unit === 'KCAL' || $unit === '') && $field !== 'kj') {
         $energy[$field] ??= (float) $amount;
      }
   }

   $values['calories'] = $energy['kcal'] ?? $energy['specific'] ?? $energy['general'] ?? $energy['kj'] ?? null;
   return $values;
}

function usda_positive_number($value): ?float
{
   return is_numeric($value) && is_finite((float) $value) && $value > 0 ? (float) $value : null;
}

function usda_cup_multiplier(string $unit): ?int
{
   return match (strtolower(rtrim(trim($unit), '.'))) {
      'cup', 'cups' => 1,
      'tbsp', 'tablespoon', 'tablespoons' => 16,
      'tsp', 'teaspoon', 'teaspoons' => 48,
      'fl oz', 'fl. oz', 'fluid ounce', 'fluid ounces' => 8,
      default => null,
   };
}

// Household text can express the amount itself (e.g. "1 1/2 cups, chopped").
function usda_cup_measure(string $text, ?float $defaultAmount = null): ?array
{
   $text = strtr(trim($text), ['¼' => ' 1/4', '½' => ' 1/2', '¾' => ' 3/4',
      '⅓' => ' 1/3', '⅔' => ' 2/3', '⅛' => ' 1/8', '⁄' => '/']);
   if (!preg_match('~^\s*(?:(?:(?:(\d+)\s+)?(\d+)/(\d+)|(\d*\.\d+|\d+))\s*)?(fl\.?\ oz|fluid\ ounces?|[a-z]+)\b~i',
      $text, $match, PREG_UNMATCHED_AS_NULL))
      return null;

   [, $whole, $numerator, $denominator, $decimal, $unit] = $match;
   $multiplier = usda_cup_multiplier($unit);
   if ($multiplier === null)
      return null;
   if ($denominator !== null)
      $amount = (int) $denominator > 0 ? (int) $whole + $numerator / $denominator : null;
   else
      $amount = $decimal !== null ? usda_positive_number($decimal) : $defaultAmount;
   return $amount > 0 ? [$amount / $multiplier, $multiplier] : null;
}

function usda_grams_per_cup(array $food, ?float $gramServing): ?float
{
   $smallerMeasure = null;
   foreach ($food['foodPortions'] ?? [] as $portion) {
      $grams = usda_positive_number($portion['gramWeight'] ?? null);
      if ($grams === null)
         continue;

      $amount = usda_positive_number($portion['amount'] ?? null);
      $multiplier = usda_cup_multiplier($portion['measureUnit']['name'] ?? '')
         ?? usda_cup_multiplier($portion['measureUnit']['abbreviation'] ?? '');
      $cups = $amount !== null && $multiplier !== null ? $amount / $multiplier : null;
      if ($cups === null) {
         foreach (['portionDescription', 'modifier'] as $field) {
            $measure = usda_cup_measure($portion[$field] ?? '', $amount);
            if ($measure !== null) {
               [$cups, $multiplier] = $measure;
               break;
            }
         }
      }
      if ($cups !== null) {
         if ($multiplier === 1)
            return $grams / $cups;
         $smallerMeasure ??= $grams / $cups;
      }
   }

   $householdCups = usda_cup_measure($food['householdServingFullText'] ?? '')[0] ?? null;
   return $gramServing !== null && $householdCups !== null
      ? $gramServing / $householdCups : $smallerMeasure;
}

function usda_food_details(array $food): ?array
{
   if (!is_string($food['description'] ?? null) || $food['description'] === '')
      return null;

   $unit = strtolower(trim($food['servingSizeUnit'] ?? ''));
   $amount = usda_positive_number($food['servingSize'] ?? null);
   $gramServing = in_array($unit, ['g', 'grm', 'gram', 'grams'], true) ? $amount : null;
   $gramsPerCup = usda_grams_per_cup($food, $gramServing);
   $nutrients = usda_extract_nutrients($food);

   // Branded nutrients can be per 100 mL instead of per 100 g. Only convert
   // when a measured volume has an accompanying mass.
   if (($food['dataType'] ?? '') === 'Branded' && in_array($unit, ['ml', 'mlt', 'milliliter', 'milliliters'], true)) {
      $gramsPerMl = $gramsPerCup !== null ? $gramsPerCup / 236.5882365 : null;
      $serving = $gramsPerMl !== null ? ($amount !== null ? $amount * $gramsPerMl : 100) : null;
      $scale = $serving !== null ? $serving / $gramsPerMl / 100 : null;
   } else {
      $serving = $gramServing ?? 100;
      $scale = $serving / 100;
   }
   foreach ($nutrients as &$value) {
      $value = $value !== null && $scale !== null ? $value * $scale : null;
   }
   unset($value);

   // Keep coverage based on what USDA actually reported, even when the
   // draft can use an estimated zero for a single missing gram value.
   $missing = array_keys($nutrients, null, true);
   if (count($missing) === 1 && $missing[0] !== 'calories') {
      $nutrients['assumed_zero'] = $missing[0];
      $nutrients[$missing[0]] = 0.0;
   }
   $details = ['description' => $food['description'], 'serving_size' => $serving] + $nutrients + [
      'ounces_cup' => array_key_exists('prepared_ounces', $food) ? $food['prepared_ounces']
         : ($gramsPerCup !== null ? $gramsPerCup / 28.349523125 : null),
   ];
   if (isset($food['prepared_ounces'], $food['cup_estimate'])
       && is_string($food['cup_estimate']) && $food['cup_estimate'] !== '')
      $details['cup_estimate'] = $food['cup_estimate'];
   return $details;
}
