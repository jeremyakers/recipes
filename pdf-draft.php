<?php
require __DIR__ . '/header.php';
require_editor();
require_once __DIR__ . '/pdf-common.php';
require_once __DIR__ . '/recipe-extract.php';

// Serves one scanned recipe draft to the editor: the extracted recipe as JSON,
// and the private source pages as JPEGs on request. Everything stays on the
// home network, and the page files never leave pdf_root directly.

function pdf_draft_error(int $status, string $message): void
{
   http_response_code($status);
   header('Content-Type: application/json; charset=utf-8');
   header('Cache-Control: private, no-store');
   header('X-Content-Type-Options: nosniff');
   exit(json_encode(['error' => $message]));
}

$itemId = filter_var($_GET['item'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = filter_var($_GET['page'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9999]]);
if ($itemId === false)
   pdf_draft_error(404, 'No scanned recipe was requested.');

$item = dbquery('SELECT job, title, pages, payload, status FROM pdf_items WHERE id = ?', $dbh, [$itemId])->fetch();
session_write_close();
if (!$item)
   pdf_draft_error(404, 'This scanned recipe could not be found. It may have been removed.');

$pages = array_values(array_filter(array_map('intval', explode(',', $item['pages']))));

if ($page !== false) {
   if (!in_array($page, $pages, true))
      pdf_draft_error(404, 'That page is not part of this scanned recipe.');
   try {
      $file = pdf_dir($item['job']) . '/page-' . $page . '.jpg';
   } catch (Throwable $error) {
      pdf_draft_error(404, 'This scanned recipe could not be found. It may have been removed.');
   }
   $bytes = @file_get_contents($file);
   if ($bytes === false)
      pdf_draft_error(404, 'The scanned page image is missing. Re-run the scan job.');
   header('Content-Type: image/jpeg');
   header('Content-Length: ' . strlen($bytes));
   header('Cache-Control: private, no-store');
   header('X-Content-Type-Options: nosniff');
   echo $bytes;
   exit;
}

$recipe = json_decode((string) $item['payload'], true);
if (!is_array($recipe) || !is_array($recipe['lines'] ?? null))
   pdf_draft_error(503, 'The scanned recipe data is damaged. Re-run the scan job.');

$instructions = is_string($recipe['instructions'] ?? null) ? $recipe['instructions'] : '';
$recipe['lines'] = array_map(static fn($line) => recipe_estimate_pinch(recipe_extract_range(recipe_bunch_count(recipe_sliced_loaf(recipe_extract_alternative($line))), $instructions)),
   $recipe['lines']);
// Older scans lack the complete page text until pdf-text.php rereads them. A
// complete new scan carries its stated or estimated minutes in "time".
$recipe['full_text'] = !empty($recipe['full_text']);
$minutes = $recipe['estimated_minutes'] ?? ($recipe['full_text'] ? $recipe['time'] ?? null : null);
$recipe['estimated_minutes'] = is_numeric($minutes) && $minutes > 0 ? (int) $minutes : null;
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
echo json_encode([
   'id' => (int) $itemId,
   'title' => (string) $item['title'],
   'pages' => $pages,
   'status' => (string) $item['status'],
   'recipe' => $recipe,
], JSON_INVALID_UTF8_SUBSTITUTE);
