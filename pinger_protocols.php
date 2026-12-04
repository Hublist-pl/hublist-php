<?php
declare(strict_types=1);

require __DIR__ . '/pinger.php';
require_once __DIR__ . '/imports.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

expect(valid_nmdc_nick('[Eur]Hublist-pinger'), 'A bracketed per-hub NMDC nick should be accepted.');
expect(!valid_nmdc_nick('Hublist|pinger'), 'NMDC nick validation must reject protocol separators.');
expect(sanitize_nmdc_nick('[Eur]Hublist-pinger') === '[Eur]Hublist-pinger',
    'Bracketed NMDC nick prefixes must be preserved.');

expect(pinger_measurement_values('offline', 89, 123456, 1) === [
    'online_users' => null,
    'shared_bytes' => null,
    'operators_online' => null,
], 'Failed measurements must not report unavailable statistics as zero.');
expect(pinger_measurement_values('online', null, null, null) === [
    'online_users' => null,
    'shared_bytes' => null,
    'operators_online' => null,
], 'Unavailable optional statistics must remain unknown for a responsive hub.');

expect(pinned_hub_certificate_sha256([
    'protocol' => 'NMDCS',
    'host' => 'hub.example.org',
    'port' => 1411,
    'tls_trusted_fingerprint' => 'a441f8ed96bbc52aac5059538828fb3120b23b5ee7e628a8ee12174caea1a81f',
]) === 'a441f8ed96bbc52aac5059538828fb3120b23b5ee7e628a8ee12174caea1a81f',
    'An administrator-approved TLS fingerprint should be used for a secure hub.');
expect(pinned_hub_certificate_sha256([
    'protocol' => 'ADCS',
    'host' => 'hub.example.org',
    'port' => 1511,
    'tls_trusted_fingerprint' => 'not-a-fingerprint',
]) === null, 'Invalid administrator-approved fingerprints should be ignored.');
expect(pinned_hub_certificate_sha256([
    'protocol' => 'ADC',
    'host' => 'hub.example.org',
    'port' => 1511,
    'tls_trusted_fingerprint' => 'a441f8ed96bbc52aac5059538828fb3120b23b5ee7e628a8ee12174caea1a81f',
]) === null, 'Administrator-approved fingerprints should only apply to TLS protocols.');
expect(pinned_hub_certificate_sha256([
    'protocol' => 'NMDCS',
    'host' => 'russia.feardc.net',
    'port' => 411,
]) === null, 'No certificate should be trusted automatically based on a hard-coded host.');
expect(certificate_metadata(
    ['validTo_time_t' => 1893456000],
    'a441f8ed96bbc52aac5059538828fb3120b23b5ee7e628a8ee12174caea1a81f',
    [
        'protocol' => 'NMDCS',
        'tls_trusted_fingerprint' => 'a441f8ed96bbc52aac5059538828fb3120b23b5ee7e628a8ee12174caea1a81f',
    ]
)['tls_cert_valid'] === 1, 'An exact manually trusted fingerprint should be reported as trusted.');
expect(certificate_metadata(
    ['validTo_time_t' => 1893456000],
    'f8ae92a02ca3eca3d6b964fc5b9d28b2f0ed7d02ccb2f8371a483dd58bf8243e',
    [
        'protocol' => 'NMDCS',
        'tls_trusted_fingerprint' => 'a441f8ed96bbc52aac5059538828fb3120b23b5ee7e628a8ee12174caea1a81f',
    ]
)['tls_cert_valid'] === 0, 'A certificate that differs from a trusted fingerprint must remain untrusted.');
expect(certificate_metadata(
    ['validTo_time_t' => 1893456000],
    'a441f8ed96bbc52aac5059538828fb3120b23b5ee7e628a8ee12174caea1a81f',
    ['protocol' => 'ADCS'],
    true
)['tls_cert_valid'] === 1, 'System-verified certificates should remain trusted without a manual pin.');
expect(pinned_hub_certificate_sha256([
    'protocol' => 'NMDC',
    'host' => 'russia.feardc.net',
    'port' => 411,
]) === null, 'Manual trust should not apply to plaintext protocols.');
expect(hub_certificate_pin_warning([
    'protocol' => 'ADCS',
    'tls_trusted_fingerprint' => 'a441f8ed96bbc52aac5059538828fb3120b23b5ee7e628a8ee12174caea1a81f',
], 'f8ae92a02ca3eca3d6b964fc5b9d28b2f0ed7d02ccb2f8371a483dd58bf8243e')
    === 'Odcisk certyfikatu TLS uległ zmianie; pomiar kontynuowano, ale certyfikat nie jest zaufany.',
    'A changed TLS pin should warn without blocking the protocol measurement.');
expect(hub_certificate_pin_warning([
    'protocol' => 'ADCS',
    'tls_trusted_fingerprint' => 'a441f8ed96bbc52aac5059538828fb3120b23b5ee7e628a8ee12174caea1a81f',
], 'a4:41:f8:ed:96:bb:c5:2a:ac:50:59:53:88:28:fb:31:20:b2:3b:5e:e7:e6:28:a8:ee:12:17:4c:ae:a1:a8:1f') === null,
    'A matching TLS pin should not produce a warning.');
expect(hub_certificate_pin_warning([
    'protocol' => 'ADCS',
], 'f8ae92a02ca3eca3d6b964fc5b9d28b2f0ed7d02ccb2f8371a483dd58bf8243e') === null,
    'A hub without a manually trusted pin should not produce a pin-mismatch warning.');
$handshakeResult = hub_ping_failure_after_handshake(
    ['status' => 'auth_required', 'online_users' => null],
    true,
    'Hub wymaga hasła.',
    'Certyfikat TLS nie jest zaufany.'
);
expect($handshakeResult['status'] === 'online'
    && $handshakeResult['online_users'] === null
    && str_contains($handshakeResult['error'], 'Handshake Direct Connect potwierdzony')
    && str_contains($handshakeResult['error'], 'Hub wymaga hasła.')
    && str_contains($handshakeResult['error'], 'Certyfikat TLS nie jest zaufany.'),
    'A successful protocol handshake should establish availability even when authentication or statistics fail.');
expect(hub_ping_failure_after_handshake(['status' => 'offline'], false, 'Connection refused')['status'] === 'offline',
    'A failed connection without a protocol handshake must remain offline.');

