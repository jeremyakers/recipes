<?php
// Bulk PDF import: home-only page for scanning a recipe book PDF into the
// private upload area and watching the worker process it. The chunked client
// lives in pdf-import.js; the worker and its helpers (pdf-common.php) are
// supplied separately.

require __DIR__ . '/header.php';
require_once __DIR__ . '/pdf-common.php';
require_editor();

const PDF_CHUNK_BYTES = 1024 * 1024;

function pdf_import_json(array $data, int $code = 200): void
{
   http_response_code($code);
   header('Content-Type: application/json; charset=utf-8');
   header('Cache-Control: no-store');
   echo json_encode($data);
   exit;
}

function pdf_import_job_id(mixed $value): ?string
{
   return is_string($value) && preg_match('/\A[0-9a-f]{32}\z/', $value) === 1 ? $value : null;
}

function pdf_import_status_label(string $status): string
{
   return match ($status) {
      'uploading' => 'Uploading',
      'queued' => 'Waiting to run',
      'running' => 'Running',
      'failed' => 'Failed',
      'done' => 'Done',
      default => 'Unknown',
   };
}

function pdf_import_status_text(array $job): string
{
   $pages = (int) $job['pages'];
   $processed = (int) $job['processed'];
   return match ((string) $job['status']) {
      'uploading' => 'The PDF is still being sent from this device.',
      'queued' => 'Waiting for the importer to start.',
      'running' => $job['message'] ?: 'Reading the PDF.',
      'done' => "Finished: $processed pages processed.",
      'failed' => 'The import failed.',
      default => '',
   };
}

function pdf_import_percent(array $job): ?int
{
   $pages = (int) $job['pages'];
   $processed = (int) $job['processed'];
   if ((string) $job['status'] === 'done')
      return 100;
   if ((string) $job['status'] === 'running' && $pages > 0)
      return min(100, (int) floor($processed / $pages * 100));
   return null;
}

function pdf_import_progress_text(array $job): string
{
   $pages = (int) $job['pages'];
   $processed = (int) $job['processed'];
   return match ((string) $job['status']) {
      'done' => $pages > 0 ? $pages . ' pages' : 'Done',
      'running', 'queued' => $pages > 0 ? $processed . ' of ' . $pages . ' pages' : '—',
      default => '—',
   };
}

function pdf_import_item_label(string $status): string
{
   return match ($status) {
      'new' => 'Needs review',
      'existing' => 'Compare changes',
      'uncertain' => 'Uncertain',
      'reviewed' => '✓ Reviewed',
      'saved', 'saved_new' => 'Changes saved',
      default => 'Unknown',
   };
}

function pdf_import_item_link(array $row): ?string
{
   $recipe = (int) $row['recipe'];
   $id = (int) $row['id'];
   $status = (string) $row['status'];
   if (in_array($status, ['existing','saved','new','saved_new'], true) && $recipe)
      return 'editrecipe.php?recipeid=' . $recipe . '&review=1&pdf_item=' . $id . '#import';
   if ($status === 'uncertain')
      return $recipe > 0
         ? 'editrecipe.php?recipeid=' . $recipe . '&review=1&pdf_item=' . $id . '#import'
         : 'editrecipe.php?import=1&pdf_item=' . $id . '#import';
   return $recipe > 0 ? 'editrecipe.php?recipeid=' . $recipe . '&pdf_return=' . $id : null;
}

// The first recipe still to review, starting after $after and wrapping around.
function pdf_import_next(array $items, int $after = 0): ?string
{
   $first = null;
   $passed = !$after;
   foreach ($items as $item) {
      if ((int) $item['id'] === $after) {
         $passed = true;
         continue;
      }
      if ($item['status'] === 'reviewed' || !($link = pdf_import_item_link($item)))
         continue;
      if ($passed)
         return $link;
      $first ??= $link;
   }
   return $first;
}

// Say something about a saved-recipe match only when the names differ.
function pdf_import_item_note(array $item): string
{
   $message = trim((string) $item['message']);
   if (!preg_match('~\A(Matches|Possible match with) the saved recipe "(.*)" \(#\d+\)\. Review before (?:merging|saving); nothing was changed\.\z~s', $message, $match))
      return $message;
   $same = static fn($name) => mb_strtolower(trim(str_replace(['’', '‘'], "'", (string) $name)));
   if ($match[1] === 'Matches' && $same($match[2]) === $same($item['title']))
      return '';
   return ($match[1] === 'Matches' ? 'Matches' : 'May be the same as') . " your saved recipe “{$match[2]}”.";
}

