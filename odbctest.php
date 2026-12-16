<?php
if (PHP_SAPI !== 'cli') {
   http_response_code(404);
   exit;
}

require __DIR__ . '/header.php';

$result = dbquery('SELECT id, name FROM categories', $dbh);
foreach ($result as $row)
   echo 'ID: ' . $row['id'] . ', name: ' . $row['name'] . "\n";
echo "Finished.\n";
