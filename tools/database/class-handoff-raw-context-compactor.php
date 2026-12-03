<?php

/** Lossless removal of one proven duplicate; no re-encoding of the retained JSON. */
final class Kiwi_Handoff_Raw_Context_Compactor
{
    public const COLUMNS = ['ua_ch_supported', 'ua_ch_mobile', 'ua_ch_platform',
        'ua_ch_platform_version', 'ua_ch_model', 'ua_ch_brands', 'ua_ch_full_version_list'];

    public function inspect(array $row): array
    {
        $raw = $row['raw_context'] ?? null;
        if (!is_string($raw) || $raw === '') { return ['reason' => 'empty_context']; }
        try {
            $object = json_decode($raw, false, 128, JSON_THROW_ON_ERROR);
            if (!$object instanceof stdClass) { return ['reason' => 'context_not_object']; }
            preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|[{}\[\],:]|[^\s{}\[\],:]+/s', $raw, $matches, PREG_OFFSET_CAPTURE);
            $tokens = $matches[0]; $position = 0; $removal = null;
            $this->visit($tokens, $position, 0, $removal);
        } catch (JsonException $error) { return ['reason' => 'invalid_json']; }
        catch (RuntimeException $error) { return ['reason' => 'duplicate_key']; }
        if (!property_exists($object, 'ua_client_hints')) { return ['reason' => 'already_compact']; }
        $hints = $object->ua_client_hints;
        if ($hints === []) { $hints = new stdClass(); }
        if (!$hints instanceof stdClass) { return ['reason' => 'unexpected_hint_type']; }
        if (array_diff(array_keys(get_object_vars($hints)), self::COLUMNS)) { return ['reason' => 'unknown_hint_field']; }
        foreach (self::COLUMNS as $index => $column) {
            if (!array_key_exists($column, $row)) { return ['reason' => 'missing_column']; }
            $stored = $row[$column];
            if ($index < 2) {
                $expected = $this->flag($stored);
                if ($expected === null) { return ['reason' => 'unexpected_column_type']; }
                $actual = property_exists($hints, $column) ? $this->flag($hints->{$column}) : 0;
                if ($actual === null || $actual !== $expected) { return ['reason' => 'hint_mismatch']; }
            } else {
                // Only these nullable TEXT columns have a NULL schema default.
                if ($stored === null && in_array($column, ['ua_ch_brands', 'ua_ch_full_version_list'], true)) { $stored = ''; }
                if (!is_string($stored)) { return ['reason' => 'unexpected_column_type']; }
                $actual = property_exists($hints, $column) ? $hints->{$column} : '';
                if (!is_string($actual) || $actual !== $stored) { return ['reason' => 'hint_mismatch']; }
            }
        }
        if ($removal === null) { return ['reason' => 'invalid_json']; }
        $compacted = substr($raw, 0, $removal[0]) . substr($raw, $removal[1]);
        return ['reason' => 'ready', 'raw_context' => $compacted,
            'bytes_before' => strlen($raw), 'bytes_after' => strlen($compacted)];
    }

    private function flag($value): ?int
    {
        if (in_array($value, [false, 0, 0.0, '0'], true)) { return 0; }
        if (in_array($value, [true, 1, 1.0, '1'], true)) { return 1; }
        return null;
    }

    /** JSON is already syntactically valid. Walk tokens to reject escaped duplicate names too. */
    private function visit(array &$tokens, int &$position, int $depth, ?array &$removal): void
    {
        $kind = $tokens[$position++][0];
        if ($kind !== '{' && $kind !== '[') { return; }
        $end = $kind === '{' ? '}' : ']'; $seen = []; $previous_comma = null;
        while ($tokens[$position][0] !== $end) {
            $start = $tokens[$position][1]; $key = null;
            if ($kind === '{') {
                $key = json_decode($tokens[$position++][0], true, 2, JSON_THROW_ON_ERROR);
                if (isset($seen['key:' . $key])) { throw new RuntimeException('duplicate_key'); }
                $seen['key:' . $key] = true;
                $position++; // colon
            }
            $this->visit($tokens, $position, $depth + 1, $removal);
            $last = $tokens[$position - 1]; $finish = $last[1] + strlen($last[0]);
            $next_comma = $tokens[$position][0] === ',' ? $tokens[$position][1] : null;
            if ($depth === 0 && $key === 'ua_client_hints') {
                $removal = $next_comma !== null ? [$start, $next_comma + 1]
                    : ($previous_comma !== null ? [$previous_comma, $finish] : [$start, $finish]);
            }
            if ($next_comma !== null) { $previous_comma = $next_comma; $position++; }
        }
        $position++;
    }
}
