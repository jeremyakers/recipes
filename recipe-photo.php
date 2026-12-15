<?php
require __DIR__ . '/header.php';
require_once __DIR__ . '/recipe-photos.php';

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$id = $_GET['id'] ?? null;
$token = $_GET['draft'] ?? null;
$photo = null;
if (recipe_photo_id($id)) {
   if ($token === null) {
      $sql = 'SELECT mime, image FROM recipe_photos WHERE id = ?';
      if (!$can_edit)
         $sql .= ' AND is_public = 1';
      $photo = dbquery($sql, $dbh, [$id])->fetch();
   } elseif ($can_edit && recipe_photo_id($token)) {
      $draft = $_SESSION['recipe_photo_drafts'][$token] ?? [];
      if (($draft['expires'] ?? 0) >= time())
         $photo = $draft['uploads'][$id] ?? null;
   }
}
session_write_close();
if (!$photo || !in_array($photo['mime'], RECIPE_PHOTO_MIMES, true)) {
   http_response_code(404);
   header('Content-Type: text/plain; charset=utf-8');
   exit('Photo not found.');
}
header('Content-Type: ' . $photo['mime']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD')
   echo $photo['image'];
