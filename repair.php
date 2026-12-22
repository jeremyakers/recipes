<?php
require __DIR__ . '/header.php';
require_editor();

$job = $_GET['job'] ?? '';
if (!is_string($job) || ($job !== '' && !preg_match('/\A[0-9a-f]{32}\z/', $job))) {
   http_response_code(400);
   exit('Invalid PDF import.');
}
$back = $job === '' ? 'ingredients.php' : 'pdf-import.php?job=' . $job . '#pdf-results';
ui_start('Fill missing ingredient data', $job === '' ? 'ingredients' : 'recipes', 'repair.css');
?>
<section class="panel" id="ingredient-repair-preview" data-job="<?= h($job) ?>">
   <?= csrf_field() ?>
   <div class="page-heading">
      <h1>Fill missing ingredient data</h1>
      <a class="button" href="<?= h($back) ?>"><?= $job === '' ? 'Back to ingredients' : 'Back to PDF results' ?></a>
   </div>
   <p><?= $job === '' ? 'This checks ingredients across the whole library, regardless of your search filters.' : 'This checks only ingredients linked to recipes in this PDF import.' ?> Nothing is saved until you apply changes.</p>
   <p class="notice" id="repair-shared"><strong>Ingredients are shared.</strong> A change affects every recipe that uses that ingredient<?= $job === '' ? '.' : ', including recipes outside this import.' ?></p>
   <p>Saved nutrition stays unchanged. For those entries, only missing weights are suggested, using USDA records with similar nutrition per serving.</p>
   <noscript><p class="error">Enable JavaScript to preview and apply missing ingredient data.</p></noscript>
   <p id="repair-status" role="status" aria-atomic="true" tabindex="-1"></p>
   <p class="error" id="repair-error" role="alert" hidden></p>
   <button class="button" id="repair-rescan" type="button" hidden>Preview again</button>
</section>

<section class="panel" id="repair-confident" aria-labelledby="repair-confident-heading" hidden>
   <h2 id="repair-confident-heading">Confident changes (<span id="repair-confident-count">0</span>)</h2>
   <p id="repair-selection-help">Confident changes are selected by default. Uncheck any ingredient you want to leave unchanged.</p>
   <div class="actions">
      <button class="button primary" id="repair-apply" type="button" aria-describedby="repair-shared repair-selection-help" disabled>Apply all confident changes</button>
      <span id="repair-selected-count" role="status" aria-atomic="true"></span>
   </div>
   <ul class="repair-list" id="repair-proposals"></ul>
</section>

<section class="panel" id="repair-review" aria-labelledby="repair-review-heading" hidden>
   <h2 id="repair-review-heading">Needs manual review (<span id="repair-review-count">0</span>)</h2>
   <p>These ingredients won’t be changed by this tool. Open an ingredient to edit it, or <a href="link-recipes.php">review recipe links</a>.</p>
   <ul class="repair-list" id="repair-unresolved"></ul>
</section>
<script src="repair.js?v=<?= filemtime(__DIR__ . '/repair.js') ?>" defer></script>
<?php ui_end(); ?>