$input = [
    'name' => 'Żółty hub',
    'protocol' => 'nmdc',
    'host' => 'hub.example.org',
    'port' => '',
    'country' => 'pl',
];
$hub = normalize_hub_input($input);
expect($hub['port'] === 411, 'NMDC default port should be 411.');
expect($hub['country'] === 'PL', 'Country code should be normalized.');
expect(valid_local_hub_ip('192.168.2.5'), 'RFC 1918 addresses should be eligible for local-only hubs.');
expect(valid_local_hub_ip('172.31.0.5'), 'The full private 172.16/12 range should be accepted.');
expect(valid_local_hub_ip('10.0.0.5'), 'The private 10/8 range should be accepted.');
expect(valid_local_hub_ip('fd12:3456::5'), 'IPv6 unique-local addresses should be eligible for local-only hubs.');
expect(!valid_local_hub_ip('172.32.0.5'), 'Public 172/8 addresses must not be classified as local.');
expect(!valid_local_hub_ip('127.0.0.1'), 'Loopback addresses must not be classified as local hubs.');
expect(!valid_local_hub_ip('8.8.8.8'), 'Public addresses must not be classified as local hubs.');
try {
    normalize_hub_input([
        'name' => 'Hub lokalny',
        'protocol' => 'NMDC',
        'host' => '192.168.2.5',
        'port' => '412',
    ]);
    expect(false, 'Public hub submission must continue rejecting private IP addresses.');
} catch (InvalidArgumentException) {
    expect(true, 'Public hub submission must continue rejecting private IP addresses.');
}
$localHub = normalize_hub_input([
    'name' => 'Hub lokalny',
    'protocol' => 'NMDC',
    'host' => '192.168.2.5',
    'port' => '412',
], true);
expect($localHub['host'] === '192.168.2.5' && $localHub['port'] === 412,
    'An explicitly local-only submission should accept a private IP and configured port.');
expect(advertised_hub_port('hub.example.org:412', 'hub.example.org', 'NMDC') === 412,
    'An explicitly advertised port for the configured host should be used.');
expect(advertised_hub_port('nmdc://hub.example.org:413', 'hub.example.org', 'NMDC') === 413,
    'A protocol-qualified address with an explicit port should be used.');
expect(advertised_hub_port('hub.example.org', 'hub.example.org', 'NMDC') === null,
    'An advertised host without an explicit port should not change the configured port.');
expect(advertised_hub_port(null, 'hub.example.org', 'NMDC') === null,
    'A missing advertised host should not prevent saving a ping result.');
expect(advertised_hub_port('other.example.org:412', 'hub.example.org', 'NMDC') === null,
    'An advertised endpoint for a different host should not change the configured port.');
expect(advertised_hub_port('nmdcs://hub.example.org:412', 'hub.example.org', 'NMDC') === null,
    'An address for a different protocol should not change the configured port.');
expect(advertised_hub_port('nmdc://hub.example.org:412/path', 'hub.example.org', 'NMDC') === null,
    'An address containing a path should not change the configured port.');
expect(protocol_probe_endpoints_for_port('hub.example.org', 411) === [
    ['protocol' => 'NMDC', 'host' => 'hub.example.org', 'port' => 411],
    ['protocol' => 'NMDCS', 'host' => 'hub.example.org', 'port' => 411],
    ['protocol' => 'ADC', 'host' => 'hub.example.org', 'port' => 411],
    ['protocol' => 'ADCS', 'host' => 'hub.example.org', 'port' => 411],
], 'Fallback checks should test every distinct DC protocol on a registered port.');
expect(protocol_probe_endpoints_for_port('hub.example.org', 0) === [],
    'Fallback checks should reject invalid ports.');
$longDescription = normalize_hub_input($input + ['description' => str_repeat('a', 100000)]);
expect(strlen($longDescription['description']) === 100000, 'Hub descriptions should accept up to 100000 characters.');
try {
    normalize_hub_input($input + ['description' => str_repeat('a', 100001)]);
    expect(false, 'Hub descriptions longer than 100000 characters should be rejected.');
} catch (InvalidArgumentException) {
    expect(true, 'Hub descriptions longer than 100000 characters should be rejected.');
}
$endpoints = normalize_hub_endpoints([
    'additional_endpoints' => "ADC hub.example.org 1511\nADCS secure.example.org 1512\nNMDC hub.example.org 411",
], $hub);
expect(count($endpoints) === 3, 'A hub should support multiple protocol endpoints and deduplicate its primary endpoint.');
expect($endpoints[1] === ['protocol' => 'ADC', 'host' => 'hub.example.org', 'port' => 1511],
    'ADC endpoint should be normalized and retained.');
expect($endpoints[2] === ['protocol' => 'ADCS', 'host' => 'secure.example.org', 'port' => 1512],
    'ADCS endpoint should be normalized and retained.');
try {
    normalize_hub_endpoints(['additional_endpoints' => 'UNKNOWN hub.example.org 1511'], $hub);
    expect(false, 'Unsupported additional hub protocols should be rejected.');
} catch (InvalidArgumentException) {
    expect(true, 'Unsupported additional hub protocols should be rejected.');
}

$ptokaXHubInfo = parse_nmdc_hub_info(
    'Hublist Test Hub$hub.example.org:411$Hublist Direct Connect Hub.px.$250$0$2$4$HublistDcHub$owner@example.org'
);
expect($ptokaXHubInfo !== null, 'PtokaX HubINFO with dollar-separated fields should be parsed.');
expect($ptokaXHubInfo['hub_server_version'] === 'HublistDcHub',
    'The PtokaX software field should be shown as HublistDcHub.');
expect($ptokaXHubInfo['hub_server_description'] === 'Hublist Direct Connect Hub',
    'The PtokaX HubINFO marker should not appear in the displayed description.');
expect($ptokaXHubInfo['hub_owner'] === 'owner@example.org' && $ptokaXHubInfo['hub_category'] === null,
    'Optional HubINFO fields should be parsed only when present.');
expect(parse_nmdc_hub_info('Hub name$address$description$250$0$2$4') === null,
    'Incomplete NMDC HubINFO should be ignored.');
$nmdcClient = nmdc_myinfo_share('$MyINFO $ALL testuser Description <++ V:0.699,M:A,H:1/0/0,S:5>$ $DSL$email$1234$');
expect($nmdcClient !== null && $nmdcClient['client'] === ['client' => 'DC++', 'version' => '0.699'],
    'NMDC client tags should identify and normalize the client name and version.');
expect(parse_nmdc_operator_count('$OpList Operator1$$operator1$$Operator2$$') === 2,
    'NMDC operator list should count unique operator nicknames case-insensitively.');
expect(parse_nmdc_operator_count('$OpList ') === 0 && parse_nmdc_operator_count('$OpListExtra Operator') === null,
    'NMDC operator parsing should distinguish an empty list from an invalid command.');
$nmdcUserIp = parse_nmdc_user_ip('$UserIP User 203.0.113.10');
expect($nmdcUserIp === ['nick' => 'User', 'ip' => '203.0.113.10'],
    'NMDC UserIP frames should retain the nick and normalized IP for in-memory processing.');
expect(parse_nmdc_user_ip('$UserIP User 2001:0db8::1') === ['nick' => 'User', 'ip' => '2001:db8::1'],
    'NMDC UserIP frames should normalize IPv6 addresses.');
expect(parse_nmdc_user_ip('$UserIP User invalid') === null
    && parse_nmdc_user_ip('$UserIPExtra User 203.0.113.10') === null,
    'NMDC UserIP parsing should reject invalid addresses and malformed commands.');
