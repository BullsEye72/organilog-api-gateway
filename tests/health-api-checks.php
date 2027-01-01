<?php
declare(strict_types=1);

// Included by run.php; all files and credentials belong to its disposable installation.
[$status] = request($base, '/v1/status');
check($status === 401, 'Status must require authentication.');
[$status] = request($base, '/v1/status', 'unknown-key');
check($status === 401, 'Unknown keys must not read status.');
$usageBefore = file_get_contents($root . '/var/usage/admin.json');
[$status, $data] = request($base, '/v1/status', $admin);
check($status === 200 && $data['upstream']['state'] === 'unknown', 'Missing health state should report unknown.');
check(file_get_contents($root . '/var/usage/admin.json') === $usageBefore, 'Passive polling must not change usage counters.');
check(!is_file($root . '/var/upstream-health.json'), 'Passive polling must not create a health observation or reserve a probe.');

// This is the state format used by the older installation.
$healthFile = $root . '/var/upstream-health.json';
$state = json_encode([
    'generation' => 3, 'open_until' => time() + 60, 'probe_until' => 0,
    'failures' => 2, 'last_observed_at' => time(), 'last_ms' => 20, 'last_http_status' => 503,
    'last_failure' => ['at' => time(), 'code' => 'upstream_server_error', 'upstream_status' => 503],
]);
file_put_contents($healthFile, $state);
[$status, $data] = request($base, '/v1/status', $admin);
check($status === 200 && $data['upstream']['state'] === 'unavailable', 'Copied legacy health state must be recognized.');
check(file_get_contents($healthFile) === $state, 'Reading imported health state must preserve it byte for byte.');
[$status, $data, , $headers] = request($base, '/v1/account', $admin);
check($status === 503 && $data['error']['code'] === 'upstream_cooldown', 'An imported cooldown must stop proxy calls before cURL.');
check((int) ($headers['retry-after'] ?? 0) > 0 && $data['error']['retry_after'] > 0, 'Cooldown responses must include HTTP and JSON retry delays.');
[$status] = request($base, '/v1/status', $admin, 'POST');
check($status === 405, 'Status endpoint must reject writes.');
[$status, $data] = request($base, '/v1/admin/keys', $admin, 'POST', [
    'name' => 'passive-status', 'permissions' => [], 'rate_limit_per_minute' => 1,
]);
check($status === 201, 'Key administration must remain available during an upstream cooldown.');
$statusKey = $data['key'];
$statusId = $data['record']['id'];
for ($i = 0; $i < 3; $i++) {
    [$status] = request($base, '/v1/status', $statusKey);
    check($status === 200, 'A limited tool may poll local status without spending its request budget.');
}
[$status] = request($base, '/v1/catalog', $statusKey);
check($status === 200, 'Status polling must leave the tool request budget intact.');
$incident = [
    'at' => time() - 5, 'until' => time() + 30, 'code' => 'upstream_rate_limited',
    'upstream_status' => 429, 'calls_last_minute' => 10, 'key_name' => 'inventory', 'key_id' => 'k_1',
];
file_put_contents($healthFile, json_encode(['last_cooldown' => $incident, 'calls_by_second' => [time() => 4]]));
[$status, $data] = request($base, '/v1/status', $statusKey);
$publicIncident = $data['upstream']['last_cooldown'];
check($status === 200 && $data['upstream']['calls_last_minute'] === 4 && $publicIncident['upstream_status'] === 429,
    'Tool keys can monitor aggregate traffic and cooldowns.');
check(!array_key_exists('key_name', $publicIncident) && !array_key_exists('key_id', $publicIncident),
    'Tool keys cannot identify another caller.');
[$status, $data] = request($base, '/v1/status', $admin);
check($data['upstream']['last_cooldown']['key_name'] === 'inventory', 'Admin can identify the caller.');

// Cover renamed and duplicate keys, legacy entries, malformed lines and an entry spanning two read chunks.
$log = $root . '/var/logs/audit-' . date('Y-m') . '.jsonl';
$recent = ['ts' => date(DATE_ATOM), 'key_id' => $statusId, 'key' => 'previous-name'];
foreach ([
    ['ts' => date(DATE_ATOM, time() - 301), 'key_id' => $statusId, 'upstream_calls' => 100],
    $recent + ['upstream_calls' => 100, 'body' => str_repeat('x', 350000)],
    $recent + ['upstream_calls' => 3, 'body' => str_repeat('x', 66000)],
    ['ts' => date(DATE_ATOM), 'key' => 'passive-status', 'upstream_calls' => 100],
    ['ts' => date(DATE_ATOM), 'key' => 'passive-status', 'key_id' => 'k_2', 'upstream_calls' => 100],
] as $entry) {
    file_put_contents($log, json_encode($entry) . "\n", FILE_APPEND);
}
file_put_contents($log, "{malformed}\n", FILE_APPEND);
[$status] = request($base, '/v1/catalog', $statusKey);
if ($status === 200) { // A clock minute may have elapsed since the first catalog read.
    [$status] = request($base, '/v1/catalog', $statusKey);
}
check($status === 429, 'Rate limiting still applies to tool requests.');
[$status, $data] = request($base, '/v1/admin/keys', $admin);
$tool = array_values(array_filter($data['keys'], fn ($k) => $k['id'] === $statusId))[0];
check($status === 200 && $data['recent_seconds'] === 300 && isset($tool['usage']['this_minute']),
    'Key activity uses a five-minute window alongside the rate limiter.');
check($tool['usage']['recent'] === ['requests' => 2, 'rate_limited' => 1, 'upstream_calls' => 3],
    'Only recent activity for this stable key id counts, including rate-limit rejections.');
request($base, '/v1/admin/keys/' . $statusId, $admin, 'DELETE');
unlink($healthFile);
