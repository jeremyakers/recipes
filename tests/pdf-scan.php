<?php
require __DIR__ . '/../pdf-scan.php';
require_once __DIR__ . '/../pdf-common.php';
require_once __DIR__ . '/../recipe-duplicates.php';

function expect_scan($expected, $actual, string $label): void
{
   if ($expected !== $actual)
      throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

function titles_reply(array $titles, string $finish = 'stop'): string
{
   return json_encode(['choices' => [['finish_reason' => $finish, 'message' => ['content' => json_encode(['titles' => $titles])]]]]);
}

function expect_scan_error(callable $call, string $message): void
{
   try {
      $call();
   } catch (RuntimeException $error) {
      expect_scan($message, $error->getMessage(), 'safe scan error');
      return;
   }
   throw new RuntimeException('Expected the scan to fail.');
}

// Parser: valid replies, trimming and blank-title removal, and safe errors.
expect_scan([
   ['title' => 'Apple Pie', 'pages' => [2, 3]],
   ['title' => 'Berry Sauce', 'pages' => [3, 4]],
], pdf_groups([1 => [], 2 => ['Apple Pie'], 3 => ['Apple Pie', 'Berry Sauce'], 4 => ['Berry Sauce']]),
   'shared page can finish one recipe and begin another');
expect_scan(['Beef Stew', 'Beef Stew'], pdf_scan_titles(titles_reply(['Beef Stew', 'Beef Stew', ''])),
   'titles with a blank entry dropped');
expect_scan([], pdf_scan_titles(titles_reply([])), 'empty page');
expect_scan(['Green Salad'], pdf_scan_titles(titles_reply([' Green Salad '])), 'titles trimmed');
$replyJson = static fn($titles) => json_encode(['choices' => [['finish_reason' => 'stop',
   'message' => ['content' => json_encode(['titles' => $titles])]]]]);
foreach (['private response body', '{"choices":{}}', titles_reply(['Beef Stew'], 'length'),
   $replyJson((object) []), $replyJson('no'), $replyJson([5])] as $reply)
   expect_scan_error(static fn() => pdf_scan_titles($reply),
      'The recipe extraction service did not return valid recipe titles.');

// Fixture JPEG page.
$work = sys_get_temp_dir() . '/pdf-scan-test-' . getmypid();
if (!mkdir($work, 0770, true))
   throw new RuntimeException('Could not create the scan test directory.');
$cleanup = static function () use ($work): void {
   foreach (glob($work . '/*') ?: [] as $file)
      @unlink($file);
   @rmdir($work);
};
register_shutdown_function($cleanup);
$page = $work . '/page-1.jpg';
$image = imagecreatetruecolor(600, 800);
imagejpeg($image, $page, 90);
imagedestroy($image);

// Fixture HTTP server records requests and serves canned replies by path.
$router = $work . '/router.php';
$capture = $work . '/requests.log';
$reply = $work . '/reply.json';
file_put_contents($router, <<<'ROUTER'
<?php
file_put_contents(getenv('PDF_SCAN_CAPTURE'), file_get_contents('php://input') . "\n===\n", FILE_APPEND);
switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
   case '/fail':
      http_response_code(500);
      echo 'down';
      break;
   case '/broken':
      echo 'not json at all';
      break;
   default:
      echo file_get_contents(getenv('PDF_SCAN_REPLY'));
}
ROUTER);

$port = null;
$sock = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
for ($candidate = random_int(20000, 60000); $port === null; $candidate++) {
   if (@socket_bind($sock, '127.0.0.1', $candidate))
      $port = $candidate;
}
socket_close($sock);
$process = proc_open(['php', '-S', "127.0.0.1:$port", $router],
   [], $pipes, null, ['PDF_SCAN_CAPTURE' => $capture, 'PDF_SCAN_REPLY' => $reply]);
if (!is_resource($process))
   throw new RuntimeException('Could not start the fixture scan server.');
register_shutdown_function(static function () use ($process): void {
   proc_terminate($process);
   proc_close($process);
});
$connected = false;
for ($wait = 0; $wait < 50; $wait++) {
   $check = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1);
   if (is_resource($check)) {
      fclose($check);
      $connected = true;
      break;
   }
   usleep(100000);
}
if (!$connected)
   throw new RuntimeException('Could not connect to the fixture scan server.');
$endpoint = "http://127.0.0.1:$port";
$captured = static function () use ($capture): array {
   $requests = [];
   foreach (explode("\n===\n", (string) file_get_contents($capture)) as $body)
      if (trim($body) !== '')
         $requests[] = json_decode($body);
   return $requests;
};

$earlier = ['Cabbage Rolls'];
file_put_contents($reply, titles_reply(['Apple Pie', 'Beef Stew']));
expect_scan(['Apple Pie', 'Beef Stew'],
   pdf_scan_page($endpoint . '/ok', $page, $earlier), 'fixture page titles');
$request = $captured()[0];
expect_scan('qwen3.8-flash-next-nvfp4-sglang', $request->model, 'scan request model');
expect_scan(0, $request->temperature, 'scan request temperature');
expect_scan(false, $request->{'chat_template_kwargs'}->enable_thinking, 'scan request thinking');
expect_scan(['titles'], array_values((array) $request->{'response_format'}->{'json_schema'}->schema->required),
   'scan request required titles');
$user = $request->messages[1]->content;
expect_scan('Earlier recipe titles (JSON): ["Cabbage Rolls"]', $user[0]->text, 'earlier titles passed to the model');
expect_scan(true, str_starts_with($user[1]->{'image_url'}->url, 'data:image/jpeg;base64,'),
   'page sent as a JPEG data URL');

// Unrelated page: no titles, and the earlier titles still reach the model.
file_put_contents($reply, titles_reply([]));
expect_scan([], pdf_scan_page($endpoint . '/ok', $page, ['Apple Pie']), 'unrelated page returns no titles');
$request = $captured()[1];
expect_scan('Earlier recipe titles (JSON): ["Apple Pie"]', $request->messages[1]->content[0]->text,
   'earlier titles chained between pages');

expect_scan_error(static fn() => pdf_scan_page($endpoint . '/fail', $page, []),
   'Could not get a response from the recipe extraction service.');
expect_scan_error(static fn() => pdf_scan_page($endpoint . '/broken', $page, []),
   'The recipe extraction service did not return valid recipe titles.');
expect_scan_error(static fn() => pdf_scan_page($endpoint . '/ok', $work . '/missing.jpg', []),
   'Could not read the recipe page image.');
if (function_exists('curl_init'))
   expect_scan_error(static fn() => pdf_scan_page('file:///nonexistent', $page, []),
      'Could not get a response from the recipe extraction service.');
echo "Pdf scan tests passed: title lists, continuations, empty unrelated pages, safe errors.\n";

// Optional fixture pages against the real local endpoint:
// php tests/pdf-scan.php ENDPOINT page1.jpg [page2.jpg ...]
// Each page's detected titles feed the next page as previous titles.
if ($argc < 3)
   exit;
$endpoint = $argv[1];
$titles = [];
foreach (array_slice($argv, 2) as $path) {
   $titles = pdf_scan_page($endpoint, $path, $titles);
   echo basename($path) . ': ' . ($titles === [] ? '(unrelated or index page)'
      : implode(' | ', $titles)) . "\n";
}
