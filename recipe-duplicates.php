<?php

function recipe_title_key(string $name): string
{
   $name = str_replace(["'", '’', '&'], ['', '', ' and '], $name);
   $folded = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
   return trim(preg_replace('/[^\pL\pN]+/u', ' ', $folded));
}

function recipe_title_words(string $key): array
{
   $words = explode(' ', $key);
   sort($words, SORT_STRING);
   return $words;
}

// Suggestions only. A similar title must never select an update target on its own.
function recipe_title_matches(string $title, iterable $saved): array
{
   $key = recipe_title_key($title);
   if ($key === '')
      return [];
   $words = recipe_title_words($key);
   $ranked = [];
   foreach ($saved as $row) {
      $other = recipe_title_key($row['name']);
      if ($key === $other) {
         $rank = 0;
      } elseif (count($words) > 1 && recipe_title_words($other) === $words) {
         $rank = 1;
      } else {
         // Allow small transcription errors, not just a shared ingredient word.
         $tolerance = min(3, intdiv(min(strlen($key), strlen($other)), 6));
         if (!$tolerance || abs(strlen($key) - strlen($other)) > $tolerance)
            continue;
         $distance = levenshtein($key, $other);
         if ($distance > $tolerance)
            continue;
         $rank = 1 + $distance;
      }
      $ranked[$rank][] = [
         'id' => (int) $row['id'], 'name' => $row['name'], 'category' => $row['category'],
         'servings' => (int) $row['servings'], 'exact' => $rank === 0,
      ];
   }
   ksort($ranked);
   return array_merge(...array_values($ranked));
}
