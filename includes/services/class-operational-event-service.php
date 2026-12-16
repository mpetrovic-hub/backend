<?php

if (!defined('ABSPATH')) {
    exit;
}

class Kiwi_Operational_Event_Service
{
    private const SEVERITIES = ['info', 'warning', 'error', 'critical'];
    private const LIFECYCLE_ACTIONS = ['raised', 'repeated', 'resolved'];
    private const SENSITIVE_KEYS = [
        'authorization',
        'api_key',
        'access_token',
        'token',
        'client_secret',
        'secret',
        'password',
        'passwd',
    ];

    private $repository;

    public function __construct(?Kiwi_Operational_Event_Repository $repository = null)
    {
        $this->repository = $repository instanceof Kiwi_Operational_Event_Repository
            ? $repository
            : new Kiwi_Operational_Event_Repository();
    }

    public function record_failure(array $event): bool
    {
        return $this->record_failure_action($event) !== '';
    }

    public function get_open_incidents(array $filters = [], int $limit = 100): ?array
    {
        try {
            return $this->repository->get_open_incidents($filters, $limit);
        } catch (Throwable $error) {
            return null;
        }
    }

    public function get_latest_event_for_correlation(string $correlation_key, bool $require_read = false): ?array
    {
        $correlation_key = $this->normalize_key($correlation_key, 191);
        if ($correlation_key === '') {
            return null;
        }

        try {
            return $this->repository->find_latest_by_correlation_key($correlation_key);
        } catch (Throwable $error) {
            if ($require_read) {
                throw $error;
            }
            return null;
        }
    }

    public function has_confirmed_failure(string $correlation_key, string $idempotency_key): bool
    {
        $row = $this->repository->find_by_idempotency_key($idempotency_key);
        if ($row === null) {
            return false;
        }
        if (($row['correlation_key'] ?? '') !== $correlation_key
            || !in_array($row['lifecycle_action'] ?? '', ['raised', 'repeated'], true)) {
            throw new RuntimeException('Operational event key has an unexpected lifecycle record.');
        }
        return true;
    }

    public function has_confirmed_legacy_failure(
        string $correlation_key,
        string $reference_id,
        string $reason_code,
        DateTimeImmutable $start,
        DateTimeImmutable $end
    ): bool {
        return $this->repository->has_legacy_failure_observed_between($correlation_key, $reference_id, $reason_code, $start, $end);
    }

    public function record_failure_action(array $event): string
    {
        return $this->record_failure_action_conditionally($event, null);
    }

    public function record_failure_action_if(array $event, callable $should_persist,
        ?Kiwi_Database_Lock_Guard $required_lock = null): string
    {
        return $this->record_failure_action_conditionally($event, $should_persist, $required_lock);
    }

