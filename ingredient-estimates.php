<?php
require __DIR__ . '/header.php';
require_editor();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(dbquery('SELECT id, name, "size", units, recipe, serving_size, calories, carbs,
   fat, protein, fiber, ounces_cup FROM ingredients', $dbh)->fetchAll(), JSON_THROW_ON_ERROR);