$airDcClient = dc_client_identity('AirDC++', '4.20');
expect($airDcClient === ['client' => 'AirDC++', 'version' => '4.20'],
    'ADC application and version values should be retained for client statistics.');
expect(dc_client_identity('<>', '1') === null,
    'Client statistics should reject empty names after removing markup characters.');
$russianText = 'Привет, мир';
$cp1251Text = iconv('UTF-8', 'Windows-1251', $russianText);
expect(is_string($cp1251Text) && decode_nmdc_frame($cp1251Text, 'CP1251') === $russianText,
    'NMDC CP1251 text should be converted to UTF-8.');
expect(decode_nmdc_frame("valid \x98 text", 'CP1251') === 'valid  text',
    'An undefined Windows-1251 byte should not abort decoding the rest of an NMDC frame.');
expect(decode_nmdc_frame($russianText) === $russianText,
    'NMDC UTF-8 text should not be converted a second time.');
$polishText = "Ruda \u{015A}l\u{0105}ska";
$cp1250Text = iconv('UTF-8', 'Windows-1250', $polishText);
expect(is_string($cp1250Text) && decode_nmdc_frame($cp1250Text, 'UTF-8') === $polishText,
    'Invalid UTF-8 declarations should fall back to Windows-1250 when Polish characters are present.');
expect(is_string($cp1251Text) && decode_nmdc_frame($cp1251Text) === $russianText,
    'NMDC without a usable charset declaration should detect Cyrillic Windows-1251 text.');
expect(decode_nmdc_frame(iconv('UTF-8', 'Windows-1251', "\u{0420}\u{00B0}"), 'CP1251') === "\u{0420}\u{00B0}",
    'The advertised charset should take precedence over ambiguous byte sequences.');
expect(nmdc_encoding_from_hub_info('$HubINFO Name$host:411$description$100$0$1$10$VerliHub$owner$category$CP1251')
    === 'Windows-1251', 'NMDC HubINFO should provide the declared text encoding.');
expect(hub_display_text("Ruda \u{FFFD}l\u{FFFD}ska", 'Ruda Śląska') === 'Ruda Śląska',
    'A known local hub name should replace a corrupted imported name.');
expect(hub_display_text("Ruda \u{FFFD}l\u{FFFD}ska") === null,
    'Corrupted hub response text should not be displayed as if it were valid.');

expect(protocol_badge_class('ADC') === 'protocol-adc', 'ADC should use a distinct protocol badge.');
expect(protocol_badge_class('ADCS') === 'protocol-adcs', 'ADCS should use a distinct protocol badge.');
expect(protocol_badge_class('DCHUB') === 'protocol-dchub', 'DCHUB should use a distinct protocol badge.');
expect(protocol_badge_class('NMDCS') === 'protocol-nmdcs', 'NMDCS should use a distinct protocol badge.');
expect(standard_protocol_probe_endpoints(['host' => 'hub.example.org']) === [
    ['protocol' => 'NMDC', 'host' => 'hub.example.org', 'port' => 411],
    ['protocol' => 'NMDCS', 'host' => 'hub.example.org', 'port' => 1411],
    ['protocol' => 'ADC', 'host' => 'hub.example.org', 'port' => 1511],
    ['protocol' => 'ADCS', 'host' => 'hub.example.org', 'port' => 1511],
    ['protocol' => 'ADCS', 'host' => 'hub.example.org', 'port' => 1512],
], 'Protocol probes should accept the standard ports and the existing ADCS 1511 endpoint.');
expect(standard_protocol_probe_endpoints(['host' => '']) === [],
    'Protocol probes should not be generated without a configured host.');
