<?php

require_once dirname(__DIR__) . '/tools/database/class-handoff-raw-context-compactor.php';
$compactor = new Kiwi_Handoff_Raw_Context_Compactor(); $checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) { throw new RuntimeException($message); } $checks++;
};
$defaults = array_fill_keys(Kiwi_Handoff_Raw_Context_Compactor::COLUMNS, '');
$defaults['ua_ch_supported'] = '0'; $defaults['ua_ch_mobile'] = '0';
$inspect = static function (string $raw, array $fields = []) use ($compactor, $defaults): array {
    return $compactor->inspect(array_replace($defaults, $fields, ['raw_context' => $raw]));
};
foreach (['{"ua_client_hints":[]}', '{"ua_client_hints":{}}',
    '{"ua_client_hints":{"ua_ch_supported":false,"ua_ch_mobile":"0"}}'] as $raw) {
    $r = $inspect($raw); $check($r['reason'] === 'ready' && $r['raw_context'] === '{}', 'Writer empty/default representation');
}
foreach ([false, true, 0, 1, 0.0, 1.0, '0', '1'] as $flag) {
    $r = $inspect(json_encode(['ua_client_hints' => ['ua_ch_supported' => $flag]], JSON_PRESERVE_ZERO_FRACTION),
        ['ua_ch_supported' => (int) $flag]);
    $check($r['reason'] === 'ready', 'Unambiguous boolean representation');
}
foreach (['true', 'false', '', null, 2, [], new stdClass()] as $flag) {
    $check($inspect(json_encode(['ua_client_hints' => ['ua_ch_supported' => $flag]]))['reason'] === 'hint_mismatch', 'Ambiguous flag is rejected');
}
foreach (Kiwi_Handoff_Raw_Context_Compactor::COLUMNS as $i => $column) {
    $value = $i < 2 ? 1 : 'Écran 東京';
    $raw = json_encode(['event_value' => 'Ä 😀', 'ua_client_hints' => [$column => $value], 'extra' => ['type' => (object) []]], JSON_UNESCAPED_UNICODE);
    $r = $inspect($raw, [$column => $value]);
    $check($r['reason'] === 'ready' && $r['bytes_before'] === strlen($raw)
        && $r['bytes_after'] === strlen($r['raw_context']), 'Each of seven columns and UTF-8 bytes');
    $before = json_decode($raw); unset($before->ua_client_hints);
    $check($before == json_decode($r['raw_context']), 'Outer JSON types and contents retained');
    $check($inspect($r['raw_context'])['reason'] === 'already_compact', 'Idempotent second inspection');
    $check($inspect($raw)['reason'] === 'hint_mismatch', 'Missing column value cannot justify removal');
}
foreach (['{"ua_client_hints":{},"event_value":1.00,"big":123456789012345678901234567890}',
    '{ "event_value":-0.0 , "ua_client_hints":[] , "extra": {"ua_client_hints":"keep"} }',
    '{"extra":[{},[],1,"é"], "ua_client_hints":{} }'] as $raw) {
    $r = $inspect($raw); $check($r['reason'] === 'ready', 'Any top-level position');
    $check(strpos($r['raw_context'], '1.00') !== false || strpos($r['raw_context'], '-0.0') !== false
        || strpos($r['raw_context'], '"é"') !== false, 'Retained lexemes are byte-preserved');
}
$cases = [
    ['{"ua_client_hints":{},"ua_client_hints":{}}', 'duplicate_key'],
    ['{"ua_client_hints":{},"ua_client_\\u0068ints":{}}', 'duplicate_key'],
    ['{"ua_client_hints":{"ua_ch_mobile":0,"ua_ch_mobile":1}}', 'duplicate_key'],
    ['{"ua_client_hints":{},"outer":{"x":1,"x":2}}', 'duplicate_key'],
    ['{"ua_client_hints":{"future":"keep"}}', 'unknown_hint_field'],
    ['{"ua_client_hints":[0]}', 'unexpected_hint_type'],
    ['{"ua_client_hints":null}', 'unexpected_hint_type'],
    ['{"ua_client_hints":{"ua_ch_platform":0}}', 'hint_mismatch'],
    ['{"ua_client_hints":{"ua_ch_platform":"android"}}', 'hint_mismatch'],
    ['{"ua_client_hints":{"ua_ch_model":null}}', 'hint_mismatch'],
    ['{"ua_client_hints":{', 'invalid_json'], ['[]', 'context_not_object'],
    ['{"event_value":true}', 'already_compact'], ['', 'empty_context'],
];
foreach ($cases as [$raw, $reason]) { $check($inspect($raw, ['ua_ch_platform' => $reason === 'hint_mismatch' ? 'Android' : ''])['reason'] === $reason, $reason); }
$check($inspect('{"ua_client_hints":[]}', ['ua_ch_brands' => null, 'ua_ch_full_version_list' => null])['reason'] === 'ready', 'Nullable TEXT defaults');
$check($inspect('{"ua_client_hints":[]}', ['ua_ch_platform' => null])['reason'] === 'unexpected_column_type', 'Non-nullable column cannot be guessed');
echo "HANDOFF_COMPACTOR_TESTS_PASSED checks={$checks}\n";
