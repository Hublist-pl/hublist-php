<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
$pdo = db();
$categorySlug = is_string($_GET['category'] ?? null) ? $_GET['category'] : '';
$page = filter_var(is_string($_GET['page'] ?? null) ? $_GET['page'] : '1', FILTER_VALIDATE_INT);
$page = $page === false ? 1 : max(1, $page);
$pageSize = 20;
$categories = $pdo->query('SELECT id,name,slug FROM article_categories ORDER BY sort_order,name,id')->fetchAll();
$category = null;
if ($categorySlug !== '') {
    $stmt = $pdo->prepare('SELECT id,name,slug FROM article_categories WHERE slug=?');
    $stmt->execute([$categorySlug]);
    $category = $stmt->fetch() ?: null;
    if ($category === null) {
        http_response_code(404);
        page_start('Nie znaleziono kategorii');
        echo '<main><section class="panel"><h1>Nie znaleziono kategorii</h1><p>Sprawdź adres lub wróć do <a href="articles.php">listy artykułów</a>.</p></section></main>';
        page_end();
        exit;
    }
}
$where = "status='published'";
$parameters = [];
if ($category !== null) {
    $where .= ' AND category_id=?';
    $parameters[] = (int) $category['id'];
}
$countStmt = $pdo->prepare('SELECT COUNT(*) FROM site_articles WHERE ' . $where);
$countStmt->execute($parameters);
$count = (int) $countStmt->fetchColumn();
$pages = max(1, (int) ceil($count / $pageSize));
$page = min($page, $pages);
$offset = ($page - 1) * $pageSize;
$stmt = $pdo->prepare("SELECT a.title,a.slug,a.summary,a.updated_at,c.name AS category_name,c.slug AS category_slug
    FROM site_articles a LEFT JOIN article_categories c ON c.id=a.category_id
    WHERE $where ORDER BY a.sort_order,a.updated_at DESC,a.id DESC LIMIT $pageSize OFFSET $offset");
$stmt->execute($parameters);
$articles = $stmt->fetchAll();
page_start($category === null ? 'Artykuły' : 'Artykuły: ' . $category['name']);
?>
<main>
    <section class="hero">
        <h1><?= $category === null ? 'Artykuły i informacje' : 'Kategoria: ' . e($category['name']) ?></h1>
        <p>Informacje i poradniki opublikowane przez administrację serwisu.</p>
    </section>
    <section class="panel">
        <nav class="actions" aria-label="Kategorie artykułów">
            <a class="button secondary" href="articles.php">Wszystkie artykuły</a>
            <?php foreach ($categories as $item): ?>
                <a class="button secondary" href="articles.php?category=<?= rawurlencode($item['slug']) ?>"><?= e($item['name']) ?></a>
            <?php endforeach; ?>
        </nav>
    </section>
    <?php if ($articles === []): ?>
        <section class="panel"><p class="empty"><?= $category === null ? 'Nie ma jeszcze opublikowanych artykułów.' : 'W tej kategorii nie ma jeszcze artykułów.' ?></p></section>
    <?php else: ?>
        <?php foreach ($articles as $article): ?>
            <article class="panel">
                <?php if ($article['category_name'] !== null): ?><p class="hero-kicker"><?= e($article['category_name']) ?></p><?php endif; ?>
                <h2><a href="article.php?slug=<?= rawurlencode($article['slug']) ?>"><?= e($article['title']) ?></a></h2>
                <?php if ($article['summary'] !== null && $article['summary'] !== ''): ?><p><?= e($article['summary']) ?></p><?php endif; ?>
                <p class="muted">Aktualizacja: <?= e(utc_datetime($article['updated_at'])) ?></p>
                <a class="button secondary" href="article.php?slug=<?= rawurlencode($article['slug']) ?>">Czytaj artykuł</a>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php if ($pages > 1): ?><nav class="pager" aria-label="Strony artykułów">
        <?php if ($page > 1): ?><a href="?<?= e(http_build_query(['category' => $categorySlug, 'page' => $page - 1])) ?>">← Nowsze</a><?php endif; ?>
        <span class="muted">Strona <?= $page ?> z <?= $pages ?></span>
        <?php if ($page < $pages): ?><a href="?<?= e(http_build_query(['category' => $categorySlug, 'page' => $page + 1])) ?>">Starsze →</a><?php endif; ?>
    </nav><?php endif; ?>
</main>
<?php page_end(); ?>