expect(normalize_ip_address('2001:0db8:0:0:0:0:0:1') === '2001:db8::1', 'IPv6 addresses should be normalized consistently.');
expect(normalize_ip_address('not-an-ip') === null, 'Invalid visitor IP addresses should be rejected.');
expect(visitor_browser_label('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36') === 'Chrome / Windows', 'Chrome user agents should be identified without external lookups.');
expect(visitor_browser_label('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15') === 'Safari / macOS', 'Safari user agents should be identified.');
expect(visitor_browser_label('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Edg/120.0.0.0') === 'Microsoft Edge / Windows', 'Edge should be identified before its Chromium base.');
expect(visitor_browser_label('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 CriOS/119.0 Mobile/15E148 Safari/604.1') === 'Chrome / iOS', 'Chrome for iOS should not be mistaken for Safari.');
expect(visitor_browser_label(null) === 'Nieznana przeglądarka', 'Missing user agents should have an explicit label.');
expect(menu_image_path('uploads/menu/' . str_repeat('a', 32) . '.png') !== null, 'Generated local menu-image paths should be accepted.');
expect(menu_image_path('../config.php') === null, 'Menu images must not permit paths outside the upload directory.');
expect(member_avatar_path('uploads/avatars/' . str_repeat('b', 32) . '.webp') !== null, 'Generated local member-avatar paths should be accepted.');
expect(member_avatar_path('../config.php') === null, 'Member avatars must not permit paths outside the upload directory.');
expect(hub_software_icon_path('PtokaX') === 'assets/software-icons/ptokax.ico', 'PtokaX should use its original server icon.');
expect(hub_software_icon_path('PtokaX 0.5.2.2') === 'assets/software-icons/ptokax.ico', 'Versioned PtokaX names should use the original icon.');
expect(hub_software_icon_path('Luadch 2.25') === 'assets/software-icons/luadch.ico', 'Versioned Luadch names should use the original icon.');
expect(hub_software_icon_path('VerliHub 2.0') === 'assets/software-icons/verlihub.svg', 'Versioned VerliHub names should use the generated icon.');
expect(hub_software_icon_path('µHub') === 'assets/software-icons/uhub.svg', 'The µHub spelling should use the generated icon.');
expect(hub_software_icon_path('ADCH++ 2.0') === 'assets/software-icons/adchpp.svg', 'ADCH++ should use the generated icon.');
expect(hub_software_icon_path('YnHub v1.033') === 'assets/software-icons/ynhub.svg', 'YnHub should use the generated icon.');
expect(hub_software_icon_path('YHub v0.388t1') === 'assets/software-icons/yhub.svg', 'YHub should use the generated icon.');
expect(hub_software_icon_path('X-Hub 1.5.5.35') === 'assets/software-icons/xhub.svg', 'X-Hub should use the generated icon.');
expect(hub_software_icon_path('HeXHub v3.03b5') === 'assets/software-icons/hexhub.svg', 'HeXHub should use the generated icon.');
expect(hub_software_icon_path('Open DC Hub v0.7.15') === 'assets/software-icons/opendchub.svg', 'Open DC Hub should use the generated icon.');
expect(hub_software_icon_path("Zefir's HubSoft++ v.04") === 'assets/software-icons/zefirhub.svg', 'Zefir HubSoft++ should use the generated icon.');
expect(hub_software_icon_path('go-dcpp') === 'assets/software-icons/godcpp.svg', 'go-dcpp should use the generated icon.');
expect(hub_software_icon_path('py-dchub') === 'assets/software-icons/pydchub.svg', 'py-dchub should use the generated icon.');
expect(hub_software_icon_path('PHP-DCHUB') === 'assets/software-icons/phpdchub.svg', 'PHP-DCHUB should use the generated icon.');
expect(hub_software_icon_path('DCHub Java') === 'assets/software-icons/dchubjava.svg', 'DCHub Java should use the generated icon.');
expect(hub_software_icon_path('Luadch-ng') === 'assets/software-icons/luadch-ng.svg', 'Luadch-ng should use its own generated icon.');
foreach ([
    'ADCHub (archiwalny)' => 'adchub.svg',
    'Admi Hub (archiwalny)' => 'admihub.svg',
    'Black DC (archiwalny)' => 'blackdc.svg',
    'DC Galaxy Hub (archiwalny)' => 'dcgalaxy.svg',
    'DCH Pro (archiwalny)' => 'dchpro.svg',
    'Dev Direct Connect (archiwalny)' => 'devdchub.svg',
    'Digital Hub (archiwalny)' => 'digitalhub.svg',
    'Direct Connect Hub (archiwalny)' => 'directconnecthub.svg',
    'Dot Net Hub (archiwalny)' => 'dotnethub.svg',
    'Drakes DcPhantom (archiwalny)' => 'dcphantom.svg',
    'DSHub (archiwalny)' => 'dshub.svg',
    'LatHack (archiwalny)' => 'lathack.svg',
    'NAAF DC Hub (archiwalny)' => 'naafhub.svg',
    'Nitro (archiwalny)' => 'nitrohub.svg',
    'ODCH Console (archiwalny)' => 'odch.svg',
    'Open DC (archiwalny)' => 'opendchub.svg',
    'RDC (archiwalny)' => 'rdc.svg',
    'SBSoft EA Hub (archiwalny)' => 'sbsoft.svg',
    'SDCH (archiwalny)' => 'sdch.svg',
    'TamilHub Server (archiwalny)' => 'tamilhub.svg',
    'Underground DC Hub (archiwalny)' => 'undergrounddc.svg',
    'V-HuB (archiwalny)' => 'vhub.svg',
    'XS Hub (archiwalny)' => 'xshub.svg',
    'Yabba (archiwalny)' => 'yabba.svg',
    'Yadch (archiwalny)' => 'yadch.svg',
    'ZpoC Room Server (archiwalny)' => 'zpoc.svg',
    'Zefir HUBsoft++ (archiwalny)' => 'zefirhub.svg',
] as $softwareName => $iconFile) {
    $expectedIcon = 'assets/software-icons/' . $iconFile;
    expect(hub_software_icon_path($softwareName) === $expectedIcon, $softwareName . ' should use its assigned hub software icon.');
    expect(is_file(__DIR__ . '/' . $expectedIcon), $expectedIcon . ' should exist.');
}
expect(hub_software_icon_path('HublistDcHub') === null, 'Unknown hub software should use the neutral fallback.');
expect(hub_software_icon_path('Verlihub clone') === null, 'Unrecognized software suffixes should not be misidentified.');
expect(hub_software_icon_path('Aquila DC') === null, 'Unverified software names should not be assigned a specific icon.');
expect(hub_software_icon_path('Verigio — Virtual Network Hub') === null, 'Unverified software names should not be assigned a specific icon.');
expect(hub_software_icon_path('Hub-Link') === null, 'Unverified software names should not be assigned a specific icon.');
expect(hub_software_image_path('uploads/hub-software/' . str_repeat('c', 32) . '.png') !== null, 'Generated hub software icon paths should be accepted.');
expect(hub_software_image_path('../config.php') === null, 'Hub software icons must not permit paths outside their upload directory.');
expect(valid_member_username('hub.owner_7') , 'Usernames should accept common safe login characters.');
expect(!valid_member_username('ab'), 'Usernames shorter than three characters should be rejected.');
expect(!valid_member_username('name with spaces'), 'Usernames should not contain spaces.');
expect(member_status_label('pending') === 'Oczekuje na zatwierdzenie', 'Pending member status should be explained clearly.');
expect(member_status_label('suspended') === 'Konto zawieszone', 'Suspended member status should be explained clearly.');
start_app_session();
$_SESSION['admin_id'] = 1;
$_SESSION['admin_name'] = 'test-admin';
$_SESSION['admin_last_activity'] = time() - 1801;
expect(!admin_logged_in(), 'Admin sessions should expire after 30 minutes of inactivity.');
expect(!isset($_SESSION['admin_id']), 'Expired admin sessions should be unauthenticated.');
expect(is_array($_SESSION['admin_flash'] ?? null), 'Expired admin sessions should receive a flash notice.');
$_SESSION['admin_id'] = 1;
$_SESSION['admin_name'] = 'test-admin';
unset($_SESSION['admin_last_activity']);
expect(!admin_logged_in(), 'Legacy admin sessions without an activity timestamp should require login again.');
$_SESSION['admin_id'] = 1;
$_SESSION['admin_name'] = 'test-admin';
$_SESSION['admin_last_activity'] = time();
expect(admin_logged_in(), 'Recent admin sessions should remain authenticated.');
unset($_SESSION['admin_id'], $_SESSION['admin_name'], $_SESSION['admin_last_activity'], $_SESSION['admin_flash']);
expect(valid_navigation_url('stats.php'), 'Local page links should be accepted in the menu.');
expect(valid_navigation_url('feed.php?format=xml'), 'Simple query strings should be accepted in menu links.');
expect(valid_navigation_url('https://example.org/community'), 'HTTPS external menu links should be accepted.');
expect(valid_public_contact_url('https://instagram.com/example'), 'Public contact links should accept HTTPS profiles.');
expect(!valid_public_contact_url('http://example.org'), 'Public contact links must require HTTPS.');
expect(!valid_public_contact_url('https://user:pass@example.org'), 'Public contact links must not contain credentials.');
expect(!valid_navigation_url('javascript:alert(1)'), 'JavaScript URLs must not be accepted in menu links.');
expect(!valid_navigation_url('//example.org'), 'Protocol-relative external menu links must not be accepted.');
unset($_COOKIE['hublist_cookie_consent']);
expect(!visitor_analytics_consent(), 'Visitor analytics must be disabled without explicit consent.');
$_COOKIE['hublist_cookie_consent'] = 'necessary';
expect(!visitor_analytics_consent(), 'Necessary-only consent must disable visitor analytics.');
$_COOKIE['hublist_cookie_consent'] = 'analytics';
expect(visitor_analytics_consent(), 'Visitor analytics should be enabled only after consent.');
unset($_COOKIE['hublist_cookie_consent']);
$_SERVER['REQUEST_URI'] = '/hub.php?id=7&token=private';
$_GET = ['id' => '7', 'token' => 'private'];
expect(valid_article_slug('poradnik-dodawania-huba'), 'Article slugs should accept lowercase words separated by hyphens.');
expect(!valid_article_slug('../config'), 'Article slugs must not allow path traversal.');
expect(render_article_body("Pierwszy akapit.\n\n## Naglowek\n- pozycja") === '<p>Pierwszy akapit.</p>' . "\n" . '<h2>Naglowek</h2>' . "\n" . '<ul><li>pozycja</li></ul>', 'Article formatting should render basic blocks.');
expect(str_contains(render_article_body('<script>alert(1)</script>'), '&lt;script&gt;'), 'Article body content must be HTML escaped.');
expect(visitor_request_path() === '/hub.php?id=7', 'Visitor history should keep useful page identifiers but omit unrelated query values.');
$iconHub = normalize_hub_input([
    'name' => 'Hub z ikoną',
    'protocol' => 'adc',
    'host' => 'hub.example.org',
    'icon_url' => 'https://example.org/hub.png',
]);
expect($iconHub['icon_url'] === 'https://example.org/hub.png', 'HTTPS hub icons should be accepted.');
try {
    normalize_hub_input([
        'name' => 'Hub z niebezpieczną ikoną',
        'protocol' => 'adc',
        'host' => 'hub.example.org',
        'icon_url' => 'http://example.org/hub.png',
    ]);
    expect(false, 'Non-HTTPS hub icons should be rejected.');
} catch (InvalidArgumentException) {
    expect(true, 'Non-HTTPS hub icons should be rejected.');
}
expect(utf8_length('Żółć 🎯') === 6, 'UTF-8 length should count characters.');
expect(utf8_truncate('Żółć 🎯x', 6) === 'Żółć 🎯', 'UTF-8 truncation should not split a character.');
expect(valid_host('hub.example.org'), 'Public host name should be accepted.');
expect(!valid_host('127.0.0.1'), 'Loopback address should be rejected.');
expect(public_hub_ips('8.8.8.8') === ['8.8.8.8'], 'Public IP literals should be returned as a single connection candidate.');
try {
    public_hub_ips('127.0.0.1');
    expect(false, 'Private hub addresses must be rejected by the pinger.');
} catch (HubPingStatus $exception) {
    expect($exception->status === 'invalid_address', 'Private hub addresses should have an explicit invalid-address status.');
}
expect(base32_encode_bytes('f') === 'MY', 'Base32 encoding should match RFC 4648.');
expect(base32_decode_bytes(base32_encode_bytes('ADC salt')) === 'ADC salt', 'Base32 password challenge salt should round-trip.');
expect(decode_adc_text('A\\sB\\nC\\\\D') === "A B\nC\\D", 'ADC escape sequences should be decoded.');
$xml = build_hublist_xml([[
    'name' => 'Żółty & biały',
    'protocol' => 'ADC',
    'host' => 'hub.example.org',
    'port' => 1511,
    'description' => 'Opis z & oraz "cudzysłowem"' . "\x01",
    'hub_server_description' => 'Opis serwera',
    'hub_owner' => 'Właściciel & właściciel',
    'website' => 'https://example.org',
    'protocols' => 'ADC, ADCS',
    'endpoints' => 'adc://hub.example.org:1511 | adcs://secure.example.org:1512',
    'hub_min_share' => 1073741824,
    'hub_min_slots' => 3,
    'hub_max_hubs' => '10/5',
    'hub_max_users' => 250,
    'reliability' => '99.75',
    'rating' => 4.5,
    'country' => 'PL',
    'online_users' => 7,
    'shared_bytes' => 1024,
    'pinger_status' => 'online',
]]);
$parsedXml = parse_public_hub_feed($xml, ['format' => 'xml']);
expect(count($parsedXml) === 1, 'Generated XML should be accepted as a hublist feed.');
expect($parsedXml[0]['name'] === 'Żółty & biały' && $parsedXml[0]['protocol'] === 'ADC', 'Generated XML fields should be escaped and round-trip correctly.');
expect(str_contains($xml, '<Hublist Name="Hublist.pl"') && str_contains($xml, 'URL="https://hublist.pl"'), 'Generated XML should identify Hublist.pl for DC clients.');
expect(str_contains($xml, 'Description="Polska, niezależna lista zweryfikowanych hubów Direct Connect."'), 'Generated XML should describe the hublist itself.');
expect(str_contains($xml, 'Protocols="ADC, ADCS"')
    && str_contains($xml, 'Endpoints="adc://hub.example.org:1511 | adcs://secure.example.org:1512"'),
    'Generated XML should include every supported protocol and endpoint.');
