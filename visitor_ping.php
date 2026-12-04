<?php
declare(strict_types=1);

require __DIR__ . '/common.php';

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

start_app_session();
if (!visitor_analytics_consent()) {
    http_response_code(204);
    exit;
}
$ip = normalize_ip_address((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
if ($ip === null) {
    http_response_code(400);
    exit;
}

$sessionKey = hash_hmac('sha256', session_id(), app_secret());
$userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
$userAgent = $userAgent !== '' ? $userAgent : null;
$member = current_member();
$memberId = is_array($member) ? (int) $member['id'] : null;
$memberUsername = is_array($member) ? (string) $member['username'] : null;
$stmt = db()->prepare(
    'UPDATE visitor_sessions
     SET last_seen=UTC_TIMESTAMP(),user_agent=?,member_id=?,member_username=?
     WHERE session_key=? AND ip_address=?'
);
$stmt->execute([$userAgent, $memberId, $memberUsername, $sessionKey, $ip]);
http_response_code(204);
