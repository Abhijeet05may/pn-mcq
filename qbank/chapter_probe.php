<?php

/**
 * Temporary. Delete after use.
 *
 * Answers one question: does the chapters list come back empty from
 * the database, or does it come back full and get lost on the way to
 * the screen? Everything after that depends on which.
 *
 * Open at: /pn-mcq/qbank/chapter_probe.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

header('Content-Type: text/plain; charset=utf-8');

echo "=== raw table ===\n";
$raw = Db::all('SELECT id, name, category, is_visible, sort_order FROM chapters ORDER BY id');
echo count($raw) . " row(s)\n";
foreach ($raw as $r) {
    // The brackets matter: a trailing space in a category looks like
    // nothing at all in phpMyAdmin and never matches a tab.
    printf(
        "  #%d  [%s]  category=[%s]  visible=%s\n",
        $r['id'],
        $r['name'],
        $r['category'],
        $r['is_visible']
    );
}

echo "\n=== categories the app knows ===\n";
foreach (Course::names() as $c) {
    echo "  [$c]\n";
}

echo "\n=== does each stored category match one of those? ===\n";
foreach ($raw as $r) {
    $hit = in_array($r['category'], Course::names(), true);
    printf("  #%d  %s\n", $r['id'], $hit ? 'yes' : 'NO — this chapter can never appear in a tab');
}

echo "\n=== Chapter::all() with no filter ===\n";
try {
    $all = Chapter::all();
    echo count($all) . " row(s)\n";
    foreach ($all as $r) {
        printf("  #%d  %s  (%s)\n", $r['id'], $r['name'], $r['category']);
    }
} catch (Throwable $e) {
    echo "THREW: " . $e->getMessage() . "\n";
}

echo "\n=== Chapter::all() per category ===\n";
foreach (Course::names() as $c) {
    try {
        $rows = Chapter::all($c);
        printf("  [%s] -> %d row(s)\n", $c, count($rows));
    } catch (Throwable $e) {
        printf("  [%s] -> THREW: %s\n", $c, $e->getMessage());
    }
}

echo "\n=== what the page would use ===\n";
$activeCategory = $_GET['category'] ?? Course::first();
echo "activeCategory = [$activeCategory]\n";
echo "is a course    = " . (Course::exists($activeCategory) ? 'yes' : 'no') . "\n";

echo "\n=== sql_mode ===\n";
// ONLY_FULL_GROUP_BY would make the grouped counts query fail rather
// than return an empty list, but it is worth ruling out.
echo Db::value('SELECT @@sql_mode') . "\n";

echo "\n=== who is signed in ===\n";
$u = Auth::user();
echo 'role = ' . ($u['role'] ?? 'none') . "\n";
