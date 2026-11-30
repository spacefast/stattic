<?php
declare(strict_types=1);

// THE runtime log writer.
//
// Everything a space's own code prints lands in PHP's error log: a Zero
// mutation's console output, a PHP function's uncaught throwable, and a
// Cloudflare Worker's tail events, which reach the box by calling back to this
// origin (runtime/functions-relay.php) after the worker's response has gone
// out. It has to be that file: the provider ships the PHP error log off the box
// and serves it back through its log API, and it ships nothing else.
//
// One line per record, always. The provider's shipper indexes by line, so a
// record carrying a raw newline arrives as two documents and the second is
// garbage. JSON encoding guarantees that; the marker lets the reader find our
// record inside a message the shipper may have prefixed. The reader is
// `decodeRuntimeLogRecord` in apps/control-plane/src/wp-cloud/observability.ts.
//
// Writing is a local append with no lock, no network and no retry, so the log
// never sits in a request's way.

// Must match RUNTIME_LOG_MARKER in the control plane. The version digit is part
// of the marker because these lines live 28 days in a log we do not own: a
// changed record shape needs a new marker, never a silent reinterpretation of
// what an older runtime wrote.
const SPACEFAST_RUNTIME_LOG_MARKER = 'sf-log/1 ';

// The provider's index truncates long messages, and a truncated line never
// closes its JSON. Bounding the two tenant-controlled fields keeps a record
// whole.
const SPACEFAST_RUNTIME_LOG_MESSAGE_MAX_BYTES = 4096;
const SPACEFAST_RUNTIME_LOG_METADATA_MAX_BYTES = 4096;

// Where a line was written, under a reserved metadata key rather than a new
// top-level field: control planes parse records strictly, runtime promotion
// lags control-plane deploys, and lines live 28 days, so a new top-level key
// would make an older or rolled-back reader drop every line. Older readers pass
// metadata through untouched. The reader lifts it to the entry's `source`.
const SPACEFAST_RUNTIME_LOG_SOURCE_KEY = 'spacefast.source';
const SPACEFAST_RUNTIME_LOG_SOURCES = ['box', 'worker', 'job', 'connector'];

// The contract's four levels, plus the aliases real tail streams emit. An
// unknown level resolves to `info` rather than dropping the line.
const SPACEFAST_RUNTIME_LOG_LEVELS = [
    'debug' => 'debug',
    'info' => 'info',
    'log' => 'info',
    'notice' => 'info',
    'warn' => 'warn',
    'warning' => 'warn',
    'error' => 'error',
    'fatal' => 'error',
];

function _stattic_runtime_log_level(mixed $value): string
{
    $level = is_string($value) ? strtolower($value) : '';
    return SPACEFAST_RUNTIME_LOG_LEVELS[$level] ?? 'info';
}

