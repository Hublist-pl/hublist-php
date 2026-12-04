<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
$page = site_page_content('cookies');
$cookieSettings = site_settings();
$cookieAnalyticsEnabled = ($cookieSettings['cookie_banner_enabled'] ?? '1') === '1'
    && ($cookieSettings['cookie_analytics_enabled'] ?? '1') === '1';
page_start((string) $page['title']);
?>
<main>
    <?= $page['body_html'] ?>
    <section class="panel">
        <h2 id="settings">Zmień wybór</h2>
        <p>Otwórz panel wyboru i wskaż, czy zezwalasz na opcjonalne statystyki odwiedzin.<?php if (!$cookieAnalyticsEnabled): ?> Administrator wyłączył obecnie opcjonalne statystyki.<?php endif; ?></p>
        <button type="button" id="open-cookie-settings">Otwórz ustawienia ciasteczek</button>
    </section>
</main>
<script>
    document.getElementById('open-cookie-settings').addEventListener('click', () => {
        const banner = document.getElementById('cookie-consent');
        if (banner) {
            banner.hidden = false;
            banner.scrollIntoView({behavior: 'smooth', block: 'end'});
        }
    });
</script>
<?php page_end(); ?>
