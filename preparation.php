<?php

require_once __DIR__ . '/recipe-extract.php';
require_once __DIR__ . '/usda.php';

const PREPARATION_FORM = 'whole|sliced?|slices|pieces?|(?:finely |coarsely )?(?:chopped|diced|grated|shredded)'
   . '|thinly sliced|(?:lightly |firmly |loosely )?packed|cooked|uncooked|raw|boiled|steamed|baked|roasted'
   . '|drained|minced|melted|florets';

function preparation_form(string $text): string
{
   $text = strtolower(preg_replace('~\s+~', ' ', trim($text)));
   return preg_match('~\A(?:' . PREPARATION_FORM . ')\z~', $text) ? match ($text) {
      'slice', 'slices' => 'sliced',
      'piece' => 'pieces',
      default => $text,
   } : '';
}

function preparation_prefix(string $name): ?array
{
   if (!preg_match('~\A(' . str_replace(' ', '\s+', PREPARATION_FORM) . ')\s+(.+)\z~i', $name, $match))
      return null;
   $prep = preparation_form($match[1]);
   $base = $match[2];
   // Here "whole" or "raw" belongs to the food's name, not its measured form.
   if (($prep === 'whole' && preg_match('~\A(?:(?:(?:white|red|durum)\s+)?wheat|grain|milk|rye|oats?|barley|cornmeal)\b~i', $base))
       || ($prep === 'raw' && preg_match('~\A(?:cane\s+)?sugar\b~i', $base)))
      return null;
   return [$base, $prep];
}

// Return the original name and an empty preparation when there is no clear split.
function preparation_split(string $name): array
{
   $name = trim($name);
   $parts = explode(',', $name);
   if (count($parts) > 1) {
      $prep = preparation_form(array_pop($parts));
      $base = trim(implode(',', $parts));
      if ($prep !== '' && $base !== '' && preparation_prefix($base) === null
          && !array_filter(array_slice($parts, 1), 'preparation_form'))
         return [$base, $prep];
   } elseif ($prefix = preparation_prefix($name)) {
      if (!preg_match('~\A(?:and|or|of)\b~i', $prefix[0]) && preparation_prefix($prefix[0]) === null)
         return $prefix;
   }
   return [$name, ''];
}

// Select only USDA volume portions explicitly labeled with the requested form.
function preparation_weight(array $rawFood, string $prep, ?bool &$conflicting = null): ?float
{
   $conflicting = false;
   $prep = preparation_form($prep);
   if ($prep === '' || !is_array($rawFood['foodPortions'] ?? null))
      return null;

   $weights = [];
   foreach ($rawFood['foodPortions'] as $portion) {
      if (!is_array($portion) || ($grams = usda_positive_number($portion['gramWeight'] ?? null)) === null)
         continue;
      $amount = usda_positive_number($portion['amount'] ?? null);
      $multiplier = usda_cup_multiplier($portion['measureUnit']['name'] ?? '')
         ?? usda_cup_multiplier($portion['measureUnit']['abbreviation'] ?? '');
      $measure = $amount !== null && $multiplier !== null ? [$amount / $multiplier, $multiplier] : null;
      $matched = false;
      foreach (['portionDescription', 'modifier'] as $field) {
         $label = $portion[$field] ?? '';
         if (!is_string($label))
            continue 2;
         $label = trim($label);
         if ($label === '')
            continue;
         if (preg_match('~\A[\d\s./¼½¾⅓⅔⅛⁄]*([a-z]+)\b\.?[\s,]*(.*)\z~i', $label, $parts)
             && usda_cup_multiplier($parts[1]) !== null) {
            $measure ??= usda_cup_measure($label, $amount);
            $label = trim($parts[2]);
            if ($label === '')
               continue;
         }
         // USDA sometimes reports a single weight for two alternative cuts.
         $cuts = match (strtolower(preg_replace('~\s+~', ' ', $label))) {
            'pieces or slices', 'slices or pieces' => ['pieces', 'sliced'],
            'quartered or chopped', 'chopped or quartered' => ['chopped'],
            default => [preparation_form($label)],
         };
         if (!in_array($prep, $cuts, true))
            continue 2;
         $matched = true;
      }
      if ($matched && $measure !== null)
         $weights[$measure[1]][] = $grams / $measure[0];
   }

   // Prefer a cup over a smaller measure, but do not pick between conflicting weights.
   foreach ([1, 16, 48] as $multiplier) {
      if ($values = $weights[$multiplier] ?? []) {
         $conflicting = max($values) - min($values) >= 0.01;
         return !$conflicting ? $values[0] / 28.349523125 : null;
      }
   }
   return null;
}

// Approximate a missing fresh cut only from a closely related cut. The ordered
// sources prefer the closest texture; exact portions are handled separately.
function preparation_cut_estimate(array $rawFood, string $prep): ?array
{
   $related = match (preparation_form($prep)) {
      'minced' => ['finely chopped', 'chopped', 'sliced'],
      'finely chopped', 'coarsely chopped' => ['chopped', 'sliced'],
      'diced' => ['chopped', 'sliced'],
      'chopped' => ['diced', 'sliced'],
      'shredded' => ['grated'],
      'grated' => ['shredded'],
      'thinly sliced' => ['sliced'],
      default => [],
   };
   if (!$related || preg_match('/\b(?:cooked|boiled|steamed|baked|roasted)\b/i', $rawFood['description'] ?? ''))
      return null;
   foreach ($related as $source) {
      $weight = preparation_weight($rawFood, $source, $conflicting);
      if ($conflicting) return null;
      if ($weight !== null)
         return [$weight, $source];
   }
   return null;
}

// $library is the same list of catalog name strings used by recipe extraction.
function preparation_identity(string $base, string $prep, array $library): string
{
   $base = trim($base);
   $prep = preparation_form($prep);
   if ($base === '' || $prep === '')
      return $base;

   $canonical = ucfirst($base) . ', ' . $prep;
   if (in_array($canonical, $library, true))
      return $canonical;

   $key = recipe_extract_name_key($base);
   $matches = [];
   foreach ($library as $name) {
      if (!is_string($name))
         continue;
      [$candidate, $form] = preparation_split($name);
      if ($form === $prep && recipe_extract_name_key($candidate) === $key)
         $matches[$name] = $name;
   }
   return count($matches) === 1 ? reset($matches) : $canonical;
}
