<?php
if (PHP_SAPI !== 'cli') {
   http_response_code(404);
   exit;
}
require_once __DIR__ . '/header.php';
session_write_close();
require_once __DIR__ . '/pdf-common.php';
require_once __DIR__ . '/recipe-duplicates.php';
require_once __DIR__ . '/recipe-lines.php';
require_once __DIR__ . '/recipe-photos.php';
require_once __DIR__ . '/ingredient-match.php';
require_once __DIR__ . '/recipe-preparations.php';
require_once __DIR__ . '/pdf-scan.php';
require_once __DIR__ . '/pdf-save.php';

function pdf_command(array $args): string
{
   $process = proc_open($args, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
   if (!is_resource($process))
      throw new RuntimeException('Could not start the PDF reader.');
   $output = stream_get_contents($pipes[1]);
   fclose($pipes[1]);
   if (proc_close($process) !== 0)
      throw new RuntimeException('Cannot read the PDF. Check for damage or password protection.');
   return $output;
}

function pdf_ingredients(PDO $db, array $draft, array $names): array
{
   if (!$draft['lines'] || !usda_catalog_available()) return $draft;
   $saved = $db->query('SELECT id,name,category,servings FROM recipes')->fetchAll();
   if (recipe_title_matches($draft['name'], $saved)) return $draft;
   $recipes = array_column($saved, 'name');
   $matches = match_recipe_ingredients($draft + ['usdaOnly' => false], $names, $recipes, 'preparation_catalog',
      static fn($request) => ingredient_match_qwen(recipe_import_endpoint(), $request), true,
      ingredient_match_item_grams($db));
   $used = [];
   foreach ($matches as $i => $match) {
      // Fill an unmeasured line with the quantity the instructions state.
      $measure = $draft['lines'][$i]['amount'] === '' ? $match['measure'] : null;
      if ($measure) {
         $draft['lines'][$i]['amount'] = $measure['amount'];
         $draft['lines'][$i]['unit'] = $measure['unit'];
         $note = implode(' — ', array_filter([$draft['lines'][$i]['comment'], $measure['note']]));
         if (mb_strlen($note) <= 255) $draft['lines'][$i]['comment'] = $note; // recipe_ingredients.comment
      }
      $name = $match['existing'] ?? $draft['lines'][$i]['name'];
      $key = recipe_extract_name_key($name);
      if (isset($used[$key])) continue;
      $used[$key] = true;
      if ($match['status'] === 'existing')
         $draft['lines'][$i]['name'] = $name;
      if ($match['status'] === 'matched' && $match['food']) {
         $draft['lines'][$i]['nutrition'] = $match['food'];
         $note = implode(' — ', array_filter([$draft['lines'][$i]['comment'], $match['food']['size_note'] ?? '',
            empty($match['food']['nutrition_estimate']) ? '' : 'Estimated nutrition']));
         if (mb_strlen($note) <= 255) $draft['lines'][$i]['comment'] = $note; // recipe_ingredients.comment
      }
   }
   return $draft;
}

function pdf_process(PDO $db, string $id): void
{
   $dir = pdf_dir($id);
   $source = "$dir/source.pdf";
   $info = pdf_command(['pdfinfo', $source]);
   if (!preg_match('/^Pages:\s+(\d+)/m', $info, $m) || !(int) $m[1])
      throw new RuntimeException('No readable pages were found.');
   $total = (int) $m[1];
   $progress = $db->prepare("UPDATE pdf_jobs SET status='running',pages=?,processed=?,message=? WHERE id=?");
   $pages = [];
   $endpoint = recipe_import_endpoint();
   for ($p = 1; $p <= $total; $p++) {
      $progress->execute([$total, $p - 1, "Reading page $p of $total", $id]);
      $checkpoint = "$dir/scan-$p.json";
      if (is_file($checkpoint)) {
         $pages[$p] = json_decode(file_get_contents($checkpoint), true, 512, JSON_THROW_ON_ERROR);
         continue;
      }
      pdf_command(['pdftoppm', '-f', (string)$p, '-l', (string)$p, '-singlefile', '-scale-to', '1900',
         '-jpeg', '-jpegopt', 'quality=88', $source, "$dir/page-$p"]);
      $pages[$p] = pdf_scan_page($endpoint, "$dir/page-$p.jpg", $pages[$p - 1] ?? []);
      $json = json_encode($pages[$p], JSON_THROW_ON_ERROR);
      if (file_put_contents("$checkpoint.tmp", $json) !== strlen($json) || !rename("$checkpoint.tmp", $checkpoint))
         throw new RuntimeException('Could not save page progress.');
   }
   $groups = pdf_groups($pages);
   $categories = $db->query('SELECT name FROM categories')->fetchAll(PDO::FETCH_COLUMN);
   $done = $db->prepare('SELECT position FROM pdf_items WHERE job=?');
   $done->execute([$id]);
   $positions = $done->fetchAll(PDO::FETCH_COLUMN);
   foreach ($groups as $i => $group) {
      $position = $i + 1;
      if (in_array($position, $positions)) continue;
      $progress->execute([$total, $total, "Processing recipe $position of " . count($groups), $id]);
      $paths = array_map(static fn($p) => "$dir/page-$p.jpg", $group['pages']);
      $images = array_map(static fn($path) => 'data:image/jpeg;base64,' . base64_encode(file_get_contents($path)), $paths);
      $names = $db->query('SELECT name FROM ingredients')->fetchAll(PDO::FETCH_COLUMN);
      $draft = extract_recipe($endpoint, 'Extract only the recipe with this title: ' . $group['title'], $images, $names, $categories);
      unset($images);
      $draft = pdf_ingredients($db, prepared_recipe($draft, $names), $names);
      pdf_save_item($db, $id, $position, $group['pages'], $draft, $paths);
   }
   $skipped = count(array_filter($pages, static fn($titles) => !$titles));
   $message = $groups ? count($groups) . " recipes processed. Pages without a recipe: $skipped." : 'No recipes identified.';
   $db->prepare("UPDATE pdf_jobs SET status='done',processed=pages,message=? WHERE id=?")->execute([$message, $id]);
   unlink($source);
}

if (!pdf_root() || !recipe_import_endpoint()) exit(1);
$db = recipe_connection('recipes_edit');
// The connection releases the lock on exit, including a crash or reboot.
if (!$db->query("SELECT GET_LOCK('recipes.pdf.worker', 0)")->fetchColumn()) exit;
$jobs = $db->query("SELECT id FROM pdf_jobs WHERE status IN ('queued','running') ORDER BY created_at")->fetchAll(PDO::FETCH_COLUMN);
foreach ($jobs as $id) {
   try {
      pdf_process($db, $id);
   } catch (Throwable $error) {
      if ($db->inTransaction()) $db->rollBack();
      error_log('PDF import ' . $id . ': ' . get_class($error) . ' ' . $error->getCode() . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
      $message = $error instanceof PDOException ? 'Could not save a recipe. Completed recipes are preserved.' :
         ($error instanceof RuntimeException ? $error->getMessage() : 'Import interrupted. Retry to resume.');
      $db->prepare("UPDATE pdf_jobs SET status='failed',message=? WHERE id=?")->execute([mb_substr($message, 0, 500), $id]);
   }
}
