<?php
require __DIR__ . '/header.php';
require_once __DIR__ . '/recipe-extract.php';
require_once __DIR__ . '/recipe-preparations.php';
require_once __DIR__ . '/recipe-duplicates.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function import_error(int $code, string $message): void
{
   http_response_code($code);
   echo json_encode(['error' => $message]);
   exit;
}

// Only the normal editor save can modify data. This endpoint uses the reader account.
if (!$can_edit)
   import_error(403, 'Import is available only on the home network.');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
   header('Allow: POST');
   import_error(405, 'Submit a photo or some recipe text.');
}
if (!$_POST && !$_FILES && !empty($_SERVER['CONTENT_LENGTH']))
   import_error(413, 'Upload failed. Try a smaller photo or paste the text.');
if (!valid_recipe_token())
   import_error(403, 'Reload the editor and try again.');
session_write_close();

$endpoint = recipe_import_endpoint();
if (!$endpoint)
   import_error(503, 'Local recipe import is not configured.');
$text = is_string($_POST['text'] ?? null) ? trim($_POST['text']) : '';
$images = [];
$file = $_FILES['image'] ?? null;
foreach ((array) ($file['error'] ?? []) as $index => $error) {
   if ($error === UPLOAD_ERR_NO_FILE)
      continue;
   if ($error !== UPLOAD_ERR_OK)
      import_error(400, 'The image could not be uploaded. Try a smaller photo.');
   $path = ((array) $file['tmp_name'])[$index] ?? null;
   if (!is_string($path) || !is_uploaded_file($path))
      import_error(400, 'The image could not be uploaded.');
   $info = @getimagesize($path);
   if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true))
      import_error(400, 'Choose a JPEG, PNG or WebP image.');
   $images[] = 'data:' . $info['mime'] . ';base64,' . base64_encode(file_get_contents($path));
}
if (!$images && $text === '')
   import_error(400, 'Choose an image or paste recipe text.');

$names = dbquery('SELECT name FROM ingredients ORDER BY name', $dbh)->fetchAll(PDO::FETCH_COLUMN);
$categories = dbquery('SELECT name FROM categories ORDER BY name', $dbh)->fetchAll(PDO::FETCH_COLUMN);
try {
   $recipe = extract_recipe($endpoint, $text, $images, $names, $categories);
   $response = ['recipe' => prepared_recipe($recipe, $names)];
   if (($_POST['check_duplicates'] ?? '') === '1' && trim($recipe['name'] ?? '') !== '') {
      $saved = dbquery('SELECT r.id, r.name, r.servings, c.name AS category FROM recipes r
         LEFT JOIN categories c ON c.id = r.category ORDER BY r.name', $dbh);
      $response['matches'] = recipe_title_matches($recipe['name'], $saved);
   }
   echo json_encode($response, JSON_THROW_ON_ERROR);
} catch (RuntimeException | JsonException $error) {
   import_error(502, 'The local model could not read this recipe. Try again later or use clearer text or an image.');
}