expect(str_contains($xml, 'Owner="Właściciel &amp; właściciel"')
    && str_contains($xml, 'Description="Opis serwera"')
    && str_contains($xml, 'Website="https://example.org"'),
    'Generated XML should include hub ownership, server description, and website.');
expect(str_contains($xml, 'Country="PL"')
    && str_contains($xml, 'Shared="1024"')
    && str_contains($xml, 'Minshare="1073741824"')
    && str_contains($xml, 'Minslots="3"')
    && str_contains($xml, 'Maxhubs="10/5"')
    && str_contains($xml, 'Maxusers="250"')
    && str_contains($xml, 'Reliability="99.75"')
    && str_contains($xml, 'Rating="4.5/5"'),
    'Generated XML should populate country, share, hub limits, reliability, and rating when available.');
expect(!str_contains($xml, "\x01"), 'Generated XML should omit characters forbidden by XML 1.0.');
if (function_exists('bzcompress') && function_exists('bzdecompress')) {
    $compressed = bzcompress($xml, 9);
    expect(is_string($compressed) && bzdecompress($compressed) === $xml, 'BZip2 feed should round-trip correctly.');
}
$feed = json_encode([
    'hublist' => [
        ['address' => 'adc://hub.example.org:1511', 'name' => 'Żółty hub', 'country' => 'pl'],
        ['address' => 'nmdc://127.0.0.1:411', 'name' => 'Private hub'],
    ],
], JSON_THROW_ON_ERROR);
$parsedHubs = parse_public_hub_feed($feed, ['format' => 'json']);
expect(count($parsedHubs) === 1, 'Private hub addresses should not be imported.');
expect($parsedHubs[0]['protocol'] === 'ADC' && $parsedHubs[0]['name'] === 'Żółty hub', 'JSON feed fields should be normalized.');
$xmlFeed = '<Hublist Generated="2026-01-08 21:00:39"><Hubs><Hub Name="TLS hub" Address="hub.example.org:411" Secure="nmdcs://hub.example.org:411/?kp=SHA256/abc" Country="Poland" Users="27" Shared="12345.00" Encoding="UTF-8" Software="Luadch" Website="https://example.org" ASN="Example ASN" Operators="3" Bots="2" Reliability="99.34" Rating="98%" Minshare="1073741824" Minslots="4" Maxhubs="10" Maxusers="500" Failover="nmdcs://backup.example.org:411" Status="Online" /></Hubs></Hublist>';
$parsedGlobalHub = parse_public_hub_feed($xmlFeed, ['format' => 'xml']);
expect(count($parsedGlobalHub) === 1, 'Feed rows without a scheme should be supported when aggregating hublist sources.');
expect($parsedGlobalHub[0]['protocol'] === 'NMDCS', 'Secure feed addresses should take precedence over plain hub addresses.');
expect($parsedGlobalHub[0]['connection_url'] === 'nmdcs://hub.example.org:411/?kp=SHA256/abc', 'Global connection URLs should preserve TLS key pins advertised by feeds.');
expect($parsedGlobalHub[0]['country_name'] === 'Poland', 'Global feeds should preserve readable country names.');
expect($parsedGlobalHub[0]['online_users'] === 27 && $parsedGlobalHub[0]['shared_bytes'] === 12345, 'Remote user and share statistics should be parsed safely.');
expect($parsedGlobalHub[0]['encoding'] === 'UTF-8' && $parsedGlobalHub[0]['software'] === 'Luadch', 'Hublist software and encoding metadata should be preserved.');
expect($parsedGlobalHub[0]['operators'] === 3 && $parsedGlobalHub[0]['bots'] === 2, 'Hub operator and bot counts should be preserved.');
expect($parsedGlobalHub[0]['reliability'] === '99.34' && $parsedGlobalHub[0]['rating'] === '98%', 'Hub reliability and rating fields should be preserved.');
expect($parsedGlobalHub[0]['failover_host'] === 'backup.example.org' && $parsedGlobalHub[0]['failover_port'] === 411, 'A public failover hub address should be parsed.');
expect($parsedGlobalHub[0]['feed_generated_at'] === '2026-01-08 21:00:39', 'The publication timestamp should be retained for stale-feed warnings.');
expect($parsedGlobalHub[0]['website'] === 'https://example.org', 'Valid public HTTP(S) hub websites should be accepted.');
expect(public_hub_feed_url('javascript:alert(1)') === null, 'Unsafe hub website URLs must be discarded.');
expect(public_hub_feed_integer((string) PHP_INT_MAX . '0') === null, 'Feed counters exceeding the local integer range should be ignored safely.');
$largeSlotCountFeed = str_replace('Minslots="4"', 'Minslots="42949668665032704"', $xmlFeed);
$parsedLargeSlotCount = parse_public_hub_feed($largeSlotCountFeed, ['format' => 'xml']);
expect($parsedLargeSlotCount[0]['minslots'] === null,
    'Feed metadata exceeding the MySQL INT UNSIGNED range should be ignored safely.');
