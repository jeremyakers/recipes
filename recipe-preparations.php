<?php
require_once __DIR__ . '/preparation.php';

// Choose a library name before matching, so the review, editor and PDF
// worker all see the same ingredient. Do not reinterpret a later cooking step.
function prepared_recipe(array $draft, array $library): array
{
   foreach ($draft['lines'] as &$line) {
      [$base, $named] = preparation_split($line['name']);
      $form = preparation_form($line['preparation'] ?? '');
      if (!$named && in_array($form, ['raw', 'drained', 'melted'], true)) continue;
      if ($named === 'raw' && $form && $form !== 'raw') $named = '';
      $form = $named ?: $form;
      if (!$form || !$base || preg_match('/\b(?:page|pg\.)\s*\d/i', $line['comment'])) continue;
      // A count of intact items already conveys "whole". Avoid renaming
      // every egg or apple unless the library distinguishes preparations.
      $volume = in_array($line['unit'], ['cups', 'tbs', 'tsp'], true);
      $variant = preparation_identity($base, $form, $library);
      if ($form === 'whole' && preg_match('/\b(egg|eggs|milk|whole|wheat|grain|rice|oats)\b/i', $base)) continue;
      if (!$named && !$volume && !in_array($variant, $library, true)
          && !in_array($form, ['cooked', 'uncooked'], true)) continue;
      $line['name'] = $variant;
   }
   return $draft;
}

function prepared_food(array $raw, string $form): array
{
   if (!$form || in_array($form, ['raw','cooked','uncooked','boiled','steamed','baked','roasted','drained','melted'], true)) return $raw;
   unset($raw['cup_estimate']);
   $weight = preparation_weight($raw, $form, $conflicting);
   $estimate = $weight === null && !$conflicting ? preparation_cut_estimate($raw, $form) : null;
   if ($weight !== null) {
      $raw['prepared_ounces'] = $weight;
   } elseif ($estimate !== null) {
      [$raw['prepared_ounces'], $raw['cup_estimate']] = $estimate;
   } elseif (!preg_match('/\b' . preg_quote($form, '/') . '\b/i', $raw['description'] ?? '')) {
      // A lone generic conversion can still be used for the same food,
      // but a visibly different cut must not silently supply its weight.
      foreach ($raw['foodPortions'] ?? [] as $portion) {
         $text = ($portion['modifier'] ?? '') . ' ' . ($portion['portionDescription'] ?? '');
         if (preg_match('/\b(whole|pieces|sliced?|slices|diced|chopped|grated|shredded|packed|minced|florets)\b/i', $text)
             && usda_grams_per_cup(['foodPortions'=>[$portion]], null)) {
            $raw['prepared_ounces'] = null;
            break;
         }
      }
      // These raw foods have household measures but no cut on the portion.
      // Don't promote unrelated products or an ambiguous whole-item weight.
      $source = match (strtolower($raw['description'] ?? '')) {
         'coriander (cilantro) leaves, raw' => preg_match('/chopped|minced|packed/', $form)
            ? 'raw cilantro leaves' : null,
         'lemon peel, raw' => $form === 'grated' ? 'raw lemon peel' : null,
         'garlic, raw' => in_array($form, ['chopped','finely chopped','coarsely chopped','diced','minced'], true)
            ? 'raw garlic' : null,
         default => prepared_raw_source($raw, $form),
      };
      if ($source && !array_key_exists('prepared_ounces', $raw)
          && ($generic = usda_grams_per_cup($raw, null)) !== null) {
         $raw['prepared_ounces'] = $generic / 28.349523125;
         $raw['cup_estimate'] = $source;
      }
   }
   return $raw;
}

// Loose produce and herbs often have one plain cup weight. Use it for a cut,
// flagged as an estimate, but never for a product or a dried or cooked food.
function prepared_raw_source(array $raw, string $form): ?string
{
   $description = strtolower($raw['description'] ?? '');
   if (!in_array($raw['dataType'] ?? '', ['Foundation', 'SR Legacy', 'Survey (FNDDS)'], true)
       || !preg_match('/chopped|diced|minced|sliced|shredded|grated|packed/', $form)
       || !preg_match('/\b(raw|fresh)\b/', $description, $state)
       || preg_match('/\b(?:dried|dehydrated|canned|frozen|cooked|powder)\b/', $description))
      return null;
   // "Cup, sections" measures another form. Only plain cups or loose leaves count.
   foreach ($raw['foodPortions'] ?? [] as $portion) {
      $label = trim($portion['portionDescription'] ?? '') ?: trim($portion['modifier'] ?? '');
      if (usda_grams_per_cup(['foodPortions'=>[$portion]], null)
          && !preg_match('/^(?:1 )?(?:cups?|tbsp|tablespoons?|tsp|teaspoons?)?(?:,? (?:nfs|sprigs|leaves|whole leaves))?$/i', $label)) return null;
   }
   $source = trim(preg_replace('/[^a-z]+/', ' ', explode(',', $description)[0]));
   $source = str_contains($source, $state[1]) ? $source : "$state[1] $source";
   return strlen($source) <= 32 ? $source : "$state[1] uncut food";
}

