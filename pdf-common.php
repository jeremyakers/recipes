<?php

function pdf_root(): string
{
   return rtrim(app_config_value('pdf_root', ['RECIPES_PDF_ROOT']), '/');
}

function pdf_dir(string $id): string
{
   if (!preg_match('/\A[0-9a-f]{32}\z/', $id) || pdf_root() === '')
      throw new InvalidArgumentException('Invalid or unavailable PDF import.');
   return pdf_root() . '/' . $id;
}

// Keep an index for each title on the immediately preceding page. A page
// can finish one recipe and start one or more new ones.
function pdf_groups(array $pages): array
{
   $groups = [];
   $previous = [];
   foreach ($pages as $number => $titles) {
      $next = [];
      foreach ($titles as $title) {
         $key = recipe_title_key($title);
         if ($key === '' || isset($next[$key])) continue;
         $index = $previous[$key] ?? count($groups);
         $groups[$index] ??= ['title' => $title, 'pages' => []];
         $groups[$index]['pages'][] = $number;
         $next[$key] = $index;
      }
      $previous = $next;
   }
   return $groups;
}
