<?php
require __DIR__ . '/../recipe-links.php';
$graph = [7 => [8 => true, 9 => true], 8 => [21 => true]];
foreach ([[7, 7, true], [21, 7, true], [8, 7, true], [9, 8, false], [7, 21, false]] as [$parent, $target, $expected]) {
   if (recipe_link_would_loop($graph, [$parent => true], $target) !== $expected)
      throw new RuntimeException("Incorrect cycle decision for $parent → $target");
}
echo "Recipe link checks passed\n";

$assumed = [
   '' => 'Assumed full batch',
   '(page 76)' => '(page 76) — Assumed full batch',
   'page 88' => 'page 88 — Assumed full batch',
   'p. 88' => 'p. 88 — Assumed full batch',
   ' p88 ' => 'p88 — Assumed full batch',
];
foreach ($assumed as $comment => $expected) {
   if (recipe_assumed_batch_comment($comment) !== $expected)
      throw new RuntimeException("Incorrect full-batch note for \"$comment\"");
}
foreach (['to taste', '2', '2 (page 76)', 'page two', 'see page 88', 'Assumed full batch'] as $comment) {
   if (recipe_assumed_batch_comment($comment) !== null)
      throw new RuntimeException("An explicit source note was treated as a missing measure: \"$comment\"");
}
echo "Assumed full-batch note checks passed\n";