function _stattic_runtime_log_string(mixed $value, int $maxBytes): ?string
{
    if (!is_string($value) || $value === '') {
        return null;
    }
    // App output is untrusted bytes: a byte that is not UTF-8 would make the
    // whole record fail to encode, so it becomes U+FFFD, and the cap cuts on a
    // character boundary.
    if (!mb_check_encoding($value, 'UTF-8')) {
        $value = (string) json_decode((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
    }
    return strlen($value) > $maxBytes ? mb_strcut($value, 0, $maxBytes, 'UTF-8') : $value;
}

/**
 * The message, rendered the way a developer expects to read it. A structured
 * logger hands over an object; JSON is what keeps it readable instead of
 * "[object Object]" or PHP's "Array".
 */
function _stattic_runtime_log_message(mixed $value): string
{
    if (is_string($value)) {
        $message = $value;
    } elseif ($value === null) {
        $message = '';
    } elseif (is_scalar($value)) {
        $message = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    } elseif ($value instanceof Throwable) {
        $message = get_class($value) . ': ' . $value->getMessage();
    } elseif ($value instanceof Stringable) {
        // Logging never runs into the caller: a __toString() that throws
        // leaves the class name instead.
        try {
            $message = (string) $value;
        } catch (Throwable) {
            $message = get_class($value);
        }
    } else {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $message = is_string($encoded) ? $encoded : '';
    }
    return (string) _stattic_runtime_log_string($message, SPACEFAST_RUNTIME_LOG_MESSAGE_MAX_BYTES);
}

/**
 * Metadata survives only if it is a JSON object that fits. An oversized or
 * wrongly-shaped bag is dropped rather than losing the whole record.
 */
function _stattic_runtime_log_metadata(mixed $value): array
{
    if (!is_array($value) || $value === [] || array_is_list($value)) {
        return [];
    }
    $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($encoded) || strlen($encoded) > SPACEFAST_RUNTIME_LOG_METADATA_MAX_BYTES) {
        return [];
    }
    return $value;
}

/**
 * The writer, not the record, names the source, so a tenant's metadata cannot
 * claim one. A line the box writes while WP-Cron or Action Scheduler runs is a
 * job's.
 */
function _stattic_runtime_log_source(string $source): string
{
    if (!in_array($source, SPACEFAST_RUNTIME_LOG_SOURCES, true)) {
        $source = 'box';
    }
    if ($source === 'box'
        && ((function_exists('wp_doing_cron') && wp_doing_cron()) || (defined('DOING_CRON') && DOING_CRON))) {
        return 'job';
    }
    return $source;
}

/**
 * `versionId` is the caller's to supply and never the record's: a worker naming
 * someone else's version must not be able to file its output under it. Every
 * other field is untrusted.
 *
 * `id` is minted here rather than derived on read: the provider's log has no
 * identity of its own, and a caller paging a window needs a stable key for a
 * line it may meet again at a page boundary.
 */
function _stattic_runtime_log_write(array $record, string $versionId, string $source = 'box'): void
{
    $timestamp = _stattic_runtime_log_timestamp($record['timestamp'] ?? null);
    // Stamped after the size cap so an oversized bag still says where it came from.
    $metadata = _stattic_runtime_log_metadata($record['metadata'] ?? null);
    $metadata[SPACEFAST_RUNTIME_LOG_SOURCE_KEY] = _stattic_runtime_log_source($source);
    $line = json_encode([
        'id' => bin2hex(random_bytes(12)),
        'timestamp' => $timestamp,
        'level' => _stattic_runtime_log_level($record['level'] ?? null),
        'requestId' => _stattic_runtime_log_string($record['requestId'] ?? null, 128),
        'versionId' => $versionId === '' ? null : $versionId,
        'handlerName' => _stattic_runtime_log_string($record['handlerName'] ?? null, 256),
        'message' => _stattic_runtime_log_message($record['message'] ?? null),
        'metadata' => (object) $metadata,
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($line)) {
        return;
    }
    error_log(SPACEFAST_RUNTIME_LOG_MARKER . $line);
}

/**
 * When the record was written, as the writer saw it. The provider's own
 * `@timestamp` marks when the line was *indexed*, minutes later, so only the
 * emitter's time orders a burst. An unusable value falls back to now rather
 * than dropping the line.
 */
function _stattic_runtime_log_timestamp(mixed $value): string
{
    if (is_string($value) && $value !== '') {
        $parsed = strtotime($value);
        if ($parsed !== false) {
            return gmdate('Y-m-d\TH:i:s.v\Z', $parsed);
        }
    }
    if (is_int($value) || is_float($value)) {
        // Tail streams report epoch milliseconds; anything outside a plausible
        // range is a broken clock, not a timestamp.
        $seconds = (int) ($value > 100000000000 ? $value / 1000 : $value);
        if ($seconds > 0 && $seconds < 4102444800) {
            return gmdate('Y-m-d\TH:i:s.v\Z', $seconds);
        }
    }
    return gmdate('Y-m-d\TH:i:s.v\Z');
}
