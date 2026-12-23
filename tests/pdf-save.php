<?php

// Focused checks for pdf_save_item (pdf-save.php).
//
// The test never touches the configured recipe book database. Point the
// standard RECIPES_DB_* settings at a scratch MySQL schema; every table used
// here is created as a TEMPORARY table on the test connection, so it is
// invisible to other sessions and disappears when the connection closes:
//
//   RECIPES_DB_NAME=<scratch> RECIPES_DB_USER=<user> RECIPES_DB_PASS=<pass> \
//     php tests/pdf-save.php

if (getenv('RECIPES_DB_NAME') === false && getenv('RECIPES_DB_USER') === false) {
   echo "tests/pdf-save.php: skipped. Point RECIPES_DB_NAME/USER/PASS at a scratch MySQL schema to run.\n";
   exit(0);
}

require __DIR__ . '/../pdf-save.php';

$dbh = recipe_connection('recipes_edit');

// The scratch schema must have the same shape the worker saves into.
$dbh->exec("CREATE TEMPORARY TABLE categories (
   id INT AUTO_INCREMENT PRIMARY KEY,
   name VARCHAR(255) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$dbh->exec("CREATE TEMPORARY TABLE units (
   id INT AUTO_INCREMENT PRIMARY KEY,
   sname VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$dbh->exec("CREATE TEMPORARY TABLE ingredients (
   id BIGINT AUTO_INCREMENT PRIMARY KEY,
   name VARCHAR(255) NOT NULL UNIQUE,
   `size` DOUBLE NOT NULL DEFAULT 0,
   cost DOUBLE NOT NULL DEFAULT 0,
   units INT NOT NULL DEFAULT 1,
   recipe INT NOT NULL DEFAULT 0,
   serving_size DOUBLE NOT NULL DEFAULT 0,
   calories DOUBLE NOT NULL DEFAULT 0,
   carbs DOUBLE NOT NULL DEFAULT 0,
   fat DOUBLE NOT NULL DEFAULT 0,
   protein DOUBLE NOT NULL DEFAULT 0,
   fiber DOUBLE NOT NULL DEFAULT 0,
   ounces_cup DOUBLE NOT NULL DEFAULT 0,
   cup_estimate VARCHAR(32) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$dbh->exec("CREATE TEMPORARY TABLE recipes (
   id BIGINT AUTO_INCREMENT PRIMARY KEY,
   name VARCHAR(255) NOT NULL UNIQUE,
   `time` DOUBLE NOT NULL DEFAULT 0,
   category INT NOT NULL DEFAULT 0,
   servings DOUBLE NOT NULL DEFAULT 0,
   calories DOUBLE NOT NULL DEFAULT 0,
   energy_density DOUBLE NOT NULL DEFAULT 0,
   carbs DOUBLE NOT NULL DEFAULT 0,
   fat DOUBLE NOT NULL DEFAULT 0,
   protein DOUBLE NOT NULL DEFAULT 0,
   fiber DOUBLE NOT NULL DEFAULT 0,
   instructions TEXT NOT NULL,
   import_pending TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$dbh->exec("CREATE TEMPORARY TABLE recipe_ingredients (
   recipe BIGINT NOT NULL,
   ingredient BIGINT NOT NULL,
   amount DOUBLE NOT NULL DEFAULT 0,
   unit INT NOT NULL DEFAULT 0,
   comment VARCHAR(255) NOT NULL DEFAULT '',
   pos INT NOT NULL DEFAULT 0,
   PRIMARY KEY (recipe, ingredient)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$dbh->exec("CREATE TEMPORARY TABLE recipe_photos (
   id CHAR(32) NOT NULL PRIMARY KEY,
   recipe BIGINT NOT NULL,
   mime VARCHAR(32) NOT NULL,
   image MEDIUMBLOB NOT NULL,
   caption VARCHAR(255) NOT NULL DEFAULT '',
   is_public TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB");
$dbh->exec("CREATE TEMPORARY TABLE pdf_jobs (
   id CHAR(32) NOT NULL PRIMARY KEY,
   filename VARCHAR(255) NOT NULL,
   status VARCHAR(20) NOT NULL DEFAULT 'uploading',
   pages INT NOT NULL DEFAULT 0,
   processed INT NOT NULL DEFAULT 0,
   message VARCHAR(500) NOT NULL DEFAULT '',
   created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB");
$dbh->exec("CREATE TEMPORARY TABLE pdf_items (
   id BIGINT AUTO_INCREMENT PRIMARY KEY,
   job CHAR(32) NOT NULL,
   position INT NOT NULL,
   title VARCHAR(255) NOT NULL,
   pages VARCHAR(255) NOT NULL,
   payload LONGTEXT NOT NULL,
   recipe BIGINT,
   status VARCHAR(20) NOT NULL,
   message VARCHAR(500) NOT NULL DEFAULT '',
   UNIQUE (job, position)
) ENGINE=InnoDB");

const PDF_TEST_JOB = '0123456789abcdef0123456789abcdef';

function pdf_test_expect(bool $condition, string $what): void
{
   if (!$condition)
      throw new RuntimeException($what);
}

function pdf_test_seed(PDO $dbh): void
{
   foreach (['pdf_items', 'pdf_jobs', 'recipe_photos', 'recipe_ingredients', 'recipes',
             'ingredients', 'categories', 'units'] as $table)
      $dbh->exec("DELETE FROM `$table`");
   $category = $dbh->prepare('INSERT INTO categories (id, name) VALUES (?, ?)');
   foreach ([1 => 'Soups', 2 => 'Salads', 3 => 'Test Category'] as $id => $name)
      $category->execute([$id, $name]);
   $unit = $dbh->prepare('INSERT INTO units (id, sname) VALUES (?, ?)');
   foreach ([1 => 'oz', 2 => 'g', 3 => 'tsp', 4 => 'tbs', 5 => 'cups', 6 => 'lbs', 7 => 'count'] as $id => $name)
      $unit->execute([$id, $name]);
   $ingredient = $dbh->prepare('INSERT INTO ingredients (id, name, `size`, cost, units, recipe,
      serving_size, calories, carbs, fat, protein, fiber, ounces_cup)
      VALUES (?, ?, 8, 4.25, 1, 0, 14, 100, 0, 11, 0, 0, 244)');
   $ingredient->execute([1, 'butter']);
   $ingredient->execute([2, 'salt']);
   $dbh->exec("INSERT INTO ingredients (id, name, recipe) VALUES (3, 'Berry Pie', 3)");
   $recipe = $dbh->prepare('INSERT INTO recipes (id, name, `time`, category, servings, calories,
      energy_density, carbs, fat, protein, fiber, instructions, import_pending)
      VALUES (?, ?, 30, ?, 4, 120, 2, 20, 8, 6, 2, ?, 0)');
   // The test category holds the most recipes, so a fallback that ignored the
   // exclusion would wrongly choose it.
   $saved = [
      1 => ['Chicken Noodle Soup', 1, '<p>Simmer the noodles.</p>'],
      2 => ['Vegetable Party Platter', 2, ''],
      3 => ['Berry Pie', 3, ''],
      4 => ['Berry  Pie', 3, ''],
      5 => ['Tomato Soup', 1, ''],
      6 => ['Minestrone', 1, ''],
      7 => ['Zesty Bread', 3, ''],
      8 => ['Sheet Pan Chicken', 3, ''],
   ];
   foreach ($saved as $id => $row)
      $recipe->execute([$id, $row[0], $row[1], $row[2]]);
   $link = $dbh->prepare('INSERT INTO recipe_ingredients (recipe, ingredient, amount, unit, comment, pos)
      VALUES (1, 1, 2, 4, \'\', 0)');
   $link->execute();
}

function pdf_test_item(PDO $dbh, string $job, int $position): ?array
{
   $query = $dbh->prepare('SELECT * FROM pdf_items WHERE job = ? AND position = ?');
   $query->execute([$job, $position]);
   return $query->fetch() ?: null;
}

function pdf_test_recipe(PDO $dbh, string $name): ?array
{
   $query = $dbh->prepare('SELECT * FROM recipes WHERE name = ?');
   $query->execute([$name]);
   return $query->fetch() ?: null;
}

function pdf_test_count(PDO $dbh, string $sql, array $params = []): int
{
   $query = $dbh->prepare($sql);
   $query->execute($params);
   return (int) $query->fetchColumn();
}

function pdf_test_lines(PDO $dbh, int $recipeId): array
{
   $query = $dbh->prepare('SELECT ri.amount, ri.unit, ri.comment, ri.pos, i.name,
      i.`size`, i.serving_size, i.calories, i.carbs, i.fat, i.protein, i.fiber, i.ounces_cup,
      i.cup_estimate
      FROM recipe_ingredients ri JOIN ingredients i ON i.id = ri.ingredient
      WHERE ri.recipe = ? ORDER BY ri.pos');
   $query->execute([$recipeId]);
   return array_column($query->fetchAll(), null, 'name');
}

function pdf_test_uncertain(PDO $dbh, string $job, int $position, array $pages, $draft, array $images,
   string $messagePart, string $what): array
{
   $before = pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipes');
   pdf_save_item($dbh, $job, $position, $pages, $draft, $images);
   $item = pdf_test_item($dbh, $job, $position);
   pdf_test_expect($item !== null, "$what: no pdf_items row was written.");
   pdf_test_expect((string) $item['status'] === 'uncertain', "$what: expected uncertain, got {$item['status']}.");
   pdf_test_expect($item['recipe'] === null, "$what: an uncertain item must not point at a recipe.");
   pdf_test_expect(str_contains((string) $item['message'], $messagePart),
      "$what: message does not explain the problem: {$item['message']}");
   pdf_test_expect(pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipes') === $before,
      "$what: an uncertain draft must not save a recipe.");
   return $item;
}

function pdf_test_expect_invalid(string $job, int $position, array $pages, array $images, string $what): void
{
   try {
      pdf_save_item($GLOBALS['dbh'], $job, $position, $pages, [], $images);
   } catch (InvalidArgumentException $error) {
      return;
   }
   throw new RuntimeException("$what: invalid arguments were accepted.");
}

// A fresh 8x8 JPEG fixture per call.
function pdf_test_jpeg(string $dir, string $name): string
{
   $image = imagecreate(8, 8);
   imagecolorallocate($image, 200, 120, 40);
   $path = "$dir/$name";
   imagejpeg($image, $path, 80);
   imagedestroy($image);
   return $path;
}

$dir = sys_get_temp_dir() . '/pdf-save-test-' . getmypid();
if (!is_dir($dir))
   mkdir($dir, 0770, true);

try {
   // 1. A credible new draft saves automatically: pending review, fallback
   //    category, safe instructions, lines and private source page photos.
   pdf_test_seed($dbh);
   $jpeg1 = pdf_test_jpeg($dir, 'page-3.jpg');
   $jpeg2 = pdf_test_jpeg($dir, 'page-4.jpg');
   $bytes1 = file_get_contents($jpeg1);
   $bytes2 = file_get_contents($jpeg2);
   $draft = [
      'name' => 'Lemon Chicken', 'category' => '', 'time' => '45', 'servings' => '4',
      'instructions' => '<p>Bake.</p><script>alert(1)</script><b>Brush with butter</b>',
      'calories' => '210', 'carbs' => '12', 'fat' => '', 'protein' => '8', 'fiber' => '', 'ed' => '',
      'lines' => [
         ['name' => 'butter', 'amount' => '2', 'unit' => 'tbs', 'comment' => 'melted', 'handwritten' => '',
            'nutrition' => ['serving_size' => '999', 'calories' => '999', 'size' => null,
               'fdcId' => 5, 'description' => 'Butter']],
         ['name' => 'lemon zest', 'amount' => '1', 'unit' => 'tbs', 'comment' => '', 'handwritten' => '1/2',
            'nutrition' => ['calories' => 5, 'ounces_cup' => 3.2, 'serving_size' => '', 'protein' => '0.2',
               'cup_estimate' => ' finely chopped ']],
         ['name' => 'salt', 'amount' => '', 'unit' => '', 'comment' => 'to taste'],
         ['name' => 'flour', 'amount' => '2', 'unit' => '', 'comment' => '',
            'nutrition' => ['calories' => 10, 'cup_estimate' => '2 cups chopped']],
         ['name' => 'Berry Pie', 'amount' => '', 'unit' => '', 'comment' => '(page 3)'],
      ],
   ];
   pdf_save_item($dbh, PDF_TEST_JOB, 2, [3, 4], $draft, [$jpeg1, $jpeg2]);
   $item = pdf_test_item($dbh, PDF_TEST_JOB, 2);
   pdf_test_expect($item !== null, 'case 1: no pdf_items row.');
   pdf_test_expect((string) $item['status'] === 'new', 'case 1: expected new status.');
   pdf_test_expect($item['title'] === 'Lemon Chicken', 'case 1: unexpected item title.');
   pdf_test_expect($item['pages'] === '3,4', 'case 1: unexpected item pages.');
   $recipeId = (int) $item['recipe'];
   pdf_test_expect($recipeId > 0, 'case 1: a saved new item must point at its recipe.');
   pdf_test_expect(str_contains((string) $item['message'], 'Saved under the category "Soups"'),
      'case 1: the category fallback was not reported: ' . $item['message']);
   $recipe = pdf_test_recipe($dbh, 'Lemon Chicken');
   pdf_test_expect($recipe !== null && (int) $recipe['id'] === $recipeId, 'case 1: the recipe was not saved.');
   pdf_test_expect((int) $recipe['category'] === 1, 'case 1: missing category must fall back to Soups, not Test Category.');
   pdf_test_expect((int) $recipe['import_pending'] === 1, 'case 1: an auto save must be pending review.');
   pdf_test_expect((float) $recipe['time'] === 45.0 && (float) $recipe['servings'] === 4.0
      && (float) $recipe['calories'] === 210.0 && (float) $recipe['carbs'] === 12.0
      && (float) $recipe['protein'] === 8.0 && (float) $recipe['fat'] === 0.0
      && (float) $recipe['fiber'] === 0.0 && (float) $recipe['energy_density'] === 0.0,
      'case 1: recipe numbers did not store as stated, with empty values as 0.');
   pdf_test_expect($recipe['instructions'] === '<p>Bake.</p>alert(1)<b>Brush with butter</b>',
      'case 1: instructions were not stored as safe HTML.');
   $lines = pdf_test_lines($dbh, $recipeId);
   pdf_test_expect(count($lines) === 5, 'case 1: expected five ingredient lines.');
   pdf_test_expect((float) $lines['butter']['amount'] === 2.0 && (int) $lines['butter']['unit'] === 4
      && $lines['butter']['comment'] === 'melted', 'case 1: the butter line was not saved as measured.');
   pdf_test_expect((float) $lines['butter']['serving_size'] === 14.0 && (float) $lines['butter']['calories'] === 100.0,
      'case 1: nutrition must not overwrite an existing ingredient.');
   pdf_test_expect((float) $lines['lemon zest']['amount'] === 1.0 && (int) $lines['lemon zest']['unit'] === 4,
      'case 1: the lemon zest line was not saved.');
   pdf_test_expect((float) $lines['lemon zest']['calories'] === 5.0 && (float) $lines['lemon zest']['ounces_cup'] === 3.2
      && (float) $lines['lemon zest']['protein'] === 0.2 && (float) $lines['lemon zest']['serving_size'] === 0.0
      && (float) $lines['lemon zest']['size'] === 0.0 && $lines['lemon zest']['cup_estimate'] === 'finely chopped',
      'case 1: new line nutrition and its source cut must pass through with missing values as 0.');
   pdf_test_expect((float) $lines['flour']['calories'] === 10.0 && $lines['flour']['cup_estimate'] === '',
      'case 1: invalid source cut metadata must be ignored without losing valid nutrition.');
   pdf_test_expect((float) $lines['salt']['amount'] === 0.0 && (int) $lines['salt']['unit'] === 7
      && $lines['salt']['comment'] === 'to taste', 'case 1: an unmeasured line must store as unmeasured.');
   pdf_test_expect((float) $lines['flour']['amount'] === 0.0 && (int) $lines['flour']['unit'] === 7
      && $lines['flour']['comment'] === '2', 'case 1: an amount without a supported unit must keep the quantity in the comment.');
   pdf_test_expect((float) $lines['Berry Pie']['amount'] === 1.0 && (int) $lines['Berry Pie']['unit'] === 7
      && $lines['Berry Pie']['comment'] === '(page 3) — Assumed full batch',
      'case 1: a linked recipe with no source measure must default to one full batch.');
   $photos = $dbh->prepare('SELECT mime, caption, is_public, image FROM recipe_photos WHERE recipe = ?');
   $photos->execute([$recipeId]);
   $stored = $photos->fetchAll();
   pdf_test_expect(count($stored) === 2, 'case 1: both source pages must be stored as photos.');
   $storedBytes = array_column($stored, 'image');
   sort($storedBytes);
   pdf_test_expect($storedBytes === [$bytes1, $bytes2], 'case 1: stored photos do not match the scanned pages.');
   foreach ($stored as $photo)
      pdf_test_expect($photo['mime'] === 'image/jpeg' && (int) $photo['is_public'] === 0 && $photo['caption'] === '',
         'case 1: scanned page photos must stay private and uncaptioned.');
   $payload = json_decode((string) $item['payload'], true);
   pdf_test_expect(is_array($payload) && count($payload['lines']) === 5, 'case 1: the draft payload was not stored.');
   pdf_test_expect($payload['lines'][0]['unit'] === 'tbs' && $payload['lines'][2]['unit'] === '',
      'case 1: the payload must keep the extracted unit names, not database ids.');
   pdf_test_expect($payload['lines'][4]['amount'] === '' && $payload['lines'][4]['unit'] === ''
      && $payload['lines'][4]['comment'] === '(page 3)',
      'case 1: the raw source payload must not gain an inferred measure or note.');
   pdf_test_expect($payload['lines'][1]['handwritten'] === '1/2', 'case 1: the handwritten note was lost from the payload.');
   pdf_test_expect($payload['lines'][0]['nutrition']['calories'] === '999'
      && $payload['lines'][1]['nutrition']['calories'] === 5, 'case 1: line nutrition was lost from the payload.');
   pdf_test_expect($payload['lines'][1]['nutrition']['cup_estimate'] === 'finely chopped'
      && !array_key_exists('cup_estimate', $payload['lines'][3]['nutrition']),
      'case 1: the normalized payload must keep valid source cuts and omit invalid ones.');

   // 2. Repeating the call is idempotent: nothing is saved or written twice.
   $before = pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipes');
   $photosBefore = pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipe_photos');
   pdf_save_item($dbh, PDF_TEST_JOB, 2, [3, 4], $draft, [$jpeg1, $jpeg2]);
   $item = pdf_test_item($dbh, PDF_TEST_JOB, 2);
   pdf_test_expect((int) $item['recipe'] === $recipeId && (string) $item['status'] === 'new',
      'case 2: a repeated call changed the saved result.');
   pdf_test_expect(pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipes') === $before
      && pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipe_photos') === $photosBefore,
      'case 2: a repeated call saved a recipe or photos again.');

   // 3. An exact title match is queued for review and the saved recipe is
   //    never written.
   pdf_test_seed($dbh);
   $storedRecipe = pdf_test_recipe($dbh, 'Chicken Noodle Soup');
   $linksBefore = pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipe_ingredients');
   $draft = ['name' => 'Chicken Noodle Soup', 'category' => 'Soups', 'servings' => '6',
      'instructions' => '<p>Changed.</p>', 'lines' => [['name' => 'noodles', 'amount' => '8', 'unit' => 'oz', 'comment' => '']]];
   pdf_save_item($dbh, PDF_TEST_JOB, 1, [1], $draft, []);
   $item = pdf_test_item($dbh, PDF_TEST_JOB, 1);
   pdf_test_expect($item !== null && (string) $item['status'] === 'existing' && (int) $item['recipe'] === 1,
      'case 3: an exact title match must be queued for review against the saved recipe.');
   pdf_test_expect(str_contains((string) $item['message'], 'Matches the saved recipe "Chicken Noodle Soup" (#1)'),
      'case 3: the match was not explained: ' . $item['message']);
   pdf_test_expect(pdf_test_recipe($dbh, 'Chicken Noodle Soup') === $storedRecipe,
      'case 3: a matched recipe must not be overwritten.');
   pdf_test_expect(pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipe_ingredients') === $linksBefore,
      'case 3: a matched recipe must not gain ingredient lines.');
   pdf_test_expect(pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipe_photos') === 0,
      'case 3: a matched recipe must not gain photos.');

   // 4. A folded title match (case and punctuation) counts as existing too.
   $draft = ['name' => 'chicken noodle soup', 'category' => '', 'lines' => [['name' => 'salt', 'amount' => '', 'unit' => '', 'comment' => '']]];
   pdf_save_item($dbh, PDF_TEST_JOB, 2, [2], $draft, []);
   $item = pdf_test_item($dbh, PDF_TEST_JOB, 2);
   pdf_test_expect($item !== null && (string) $item['status'] === 'existing' && (int) $item['recipe'] === 1,
      'case 4: a folded title match must count as existing.');

   // 5. Several exact matches are ambiguous and park for manual review.
   $draft = ['name' => 'Berry Pie', 'category' => '', 'lines' => [['name' => 'berries', 'amount' => '4', 'unit' => 'cups', 'comment' => '']]];
   $item = pdf_test_uncertain($dbh, PDF_TEST_JOB, 3, [5], $draft, [], 'matches several saved recipes',
      'case 5');
   pdf_test_expect(str_contains((string) $item['message'], '#3') && str_contains((string) $item['message'], '#4'),
      'case 5: the message must list both matching recipes.');

   // 6. A near (non-exact) title match is queued for review, not auto-saved.
   $draft = ['name' => 'Vegetable Party Plater', 'category' => '', 'lines' => [['name' => 'carrots', 'amount' => '4', 'unit' => 'count', 'comment' => '']]];
   pdf_save_item($dbh, PDF_TEST_JOB, 4, [6], $draft, []);
   $item = pdf_test_item($dbh, PDF_TEST_JOB, 4);
   pdf_test_expect($item !== null && (string) $item['status'] === 'existing' && (int) $item['recipe'] === 2,
      'case 6: a near title match must be queued for review against the candidate.');
   pdf_test_expect(str_contains((string) $item['message'], 'Possible match'),
      'case 6: a near match must say it is a possible match.');

   // 7-11. Drafts the recipe book cannot accept park as uncertain.
   pdf_test_seed($dbh);
   pdf_test_uncertain($dbh, PDF_TEST_JOB, 1, [1], ['name' => '', 'category' => '', 'lines' => []],
      [], 'no usable title', 'case 7 (missing title)');
   pdf_test_uncertain($dbh, PDF_TEST_JOB, 2, [1], ['name' => 'Cherry Cobbler', 'category' => '', 'lines' => []],
      [], 'no ingredient list', 'case 8 (no ingredients)');
   pdf_test_uncertain($dbh, PDF_TEST_JOB, 3, [1],
      ['name' => 'Cherry Cobbler', 'category' => '', 'servings' => 'about six', 'lines' => [['name' => 'cherries', 'amount' => '4', 'unit' => 'cups', 'comment' => '']]],
      [], 'servings', 'case 9 (non-numeric servings)');
   pdf_test_uncertain($dbh, PDF_TEST_JOB, 4, [1],
      ['name' => 'Cherry Cobbler', 'category' => '', 'lines' => [['name' => 'garlic', 'amount' => '2', 'unit' => 'clove', 'comment' => '']]],
      [], 'clove', 'case 10 (unknown unit)');
   pdf_test_uncertain($dbh, PDF_TEST_JOB, 5, [1],
      ['name' => 'Butter Bread', 'category' => '', 'lines' => [
         ['name' => 'butter', 'amount' => '2', 'unit' => 'tbs', 'comment' => ''],
         ['name' => ' butter ', 'amount' => '1', 'unit' => 'tbs', 'comment' => '']]],
      [], 'repeats an ingredient', 'case 11 (duplicate ingredients)');

   // 12. A draft category that is not in the recipe book falls back and reports.
   pdf_test_seed($dbh);
   $jpeg3 = pdf_test_jpeg($dir, 'page-9.jpg');
   $draft = ['name' => 'Cherry Cobbler', 'category' => 'Desserts', 'lines' => [['name' => 'cherries', 'amount' => '4', 'unit' => 'cups', 'comment' => '']]];
   pdf_save_item($dbh, PDF_TEST_JOB, 1, [9], $draft, [$jpeg3]);
   $item = pdf_test_item($dbh, PDF_TEST_JOB, 1);
   $recipe = pdf_test_recipe($dbh, 'Cherry Cobbler');
   pdf_test_expect($recipe !== null && (int) $recipe['category'] === 1, 'case 12: an unknown category must fall back to Soups.');
   pdf_test_expect(str_contains((string) $item['message'], '"Desserts" is not in the recipe book')
      && str_contains((string) $item['message'], 'Saved under the category "Soups"'),
      'case 12: the fallback was not reported: ' . $item['message']);

   // 13. The test category is never chosen for imported recipes.
   pdf_test_seed($dbh);
   $draft = ['name' => 'Berry Cobbler', 'category' => 'Test Category', 'lines' => [['name' => 'berries', 'amount' => '4', 'unit' => 'cups', 'comment' => '']]];
   pdf_save_item($dbh, PDF_TEST_JOB, 2, [9], $draft, []);
   $item = pdf_test_item($dbh, PDF_TEST_JOB, 2);
   $recipe = pdf_test_recipe($dbh, 'Berry Cobbler');
   pdf_test_expect($recipe !== null && (int) $recipe['category'] === 1, 'case 13: Test Category must never be used.');
   pdf_test_expect(str_contains((string) $item['message'], 'not usable')
      && str_contains((string) $item['message'], 'Saved under the category "Soups"'),
      'case 13: the fallback was not reported: ' . $item['message']);

   // 14. An unreadable page image fails loudly and saves nothing.
   $bad = "$dir/not-an-image.jpg";
   file_put_contents($bad, 'this is not a JPEG');
   $before = pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipes');
   $itemsBefore = pdf_test_count($dbh, 'SELECT COUNT(*) FROM pdf_items');
   $photosBefore = pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipe_photos');
   $draft = ['name' => 'Cherry Bread', 'category' => '', 'lines' => [['name' => 'cherries', 'amount' => '4', 'unit' => 'cups', 'comment' => '']]];
   $failed = false;
   try {
      pdf_save_item($dbh, PDF_TEST_JOB, 1, [9], $draft, [$bad]);
   } catch (RuntimeException $error) {
      $failed = true;
   }
   pdf_test_expect($failed, 'case 14: an unreadable page image must fail the item.');
   pdf_test_expect(pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipes') === $before
      && pdf_test_count($dbh, 'SELECT COUNT(*) FROM pdf_items') === $itemsBefore
      && pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipe_photos') === $photosBefore,
      'case 14: a failed save must roll back completely.');

   // 15. Bad call arguments are rejected up front.
   pdf_test_expect_invalid('nothex', 1, [1], [], 'case 15 (job id)');
   pdf_test_expect_invalid(PDF_TEST_JOB, 0, [1], [], 'case 15 (position)');
   pdf_test_expect_invalid(PDF_TEST_JOB, 1, ['3'], [], 'case 15 (pages)');
   pdf_test_expect_invalid(PDF_TEST_JOB, 1, [1], ['page-3.jpg'], 'case 15 (image path)');

   // 16. Finished rows are never reprocessed: a later draft cannot turn an
   //     already routed item into a second save.
   pdf_test_seed($dbh);
   $draft = ['name' => 'Chicken Noodle Soup', 'category' => '', 'lines' => [['name' => 'noodles', 'amount' => '8', 'unit' => 'oz', 'comment' => '']]];
   pdf_save_item($dbh, PDF_TEST_JOB, 1, [1], $draft, []);
   $item = pdf_test_item($dbh, PDF_TEST_JOB, 1);
   pdf_test_expect($item !== null && (string) $item['status'] === 'existing', 'case 16: the first result was not stored.');
   $draft = ['name' => 'Second Chicken Soup', 'category' => '', 'lines' => [['name' => 'noodles', 'amount' => '8', 'unit' => 'oz', 'comment' => '']]];
   pdf_save_item($dbh, PDF_TEST_JOB, 1, [1], $draft, []);
   $item = pdf_test_item($dbh, PDF_TEST_JOB, 1);
   pdf_test_expect((string) $item['status'] === 'existing' && (int) $item['recipe'] === 1,
      'case 16: a finished row was reprocessed.');
   pdf_test_expect(pdf_test_count($dbh, 'SELECT COUNT(*) FROM recipes') === 8,
      'case 16: reprocessing a finished row saved another recipe.');

   // 17. A later automatic link defaults eligible parent lines, without
   //     changing explicit source amounts, nonlinked rows, or a manual unknown
   //     saved after the ingredient was already linked.
   pdf_test_seed($dbh);
   $dbh->exec("INSERT INTO ingredients (id, name) VALUES (4, 'Zesty Bread'), (5, 'Unlinked')");
   $line = $dbh->prepare('INSERT INTO recipe_ingredients (recipe, ingredient, amount, unit, comment, pos)
      VALUES (?, ?, ?, ?, ?, 0)');
   $line->execute([2, 4, 0, 7, 'page 88']);
   $line->execute([5, 4, 0, 7, '2']);
   $line->execute([6, 5, 0, 7, '']);
   $dbh->beginTransaction();
   save_recipe_lines($dbh, 8, [['name' => 'Berry Pie', 'amount' => '', 'unit' => '',
      'comment' => '', 'unmeasured' => '1']]);
   $dbh->commit();
   $manual = pdf_test_lines($dbh, 8);
   pdf_test_expect((float) $manual['Berry Pie']['amount'] === 0.0 && $manual['Berry Pie']['comment'] === '',
      'case 17: an ordinary save must preserve a manual unknown amount on an already-linked ingredient.');
   $dbh->beginTransaction();
   recipe_links($dbh, 7);
   $dbh->commit();
   $linked = pdf_test_lines($dbh, 2);
   pdf_test_expect((float) $linked['Zesty Bread']['amount'] === 1.0 && (int) $linked['Zesty Bread']['unit'] === 7
      && $linked['Zesty Bread']['comment'] === 'page 88 — Assumed full batch',
      'case 17: creating a later link must default an eligible unknown amount to one full batch.');
   $explicit = pdf_test_lines($dbh, 5);
   pdf_test_expect((float) $explicit['Zesty Bread']['amount'] === 0.0 && $explicit['Zesty Bread']['comment'] === '2',
      'case 17: a later link must preserve an unsupported explicit source amount.');
   $unlinked = pdf_test_lines($dbh, 6);
   pdf_test_expect((float) $unlinked['Unlinked']['amount'] === 0.0 && $unlinked['Unlinked']['comment'] === '',
      'case 17: an unlinked ingredient must remain unknown.');

   // 18. Blank library completion stores a source cut, but never replaces an
   //     existing cup conversion or estimate.
   pdf_test_seed($dbh);
   $dbh->exec("INSERT INTO ingredients (id, name, ounces_cup, cup_estimate)
      VALUES (4, 'Carrots', 0, ''), (5, 'Parsnips', 120, 'diced'), (6, 'Celery', 4, '')");
   $dbh->beginTransaction();
   save_recipe_lines($dbh, 2, [
      ['name' => 'Carrots', 'amount' => '2', 'unit' => '5', 'comment' => '',
         'complete_existing' => '4', 'nutrition' => ['serving_size' => '50', 'calories' => '20',
            'ounces_cup' => '110', 'cup_estimate' => ' chopped ']],
      ['name' => 'Parsnips', 'amount' => '2', 'unit' => '5', 'comment' => '',
         'complete_existing' => '5', 'nutrition' => ['serving_size' => '60', 'calories' => '25',
            'ounces_cup' => '110', 'cup_estimate' => 'chopped']],
      ['name'=>'Celery', 'amount'=>'1', 'unit'=>'5', 'complete_existing'=>'6',
         'nutrition'=>['serving_size'=>'100', 'calories'=>'15', 'ounces_cup'=>'3', 'cup_estimate'=>'chopped']],
   ]);
   $dbh->commit();
   $completed = pdf_test_lines($dbh, 2);
   pdf_test_expect($completed['Celery']['cup_estimate'] === '' && (float)$completed['Celery']['ounces_cup'] === 4.0,
      'case 18: a manual weight must not be flagged as estimated.');
   pdf_test_expect((float) $completed['Carrots']['calories'] === 20.0
      && (float) $completed['Carrots']['ounces_cup'] === 110.0
      && $completed['Carrots']['cup_estimate'] === 'chopped',
      'case 18: blank completion must store a valid source cut.');
   pdf_test_expect((float) $completed['Parsnips']['calories'] === 25.0
      && (float) $completed['Parsnips']['ounces_cup'] === 120.0
      && $completed['Parsnips']['cup_estimate'] === 'diced',
      'case 18: blank completion must preserve existing conversions and estimates.');

   // New PDF recipes need a usable quantity; reopened proposals also need
   // both printed endpoints for comparison with the saved recipe text.
   pdf_test_seed($dbh);
   $range = ['min'=>'1/4', 'max'=>'1/3'];
   $draft = ['name'=>'Lemon dip', 'category'=>'Soups', 'servings'=>'4',
      'instructions'=>'Puree ¼ cup lemon juice with the remaining ingredients.',
      'lines'=>[['name'=>'lemon juice', 'unit'=>'cups', 'amount'=>'1/4',
         'comment'=>'Range: 1/4 to 1/3 cup', 'range'=>$range]]];
   pdf_save_item($dbh, PDF_TEST_JOB, 1, [1], $draft, [$jpeg1]);
   $item = pdf_test_item($dbh, PDF_TEST_JOB, 1);
   pdf_test_expect($item['status'] === 'new', 'A resolved range should auto-save.');
   $line = pdf_test_lines($dbh, (int)$item['recipe'])['lemon juice'];
   pdf_test_expect((float)$line['amount'] === 0.25 && (int)$line['unit'] === 5
      && $line['comment'] === 'Range: 1/4 to 1/3 cup', 'Keep the chosen quantity and source note.');
   pdf_test_expect(json_decode($item['payload'], true)['lines'][0]['range'] === $range,
      'Reopening the proposal needs the printed range, not just the chosen amount.');

   pdf_test_expect(pdf_save_draft(['full_text'=>true, 'lines'=>[]])['full_text'] ?? false, 'A complete scan must not be read again.');

   // Estimated weights fill blanks in the shared library, never a recorded weight.
   $dbh->exec("INSERT INTO ingredients (name, `size`, units, ounces_cup) VALUES ('no weight', 0, 0, 0), ('weighed', 12, 6, 5)");
   foreach (['no weight', 'weighed'] as $name) {
      $id = dbquery('SELECT id FROM ingredients WHERE name = ?', $dbh, [$name])->fetchColumn();
      recipe_line_weight($dbh, $id, ['size'=>'0.9', 'ounces_cup'=>'4', 'cup_estimate'=>'typical weight']);
      recipe_line_weight($dbh, $id, ['size'=>'x', 'ounces_cup'=>'-1']);
      $saved = dbquery('SELECT `size`, units, ounces_cup, cup_estimate FROM ingredients WHERE id = ?', $dbh, [$id])->fetch(PDO::FETCH_NUM);
      pdf_test_expect($saved == ($name === 'weighed' ? [12, 6, 5, ''] : [0.9, 1, 4, 'typical weight']), "Wrong stored weight for $name.");
   }
   echo "pdf_save_item checks passed\n";
} finally {
   foreach (glob("$dir/*") ?: [] as $file)
      @unlink($file);
   @rmdir($dir);
}