$fulDCHublist = '<Hublist Name="FulDC++ Hublist" Address="https://adchub.com/hublist.xml"><Hubs><Hub '
    . 'Name="Ðîññèÿ 1" Address="nmdcs://hub.example.org:411" Description="Public ADC and NMDC hub" '
    . 'Country="GERMANY" Encoding="UTF-8" Users="2012" Operators="14" Bots="6" Clones="668" Infected="0" '
    . 'Shared="2113179437562143" Minshare="0" Minslots="1" Maxhubs="0" Maxusers="10000" Status="Online" '
    . 'Reliability="99" Software="Verlihub 2.0.0.0" Email="owner@example.org" ASN="AS213250 Example" '
    . 'Failover="dchub://backup.example.org:411" /></Hubs></Hublist>';
$parsedFulDCHublist = parse_public_hub_feed($fulDCHublist, ['id' => 'adchub-com', 'format' => 'xml']);
expect(count($parsedFulDCHublist) === 1
    && $parsedFulDCHublist[0]['name'] === 'Россия 1'
    && $parsedFulDCHublist[0]['protocol'] === 'NMDCS'
    && $parsedFulDCHublist[0]['online_users'] === 2012
    && $parsedFulDCHublist[0]['operators'] === 14
    && $parsedFulDCHublist[0]['bots'] === 6
    && $parsedFulDCHublist[0]['infected'] === 0
    && $parsedFulDCHublist[0]['shared_bytes'] === 2113179437562143,
    'FulDC++ XML hublist fields should be parsed into global source records.');
$fulDCSource = array_values(array_filter(
    public_hub_sources(),
    static fn (array $source): bool => $source['id'] === 'adchub-com'
));
expect(count($fulDCSource) === 1
    && $fulDCSource[0]['url'] === 'https://adchub.com/hublist.xml'
    && $fulDCSource[0]['format'] === 'xml',
    'FulDC++ should be a built-in XML source in the global hublist.');
if (function_exists('bzcompress') && function_exists('bzopen') && function_exists('bzread')) {
    $compressedFeed = bzcompress($xmlFeed, 9);
    expect(is_string($compressedFeed), 'XML fixture should be compressed for BZip2 parsing.');
    $parsedCompressedFeed = parse_public_hub_feed($compressedFeed, ['format' => 'bz2']);
    expect(count($parsedCompressedFeed) === 1
        && $parsedCompressedFeed[0]['connection_url'] === $parsedGlobalHub[0]['connection_url'],
        'Compressed XML hublist feeds should parse using the same fields as plain XML.');
    try {
        parse_public_hub_feed('<html>upstream error</html>', ['format' => 'bz2']);
        expect(false, 'Non-BZip2 source responses should be rejected before decompression.');
    } catch (RuntimeException $exception) {
        expect(str_contains($exception->getMessage(), 'sygnatury BZh'),
            'Non-BZip2 source responses should report a useful signature error.');
    }
} else {
    try {
        parse_public_hub_feed($xmlFeed, ['format' => 'bz2']);
        expect(false, 'Compressed feeds should report when the PHP BZip2 extension is missing.');
    } catch (RuntimeException $exception) {
        expect(str_contains($exception->getMessage(), 'BZip2'), 'Missing BZip2 support should have a clear error.');
    }
}
expect(validate_global_hub_feed_url('https://example.org/hublist.xml')[1] === 'example.org', 'Public HTTPS feed URLs should be accepted.');
try {
    validate_global_hub_feed_url('http://example.org/hublist.xml');
    expect(false, 'Insecure public feed URLs must be rejected.');
} catch (InvalidArgumentException) {
    expect(true, 'Insecure public feed URLs must be rejected.');
}
try {
    validate_global_hub_feed_url('https://127.0.0.1/feed.xml');
    expect(false, 'Private feed hosts must be rejected.');
} catch (InvalidArgumentException) {
    expect(true, 'Private feed hosts must be rejected.');
}
try {
    validate_global_hub_feed_url('https://user:pass@example.org/feed.xml');
    expect(false, 'Feed URLs must not contain credentials.');
} catch (InvalidArgumentException) {
    expect(true, 'Feed URLs must not contain credentials.');
}
$compressedSourceIds = array_column(
    array_values(array_filter(public_hub_sources(), static fn (array $source): bool => $source['format'] === 'bz2')),
    'id'
);
foreach (['te-home', 'dchublist-org', 'pwiam', 'dchublist-biz', 'dchublists-com', 'hublist-pl', 'dcnf'] as $sourceId) {
    expect(in_array($sourceId, $compressedSourceIds, true), 'Every built-in public hublist should use its verified BZip2 XML feed.');
}

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if ($server === false) {
    throw new RuntimeException('Could not create the local NMDC test server: ' . $errorMessage, $errorCode);
}
$address = stream_socket_get_name($server, false);
$client = stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 1);
$peer = stream_socket_accept($server, 1);
fclose($server);
if ($client === false || $peer === false) {
    throw new RuntimeException('Could not connect to the local NMDC test server: ' . $errorMessage, $errorCode);
}
$server = $peer;
$messages = '$Lock EXTENDEDPROTOCOLABCABCABCABC Pk=Hub|'
    . '$Supports BotINFO UserCommand|$GetPass|$HubName Test Hub|$HubTopic Protocol test|$Hello TestBot|$Hello User1|'
    . '$OpList Operator1$$operator1$$Operator2$$|'
    . '$NickList User1$$User2$$User3$$|'
    . '$HubINFO Test Hub|hub.example.org|VerliHub server|250|1048576|2|4|VerliHub 1.2|Owner|Public|UTF-8|'
    . '$MyINFO $ALL User1 description <++ V:0.699,M:A,H:1/0/0,S:5>$ $DSL$email$123$|'
    . '$MyINFO $ALL User2 description <AirDC++ V:4.20,M:A,H:1/0/0,S:5>$ $DSL$$456$|';
