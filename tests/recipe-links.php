<?php
require __DIR__ . '/../recipe-links.php';
$graph = [7 => [8 => true, 9 => true], 8 => [21 => true]];
foreach ([[7, 7, true], [21, 7, true], [8, 7, true], [9, 8, false], [7, 21, false]] as [$parent, $target, $expected]) {
   if (recipe_link_would_loop($graph, [$parent => true], $target) !== $expected)
      throw new RuntimeException("Incorrect cycle decision for $parent → $target");
}
echo "Recipe link checks passed\n";