function preparation_catalog(array $queries, array $ids = []): array
{
   $searches = $queries;
   $forms = [];
   foreach ($queries as $i => $query) {
      [$base, $form] = preparation_split($query);
      // Plain "scallions" otherwise fills the local result limit with branded
      // products before USDA's raw spring onions reach the portion matcher.
      $scallions = preg_match('/^(?:scallions?|green onions?|spring onions?)$/i', $base)
         && in_array($form, ['', 'raw', 'whole', 'minced', 'chopped', 'finely chopped', 'sliced', 'thinly sliced', 'diced'], true);
      if ($scallions) {
         $base = 'scallions raw';
         if (!$form || $form === 'raw') $searches[$i] = $base;
      }
      // The literal freshly squeezed entry lacks a cup weight.
      if (!$form && preg_match('/^(?:freshly |fresh )?squeezed lemon juice$/i', $base))
         $searches[$i] = 'lemon juice raw';
      // Search USDA for the chosen food, not a branded dish containing it.
      if (in_array($form, ['', 'raw', 'chopped', 'finely chopped', 'coarsely chopped', 'diced', 'minced', 'sliced'], true)) {
         $alias = null;
         if (preg_match('/^(?:fresh )?(red|green|yellow|orange) bell peppers?$/i', $base, $color))
            $alias = 'peppers sweet ' . strtolower($color[1]) . ' raw';
         elseif (preg_match('/^(?:fresh )?cilantro(?: leaves)?$/i', $base))
            $alias = 'coriander leaves raw';
         elseif (preg_match('/^(?:fresh )?(?:flat[- ]leaf )?parsley$/i', $base))
            $alias = 'parsley fresh';
         if ($alias) {
            $base = $alias;
            if (!$form || $form === 'raw') $searches[$i] = $alias;
         }
      }
      if (!$form || in_array($form, ['cooked','uncooked','raw','baked','boiled','roasted','steamed'], true)) continue;
      // The generic chopped apple portion falls outside the variety-heavy
      // shortlist. Include it without replacing peeled or named varieties.
      if (preg_match('/^apples?$/i', $base) && in_array($form, ['chopped','finely chopped','coarsely chopped','diced','minced'], true))
         $base = 'apples raw with skin';
      // Kitchen zest is grated peel: branded lemon-zest products hide the raw
      // lemon peel, the only generic food with usable zest nutrients.
      if (preg_match('/^lemon zests?$/i', $base) && $form === 'grated')
         $base = 'lemon peel raw';
      // Branded garlic jars crowd out the raw clove that cups of chopped
      // garlic are measured from.
      if (preg_match('/^garlic$/i', $base) && in_array($form, ['chopped','finely chopped','coarsely chopped','diced','minced'], true))
         $base = 'garlic raw';
      $forms[$i] = [$form, count($searches), $scallions];
      $searches[] = $base;
   }
   $data = usda_catalog_with_coverage($searches, $ids);
   foreach ($forms as $i => [$form, $extra, $scallions]) {
      $direct = array_column($data['results'][$i], null, 'fdcId');
      $options = array_column($data['results'][$extra], null, 'fdcId') + $direct;
      $sources = $explicit = $estimated = [];
      $nutritionOnly = [];
      foreach ($options as $id => $option) {
         if (!isset($data['foods'][$id])) continue;
         $sources[$id] = prepared_food($data['foods'][$id], $form);
         if (isset($sources[$id]['prepared_ounces'])) {
            if (isset($sources[$id]['cup_estimate'])) $estimated[$id] = $option;
            else $explicit[$id] = $option;
         } elseif (!isset($direct[$id]) || !preg_match('/\b' . preg_quote($form, '/') . '\b/i', $option['description'])) {
            // A different cut rules out the conversion, not the vegetable's
            // nutrients. Only fall back to the raw vegetable, not prepared foods.
            if ($scallions && in_array($option['dataType'], ['SR Legacy', 'Foundation'], true)
                && preg_match('/\bscallions?\b/i', $option['description'])
                && preg_match('/\braw\b/i', $option['description'])) {
               $option['coverage'] = usda_coverage($sources[$id]) . " · No $form portion";
               $nutritionOnly[] = $option;
            }
            unset($options[$id]);
         }
      }
      $data['results'][$i] = array_slice(array_merge(
         usda_rank_options(array_values($explicit), $sources),
         usda_rank_options(array_values($estimated), $sources),
         $explicit || $estimated ? [] : $nutritionOnly,
         usda_rank_options(array_values(array_diff_key($options, $explicit + $estimated)), $sources)
      ), 0, 10);
   }
   $data['results'] = array_slice($data['results'], 0, count($queries));
   return $data;
}
