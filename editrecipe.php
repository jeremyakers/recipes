<?php
require __DIR__.'/header.php';
require_editor();
require_once __DIR__.'/recipe-lines.php';
require_once __DIR__.'/recipe-photos.php';

$recipeid = filter_var($_POST['recipeid'] ?? $_GET['recipeid'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if (isset($_POST['new']))
   $recipeid = 0;

$recipeFields = [
   'name' => 'Name', 'time' => 'Time (minutes)', 'category' => 'Category', 'servings' => 'Servings',
   'calories' => 'Calories', 'energy_density' => 'Energy density (kcal/g)', 'carbs' => 'Carbs (g)',
   'fat' => 'Fat (g)', 'protein' => 'Protein (g)', 'fiber' => 'Fiber (g)', 'instructions' => 'Instructions',
];
$nutritionFields = array_slice($recipeFields, 4, 6, true);
$ingredientNutrition = [
   'serving_size' => 'Serving size (g)', 'calories' => 'Calories', 'carbs' => 'Carbs (g)',
   'fat' => 'Fat (g)', 'protein' => 'Protein (g)', 'fiber' => 'Fiber (g)',
   'ounces_cup' => 'Weight per cup (oz)', 'size' => 'Weight per item (oz)',
];
$recipe = array_fill_keys(array_keys($recipeFields), '');
$draftRows = [];
$snapshot = '';
$error = '';
$status = 200;
$stored = null;
$editingLines = isset($_POST['save'], $_POST['lines_present']);
$incompletePost = $editingLines && ($_POST['lines_complete'] ?? '') !== '1';

function editor_lines_snapshot(array $rows): string
{
   // Only hash editable data, in ingredient order, using consistent scalar types.
   return hash('sha256', serialize(array_map(static function ($row) {
      return array_map(static fn($field) => (string) ($row[$field] ?? ''), ['name', 'amount', 'unit', 'comment']);
   }, $rows)));
}

if ($recipeid) {
   $stored = dbquery('SELECT name, "time", category, servings, calories, energy_density, carbs, fat, protein, fiber, instructions FROM recipes WHERE id = ?', $dbh, [$recipeid])->fetch();
}

if ($recipeid === false || ($recipeid && !$stored)) {
   http_response_code(404);
   ui_start('Recipe not found', 'recipes');
   echo '<h1>Recipe not found</h1><p><a href="index.php">Back to recipes</a></p>';
   ui_end();
   exit;
}

// Scanned-PDF context. A proposal scanned into a new recipe stays in Needs
// review until the cook explicitly confirms it on a successful save; the save
// transaction below applies that confirmation.
$importPending = false;
$pdfItem = null;
$pdfReturn = null;
$pdfNotice = '';
$pdfItemId = filter_var($_GET['pdf_item'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$pdfAuto = ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST';
if ($recipeid || $pdfItemId !== false) {
   try {
      if ($recipeid) {
         $pending = $dbh->prepare('SELECT import_pending FROM recipes WHERE id = ?');
         $pending->execute([$recipeid]);
         $importPending = (int) ($pending->fetch()['import_pending'] ?? 0) === 1;
      }
      if ($pdfItemId !== false) {
         $found = $dbh->prepare('SELECT id, job, recipe, status FROM pdf_items WHERE id = ?');
         $found->execute([$pdfItemId]);
         $row = $found->fetch();
         // A proposal belongs to the recipe it links to; while the scan was
         // uncertain it links to no recipe and fills a new draft here. A
         // reviewed proposal is never offered as a draft again.
         $matchesRecipe = $row && $recipeid && (int) $row['recipe'] === $recipeid
            && in_array($row['status'], ['new', 'saved_new', 'existing', 'saved', 'uncertain'], true);
         $matchesDraft = $row && !$recipeid && $row['recipe'] === null && $row['status'] === 'uncertain';
         $pdfItem = $matchesRecipe || $matchesDraft ? $row : null;
         if ($pdfItem || ($row && $recipeid && (int) $row['recipe'] === $recipeid))
            $pdfReturn = $row;
         if (!$pdfItem)
            $pdfNotice = $row && $row['status'] === 'reviewed'
               ? 'This scanned recipe was already marked reviewed.'
               : 'This scanned recipe proposal could not be found. Open it again from the scan results.';
      }
      // Navigation is separate from loading a proposal. On older bookmarks
      // and pre-update save redirects, recover the last import for this recipe.
      if ($recipeid && !$pdfReturn) {
            $return = $dbh->prepare('SELECT id, job, status FROM pdf_items WHERE recipe = ?
            ORDER BY (id = ?) DESC, id DESC LIMIT 1');
         $return->execute([$recipeid, (int) ($_GET['pdf_return'] ?? 0)]);
         $pdfReturn = $return->fetch();
      }
   } catch (PDOException $exception) {
      // The scan tables may not be migrated yet; keep the editor working without them.
      $importPending = false;
      $pdfItem = null;
      if ($pdfItemId !== false)
         $pdfNotice = 'This scanned recipe could not be loaded. Please try again later.';
   }
}

$editorUrl = 'editrecipe.php' . ($recipeid ? '?recipeid=' . $recipeid : '');
if ($pdfItem)
   $editorUrl .= ($recipeid ? '&' : '?') . 'pdf_item=' . (int) $pdfItem['id'];
elseif ($pdfReturn)
   $editorUrl .= '&pdf_return=' . (int) $pdfReturn['id'];
if (isset($_POST['save'])) {
   $params = [];
   foreach ($recipeFields as $field => $label) {
      $value = $_POST[$field === 'energy_density' ? 'ed' : $field] ?? '';
      $recipe[$field] = is_string($value) ? $value : '';
      if (!is_string($value)) {
         $error = "Enter a valid value for $label.";
      } elseif ($field === 'name' && trim($value) === '') {
         $error = 'Enter a recipe name.';
      } elseif ($field !== 'name' && $field !== 'instructions') {
         $value = trim($value) === '' ? 0 : $value;
         if (!is_numeric($value))
            $error = "Enter a number for $label.";
      }
      $params[] = $value;
   }
   if ($editingLines) {
      $draftRows = is_array($_POST['lines'] ?? []) ? ($_POST['lines'] ?? []) : [];
      $snapshot = is_string($_POST['lines_snapshot'] ?? null) ? $_POST['lines_snapshot'] : '';
      if ($incompletePost)
         $error = 'Not all ingredient fields were received. Nothing was saved. Reopen the editor and use this partial draft as a reference.';
      elseif (!is_array($_POST['lines'] ?? []))
         $error = 'Invalid ingredient rows. Nothing was saved.';
   }
   if ($error === '') {
      try {
         $dbh->beginTransaction();
         if ($recipeid) {
            // Serialize saves and lock the current ingredient list before comparing a draft.
            $lock = $dbh->prepare('SELECT id FROM recipes WHERE id = ? FOR UPDATE');
            $lock->execute([$recipeid]);
            if (!$lock->fetch()) {
               $status = 409;
               throw new InvalidArgumentException('This recipe was deleted while you were editing. Nothing was saved.');
            }
            if ($editingLines) {
               $lock = $dbh->prepare('SELECT ingredient FROM recipe_ingredients WHERE recipe = ? FOR UPDATE');
               $lock->execute([$recipeid]);
               $lock->fetchAll();
               if ($snapshot !== editor_lines_snapshot(recipe_lines($dbh, $recipeid))) {
                  $status = 409;
                  throw new InvalidArgumentException('The saved ingredient list changed while you were editing. Nothing was saved. Open the saved recipe in a new tab to compare it with this draft.');
               }
            }
            $sql = 'UPDATE recipes SET name = ?, "time" = ?, category = ?, servings = ?, calories = ?, energy_density = ?, carbs = ?, fat = ?, protein = ?, fiber = ?, instructions = ? WHERE id = ?';
            $params[] = $recipeid;
         } else {
            $sql = 'INSERT INTO recipes (name, "time", category, servings, calories, energy_density, carbs, fat, protein, fiber, instructions) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
         }
         $dbh->prepare($sql)->execute($params);
         $savedId = $recipeid ?: (int) $dbh->lastInsertId();
         if ($editingLines)
            save_recipe_lines($dbh, $savedId, $draftRows);
         save_recipe_photos($dbh, $savedId);
         if ($recipeid) {
            if (($_POST['pdf_reviewed'] ?? '') === '1') {
               // An explicit Mark reviewed confirms the cook checked the scanned
               // recipe; an ordinary save leaves it in Needs review.
               $dbh->prepare('UPDATE recipes SET import_pending = 0 WHERE id = ? AND import_pending = 1')
                  ->execute([$recipeid]);
               if ($pdfReturn && ($pdfItem || isset($_GET['pdf_return']))) {
                  $dbh->prepare("UPDATE pdf_items SET status = 'reviewed' WHERE id = ? AND recipe = ?")
                     ->execute([$pdfReturn['id'], $recipeid]);
               }
               $dbh->prepare("UPDATE pdf_items SET status = 'reviewed' WHERE recipe = ? AND status IN ('new','saved_new')")
                  ->execute([$recipeid]);
            } elseif ($pdfReturn && ($pdfItem || isset($_GET['pdf_return']) || $importPending)) {
               $dbh->prepare("UPDATE pdf_items SET status = CASE WHEN status='new' THEN 'saved_new' ELSE 'saved' END
                  WHERE id=? AND recipe=? AND status IN ('new','existing','uncertain')")
                  ->execute([$pdfReturn['id'], $recipeid]);
            }
         } elseif ($pdfItem) {
            // An uncertain scan filled a new draft: link the item to the saved
            // recipe, and leave it pending for review unless the cook confirmed it.
            $status = ($_POST['pdf_reviewed'] ?? '') === '1' ? 'reviewed' : 'saved_new';
            $dbh->prepare('UPDATE pdf_items SET recipe = ?, status = ? WHERE id = ? AND recipe IS NULL AND status = ?')
               ->execute([$savedId, $status, $pdfItemId, $pdfItem['status']]);
            if ($status === 'saved_new')
               $dbh->prepare('UPDATE recipes SET import_pending = 1 WHERE id = ? AND import_pending = 0')
                  ->execute([$savedId]);
         }
         $dbh->commit();
         clear_recipe_photo_draft();
         $_SESSION['recipe_editor_saved'] = $savedId;
         $back = $pdfReturn ? '&pdf_return=' . (int) $pdfReturn['id'] : '';
         header('Location: editrecipe.php?recipeid=' . $savedId . $back, true, 303);
         exit;
      } catch (InvalidArgumentException $exception) {
         if ($dbh->inTransaction())
            $dbh->rollBack();
         $error = $exception->getMessage();
      } catch (PDOException $exception) {
         if ($dbh->inTransaction())
            $dbh->rollBack();
         error_log('Could not save recipe: ' . $exception->getCode());
         $duplicate = (int) ($exception->errorInfo[1] ?? 0) === 1062;
         $status = $duplicate ? 409 : 503;
         $error = $duplicate ? 'The recipe or ingredient name is already in use. Your draft was not saved.' : 'The recipe could not be saved. Your draft is still here; please try again.';
      }
   }
   if ($status === 200)
      $status = 422;
} else {
   if ($stored)
      $recipe = $stored;
   if (isset($_POST['delete'])) {
      if (!$recipeid || ($_POST['deleteconfirm'] ?? '') !== '2') {
         $status = 422;
         $error = 'Confirm deletion before deleting a recipe.';
      } else {
         try {
            $dbh->prepare('DELETE FROM recipes WHERE id = ?')->execute([$recipeid]);
            header('Location: index.php?deleted=1', true, 303);
            exit;
         } catch (PDOException $exception) {
            error_log('Could not delete recipe: ' . $exception->getCode());
            $inUse = (int) ($exception->errorInfo[1] ?? 0) === 1451;
            $status = $inUse ? 409 : 503;
            $error = $inUse ? 'This recipe is still in use. Remove its links before deleting it.' : 'The recipe could not be deleted. Please try again.';
         }
      }
   }
}

$saved = ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && $recipeid && ($_SESSION['recipe_editor_saved'] ?? null) === $recipeid;
if ($saved)
   unset($_SESSION['recipe_editor_saved']);
$canMark = $importPending || $pdfItem || ($pdfReturn && $pdfReturn['status'] === 'saved' && isset($_GET['pdf_return']));
$pdfLeft = 0;
if ($saved && $pdfReturn) {
   $left = $dbh->prepare("SELECT COUNT(*) FROM pdf_items WHERE job = ? AND id <> ? AND status <> 'reviewed'
      AND (recipe IS NOT NULL OR status = 'uncertain')");
   $left->execute([$pdfReturn['job'], $pdfReturn['id']]);
   $pdfLeft = (int) $left->fetchColumn();
}
$savedRows = $recipeid ? recipe_lines($dbh, $recipeid) : [];
if ($recipeid && !$editingLines) {
   $draftRows = $savedRows;
   $snapshot = editor_lines_snapshot($draftRows);
}
$unitData = dbquery('SELECT id, sname, multiplier, in_cup FROM units ORDER BY id', $dbh)->fetchAll();
$units = array_column($unitData, 'sname', 'id');
$ingredientData = estimate_ingredients($dbh);
$ingredientNames = array_column($ingredientData, 'name');
$ingredientsByName = [];
foreach ($ingredientData as $ingredient)
   $ingredientsByName[strtolower($ingredient['name'])] ??= $ingredient;
$scrollToIngredients = ($_POST['scrollto'] ?? $_GET['scrollto'] ?? '') === 'ingredient';
$usdaAvailable = usda_available();
$importAvailable = (bool) recipe_import_endpoint();
$matchingAvailable = $importAvailable && usda_catalog_available();
$reviewImport = $recipeid && ($_GET['review'] ?? '') === '1';

function editor_ingredient_row($index, $row, $units, $nutritionFields, $ingredientsByName, $usdaAvailable)
{
   $row = is_array($row) ? $row : [];
   $prefix = "lines[$index]";
   $value = static fn($key) => is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';
   $nutrition = is_array($row['nutrition'] ?? null) ? $row['nutrition'] : [];
   $name = trim($value('name'));
   $existing = $ingredientsByName[strtolower($name)] ?? null;
   $new = $name !== '' && !$existing;
   $blank = $existing && (int) $existing['recipe'] === 0
      && is_numeric($existing['serving_size']) && (float) $existing['serving_size'] <= 0;
   foreach (['calories', 'carbs', 'fat', 'protein', 'fiber'] as $field)
      $blank = $blank && is_numeric($existing[$field]) && (float) $existing[$field] === 0.0;
   $complete = $blank && $value('complete_existing') === (string) $existing['id'];
   $showNutrition = $new || $complete;
   $unit = $value('unit');
   $cupEstimate = $showNutrition ? ($nutrition['cup_estimate'] ?? '') : ($existing['cup_estimate'] ?? '');
   $cupEstimate = is_scalar($cupEstimate) ? trim((string) $cupEstimate) : '';
   $cupOunces = $complete && (float) ($existing['ounces_cup'] ?? 0) > 0 ? $existing['ounces_cup']
      : ($showNutrition ? ($nutrition['ounces_cup'] ?? '') : ($existing['ounces_cup'] ?? ''));
   $cupEstimateNote = $cupEstimate !== '' && is_numeric($cupOunces) && (float) $cupOunces > 0
      ? 'Estimated ' . round((float) $cupOunces * 28.349523125, 2) . ' g/cup from ' . $cupEstimate : '';
   $summary = array_filter([
      $name === '' ? '' : ($new ? 'New' : 'Existing'),
      $complete ? 'library update pending' : ($blank ? 'nutrition missing' : ''),
      $new && array_filter($nutrition, static fn($field) => is_scalar($field) && (string) $field !== '') ? 'nutrition entered' : '',
      $cupEstimateNote,
      $value('unmeasured') === '1' ? 'amount unknown' : '',
      trim($value('comment')) !== '' ? 'note added' : '',
   ]);
   ?>
   <div class="ingredient-row" data-ingredient-row data-usda-editor>
      <div class="ingredient-row-fields">
         <div class="field">
            <div class="actions">
               <label for="ingredient-name-<?= h($index) ?>" data-ingredient-name-label>Ingredient</label>
               <a<?php if ($existing) { ?> href="editingredient.php?ingredientid=<?= h($existing['id']) ?>&amp;estimate=1" aria-label="Edit <?= h($name) ?> in the ingredient library (new tab)"<?php } ?> data-edit-ingredient target="_blank" rel="noopener"<?= $existing ? '' : ' hidden' ?>>Edit ↗</a>
               <a<?php if ($existing && (int) $existing['recipe'] > 0) { ?> href="showrecipe.php?recipeid=<?= h($existing['recipe']) ?>" aria-label="View recipe for <?= h($name) ?> (new tab)"<?php } ?> data-view-recipe target="_blank" rel="noopener"<?= $existing && (int) $existing['recipe'] > 0 ? '' : ' hidden' ?>>View recipe ↗</a>
            </div>
            <input id="ingredient-name-<?= h($index) ?>" name="<?= $prefix ?>[name]" value="<?= h($value('name')) ?>" list="ingredient-options" autocomplete="off" data-ingredient-name data-usda-name>
         </div>
         <label class="field">Amount
             <input name="<?= $prefix ?>[amount]" value="<?= h($value('amount')) ?>" placeholder="1/2" data-ingredient-amount>
         </label>
         <label class="field">Unit
             <select name="<?= $prefix ?>[unit]" data-ingredient-unit>
               <option value="">Select</option>
               <?php if ($unit !== '' && !array_key_exists($unit, $units)) { ?>
                  <option value="<?= h($unit) ?>" selected>Unknown unit</option>
               <?php } ?>
               <?php foreach ($units as $id => $label) { ?>
                  <option value="<?= h($id) ?>"<?= (string) $id === $unit ? ' selected' : '' ?>><?= h($label) ?></option>
               <?php } ?>
            </select>
         </label>
       </div>
       <details class="ingredient-details"<?= $complete ? ' open' : '' ?>>
          <summary>Details <span class="muted" data-ingredient-summary><?= h($summary ? '— ' . implode(' · ', $summary) : '') ?></span></summary>
          <div class="ingredient-extra-fields">
             <label class="field">Note (optional)
                <input name="<?= $prefix ?>[comment]" value="<?= h($value('comment')) ?>" data-ingredient-comment>
             </label>
              <label class="ingredient-unmeasured">
                 <input type="checkbox" name="<?= $prefix ?>[unmeasured]" value="1" data-ingredient-unmeasured<?= $value('unmeasured') === '1' ? ' checked' : '' ?>>
                 Amount unknown
              </label>
             <button type="button" class="button" data-remove-ingredient hidden>Remove</button>
          </div>
          <p class="new-ingredient-note" data-new-ingredient><?= $name === '' ? '' : ($new ? 'New ingredient — saving this recipe will add it to your ingredient library.' : 'Existing ingredient — already in your ingredient library.') ?></p>
          <div data-complete-existing-option<?= $blank ? '' : ' hidden' ?>>
             <label class="ingredient-complete-existing">
                <input type="checkbox" name="<?= $prefix ?>[complete_existing]" value="<?= $blank ? h($existing['id']) : '' ?>" data-complete-existing aria-describedby="complete-existing-help-<?= $index ?>"<?= $blank ? '' : ' disabled' ?><?= $complete ? ' checked' : '' ?>>
                Add nutrition to the existing library entry
             </label>
             <p class="muted" id="complete-existing-help-<?= $index ?>">This updates the shared ingredient when you save, including for other recipes that use it. Enter a positive serving size and at least one nutrient, or clear the checkbox to leave the library entry unchanged.</p>
          </div>
          <?php foreach (['size', 'ounces_cup', 'cup_estimate'] as $field) { ?>
             <input type="hidden" name="<?= $prefix ?>[weight][<?= $field ?>]" value="<?= h(is_scalar($row['weight'][$field] ?? null) ? $row['weight'][$field] : '') ?>" data-library-weight="<?= $field ?>">
          <?php } ?>
          <fieldset class="ingredient-nutrition" data-new-nutrition<?= $showNutrition ? '' : ' hidden disabled' ?>>
              <legend>Nutrition per serving</legend>
              <p class="muted">Use the nutrition label per serving. Enter 0 for a nutrient the label lists as zero. Any nutrients left blank are saved as zero. For volume or count, include the weight per cup or item if it is missing.</p>
              <?php if ($usdaAvailable) { ?><div class="usda-lookup" data-usda></div><?php } ?>
              <input type="hidden" name="<?= $prefix ?>[nutrition][cup_estimate]" value="<?= h($cupEstimate) ?>" data-cup-estimate>
              <div class="grid">
                 <?php foreach ($nutritionFields as $field => $label) { ?>
                    <label class="field"><?php if ($field === 'size') { ?><span data-item-weight-label><?= h($label) ?></span><?php } else { echo h($label); } ?>
                       <input name="<?= $prefix ?>[nutrition][<?= h($field) ?>]" value="<?= h($showNutrition && is_scalar($nutrition[$field] ?? null) ? $nutrition[$field] : '') ?>" inputmode="decimal" data-ingredient-nutrient="<?= h($field) ?>">
                    </label>
                 <?php } ?>
              </div>
          </fieldset>
       </details>
   </div>
   <?php
}

http_response_code($status);
$title = $recipeid ? 'Edit recipe' : 'New recipe';
ui_start($title, 'recipes', 'recipe-editor.css');
?>
<div class="editor">
   <div class="page-heading">
      <h1><?= h($title) ?></h1>
      <div class="actions">
         <?php if ($pdfReturn) { ?>
            <a class="button primary" href="pdf-import.php?job=<?= h($pdfReturn['job']) ?>#item-<?= (int) $pdfReturn['id'] ?>">Back to PDF import</a>
         <?php } ?>
         <a href="#nutrition" class="button">Jump to nutrition</a>
         <a href="index.php" class="button">Back to recipes</a>
         <?php if ($recipeid) { ?>
            <a href="showrecipe.php?recipeid=<?= h($recipeid) ?>" class="button">View recipe</a>
         <?php } ?>
      </div>
   </div>
   <?php if ($saved && !$pdfReturn) { ?>
      <p class="notice" role="status">Recipe saved. <a href="editrecipe.php">Add another recipe</a></p>
   <?php } elseif ($saved) { $reviewed = $pdfReturn['status'] === 'reviewed'; $list = 'pdf-import.php?job=' . $pdfReturn['job']; ?>
      <div class="notice" role="status">
         <p><strong><?= $reviewed ? 'Recipe saved and marked reviewed.' : 'Recipe saved, but not marked reviewed yet.' ?></strong>
            <?php if (!$reviewed && $canMark) { ?>When you have finished checking it, tick “Mark reviewed” below and save again.<?php } ?>
            <?php if (!$pdfLeft) { ?><?= $reviewed ? 'This import is finished.' : 'It is the only recipe left to review in this import.' ?><?php } ?></p>
         <div class="actions">
            <?php if ($pdfLeft) { ?><a class="button primary" href="<?= h($list . '&next=' . (int) $pdfReturn['id']) ?>">Review next recipe</a><?php } ?>
            <a class="button" href="<?= h($list) ?>">Back to import list</a>
         </div>
      </div>
   <?php } ?>
   <?php if ($importPending) { ?>
      <p class="notice" role="status">Imported from PDF. Check the ingredients, directions and nutrition against the scanned pages below.</p>
   <?php } ?>
   <?php if ($pdfNotice !== '') { ?>
      <p class="notice" role="status"><?= h($pdfNotice) ?></p>
   <?php } ?>
   <?php if ($error !== '') { ?>
      <p class="error" role="alert"><?= h($error) ?><?php if ($incompletePost || ($status === 409 && isset($_POST['save']))) { ?>
         <a href="<?= h($editorUrl) ?>" target="_blank" rel="noopener">Open editor (new tab)</a>
      <?php } ?></p>
   <?php } ?>
   <?php if ($importAvailable) { ?>
      <details class="panel" id="import"<?= $reviewImport || ($_GET['import'] ?? '') === '1' ? ' open' : '' ?> data-has-recipe="<?= $recipeid ? '1' : '0' ?>" data-upload-limit="<?= (int) ini_get('max_file_uploads') ?>"<?= $pdfItem && $pdfAuto ? ' data-pdf-item="' . (int) $pdfItem['id'] . '"' : '' ?>>
         <summary>Import from text or photo</summary>
         <noscript><p>Enable JavaScript to import. You can still enter your recipe below.</p></noscript>
         <div id="recipe-import-controls" hidden>
            <label class="field" for="recipe-import-text">Recipe text or screenshot</label>
            <textarea id="recipe-import-text" rows="4" aria-describedby="recipe-import-help"></textarea>
            <p class="muted" id="recipe-import-help">Paste recipe text or a screenshot, or choose photos below. You can use both text and photos.</p>
            <div class="actions">
               <input type="file" id="recipe-import-image" accept="image/*" multiple hidden>
               <button type="button" class="button" id="recipe-import-choose" aria-describedby="recipe-import-photo-count">Choose photos</button>
               <span id="recipe-import-photo-count" class="muted" role="status">0 photos added</span>
               <button type="button" class="button" id="recipe-import-current" hidden>Use current instructions</button>
            </div>
            <ul id="recipe-import-attachments" aria-label="Photos added for reading" hidden></ul>
            <div class="actions">
               <label class="field">Import
                  <select id="recipe-import-mode">
                     <option value="ingredients"<?= $recipeid && !$reviewImport ? ' selected' : '' ?>>Ingredients only</option>
                     <option value="whole"<?= $recipeid ? '' : ' selected' ?>>Whole recipe (fill empty fields)</option>
                     <?php if ($recipeid) { ?><option value="review"<?= $reviewImport ? ' selected' : '' ?>>Review and complete</option><?php } ?>
                  </select>
               </label>
               <button type="button" class="button" id="recipe-import-start">Import to draft</button>
            </div>
            <div id="recipe-import-replace-option" hidden>
               <label><input type="checkbox" id="recipe-import-replace"> Replace existing instructions</label>
            </div>
            <p class="muted" id="recipe-import-photo-help">Tap Import to draft, then check the recipe and Photos below before tapping Save recipe. Attached photos are home only by default.</p>
            <p class="muted" id="recipe-review-photo-help" hidden>Choose which changes and photos to keep after review. Photos are private to your home network by default.</p>
            <p id="recipe-import-status" role="status"></p>
            <aside id="margin-notes" class="notice" hidden>
               <strong>Handwritten amounts spotted</strong>
               <p>The import uses the printed amounts. Check the pencil readings against your photo. To adjust a batch, use <a href="#batch-scale">Scale ingredients</a> below.</p>
               <ul></ul>
            </aside>
            <?php if ($recipeid) { ?>
               <section id="recipe-review" aria-labelledby="recipe-review-heading" hidden>
                  <h2 id="recipe-review-heading" tabindex="-1">Recipe review</h2>
                  <details id="review-current" open>
                     <summary></summary>
                     <ul></ul>
                  </details>
                  <p id="review-guide">Ticked changes are ready to use. Anything that would replace what you saved is left unticked for you to choose.</p>
                  <div class="actions" id="review-selection">
                     <button type="button" class="button" id="recipe-review-select-all">Select all</button>
                     <button type="button" class="button" id="recipe-review-select-none">Select none</button>
                  </div>
                  <div id="recipe-review-groups"></div>
                  <div class="actions recipe-review-apply">
                     <p id="review-conflict" role="alert" tabindex="-1"></p>
                     <?php if ($pdfItem) { ?><button type="button" class="button primary" id="recipe-review-save">Use these and save</button><?php } ?>
                     <button type="button" class="button<?= $pdfItem ? '' : ' primary' ?>" id="recipe-review-apply-selected">Apply to draft</button>
                  </div>
               </section>
            <?php } else { ?>
               <section id="recipe-duplicates" aria-labelledby="recipe-duplicates-heading" hidden>
                  <h2 id="recipe-duplicates-heading" tabindex="-1">Possible duplicate recipes</h2>
                  <p>Review a saved recipe in a new tab, or continue importing into this new draft.</p>
                  <ul id="recipe-duplicate-matches"></ul>
                  <label class="field" id="recipe-duplicate-rename" hidden>New recipe name
                     <input type="text" id="recipe-duplicate-name">
                     <small>Use a different name if you want to keep both recipes.</small>
                  </label>
                  <button type="button" class="button" id="recipe-duplicate-continue">Continue as new</button>
               </section>
            <?php } ?>
         </div>
      </details>
   <?php } ?>
   <form id="recipe-editor-form" method="post" enctype="multipart/form-data" action="<?= h($editorUrl) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="lines_present" value="1">
      <input type="hidden" name="save" value="1">
      <input type="hidden" name="recipeid" value="<?= h($recipeid) ?>">
      <input type="hidden" name="lines_snapshot" value="<?= h($snapshot) ?>">
      <section class="panel" aria-labelledby="recipe-basics-heading">
         <h2 id="recipe-basics-heading">Recipe details</h2>
         <div class="grid">
            <label class="field">Name
               <input name="name" id="name" value="<?= h($recipe['name']) ?>" required>
            </label>
            <label class="field">Category
                <select name="category"<?= $recipe['category'] !== '' ? ' data-category-set' : '' ?>><?php print_category_options($recipe['category']); ?></select>
            </label>
            <?php foreach (['servings', 'time'] as $field) { ?>
               <label class="field"><?= h($recipeFields[$field]) ?>
                  <input name="<?= h($field) ?>" value="<?= h($recipe[$field]) ?>" inputmode="decimal">
               </label>
            <?php } ?>
         </div>
      </section>

      <section class="panel" id="ingredients" aria-labelledby="recipe-ingredients-heading"<?= $scrollToIngredients ? ' data-scroll-to-ingredients' : '' ?>>
          <h2 id="recipe-ingredients-heading">Ingredients</h2>
          <details id="batch-scale" hidden>
             <summary>Scale ingredients</summary>
             <p class="muted">Choose one ingredient and set its new amount. Preview the same ratio for the other measured ingredients in your draft.</p>
             <div class="actions">
                <label class="field">Base ingredient<select id="batch-base"></select></label>
                <label class="field">New amount<input id="batch-target" type="text" placeholder="e.g. 4 or 1 1/2"></label>
                <button type="button" id="batch-preview">Preview amounts</button>
             </div>
             <p id="batch-status" role="status"></p>
             <div id="batch-results" hidden>
                <div id="batch-rows"></div>
                <p class="muted">Only checked quantities change. Review servings, instructions and nutrition separately before saving.</p>
                <button type="button" id="batch-apply">Apply checked amounts</button>
             </div>
          </details>
          <p class="muted">Choose a suggestion or type a new ingredient. Enter amounts such as 0.5, 1/2 or 1 1/2. Open Details for notes, unknown amounts, or nutrition.</p>
          <noscript><p class="muted">Enable JavaScript to add and remove ingredient rows or enter nutrition for a new ingredient.</p></noscript>
          <?php if ($matchingAvailable) { ?>
             <button type="button" class="button" id="match-ingredients" hidden>Match all ingredients</button>
             <p id="ingredient-match-status" role="status"></p>
             <section id="ingredient-match-review" aria-labelledby="ingredient-match-heading" hidden>
                <h3 id="ingredient-match-heading" tabindex="-1">Ingredient matches</h3>
                <p>Apply matches individually or together. For blank library entries, applying selects a shared update. <strong>Save recipe</strong> updates those ingredients for every recipe that uses them. Uncheck the update in Details to opt out.</p>
                <button type="button" class="button" id="ingredient-match-apply-all">Apply all confident matches</button>
                <ol id="ingredient-match-results"></ol>
             </section>
          <?php } ?>
         <datalist id="ingredient-options">
            <?php foreach ($ingredientNames as $name) { ?>
               <option value="<?= h($name) ?>"></option>
            <?php } ?>
         </datalist>
         <div id="ingredient-rows">
            <?php foreach (array_values($draftRows ?: [[]]) as $index => $row) {
                 editor_ingredient_row($index, $row, $units, $ingredientNutrition, $ingredientsByName, $usdaAvailable);
            } ?>
         </div>
         <template id="ingredient-row-template">
              <?php editor_ingredient_row('__index__', [], $units, $ingredientNutrition, $ingredientsByName, $usdaAvailable); ?>
         </template>
         <p id="ingredient-empty" class="muted" hidden>No ingredients in this draft.</p>
          <button type="button" class="button" id="add-ingredient" hidden>Add ingredient</button>
      </section>

      <section class="panel" id="nutrition" aria-labelledby="recipe-nutrition-heading">
         <h2 id="recipe-nutrition-heading">Nutrition per serving</h2>
         <div class="recipe-nutrition-layout">
            <div>
               <h3>Recipe values</h3>
               <div class="nutrition-pairs">
                  <?php foreach ($nutritionFields as $field => $label) { ?>
                     <label class="field"><?= h($label) ?>
                        <input name="<?= $field === 'energy_density' ? 'ed' : h($field) ?>" value="<?= h($recipe[$field]) ?>" inputmode="decimal" data-recipe-nutrient="<?= h($field) ?>">
                     </label>
                  <?php } ?>
               </div>
            </div>
            <div class="draft-estimates" id="draft-estimates" hidden>
               <h3>Draft estimates</h3>
               <dl class="nutrition-pairs calculated-nutrition">
                  <?php foreach ($nutritionFields as $field => $label) { ?>
                     <div><dt><?= h($label) ?></dt><dd data-draft-nutrient="<?= h($field) ?>">—</dd></div>
                  <?php } ?>
               </dl>
               <p class="muted" id="draft-estimate-status" role="status"></p>
               <div id="estimate-photos" hidden>
                  <strong>Check the source photos</strong>
                  <p class="muted">Tap a photo to open it full-size in a new tab.</p>
                  <div class="actions"></div>
               </div>
               <ul id="estimate-issues" hidden></ul>
               <button type="button" class="button" id="use-draft-estimates" aria-describedby="estimate-copy-help" disabled>Use estimates</button>
            </div>
         </div>
         <p class="muted" id="estimate-copy-help">Estimates replace the recipe values only when you choose to use them. Save to keep the changes.</p>
         <p id="use-calculated-status" role="status"></p>
      </section>

      <section class="panel" aria-labelledby="recipe-instructions-heading">
         <h2 id="recipe-instructions-heading">Instructions</h2>
         <label for="instructions" id="instructions-label">Instructions (HTML)</label>
         <textarea name="instructions" id="instructions" rows="10"><?= h($recipe['instructions']) ?></textarea>
         <div id="instructions-toolbar" class="actions" role="group" aria-label="Text formatting" hidden>
            <button type="button" class="button" data-command="bold">Bold</button>
            <button type="button" class="button" data-command="italic">Italic</button>
            <button type="button" class="button" data-command="insertUnorderedList">Bulleted list</button>
            <button type="button" class="button" data-command="insertOrderedList">Numbered list</button>
         </div>
         <div id="instructions-editor" role="textbox" aria-label="Instructions" aria-multiline="true" contenteditable="true" hidden><?= recipe_instructions($recipe['instructions'] ?? '') ?></div>
      </section>

       <?php recipe_scan_photo_order($dbh, $recipeid); ?>
       <?php render_recipe_photos($recipeid); ?>

       <section class="error ingredient-save-warning" id="ingredient-save-warning" aria-labelledby="ingredient-save-warning-heading" hidden>
          <h2 id="ingredient-save-warning-heading" tabindex="-1" aria-describedby="ingredient-save-warning-help">Some ingredients need more information</h2>
          <p id="ingredient-save-warning-help">Choose an ingredient below to edit it. If you save without these details, new ingredients will still be added to the library and nutrition estimates may be incomplete.</p>
          <ul id="ingredient-save-issues"></ul>
          <div class="actions">
             <?php if ($matchingAvailable) { ?><button type="button" id="ingredient-save-match">Match all ingredients</button><?php } ?>
             <button type="button" id="ingredient-save-anyway"<?= $incompletePost ? ' disabled' : '' ?>>Save anyway</button>
          </div>
       </section>
       <?php if (!$incompletePost) { ?><input type="hidden" name="lines_complete" value="1"><?php } ?>
      <div class="actions save-recipe">
         <button type="submit" class="button primary"<?= $incompletePost ? ' disabled' : '' ?>>Save recipe</button>
         <?php if ($canMark) { ?>
            <label id="pdf-review-confirm"><input type="checkbox" id="pdf-review-mark" name="pdf_reviewed" value="1"<?= ($_POST['pdf_reviewed'] ?? '') === '1' ? ' checked' : '' ?>> Mark reviewed</label>
         <?php } ?>
         <a href="#ingredients">Ingredients</a>
         <a href="#nutrition">Nutrition</a>
      </div>
   </form>

   <?php if ($recipeid) { ?>
      <section class="panel" id="saved-ingredient-totals" aria-labelledby="saved-nutrition-heading">
         <h2 id="saved-nutrition-heading">Calculated nutrition per serving</h2>
         <p class="muted">Based on saved ingredients and servings. For linked recipes with a stated serving volume, weight is estimated from calories and energy density.</p>
         <details>
            <summary>Saved ingredient costs and total weight</summary>
            <div class="table-wrap"><table>
               <thead><tr><th>Ingredient</th><th>Cost</th><th>Note</th></tr></thead>
               <tbody>
               <?php [$ounces, , $count, $calories, $carbs, $fat, $protein, $fiber, $missing] = print_ingredient_rows($recipeid, false, false, 0, true, 0); ?>
               </tbody>
            </table></div>
         </details>
         <?php
            $servings = (float) $stored['servings'];
            $perServing = $servings > 0
               ? [
                  'calories' => round($calories / $servings, 1), 'energy_density' => $ounces > 0 ? round($calories / ($ounces * 28.3495231), 2) : null,
                  'carbs' => round($carbs / $servings, 1), 'fat' => round($fat / $servings, 1),
                  'protein' => round($protein / $servings, 1), 'fiber' => round($fiber / $servings, 1),
               ] : [];
         ?>
         <?php if (!$count && !$missing) { ?>
            <p>Save ingredients above to see their nutrition and weight.</p>
         <?php } elseif (!$perServing) { ?>
            <p>Save a serving count above to see estimates per serving.</p>
         <?php } ?>
         <?php if ($missing) { ?>
             <p class="notice">Incomplete estimate. Check amount, serving size and weight for <?= h(implode(', ', array_unique($missing))) ?>. These totals cannot be copied to the recipe.</p>
         <?php } ?>
          <dl class="nutrition-pairs calculated-nutrition">
            <div><dt>Recipe weight</dt><dd><?= h(round($ounces, 1)) ?> oz</dd></div>
            <?php if ($servings > 0) { ?>
               <div><dt>Weight per serving</dt><dd><?= h(round($ounces * 28.3495231 / $servings, 1)) ?> g</dd></div>
            <?php } ?>
            <?php foreach ($nutritionFields as $field => $label) { ?>
               <div><dt><?= h($label) ?></dt><dd<?php if (!$missing && $count && isset($perServing[$field])) { ?> data-calculated-nutrient="<?= h($field) ?>"<?php } ?>><?= h($count && !$missing ? ($perServing[$field] ?? '—') : '—') ?></dd></div>
            <?php } ?>
         </dl>
         <?php if ($perServing && $count && !$missing) { ?>
             <button type="button" class="button" id="use-calculated-nutrition" aria-describedby="saved-estimate-status" hidden>Use saved estimates</button>
             <p class="muted" id="saved-estimate-status" hidden>Save changes to ingredients or servings before using these estimates.</p>
         <?php } ?>
      </section>
      <details class="panel">
         <summary>Delete recipe</summary>
         <form method="post" action="<?= h($editorUrl) ?>" id="recipe-delete-form">
            <?= csrf_field() ?>
            <input type="hidden" name="recipeid" value="<?= h($recipeid) ?>">
            <p>Deleting permanently removes this recipe.</p>
            <label class="actions"><input type="checkbox" name="deleteconfirm" value="2" required> Confirm permanent deletion</label>
            <button type="submit" name="delete" value="1" class="button danger">Delete recipe</button>
         </form>
      </details>
   <?php } ?>
</div>
<script type="application/json" id="recipe-estimate-data"><?= json_encode([
   'ingredients' => $ingredientData, 'units' => $unitData, 'savedRows' => $savedRows,
   'savedServings' => $stored['servings'] ?? null,
], JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?></script>
<script src="recipe-ingredient-key.js?v=<?= filemtime(__DIR__ . '/recipe-ingredient-key.js') ?>" defer></script>
<script src="recipe-scale.js" defer></script>
<?php if ($importAvailable && $recipeid) { ?>
<script src="recipe-text-changes.js?v=<?= filemtime(__DIR__ . '/recipe-text-changes.js') ?>" defer></script>
<script src="recipe-review.js?v=<?= filemtime(__DIR__ . '/recipe-review.js') ?>" defer></script>
<?php } ?>
<?php if ($matchingAvailable) { ?><script src="recipe-matches.js?v=<?= filemtime(__DIR__ . '/recipe-matches.js') ?>" defer></script><?php } ?>
<script src="recipe-editor.js?v=<?= filemtime(__DIR__ . '/recipe-editor.js') ?>" defer></script>
<script src="recipe-photos.js?v=<?= filemtime(__DIR__ . '/recipe-photos.js') ?>" defer></script>
<?php if ($usdaAvailable) { ?><script src="usda.js?v=<?= filemtime(__DIR__ . '/usda.js') ?>" defer></script><?php } ?>
<?php ui_end(); ?>
