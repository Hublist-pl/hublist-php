<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
require __DIR__ . '/panel_guides.php';

$pdo = db();
$paths = ['/about.php', '/articles.php', '/hosting.php'];
foreach (array_keys(panel_guides()) as $slug) {
    $paths[] = '/article.php?slug=' . rawurlencode($slug);
}
foreach ($pdo->query("SELECT slug FROM article_categories ORDER BY id") as $category) {
    $paths[] = '/articles.php?category=' . rawurlencode($category['slug']);
}
foreach ($pdo->query("SELECT slug FROM site_articles WHERE status='published' ORDER BY id") as $article) {
    $paths[] = '/article.php?slug=' . rawurlencode($article['slug']);
}
foreach ($pdo->query("SELECT id FROM hubs WHERE status='approved' ORDER BY id") as $hub) {
    $paths[] = '/hub.php?id=' . (int) $hub['id'];
}

header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: public, max-age=3600');
echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', "\n";
foreach (array_unique($paths) as $path) {
    echo '  <url><loc>', htmlspecialchars(site_base_url() . $path, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
        '</loc></url>', "\n";
}
echo '</urlset>';