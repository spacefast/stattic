<?php
declare(strict_types=1);

require_once __DIR__ . '/../shared/native-process.php';

// Ownership boundary: Rust owns every immutable version byte and artifact.
// This file validates only the result envelope.

function _stattic_runtime_native_session_payload(array $session): array
{
    // A session reloaded from disk decodes `accepted: {}` to an empty PHP
    // array, which re-encodes as `[]`. The finalizer requires an object.
    // upload.php normalizes on write; this is the choke point for every path,
    // including a zero-upload retain-all from create_version.
    $session['accepted'] = _stattic_runtime_json_object(
        is_array($session['accepted'] ?? null) ? $session['accepted'] : []
    );
    return $session;
}

function _stattic_runtime_native_body_payload(array $body): array
{
    // json_decode(..., true) collapses every empty JSON object into a PHP
    // array, which json_encode writes back as `[]`. Rust models these fields as
    // maps, so preserve their wire identity at the PHP -> native boundary. This
    // changes container shape only, never variable contents.
    $scopes = $body['variable_scopes'] ?? null;
    if (is_array($scopes)) {
        foreach ($scopes as $scopeIndex => $scope) {
            if (!is_array($scope)) {
                continue;
            }
            $values = is_array($scope['values'] ?? null) ? $scope['values'] : [];
            foreach ($values as $name => $variable) {
                if (!is_array($variable) || !array_key_exists('channelValues', $variable)) {
                    continue;
                }
                $variable['channelValues'] = _stattic_runtime_json_object(
                    is_array($variable['channelValues']) ? $variable['channelValues'] : []
                );
                $values[$name] = $variable;
            }
            $scope['values'] = _stattic_runtime_json_object($values);
            $scopes[$scopeIndex] = $scope;
        }
        $body['variable_scopes'] = $scopes;
    }
    if (array_key_exists('system_variables', $body)) {
        $body['system_variables'] = _stattic_runtime_json_object(
            is_array($body['system_variables']) ? $body['system_variables'] : []
        );
    }
    if (is_array($body['zero'] ?? null)) $body['zero'] = _stattic_runtime_json_object($body['zero']);
    return $body;
}

// Storage boundary for Rust: every retained byte must sit in the per-space CAS
// (`spaces/<spaceId>/blobs/<aa>/<sha>`) before the finalizer starts. Rust reads
// retained files from the CAS only and never touches the network.
//
// Runs under finalize_version's space lock, which makes reading the reusable
// version's catalog safe against a concurrent finalize of that space.
function _stattic_runtime_prepare_retained_blobs(string $privateRoot, string $spaceId, array $session): array
{
    $entries = is_array($session['retained_files'] ?? null) ? $session['retained_files'] : [];
    $reusableVersionId = is_string($session['reusable_version_id'] ?? null)
        ? _stattic_runtime_id($session['reusable_version_id'], 'reusable_version_id')
        : null;
    // Re-validated, not trusted: an older session record carries no mode, and
    // reading that as retain-nothing would drop files silently. This fails
    // loudly.
    $retention = _stattic_runtime_retention_mode($session['retention'] ?? null, $reusableVersionId, $entries);
    // "Retain everything from version X" carries no list: Rust materializes the
    // path set from that version's catalog in the same pass that stages it, so
    // any size costs one catalog read instead of a per-path loop and a
    // multi-megabyte envelope.
    if ($retention === 'all' || $entries === []) {
        return $session;
    }
    // A caller-supplied list still needs a readable reusable version: without
    // its catalog, a moved path is indistinguishable from a gone version, and
    // the recovery branch below reads the same document.
    if (_stattic_runtime_version_catalog($privateRoot, $spaceId, $reusableVersionId) === null) {
        _stattic_problem_response(
            409,
            'runtime_file_catalog_invalid',
            'The reusable version has no readable file catalog.',
            ['details' => ['version_id' => $reusableVersionId]],
        );
    }
    $missing = static function (string $path) use ($reusableVersionId): never {
        _stattic_problem_response(409, 'version_reusable_file_missing', 'A retained file was missing from the reusable version.', ['details' => ['path' => $path, 'version_id' => $reusableVersionId]]);
    };
    foreach ($entries as $index => $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $path = _stattic_runtime_file_path((string) ($entry['path'] ?? ''));
        if (!_stattic_path_is_internal_artifact($path)) {
            _stattic_runtime_assert_static_upload_path($path);
        }
        $hasDeclaredSha = array_key_exists('sha256', $entry);
        $sha = is_string($entry['sha256'] ?? null) ? strtolower(trim($entry['sha256'])) : '';
        if ($hasDeclaredSha && !_stattic_is_sha256_hex($sha)) {
            _stattic_problem_response(422, 'invalid_blob_sha', 'Retained file sha256 is invalid.', ['details' => ['path' => $path]]);
        }
        if ($sha === '') {
            // A ready manifest may carry no digest. The reusable version's
            // catalog is authoritative, so recover the source identity there
            // rather than blocking a settings-only re-finalize.
            $source = _stattic_runtime_resolve_version_file($privateRoot, $spaceId, $reusableVersionId, $path, 'source');
            if ($source === null) {
                $missing($path);
            }
            $sha = $source['sha'];
            $entries[$index]['sha256'] = $sha;
        }
        // v4 keeps retained bytes in the CAS and nowhere else: a version root
        // has no file tree to re-materialize them from.
        if (!_stattic_runtime_blob_has($privateRoot, $spaceId, $sha)) {
            $missing($path);
        }
    }
    $session['retained_files'] = $entries;
    return $session;
}

