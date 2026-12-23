<?php
require __DIR__ . '/header.php';
require_editor();
require_once __DIR__ . '/pdf-common.php';
require_once __DIR__ . '/recipe-extract.php';

// Rereads the complete page text and total time of one older scanned recipe and
// keeps them in its draft, so each scan is only read once.

function pdf_text_reply(int $status, array $body): void
{
   http_response_code($status);
   header('Content-Type: application/json; charset=utf-8');
   header('Cache-Control: private, no-store');
   header('X-Content-Type-Options: nosniff');
   exit(json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE));
}

$itemId = filter_var($_GET['item'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($_SERVER['REQUEST_METHOD'] !== 'GET' || $itemId === false)
   pdf_text_reply(404, ['error' => 'No scanned recipe was requested.']);
$item = dbquery('SELECT job, title, pages, payload FROM pdf_items WHERE id = ?', $dbh, [$itemId])->fetch();
session_write_close();
if (!$item)
   pdf_text_reply(404, ['error' => 'This scanned recipe could not be found. It may have been removed.']);
$recipe = json_decode((string) $item['payload'], true);
if (!is_array($recipe) || !is_array($recipe['lines'] ?? null))
   pdf_text_reply(503, ['error' => 'The scanned recipe data is damaged. Re-run the scan job.']);
if (!empty($recipe['full_text'])) {
   $minutes = $recipe['estimated_minutes'] ?? $recipe['time'] ?? null;
   pdf_text_reply(200, ['instructions' => $recipe['instructions'] ?? '', 'minutes' => is_numeric($minutes) ? (int) $minutes : null]);
}

try {
   $images = [];
   foreach (array_filter(array_map('intval', explode(',', $item['pages']))) as $page) {
      $bytes = @file_get_contents(pdf_dir($item['job']) . '/page-' . $page . '.jpg');
      if ($bytes === false)
         throw new RuntimeException('The scanned page image is missing. Re-run the scan job.');
      $images[] = 'data:image/jpeg;base64,' . base64_encode($bytes);
   }
   if (!$images)
      throw new RuntimeException('The scanned page image is missing. Re-run the scan job.');
   $text = extract_recipe_text(recipe_import_endpoint(), $item['title'], $images);
} catch (RuntimeException | InvalidArgumentException $error) {
   pdf_text_reply(503, ['error' => $error->getMessage()]);
}

// Reread under a lock: keep whatever else changed while the model was working.
$edit = recipe_connection('recipes_edit');
$edit->beginTransaction();
$row = dbquery('SELECT payload FROM pdf_items WHERE id = ? FOR UPDATE', $edit, [$itemId])->fetch();
$recipe = json_decode((string) ($row['payload'] ?? ''), true);
if (is_array($recipe)) {
   $recipe = ['instructions' => $text['instructions'], 'estimated_minutes' => $text['minutes'], 'full_text' => true] + $recipe;
   dbquery('UPDATE pdf_items SET payload = ? WHERE id = ?', $edit,
      [json_encode($recipe, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $itemId]);
}
$edit->commit();
pdf_text_reply(200, $text);
