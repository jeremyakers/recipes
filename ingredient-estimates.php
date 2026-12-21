<?php
require __DIR__ . '/header.php';
require_editor();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(estimate_ingredients($dbh), JSON_THROW_ON_ERROR);