function _stattic_runtime_finalize_with_rust(
    string $privateRoot,
    string $spaceId,
    string $versionId,
    string $uploadId,
    array $session,
    array $body
): array {
    $binary = _stattic_runtime_native_binary();
    if ($binary === '' || !is_file($binary) || !is_executable($binary)) {
        _stattic_problem_response(503, 'finalize_unavailable', 'The native runtime finalizer is not installed.');
    }
    if (!function_exists('proc_open')) {
        _stattic_problem_response(
            503,
            'finalize_unavailable',
            'The runtime cannot start the native finalizer process.',
        );
    }
    $canonicalPrivateRoot = realpath($privateRoot);
    if (!is_string($canonicalPrivateRoot) || $canonicalPrivateRoot === '') {
        _stattic_problem_response(
            500,
            'runtime_finalizer_storage_invalid',
            'The runtime private storage root is unavailable.',
        );
    }
    $versionRoot = _stattic_version_root($canonicalPrivateRoot, $spaceId, $versionId);

    $serving = is_array($body['serving'] ?? null) ? $body['serving'] : [];
    $zeroEndpointsInput = $serving['zero_endpoints'] ?? [];
    if (!is_array($zeroEndpointsInput)) {
        _stattic_problem_response(422, 'zero_endpoints_invalid', 'Zero endpoints must be an array.');
    }
    $zeroRunsInput = $serving['zero_runs'] ?? [];
    if (!is_array($zeroRunsInput)) {
        _stattic_problem_response(422, 'zero_runs_invalid', 'Zero run handlers must be an array.');
    }
    $session = _stattic_runtime_prepare_retained_blobs($canonicalPrivateRoot, $spaceId, $session);

    require_once __DIR__ . '/../deprecated/zero-v2/zero-v2.php';
    // The control plane owns generation and migration intent; the engine owns
    // baseline selection. Upload-session metadata is never authority.
    require_once __DIR__ . '/../shared/spacepress.php';
    // A pre-existing compile from an older engine needs its original request
    // hash for native replay. A fresh version records the work PHP still owes.
    unset($body['record_post_finalize'], $body['post_finalize_initialize_production']);
    if (!is_dir($versionRoot) && !is_dir(dirname($versionRoot) . '/.' . $versionId . '.rust-previous')) {
        $body['record_post_finalize'] = true;
        $body['post_finalize_initialize_production'] = is_array($body['activate'] ?? null)
            && _stattic_runtime_activation_route_name($body['activate']) === 'production';
    }
    $body['zero_v2_previous'] = _stattic_spacepress_current_version($canonicalPrivateRoot, $spaceId);
    $input = [
        'format' => 'stattic.runtime.finalize.input.v2',
        // v2 is filesystem-rooted: `versionRoot` is the PRIVATE STORAGE ROOT,
        // not a version directory.
        'versionRoot' => $canonicalPrivateRoot,
        'spaceId' => $spaceId,
        'versionId' => $versionId,
        'generatedAt' => gmdate('c'),
        'session' => _stattic_runtime_json_object(_stattic_runtime_native_session_payload($session)),
        'body' => _stattic_runtime_json_object(_stattic_runtime_native_body_payload($body)),
        'zeroEndpoints' => _stattic_runtime_zero_compiler_entries($zeroEndpointsInput, 'endpoint_id', 'endpointId'),
        'zeroRuns' => _stattic_runtime_zero_compiler_entries($zeroRunsInput, 'run_id', 'runId'),
    ];
    if ($uploadId !== '') {
        $input['uploadId'] = $uploadId;
    }
    $uploadsGuardedByBox = defined('AT_PRIVACY_MODEL') && AT_PRIVACY_MODEL === 'wp_uploads';
    $materializeUploads = ($body['uploads_materialize'] ?? null) === true
        || ($uploadsGuardedByBox && _stattic_config_value('SPACEFAST_UPLOADS_MATERIALIZE') === '1');
    if ($materializeUploads) {
        $input['uploadsRoot'] = dirname($canonicalPrivateRoot, 2) . '/wp-content/uploads';
        $uploadsTag = is_string($body['uploads_version_tag'] ?? null) && trim($body['uploads_version_tag']) !== ''
            ? trim($body['uploads_version_tag'])
            : $versionId;
        $input['uploadsVersionTag'] = $uploadsTag;
    }

    $incomingRoot = $canonicalPrivateRoot . '/runtime/finalizer-inputs';
    $inputPath = $incomingRoot . '/' . ($uploadId !== '' ? $uploadId : 'refinalize') . '-' . bin2hex(random_bytes(6)) . '.json';
    $outputPath = $inputPath . '.output.json';
    // Guarantee secret-bearing finalizer input files and output envelopes are
    // removed even on fatal errors, timeouts, or early exits.
    register_shutdown_function(static function () use ($inputPath, $outputPath): void {
        if (is_file($inputPath)) {
            unlink($inputPath);
        }
        if (is_file($outputPath)) {
            unlink($outputPath);
        }
    });
    _stattic_runtime_write_json_atomic($inputPath, $input);

    // Move an existing immutable version aside BEFORE the binary starts, so any
    // interruption in the native run leaves a recoverable `.rust-previous`.
    // Rust owns recovery from there.
    if (is_dir($versionRoot)) {
        $backup = dirname($versionRoot) . '/.' . $versionId . '.rust-previous';
        if (is_dir($backup)) {
            _stattic_runtime_rm_recursive($backup);
        }
        if (!rename($versionRoot, $backup)) {
            if (is_file($inputPath)) {
                unlink($inputPath);
            }
            _stattic_problem_response(
                500,
                'runtime_finalizer_storage_invalid',
                'The previous immutable version could not be staged for replacement.',
            );
        }
    }

    $command = [$binary, 'finalize', '--input', $inputPath, '--output', $outputPath];
    $result = _stattic_runtime_run_subprocess($command, null, null, $canonicalPrivateRoot, 310000, 8 * 1024 * 1024, 64 * 1024);
    if (!$result['spawned']) {
        _stattic_runtime_restore_interrupted_version($versionRoot);
        if (is_file($inputPath)) {
            unlink($inputPath);
        }
        if (is_file($outputPath)) {
            unlink($outputPath);
        }
        _stattic_problem_response(503, 'finalize_unavailable', 'The native runtime finalizer could not be started.');
    }
    $exitCode = $result['exitCode'];
    $stderr = $result['stderr'];
    $timedOut = $result['timedOut'];
    if (is_file($inputPath)) {
        unlink($inputPath);
    }
    if ($timedOut) {
        _stattic_runtime_restore_interrupted_version($versionRoot);
        if (is_file($outputPath)) {
            unlink($outputPath);
        }
        _stattic_problem_response(
            503,
            'runtime_finalizer_timeout',
            'The native runtime finalizer exceeded its execution deadline.',
        );
    }
    if ($exitCode !== 0) {
        // A full disk fails the output file too; the binary then repeats the
        // envelope on one marked stderr line.
        $structuredError = _stattic_runtime_read_finalizer_output($outputPath)
            ?? _stattic_runtime_finalizer_stderr_envelope(is_string($stderr) ? $stderr : '');
        _stattic_runtime_restore_interrupted_version($versionRoot);
        if (is_file($outputPath)) {
            unlink($outputPath);
        }
        $safeReason = is_string($stderr)
            ? preg_replace('/[^A-Za-z0-9_.:\/ -]+/', '', substr(trim($stderr), 0, 500))
            : '';
        $structuredValid = is_array($structuredError)
            && ($structuredError['format'] ?? null) === 'stattic.runtime.finalize.error.v2'
            && is_string($structuredError['code'] ?? null)
            && preg_match('/^[a-z][a-z0-9_]+$/', $structuredError['code']) === 1
            && is_string($structuredError['message'] ?? null)
            && is_array($structuredError['details'] ?? null);
        $rustCode = $structuredValid ? $structuredError['code'] : 'runtime_finalizer_failed';
        $serverErrorCodes = [
            'runtime_cas_blob_missing',
        ];
        $conflictCodes = [
            'zero_mixed_generation',
            'zero_generation_locked',
            'zero_migration_required',
            'version_upload_incomplete',
            'version_reusable_file_missing',
            'version_existing_mismatch',
            // The state of a version this publish reuses, not of the request.
            'runtime_file_catalog_invalid',
        ];
        $status = $rustCode === 'private_storage_unavailable'
            ? 503
            : (in_array($rustCode, $serverErrorCodes, true)
                ? 500
                : (in_array($rustCode, $conflictCodes, true) ? 409 : 422));
        $releaseOnRejectCodes = [
            'secret_detected',
            'sensitive_file_not_supported',
            'malicious_script_reference',
            'credential_exfiltration_detected',
        ];
        if (
            $uploadId !== ''
            && in_array($rustCode, $releaseOnRejectCodes, true)
            && function_exists('_stattic_runtime_publish_session_release')
        ) {
            // Release the rejected session to drop its CAS pin; control-plane GC owns blob deletion.
            _stattic_runtime_publish_session_release($canonicalPrivateRoot, $spaceId, $uploadId);
        }
        error_log('spacefast finalizer failed code=' . $rustCode . ' exit=' . $exitCode . _stattic_runtime_management_log_suffix() . ' reason=' . $safeReason);
        $errorDetails = $structuredValid ? $structuredError['details'] : ['exit_code' => $exitCode];
        _stattic_problem_response(
            $status,
            $rustCode,
            $structuredValid ? $structuredError['message'] : 'The native runtime finalizer rejected the version.',
            [
                'details' => _stattic_runtime_json_object($errorDetails),
                ...(is_string($errorDetails['pointer'] ?? null) ? ['pointer' => $errorDetails['pointer']] : []),
            ],
        );
    }
    $output = _stattic_runtime_read_finalizer_output($outputPath);
    unlink($outputPath);
    // Envelope only. Rust self-validates every immutable artifact it wrote.
    if (
        !is_array($output)
        || ($output['format'] ?? null) !== 'stattic.runtime.finalize.output.v2'
        || ($output['spaceId'] ?? null) !== $spaceId
        || ($output['versionId'] ?? null) !== $versionId
        || !is_int($output['fileCount'] ?? null)
        || !is_int($output['zeroEndpointCount'] ?? null)
    ) {
        _stattic_runtime_restore_interrupted_version($versionRoot);
        _stattic_problem_response(
            500,
            'runtime_finalizer_output_invalid',
            'The native runtime finalizer returned an invalid result.',
        );
    }
    return $output;
}

