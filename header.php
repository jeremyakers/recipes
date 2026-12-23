<?php
require_once __DIR__ . '/linked-nutrition.php';
// Tests load the functions below without a session or database.
if (defined('RECIPES_FUNCTIONS_ONLY'))
   return;
$db_config = [];
$app_config = [];
if (is_file(__DIR__ . '/config.local.php'))
   require __DIR__ . '/config.local.php';

session_name('recipes');
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax']);

// Apache supplies the client address through the site's PROXY protocol setup.
// Recheck it on each request: a device can leave the home network.
$address = $_SERVER['REMOTE_ADDR'] ?? '';
$can_edit = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
   && str_starts_with($address, '192.168.0.');

function db_env($names, $default = '')
{
   foreach ($names as $name) {
      $value = getenv($name);
      if ($value !== false && $value !== '')
         return $value;
      if (isset($_ENV[$name]) && $_ENV[$name] !== '')
         return $_ENV[$name];
      if (isset($_SERVER[$name]) && $_SERVER[$name] !== '')
         return $_SERVER[$name];
   }
   return $default;
}

function db_config_value($key, $env_names, $default = '')
{
   global $db_config;
   return isset($db_config[$key]) && $db_config[$key] !== ''
      ? $db_config[$key] : db_env($env_names, $default);
}

function app_config_value($key, $env_names = [], $default = '')
{
   global $app_config;
   return isset($app_config[$key]) && $app_config[$key] !== ''
      ? $app_config[$key] : db_env($env_names, $default);
}

function usda_api_key()
{
   return app_config_value('usda_api_key', ['RECIPES_USDA_API_KEY', 'USDA_API_KEY']);
}

function recipe_import_endpoint()
{
   return app_config_value('recipe_import_endpoint', ['RECIPES_QWEN_ENDPOINT']);
}

require_once __DIR__ . '/usda-catalog.php';

