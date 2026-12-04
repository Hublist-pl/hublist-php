<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
$page = site_page_content('about');
page_start((string) $page['title']);
?>
<main><?= $page['body_html'] ?></main>
<?php if (!site_cookie_consent_accepted() && (site_settings()['cookie_banner_enabled'] ?? '1') === '1'): ?>
    <section class="panel">
        <h2>Dostęp do serwisu</h2>
        <p>Bez akceptacji ciasteczek możesz przeglądać tę stronę. Aby przejść do pozostałych części Hublist.pl, wybierz „Akceptuję ciasteczka” w oknie zgody.</p>
    </section>
<?php endif; ?>
<?php page_end(); ?>
