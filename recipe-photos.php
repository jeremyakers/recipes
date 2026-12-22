<?php

const RECIPE_PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
const RECIPE_PHOTO_LIMIT = 2 * 1024 * 1024;
const RECIPE_PHOTO_DRAFT_LIMIT = 6 * 1024 * 1024;

function recipe_photo_id($id): bool
{
   return is_string($id) && preg_match('/\A[0-9a-f]{32}\z/', $id) === 1;
}

function recipe_photo_rows($dbh, $recipeid, $home, $forEditor = false): array
{
   if (!$recipeid)
      return [];
   $sql = 'SELECT id, caption, is_public' . ($forEditor ? ', SHA2(image, 256) AS digest' : '')
      . ' FROM recipe_photos WHERE recipe = ?';
   if (!$home)
      $sql .= ' AND is_public = 1';
   return dbquery($sql . ' ORDER BY id', $dbh, [$recipeid])->fetchAll();
}

function recipe_photo_upload($id): array
{
   $upload = $_FILES['recipe_photo_files'] ?? [];
   $error = $upload['error'][$id] ?? UPLOAD_ERR_NO_FILE;
   if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE)
      throw new InvalidArgumentException('The photo is too large. Choose a photo no larger than 2 MB.');
   $path = $upload['tmp_name'][$id] ?? null;
   if ($error !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path))
      throw new InvalidArgumentException('A photo was not received. Remove it below and add it again.');
   $image = file_get_contents($path, false, null, 0, RECIPE_PHOTO_LIMIT + 1);
   if ($image === false || $image === '')
      throw new InvalidArgumentException('A photo could not be read. Remove it below and add it again.');
   if (strlen($image) > RECIPE_PHOTO_LIMIT)
      throw new InvalidArgumentException('The photo is too large. Choose a photo no larger than 2 MB.');
   return recipe_photo_image($image);
}

function recipe_photo_image(string $image): array
{
   $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($image);
   $size = @getimagesizefromstring($image);
   if (!in_array($mime, RECIPE_PHOTO_MIMES, true) || ($size['mime'] ?? null) !== $mime || !$size[0] || !$size[1])
      throw new InvalidArgumentException('Choose a readable JPEG, PNG, WebP, or GIF photo.');
   return ['mime' => $mime, 'image' => $image];
}

// Called on save, or on re-render if another field failed before the save reached photos.
function recipe_photo_draft($recipeid): array
{
   static $received;
   if ($received !== null)
      return $received;

   foreach ($_SESSION['recipe_photo_drafts'] ?? [] as $key => $draft) {
      if ($draft['expires'] < time())
         unset($_SESSION['recipe_photo_drafts'][$key]);
   }
   $token = $_POST['recipe_photo_draft'] ?? null;
   if (!isset($_POST['save']) || !valid_recipe_token())
      return $received = [bin2hex(random_bytes(16)), [], [], [], ''];
   if (!recipe_photo_id($token)) {
      $error = isset($_POST['recipe_photo_draft']) || isset($_POST['recipe_photos']) || isset($_POST['recipe_photos_complete'])
         ? 'The photo draft was not received. Review the photos and try again.' : '';
      return $received = [bin2hex(random_bytes(16)), [], [], [], $error];
   }

   $draft = $_SESSION['recipe_photo_drafts'][$token] ?? [];
   $uploads = ($draft['recipe'] ?? null) === (int) $recipeid ? $draft['uploads'] : [];
   $rows = is_array($_POST['recipe_photos'] ?? null) ? $_POST['recipe_photos'] : [];
   $errors = [];
   $error = ($_POST['recipe_photos_complete'] ?? '') === '1' ? '' :
      'Not all photo fields were received. Nothing was saved. Review the photos and try again.';
   $bytes = 0;
   $kept = [];
   foreach ($rows as $id => $row) {
      if (!recipe_photo_id($id) || !is_array($row) || !is_string($row['caption'] ?? null)) {
         $error = 'A photo field was not received. Review the photos and try again.';
         unset($rows[$id]);
         continue;
      }
      if (($row['new'] ?? '') !== '1' || ($row['remove'] ?? '') === '1')
         continue;
      try {
         $photo = $uploads[$id] ?? recipe_photo_upload($id);
         $length = strlen($photo['image']);
         if ($bytes + $length > RECIPE_PHOTO_DRAFT_LIMIT)
            throw new InvalidArgumentException('New photos can total up to 6 MB per save. Remove some and add them after saving.');
         $bytes += $length;
         $kept[$id] = $photo;
      } catch (InvalidArgumentException $exception) {
         $errors[$id] = $exception->getMessage();
      }
   }
   if ($kept)
      $_SESSION['recipe_photo_drafts'][$token] = ['recipe' => (int) $recipeid, 'uploads' => $kept, 'expires' => time() + 3600];
   else
      unset($_SESSION['recipe_photo_drafts'][$token]);
   return $received = [$token, $rows, $kept, $errors, $error];
}

