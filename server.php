<?php
require __DIR__.'/header.php';
require_editor();

$term = $_POST['searchterm'] ?? $_GET['searchterm'] ?? '';
if(!is_string($term))
   exit('<ul></ul>');

$result = dbquery('SELECT name FROM ingredients WHERE name LIKE ?', $dbh, array('%' . $term . '%'));
echo '<ul>';
if($result)
{
   while($row = db_fetch_array($result))
      echo '<li>' . h($row['name']) . '</li>';
}
echo '</ul>';