function pdf_import_retry(): void
{
   $id = pdf_import_job_id($_POST['job'] ?? null) ?? '';
   if ($id === '') {
      header('Location: pdf-import.php');
      exit;
   }
   try {
      $edit = recipe_connection('recipes_edit');
      session_write_close();
      $edit->prepare("UPDATE pdf_jobs SET status = 'queued', message = '' WHERE id = ? AND status = 'failed'")
         ->execute([$id]);
   } catch (PDOException $error) {
      error_log('PDF import database error: ' . $error->getCode());
   }
   header('Location: pdf-import.php?job=' . rawurlencode($id));
   exit;
}

function pdf_import_start(PDO $edit): void
{
   $name = (string) ($_POST['name'] ?? '');
   $name = str_replace(["\0", '/', '\\'], ' ', $name);
   $name = trim(preg_replace('~[\x00-\x1f\x7f]+~', ' ', $name) ?? '');
   $name = trim(preg_replace('~\s+~', ' ', $name) ?? '');
   if ($name === '')
      throw new InvalidArgumentException('Choose a recipe book PDF to import.');
   if (!preg_match('~\.pdf\z~i', $name))
      throw new InvalidArgumentException('The file must be a PDF (its name ends in .pdf).');
   $name = mb_substr($name, 0, 255);

   $id = bin2hex(random_bytes(16));
   $dir = pdf_dir($id);
   if (!is_dir($dir) && !@mkdir($dir, 0700, true))
      throw new RuntimeException('The private upload storage is not available. Try again later.');
   $edit->prepare('INSERT INTO pdf_jobs (id, filename) VALUES (?, ?)')->execute([$id, $name]);
   pdf_import_json(['job' => $id]);
}