function save_recipe_photos($dbh, $savedId): void
{
   // The new recipe's draft still belongs to the editor for recipe 0 until commit.
   [, $rows, $uploads, $errors, $error] = recipe_photo_draft((int) ($_POST['recipeid'] ?? 0));
   if ($error !== '' || $errors)
      throw new InvalidArgumentException($error !== '' ? $error : 'One or more photos could not be attached. Review Photos below.');
   foreach ($rows as $id => $row) {
      if (($row['remove'] ?? '') === '1') {
         if (($row['new'] ?? '') !== '1')
            $dbh->prepare('DELETE FROM recipe_photos WHERE recipe = ? AND id = ?')->execute([$savedId, $id]);
         continue;
      }
      $caption = trim($row['caption']);
      $length = preg_match_all('/./us', $caption);
      if ($length === false || $length > 255)
         throw new InvalidArgumentException('Use at most 255 characters for each photo caption.');
      $public = ($row['public'] ?? '') === '1' ? 1 : 0;
      if (($row['new'] ?? '') === '1') {
         $photo = $uploads[$id];
         $insert = $dbh->prepare('INSERT INTO recipe_photos (id, recipe, mime, caption, is_public, image) VALUES (?, ?, ?, ?, ?, ?)');
         $insert->bindValue(1, $id);
         $insert->bindValue(2, $savedId, PDO::PARAM_INT);
         $insert->bindValue(3, $photo['mime']);
         $insert->bindValue(4, $caption);
         $insert->bindValue(5, $public, PDO::PARAM_INT);
         $insert->bindValue(6, $photo['image'], PDO::PARAM_LOB);
         $insert->execute();
      } else {
         $dbh->prepare('UPDATE recipe_photos SET caption = ?, is_public = ? WHERE recipe = ? AND id = ?')
            ->execute([$caption, $public, $savedId, $id]);
      }
   }
}

function clear_recipe_photo_draft(): void
{
   $token = $_POST['recipe_photo_draft'] ?? null;
   if (recipe_photo_id($token))
      unset($_SESSION['recipe_photo_drafts'][$token]);
}

function recipe_photo_editor_row($id, $caption, $public, $remove, $new, $url, $bytes = 0, $error = '', $digest = ''): void
{
   $name = 'recipe_photos[' . h($id) . ']';
   ?>
   <li class="recipe-photo-row" data-photo-id="<?= h($id) ?>" data-photo-bytes="<?= h($bytes) ?>" data-photo-digest="<?= h($digest) ?>">
      <img class="recipe-photo-thumbnail" <?= $url ? 'src="' . h($url) . '"' : 'hidden' ?> alt="">
      <div class="recipe-photo-fields">
         <?php if ($new): ?><input type="hidden" name="<?= $name ?>[new]" value="1"><?php endif ?>
         <label class="field">Caption
            <input type="text" name="<?= $name ?>[caption]" value="<?= h($caption) ?>" maxlength="255" data-photo-caption>
         </label>
         <label><input type="checkbox" name="<?= $name ?>[public]" value="1" <?= $public ? 'checked' : '' ?>> Public (visible away from home)</label>
         <div class="actions">
            <button type="button" class="button" data-photo-insert hidden>Insert into instructions</button>
            <label><input type="checkbox" name="<?= $name ?>[remove]" value="1" <?= $remove ? 'checked' : '' ?> data-photo-remove> Remove on save</label>
         </div>
         <?php if ($error): ?><p class="recipe-photo-error"><?= h($error) ?></p><?php endif ?>
      </div>
   </li>
   <?php
}