    private function record_failure_action_conditionally(
        array $event,
        ?callable $should_persist,
        ?Kiwi_Database_Lock_Guard $required_lock = null
    ): string
    {
        $correlation_key = $this->normalize_key((string) ($event['correlation_key'] ?? ''), 191);
        if ($correlation_key === '') {
            return '';
        }

        try {
            $transition = $this->repository->with_correlation_lifecycle_lock(
                $correlation_key,
                function () use ($event, $correlation_key, $should_persist, $required_lock): array {
                    $latest = $this->repository->find_latest_by_correlation_key($correlation_key);
                    if (is_callable($should_persist) && !$should_persist($latest)) {
                        return ['action' => 'none', 'row' => null];
                    }
                    $lifecycle_action = is_array($latest)
                        && in_array((string) ($latest['lifecycle_action'] ?? ''), ['raised', 'repeated'], true)
                            ? 'repeated'
                            : 'raised';
                    if (!empty($event['scope_idempotency_to_lifecycle'])) {
                        $base_key = (string) ($event['idempotency_key'] ?? '');
                        if ($base_key !== '' && is_array($latest)) {
                            $latest_action = (string) ($latest['lifecycle_action'] ?? '');
                            $latest_key = (string) ($latest['idempotency_key'] ?? '');
                            $event['idempotency_key'] = in_array($latest_action, ['raised', 'repeated'], true)
                                && $latest_key !== ''
                                    ? $latest_key
                                    : 'operational_failure_cycle_' . hash(
                                        'sha256',
                                        $base_key . ':' . (string) ($latest['id'] ?? '')
                                    );
                        }
                    }
                    unset($event['scope_idempotency_to_lifecycle']);
                    $event['lifecycle_action'] = $lifecycle_action;
                    $row = $this->build_row($event, $correlation_key);
                    if ($row === null) {
                        return ['action' => '', 'row' => null];
                    }
                    if ($lifecycle_action === 'repeated') {
                        if (is_callable($should_persist)) {
                            $persisted_id = $required_lock === null ? $this->repository->insert_event($row)
                                : $this->repository->insert_event_if_lock_owned($row, $required_lock);
                            if ($persisted_id <= 0) {
                                return ['action' => '', 'row' => null];
                            }
                            $persisted = $this->repository->find_latest_by_correlation_key(
                                $correlation_key
                            );
                            $persisted_action = is_array($persisted)
                                ? (string) ($persisted['lifecycle_action'] ?? '')
                                : '';

                            return [
                                // A retry may deduplicate to its original raised event.
                                'action' => is_array($persisted) && (int) $persisted['id'] === $persisted_id
                                    && in_array($persisted_action, ['raised', 'repeated'], true)
                                        ? $persisted_action : '',
                                'row' => null,
                                'persisted' => true,
                            ];
                        }

                        return ['action' => 'repeated', 'row' => $row];
                    }
                    if (($required_lock === null ? $this->repository->insert_event($row)
                        : $this->repository->insert_event_if_lock_owned($row, $required_lock)) <= 0) {
                        return ['action' => '', 'row' => null];
                    }

                    $persisted = $this->repository->find_latest_by_correlation_key($correlation_key);
                    $persisted_action = is_array($persisted)
                        ? (string) ($persisted['lifecycle_action'] ?? '')
                        : '';

                    return [
                        'action' => in_array($persisted_action, ['raised', 'repeated'], true)
                            ? $persisted_action
                            : '',
                        'row' => null,
                    ];
                }
            );
            if (!is_array($transition)) {
                return '';
            }
            $lifecycle_action = (string) $transition['action'];
            if ($lifecycle_action === 'none') {
                return 'none';
            }
            if ($lifecycle_action === '') {
                return '';
            }
            if ($lifecycle_action !== 'repeated') {
                return $lifecycle_action;
            }
            if (!empty($transition['persisted'])) {
                return 'repeated';
            }

            $row = $transition['row'] ?? null;
            if (!is_array($row)) {
                return '';
            }
            $this->repository->insert_event_if_correlation_open($row);
            $persisted = $this->repository->find_latest_by_correlation_key($correlation_key);
            $persisted_action = is_array($persisted)
                ? (string) ($persisted['lifecycle_action'] ?? '')
                : '';

            return in_array($persisted_action, ['raised', 'repeated'], true)
                ? $persisted_action
                : ($lifecycle_action === 'repeated' && $persisted_action === 'resolved' ? 'none' : '');
        } catch (Throwable $error) {
            return '';
        }
    }

    public function record_failure_if_open_action(array $event): string
    {
        $correlation_key = $this->normalize_key((string) ($event['correlation_key'] ?? ''), 191);
        if ($correlation_key === '') {
            return '';
        }

        try {
            $event['lifecycle_action'] = 'repeated';
            $row = $this->build_row($event, $correlation_key);
            if ($row === null) {
                return '';
            }
            $this->repository->insert_event_if_correlation_open($row);
            $latest = $this->repository->find_latest_by_correlation_key($correlation_key);
            if (!is_array($latest)
                || !in_array((string) ($latest['lifecycle_action'] ?? ''), ['raised', 'repeated'], true)
            ) {
                return is_array($latest) ? 'none' : '';
            }

            return (string) $latest['lifecycle_action'];
        } catch (Throwable $error) {
            return '';
        }
    }

    public function record_recovery(array $event): bool
    {
        return $this->record_recovery_action($event) !== '';
    }

    public function record_recovery_action(array $event): string
    {
        return $this->record_recovery_action_conditionally($event, null);
    }

    public function record_recovery_action_if(array $event, callable $should_persist,
        ?Kiwi_Database_Lock_Guard $required_lock = null): string
    {
        return $this->record_recovery_action_conditionally($event, $should_persist, $required_lock);
    }

