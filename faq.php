<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
$pdo = db();
$page = site_page_content('faq');
$categoryStmt = $pdo->prepare('SELECT id FROM article_categories WHERE slug=? LIMIT 1');
$categoryStmt->execute(['faq']);
$categoryId = $categoryStmt->fetchColumn();
if ($categoryId === false) {
    throw new RuntimeException('Nie znaleziono kategorii FAQ w bazie treści.');
}
$articleStmt = $pdo->prepare("SELECT title,body FROM site_articles
    WHERE category_id=? AND status='published' ORDER BY sort_order,title,id");
$articleStmt->execute([(int) $categoryId]);
$faqArticles = $articleStmt->fetchAll();
page_start((string) $page['title']);
?>
<main>
    <?= $page['body_html'] ?>
    <?php if ($faqArticles === []): ?>
        <section class="panel"><p class="empty">Nie ma jeszcze opublikowanych odpowiedzi.</p></section>
    <?php else: ?>
        <?php foreach ($faqArticles as $article): ?>
            <section class="panel">
                <h2><?= e($article['title']) ?></h2>
                <?= render_article_body((string) $article['body']) ?>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>
</main>
<?php page_end(); ?>