function render_recipe_photos($recipeid): void
{
   global $dbh;
   [$token, $draft, $uploads, $errors, $error] = recipe_photo_draft($recipeid);
   ?>
   <section id="recipe-photos" class="panel" aria-labelledby="recipe-photos-heading"
            data-photo-limit="<?= RECIPE_PHOTO_LIMIT ?>" data-photo-total="<?= RECIPE_PHOTO_DRAFT_LIMIT ?>">
      <h2 id="recipe-photos-heading">Photos</h2>
      <p>Photos are visible only at home unless you check Public. To place a photo in the instructions, tap where it should go, then choose Insert into instructions. Other photos appear below the instructions.</p>
      <input type="hidden" name="recipe_photo_draft" value="<?= h($token) ?>">
      <label class="field" id="recipe-photo-picker" hidden>Add photos
         <input type="file" id="recipe-photo-files" accept="image/jpeg,image/png,image/webp,image/gif" multiple>
      </label>
      <p id="recipe-photo-status" role="status"><?= h($error) ?></p>
      <ul id="recipe-photo-list" class="recipe-photo-list">
         <?php
         foreach (recipe_photo_rows($dbh, $recipeid, true, true) as $photo) {
            $id = $photo['id'];
            $row = $draft[$id] ?? null;
            recipe_photo_editor_row($id, $row['caption'] ?? $photo['caption'],
               $row === null ? $photo['is_public'] : ($row['public'] ?? '') === '1',
               ($row['remove'] ?? '') === '1', false, 'recipe-photo.php?id=' . $id, digest: $photo['digest']);
         }
         foreach ($draft as $id => $row) {
            if (($row['new'] ?? '') !== '1' || ($row['remove'] ?? '') === '1')
               continue;
            $photo = $uploads[$id] ?? null;
            recipe_photo_editor_row($id, $row['caption'], ($row['public'] ?? '') === '1',
               false, true, $photo ? 'recipe-photo.php?id=' . $id . '&draft=' . $token : '',
               $photo ? strlen($photo['image']) : 0, $errors[$id] ?? '', $photo ? hash('sha256', $photo['image']) : '');
         }
         ?>
      </ul>
      <input type="hidden" name="recipe_photos_complete" value="1">
      <template id="recipe-photo-template"><?php recipe_photo_editor_row('__id__', '', false, false, true, '') ?></template>
   </section>
   <?php
}

function show_recipe_photos($recipeid, $rawInstructions): void
{
   global $dbh, $can_edit;
   $photos = array_column(recipe_photo_rows($dbh, $recipeid, $can_edit), null, 'id');
   $embedded = [];
   // Resolve only exact markers in sanitized text; the sanitizer strips tag attributes.
   echo preg_replace_callback('/\[\[photo:([0-9a-f]{32})\]\]/', static function ($match) use ($photos, &$embedded) {
      $id = $match[1];
      if (!isset($photos[$id]))
         return '';
      $embedded[$id] = true;
      $photo = $photos[$id];
      return '<span class="recipe-photo-inline">' . recipe_photo_display($photo, 'span') . '</span>';
   }, recipe_instructions($rawInstructions));
   $gallery = array_diff_key($photos, $embedded);
   if (!$gallery)
      return;
   echo '<section class="recipe-photo-gallery" aria-label="Recipe photos">';
   foreach ($gallery as $photo)
      echo '<figure>' . recipe_photo_display($photo, 'figcaption') . '</figure>';
   echo '</section>';
}

function recipe_photo_display(array $photo, string $captionTag): string
{
   $caption = $photo['caption'] ?? '';
   $url = 'recipe-photo.php?id=' . h($photo['id']);
   $label = $caption === '' ? 'View full recipe photo' : 'View full photo: ' . $caption;
   $html = '<a href="' . $url . '"><img src="' . $url . '" alt="' . h($label) . '" loading="lazy"></a>';
   if ($caption !== '')
      $html .= '<' . $captionTag . '>' . h($caption) . '</' . $captionTag . '>';
   return $html;
}