    private function record_recovery_action_conditionally(
        array $event,
        ?callable $should_persist,
        ?Kiwi_Database_Lock_Guard $required_lock = null
    ): string
    {
        $correlation_key = $this->normalize_key((string) ($event['correlation_key'] ?? ''), 191);
        if ($correlation_key === '') {
            return '';
        }

        try {
            return (string) $this->repository->with_correlation_lifecycle_lock(
                $correlation_key,
                function () use ($event, $correlation_key, $should_persist, $required_lock): string {
                    $latest = $this->repository->find_latest_by_correlation_key($correlation_key);
                    if (is_callable($should_persist) && !$should_persist($latest)) {
                        return 'none';
                    }
                    if (!is_array($latest)
                        || !in_array((string) ($latest['lifecycle_action'] ?? ''), ['raised', 'repeated'], true)
                    ) {
                        return 'none';
                    }

                    $event['lifecycle_action'] = 'resolved';
                    $event['idempotency_key'] = 'operational_recovery_' . hash(
                        'sha256',
                        $correlation_key . ':' . (string) ($latest['id'] ?? '')
                    );

                    if (!$this->persist($event, $correlation_key, $required_lock)) { return ''; }
                    $persisted = $this->repository->find_latest_by_correlation_key($correlation_key);
                    return is_array($persisted)
                        && ($persisted['lifecycle_action'] ?? '') === 'resolved'
                        && ($persisted['idempotency_key'] ?? '') === $event['idempotency_key']
                            ? 'resolved' : '';
                }
            );
        } catch (Throwable $error) {
            return '';
        }
    }

    public function record(array $event): bool
    {
        $correlation_key = $this->normalize_key((string) ($event['correlation_key'] ?? ''), 191);

        try {
            return $this->persist($event, $correlation_key);
        } catch (Throwable $error) {
            return false;
        }
    }

    private function persist(array $event, string $correlation_key, ?Kiwi_Database_Lock_Guard $required_lock = null): bool
    {
        $row = $this->build_row($event, $correlation_key);
        return is_array($row) && ($required_lock === null ? $this->repository->insert_event($row)
            : $this->repository->insert_event_if_lock_owned($row, $required_lock)) > 0;
    }

    private function build_row(array $event, string $correlation_key): ?array
    {
        $area = $this->normalize_key((string) ($event['area'] ?? ''), 64);
        $event_type = $this->normalize_key((string) ($event['event_type'] ?? ''), 100);
        $severity = strtolower(trim((string) ($event['severity'] ?? 'error')));
        $lifecycle_action = strtolower(trim((string) ($event['lifecycle_action'] ?? 'raised')));
        $message = $this->truncate(
            $this->mask_credentials(trim((string) ($event['message'] ?? ''))),
            500
        );

        if ($area === '' || $event_type === '' || $correlation_key === '' || $message === ''
            || !in_array($severity, self::SEVERITIES, true)
            || !in_array($lifecycle_action, self::LIFECYCLE_ACTIONS, true)
        ) {
            return null;
        }

        $context = isset($event['context']) && is_array($event['context'])
            ? $this->redact_value($event['context'])
            : [];
        $context_json = empty($context) ? null : $this->encode_context($context);
        $raw_error_text = array_key_exists('raw_error_text', $event)
            ? $this->sanitize_raw_error((string) $event['raw_error_text'])
            : null;
        $now = $this->current_time_mysql();

        return [
            'occurred_at' => $this->normalize_datetime((string) ($event['occurred_at'] ?? '')) ?: $now,
            'created_at' => $now,
            'area' => $area,
            'severity' => $severity,
            'event_type' => $event_type,
            'lifecycle_action' => $lifecycle_action,
            'idempotency_key' => $this->normalize_optional_key((string) ($event['idempotency_key'] ?? ''), 191),
            'correlation_key' => $correlation_key,
            'reference_type' => $this->normalize_key((string) ($event['reference_type'] ?? ''), 64),
            'reference_id' => $this->truncate(trim((string) ($event['reference_id'] ?? '')), 191),
            'message' => $message,
            'raw_error_text' => $raw_error_text === '' ? null : $raw_error_text,
            'context_json' => $context_json,
        ];
    }

    private function redact_value($value, string $key = '')
    {
        if ($this->is_sensitive_key($key)) {
            return '[redacted]';
        }

        if (is_array($value)) {
            $copy = [];
            foreach ($value as $child_key => $child_value) {
                $copy[$child_key] = $this->redact_value($child_value, (string) $child_key);
            }

            return $copy;
        }

        if (is_object($value)) {
            return $this->redact_value((array) $value, $key);
        }

        if (is_string($value)) {
            return $this->mask_credentials($value);
        }

        return $value;
    }

    private function sanitize_raw_error(string $text): string
    {
        return $this->truncate($this->mask_credentials($text), 4000);
    }