function recipe_db_settings($account)
{
   $username = db_config_value('username', ['RECIPES_DB_USER', 'DB_USER', 'DB_USERNAME', 'MYSQL_USER'], $account);
   $password = db_config_value('password', ['RECIPES_DB_PASS', 'DB_PASS', 'DB_PASSWORD', 'MYSQL_PASSWORD'], null);
   if ($account === 'recipes_edit') {
      $username = db_config_value('editor_username', ['RECIPES_DB_EDITOR_USER'], $username);
      $password = db_config_value('editor_password', ['RECIPES_DB_EDITOR_PASS'], $password);
   }
   $host = db_config_value('host', ['RECIPES_DB_HOST', 'DB_HOST', 'MYSQL_HOST'], 'localhost');
   $port = (int) db_config_value('port', ['RECIPES_DB_PORT', 'DB_PORT', 'MYSQL_PORT'], 3306);
   $database = db_config_value('database', ['RECIPES_DB_NAME', 'DB_NAME', 'DB_DATABASE', 'MYSQL_DATABASE'], 'recipes');
   return ["mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $username, $password];
}

function h($value)
{
   return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ui_start($title, $active, $extraCss = null)
{
   ?>
   <!doctype html>
   <html lang="en">
   <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title><?= h($title) ?> · Recipe book</title>
      <link rel="stylesheet" href="ui.css">
      <?php if (in_array($extraCss, ['recipe-editor.css', 'browse.css'], true)): ?>
         <link rel="stylesheet" href="recipe-photos.css">
      <?php endif ?>
      <?php if ($extraCss): ?><link rel="stylesheet" href="<?= h($extraCss) ?>?v=<?= filemtime(__DIR__ . '/' . $extraCss) ?>"><?php endif ?>
   </head>
   <body<?= in_array($extraCss, ['recipe-editor.css', 'ingredient.css'], true) && usda_catalog_available() && recipe_import_endpoint() ? ' data-qwen-usda' : '' ?>>
   <header class="masthead">
      <nav aria-label="Main">
         <a class="brand" href="index.php">
            <svg aria-hidden="true" width="28" height="28" viewBox="0 0 28 28" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round">
               <path d="M14 7Q9 3 2 5v17q7-2 12 2 5-4 12-2V5Q19 3 14 7v17"/>
               <path d="M6 10q2-1 5 1m-5 4q2-1 5 1m6-5q3-2 5-1m-5 6q3-2 5-1"/>
            </svg>
            <span>Recipe book</span>
         </a>
         <a href="index.php" <?= $active === 'recipes' ? 'aria-current="page"' : '' ?>>Recipes</a>
         <a href="ingredients.php" <?= $active === 'ingredients' ? 'aria-current="page"' : '' ?>>Ingredients</a>
      </nav>
   </header>
   <main>
   <?php
}

function ui_end()
{
   echo '</main></body></html>';
}

function recipe_instructions($html)
{
   // Preserve the old editor's basic formatting without emitting its attributes.
   $parts = preg_split('~(</?[a-z][^>]*>)~i', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE);
   $result = '';
   foreach ($parts as $i => $part) {
      if ($i % 2 === 0) {
         $result .= h(html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
      } elseif (preg_match('~^<(/?)(br|p|div|strong|b|em|i|u|ol|ul|li|h[1-6]|table|tbody|tr|td|th)(?:\s|/?>)~i', $part, $tag)) {
         $result .= '<' . $tag[1] . $tag[2] . '>';
      }
   }
   return count($parts) === 1 ? nl2br($result) : $result;
}

function csrf_field()
{
   $_SESSION['recipe_token'] ??= bin2hex(random_bytes(32));
   return '<input type="hidden" name="recipe_token" value="' . $_SESSION['recipe_token'] . '">';
}

function valid_recipe_token()
{
   $token = $_POST['recipe_token'] ?? null;
   return is_string($token) && isset($_SESSION['recipe_token']) && hash_equals($_SESSION['recipe_token'], $token);
}

function require_editor()
{
   global $can_edit, $dbh;
   if (!$can_edit) {
      http_response_code(403);
      exit('Editing is available only on the home network.');
   }
   if (isset($_POST['save']) || isset($_POST['delete']) || isset($_POST['addingredient'])
       || isset($_POST['remingredient']) || isset($_POST['update'])) {
      if (!valid_recipe_token()) {
         http_response_code(403);
         exit('Please reload the editor and try again.');
      }
      $dbh = recipe_connection('recipes_edit');
   }
}

function recipe_database_error(PDOException $error)
{
   error_log('Recipes database error: ' . $error->getCode());
   http_response_code(503);
   exit('Recipe search is temporarily unavailable. Please try again later.');
}

function recipe_connection($account)
{
   [$dsn, $username, $password] = recipe_db_settings($account);
   try {
      $dbh = new PDO($dsn, $username, $password, [
         PDO::ATTR_EMULATE_PREPARES => false,
         PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
         PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      ]);
      $dbh->exec("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@sql_mode, ''), 'ANSI_QUOTES')");
      return $dbh;
   } catch (PDOException $error) {
      recipe_database_error($error);
   }
}

$dbh = recipe_connection('recipes_web');
$mobile = preg_match('/mobile|android|iphone|ipod|blackberry|opera mini/i', $_SERVER['HTTP_USER_AGENT'] ?? '');
$formats = ['Wide', 'Mobile'];

function dbquery($query, $dbh, $params = [])
{
   try {
      $result = $dbh->prepare($query);
      $result->execute($params);
      return $result;
   } catch (PDOException $error) {
      if (($error->errorInfo[1] ?? null) === 1062) {
         http_response_code(409);
         exit('That name or ingredient is already in use. Go back and choose another.');
      }
      if (($error->errorInfo[1] ?? null) === 1451) {
         http_response_code(409);
         exit('This item is still in use. Remove its links before deleting it.');
      }
      recipe_database_error($error);
   }
}

function db_fetch_array($result)
{
   return $result->fetch();
}

   function print_format_options($format)
   {
      global $formats;
      if(!$format)
	 $format = "Mobile";

      while($value = current($formats))
      {
	 if($format == $value)
	    $selected = " SELECTED";
	 else
	    $selected = "";

	 echo "<OPTION$selected VALUE=\"$value\">$value";
	 next($formats);
      }
   }

   function print_weight_options()
   {
      $type = 'w';
      $unit = 2;
      print_unit_options($unit, $type);
   }

   function print_volume_options()
   {
      $unit = 6;
      $type = 'v';
      print_unit_options($unit, $type);
   }


   function print_unit_options($unit, $type)
   {
      global $dbh;
      if(!$unit)
	 $unit = 6;
      if(!empty($type))
         $where = "WHERE \"type\" = '$type'";
      else
	 $where = '';
      $result = dbquery("SELECT id, sname FROM units $where ORDER BY id", $dbh);
      while(($row = db_fetch_array($result)))
      {
	 $id = $row['id'];
	 $sname = h($row['sname']);
         if($unit == $id)
            $selected = " SELECTED";
         else
            $selected = "";

         echo "<OPTION$selected VALUE=\"$id\">$sname";
      }
   }

   function find_units_cup($unit)
   {
      global $dbh;
      $result = dbquery("SELECT in_cup FROM units WHERE id = ?", $dbh, [$unit]);
      $row = db_fetch_array($result);
      return $row['in_cup'];
   }

   function find_unit_mult($unit)
   {
      global $dbh;
      $result = dbquery("SELECT multiplier FROM units WHERE id = ?", $dbh, [$unit]);
      $row = db_fetch_array($result);
      return $row['multiplier'];
   }

   function find_count_mult($ingredient)
   {
      global $dbh;
      $result = dbquery('SELECT ("size" / units) count_mult FROM ingredients WHERE id = ?', $dbh, [$ingredient]);
      $row = db_fetch_array($result);
      return $row['count_mult'];
   }

   function find_ingredient_data($ingredient)
   {
      global $dbh;
      $query = "SELECT MAX(name) name, MAX(\"size\") \"size\", MAX(cost) cost, ingredients.recipe ingredients_recipe, SUM(amount) sum_amount FROM ingredients INNER JOIN recipe_ingredients ON recipe_ingredients.recipe = ingredients.recipe WHERE id = ? GROUP BY ingredients.recipe";
      $result = dbquery($query, $dbh, [$ingredient]);
      $row = db_fetch_array($result);
      return array($row['name'], $row['size'], $row['cost'], $row['ingredients_recipe'], $row['sum_amount']);
   }

   // These helpers only change how a finished recipe reads, never stored data.
   function recipe_fraction($amount): string
   {
      $amount = (float) $amount;
      $whole = (int) floor($amount + 0.006);
      $part = $amount - $whole;
      if ($whole && abs($part) <= 0.006)
         return (string) $whole;
      foreach (['1/16' => 1/16, '1/8' => 1/8, '1/4' => 1/4, '1/3' => 1/3, '3/8' => 3/8, '1/2' => 1/2,
                '5/8' => 5/8, '2/3' => 2/3, '3/4' => 3/4, '7/8' => 7/8] as $text => $value)
         if (abs($part - $value) <= 0.006)
            return ($whole ? "$whole " : '') . $text;
      return (string) round($amount, 2);
   }

   function recipe_number(string $text): float
   {
      $total = 0;
      foreach (preg_split('/\s+/', trim($text)) as $part) {
         [$top, $bottom] = explode('/', "$part/1");
         $total += (float) $bottom ? (float) $top / (float) $bottom : 0;
      }
      return $total;
   }

   function recipe_unit(string $unit, float $amount): string
   {
      return $amount <= 1.006 ? (['cups' => 'cup', 'lbs' => 'lb'][$unit] ?? $unit) : $unit;
   }

   // Returns [measure, comment, weight estimate notes] as plain text.
   function recipe_display_line(string $name, $amount, string $unit, string $comment, bool $scaled = false): array
   {
      $keep = $weights = [];
      $range = null;
      $pinch = false;
      foreach (preg_split('/\s*—\s*/u', $comment) as $part) {
         if (preg_match('/\AEstimated weight:\s*(.+)\z/is', $part, $match)) {
            $weights[] = $match[1];
            continue;
         }
         if (preg_match('~\ARange:\s*(\d[\d ./]*?) to (\d[\d ./]*?)(?:\s+[a-z]+)?\z~i', $part, $match)) {
            $range = [$match[1], $match[2]];
            continue;
         }
         if (strcasecmp($part, 'Estimated nutrition') === 0) {
            $weights[] = 'nutrition estimated, no matching USDA food';
            continue;
         }
         if (strcasecmp($part, 'Assumed full batch') === 0)
            continue;
         $part = trim(str_ireplace('(estimated at 1/16 tsp per pinch)', '', $part, $found));
         $pinch = $pinch || $found;
         // Drop words such as "minced" that the ingredient name already says.
         if (stripos($part, 'Substitute:') !== 0)
            $part = implode(', ', array_filter(preg_split('/,\s+/', $part), static fn($item) => trim($item) !== ''
               && !preg_match('/(?<![\w-])' . preg_quote(trim($item), '/') . '(?![\w-])/iu', $name)));
         if ($part !== '')
            $keep[] = $part;
      }
      $measure = trim(($unit === 'g' ? (string) round((float) $amount, 2) : recipe_fraction($amount))
         . ' ' . recipe_unit($unit, (float) $amount));
      if ($range && !$scaled && recipe_number($range[0]) <= $amount + 0.006
          && $amount <= recipe_number($range[1]) + 0.006)
         $measure = trim("$range[0] to $range[1] " . recipe_unit($unit, recipe_number($range[1])));
      $comment = implode(' — ', $keep);
      if ($unit === 'tsp' && abs($amount - 1/16) < 0.003
          && ($pinch || preg_match('/\A(?:(?:a|one|1) )?pinch\b/i', $comment))) {
         $measure = 'pinch';
         $comment = preg_replace('/\A(?:(?:a|one|1) )?pinch\b(?:\s+of\b)?[\s,;—-]*/iu', '', $comment);
      }
      return [$measure, $comment, $weights];
   }

   // Scan photos have random ids. Match them to the imported page images and
   // let CSS show them in page order, ahead of photos added by hand.
   function recipe_scan_photo_order($dbh, $recipeid): void
   {
      global $can_edit;
      require_once __DIR__ . '/pdf-common.php';
      try {
         $query = $dbh->prepare('SELECT job, pages FROM pdf_items WHERE recipe = ?');
         $query->execute([$recipeid]);
         $items = $query->fetchAll();
      } catch (PDOException $error) {
         return; // The scan tables may not be migrated yet.
      }
      if (!$items || pdf_root() === '')
         return;
      $order = [];
      foreach ($items as $item)
         foreach (array_map('intval', explode(',', $item['pages'])) as $page) {
            $file = pdf_dir($item['job']) . "/page-$page.jpg";
            if (is_file($file) && is_readable($file))
               $order[hash_file('sha256', $file)] = $page - 100000;
         }
      $css = '';
      foreach (recipe_photo_rows($dbh, $recipeid, $can_edit, true) as $photo)
         if (isset($order[$photo['digest']]))
            $css .= '.recipe-photo-gallery figure:has(a[href$="' . h($photo['id']) . '"]),.recipe-photo-list li[data-photo-id="'
               . h($photo['id']) . '"]{order:' . $order[$photo['digest']] . '}';
      if ($css !== '')
         echo "<style>$css</style>";
   }

   // Passing an array for $weights asks for the finished-page wording.
   function print_ingredient_rows($recipeid, $edit, $recur, $ounces, $full, $display, $parents = [], &$weights = null)
   {
      global $dbh, $can_edit;
      if (isset($parents[$recipeid]))
         return [0, 0, 0, 0, 0, 0, 0, 0, ['Nested recipe']];
      $parents[$recipeid] = true;
      $missing = [];
      $total_oz = 0;
      $total_cost = 0;
      $count = 0;
      $total_calories = $total_carbs = $total_fat = $total_protein = $total_fiber = 0;

      if($ounces > 0)
      {
	 $query = "SELECT SUM(ounces) amount FROM v_recipe_ingredients WHERE recipe = ? GROUP BY recipe";
         $result = dbquery($query, $dbh, [$recipeid]);
         if(!($row = db_fetch_array($result)))
            return [0, 0, 0, 0, 0, 0, 0, 0, ['Nested recipe']];
         $portion_mult = $row['amount'] > 0 ? $ounces / $row['amount'] : 1;
      }
      else
	 $portion_mult = 1;

      if($edit)
         $editblock = "<TD><B>--</B>";
      else
         $editblock = "";

      if($full)
         $commentblock = "<TD><B>--</B>";
      else
         $commentblock = "";



      # IF multiplier AND units.in_cup --> VOLUME
      # IF multiplier AND NOT units.in_cup --> WEIGHT
      # IF NOT multiplier AND NOT units.in_cup --> COUNT

      /*$query = "SELECT ingredient, ingredients.name, "
	 . "IF(multiplier, IF(units.in_cup, ((recipe_ingredients.amount / units.in_cup) * ingredients.ounces_cup), (recipe_ingredients.amount * multiplier)), (recipe_ingredients.amount * (ingredients.size / ingredients.units))) AS ounces, "
	 . "IF(multiplier, IF(units.in_cup, ((cost / size) * (recipe_ingredients.amount / units.in_cup) * ingredients.ounces_cup), (cost / size) * (recipe_ingredients.amount * multiplier)), (recipe_ingredients.amount * (cost / ingredients.units))) AS cost, "
	 . "sname, multiplier, ingredients.recipe, recipes.name, recipe_ingredients.comment, amount, "
	 . "ingredients.serving_size, ingredients.calories, ingredients.carbs, ingredients.fat, ingredients.protein, ingredients.fiber "
	 . "FROM ingredients, recipe_ingredients, units, recipes "
	 . "WHERE recipe_ingredients.recipe = $recipeid AND recipes.id = recipe_ingredients.recipe AND ingredients.id = recipe_ingredients.ingredient AND units.id = recipe_ingredients.unit "
	 . "ORDER BY ingredients.recipe, pos"; */
      $profiles = null;
      $query = "SELECT v.*, u.in_cup, i.cup_estimate, i.ounces_cup AS cup_weight FROM v_recipe_ingredients v JOIN recipe_ingredients ri
                ON ri.recipe = v.recipe AND ri.ingredient = v.ingredient
                JOIN ingredients i ON i.id = ri.ingredient
                JOIN units u ON u.id = ri.unit
                WHERE v.recipe = ? ORDER BY ri.pos, ri.ingredient";
      $result = dbquery($query, $dbh, [$recipeid]);
      while(($row = db_fetch_array($result)))
      {
	 $ingredient = $row['ingredient'];
	 $iname = h($row['name']);
	 $iamount = $row['ounces'];
	 $icost = $row['cost'];
	 $sname = h($row['sname']);
	 if($sname == "count")
	    $sname = "";
	 $mult = $row['multiplier'];
	 $recipe = $row['ingredient_recipe'];
	 $comment = h($row['comment']);
	 $amount = $row['amount'];
         $line = null;
         if (is_array($weights)) {
            $line = recipe_display_line($row['name'], $amount * $portion_mult,
               $row['sname'] === 'count' ? '' : $row['sname'], (string) $row['comment'], abs($portion_mult - 1) > 0.001);
            $comment = h($line[1]);
            foreach ($line[2] as $note)
               $weights[] = "$iname: " . h($note);
         }
	 $servsize = $row['serving_size'];
	 $calories = $row['calories'];
	 $carbs = $row['carbs'];
	 $fat = $row['fat'];
	 $protein = $row['protein'];
	 $fiber = $row['fiber'];

         if($edit)
	    $edittext = "<TD><FORM METHOD=\"POST\" ACTION=\"editrecipeingredients.php?recipeid=$recipeid\">" . csrf_field() . "<INPUT TYPE=\"HIDDEN\" NAME=\"recipeid\" VALUE=\"$recipeid\"><INPUT TYPE=\"HIDDEN\" NAME=\"ingredient\" VALUE=\"$ingredient\"><INPUT TYPE=\"SUBMIT\" NAME=\"remingredient\" VALUE=\"Remove\"></FORM>";
         else
            $edittext = "";
         if($full)
            $commenttext = "<TD>$comment";
         else
            $commenttext = "";

         if ((float) $amount === 0.0 && $row['sname'] === 'count') {
            $missing[] = $row['name'];
            ++$count;
            if ($recipe)
               $iname = "<a href=\"showrecipe.php?recipeid=$recipe\">$iname</a>";
            elseif ($can_edit)
               $iname = "<a href=\"editingredient.php?returnrecipe=$recipeid&amp;ingredientid=$ingredient\">$iname</a>";
            echo "<tr><td>$iname <span class=\"muted\">(amount unknown)</span>$edittext<td>—$commenttext";
            continue;
         }
         if ($recipe) {
            $profiles ??= linked_profiles($dbh);
            $profile = $profiles[$recipe] ?? null;
            $portions = $profile ? linked_portions($profile, $row, $portion_mult) : null;
            if ($portions !== null) {
               $mass = $profile['serving_size'] * $portions;
               $total_oz += $mass / 28.3495231;
               $total_calories += $profile['calories'] * $portions;
               $total_carbs += $profile['carbs'] * $portions;
               $total_fat += $profile['fat'] * $portions;
               $total_protein += $profile['protein'] * $portions;
               $total_fiber += $profile['fiber'] * $portions;
               $total_cost += $icost * $portion_mult;
               ++$count;
               $statistic = match ((int)$display) {
                  1 => round($mass / 28.3495231, 2),
                  2 => round($portions, 2),
                  3 => round($profile['calories'] * $portions, 1),
                  4 => round($profile['calories'] / $profile['serving_size'], 2),
                  default => '—',
               };
               if ($row['sname'] === 'count')
                  $sname = (float)$amount === 1.0 ? 'batch' : 'batches';
               $measure = $line === null ? "$amount $sname" : h(trim($line[0] . ($row['sname'] === 'count' ? " $sname" : '')));
               echo "<tr><td>$measure <a href=\"showrecipe.php?recipeid=$recipe\">$iname</a> (linked recipe)$edittext<td>$statistic$commenttext";
               continue;
            }
         }
	 if($recipe)
	 {
            $measure = $line === null ? "$amount $sname" : h($line[0]);
	    echo "<TR><TD>$measure <B><A HREF=\"showrecipe.php?recipeid=$recipe\">$iname:</A></B>$edittext<TD>--$commenttext\n";
            if (!$iamount) {
               $missing[] = $row['name'];
               ++$count;
               continue;
            }
	    list($ounces, $cost, $icount, $calories, $carbs, $fat, $protein, $fiber, $nestedMissing) = print_ingredient_rows($recipe, $edit, $ingredient, $iamount * $portion_mult, $full, $display, $parents, $weights);
	    $missing = array_merge($missing, $nestedMissing);
	    if (!$iamount || !$icount)
	       $missing[] = $row['name'];
	    $total_oz += $ounces;
	    $total_cost += $cost;
            $total_calories += $calories;
            $total_carbs += $carbs;
            $total_fat += $fat;
            $total_protein += $protein;
            $total_fiber += $fiber;
	    $count += $icount;
	 }
	 else
	 {
	    $amount = round($amount * $portion_mult, 2);
       $cost = round($icost * $portion_mult, 2);
	    $grams = ($iamount * $portion_mult) * 28.3495231;
	    $servings = $servsize > 0 ? $grams / $servsize : 0;
	    if ($servsize <= 0 || $grams <= 0)
	       $missing[] = $row['name'];
       $total_oz += ($iamount * $portion_mult);
	    $total_cost += ($icost * $portion_mult);
	    $total_calories += $calories * $servings;
	    $total_carbs += $carbs * $servings;
	    $total_fat += $fat * $servings;
	    $total_protein += $protein * $servings;
	    $total_fiber += $fiber * $servings;

       switch($display)
       {
       case 0:
          $statistic = '$' . $cost;
          break;
       case 1:
          $statistic = round($iamount * $portion_mult, 2);
          break;
       case 2:
          $statistic = round($servings, 2);
          break;
       case 3:
          $statistic = round($calories * $servings, 1);
          break;
       case 4:
          $statistic = $grams > 0 ? round(($calories * $servings) / $grams, 2) : '—';
          break;

       }
	    if (($display >= 2 && $servsize <= 0) || ($display >= 1 && $grams <= 0))
	       $statistic = '—';
	    if ($can_edit)
	       $iname = "<A HREF=\"editingredient.php?returnrecipe=$recipeid&amp;ingredientid=$ingredient\">$iname</A>";
            if ($row['in_cup'] > 0 && $row['cup_estimate'] && $row['cup_weight'] > 0) {
               $grams = round($row['cup_weight'] * 28.349523125, 2);
               if ($line === null)
                  $iname .= " <span class=\"muted\">(estimated $grams g/cup from " . h($row['cup_estimate']) . ')</span>';
               else
                  $weights[] = h($row['name']) . ": $grams g per cup, from " . h($row['cup_estimate']);
            }
            $measure = $line === null ? "$amount $sname" : h($line[0]);
	    echo "<TR><TD>$measure $iname$edittext<TD>$statistic$commenttext\n";
	    $count++;
	 }
      }
      if(!$recur && $count) {
         $metricTotal = match ((int) $display) {
            0 => is_array($weights) && !$total_cost ? '—' : '$' . number_format($total_cost, 2),
            1 => round($total_oz, 2),
            3 => !$missing ? round($total_calories, 1) : '—',
            4 => !$missing && $total_oz > 0 ? round($total_calories / ($total_oz * 28.3495231), 2) : '—',
            default => '—',
         };
         echo "<tr><td><strong>Whole recipe</strong>$editblock<td><strong>$metricTotal</strong>$commentblock";
      }

      return [$total_oz, $total_cost, $count, $total_calories, $total_carbs, $total_fat, $total_protein, $total_fiber, $missing];
   }

   function print_display_options($display)
   {
      $display_options = array("Cost", "Ounces", "Servings", "Calories", "kcal/g");
      $val = 0;

      while($value = current($display_options))
      {
         if($display == $val)
            $selected = " SELECTED";
         else
            $selected = "";

         echo "<OPTION VALUE='$val'$selected>$value";
         $val++;
         next($display_options);
      }

   }

   function print_ingredients($recipeid, $edit, $full, $display = 0)
   {
      global $dbh;
      $editheader = $edit ? '<th>Remove</th>' : '';
      echo '<form class="actions metric" method="post"><input type="hidden" name="recipeid" value="' . h($recipeid) . '"><label>Show <select name="idisplay">';
      print_display_options($display);
      echo '</select></label><button type="submit" name="update_display">Update</button></form>';
      $metric = ['Cost', 'Ounces', 'Servings', 'Calories', 'kcal/g'][$display] ?? 'Cost';
      echo "<table><tr><th>Ingredient</th>$editheader<th>$metric</th>";
      if($full)
	 echo "<TH>Comment";
      $weights = [];
      $totals = print_ingredient_rows($recipeid, $edit, false, 0, $full, $display, [], $weights);
      [$total_oz, $total_cost, , , , , , , $missing] = $totals;
      echo "</TABLE>";
      if ($missing) {
         echo '<p class="notice">Ingredient totals are incomplete. Check amount, serving size and weight for: '
            . h(implode(', ', array_unique($missing))) . '.</p>';
      }
      if ($weights)
         echo '<details class="weight-notes"><summary>What was estimated</summary><ul><li>'
            . implode('</li><li>', array_unique($weights)) . '</li></ul></details>';
      if ($total_oz > 0) {
         echo '<p class="muted">' . round($total_oz, 1) . ' oz';
         if ($total_cost > 0) {
            echo ' · $' . number_format($total_cost, 2) . ' total';
            if (round($total_cost / $total_oz, 3) > 0)
               echo ' · $' . round($total_cost / $total_oz, 3) . ' per ounce';
         }
         echo '</p>';
      }
      return $totals;
   }


   function print_category_options($category)
   {
      global $dbh;
      $result = dbquery("SELECT id, name FROM categories ORDER BY id", $dbh);
      while($row = db_fetch_array($result))
      {
         $id = $row['id'];
         $name = h($row['name']);
         if($category == $id)
            $selected = " SELECTED";
         else
            $selected = "";
         echo "<OPTION$selected VALUE=\"$id\">$name";
      }
   }

   function print_ingredient_options($ingredients)
   {
      global $dbh;
      $count=0;
      $result = dbquery("SELECT id, name FROM ingredients ORDER BY name", $dbh);
      while($row = db_fetch_array($result))
      {
	 $id = $row['id'];
	 $name = h($row['name']);
         if(in_array($id, $ingredients))
            $selected = " SELECTED";
         else
            $selected = "";
         echo "<OPTION$selected VALUE=\"$id\">$name";
         $count++;
      }
   }

   function print_recipe_options($recipe)
   {
      global $dbh;
      $result = dbquery("SELECT id, name FROM recipes ORDER BY name", $dbh);
      while($row = db_fetch_array($result))
      {
	 $id = $row['id'];
	 $name = h($row['name']);
         if($recipe == $id)
            $selected = " SELECTED";
         else
            $selected = "";
         echo "<OPTION$selected VALUE=\"$id\">$name";
      }
   }
?>
