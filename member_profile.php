<?php
declare(strict_types=1);

require __DIR__ . '/common.php';

$id = filter_var(is_string($_GET['id'] ?? null) ? $_GET['id'] : '', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    http_response_code(404);
    page_start('Nie znaleziono profilu');
    echo '<main><section class="panel"><h1>Nie znaleziono profilu</h1><p>Podany profil jest nieprawidłowy.</p></section></main>';
    page_end();
    exit;
}
$stmt = db()->prepare("SELECT u.id,u.username,u.display_name,u.email,u.avatar_path,
        p.public_bio,p.public_email,p.public_avatar,p.contact_label,p.contact_url,p.contact_public
    FROM users u LEFT JOIN member_public_profiles p ON p.user_id=u.id
    WHERE u.id=? AND u.status='approved' LIMIT 1");
$stmt->execute([$id]);
$profile = $stmt->fetch();
if (!$profile) {
    http_response_code(404);
    page_start('Nie znaleziono profilu');
    echo '<main><section class="panel"><h1>Nie znaleziono profilu</h1><p>Profil nie istnieje lub nie jest publiczny.</p></section></main>';
    page_end();
    exit;
}
$avatar = (int) ($profile['public_avatar'] ?? 0) === 1 && member_avatar_path($profile['avatar_path']) !== null;
page_start('Profil użytkownika ' . (string) $profile['display_name']);
?>
<main>
    <section class="hero">
        <h1><?= e($profile['display_name']) ?></h1>
        <p>Profil użytkownika <?= e($profile['username']) ?></p>
    </section>
    <section class="panel">
        <?php if ($avatar): ?><img src="member_avatar.php?id=<?= (int) $profile['id'] ?>" alt="" width="96" height="96" style="object-fit:cover;border-radius:50%"><?php endif; ?>
        <?php if (trim((string) ($profile['public_bio'] ?? '')) !== ''): ?><p><?= nl2br(e($profile['public_bio'])) ?></p><?php endif; ?>
        <?php if ((int) ($profile['public_email'] ?? 0) === 1): ?>
            <p><strong>E-mail:</strong> <a href="mailto:<?= e($profile['email']) ?>"><?= e($profile['email']) ?></a></p>
        <?php endif; ?>
        <?php if ((int) ($profile['contact_public'] ?? 0) === 1
            && trim((string) ($profile['contact_label'] ?? '')) !== ''
            && valid_public_contact_url((string) ($profile['contact_url'] ?? ''))): ?>
            <p><strong><?= e($profile['contact_label']) ?>:</strong>
                <a href="<?= e($profile['contact_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($profile['contact_label']) ?></a></p>
        <?php endif; ?>
        <?php if (trim((string) ($profile['public_bio'] ?? '')) === ''
            && (int) ($profile['public_email'] ?? 0) !== 1
            && (int) ($profile['contact_public'] ?? 0) !== 1): ?>
            <p class="empty">Użytkownik nie udostępnił publicznych danych kontaktowych.</p>
        <?php endif; ?>
    </section>
</main>
<?php page_end(); ?>