    /** Also protects compact diagnostics stored by a producer before its event is recorded. */
    public function mask_credentials(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $sensitive = '(?:(?:[a-z0-9]+[_-])*(?:authorizations?|auths?|authentications?|oauths?|bearers?|api[_-]?keys?|access[_-]?tokens?|client[_-]?secrets?|passwords?|passwds?|secrets?|tokens?|credentials?|digests?|signatures?|hmacs?|nonces?|otps?|pins?|verification[_-]?codes?|private[_-]?keys?|key[_-]?materials?|signing[_-]?keys?|encryption[_-]?keys?|secret[_-]?keys?|cookies?|set[_-]?cookies?|session[_-]?cookies?|session[_-]?ids?|sessionids?|phpsessids?|logged[_-]?in)(?:[_-][a-z0-9]+)*)';
        $masked = preg_replace('/\b(cookie|set-cookie)\s*([:=])[^\r\n]*/i', '$1$2 [redacted]', $text);
        $masked = is_string($masked) ? $masked : '[credential content removed]';
        $masked = preg_replace('/\b(authorization|proxy-authorization)\s*([:=])[^\r\n]*/i', '$1$2 [redacted]', $masked);
        $masked = is_string($masked) ? $masked : '[credential content removed]';
        $masked = preg_replace(
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?-----END [A-Z0-9 ]*PRIVATE KEY-----/is',
            '[redacted]',
            $masked
        );
        $masked = is_string($masked) ? $masked : '[credential content removed]';
        $masked = preg_replace(
            '/(' . $sensitive . '\s*["\']?\s*[:=]\s*)"(?:\\\\.|[^"\\\\])*"/i',
            '$1[redacted]',
            $masked
        );
        $masked = is_string($masked) ? $masked : '[credential content removed]';
        $masked = preg_replace(
            "/(" . $sensitive . "\\s*[\"']?\\s*[:=]\\s*)'(?:\\\\\\\\.|[^'\\\\\\\\])*'/i",
            '$1[redacted]',
            $masked
        );
        $masked = is_string($masked) ? $masked : '[credential content removed]';
        if (preg_match('/' . $sensitive . '\s*["\']?\s*[:=]\s*["\']/i', $masked) === 1) {
            return '[credential content removed]';
        }
        $masked = preg_replace(
            '/(' . $sensitive . '\s*["\']?\s*[:=]\s*)(?!["\'])(.*?)(?=\s+[a-z][a-z0-9_.-]*\s*[:=]|[,;\r\n]|$)/i',
            '$1[redacted]',
            $masked
        );
        $masked = is_string($masked) ? $masked : '[credential content removed]';

        if (preg_match('/' . $sensitive . '/i', $masked) === 1
            && preg_match('/' . $sensitive . '\s*["\']?\s*[:=]/i', $masked) !== 1
        ) {
            $masked = '[credential content removed]';
        }

        return $masked;
    }

    private function encode_context(array $context): string
    {
        $json = function_exists('wp_json_encode') ? wp_json_encode($context) : json_encode($context);
        $json = is_string($json) ? $json : '{}';

        if (strlen($json) > 16384) {
            return '{"context_omitted":"size_limit_exceeded"}';
        }

        return $json;
    }

    private function is_sensitive_key(string $key): bool
    {
        $key = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', trim($key));
        $key = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', trim($key));
        $key = strtolower(preg_replace('/[^a-z0-9]+/i', '_', (string) $key) ?? '');
        $collapsed_key = str_replace('_', '', $key);

        return in_array($key, self::SENSITIVE_KEYS, true)
            || preg_match(
                '/(?:^|_)(?:authorizations?|auths?|authentications?|oauths?|bearers?|api_keys?|access_tokens?|tokens?|client_secrets?|secrets?|passwords?|passwds?|credentials?|digests?|signatures?|hmacs?|nonces?|otps?|pins?|verification_codes?|private_keys?|key_materials?|signing_keys?|encryption_keys?|secret_keys?|cookies?|set_cookies?|session_cookies?|session_ids?|sessionids?|phpsessids?|logged_in)(?:_|$)/',
                $key
            ) === 1
            || preg_match(
                '/(?:authorization|authentication|oauth|bearer|apikey|accesstoken|token|clientsecret|password|passwd|secret|credential|digest|signature|hmac|nonce|otp|pin|verificationcode|privatekey|keymaterial|signingkey|encryptionkey|secretkey|cookie|setcookie|sessioncookie|sessionid|phpsessid|loggedin)s?$/',
                $collapsed_key
            ) === 1;
    }

    private function normalize_key(string $value, int $limit): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9_]+/', '_', $value);
        $value = is_string($value) ? trim($value, '_') : '';

        return $this->truncate($value, $limit);
    }

    private function normalize_optional_key(string $value, int $limit): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $this->truncate($value, $limit);
    }

    private function normalize_datetime(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) === 1 ? $value : '';
    }

    private function truncate(string $value, int $limit): string
    {
        return function_exists('mb_substr') ? mb_substr($value, 0, $limit) : substr($value, 0, $limit);
    }

    private function current_time_mysql(): string
    {
        return function_exists('current_time') ? (string) current_time('mysql') : gmdate('Y-m-d H:i:s');
    }
}
