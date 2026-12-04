<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
$page = site_page_content('privacy');
page_start((string) $page['title']);
?>
<main><?= $page['body_html'] ?></main>
<?php page_end(); ?>
