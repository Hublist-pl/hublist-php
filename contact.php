<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
$contact = public_admin_contact(db());
page_start('Kontakt');
?>
<main>
    <section class="hero">
        <h1>Kontakt</h1>
        <p>Skontaktuj się z administratorem lub odwiedź oficjalne profile Hublist.pl.</p>
    </section>
    <?php if ($contact === null): ?>
        <section class="panel"><p class="empty">Dane kontaktowe nie zostały jeszcze opublikowane.</p></section>
    <?php else: ?>
        <section class="panel">
            <h2><?= e($contact['public_name']) ?></h2>
            <?php if (trim((string) ($contact['public_bio'] ?? '')) !== ''): ?>
                <p><?= nl2br(e($contact['public_bio'])) ?></p>
            <?php endif; ?>
            <?php if ((int) $contact['show_email'] === 1 && filter_var($contact['public_email'], FILTER_VALIDATE_EMAIL)): ?>
                <p><strong>E-mail:</strong> <a href="mailto:<?= e($contact['public_email']) ?>"><?= e($contact['public_email']) ?></a></p>
            <?php endif; ?>
            <?php if ((int) $contact['show_gadu_gadu'] === 1 && preg_match('/^\d{1,20}$/', (string) $contact['public_gadu_gadu'])): ?>
                <p><strong>Gadu-Gadu:</strong> <span><?= e($contact['public_gadu_gadu']) ?></span></p>
            <?php endif; ?>
            <?php if ($contact['links'] !== []): ?>
                <h3>Strony i media społecznościowe</h3>
                <ul>
                    <?php foreach ($contact['links'] as $link): ?>
                        <li><a href="<?= e($link['url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($link['label']) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ((int) $contact['show_email'] !== 1 && (int) $contact['show_gadu_gadu'] !== 1 && $contact['links'] === []): ?>
                <p class="empty">Administrator nie udostępnił jeszcze żadnych publicznych kanałów kontaktu.</p>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<?php page_end(); ?>
