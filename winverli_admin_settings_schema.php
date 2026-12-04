<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$source = __DIR__ . '/desktop-pinger/vendor/verlihub-d2216f138be4c987293f0a4e3e9131c52bdb2a6e/src/';
$header = file_get_contents($source . 'cdcconf.h');
$implementation = file_get_contents($source . 'cdcconf.cpp');
if (!is_string($header) || !is_string($implementation)) throw new RuntimeException('Cannot read engine configuration.');
preg_match_all('/^\s*(unsigned int|unsigned long|bool|int|double|string)\s+(\w+)/m', $header, $declarations, PREG_SET_ORDER);
$types = [];
foreach ($declarations as $declaration) $types[$declaration[2]] = $declaration[1];
$external = [
    'mS.mAddr' => 'string', 'mS.mAddr6' => 'string', 'mS.mPort' => 'unsigned int', 'mS.mExtra' => 'string',
    'mS.mTLSEnable' => 'bool', 'mS.mTLSAddr' => 'string', 'mS.mTLSWait' => 'unsigned int',
    'mS.mTLSCert' => 'string', 'mS.mTLSKey' => 'string', 'mS.mTLSOrg' => 'string',
    'mS.mTLSMail' => 'string', 'mS.mTLSHost' => 'string', 'mS.mTLSVer' => 'unsigned int',
    'mS.mTLSForce' => 'bool', 'mS.mTLSLog' => 'bool', 'mS.LastBCNick' => 'string',
    'mS.msLogLevel' => 'int', 'mS.mUseDNS' => 'int', 'mS.timer_conn_period' => 'int',
    'mS.timer_serv_period' => 'int', 'mS.mStepDelay' => 'unsigned int', 'mS.mNoConnDelay' => 'unsigned int',
    'mS.mNoReadTry' => 'unsigned int', 'mS.mNoReadDelay' => 'unsigned int',
    'mS.mChooseTimeOut' => 'unsigned int', 'mS.mAcceptNum' => 'unsigned int', 'mS.mAcceptTry' => 'unsigned int',
    'mS.mWorkerThreads' => 'unsigned int', 'mS.mHTTPThreads' => 'unsigned int',
    'mS.mProfiler.mEnabled' => 'bool', 'mS.mMaxLineLength' => 'unsigned long',
];
$protected = [
    'hub_encoding', 'hub_version', 'hub_host', 'hub_failover_hosts', 'extra_listen_ports',
    'hublist_host', 'hublist_port', 'update_check_git', 'update_check_period',
    'plugin_mod_class', 'send_crash_report', 'dns_lookup', 'report_dns_lookup',
    'adv_worker_threads', 'adv_http_threads', 'adv_conn_accept_num', 'adv_conn_accept_try',
    'adv_max_outbuf_size', 'adv_max_outfill_size', 'adv_max_unblock_size', 'adv_max_message_size',
];
$fields = [];
preg_match_all('/^\s*Add\("([^"]+)"\s*,\s*([^,\n]+?)(?:,|\);)/m', $implementation, $variables, PREG_SET_ORDER);
foreach ($variables as $variable) {
    [, $name, $member] = $variable;
    $member = trim($member);
    $base = preg_replace('/\[.*$/', '', $member);
    $type = str_starts_with($member, 'mS.') ? ($external[$member] ?? null) : ($types[$base] ?? null);
    if ($type === null && str_ends_with($member, '.tv_sec')) $type = 'int';
    if ($type === null) throw new RuntimeException('Unknown type: ' . $name . ' / ' . $member);
    $group = match (true) {
        preg_match('/^(hub_|opchat_|msg_|ban_extra_message|wrongpass_message|wrongip_message|bc_reply)/', $name) === 1 => 'identity',
        preg_match('/(flood|tban|clone|nullchars|drop_invalid|detect_ctm)/', $name) === 1 => 'protection',
        preg_match('/^(tag_|show_|desc_)/', $name) === 1 => 'clients',
        preg_match('/^(max_users|max_extra|min_share|max_share|min_class_use_hub|use_hub_)/', $name) === 1 => 'limits',
        preg_match('/(class|classdif|password|pass_|pwd_|regme|autoreg|autounreg)/', $name) === 1 => 'permissions',
        preg_match('/(search|chat|pm_|mcto|nick|cmd_)/', $name) === 1 => 'communication',
        preg_match('/^(cc_zone|ip_zone)/', $name) === 1 => 'zones',
        preg_match('/^(tls_|listen_|extra_listen)/', $name) === 1 => 'hosting',
        default => 'advanced',
    };
    $fields[$name] = [
        'type' => match ($type) { 'unsigned int', 'unsigned long' => 'uint', 'string' => 'text', default => $type },
        'group' => $group,
        'editable' => !in_array($name, $protected, true) && !preg_match('/^(listen_|tls_)/', $name),
    ];
}
foreach (['key', 'nick', 'login', 'myinfo', 'setpass'] as $name) {
    $fields['timeout_' . $name] = ['type' => 'double', 'group' => 'advanced', 'editable' => true];
}
ksort($fields, SORT_STRING);
echo json_encode($fields, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
