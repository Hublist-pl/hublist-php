<?php
declare(strict_types=1);

require __DIR__ . '/common.php';
start_app_session();
$id = filter_var(is_string($_GET['id'] ?? null) ? $_GET['id'] : '', FILTER_VALIDATE_INT);
if ($id === false || $id < 1) {
    http_response_code(404);
    exit;
}

$stmt = db()->prepare("SELECT u.avatar_path,p.public_avatar
    FROM users u LEFT JOIN member_public_profiles p ON p.user_id=u.id
    WHERE u.id=? AND u.status='approved' LIMIT 1");
$stmt->execute([$id]);
$profile = $stmt->fetch();
$member = current_member();
if (!is_array($profile) || ((int) ($profile['public_avatar'] ?? 0) !== 1
    && ($member === null || (int) $member['id'] !== $id || $member['status'] !== 'approved'))) {
    http_response_code(404);
    exit;
}

$file = member_avatar_file($profile['avatar_path']);
if ($file === null) {
    http_response_code(404);
    exit;
}
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($file);
$extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
if (!is_string($mime) || !isset($extensions[$mime]) || pathinfo($file, PATHINFO_EXTENSION) !== $extensions[$mime]) {
    error_log('Hublist member avatar has an invalid image type.');
    http_response_code(500);
    exit;
}
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
if (readfile($file) === false) {
    error_log('Hublist could not read member avatar.');
}