function pdf_import_chunk(PDO $edit): void
{
   $id = pdf_import_job_id($_POST['job'] ?? null);
   $offset = filter_var($_POST['offset'] ?? null, FILTER_VALIDATE_INT);
   if (!$id || $offset === false || $offset < 0)
      throw new InvalidArgumentException('The upload position was not received. Resume the upload.');
   $upload = is_array($_FILES['chunk'] ?? null) ? $_FILES['chunk'] : [];
   $path = is_string($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : null;
   $error = is_int($upload['error'] ?? null) ? $upload['error'] : UPLOAD_ERR_NO_FILE;
   $bytes = $error === UPLOAD_ERR_OK && is_string($path) && is_uploaded_file($path)
      ? @file_get_contents($path) : false;
   if (!is_string($bytes) || $bytes === '' || strlen($bytes) > PDF_CHUNK_BYTES)
      throw new InvalidArgumentException('A part of the PDF was not received correctly. Resume the upload.');

   $known = $edit->prepare('SELECT status FROM pdf_jobs WHERE id = ?');
   $known->execute([$id]);
   $job = $known->fetch();
   if (!$job)
      throw new InvalidArgumentException('This upload is no longer available. Start a new upload.');
   if ((string) $job['status'] !== 'uploading')
      throw new InvalidArgumentException('This upload already finished. Open it in Recent imports.');

   $target = pdf_dir($id) . '/source.pdf';
   if (!$offset && !str_starts_with($bytes, '%PDF-'))
      throw new InvalidArgumentException('Choose a readable PDF file.');
   $handle = @fopen($target, 'ab');
   if (!$handle || !flock($handle, LOCK_EX))
      throw new RuntimeException('The PDF could not be saved. Try again later.');
   $size = (int) fstat($handle)['size'];
   if ($size !== $offset) {
      fclose($handle);
      pdf_import_json(['error' => 'The upload is out of step. Resume to continue.', 'size' => $size], 409);
   }
   $written = fwrite($handle, $bytes);
   fclose($handle);
   if ($written !== strlen($bytes))
      throw new RuntimeException('The PDF could not be saved. Try again later.');
   clearstatcache(true, $target);
   $total = @filesize($target);
   pdf_import_json(['size' => (int) $total]);
}

function pdf_import_complete(PDO $edit): void
{
   $id = pdf_import_job_id($_POST['job'] ?? null);
   if (!$id)
      throw new InvalidArgumentException('The upload reference was not received. Start a new upload.');
   $known = $edit->prepare('SELECT status FROM pdf_jobs WHERE id = ?');
   $known->execute([$id]);
   $job = $known->fetch();
   if (!$job)
      throw new InvalidArgumentException('This upload is no longer available. Start a new upload.');
   if ((string) $job['status'] !== 'uploading')
      pdf_import_json(['status' => (string) $job['status']]);

   $target = pdf_dir($id) . '/source.pdf';
   clearstatcache(true, $target);
   $size = is_file($target) ? (int) @filesize($target) : 0;
   if ($size <= 0)
      pdf_import_json(['error' => 'The upload is not finished. Resume it and try again.'], 409);
   if ($size !== filter_var($_POST['size'] ?? null, FILTER_VALIDATE_INT))
      pdf_import_json(['error' => 'The PDF is incomplete. Resume the upload.'], 409);
   $head = @file_get_contents($target, false, null, 0, 5);
   if (!is_string($head) || !str_starts_with($head, '%PDF-'))
      pdf_import_json(['error' => 'The uploaded file is not a readable PDF. Start a new upload.'], 400);
   $edit->prepare("UPDATE pdf_jobs SET status = 'queued' WHERE id = ? AND status = 'uploading'")->execute([$id]);
   pdf_import_json(['status' => 'queued']);
}

function pdf_import_post(): void
{
   $action = $_POST['action'] ?? null;
   if (!is_string($action) || !in_array($action, ['start', 'chunk', 'complete', 'retry', 'review'], true))
      pdf_import_json(['error' => 'Unknown import request.'], 400);
   if (!valid_recipe_token())
      pdf_import_json(['error' => 'Reload this page and try again.'], 403);
   if ($action === 'retry')
      pdf_import_retry();

   $edit = recipe_connection('recipes_edit');
   session_write_close();
   try {
      if ($action === 'review') {
         $job = pdf_import_job_id($_POST['job'] ?? null);
         $item = (int) ($_POST['item'] ?? 0);
         if (!$job || !$item) pdf_import_json(['error'=>'Invalid import.'], 400);
         $edit->prepare("UPDATE pdf_items p JOIN recipes r ON r.id=p.recipe
            SET r.import_pending=IF(p.status IN ('new','saved_new'),0,r.import_pending), p.status='reviewed'
            WHERE p.job=? AND p.id=? AND p.status IN ('new','saved_new','existing','saved')")
            ->execute([$job, $item]);
         header("Location: pdf-import.php?job=$job#item-$item", true, 303);
         exit;
      }
      match ($action) {
         'start' => pdf_import_start($edit),
         'chunk' => pdf_import_chunk($edit),
         default => pdf_import_complete($edit),
      };
   } catch (PDOException $error) {
      error_log('PDF import database error: ' . $error->getCode());
      pdf_import_json(['error' => 'The recipe database is unavailable. Try again.'], 503);
   } catch (InvalidArgumentException $error) {
      pdf_import_json(['error' => $error->getMessage()], 400);
   } catch (RuntimeException $error) {
      pdf_import_json(['error' => $error->getMessage()], 503);
   }
}

function pdf_import_status_json(): void
{
   global $dbh;
   $id = pdf_import_job_id($_GET['job'] ?? null);
   if (!$id)
      pdf_import_json(['error' => 'Unknown import.'], 400);
   session_write_close();
   $row = dbquery('SELECT status, pages, processed, message FROM pdf_jobs WHERE id = ?', $dbh, [$id])->fetch();
   if (!$row)
      pdf_import_json(['error' => 'This import is no longer available.'], 404);
   $target = pdf_dir($id) . '/source.pdf';
   $bytes = is_file($target) ? (int) @filesize($target) : 0;
   pdf_import_json([
      'status' => (string) $row['status'],
      'pages' => (int) $row['pages'],
      'processed' => (int) $row['processed'],
      'message' => (string) $row['message'],
      'bytes' => $bytes,
   ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST')
   pdf_import_post();
if (isset($_GET['json']))
   pdf_import_status_json();

$jobId = pdf_import_job_id($_GET['job'] ?? null);
$job = $jobId
   ? dbquery('SELECT id, filename, status, pages, processed, message, created_at FROM pdf_jobs WHERE id = ?', $dbh, [$jobId])->fetch()
   : null;
if ($jobId && !$job) {
   http_response_code(404);
   ui_start('PDF import', 'recipes', 'pdf-import.css');
   echo '<section class="panel"><h1>Import not found</h1>'
      . '<p class="notice">This import is no longer listed. <a href="pdf-import.php">See all imports</a> or start a new one.</p></section>';
   ui_end();
   exit;
}

if ($job) {
   $status = (string) $job['status'];
   $percent = pdf_import_percent($job);
   $items = dbquery('SELECT id, position, title, pages, recipe, status, message FROM pdf_items WHERE job = ? ORDER BY position', $dbh, [$jobId])->fetchAll();
   $after = (int) ($_GET['next'] ?? 0);
   if ($after && ($link = pdf_import_next($items, $after))) {
      header('Location: ' . $link, true, 303);
      exit;
   }
   $next = pdf_import_next($items);
   ui_start('PDF import', 'recipes', 'pdf-import.css');
   ?>
   <section id="pdf-job" class="panel" data-status="<?= h($status) ?>" data-job="<?= h($job['id']) ?>">
      <div class="page-heading">
         <h1><?= h($job['filename']) ?></h1>
         <span id="pdf-status" class="pdf-status pdf-status-<?= h($status) ?>"><?= h(pdf_import_status_label($status)) ?></span>
      </div>
      <p class="muted">Added <?= h($job['created_at']) ?> · <?php if ($items && !$next): ?>All reviewed<?php else: ?><a href="index.php?needs_review=1">Needs review</a><?php endif ?></p>
      <?php if ($status !== 'uploading'): ?>
      <div class="pdf-progress" id="pdf-progress"<?= $percent === null ? ' data-indeterminate' : '' ?>>
         <div class="pdf-progress-bar"<?= $percent !== null ? ' style="width: ' . $percent . '%"' : '' ?>></div>
      </div>
      <p id="pdf-progress-text"><?= h(pdf_import_status_text($job)) ?></p>
      <?php endif ?>
      <?php if ($status === 'failed' && trim((string) $job['message']) !== ''): ?>
      <p class="error"><?= h($job['message']) ?></p>
      <?php elseif ($status === 'done'): ?>
      <p><?= h($job['message']) ?></p>
      <?php endif ?>
      <div class="actions">
         <a class="button" href="pdf-import.php">Import another PDF</a>
         <a class="button" id="pdf-refresh" href="pdf-import.php?job=<?= h($job['id']) ?>">Refresh</a>
         <?php if ($status === 'failed'): ?>
         <form method="post" action="pdf-import.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="retry">
            <input type="hidden" name="job" value="<?= h($job['id']) ?>">
            <button class="button" type="submit">Retry import</button>
         </form>
         <?php endif ?>
      </div>
   </section>
   <?php if ($items): ?>
   <section id="pdf-results" class="panel">
       <h2>Extracted recipes (<?= count($items) ?>)</h2>
       <?php $counts = array_count_values(array_column($items, 'status')); ?>
       <p><strong><?= $counts['reviewed'] ?? 0 ?> of <?= count($items) ?> reviewed</strong> · <?= ($counts['saved'] ?? 0) + ($counts['saved_new'] ?? 0) ?> saved but not marked reviewed</p>
       <?php if ($next): ?>
       <p><a class="button primary" id="pdf-next" href="<?= h($next) ?>">Review next recipe</a></p>
       <?php endif ?>
       <p class="muted">Mark reviewed when you’re finished. This won’t apply any remaining suggestions.</p>
       <?php if (array_filter(array_column($items, 'recipe'))): ?>
       <p><a class="button" id="pdf-repair" href="repair.php?job=<?= h($jobId) ?>">Fill missing data</a></p>
       <?php endif ?>
       <div class="table-wrap">
      <table>
         <thead><tr><th>Title</th><th>Pages</th><th>Status</th><th>Open</th></tr></thead>
         <tbody>
         <?php foreach ($items as $item):
            $link = pdf_import_item_link($item);
            $title = trim((string) $item['title']);
         ?>
         <tr id="item-<?= (int) $item['id'] ?>" class="progress-<?= h($item['status']) ?>">
            <td><?= h($title !== '' ? $title : '(untitled)') ?><?php if (($note = pdf_import_item_note($item)) !== '' && !in_array($item['status'], ['saved','saved_new','reviewed'], true)): ?><br><small><?= h($note) ?></small><?php endif ?></td>
            <td><?= h($item['pages']) ?></td>
            <td><span class="pdf-status pdf-item-<?= h((string) $item['status']) ?>"><?= h(pdf_import_item_label((string) $item['status'])) ?></span></td>
            <td><?php if ($link): ?><a href="<?= h($link) ?>"><?= in_array($item['status'], ['existing','new','saved','saved_new'], true) ? 'Review changes' : 'Open' ?></a>
               <?php if ($item['recipe'] && in_array($item['status'], ['existing','new','saved','saved_new'], true)): ?>
                  <form method="post" action="pdf-import.php">
                     <?= csrf_field() ?>
                     <input type="hidden" name="job" value="<?= h($jobId) ?>">
                     <input type="hidden" name="item" value="<?= (int)$item['id'] ?>">
                     <button type="submit" name="action" value="review">Mark reviewed</button>
                  </form>
               <?php endif ?>
            <?php else: ?>Recipe deleted<?php endif ?></td>
         </tr>
         <?php endforeach ?>
         </tbody>
      </table>
      </div>
   </section>
   <?php elseif ($status === 'done'): ?>
   <section class="panel"><h2>Extracted recipes</h2><p class="muted">No recipe pages were found in this PDF.</p></section>
   <?php endif ?>
   <?php
   echo '<script src="pdf-import.js?v=' . filemtime(__DIR__ . '/pdf-import.js') . '" defer></script>';
   ui_end();
   exit;
}

$allImports = ($_GET['history'] ?? '') === 'all';
$jobs = dbquery('SELECT id, filename, status, pages, processed, message, created_at FROM pdf_jobs ORDER BY created_at DESC, id DESC'
   . ($allImports ? '' : ' LIMIT 21'), $dbh)->fetchAll();
$hasOlder = !$allImports && count($jobs) > 20;
if ($hasOlder) array_pop($jobs);
ui_start('PDF import', 'recipes', 'pdf-import.css');
?>
<section id="pdf-upload" class="panel">
   <h1>Import a recipe book PDF</h1>
   <p>Keep this page open until the upload finishes. You can then close the browser and return to Recent imports.</p>
   <p>New recipes are public and marked <strong>Needs review</strong>. Scanned pages stay private to your home network. Existing recipes won’t change without your approval.</p>
   <noscript><p class="error">The chunked upload needs JavaScript. Please enable it to import a PDF.</p></noscript>
   <form id="pdf-upload-form" method="post" action="pdf-import.php">
      <?= csrf_field() ?>
      <label class="field" for="pdf-file">Recipe book PDF
         <input type="file" id="pdf-file" accept="application/pdf,.pdf">
      </label>
      <div id="pdf-upload-progress" hidden>
         <div class="pdf-progress"><div class="pdf-progress-bar" id="pdf-upload-bar"></div></div>
         <p id="pdf-upload-text" class="muted"></p>
      </div>
      <p id="pdf-upload-status" role="status"></p>
      <div class="actions">
         <button class="primary" type="submit" id="pdf-upload-start">Upload PDF</button>
         <button type="button" id="pdf-upload-resume" hidden>Resume upload</button>
      </div>
   </form>
</section>
<section id="pdf-jobs" class="panel">
   <h2><?= $allImports ? 'All imports' : 'Recent imports' ?></h2>
   <?php if ($hasOlder) { ?>
      <a class="button" href="pdf-import.php?history=all#pdf-jobs">Show all imports</a>
   <?php } elseif ($allImports) { ?>
      <a class="button" href="pdf-import.php#pdf-jobs">Show recent imports</a>
   <?php } ?>
   <?php if (!$jobs): ?>
   <p class="muted">No imports yet.</p>
   <?php else: ?>
   <div class="table-wrap">
   <table>
      <thead><tr><th>File</th><th>Status</th><th>Progress</th><th>Added</th></tr></thead>
      <tbody>
      <?php foreach ($jobs as $row): ?>
      <tr>
         <td><a href="pdf-import.php?job=<?= h($row['id']) ?>"><?= h($row['filename']) ?></a><?php if ((string) $row['status'] === 'failed' && trim((string) $row['message']) !== ''): ?><br><small><?= h($row['message']) ?></small><?php endif ?></td>
         <td><span class="pdf-status pdf-status-<?= h((string) $row['status']) ?>"><?= h(pdf_import_status_label((string) $row['status'])) ?></span></td>
         <td><?= h(pdf_import_progress_text($row)) ?></td>
         <td><?= h($row['created_at']) ?></td>
      </tr>
      <?php endforeach ?>
      </tbody>
   </table>
   </div>
   <?php endif ?>
</section>
<script src="pdf-import.js?v=<?= filemtime(__DIR__ . '/pdf-import.js') ?>" defer></script>
<?php
ui_end();