fwrite($server, $messages);
stream_socket_shutdown($server, STREAM_SHUT_WR);
$profile = [
    'description' => 'Test pinger',
    'password' => 'test-hub-secret',
    'version' => '1.234',
    'email' => 'bot@example.org',
    'connection' => 'Fiber',
    'nmdc_tag' => nmdc_client_tag([]),
    'metadata_version' => '1.0',
    'stats_url' => 'https://hublist.pl/hub.php?id=342',
    'presence_seconds' => 1,
];
expect(bin2hex(escape_nmdc_key('ABC')) === '543010', 'NMDC key generation should match VerliHub Lock2Key nibble rotation.');
$randomShareBytes = random_pinger_share_bytes();
expect($randomShareBytes >= 100000000000 && $randomShareBytes <= 10995116277760,
    'Website pinger share advertisement should stay between 100 GB and 10 TiB.');
$profile['reported_share_bytes'] = 1234;
$pingStartedAt = microtime(true);
$result = ping_nmdc($client, 'TestBot', microtime(true), $profile, 5000);
$presenceDuration = microtime(true) - $pingStartedAt;
stream_set_blocking($server, false);
$sent = stream_get_contents($server);
fclose($server);
fclose($client);
expect(str_contains($sent, '$Version 1.234|'), 'Configured NMDC client version should be sent.');
expect(str_contains($sent, '$MyINFO $ALL TestBot Test pinger <HublistPinger V:1.0,M:P,H:1/0/0,S:1>$ $Fiber$bot@example.org$1234$'), 'NMDC pinger should advertise its configured measurement share in MyINFO.');
expect(str_contains($sent, '$Supports UserCommand UserIP2 TTHSearch BotINFO|'), 'NMDC pinger should advertise BotINFO support.');
expect(str_contains($sent, '$Key ' . escape_nmdc_key('EXTENDEDPROTOCOLABCABCABCABC') . '|$ValidateNick TestBot|'),
    'NMDC pinger should send ValidateNick only after the hub advertises its Supports.');
expect(strpos($sent, '$ValidateNick TestBot|') < strpos($sent, '$Version 1.234|'),
    'NMDC pinger should send Version after the hub accepts the nickname.');
$versionPosition = strpos($sent, '$Version 1.234|');
$getNickListPosition = strpos($sent, '$GetNickList|');
$myInfoPosition = strpos($sent, '$MyINFO $ALL TestBot ');
$botInfoPosition = strpos($sent, '$BotINFO TestBot ');
expect($versionPosition !== false && $getNickListPosition !== false && $myInfoPosition !== false
    && $botInfoPosition !== false && $versionPosition < $getNickListPosition
    && $getNickListPosition < $myInfoPosition && $myInfoPosition < $botInfoPosition,
    'NMDC pinger should request the user list before MyINFO, matching dcping.');
expect(str_contains($sent, '$BotINFO TestBot HUBLIST_STATS=https://hublist.pl/hub.php?id=342|'),
    'NMDC pinger should pass the optional stats URL through BotINFO for private operator notification.');
expect(str_contains($sent, '$BotINFO TestBot HUBLIST_VERSION=1.0 HUBLIST_STATS=https://hublist.pl/hub.php?id=342|'),
    'NMDC pinger should report its configured tag version and local hub details URL.');
expect(str_contains($sent, '$GetINFO User1 TestBot|') && str_contains($sent, '$GetINFO User2 TestBot|'),
    'NMDC pinger should explicitly request user share information after NickList.');
expect(str_contains($sent, '$MyPass test-hub-secret|'), 'NMDC pinger should send its configured password when the hub requests it.');
expect(nmdc_pinger_description('Injected <fake>$tag') === 'Injected fake tag', 'NMDC client descriptions must not inject client tags or protocol separators.');
expect(nmdc_client_tag([]) === '<HublistPinger V:1.0,M:P,H:1/0/0,S:1>', 'The default NMDC tag should have valid standard fields.');
expect(nmdc_client_tag([
    'pinger_tag_client' => 'HublistBot', 'pinger_tag_version' => '2.4',
    'pinger_tag_mode' => 'A', 'pinger_tag_hubs' => '3/0/1', 'pinger_tag_slots' => '5',
]) === '<HublistBot V:2.4,M:A,H:3/0/1,S:5>', 'NMDC tag settings should be applied to the client tag.');
expect(nmdc_myinfo_share('$MyINFO $ALL User description <Client V:1.0>$ $DSL$email@example.org$1234567890$')
    === ['nick' => 'User', 'share_bytes' => 1234567890, 'client' => ['client' => 'Client', 'version' => '1.0']],
    'NMDC MyINFO share and advertised client tag should parse.');
expect(nmdc_myinfo_share('$MyINFO $ALL User description$ $DSL$$0$')
    === ['nick' => 'User', 'share_bytes' => 0, 'client' => null],
    'NMDC MyINFO should allow an empty email, zero share, and no client tag.');
expect(nmdc_myinfo_share('$MyINFO $ALL User description$ $DSL$email$bad$') === null,
    'Invalid NMDC share size should be ignored.');
expect($result['hub_name'] === 'Test Hub', 'NMDC hub name should be parsed.');
expect($result['hub_topic'] === 'Protocol test', 'NMDC topic should be parsed.');
expect($result['online_users'] === 3, 'NMDC nick list should count unique users.');
expect($result['shared_bytes'] === 579, 'NMDC pinger should sum shares even when some users do not report theirs.');
expect($result['operators_online'] === 2, 'NMDC pinger should record the operator count from OpList.');
expect($result['observed_users'] === ['User1' => 123, 'User2' => 456, 'User3' => null],
    'NMDC ping results should retain users whose share could not be read.');