/**
 * Compile a finalized SpacePress version's migrations again against the
 * version initialized on the Space's WordPress ($baseline; null when none is),
 * and point the version's manifest at the new build. Returns the new build ID,
 * or the native refusal's code and message when this version cannot be
 * compiled again.
 *
 * @return array{build: string}|array{code: string, message: string}
 */
function _stattic_runtime_spacepress_recompile(string $privateRoot, string $spaceId, string $versionId, ?string $baseline): array
{
    $binary = _stattic_runtime_native_binary();
    if ($binary === '' || !is_file($binary) || !is_executable($binary) || !function_exists('proc_open')) {
        _stattic_problem_response(503, 'finalize_unavailable', 'The native runtime finalizer is not installed.');
    }
    $canonicalPrivateRoot = realpath($privateRoot);
    if (!is_string($canonicalPrivateRoot) || $canonicalPrivateRoot === '') {
        _stattic_problem_response(500, 'runtime_finalizer_storage_invalid', 'The runtime private storage root is unavailable.');
    }
    $command = [$binary, 'spacepress-recompile', '--private-root', $canonicalPrivateRoot, '--space', $spaceId, '--version', $versionId];
    if ($baseline !== null) array_push($command, '--baseline', $baseline);
    $result = _stattic_runtime_run_subprocess($command, null, null, $canonicalPrivateRoot, 310000, 64 * 1024, 64 * 1024);
    if (!$result['spawned'] || $result['timedOut']) {
        _stattic_problem_response(503, 'finalize_unavailable', 'The native runtime could not compile this version again.');
    }
    $output = json_decode((string) $result['stdout'], true);
    if ($result['exitCode'] === 0 && is_array($output) && is_string($output['build'] ?? null)) {
        return ['build' => $output['build']];
    }
    if ($result['exitCode'] === 1 && is_array($output) && is_string($output['code'] ?? null) && is_string($output['message'] ?? null)) {
        return ['code' => $output['code'], 'message' => $output['message']];
    }
    error_log('spacefast spacepress recompile failed exit=' . $result['exitCode'] . _stattic_runtime_management_log_suffix() . ' reason='
        . preg_replace('/[^A-Za-z0-9_.:\/ -]+/', '', substr(trim((string) $result['stderr']), 0, 500)));
    _stattic_problem_response(500, 'runtime_finalizer_output_invalid', 'The native runtime returned an invalid recompile result.');
}

