<?php
require __DIR__ . '/header.php';
require_once __DIR__ . '/ingredient-match.php';
require_once __DIR__ . '/recipe-lines.php';
require_once __DIR__ . '/usda-catalog.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function match_ingredients_error(int $code, string $message): void
{
   http_response_code($code);
   echo json_encode(['error' => $message]);
   exit;
}

if (!$can_edit)
   match_ingredients_error(403, 'Ingredient matching is available only on the home network.');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
   header('Allow: POST');
   match_ingredients_error(405, 'Submit ingredients to match.');
}

$input = json_decode(file_get_contents('php://input'));
if (!is_object($input))
   match_ingredients_error(400, 'Send a recipe as a JSON object.');
$token = $input->recipe_token ?? null;
$expected = $_SESSION['recipe_token'] ?? null;
if (!is_string($expected) || !is_string($token) || !hash_equals($expected, $token))
   match_ingredients_error(403, 'Reload the editor and try again.');
session_write_close();

$draft = ingredient_match_input($input);
if ($draft === null)
   match_ingredients_error(400, 'Send a recipe name and a list of ingredient lines.');

// Use the reader opened by header.php; only the normal editor save modifies data.
$ingredients = $draft['usdaOnly'] || !$draft['lines'] ? []
   : dbquery('SELECT name FROM ingredients WHERE NOT (' . EMPTY_INGREDIENT_SQL . ') ORDER BY name', $dbh)->fetchAll(PDO::FETCH_COLUMN);
$recipes = !$draft['lines'] ? [] : dbquery('SELECT name FROM recipes ORDER BY name', $dbh)->fetchAll(PDO::FETCH_COLUMN);
$matches = match_recipe_ingredients($draft, $ingredients, $recipes, 'preparation_catalog',
   static fn($body) => ingredient_match_qwen(recipe_import_endpoint(), $body), true,
   $draft['usdaOnly'] ? null : ingredient_match_item_grams($dbh));
echo json_encode(['matches' => $matches], JSON_INVALID_UTF8_SUBSTITUTE);