expect($result['observed_clients'] === [
    ['client' => 'DC++', 'version' => '0.699', 'count' => 1],
    ['client' => 'AirDC++', 'version' => '4.20', 'count' => 1],
], 'NMDC ping results should aggregate known client names and versions without nicknames.');
expect($result['hub_max_users'] === 250, 'VerliHub configured maximum users should be parsed separately.');
expect($result['hub_min_share'] === 1048576, 'VerliHub minimum share should be parsed in bytes.');
expect($result['hub_server_version'] === 'VerliHub 1.2', 'VerliHub server version should be parsed.');
expect($presenceDuration >= 0.95, 'NMDC pinger should remain connected for its configured minimum presence time.');
expect($result['ping_ms'] + 100 < $presenceDuration * 1000,
    'NMDC ping latency should exclude the configured presence delay.');

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if ($server === false) {
    throw new RuntimeException('Could not create the empty NMDC test server: ' . $errorMessage, $errorCode);
}
$address = stream_socket_get_name($server, false);
$client = stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 1);
$peer = stream_socket_accept($server, 1);
fclose($server);
if ($client === false || $peer === false) {
    throw new RuntimeException('Could not connect to the empty NMDC test server: ' . $errorMessage, $errorCode);
}
fwrite($peer, '$Lock EXTENDEDPROTOCOLABCABCABCABC Pk=Hub|$Hello TestBot|$NickList|');
stream_socket_shutdown($peer, STREAM_SHUT_WR);
$emptyResult = ping_nmdc($client, 'TestBot', microtime(true), $profile, 5000);
expect($emptyResult['online_users'] === 0 && $emptyResult['shared_bytes'] === 0,
    'An empty NMDC NickList is a valid zero-user, zero-share result without requiring HubINFO.');
fclose($peer);
fclose($client);

expect(
    (function (): bool {
        try {
            wait_for_pinger_presence(microtime(true), ['presence_seconds' => 61]);
        } catch (RuntimeException) {
            return true;
        }
        return false;
    })(),
    'Pinger presence duration should reject values over 60 seconds.'
);

if (in_array('tiger192,3', hash_algos(), true)) {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    if ($server === false) {
        throw new RuntimeException('Could not create the local ADC test server: ' . $errorMessage, $errorCode);
    }
    $address = stream_socket_get_name($server, false);
    $client = stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 1);
    $peer = stream_socket_accept($server, 1);
    fclose($server);
    if ($client === false || $peer === false) {
        throw new RuntimeException('Could not connect to the local ADC test server: ' . $errorMessage, $errorCode);
    }
    $server = $peer;
    $salt = str_repeat("\x12", 24);
    fwrite($server, "ISUP ADBASE ADTIGR\nISID ABCD\nISTA 200 accepted\nIGPA ABCD " . base32_encode_bytes($salt)
        . "\nIINF ABCD NIADC\\sHub\nBINF EFGH NIADC\\sUser SS123 APAirDC++ VE4.20\n"
        . "BINF IJKL NIADC\\sUserWithoutShare\n");
    stream_socket_shutdown($server, STREAM_SHUT_WR);
    $adcProfile = [
        'description' => 'Test pinger', 'version' => '1.234', 'email' => '',
        'password' => 'test-hub-secret', 'presence_seconds' => 1, 'reported_share_bytes' => 1234,
    ];
    $pingStartedAt = microtime(true);
    $result = ping_adc($client, 'TestBot', microtime(true), $adcProfile, 5000);
    $presenceDuration = microtime(true) - $pingStartedAt;
    stream_set_blocking($server, false);
    $sent = stream_get_contents($server);
    $expectedPasswordHash = base32_encode_bytes(hash('tiger192,3', 'test-hub-secret' . $salt, true));
    expect(str_contains($sent, "BINF ABCD PD"),
        'ADC pinger should use the session ID assigned by the hub when sending its identity.');
    expect(str_contains($sent, "APHublist\\sPHP SS1234 SF0 SL1 HN1\n"),
        'ADC pinger should advertise its configured measurement share in BINF.');
    expect(str_contains($sent, 'HPAS ABCD ' . $expectedPasswordHash . "\n"), 'ADC pinger should answer password challenges using Tiger and base32.');
    expect($result['observed_users'] === ['ADC User' => 123, 'ADC UserWithoutShare' => null]
        && $result['shared_bytes'] === 123,
        'ADC ping results should sum reported shares when some users omit theirs.');
    expect($result['observed_clients'] === [
        ['client' => 'AirDC++', 'version' => '4.20', 'count' => 1],
    ], 'ADC ping results should aggregate application and version fields without nicknames.');
    expect($presenceDuration >= 0.95, 'ADC pinger should remain connected for its configured minimum presence time.');
    expect($result['ping_ms'] + 100 < $presenceDuration * 1000,
        'ADC ping latency should exclude the configured presence delay.');
    fclose($server);
    fclose($client);

    $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    if ($server === false) {
        throw new RuntimeException('Could not create the local ADC partial-result test server: ' . $errorMessage, $errorCode);
    }
    $address = stream_socket_get_name($server, false);
    $client = stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 1);
    $peer = stream_socket_accept($server, 1);
    fclose($server);
    if ($client === false || $peer === false) {
        throw new RuntimeException('Could not connect to the local ADC partial-result test server: ' . $errorMessage, $errorCode);
    }
    fwrite($peer, "ISUP ADBASE ADTIGR\nISID ABCD\nIINF NIADC\\sHub\nBINF EFGH NIADC\\sUser SS123\n");
    $partialProfile = [
        'description' => 'Test pinger', 'version' => '1.234', 'email' => '',
        'password' => '', 'presence_seconds' => 1,
    ];
    $partialResult = ping_adc($client, 'TestBot', microtime(true), $partialProfile, 1200);
    expect($partialResult['hub_name'] === 'ADC Hub' && $partialResult['online_users'] === 1
        && is_string($partialResult['requirement_note']),
        'ADC timeout should preserve hub information and users received before the deadline.');
    fclose($peer);
    fclose($client);

    $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    if ($server === false) {
        throw new RuntimeException('Could not create the ADC handshake-only test server: ' . $errorMessage, $errorCode);
    }
    $address = stream_socket_get_name($server, false);
    $client = stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 1);
    $peer = stream_socket_accept($server, 1);
    fclose($server);
    if ($client === false || $peer === false) {
        throw new RuntimeException('Could not connect to the ADC handshake-only test server: ' . $errorMessage, $errorCode);
    }
    fwrite($peer, "ISUP ADBASE ADTIGR\nISID ABCD\n");
    stream_socket_shutdown($peer, STREAM_SHUT_WR);
    $handshakeOnlyResult = ping_adc($client, 'TestBot', microtime(true), $partialProfile, 1200);
    expect($handshakeOnlyResult['hub_name'] === null && $handshakeOnlyResult['online_users'] === null,
        'ADC handshake success must not depend on optional hub metadata or user-list frames.');
    fclose($peer);
    fclose($client);
}

echo "Protocol smoke tests passed.\n";