// A `.rust-previous` sibling means a replacement was in flight; the failed run's
// leftovers are quarantined so serving never sees a half-written tree.
function _stattic_runtime_restore_interrupted_version(string $versionRoot): void
{
    $backup = dirname($versionRoot) . '/.' . basename($versionRoot) . '.rust-previous';
    if (!is_dir($backup)) {
        return;
    }
    $failed = dirname($versionRoot) . '/.' . basename($versionRoot) . '.rust-failed-' . bin2hex(random_bytes(4));
    if (is_dir($versionRoot) && !rename($versionRoot, $failed)) {
        error_log('spacefast finalizer could not quarantine the failed replacement' . _stattic_runtime_management_log_suffix());
        return;
    }
    if (!rename($backup, $versionRoot)) {
        if (is_dir($failed)) {
            rename($failed, $versionRoot);
        }
        error_log('spacefast finalizer could not restore the previous immutable version' . _stattic_runtime_management_log_suffix());
        return;
    }
    if (is_dir($failed)) {
        _stattic_runtime_rm_recursive($failed);
    }
}

// The stderr fallback `stattic-runtime finalize` prints when it cannot write
// its --output file (crates/stattic-runtime-compiler/src/main.rs).
const STATTIC_RUNTIME_FINALIZE_ERROR_STDERR_PREFIX = 'stattic-runtime-finalize-error: ';

function _stattic_runtime_finalizer_stderr_envelope(string $stderr): ?array
{
    foreach (explode("\n", $stderr) as $line) {
        if (str_starts_with($line, STATTIC_RUNTIME_FINALIZE_ERROR_STDERR_PREFIX)) {
            $decoded = json_decode(substr($line, strlen(STATTIC_RUNTIME_FINALIZE_ERROR_STDERR_PREFIX)), true);
            return is_array($decoded) ? $decoded : null;
        }
    }
    return null;
}

function _stattic_runtime_read_finalizer_output(string $path): ?array
{
    $size = is_file($path) ? filesize($path) : false;
    if (!is_int($size) || $size < 2 || $size > 128 * 1024 * 1024) {
        return null;
    }
    $decoded = _stattic_runtime_read_json($path);
    return is_array($decoded) ? $decoded : null;
}
