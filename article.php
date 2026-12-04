<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
$slug = is_string($_GET['slug'] ?? null) ? trim($_GET['slug']) : '';
if (!valid_article_slug($slug)) {
    http_response_code(404);
    page_start('Nie znaleziono artykułu');
    echo '<main><section class="panel"><h1>Nie znaleziono artykułu</h1><p>Sprawdź adres lub wróć do <a href="articles.php">listy artykułów</a>.</p></section></main>';
    page_end();
    exit;
}
$stmt = db()->prepare("SELECT a.title,a.summary,a.body,a.updated_at,c.name AS category_name
    FROM site_articles a LEFT JOIN article_categories c ON c.id=a.category_id
    WHERE a.slug=? AND a.status='published' LIMIT 1");
$stmt->execute([$slug]);
$article = $stmt->fetch();
if (!is_array($article)) {
    http_response_code(404);
    page_start('Nie znaleziono artykułu');
    echo '<main><section class="panel"><h1>Nie znaleziono artykułu</h1><p>Sprawdź adres lub wróć do <a href="articles.php">listy artykułów</a>.</p></section></main>';
    page_end();
    exit;
}
page_start((string) $article['title']);
?>
<main>
    <article>
        <section class="hero">
            <?php if ($article['category_name'] !== null): ?><span class="hero-kicker"><?= e($article['category_name']) ?></span><?php endif; ?>
            <h1><?= e($article['title']) ?></h1>
            <?php if ($article['summary'] !== null && $article['summary'] !== ''): ?><p><?= e($article['summary']) ?></p><?php endif; ?>
            <?php if ($article['updated_at'] !== null): ?><p class="muted">Aktualizacja: <?= e(utc_datetime($article['updated_at'])) ?></p><?php endif; ?>
        </section>
        <section class="panel article-content"><?= render_article_body((string) $article['body']) ?></section>
    </article>
    <p><a href="articles.php">← Wszystkie artykuły</a></p>
</main>
<?php page_end(); ?>
