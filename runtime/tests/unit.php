<?php
declare(strict_types=1);

// Pure-function unit tests for runtime policy modules. Run with
// `php runtime/tests/unit.php` (no server, no network, literal IPs only).

// Permission failures must remain real in container runs as root. Create all
// disposable fixtures as an unprivileged user so chmod has its normal effect.
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    $fixtureUid = fileowner(__FILE__) ?: 65534;
    $fixtureGid = filegroup(__FILE__) ?: 65534;
    if (!posix_setgid($fixtureGid) || !posix_setuid($fixtureUid)) {
        throw new RuntimeException('Cannot drop root privileges for permission fixtures');
    }
}

require_once __DIR__ . '/../engine/shared/context.php'; // engine identity + config_value helpers
require_once __DIR__ . '/../engine/shared/egress.php';
require_once __DIR__ . '/../engine/shared/safety.php';
require_once __DIR__ . '/../engine/runtime/headers.php'; // also loads runtime/rules.php
require_once __DIR__ . '/../engine/runtime/proxy.php';
require_once __DIR__ . '/../engine/admin/upload-policy.php';
require_once __DIR__ . '/../engine/admin/upload.php';
require_once __DIR__ . '/../engine/runtime/access-rules.php'; // unified Rule matchers (pure helpers)
require_once __DIR__ . '/../engine/shared/artifacts.php'; // route pattern + artifact path guards
require_once __DIR__ . '/../engine/shared/storage.php';
require_once __DIR__ . '/../engine/shared/purge.php';
require_once __DIR__ . '/../engine/admin/retention.php'; // the record stores the bulk tick expires
require_once __DIR__ . '/../engine/admin/generate.php'; // hostname-intent scope derivation (pure with an injected intent)
require_once __DIR__ . '/../engine/admin/jobs.php'; // job runner policy (§22), pure functions only here
require_once __DIR__ . '/../engine/runtime/functions-artifacts.php'; // signed build-artifact reads
require_once __DIR__ . '/../engine/runtime/functions-dispatch.php'; // origin -> host dispatch contract
require_once __DIR__ . '/../engine/shared/runtime-log.php'; // the one runtime log writer
require_once __DIR__ . '/../engine/shared/space-mail.php';
require_once __DIR__ . '/../engine/shared/db-broker.php'; // MySQL broker value encoding (pure helpers only here)
require_once __DIR__ . '/../engine/runtime/space-users.php'; // app-session cookie read before WordPress loads
require_once __DIR__ . '/../engine/shared/spacepress.php'; // SpacePress core runtime manifest & route matching
require_once __DIR__ . '/../engine/shared/spacepress-preview.php'; // SpacePress preview and version lifecycles

$assertions = 0;
$failures = [];

function check(bool $condition, string $label): void
{
    global $assertions, $failures;
    $assertions += 1;
    if (!$condition) {
        $failures[] = $label;
    }
}

check(_stattic_redact_access_secrets('/__spacefast/callback?state=secret-state&code_challenge=secret-challenge&code=secret-code&code_verifier=secret-verifier&oauth_query=secret-query&scope=profile') === '/__spacefast/callback?state=[redacted]&code_challenge=[redacted]&code=[redacted]&code_verifier=[redacted]&oauth_query=[redacted]&scope=profile', 'OAuth request logs redact state, challenge, code and continuation');

check(_stattic_cookie_header_without_platform_cookies('__Host-spacefast_oauth_spc_test=secret-cookie; app_preference=dark') === 'app_preference=dark', 'OAuth cookies are stripped before tenant code and upstreams');

// Only positive Fetch Metadata identification opts token exchanges into a hop.
$navigationServer = $_SERVER;
foreach ([
    ['navigate', 'document', true],
    [null, null, false],
    [null, 'document', false],
    ['navigate', null, false],
    ['navigate', 'iframe', false],
    ['no-cors', 'image', false],
    ['cors', 'document', false],
] as [$mode, $destination, $expected]) {
    unset($_SERVER['HTTP_SEC_FETCH_MODE'], $_SERVER['HTTP_SEC_FETCH_DEST']);
    if ($mode !== null) {
        $_SERVER['HTTP_SEC_FETCH_MODE'] = $mode;
    }
    if ($destination !== null) {
        $_SERVER['HTTP_SEC_FETCH_DEST'] = $destination;
    }
    check(
        _stattic_request_is_top_level_navigation() === $expected,
        'token navigation: ' . ($mode ?? 'missing') . '/' . ($destination ?? 'missing')
    );
}
$_SERVER = $navigationServer;

// Direct mail argument mapping owns header validation independently of transport.
$mailPayload = [
    'from' => ['email' => 'hello@example.com'],
    'to' => [['email' => 'visitor@example.com']],
    'subject' => 'Hello', 'html' => '<p>Hello</p>', 'text' => 'Hello',
    'headers' => ['X-Campaign' => 'welcome'],
];
$mailPayload['cc'] = [['email' => 'copy@example.com', 'name' => 'extra@example.com, Copy']];
$mailArguments = _stattic_space_mail_arguments($mailPayload);
check($mailArguments['recipients'] === 2 && in_array('Cc: =?UTF-8?B?' . base64_encode('extra@example.com, Copy') . '?= <copy@example.com>', $mailArguments['headers'], true), 'display names cannot introduce extra comma-separated recipients');
check($mailArguments['message'] === '<p>Hello</p>' && $mailArguments['alt_body'] === 'Hello', 'HTML mail retains its plain-text alternative');
check(in_array('X-Campaign: welcome', $mailArguments['headers'], true), 'mail preserves safe custom headers');
$longMailName = str_repeat('a', 44) . 'Żółw, ' . str_repeat('🙂', 14);
$formattedMailName = _stattic_space_mail_address(['email' => 'copy@example.com', 'name' => $longMailName]);
$encodedMailWords = explode(' ', substr($formattedMailName, 0, -strlen(' <copy@example.com>')));
$decodedMailName = '';
foreach ($encodedMailWords as $word) {
    $decodedWord = base64_decode(substr($word, 10, -2), true);
    check(strlen($word) <= 75 && is_string($decodedWord) && preg_match('//u', $decodedWord) === 1, 'encoded display-name words fit RFC 2047 and preserve UTF-8 boundaries');
    $decodedMailName .= $decodedWord;
}
check($decodedMailName === $longMailName, 'long Unicode display names round-trip without losing spaces or commas');
check(_stattic_space_mail_address(['email' => 'copy@example.com', 'name' => "invalid\x80"]) === null, 'mail rejects malformed UTF-8 display names');
check(_stattic_space_mail_sender_matches('hello.team+1@Example.COM', 'example.com'), 'sender matching accepts dot-atom ASCII local parts case-insensitively');
check(!_stattic_space_mail_sender_matches('"a@b"@example.com', 'example.com'), 'sender matching rejects quoted local parts with extra @');
check(!_stattic_space_mail_sender_matches('.leading@example.com', 'example.com'), 'sender matching rejects empty dot-atom segments');
check(!_stattic_space_mail_sender_matches(str_repeat('a', 65) . '@example.com', 'example.com'), 'sender matching enforces 64-byte local-part cap');
check(!_stattic_space_mail_sender_matches('hello@other.example', 'example.com'), 'sender matching refuses foreign domains');
$mailPayload['cc'] = [['email' => '"x,a@b.com,c@d.com,z"@example.com']];
check(_stattic_space_mail_arguments($mailPayload) === null, 'quoted local-part commas cannot introduce unmetered recipients');
$mailPayload['cc'] = [['email' => 'copy@example.com']];
$mailPayload['headers'] = ['From' => 'forged@example.com'];
check(_stattic_space_mail_arguments($mailPayload) === null, 'custom headers cannot replace the authorized sender');
$mailPayload['headers'] = ['X-Campaign' => "welcome\r\nBcc: victim@example.com"];
check(_stattic_space_mail_arguments($mailPayload) === null, 'mail rejects header injection');
$mailPayload['headers'] = [];
$mailBootstrapRoot = realpath(sys_get_temp_dir()) . '/sf-mail-grant-' . bin2hex(random_bytes(6));
mkdir($mailBootstrapRoot);
file_put_contents($mailBootstrapRoot . '/wp-load.php', '<?php throw new RuntimeException("mail_bootstrap_without_grant");');
$mailPrivateRoot = $mailBootstrapRoot . '/.stattic/storage';
mkdir($mailPrivateRoot . '/runtime', 0777, true);
$mailPreviousPrivateRoot = _stattic_access_private_root();
_stattic_access_private_root($mailPrivateRoot);
try {
    check(
        !_stattic_space_mail_send($mailPayload, $mailBootstrapRoot, $mailPrivateRoot, ['space_id' => 'spc_mail', 'sender_domain' => 'another.example', 'limit' => 5, 'exp' => time() + 60]),
        'Space mail refuses a sender outside its grant before WordPress bootstrap'
    );
    $mailGrant = _stattic_space_mail_mint_grant($mailPrivateRoot, 'spc_mail', 'example.com', 5);
    check(is_string($mailGrant), 'the runtime mints a mail grant');
    $mailClaims = _stattic_space_mail_verify_grant($mailPrivateRoot, (string) $mailGrant);
    check(($mailClaims['space_id'] ?? null) === 'spc_mail' && ($mailClaims['sender_domain'] ?? null) === 'example.com' && ($mailClaims['limit'] ?? null) === 5, 'a mail grant carries its allowance');
    [$mailGrantClaims, $mailGrantSignature] = explode('.', (string) $mailGrant);
    $forgedClaims = _stattic_base64url_encode((string) json_encode(['space_id' => 'spc_mail', 'sender_domain' => 'example.com', 'limit' => 5000, 'exp' => time() + 60]));
    check(_stattic_space_mail_verify_grant($mailPrivateRoot, $forgedClaims . '.' . $mailGrantSignature) === null, 'a mail grant cannot be edited');
    $mailKey = _stattic_lazy_minted_secret($mailPrivateRoot, 'space-mail-key', 32);
    $expiredClaims = _stattic_base64url_encode((string) json_encode(['space_id' => 'spc_mail', 'sender_domain' => 'example.com', 'limit' => 5, 'exp' => time() - 1]));
    check(_stattic_space_mail_verify_grant($mailPrivateRoot, $expiredClaims . '.' . hash_hmac('sha256', $expiredClaims, (string) $mailKey)) === null, 'an expired mail grant is refused');
    check(_stattic_space_mail_mint_grant($mailPrivateRoot, 'spc_mail', 'example.com', 0) === null, 'no allowance mints no mail grant');
} finally {
    _stattic_access_private_root($mailPreviousPrivateRoot);
    @unlink($mailPrivateRoot . '/runtime/space-mail-key.json');
    foreach ((array) glob($mailPrivateRoot . '/runtime/*') as $mailLeftover) {
        @unlink((string) $mailLeftover);
    }
    @rmdir($mailPrivateRoot . '/runtime');
    @rmdir($mailPrivateRoot);
    @rmdir($mailBootstrapRoot . '/.stattic');
    unlink($mailBootstrapRoot . '/wp-load.php');
    rmdir($mailBootstrapRoot);
}

// --- PHP 8.5 platform contract ------------------------------------------------------

check(_stattic_runtime_php_version_supported(80500), 'PHP 8.5.0 is supported');
check(_stattic_runtime_php_version_supported(80599), 'PHP 8.5 patch releases are supported');
check(!_stattic_runtime_php_version_supported(80499), 'PHP 8.4 is rejected');
check(!_stattic_runtime_php_version_supported(80600), 'PHP 8.6 is rejected until adopted explicitly');

$httpShare = _stattic_http_share_handle();
check($httpShare instanceof CurlSharePersistentHandle, 'HTTP uses a persistent cURL share');
$httpShareOptions = $httpShare->options;
sort($httpShareOptions);
$expectedHttpShareOptions = [CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_CONNECT, CURL_LOCK_DATA_SSL_SESSION];
sort($expectedHttpShareOptions);
check(
    $httpShareOptions === $expectedHttpShareOptions,
    'persistent HTTP state is limited to DNS, connections and TLS sessions',
);

check(_stattic_request_uri_path('/docs/page?draft=1') === '/docs/page', 'URI parser splits the request query');
check(_stattic_request_uri_path('/a/../private') === '/a/../private', 'URI parser preserves dot segments for rejection');
check(_stattic_request_uri_path('/caf%C3%A9') === '/caf%C3%A9', 'URI parser preserves encoded Unicode');
check(_stattic_request_uri_path('/café') === '/caf%C3%A9', 'URI parser encodes authored Unicode before validation');
check(
    _stattic_canonical_request_path(_stattic_request_uri_path('/a|b/{c}"d"')) === '/a|b/{c}"d"',
    'URI parser accepts client-sent path bytes RFC 3986 refuses, under the same file identity'
);
foreach ([':malformed', '/a\\b', '/a%zz'] as $malformedTarget) {
    check(_stattic_request_uri_path($malformedTarget) === '', 'URI parser fails malformed targets closed: ' . $malformedTarget);
}
check(_stattic_request_uri_query('/docs?draft=1%202') === 'draft=1%202', 'URI parser preserves the raw query');
foreach (['/?a[]=1&b=x|y' => ['a' => ['1'], 'b' => 'x|y'], '/?q={a b}^%&r=50%25' => ['q' => '{a b}^%', 'r' => '50%']] as $lenientTarget => $lenientParams) {
    check(_stattic_request_uri_path($lenientTarget) === '/', 'URI parser accepts a lenient query: ' . $lenientTarget);
    parse_str((string) _stattic_request_uri_query($lenientTarget), $parsedLenientQuery);
    check($parsedLenientQuery === $lenientParams, 'lenient query parses to what the client sent: ' . $lenientTarget);
}

// --- Request path joining ------------------------------------------------------------

check(_stattic_join_request_path('/', '/') === '/', 'path join keeps the root');
check(_stattic_join_request_path('/design', '/') === '/design', 'path join keeps a non-slash prefix');
check(
    _stattic_join_request_path('/design/', '/') === '/design/',
    'path join keeps a terminal slash at the route root'
);
check(
    _stattic_join_request_path('/design/', '/asset.js') === '/design/asset.js',
    'path join appends below a slash prefix once'
);
check(
    _stattic_append_path_to_url('https://origin.example/design/', '/') === 'https://origin.example/design/',
    'URL path join keeps an upstream terminal slash',
);

// --- Verified absence: directory evidence, never a failed stat ----------------------

$absenceRoot = realpath(sys_get_temp_dir()) . '/sf-absence-' . bin2hex(random_bytes(6));
mkdir($absenceRoot, 0o777, true);
file_put_contents($absenceRoot . '/present.json', "{}\n");
mkdir($absenceRoot . '/wrong-type.json');
check(
    _sf_path_verifiably_absent($absenceRoot . '/missing.json'),
    'verified absence: a readable parent proves a missing filename'
);
check(
    _sf_path_verifiably_absent($absenceRoot . '/missing-parent/current.json'),
    'verified absence: a readable ancestor proves a missing parent component'
);
check(
    !_sf_path_verifiably_absent($absenceRoot . '/present.json'),
    'verified absence: an existing file is never absent'
);
check(
    !_sf_path_verifiably_absent($absenceRoot . '/wrong-type.json'),
    'verified absence: an existing non-file path is unavailable, not absent'
);
error_clear_last();
check(
    _sf_pointer_read('missing', $absenceRoot . '/missing.json') === ['kind' => 'absent', 'value' => null]
        && error_get_last() === null,
    'verified absent pointer reads without a PHP warning'
);
check(
    _stattic_marker_due($absenceRoot . '/missing.marker', 60, time()) && error_get_last() === null,
    'a missing sweep marker is due without a PHP warning'
);
check(
    _sf_pointer_read('present', $absenceRoot . '/present.json') === ['kind' => 'present', 'value' => []],
    'an existing pointer is still read from disk'
);
touch($absenceRoot . '/sweep.marker', 100);
check(!_stattic_marker_due($absenceRoot . '/sweep.marker', 60, 120), 'a recent sweep marker is not due');
check(_stattic_marker_due($absenceRoot . '/sweep.marker', 60, 160), 'a sweep marker is due at the interval boundary');
unlink($absenceRoot . '/sweep.marker');
$recordRoot = $absenceRoot . '/.stattic/storage/records';
mkdir($recordRoot, 0775, true);
$recordStore = _stattic_record_store($recordRoot);
error_clear_last();
check(_stattic_record_store_claim($recordStore, 'claim', ['owner' => 'first'], time() + 60), 'record claim creates its owner');
check(
    !_stattic_record_store_claim($recordStore, 'claim', ['owner' => 'second'], time() + 60)
        && _stattic_record_store_get($recordStore, 'claim') === ['owner' => 'first']
        && error_get_last() === null,
    'a repeated claim preserves the original owner without a PHP warning'
);
check(
    _sf_fopen_exclusive_racing(_stattic_record_store_path($recordStore, 'claim')) === false
        && _stattic_record_store_get($recordStore, 'claim') === ['owner' => 'first']
        && error_get_last() === null,
    'exclusive creation after a competing claim preserves its owner without a PHP warning'
);
check(
    @_sf_fopen_exclusive_racing($recordRoot . '/absent-parent/claim.json') === false
        && str_contains(error_get_last()['message'] ?? '', 'No such file or directory'),
    'exclusive creation without a competing record retains the storage failure diagnostic'
);
error_clear_last();
_stattic_record_store_delete($recordStore, 'claim');
_stattic_record_store_delete($recordStore, 'claim');
check(
    _stattic_record_store_read($recordStore, 'claim')['state'] === 'absent' && error_get_last() === null,
    'record deletion is idempotent without a PHP warning'
);
// The racing helpers run the step a caller reaches after its existence probe
// said "go", with a concurrent request having already flipped the answer. They
// count the lost race as success and still report a real failure.
error_clear_last();
check(
    _sf_mkdir_racing($absenceRoot . '/raced/dir', 0o775)
        && _sf_mkdir_racing($absenceRoot . '/raced/dir', 0o775)
        && is_dir($absenceRoot . '/raced/dir')
        && error_get_last() === null,
    'a directory create that loses the race to a concurrent create succeeds without a PHP warning'
);
check(
    !@_sf_mkdir_racing($absenceRoot . '/present.json', 0o775)
        && str_contains(error_get_last()['message'] ?? '', 'File exists'),
    'a file in the way of a directory create still fails with its warning'
);
error_clear_last();
check(
    _sf_read_racing($absenceRoot . '/missing.json') === null
        && _sf_unlink_racing($absenceRoot . '/missing.json')
        && error_get_last() === null,
    'a read or delete that loses the race to a concurrent delete answers absent without a PHP warning'
);
check(
    @_sf_read_racing($absenceRoot . '/raced/dir') === false
        && str_contains(error_get_last()['message'] ?? '', 'Is a directory')
        && !@_sf_unlink_racing($absenceRoot . '/raced/dir')
        && error_get_last() !== null,
    'existing paths that cannot be read or deleted retain their failure diagnostic'
);
file_put_contents($absenceRoot . '/unreadable.json', "{}\n");
chmod($absenceRoot . '/unreadable.json', 0o000);
error_clear_last();
check(
    @_stattic_runtime_read_json($absenceRoot . '/unreadable.json') === false && error_get_last() !== null,
    'an existing unreadable document is unavailable, never absent'
);
unlink($absenceRoot . '/unreadable.json');
rmdir($absenceRoot . '/raced/dir');
rmdir($absenceRoot . '/raced');
rmdir($recordRoot);
rmdir(dirname($recordRoot));
rmdir(dirname(dirname($recordRoot)));
$runtimeErrorLog = $absenceRoot . '/runtime-errors.log';
$previousErrorLog = ini_set('error_log', $runtimeErrorLog);
error_clear_last();
_sf_runtime_log_read_failure('sf_test_read_failure', '/tmp/sf-test-unreadable');
_sf_runtime_log_read_failure('sf_test_read_failure', '/tmp/sf-test-unreadable');
$runtimeErrorLogContents = file_get_contents($runtimeErrorLog);
check(
    is_string($runtimeErrorLogContents)
        && substr_count($runtimeErrorLogContents, 'spacefast runtime sf_test_read_failure') === 2,
    'every runtime read failure is logged without suppression'
);
if (is_string($previousErrorLog)) {
    ini_set('error_log', $previousErrorLog);
} else {
    ini_restore('error_log');
}
unlink($runtimeErrorLog);
unlink($absenceRoot . '/present.json');
rmdir($absenceRoot . '/wrong-type.json');
rmdir($absenceRoot);

// --- Proxy egress policy: hostnames -------------------------------------------------

foreach ([
    'localhost',
    'sub.localhost',
    'space.fast',
    'site.space.fast',
    'view.fast',
    'site.view.fast',
    'atomicsites.net',
    'client-ssh.atomicsites.net',
    '',
] as $host) {
    check(!_stattic_egress_host_allowed($host), "egress denies host: {$host}");
}
foreach (['/storage/v1/x', '/identity/session'] as $path) {
    $parts = _stattic_assert_proxy_target_allowed('https://api.github.com' . $path, STATTIC_EGRESS_SCOPE_TRUSTED);
    check($parts['path'] === $path, 'proxy: upstream ordinary namespaces stay usable ' . $path);
}
foreach (['example.com', 'api.github.com', 'my-static.example.net'] as $host) {
    check(_stattic_egress_host_allowed($host, null, STATTIC_EGRESS_SCOPE_OPEN), "egress allows host: {$host}");
}
// The scope parameter fails closed: a caller that names none gets the trusted
// list, never the open web.
check(_stattic_egress_host_allowed('api.github.com'), 'egress default scope admits a trusted host');
check(!_stattic_egress_host_allowed('example.com'), 'egress default scope is trusted, not open');

// --- Egress scope: who owns the Space decides how far it reaches --------------------

check(
    _stattic_egress_scope(['space_claimed' => true]) === 'open',
    'egress scope: a claimed Space reaches any public host'
);
foreach ([[], ['space_claimed' => false], ['space_claimed' => 'yes']] as $serving) {
    check(
        _stattic_egress_scope($serving) === 'trusted',
        'egress scope: anything but a claimed Space is trusted'
    );
}
// The trusted list narrows what survives the denylist; it never widens it.
check(
    !_stattic_egress_host_allowed('example.com', 443, 'trusted'),
    'egress scope: an unclaimed Space cannot reach an arbitrary public host'
);
check(
    _stattic_egress_host_allowed('API.GitHub.com', 443, 'trusted'),
    'egress scope: the trusted list matches exactly, case-insensitively'
);
check(
    !_stattic_egress_host_allowed('evil.api.github.com', 443, 'trusted'),
    'egress scope: the trusted list carries no wildcards'
);
check(
    !_stattic_egress_host_allowed('8.8.8.8', 443, 'trusted'),
    'egress scope: a public IP literal names no trusted host'
);
foreach (['127.0.0.1', 'site.view.fast', 'localhost'] as $denied) {
    check(
        !_stattic_egress_host_allowed($denied, 443, 'open')
            && !_stattic_egress_host_allowed($denied, 443, 'trusted'),
        "egress scope: the denylist is one policy under both scopes: {$denied}"
    );
}
// The test escape is how the suites reach a local fake upstream, and it must
// keep working for an unclaimed Space too.
putenv('SPACEFAST_EGRESS_TEST_ALLOWLIST=fake.upstream.test:8099');
check(
    _stattic_egress_host_allowed('fake.upstream.test', 8099, 'trusted')
        && _stattic_egress_host_allowed('fake.upstream.test', 8099, 'open'),
    'egress scope: the test allowlist escapes both scopes'
);
check(
    !_stattic_egress_host_allowed('other.upstream.test', 8099, 'trusted'),
    'egress scope: a non-matching target still faces the whole policy'
);
putenv('SPACEFAST_EGRESS_TEST_ALLOWLIST');

// --- Proxy egress policy: IPv4 ------------------------------------------------------

foreach ([
    '0.0.0.0',           // "this network"
    '10.1.2.3',          // RFC1918
    '100.64.0.1',        // CGNAT
    '127.0.0.1',         // loopback
    '169.254.169.254',   // link-local / cloud metadata
    '172.16.0.1',        // RFC1918
    '192.0.0.1',         // IETF protocol assignments
    '192.0.2.10',        // TEST-NET-1
    '192.168.1.1',       // RFC1918
    '198.18.0.1',        // benchmarking
    '198.51.100.7',      // TEST-NET-2
    '203.0.113.9',       // TEST-NET-3
    '224.0.0.1',         // multicast
    '255.255.255.255',   // broadcast
] as $ip) {
    check(!_stattic_egress_ip_public($ip), "egress denies IPv4: {$ip}");
}
foreach (['8.8.8.8', '93.184.216.34', '1.1.1.1'] as $ip) {
    check(_stattic_egress_ip_public($ip), "egress allows IPv4: {$ip}");
}

// --- Proxy egress policy: IPv6 ------------------------------------------------------

foreach ([
    '::',                 // unspecified
    '::1',                // loopback
    '::10.0.0.1',         // deprecated IPv4-compatible (::/96)
    '::ffff:10.0.0.1',    // IPv4-mapped private
    '::ffff:127.0.0.1',   // IPv4-mapped loopback
    '::ffff:169.254.169.254', // IPv4-mapped metadata
    '64:ff9b::808:808',   // NAT64
    '100::1',             // discard-only
    '2001:db8::1',        // documentation
    'fd00:ec2::254',      // ULA / cloud metadata
    'fc00::1',            // ULA
    'fe80::1',            // link-local
    'ff02::1',            // multicast
] as $ip) {
    check(!_stattic_egress_ip_public($ip), "egress denies IPv6: {$ip}");
}
foreach (['2606:4700:4700::1111', '2a00:1450:4001:80b::200e', '::ffff:8.8.8.8'] as $ip) {
    check(_stattic_egress_ip_public($ip), "egress allows IPv6: {$ip}");
}

// --- Proxy egress resolution pins literal IPs without DNS ---------------------------

check(_stattic_egress_resolve_public_ips('127.0.0.1') === null, 'resolve denies loopback literal');
check(_stattic_egress_resolve_public_ips('[::1]') === null, 'resolve denies bracketed loopback');
check(_stattic_egress_resolve_public_ips('169.254.169.254') === null, 'resolve denies metadata literal');
check(_stattic_egress_resolve_public_ips('8.8.8.8') === ['8.8.8.8'], 'resolve pins public literal');
// A spelling libcurl rewrites before its own lookup would be vetted under one
// name and connected under another, so resolution refuses it before any DNS
// query.
foreach (['%61.example.com', "\u{fc}.example.com", 'example.com.', 'exa mple.com', '127.1', '0x7f000001'] as $host) {
    check(!_stattic_egress_hostname_canonical($host), "resolve refuses non-canonical host spelling: {$host}");
}
check(_stattic_egress_hostname_canonical('api_v2.example-cdn.com'), 'resolve accepts a plain ASCII hostname');
check(
    _stattic_egress_curl_resolve_entries('Example.COM', 443, ['8.47.69.0', '2606:4700:10::ac42:93f3']) === ['example.com:443:8.47.69.0'],
    'egress curl pinning prefers public IPv4 when DNS also returns IPv6',
);
check(
    _stattic_egress_curl_resolve_entries('ipv6.example', 443, ['2606:4700:10::ac42:93f3']) === ['ipv6.example:443:[2606:4700:10::ac42:93f3]'],
    'egress curl pinning keeps IPv6-only upstreams reachable',
);
check(
    _stattic_egress_curl_resolve_entries('[2606:4700:4700::1111]', 443, ['2606:4700:4700::1111']) === [],
    'egress curl pinning leaves IPv6 literals as already-pinned URLs',
);

// --- Runtime source URL upload policy -----------------------------------------------

$sourceUrl = _stattic_runtime_resolve_fetch_url(_stattic_runtime_assert_fetch_url('https://1.1.1.1/assets/index.html'));
check($sourceUrl['url'] === 'https://1.1.1.1/assets/index.html', 'source URL policy preserves public HTTPS URL');
check($sourceUrl['resolve'] === ['1.1.1.1:443:1.1.1.1'], 'source URL policy pins the validated address');
$ipv6SourceUrl = _stattic_runtime_resolve_fetch_url(_stattic_runtime_assert_fetch_url('https://[2606:4700:4700::1111]/assets/index.html'));
check($ipv6SourceUrl['resolve'] === [], 'source URL policy accepts public IPv6 literals without DNS rebinding risk');

// --- Header operations: denylist, merge, placeholder expansion ----------------------

$applied = [];
_stattic_apply_header_operations($applied, [
    ['kind' => 'set', 'name' => 'X-One', 'value' => 'a'],
    ['kind' => 'set', 'name' => 'X-One', 'value' => 'b'],            // repeated set joins
    ['kind' => 'set', 'name' => 'X-Gone', 'value' => 'x'],
    ['kind' => 'remove', 'name' => 'X-Gone'],                         // remove deletes prior set
    ['kind' => 'set', 'name' => 'Set-Cookie', 'value' => 'sid=1'],    // platform-managed: skipped
    ['kind' => 'set', 'name' => 'Location', 'value' => '/elsewhere'],
    ['kind' => 'set', 'name' => 'Content-Length', 'value' => '0'],
    ['kind' => 'set', 'name' => 'Strict-Transport-Security', 'value' => 'max-age=0'],
    ['kind' => 'set', 'name' => 'CDN-Cache-Control', 'value' => 'no-store'],
    ['kind' => 'set', 'name' => 'X-Spacefast-Version', 'value' => 'ver_forged'], // reserved namespace
    ['kind' => 'set', 'name' => 'X-Stattic-Anything', 'value' => 'forged'],
    ['kind' => 'set', 'name' => 'X-File', 'value' => 'file=:file'],   // placeholder expansion
], ['file' => 'app.js']);
$headers = [];
foreach ($applied as $entry) {
    $headers[$entry['name']] = $entry['value'];
}
check($headers === ['X-One' => 'a,b', 'X-File' => 'file=app.js'], 'header ops: ' . json_encode($headers));

$deniedNames = array_keys(SPACEFAST_PLATFORM_MANAGED_HEADERS);
foreach (SPACEFAST_PLATFORM_MANAGED_HEADER_PREFIXES as $prefix) {
    $deniedNames[] = $prefix . 'anything';
    $deniedNames[] = strtoupper($prefix) . 'Mixed-Case';
}
foreach ($deniedNames as $denied) {
    $applied = [];
    _stattic_apply_header_operations($applied, [['kind' => 'set', 'name' => $denied, 'value' => 'x']], []);
    check($applied === [], "denylist blocks header: {$denied}");
}

$applied = [];
_stattic_apply_header_operations($applied, [['kind' => 'set', 'name' => 'X-Spacefastish', 'value' => 'ok']], []);
check(count($applied) === 1, 'denylist prefix does not over-match X-Spacefastish');

// _headers leads across grammars: a sf.jsonc rule setting a header a file rule
// already set is skipped, not appended. Browsers discard
// `X-Frame-Options: DENY,SAMEORIGIN`, so appending would let a config rule
// delete the file's clickjacking protection. Repeats within one grammar accumulate.
$applied = [];
_stattic_apply_header_operations($applied, [['kind' => 'set', 'name' => 'X-Frame-Options', 'value' => 'DENY']], [], 'file');
_stattic_apply_header_operations($applied, [
    ['kind' => 'set', 'name' => 'X-Frame-Options', 'value' => 'SAMEORIGIN'],
    ['kind' => 'set', 'name' => 'Link', 'value' => '</a.css>; rel=preload'],
    ['kind' => 'set', 'name' => 'Link', 'value' => '</b.css>; rel=preload'],
], [], 'config');
$headers = [];
foreach ($applied as $entry) {
    $headers[$entry['name']] = $entry['value'];
}
check(
    $headers === ['X-Frame-Options' => 'DENY', 'Link' => '</a.css>; rel=preload,</b.css>; rel=preload'],
    'config header rules never overwrite a _headers value: ' . json_encode($headers)
);

check(_stattic_expand_template('/to/:splat?q=:value', ['splat' => 'a/b', 'value' => '1']) === '/to/a/b?q=1', 'template expansion');

// --- Ordered-rule matching: the compiled regex carries the PCRE delimiter -----------

// `#` is a legal path character (`_redirects` treats it as a comment only at the
// start of a line), so `/a#b/:id` compiles unescaped into `regex`. Interpolated
// into a `#...#` pattern it ended the delimiter early: PCRE warned "Unknown
// modifier", the rule never matched, and every request logged to the tenant lane.
$hashRule = ['regex' => '^/a#b/(?P<id>[^/]+)/?$'];
$pathMatches = [];
$hostMatches = [];
check(
    _stattic_ordered_rule_request_matches($hashRule, false, '/a#b/42', 'example.com', $pathMatches, $hostMatches)
        && ($pathMatches['id'] ?? null) === '42',
    'rule regex containing the PCRE delimiter matches and captures'
);
check(
    !_stattic_ordered_rule_request_matches($hashRule, false, '/ab/42', 'example.com'),
    'rule regex containing the PCRE delimiter still refuses a non-matching path'
);
// The host matcher is the same seam plus the `i` modifier, which has to survive
// the delimiter escaping.
check(
    _stattic_ordered_rule_request_matches(
        ['regex' => '^/x$', 'hostRegex' => '^b#c\.example\.com$'],
        false,
        '/x',
        'B#C.example.com'
    ),
    'host regex containing the PCRE delimiter matches case-insensitively'
);

// --- Upload path policy --------------------------------------------------------------

// No cases here on purpose. upload-policy.php is generated from
// packages/common/src/utils/publish-policy.ts, and publish-policy.fixtures.json is
// asserted against both the PHP and the TypeScript policy by
// apps/control-plane/src/runtime/php-policy-parity.test.ts. New cases go in the fixture.

// --- PHP-like safety policy ----------------------------------------------------------

foreach (['x.php', 'x.PHP', 'x.php5', 'x.phtml', 'x.phar', 'a/b.php8'] as $path) {
    check(_stattic_path_is_php_like($path), "php-like: {$path}");
}
foreach (['x.html', 'x.php.txt', 'php', '.php'] as $path) {
    check(!_stattic_path_is_php_like($path), "not php-like: {$path}");
}

// --- Admin route query decoding ------------------------------------------------------

$oldQueryString = $_SERVER['QUERY_STRING'] ?? null;
$oldRequestUri = $_SERVER['REQUEST_URI'] ?? null;
$oldGet = $_GET;
$oldRuntimeRequestUri = $GLOBALS['SPACEFAST_RUNTIME_REQUEST_URI'] ?? null;
$_SERVER['QUERY_STRING'] = '';
$_SERVER['REQUEST_URI'] = '/__spacefast/api.php?route=%2Fspaces%2Fspc%2Fversions';
$_GET = [];
check(
    _stattic_runtime_management_api_route_path('/__spacefast/api.php') === '/spaces/spc/versions',
    'management route falls back to REQUEST_URI query'
);
$_SERVER['REQUEST_URI'] = '/index.php';
$GLOBALS['SPACEFAST_RUNTIME_REQUEST_URI'] = '/__spacefast/api.php?route=%2Fspaces%2Fshim%2Fversions';
check(
    _stattic_runtime_management_api_route_path('/__spacefast/api.php') === '/spaces/shim/versions',
    'management route prefers shim-preserved REQUEST_URI query'
);
$_SERVER['REQUEST_URI'] = '/__spacefast/upload.php?op=file&upload_id=upl_provider_preflight&path=index.html';
unset($GLOBALS['SPACEFAST_RUNTIME_REQUEST_URI']);
check(
    _stattic_runtime_upload_api_route_path('/__spacefast/upload.php') === '/upl_provider_preflight/files/index.html',
    'compact upload route falls back to REQUEST_URI query when the provider leaves GET empty'
);
if ($oldQueryString === null) {
    unset($_SERVER['QUERY_STRING']);
} else {
    $_SERVER['QUERY_STRING'] = $oldQueryString;
}
if ($oldRequestUri === null) {
    unset($_SERVER['REQUEST_URI']);
} else {
    $_SERVER['REQUEST_URI'] = $oldRequestUri;
}
$_GET = $oldGet;
if ($oldRuntimeRequestUri === null) {
    unset($GLOBALS['SPACEFAST_RUNTIME_REQUEST_URI']);
} else {
    $GLOBALS['SPACEFAST_RUNTIME_REQUEST_URI'] = $oldRuntimeRequestUri;
}

// --- Route pattern / artifact path guards ------------------------------------------

check(
    _stattic_runtime_route_pattern_valid('/generated/src/pages/[...slug].astro'),
    'route pattern accepts literal segments containing consecutive dots'
);
check(
    !_stattic_runtime_route_pattern_valid('/generated/src/pages/../secrets'),
    'route pattern rejects an exact parent traversal segment'
);
check(
    _stattic_runtime_relative_artifact_path_valid('generated/src/pages/[...slug].astro'),
    'artifact path accepts literal segments containing consecutive dots'
);
check(
    !_stattic_runtime_relative_artifact_path_valid('generated/src/pages/../secrets'),
    'artifact path rejects an exact parent traversal segment'
);

// --- Canonical Grant network constraints ---------------------------------------------

// Contracts §16: IP/CIDR grants are gone. The client-IP headers reaching PHP
// (X-Real-IP, CF-Connecting-IP, X-Forwarded-Host) are attacker-controlled, so
// there is no address to match. What survives: country (a server-set
// fastcgi_param), user-agent selectors, and fail-closed for a stored ipCidrs grant.

$networkGrant = [
    'id' => 'grt_network',
    'generation' => 1,
    'audience' => ['kind' => 'public'],
    'resources' => ['include' => ['/**'], 'exclude' => []],
    'capabilities' => ['page.view'],
    'constraints' => ['network' => [
        'countries' => ['NL'],
        'excludedCountries' => ['US'],
        'excludedUserAgentSubstrings' => ['GPTBot'],
    ]],
    'target' => ['kind' => 'live'],
    'source' => ['kind' => 'managed', 'reference' => 'network-test'],
];
$rawNetworkProjection = [
    'generation' => 1,
    'sessionVersion' => 0,
    'fence' => 'none',
    'acquireUrl' => 'https://access.spacefast.test/acquire/network-test',
    'spaceClaimed' => true,
    'grants' => [$networkGrant],
];
$networkProjection = _stattic_compile_authorization_projection($rawNetworkProjection);
check(
    is_array($networkProjection),
    'network Grant fixture compiles into a runtime projection'
);
$networkProjection = is_array($networkProjection) ? $networkProjection : [];
$unclaimedPasswordGrant = [
    ...$networkGrant,
    'id' => 'grt_unclaimed_config_password',
    'audience' => ['kind' => 'password', 'credentialId' => 'pwd_unclaimed'],
    'constraints' => [],
    'source' => ['kind' => 'config', 'reference' => 'sf.jsonc'],
];
$unclaimedProjection = _stattic_compile_authorization_projection([
    ...$rawNetworkProjection,
    'accessPage' => [
        'displayName' => null,
        'accountUrl' => null,
        'connections' => [],
        'exchange' => [
            'passwordUrl' => 'https://access.spacefast.test/acquire/password',
            'requestUrl' => 'https://access.spacefast.test/acquire/request',
            'credential' => str_repeat('x', 32),
        ],
    ],
    'spaceClaimed' => false,
    'grants' => [$unclaimedPasswordGrant],
]);
$unclaimedLanes = is_array($unclaimedProjection)
    ? _stattic_access_page_lanes([
        'authorization' => $unclaimedProjection,
        'target' => ['kind' => 'live'],
    ])
    : null;
check(
    is_array($unclaimedLanes)
        && ($unclaimedLanes['password'] ?? false) === true
        && ($unclaimedLanes['exchange']['tokenUrl'] ?? null) === null
        && ($unclaimedProjection['grantIndex']['public'] ?? null) === []
        && ($unclaimedProjection['grantIndex']['authorities'] ?? null) === [],
    'historical access projections retain existing lanes without browser-token exchange'
);
// Visitor-session keys come from the box's own key alone: an overlay without
// one holds no session.
if (is_array($unclaimedProjection)) {
    $keylessServing = ['space_id' => 'spc_unit_session', 'authorization' => $unclaimedProjection];
    $ownServing = [
        'space_id' => 'spc_unit_session',
        'authorization' => [...$unclaimedProjection, 'sessionKey' => str_repeat('ab', 32)],
    ];
    check(
        _stattic_access_session_hmac_key($keylessServing, 'spacefast-access-session') === null,
        'an overlay without a session key holds no session'
    );
    $ownCookie = _stattic_anonymous_session_encode($ownServing, 'unit.test', ['anonymousId' => 'pg1_' . str_repeat('A', 43)]);
    check(
        is_string($ownCookie) && _stattic_anonymous_session_decode($ownServing, 'unit.test', $ownCookie) !== null,
        'a session signed under the box key verifies'
    );
    check(
        _stattic_access_session_hmac_key(['space_id' => 'spc_unit_session_laneless', 'authorization' => [...$unclaimedProjection, 'accessPage' => null, 'sessionKey' => str_repeat('ab', 32)]], 'spacefast-access-session') === null,
        'a Space without an exchange holds no session, with or without a box key'
    );
}
check(
    in_array('page.view', _stattic_grant_decision(
        $networkProjection,
        '/',
        ['kind' => 'live'],
        [],
        [],
        'NL',
        'Mozilla/5.0'
    )['capabilities'], true),
    'Grant network combines matching country and user agent selectors'
);
check(
    !in_array('page.view', _stattic_grant_decision(
        $networkProjection,
        '/',
        ['kind' => 'live'],
        [],
        [],
        'US',
        'Mozilla/5.0'
    )['capabilities'], true),
    'Grant network excludes a configured country locally'
);
// No provider geo header means no country: the selector fails closed.
check(
    !in_array('page.view', _stattic_grant_decision(
        $networkProjection,
        '/',
        ['kind' => 'live'],
        [],
        [],
        '',
        'Mozilla/5.0'
    )['capabilities'], true),
    'Grant network fails closed when the platform supplies no country'
);
check(
    !in_array('page.view', _stattic_grant_decision(
        $networkProjection,
        '/',
        ['kind' => 'live'],
        [],
        [],
        'NL',
        'Mozilla GPTBot/1.0'
    )['capabilities'], true),
    'Grant network excludes configured user-agent substrings case-insensitively'
);

// §16: an overlay carrying an IP grant still compiles, but authorizes nobody.
// The runtime cannot name the visitor, so "inside the CIDR" would degrade to
// "sent the right header".
$ipCidrProjection = _stattic_compile_authorization_projection([
    ...$rawNetworkProjection,
    'grants' => [[
        ...$networkGrant,
        'id' => 'grt_network_ip',
        'constraints' => ['network' => ['ipCidrs' => ['203.0.113.0/24']]],
    ]],
]);
check(is_array($ipCidrProjection), 'an ipCidrs Grant still compiles into a projection');
check(
    _stattic_grant_decision(
        is_array($ipCidrProjection) ? $ipCidrProjection : [],
        '/',
        ['kind' => 'live'],
        [],
        [],
        'NL',
        'Mozilla/5.0'
    )['capabilities'] === [],
    'a Grant carrying an IP constraint is ignored rather than honoured (fail closed)'
);

$indexedGrant = static function (int $index, array $audience, array $constraints = []): array {
    return [
        'id' => 'grt_indexed_' . $index,
        'generation' => 1,
        'audience' => $audience,
        'resources' => ['include' => ['/**'], 'exclude' => []],
        'capabilities' => ['page.view'],
        'constraints' => $constraints,
        'target' => ['kind' => 'live'],
        'source' => ['kind' => 'managed', 'reference' => 'index-test'],
    ];
};
$projectionEnvelope = static fn (array $grants): array => [
    'generation' => 1,
    'sessionVersion' => 0,
    'fence' => 'none',
    'acquireUrl' => 'https://access.spacefast.test/acquire/index-test',
    'spaceClaimed' => true,
    'grants' => $grants,
];
$unrelatedGrants = [];
for ($index = 1; $index < 500; $index += 1) {
    $unrelatedGrants[] = $indexedGrant(
        $index,
        ['kind' => 'external', 'issuer' => 'index-test', 'subject' => 'unrelated-' . $index],
        ['expiresAt' => '2099-12-31T23:59:59.000Z']
    );
}
$publicProjection = _stattic_compile_authorization_projection($projectionEnvelope([
    $indexedGrant(0, ['kind' => 'public']),
    ...$unrelatedGrants,
]));
check(
    is_array($publicProjection)
        && _stattic_authorization_projection_compiled($publicProjection)
        && count(_stattic_grant_candidates($publicProjection, [])) === 1,
    'compiled Public admission selects one candidate regardless of 499 unrelated Grants'
);
$privateProjection = _stattic_compile_authorization_projection($projectionEnvelope([
    $indexedGrant(0, [
        'kind' => 'external',
        'issuer' => 'spacefast-membership',
        'subject' => 'mem_indexed',
    ]),
    ...$unrelatedGrants,
]));
check(
    is_array($privateProjection)
        && count(_stattic_grant_candidates($privateProjection, ['member:mem_indexed'])) === 1,
    'compiled authenticated admission selects only the exact authority bucket'
);

check(
    _stattic_compile_authorization_projection($projectionEnvelope(array_fill(
        0,
        STATTIC_AUTHORIZATION_GRANT_LIMIT + 1,
        $indexedGrant(0, ['kind' => 'public'])
    ))) === null,
    'runtime projection compilation rejects Grants beyond the hard ceiling'
);

// Every route sync recompiles the overlay, so an older compiled shape is
// refused rather than upgraded.
$version4Projection = $publicProjection;
$version4Projection['compiledVersion'] = 4;
unset($version4Projection['grantIndex']['teamReference']);
check(
    _stattic_authorization_projection_current($version4Projection) === null,
    'a projection compiled at an older version is refused'
);

// Team-shaped Grants: one Grant per team, never expanded per member. The epoch
// rides in the digest so a membership reduction retires every member session
// on the next revalidation, and adds need no projection write at all.
$teamGrant = $indexedGrant(0, ['kind' => 'team', 'teamId' => 'team_alpha']);
$teamProjection = _stattic_compile_authorization_projection([
    ...$projectionEnvelope([$teamGrant]),
    'teamId' => 'team_alpha',
    'membershipEpoch' => 7,
]);
check(
    is_array($teamProjection)
        && $teamProjection['grantIndex']['teamReference'] === 'team:team_alpha'
        && $teamProjection['teamId'] === 'team_alpha'
        && $teamProjection['membershipEpoch'] === 7,
    'team-shaped projection compiles with its team reference and epoch'
);
$teamProjection = is_array($teamProjection) ? $teamProjection : [];
check(
    ($teamProjection['grantIndex']['generations']['team:team_alpha'][0]['hash'] ?? null)
        === hash('sha256', $teamGrant['id'] . ':1:7'),
    'team Grant digest folds the membership epoch in'
);
// The authority generation is the digest of the sorted candidate hashes, so a
// single team Grant yields sha256(sha256("<id>:<generation>:<epoch>")).
check(
    _stattic_authority_generation($teamProjection, 'member:mem_anyone')
        === hash('sha256', hash('sha256', $teamGrant['id'] . ':1:7')),
    'any member authority resolves to the team Grant digest'
);
check(
    count(_stattic_grant_candidates($teamProjection, ['member:mem_anyone'])) === 1,
    'a member authority selects the team Grant as a candidate'
);
// The decision reports the member authority, not the team: session touch and
// verified-email checks only know member entries.
$teamDecision = _stattic_grant_decision(
    $teamProjection,
    '/',
    ['kind' => 'live'],
    ['member:mem_anyone']
);
check(
    $teamDecision['capabilities'] === ['page.view']
        && $teamDecision['references'] === ['member:mem_anyone'],
    'a team Grant decision names the admitting member authority'
);
$verifiedTeamGrant = [
    ...$teamGrant,
    'id' => 'grt_team_verified',
    'constraints' => ['requireVerifiedEmail' => true],
];
$verifiedTeamProjection = _stattic_compile_authorization_projection([
    ...$projectionEnvelope([$verifiedTeamGrant]),
    'teamId' => 'team_alpha',
    'membershipEpoch' => 0,
]);
$verifiedTeamProjection = is_array($verifiedTeamProjection) ? $verifiedTeamProjection : [];
check(
    _stattic_grant_decision($verifiedTeamProjection, '/', ['kind' => 'live'], ['member:mem_anyone'])['capabilities'] === []
        && _stattic_grant_decision(
            $verifiedTeamProjection,
            '/',
            ['kind' => 'live'],
            ['member:mem_anyone'],
            ['member:mem_anyone']
        )['capabilities'] === ['page.view'],
    'a verified-email team Grant admits only a member whose email is verified'
);
$otherTeamProjection = _stattic_compile_authorization_projection([
    ...$projectionEnvelope([$indexedGrant(0, ['kind' => 'team', 'teamId' => 'team_beta'])]),
    'teamId' => 'team_alpha',
    'membershipEpoch' => 0,
]);
check(
    is_array($otherTeamProjection)
        && _stattic_authority_generation($otherTeamProjection, 'member:mem_anyone') === null
        && _stattic_grant_candidates($otherTeamProjection, ['member:mem_anyone']) === [],
    'a team Grant for another team admits no member authority'
);
$epochlessTeamProjection = _stattic_compile_authorization_projection($projectionEnvelope([$teamGrant]));
check(
    is_array($epochlessTeamProjection)
        && $epochlessTeamProjection['grantIndex']['teamReference'] === null
        && _stattic_authority_generation($epochlessTeamProjection, 'member:mem_anyone') === null,
    'without a projection teamId, a team Grant admits nobody'
);
check(
    _stattic_compile_authorization_projection([
        ...$projectionEnvelope([$teamGrant]),
        'teamId' => 'team_alpha',
        'membershipEpoch' => -1,
    ]) === null,
    'a negative membership epoch is refused'
);
$nestedIndexGrant = $indexedGrant(0, ['kind' => 'public']);
$nestedIndexGrant['resources'] = ['include' => ['/docs/**'], 'exclude' => ['/docs/index.html/index.html']];
$legacyIndexProjection = _stattic_compile_authorization_projection($projectionEnvelope([$nestedIndexGrant]));
// A stored version-5 projection has the original exclude and only one alias.
$legacyIndexProjection['grantIndex']['public']['by_first_segment']['docs'][0]['exclude'] = [
    ['docs', 'index.html', 'index.html'], ['docs', 'index.html'],
];
$legacyIndexDecision = _stattic_grant_decision($legacyIndexProjection, '/docs/index.html/index.html', ['kind' => 'live'], []);
check(
    $legacyIndexDecision['capabilities'] === []
        && !_stattic_frame_grant_matches_path(
            $legacyIndexProjection['grantIndex']['public']['by_first_segment']['docs'][0],
            '/docs'
        ),
    'stored projections close every nested index alias for serving and frames without republishing'
);

$indexSubtreeGrant = $nestedIndexGrant;
$indexSubtreeGrant['resources']['exclude'] = ['/docs/index.html/**'];
$storedSubtreeProjection = _stattic_compile_authorization_projection($projectionEnvelope([$indexSubtreeGrant]));
$storedSubtreeProjection['grantIndex']['public']['by_first_segment']['docs'][0]['exclude'] = [
    ['docs', 'index.html', '**'],
];
$storedSubtreeDecision = _stattic_grant_decision($storedSubtreeProjection, '/docs/index.html', ['kind' => 'live'], []);
$storedSubtreeCompiled = $storedSubtreeProjection['grantIndex']['public']['by_first_segment']['docs'][0];
check(
    $storedSubtreeDecision['capabilities'] === []
        && !_stattic_frame_grant_matches_path($storedSubtreeCompiled, '/docs')
        && _stattic_frame_grant_matches_path($storedSubtreeCompiled, '/docs/child'),
    'stored index subtree exclusions close the index route without hiding sibling routes or frames'
);

// --- Grant-decision conformance: the shared corpus ------------------------------------
//
// This engine re-implements the Grant vocabulary of
// packages/common/src/utils/grants.ts, because a request is admitted here
// without calling home. The corpus is generated by that reference evaluator
// (packages/common/scripts/generate-grant-decision-fixtures.ts) and answered
// again here. Asserting WHICH Grant matched is the point: a verdict alone
// passes when the right answer comes out of the wrong rule.
require_once __DIR__ . '/grant-conformance.php';
$conformance = _stattic_test_grant_conformance_fixture(
    __DIR__ . '/../../packages/common/src/utils/grant-decision.fixtures.json'
);
check($conformance['cases'] !== [], 'grant conformance: the shared corpus is not empty');
foreach ($conformance['cases'] as $conformanceCase) {
    $answer = _stattic_test_grant_conformance_case($conformanceCase, $conformance['now']);
    $expectedCapabilities = $conformanceCase['expected']['capabilities'];
    $expectedGrantIds = $conformanceCase['expected']['matchedGrantIds'];
    sort($expectedCapabilities);
    sort($expectedGrantIds);
    check(
        $answer['compiled'] === $conformanceCase['phpProjectionCompiles']
            && $answer['capabilities'] === $expectedCapabilities
            && $answer['matchedGrantIds'] === $expectedGrantIds,
        'grant conformance: ' . $conformanceCase['name']
            . ' (expected ' . json_encode($conformanceCase['expected'])
            . ', got ' . json_encode($answer) . ')'
    );
}

check(
    _stattic_jwt_issuers_for_kid([['kid' => 'k1', 'publicKey' => 'p1'], ['kid' => 'k2', 'publicKey' => 'p2']], 'k2')
        === [['kid' => 'k2', 'publicKey' => 'p2']],
    'issuer candidates: exact kid selects that issuer'
);
check(
    _stattic_jwt_issuers_for_kid([['kid' => 'k1', 'publicKey' => 'p1']], 'nope') === [],
    'issuer candidates: kid miss yields no candidates'
);
check(
    _stattic_jwt_issuers_for_kid([['kid' => 'k1', 'publicKey' => 'p1'], ['kid' => 'k2', 'publicKey' => 'p2']], '')
        === [['kid' => 'k1', 'publicKey' => 'p1'], ['kid' => 'k2', 'publicKey' => 'p2']],
    'issuer candidates: a kid-less token keeps every key for retry'
);

// --- Visitor verify: per-request signature memo (shared/jwt.php) ---------------------

$memoCalls = 0;
$memoVerify = function () use (&$memoCalls): bool {
    $memoCalls++;
    return true;
};
check(_stattic_jwt_signature_valid_memo('fp-a', 'tok-1', $memoVerify) === true, 'sig memo: first call runs the verifier');
check(_stattic_jwt_signature_valid_memo('fp-a', 'tok-1', $memoVerify) === true && $memoCalls === 1, 'sig memo: warm call skips the verifier');
check(_stattic_jwt_signature_valid_memo('fp-b', 'tok-1', $memoVerify) === true && $memoCalls === 2, 'sig memo: different key material re-verifies the same token');
check(_stattic_jwt_signature_valid_memo('fp-a', 'tok-2', $memoVerify) === true && $memoCalls === 3, 'sig memo: different token re-verifies under the same key');
$memoDenies = 0;
$memoDeny = function () use (&$memoDenies): bool {
    $memoDenies++;
    return false;
};
check(_stattic_jwt_signature_valid_memo('fp-c', 'tok-1', $memoDeny) === false, 'sig memo: negative verdict is returned');
check(_stattic_jwt_signature_valid_memo('fp-c', 'tok-1', $memoDeny) === false && $memoDenies === 1, 'sig memo: negative verdict is memoized without re-running');

// End-to-end through _stattic_visitor_verify: the memo never changes a verdict,
// and time/state checks still run per call.
$jwtSignKeypair = sodium_crypto_sign_keypair();
$jwtIssuerA = [
    'alg' => 'EdDSA',
    'kid' => 'unit-k1',
    'publicKey' => _stattic_base64url_encode(sodium_crypto_sign_publickey($jwtSignKeypair)),
];
$jwtOtherKeypair = sodium_crypto_sign_keypair();
$jwtIssuerB = [
    'alg' => 'EdDSA',
    'kid' => 'unit-k1',
    'publicKey' => _stattic_base64url_encode(sodium_crypto_sign_publickey($jwtOtherKeypair)),
];
$mintEdDSA = static function (array $claims, string $secretKey): string {
    $header = _stattic_base64url_encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => 'unit-k1'], JSON_UNESCAPED_SLASHES));
    $body = _stattic_base64url_encode(json_encode($claims, JSON_UNESCAPED_SLASHES));
    $signingInput = $header . '.' . $body;
    return $signingInput . '.' . _stattic_base64url_encode(sodium_crypto_sign_detached($signingInput, $secretKey));
};
$jwtToken = $mintEdDSA(
    ['sub' => 'user:carol', 'grants' => ['user:carol'], 'spaceId' => 'spc_unit', 'generation' => 0, 'iss' => 'spacefast-api', 'aud' => 'spc_unit', 'host' => 'unit.test', 'exp' => time() + 600],
    sodium_crypto_sign_secretkey($jwtSignKeypair),
);

$jwtOptionsA = ['issuers' => [$jwtIssuerA], 'issuer' => 'spacefast-api', 'host' => 'unit.test', 'spaceId' => 'spc_unit', 'generation' => 0];
$jwtOptionsB = ['issuers' => [$jwtIssuerB], 'issuer' => 'spacefast-api', 'host' => 'unit.test', 'spaceId' => 'spc_unit', 'generation' => 0];
$jwtFirst = _stattic_visitor_verify($jwtToken, $jwtOptionsA);
check(is_array($jwtFirst) && $jwtFirst['sub'] === 'user:carol', 'visitor verify accepts a valid EdDSA token');

// The audience names the Space, so host binding rides in its own claim, and it
// still binds.
check(
    _stattic_visitor_verify($jwtToken, [...$jwtOptionsA, 'host' => 'other.test']) === null,
    'space-audienced token is rejected on a host its host claim does not name'
);
check(
    _stattic_visitor_verify(
        $mintEdDSA(
            ['sub' => 'user:carol', 'spaceId' => 'spc_unit', 'generation' => 0, 'iss' => 'spacefast-api', 'aud' => 'spc_unit', 'exp' => time() + 600],
            sodium_crypto_sign_secretkey($jwtSignKeypair),
        ),
        $jwtOptionsA
    ) === null,
    'space-audienced token without a host claim is rejected'
);
check(_stattic_visitor_verify($jwtToken, $jwtOptionsA) === $jwtFirst, 'memo-warm re-verify returns the identical verdict');
check(_stattic_visitor_verify($jwtToken, $jwtOptionsB) === null, 'memo is keyed by key material: the same token fails a different issuer key');
check(_stattic_visitor_verify($jwtToken, $jwtOptionsA) !== null, 'cross-key rejection does not poison the original verdict');

$jwtForged = $mintEdDSA(
    ['sub' => 'user:mallory', 'grants' => ['user:mallory'], 'spaceId' => 'spc_unit', 'generation' => 0, 'iss' => 'spacefast-api', 'aud' => 'spc_unit', 'host' => 'unit.test', 'exp' => time() + 600],
    sodium_crypto_sign_secretkey($jwtOtherKeypair),
);
check(_stattic_visitor_verify($jwtForged, $jwtOptionsA) === null, 'wrong-key token is rejected');
check(_stattic_visitor_verify($jwtForged, $jwtOptionsA) === null, 'wrong-key token stays rejected on the memo-warm path');

// Time/session checks stay outside the signature memo.
check(_stattic_visitor_verify($jwtToken, [...$jwtOptionsA, 'generation' => 3]) === null, 'generation mismatch rejects despite a warm signature memo');
check(_stattic_visitor_verify($jwtToken, [...$jwtOptionsA, 'generation' => null]) !== null, 'a lane that passes a null generation does not compare the claim');
$jwtExpired = $mintEdDSA(
    ['sub' => 'user:carol', 'grants' => ['user:carol'], 'spaceId' => 'spc_unit', 'generation' => 0, 'iss' => 'spacefast-api', 'aud' => 'spc_unit', 'host' => 'unit.test', 'exp' => time() - 3600],
    sodium_crypto_sign_secretkey($jwtSignKeypair),
);
check(_stattic_visitor_verify($jwtExpired, $jwtOptionsA) === null, 'expired token is rejected (exp check runs outside the memo)');

// Rotation: trying another live key first must not sign the visitor out.
$mintKidless = static function (array $claims, string $secretKey): string {
    $header = _stattic_base64url_encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT'], JSON_UNESCAPED_SLASHES));
    $body = _stattic_base64url_encode(json_encode($claims, JSON_UNESCAPED_SLASHES));
    $signingInput = $header . '.' . $body;
    return $signingInput . '.' . _stattic_base64url_encode(sodium_crypto_sign_detached($signingInput, $secretKey));
};
$jwtKidless = $mintKidless(
    ['sub' => 'user:dave', 'grants' => ['user:dave'], 'spaceId' => 'spc_unit', 'generation' => 0, 'iss' => 'spacefast-api', 'aud' => 'spc_unit', 'host' => 'unit.test', 'exp' => time() + 600],
    sodium_crypto_sign_secretkey($jwtSignKeypair),
);
$jwtRotationVerdict = _stattic_visitor_verify($jwtKidless, [
    'issuers' => [$jwtIssuerB, $jwtIssuerA],
    'issuer' => 'spacefast-api',
    'host' => 'unit.test',
    'spaceId' => 'spc_unit',
    'generation' => 0,
]);
check(
    is_array($jwtRotationVerdict) && $jwtRotationVerdict['sub'] === 'user:dave',
    'kid-less token verifies against a later key when the first candidate fails'
);

// The request boundary decodes and NFC-normalizes once. Access scoping only
// canonicalizes the already-decoded identity it receives.
check(_stattic_grant_pattern_segments('/docs/%2541.txt') === null, 'grant projection refuses residual percent encodings');
check(_stattic_scope_path('/docs/index.html/index.html') === '/docs', 'access path index aliases have a stable identity');
check(_stattic_scope_path('/docs//intro/') === '/docs/intro', 'access path collapses duplicate and trailing separators');
check(_stattic_scope_path('/docs/./guide/../intro/index.html') === '/docs/intro', 'access path resolves dots and index alias');
check(_stattic_artifact_scope_path('/docs/./guide/../intro/index.html') === '/docs/intro/index.html', 'artifact access path retains the resolved index file');
check(
    _stattic_scope_contains('/docs', '/docs/intro') && !_stattic_scope_contains('/docs', '/admin'),
    'access scope contains only itself and descendant paths'
);
check(_stattic_scope_path(_stattic_canonical_request_path('/caf%C3%A9') ?? '') === '/café', 'access path uses decoded UTF-8');
check(_stattic_scope_path(_stattic_canonical_request_path('/%252e%252e/secret') ?? '') === '/%2e%2e/secret', 'access path never decodes twice');
check(_stattic_canonical_request_path('/' . str_repeat('a', 2047)) !== null, 'request boundary accepts its 2048-byte path limit');
check(_stattic_canonical_request_path('/' . str_repeat('a', 2048)) === null, 'request boundary rejects non-handoff paths over 2048 bytes');
$longHandoffPath = '/__spacefast/in/' . str_repeat('a', 64) . '.' . str_repeat('b', 2200) . '.' . str_repeat('c', 86);
check(_stattic_canonical_request_path($longHandoffPath) === $longHandoffPath, 'request boundary accepts /__spacefast/in/ handoff JWTs over 2048 bytes');
check(_stattic_canonical_request_path('/__spacefast/in/' . str_repeat('a', 2100)) === null, 'request boundary rejects non-JWT /__spacefast/in/ paths over 2048 bytes');
check(_stattic_canonical_request_path('/' . str_repeat("\u{0301}", 1024)) === null, 'request boundary rejects oversized combining-mark input before normalization');
foreach ([' relative', '//host/path', '/%2fsecret', '/%5csecret', '/%3fsecret', '/%23secret', '/%00secret', '/%zz'] as $invalidAccessPath) {
    check(_stattic_canonical_request_path($invalidAccessPath) === null, 'request boundary rejects ambiguous input: ' . $invalidAccessPath);
}

// Clean-URL knob resolution lives in the finalize compiler, so the resolver
// tests live in crates/stattic-runtime-core.

// --- Job runner: backoff policy, time-stop, lane derivation (§22) ----------------------

check(_stattic_runtime_job_backoff_delay_seconds(1) === 10.0, 'job backoff: attempt 1 is the floor (10s)');
check(_stattic_runtime_job_backoff_delay_seconds(2) === 15.0, 'job backoff: attempt 2 is 10 * 1.5');
check(_stattic_runtime_job_backoff_delay_seconds(3) === 22.5, 'job backoff: attempt 3 is 10 * 1.5^2');
check(
    abs(_stattic_runtime_job_backoff_delay_seconds(4) - 33.75) < 0.001,
    'job backoff: attempt 4 is 10 * 1.5^3'
);
check(_stattic_runtime_job_backoff_delay_seconds(50) === 900.0, 'job backoff: caps at 15 minutes');
check(_stattic_runtime_job_backoff_delay_seconds(0) === 10.0, 'job backoff: attempt below 1 clamps to the floor');

$epoch = 1_800_000_000;
check(
    !_stattic_runtime_job_time_stopped(null, $epoch),
    'job time-stop: no first_failed_at means not stopped'
);
check(
    !_stattic_runtime_job_time_stopped(gmdate('c', $epoch - (8 * 3600 - 1)), $epoch),
    'job time-stop: one second under 8h is not stopped yet'
);
check(
    _stattic_runtime_job_time_stopped(gmdate('c', $epoch - 8 * 3600), $epoch),
    'job time-stop: exactly 8h since first failure is stopped'
);
check(
    _stattic_runtime_job_time_stopped(gmdate('c', $epoch - 9 * 3600), $epoch),
    'job time-stop: past 8h since first failure is stopped'
);

// Only the maintenance tick remains. Space moves are a control-plane workflow
// (D21/D72/D96), so there is no transfer lane to derive.
foreach ([
    'maintenance_tick' => 'bulk',
] as $type => $expectedLane) {
    check(
        _stattic_runtime_job_lane_for_type($type) === $expectedLane,
        "job lane: {$type} derives to {$expectedLane}"
    );
}

$unknownLaneThrew = false;
try {
    _stattic_runtime_job_lane_for_type('not_a_real_job_type');
} catch (StatticJobFatal $error) {
    $unknownLaneThrew = $error->getMessage() === 'unknown_job_type';
}
check($unknownLaneThrew, 'job lane: unknown type throws StatticJobFatal(unknown_job_type)');

// Admission and the transition primitive are filesystem I/O, not pure logic.
// job-runner.test.ts owns their HTTP surface; what lives here is the state the
// routes cannot reach — a runner holding a claim across another writer's
// transition — exercised against a throwaway private root rather than through
// an invented test-only route or a barrier in production code.
function _stattic_job_runner_unit_temp_private_root(): string
{
    // realpath() the base first: storage.php re-resolves ancestors on every write,
    // so a literal /tmp where it is a symlink (macOS: /tmp -> /private/tmp) would
    // mismatch the path handed to the job functions.
    $base = realpath(sys_get_temp_dir());
    if (!is_string($base)) {
        $base = sys_get_temp_dir();
    }
    $root = $base . '/stattic-jobs-unit-' . bin2hex(random_bytes(6)) . '/.stattic/storage';
    mkdir($root, 0775, true);
    return $root;
}

function _stattic_job_runner_unit_rm_recursive(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        _stattic_job_runner_unit_rm_recursive($path . '/' . $entry);
    }
    @rmdir($path);
}

$jobsPrivateRoot = _stattic_job_runner_unit_temp_private_root();
$jobScope = [
    'type' => 'maintenance_tick',
    'idempotency_key' => 'idem-1',
    'payload' => ['target' => 3],
    'space_id' => 'spc_unit',
    'operation_id' => 'op_test',
];
$jobBudget = static fn (): float => microtime(true) + 2.0;
$admitted = _stattic_runtime_job_create($jobsPrivateRoot, $jobScope, $jobBudget());
check($admitted['outcome'] === 'created', 'job_create: a new identity is admitted');
$created = $admitted['job'];
check($created['type'] === 'maintenance_tick', 'job_create: stamps the signed type');
check($created['lane'] === 'bulk', 'job_create: lane derived from type');
check($created['status'] === 'pending', 'job_create: starts pending');
check($created['space_id'] === 'spc_unit', 'job_create: takes space_id from the signed scope');
check($created['operation_id'] === 'op_test', 'job_create: takes operation_id from the signed scope');
check($created['payload'] === ['target' => 3], 'job_create: the record payload IS the signed payload');
check(
    is_file(_stattic_runtime_job_path($jobsPrivateRoot, $created['id'])),
    'job_create: writes the queue record to disk'
);

$journalPath = $jobsPrivateRoot . '/runtime/journal.jsonl';
$journalLines = is_file($journalPath) ? array_filter(explode("\n", (string) file_get_contents($journalPath))) : [];
$createdEvents = array_filter($journalLines, static fn ($line) => str_contains($line, '"job_created"'));
check(count($createdEvents) === 1, 'job_create: journals exactly one job_created event');

$again = _stattic_runtime_job_create($jobsPrivateRoot, $jobScope, $jobBudget());
check(
    $again['outcome'] === 'existing' && $again['job']['id'] === $created['id'],
    'job_create: one identity admits one job'
);
$queueFiles = glob(_stattic_runtime_jobs_queue_dir($jobsPrivateRoot) . '/*.json') ?: [];
check(count($queueFiles) === 1, 'job_create: a repeated identity creates no second file');

$conflicting = _stattic_runtime_job_create(
    $jobsPrivateRoot,
    ['payload' => ['target' => 999]] + $jobScope,
    $jobBudget()
);
check(
    $conflicting['outcome'] === 'conflict' && $conflicting['job'] === null,
    'job_create: the same key carrying different work is refused, not answered with the old job'
);

$publicResponse = _stattic_runtime_job_public_response($created);
check(
    !array_key_exists('attestation', $publicResponse) && !array_key_exists('generation', $publicResponse),
    'job public response: never hands back the engine envelope or its fencing state'
);
check($publicResponse['payload']['target'] === 3, 'job public response: keeps the job payload');

// A stale runner must never resurrect work another writer moved on. The claim
// generation is the fence: the runner holds the generation it claimed, and
// every write it makes afterwards is compared against it. There is no HTTP
// surface that can hold a claim across another writer's transition, so the
// primitive is exercised here rather than through an invented test-only route.
$fenceRoot = _stattic_job_runner_unit_temp_private_root();
$fenced = _stattic_runtime_job_create($fenceRoot, [
    'type' => 'maintenance_tick',
    'idempotency_key' => 'idem-fence',
    'payload' => [],
    'space_id' => 'spc_fence',
    'operation_id' => 'op_fence',
], $jobBudget())['job'];
$claimed = _stattic_runtime_job_claim($fenceRoot, $fenced['id'], 'bulk', time(), $jobBudget());
check(
    $claimed['outcome'] === 'applied' && $claimed['record']['status'] === 'running',
    'job claim: a pending job is claimed into running'
);
$runner = $claimed['record'];

// Another writer takes the job terminal while that runner is mid-step.
check(
    _stattic_runtime_job_record_failure($fenceRoot, $runner, 'canceled', null, true, time(), $jobBudget()) === 'dead_letter',
    'job failure: a fatal transition moves the claimed job to terminal storage'
);
check(
    !is_file(_stattic_runtime_job_path($fenceRoot, $fenced['id'])),
    'dead-letter: the queue record is unlinked'
);

$stale = $runner;
$stale['status'] = 'complete';
$resurrect = _stattic_runtime_job_persist($fenceRoot, $stale, $jobBudget());
check($resurrect['outcome'] === 'conflict', 'stale runner: a write fenced on an overtaken generation is refused');
check(
    !is_file(_stattic_runtime_job_path($fenceRoot, $fenced['id'])),
    'stale runner: the refused write left no resurrected queue record'
);
$fencedRead = _stattic_runtime_job_read($fenceRoot, $fenced['id']);
check(
    $fencedRead['terminal'] === true && $fencedRead['record']['status'] === 'failed',
    'stale runner: the terminal record still stands, and is what a read returns'
);

// --- CAS install (§8) ----------------------------------------------------------------

// D14/D15 deleted the per-version file tree, so `_stattic_runtime_blob_link` has
// no caller and its tests went with it. What remains is the write path every
// ingest lane shares: verified bytes at the CAS key `spaces/<s>/blobs/<aa>/<sha>` (D16).
$blobSource = $jobsPrivateRoot . '/runtime/blob-source.txt';
_stattic_runtime_mkdir(dirname($blobSource));
file_put_contents($blobSource, 'blob bytes');
$blobSha = hash('sha256', 'blob bytes');
_stattic_runtime_blob_put($jobsPrivateRoot, 'spc_blob_unit', $blobSource, $blobSha);
check(_stattic_runtime_blob_has($jobsPrivateRoot, 'spc_blob_unit', $blobSha), 'blob store: put makes a sha addressable in the space store');
check(!is_file($blobSource), 'blob store: put renames the tmp source away');
$casPath = $jobsPrivateRoot . '/spaces/spc_blob_unit/blobs/' . substr($blobSha, 0, 2) . '/' . $blobSha;
check(
    is_file($casPath) && file_get_contents($casPath) === 'blob bytes',
    'blob store: the CAS key is derived from the sha, never stored'
);
check(
    !_stattic_runtime_blob_has($jobsPrivateRoot, 'spc_other_space', $blobSha),
    'blob store: the CAS is per-space, so the same sha is not addressable elsewhere'
);

_stattic_job_runner_unit_rm_recursive(dirname(dirname($jobsPrivateRoot)));

// --- Proxy cache policy: explicit opt-in, bounded status/header gates ---------

$relayOrigin = [
    ['Content-Type', 'application/json'],
    ['Cache-Control', 'public, max-age=300, s-maxage=600'],
    ['ETag', '"abc123"'],
    ['Last-Modified', 'Wed, 01 Jul 2026 00:00:00 GMT'],
    ['Expires', 'Thu, 02 Jul 2026 00:00:00 GMT'],
    ['Vary', 'Accept-Encoding'],
    ['Age', '42'],
    ['Transfer-Encoding', 'chunked'],
    ['Connection', 'keep-alive'],
    ['Content-Length', '128'],
    ['Surrogate-Control', 'max-age=86400'],
    ['CDN-Cache-Control', 'max-age=86400'],
];
$sharedPolicy = _stattic_proxy_response_cache_policy(true, 200, $relayOrigin, false);
check($sharedPolicy['cache_control'] === STATTIC_PROXY_SHARED_CACHE_POLICY, 'proxy cache: explicit safe GET response gets the bounded shared policy');
$relayed = _stattic_proxy_response_header_lines($relayOrigin, [], [], $sharedPolicy);
$relayedNames = array_map(static fn (array $line): string => strtolower($line[0]), $relayed);
check(in_array(['Cache-Control', STATTIC_PROXY_SHARED_CACHE_POLICY], $relayed, true), 'proxy cache: platform shared policy replaces origin cache metadata');
check(in_array(['ETag', '"abc123"'], $relayed, true), 'proxy relay: origin ETag reaches the client');
check(in_array(['Last-Modified', 'Wed, 01 Jul 2026 00:00:00 GMT'], $relayed, true), 'proxy relay: origin Last-Modified reaches the client');
check(in_array(['Vary', 'Accept-Encoding'], $relayed, true), 'proxy relay: origin Vary reaches the client');
check(!in_array('expires', $relayedNames, true), 'proxy cache: origin Expires never replaces platform policy');
check(!in_array('age', $relayedNames, true), 'proxy cache: origin Age never leaks into the new cache policy');
check(!in_array('transfer-encoding', $relayedNames, true), 'proxy relay: hop-by-hop Transfer-Encoding is stripped');
check(!in_array('connection', $relayedNames, true), 'proxy relay: hop-by-hop Connection is stripped');
check(!in_array('content-length', $relayedNames, true), 'proxy relay: origin Content-Length is re-framed, not relayed');
check(!in_array('surrogate-control', $relayedNames, true), 'proxy relay: origin Surrogate-Control never reaches the edge');
check(!in_array('cdn-cache-control', $relayedNames, true), 'proxy relay: origin CDN-Cache-Control never reaches the edge');
check(count(array_keys($relayedNames, 'cache-control', true)) === 1, 'proxy relay: exactly one Cache-Control on a cacheable relay');

$protectedPolicy = _stattic_proxy_response_cache_policy(true, 200, $relayOrigin, true);
$protectedLines = _stattic_proxy_response_header_lines($relayOrigin, [], [], $protectedPolicy);
$protectedNames = array_map(static fn (array $line): string => strtolower($line[0]), $protectedLines);
check(in_array(['Cache-Control', STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE], $protectedLines, true), 'proxy relay: access-protected responses pin private revalidation');
check(count(array_keys($protectedNames, 'cache-control', true)) === 1, 'proxy relay: protected responses carry exactly one Cache-Control');
check(!in_array('expires', $protectedNames, true), 'proxy relay: protected responses drop origin Expires');
check(!in_array('age', $protectedNames, true), 'proxy relay: protected responses drop origin Age');
check(!in_array('set-cookie', $protectedNames, true), 'proxy relay: protected responses still never relay Set-Cookie');
check(in_array(['ETag', '"abc123"'], $protectedLines, true), 'proxy relay: protected responses keep validators (inert under no-store)');

$platformOverride = _stattic_proxy_response_header_lines(
    [['Cache-Control', 'public, max-age=600'], ['X-Origin', 'up']],
    ['cache-control' => true, 'x-origin' => true],
    [['Cache-Control', 'no-cache'], ['cLeAr-SiTe-DaTa', '"cookies"']],
    _stattic_proxy_response_cache_policy(false, 200, [], false)
);
check(in_array(['Cache-Control', STATTIC_PROXY_EDGE_CACHE_POLICY], $platformOverride, true), 'proxy cache: classifier policy wins over platform and origin cache metadata');
check(!in_array(['Cache-Control', 'public, max-age=600'], $platformOverride, true), 'proxy relay: platform-overridden origin Cache-Control is suppressed');
check(!in_array(['X-Origin', 'up'], $platformOverride, true), 'proxy relay: platform-suppressed origin headers stay suppressed');
check(count(array_filter($platformOverride, static fn (array $line): bool => strtolower($line[0]) === 'clear-site-data')) === 0, 'proxy relay: retained configured headers cannot clear browser state');
check(count(array_filter($platformOverride, static fn (array $line): bool => strtolower($line[0]) === 'cache-control')) === 1, 'proxy relay: platform override emits exactly one Cache-Control');

foreach ([
    [['Set-Cookie', 'session=secret']],
    [['Vary', '*']],
    [['Vary', 'Authorization']],
    [['Vary', 'X-Forwarded-For']],
    [['Cache-Control', 'public, no-store']],
    [['Cache-Control', 'private="Authorization"']],
    [['Pragma', 'no-cache']],
] as $unsafeOrigin) {
    check(
        _stattic_proxy_response_cache_policy(true, 200, $unsafeOrigin, false)['cache_control'] === STATTIC_PROXY_EDGE_CACHE_POLICY,
        'proxy cache: personalized or restrictive upstream metadata revokes shared caching'
    );
}
check(
    _stattic_proxy_response_cache_policy(false, 200, [], false)['cache_control'] === STATTIC_PROXY_EDGE_CACHE_POLICY,
    'proxy cache: a request the route never made shared-eligible stays no-store'
);

// Request-side eligibility (the boolean the serving path hands the classifier).
check(
    _stattic_proxy_cache_request_eligible('shared', [], [], 'GET', false),
    'proxy cache: an opted anonymous safe GET is shared-cache eligible'
);
check(
    !_stattic_proxy_cache_request_eligible(null, [], [], 'GET', false),
    'proxy cache: an unopted route stays no-store'
);
check(
    !_stattic_proxy_cache_request_eligible('shared', [], [], 'POST', false),
    'proxy cache: unsafe request methods stay no-store'
);
check(
    !_stattic_proxy_cache_request_eligible('shared', ['Authorization' => 'Bearer configured'], [], 'GET', false),
    'proxy cache: a static Authorization route header revokes shared caching'
);
check(
    !_stattic_proxy_cache_request_eligible('shared', ['Cookie' => 'session=configured'], [], 'GET', false),
    'proxy cache: a static Cookie route header revokes shared caching'
);

// Conditional-request relay: client validators forward upstream for safe methods
// and are never duplicated when forwardHeaders already lists them.
/**
 * Stage inbound request headers where php-fpm stages them, because $_SERVER is
 * what _stattic_relay_inbound_headers() reads. Existing request params are
 * cleared first, so a stage is TOTAL: an exact-set assertion sees only the
 * headers named here.
 *
 * @param array<string,string> $headers
 */
function stage_inbound_headers(array $headers): void
{
    foreach (array_keys($_SERVER) as $key) {
        if (str_starts_with((string) $key, 'HTTP_') || $key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
            unset($_SERVER[$key]);
        }
    }
    foreach ($headers as $name => $value) {
        $upper = strtoupper(str_replace('-', '_', (string) $name));
        $_SERVER[in_array($upper, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $upper : 'HTTP_' . $upper] = $value;
    }
}
stage_inbound_headers([
    'If-None-Match' => '"abc123"',
    'If-Modified-Since' => 'Wed, 01 Jul 2026 00:00:00 GMT',
    'X-Other' => 'ignored',
]);
$conditionalForwarded = _stattic_collect_proxy_request_headers([], [], true);
check(in_array('If-None-Match: "abc123"', $conditionalForwarded, true), 'proxy conditionals: If-None-Match forwards upstream for safe methods');
check(in_array('If-Modified-Since: Wed, 01 Jul 2026 00:00:00 GMT', $conditionalForwarded, true), 'proxy conditionals: If-Modified-Since forwards upstream for safe methods');
check(!in_array('X-Other: ignored', $conditionalForwarded, true), 'proxy conditionals: non-allowlisted headers still do not forward');
$conditionalUnsafe = _stattic_collect_proxy_request_headers([], [], false);
check(!in_array('If-None-Match: "abc123"', $conditionalUnsafe, true), 'proxy conditionals: unsafe upstream methods do not forward validators');
$conditionalAllowlisted = _stattic_collect_proxy_request_headers([], ['If-None-Match'], false);
check(count(array_keys($conditionalAllowlisted, 'If-None-Match: "abc123"', true)) === 1, 'proxy conditionals: a forwardHeaders-listed validator forwards exactly once');
stage_inbound_headers([]);

// A shared-cache candidate must be anonymous at the origin, so two visitor
// addresses produce the same headers. The unshared path keeps X-Forwarded-For.
$originalRemoteAddress = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
$anonymousFirst = _stattic_collect_proxy_request_headers([], [], true);
$_SERVER['REMOTE_ADDR'] = '203.0.113.20';
$anonymousSecond = _stattic_collect_proxy_request_headers([], [], true);
check($anonymousFirst === $anonymousSecond, 'proxy shared cache: outbound headers do not vary by visitor address');
check(count(array_filter($anonymousFirst, static fn (string $header): bool => str_starts_with(strtolower($header), 'x-forwarded-for:'))) === 0, 'proxy shared cache: anonymous outbound headers omit X-Forwarded-For');

$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
$ordinaryFirst = _stattic_collect_proxy_request_headers([], []);
$_SERVER['REMOTE_ADDR'] = '203.0.113.20';
$ordinarySecond = _stattic_collect_proxy_request_headers([], []);
check(in_array('X-Forwarded-For: 203.0.113.10', $ordinaryFirst, true), 'proxy request: unshared outbound headers preserve the first visitor address');
check(in_array('X-Forwarded-For: 203.0.113.20', $ordinarySecond, true), 'proxy request: unshared outbound headers preserve the second visitor address');
if ($originalRemoteAddress === null) {
    unset($_SERVER['REMOTE_ADDR']);
} else {
    $_SERVER['REMOTE_ADDR'] = $originalRemoteAddress;
}

// --- Proxy body streaming: response-size limit state machine (runtime/proxy.php) ---
// The curl leg cannot be driven in-process (egress policy denies loopback
// upstreams), so the streaming decisions live in pure helpers asserted here: a
// declared oversize Content-Length is rejected before headers (clean 502), and
// only a lying or chunking origin hits the mid-stream abort.

check(_stattic_proxy_origin_content_length([['Content-Type', 'text/html'], ['Content-Length', '1024']]) === 1024, 'proxy stream: origin Content-Length parses from raw header pairs');
check(_stattic_proxy_origin_content_length([['content-length', ' 2048 ']]) === 2048, 'proxy stream: Content-Length parsing is case- and whitespace-tolerant');
check(_stattic_proxy_origin_content_length([['Content-Type', 'text/html']]) === null, 'proxy stream: absent Content-Length reads as unknown');
check(_stattic_proxy_origin_content_length([['Content-Length', 'chunked-nonsense']]) === null, 'proxy stream: malformed Content-Length reads as unknown, not zero');
check(_stattic_proxy_origin_content_length([['Content-Length', '-1']]) === null, 'proxy stream: negative Content-Length reads as unknown');
check(_stattic_proxy_origin_content_length([['Content-Length', '100'], ['Content-Length', '200']]) === null, 'proxy stream: self-contradictory duplicate Content-Length reads as unknown');
check(_stattic_proxy_origin_content_length([['Content-Length', '100'], ['Content-Length', '100']]) === 100, 'proxy stream: agreeing duplicate Content-Length still parses');

check(_stattic_proxy_stream_limit_decision(2000, false, 0, 100, 1000) === 'reject', 'proxy stream: declared-oversize origin is rejected before headers are emitted');
check(_stattic_proxy_stream_limit_decision(null, false, 0, 1500, 1000) === 'reject', 'proxy stream: a first chunk already over the limit is rejected before headers');
check(_stattic_proxy_stream_limit_decision(500, false, 0, 100, 1000) === 'relay', 'proxy stream: an in-limit declared body relays its first chunk');
check(_stattic_proxy_stream_limit_decision(null, false, 0, 100, 1000) === 'relay', 'proxy stream: an undeclared-length body relays until the counter says otherwise');
check(_stattic_proxy_stream_limit_decision(null, true, 900, 200, 1000) === 'abort', 'proxy stream: crossing the limit mid-stream aborts the transfer (truncation, not an error page)');
check(_stattic_proxy_stream_limit_decision(null, true, 800, 200, 1000) === 'relay', 'proxy stream: exactly reaching the limit still relays');
check(_stattic_proxy_stream_limit_decision(null, true, 0, 0, 0) === 'relay', 'proxy stream: a zero-byte chunk at a zero limit does not abort');

// --- Response cache policy (shared/cache-policy.php) --------------------------------
//
// One decision for every lane. The dynamic lanes (Zero, Functions) declare no
// policy, so whatever a runner, upstream or `_headers` rule declared is suppressed.

require_once __DIR__ . '/../engine/shared/cache-policy.php';
require_once __DIR__ . '/../engine/deprecated/zero-0.8/runtime.php';

$dynamicPublic = _stattic_cache_policy(['public' => STATTIC_CACHE_CONTROL_NO_STORE]);
check(
    $dynamicPublic['lines'] === [['Cache-Control', STATTIC_CACHE_CONTROL_NO_STORE]],
    'cache policy: a declared policy cannot opt a dynamic response into shared cache'
);
check(
    in_array('cache-control', $dynamicPublic['suppress'], true)
        && in_array('expires', $dynamicPublic['suppress'], true)
        && in_array('age', $dynamicPublic['suppress'], true),
    'cache policy: every shared-cache policy header a lane could relay is suppressed'
);

$protectedResponse = _stattic_cache_policy(['private' => true, 'public' => 'public, max-age=600']);
check(
    $protectedResponse['lines'] === [
        ['Cache-Control', STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE],
        ['Vary', 'Cookie'],
        ['X-Robots-Tag', 'noindex, nofollow'],
        ['Cross-Origin-Resource-Policy', 'same-origin'],
        ['Content-Security-Policy', "frame-ancestors 'none'"],
    ],
    'cache policy: access-protected responses pin private revalidation and the canonical private boundary'
);
// The framing allowlist is assembled from origins, so this parser is the
// boundary. Every rejected value below looks like an origin and is not one; the
// last two show directive injection is impossible because nothing past the
// origin is read.
check(
    array_map(_stattic_absolute_url_origin(...), [
        'https://live.example/',
        'http://live.example:8443/path?q=1',
        '//live.example/',
        'javascript:alert(1)',
        'ftp://live.example/',
        'https://evil.example@live.example/',
        'https://live.example/;script-src *',
        'http://[::1]:8080/',
        null,
    ]) === [
        'https://live.example',
        'http://live.example:8443',
        null,
        null,
        null,
        null,
        'https://live.example',
        'http://[::1]:8080',
        null,
    ],
    'framing boundary: only an absolute http(s) URL yields an origin, and only its origin'
);
check(
    in_array('vary', $protectedResponse['suppress'], true)
        && in_array('x-robots-tag', $protectedResponse['suppress'], true)
        && in_array('access-control-allow-origin', $protectedResponse['suppress'], true),
    'cache policy: a protected response never relays the headers the boundary owns'
);

check(
    _stattic_cache_policy([
        'private' => true,
        'no_store' => true,
        'public' => STATTIC_DEFAULT_EDGE_CACHE_CONTROL,
    ])['cache_control'] === STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE,
    'cache policy: a private response the browser must not keep either is no-store'
);

$laneOwned = _stattic_cache_policy(['public' => null]);
check(
    $laneOwned['cache_control'] === null && $laneOwned['lines'] === [] && $laneOwned['suppress'] === [],
    'cache policy: a lane that declares no public policy keeps its own response headers'
);

$relayed = _stattic_cache_policy_apply_lines(
    _stattic_cache_policy(['private' => true, 'public' => null]),
    [['X-Origin', 'up'], ['Vary', 'Accept-Encoding'], ['X-Robots-Tag', 'index']]
);
check(
    in_array(['X-Origin', 'up'], $relayed, true)
        && in_array(['Vary', 'Accept-Encoding, Cookie'], $relayed, true)
        && in_array(['X-Robots-Tag', 'noindex, nofollow'], $relayed, true)
        && count(array_filter($relayed, static fn (array $line): bool => strtolower($line[0]) === 'x-robots-tag')) === 1,
    'cache policy: relayed lines survive a private verdict except where the boundary owns the header'
);

// --- Zero realtime replay credential (deprecated/zero-0.8/runtime.php) -----------------------------
//
// The fleet secret on `x-spacefast-runtime-realtime-token` comes only from
// process config. A visitor request header is untrusted (not in the edge strip
// list) and never a fallback.

$replayServer = $_SERVER;
check(
    _stattic_zero_replay_headers([]) === ['Accept: application/json'],
    'zero replay: no configured token means no credential is presented'
);
putenv('SPACEFAST_ZERO_REALTIME_TOKEN=fleet-secret');
check(
    in_array('X-Spacefast-Runtime-Realtime-Token: fleet-secret', _stattic_zero_replay_headers([]), true),
    'zero replay: the process-config token is presented on the runtime header'
);
$_SERVER['HTTP_X_SPACEFAST_RUNTIME_REALTIME_TOKEN'] = 'visitor-token';
check(
    !in_array('X-Spacefast-Runtime-Realtime-Token: visitor-token', _stattic_zero_replay_headers([]), true),
    'zero replay: a visitor request header never supplies the credential'
);
putenv('SPACEFAST_ZERO_REALTIME_TOKEN');
check(
    _stattic_zero_replay_headers([]) === ['Accept: application/json'],
    'zero replay: with no configured token, a visitor request header is not a fallback'
);
unset($_SERVER['HTTP_X_SPACEFAST_RUNTIME_REALTIME_TOKEN']);
foreach ([
    ['header injection', "secret\r\nX-Injected: 1"],
    ['oversize', str_repeat('t', STATTIC_ZERO_REALTIME_TOKEN_MAX_BYTES + 1)],
    ['empty', ''],
] as [$label, $token]) {
    putenv('SPACEFAST_ZERO_REALTIME_TOKEN=' . $token);
    check(
        _stattic_zero_replay_headers([]) === ['Accept: application/json'],
        "zero replay: a {$label} configured token is not presented"
    );
}
putenv('SPACEFAST_ZERO_REALTIME_TOKEN');
$_SERVER = $replayServer;
check(
    _stattic_zero_replay_headers([
        'realtime' => ['eventCallback' => ['token' => 'callback-token']],
    ]) === ['Accept: application/json', 'Authorization: Bearer callback-token'],
    'zero replay: the version-scoped callback capability authorizes replay without a fleet secret'
);

// --- Signed build artifacts ------------------------------------------------------------

$digest = str_repeat('a', 64);

// A real Ed25519 keypair, JWKS and signature. The bundle token is the platform's
// runtime JWT, so this exercises the same parse/verify path as every other token.
$keypair = sodium_crypto_sign_keypair();
$artifactSecretKey = sodium_crypto_sign_secretkey($keypair);
$artifactPublicKey = sodium_crypto_sign_publickey($keypair);
putenv('SPACEFAST_RUNTIME_INSTANCE_ID=rti_test');
putenv('SPACEFAST_RUNTIME_JWKS_B64=' . base64_encode(json_encode([
    'keys' => [[
        'kty' => 'OKP',
        'crv' => 'Ed25519',
        'x' => _stattic_base64url_encode($artifactPublicKey),
        'kid' => 'runtime',
        'alg' => 'EdDSA',
        'use' => 'sig',
    ]],
])));

$configuredJwksRoot = realpath(sys_get_temp_dir())
    . '/spacefast-jwks-' . bin2hex(random_bytes(8)) . '/.stattic/storage';
mkdir($configuredJwksRoot . '/runtime', 0700, true);
$configuredJwks = _stattic_runtime_jwks($configuredJwksRoot, false);
$configuredJwksCache = json_decode(
    (string) file_get_contents($configuredJwksRoot . '/runtime/jwks.json'),
    true
);
check(
    is_array($configuredJwks)
        && ($configuredJwksCache['source'] ?? null) === 'configured'
        && ($configuredJwksCache['jwks'] ?? null) === $configuredJwks,
    'runtime JWKS: configured provider keys persist for the no-bootstrap blob gate'
);
putenv('SPACEFAST_RUNTIME_JWKS_B64');
check(
    _stattic_runtime_jwks($configuredJwksRoot, false) === $configuredJwks,
    'runtime JWKS: the blob gate can read the persisted configured keys without provider bootstrap'
);
_stattic_job_runner_unit_rm_recursive(dirname($configuredJwksRoot, 2));
putenv('SPACEFAST_RUNTIME_JWKS_B64=' . base64_encode(json_encode([
    'keys' => [[
        'kty' => 'OKP',
        'crv' => 'Ed25519',
        'x' => _stattic_base64url_encode($artifactPublicKey),
        'kid' => 'runtime',
        'alg' => 'EdDSA',
        'use' => 'sig',
    ]],
])));

// --- Platform key rotation: the fetched JWKS decides once a box holds one ---------

$rotationRoot = realpath(sys_get_temp_dir()) . '/spacefast-rotation-' . bin2hex(random_bytes(8)) . '/.stattic/storage';
mkdir($rotationRoot . '/runtime', 0700, true);
$rotationNext = sodium_crypto_sign_keypair();
$rotationNextJwk = [
    'kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'spacefast-runtime-next', 'alg' => 'EdDSA', 'use' => 'sig',
    'x' => _stattic_base64url_encode(sodium_crypto_sign_publickey($rotationNext)),
];
$rotationLocalJwk = [
    'kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'runtime', 'alg' => 'EdDSA', 'use' => 'sig',
    'x' => _stattic_base64url_encode($artifactPublicKey),
];
$rotationKids = static fn (array $keys): array => array_map(static fn (array $key): string => (string) $key['kid'], $keys);
check(
    $rotationKids(_stattic_runtime_signing_jwks($rotationRoot, 'runtime', false)) === ['runtime'],
    'key rotation: before its first fetch a box trusts its configured keys'
);
check(
    _stattic_runtime_signing_jwks($rotationRoot, 'spacefast-runtime-next', false) === [],
    'key rotation: a serving lane never fetches for an unknown kid'
);
$rotationWrite = static function (array $keys, int $attemptedAt = 0) use ($rotationRoot): void {
    _stattic_runtime_write_json_atomic(_stattic_runtime_platform_jwks_path($rotationRoot), [
        'fetched_at' => time(), 'attempted_at' => $attemptedAt, 'jwks' => ['keys' => $keys],
    ]);
};
// Stage 1 of a rotation: the API publishes current + next.
$rotationWrite([$rotationLocalJwk, $rotationNextJwk]);
check(
    $rotationKids(_stattic_runtime_signing_jwks($rotationRoot, 'spacefast-runtime-next', false)) === ['spacefast-runtime-next'],
    'key rotation: a published next key verifies though no configured copy has it'
);
check(
    $rotationKids(_stattic_runtime_signing_jwks($rotationRoot, 'runtime', false)) === ['runtime'],
    'key rotation: the configured key verifies while the API still publishes it'
);
// Stage 3: the original key is retired from the published set.
$rotationWrite([$rotationNextJwk]);
check(
    _stattic_runtime_signing_jwks($rotationRoot, 'runtime', false) === [],
    'key rotation: a configured key the API no longer publishes stops verifying'
);
// The same rule on the visitor lane, for a route's stale `visitor_jwks`.
$rotationVisitorClaims = ['sub' => 'user:carol', 'spaceId' => 'spc_unit', 'generation' => 0, 'iss' => 'spacefast-api', 'aud' => 'spc_unit', 'host' => 'unit.test', 'exp' => time() + 600];
$rotationVisitorToken = static function (string $kid, string $secret) use ($rotationVisitorClaims): string {
    $header = _stattic_base64url_encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $kid], JSON_UNESCAPED_SLASHES));
    $body = _stattic_base64url_encode(json_encode($rotationVisitorClaims, JSON_UNESCAPED_SLASHES));
    return $header . '.' . $body . '.' . _stattic_base64url_encode(sodium_crypto_sign_detached($header . '.' . $body, $secret));
};
$rotationVisitorOptions = [
    'issuers' => [['kid' => 'runtime', 'alg' => 'EdDSA', 'publicKey' => $rotationLocalJwk['x']]],
    'issuer' => 'spacefast-api', 'host' => 'unit.test', 'spaceId' => 'spc_unit', 'generation' => 0,
    'privateRoot' => $rotationRoot,
];
check(
    _stattic_visitor_verify($rotationVisitorToken('spacefast-runtime-next', sodium_crypto_sign_secretkey($rotationNext)), $rotationVisitorOptions) !== null,
    'key rotation: a visitor token under the new key verifies before the route is rewritten'
);
check(
    _stattic_visitor_verify($rotationVisitorToken('runtime', $artifactSecretKey), $rotationVisitorOptions) === null,
    'key rotation: a visitor token under a retired key fails even while the route still lists it'
);
// A failed read keeps the last good set and waits a minute before trying again.
putenv('SPACEFAST_API_BASE_URL=https://127.0.0.1:1');
$rotationWrite([$rotationNextJwk], time());
check(
    $rotationKids(_stattic_runtime_platform_jwks($rotationRoot, 'unknown_kid') ?? []) === ['spacefast-runtime-next']
        && (int) (_stattic_runtime_read_json(_stattic_runtime_platform_jwks_path($rotationRoot))['attempted_at'] ?? 0) <= time(),
    'key rotation: an unknown kid inside the retry floor reads the kept set without fetching'
);
$rotationWrite([$rotationNextJwk], time() - 120);
$rotationReason = null;
$rotationKept = _stattic_runtime_platform_jwks($rotationRoot, 'unknown_kid', $rotationReason);
check(
    $rotationKids($rotationKept ?? []) === ['spacefast-runtime-next'] && $rotationReason === 'jwks_fetch_failed'
        && (int) (_stattic_runtime_read_json(_stattic_runtime_platform_jwks_path($rotationRoot))['attempted_at'] ?? 0) >= time() - 5,
    'key rotation: a failed fetch keeps the last good set and records the attempt'
);
// Inside the floor, every request answers what the last read found. A read
// that succeeded (and dropped a key) leaves no failure to report, whatever
// refresh the request asks for.
$rotationWrite([$rotationNextJwk], time());
foreach (['unknown_kid', 'stale'] as $rotationRefresh) {
    $rotationReason = null;
    _stattic_runtime_platform_jwks($rotationRoot, $rotationRefresh, $rotationReason);
    check(
        $rotationReason === null,
        "key rotation: a successful read inside the floor reports no failure ({$rotationRefresh})"
    );
}
// A read that failed inside the floor reports that failure, with its own
// reason, to an unknown-kid request and to a stale refresh alike.
_stattic_runtime_write_json_atomic(_stattic_runtime_platform_jwks_path($rotationRoot), [
    'fetched_at' => time() - 7200, 'attempted_at' => time(), 'jwks' => ['keys' => [$rotationNextJwk]],
    'failed_reason' => 'api_base_url_missing',
]);
foreach (['unknown_kid', 'stale'] as $rotationRefresh) {
    $rotationReason = null;
    $rotationKept = _stattic_runtime_platform_jwks($rotationRoot, $rotationRefresh, $rotationReason);
    check(
        $rotationReason === 'api_base_url_missing'
            && $rotationKids($rotationKept ?? []) === ['spacefast-runtime-next'],
        "key rotation: a failed read inside the floor reports its reason and keeps the set ({$rotationRefresh})"
    );
}
// An attempt with no outcome after the last good read (a worker stopped
// mid-read, or an older engine recorded only the attempt) proves nothing:
// an unknown kid stays retryable instead of reading as a missing key.
_stattic_runtime_write_json_atomic(_stattic_runtime_platform_jwks_path($rotationRoot), [
    'fetched_at' => time() - 120, 'attempted_at' => time(), 'jwks' => ['keys' => [$rotationNextJwk]],
]);
$rotationReason = null;
_stattic_runtime_signing_jwks($rotationRoot, 'spacefast-runtime-unseen', true, $rotationReason);
check(
    $rotationReason === 'jwks_fetch_failed',
    'key rotation: an attempt with no recorded outcome answers retryable, not a missing key'
);
// A fresh published set that holds the token's key verifies at once, even
// while another worker holds the read reservation.
_stattic_runtime_write_json_atomic(_stattic_runtime_platform_jwks_path($rotationRoot), [
    'fetched_at' => time(), 'attempted_at' => time(), 'jwks' => ['keys' => [$rotationNextJwk]],
]);
// Another process holds the reservation (an flock in this process would be
// reentrant and prove nothing), with a key only the published set has.
$rotationLockFile = _stattic_runtime_platform_jwks_path($rotationRoot) . '.lock';
$rotationHolder = proc_open(
    [PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "held\n"; fgets(STDIN);', $rotationLockFile],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
    $rotationPipes
);
$rotationHeld = is_resource($rotationHolder) && trim((string) fgets($rotationPipes[1])) === 'held';
foreach (['spacefast-runtime-next'] as $rotationFreshKid) {
    $rotationStarted = microtime(true);
    $rotationFresh = _stattic_runtime_signing_jwks($rotationRoot, $rotationFreshKid, true);
    $rotationElapsed = microtime(true) - $rotationStarted;
}
if (is_resource($rotationHolder)) {
    fwrite($rotationPipes[0], "\n");
    fclose($rotationPipes[0]);
    fclose($rotationPipes[1]);
    proc_close($rotationHolder);
}
check(
    $rotationHeld
        && $rotationKids($rotationFresh) === ['spacefast-runtime-next']
        && $rotationElapsed < 1.0,
    'key rotation: a key the fresh published set holds never waits on another process\'s read'
);
// A key the configured set has but the published set has dropped, after a
// read with no recorded outcome: retryable, not missing.
_stattic_runtime_write_json_atomic(_stattic_runtime_platform_jwks_path($rotationRoot), [
    'fetched_at' => time() - 120, 'attempted_at' => time(), 'jwks' => ['keys' => [$rotationNextJwk]],
]);
$rotationReason = null;
_stattic_runtime_signing_jwks($rotationRoot, 'runtime', true, $rotationReason);
check(
    $rotationReason === 'jwks_fetch_failed',
    'key rotation: a dropped local key after a read with no outcome answers retryable'
);
// A recorded failure of the latest read answers that failure when no key
// matches, whatever it was, never "key missing".
_stattic_runtime_write_json_atomic(_stattic_runtime_platform_jwks_path($rotationRoot), [
    'fetched_at' => time(), 'attempted_at' => time(), 'jwks' => ['keys' => [$rotationNextJwk]],
    'failed_reason' => 'api_base_url_missing',
]);
$rotationReason = null;
_stattic_runtime_signing_jwks($rotationRoot, 'runtime', true, $rotationReason);
check(
    $rotationReason === 'api_base_url_missing',
    'key rotation: a recorded read failure is the answer when no key matches'
);
putenv('SPACEFAST_API_BASE_URL');
_stattic_job_runner_unit_rm_recursive(dirname($rotationRoot, 2));

// A box with no local anchors at all, whose fresh published set holds the
// token's kid, verifies without the bootstrap read, even while another
// process holds the read reservation.
$bareRoot = _stattic_job_runner_unit_temp_private_root() . '/runtime-root/storage';
@mkdir($bareRoot . '/runtime', 0700, true);
$bareConfigured = getenv('SPACEFAST_RUNTIME_JWKS_B64');
putenv('SPACEFAST_RUNTIME_JWKS_B64');
_stattic_runtime_write_json_atomic(_stattic_runtime_platform_jwks_path($bareRoot), [
    'fetched_at' => time(), 'attempted_at' => time() - 3600, 'jwks' => ['keys' => [$rotationNextJwk]],
]);
$bareHolder = proc_open(
    [PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "held\n"; fgets(STDIN);', _stattic_runtime_platform_jwks_path($bareRoot) . '.lock'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
    $barePipes
);
$bareHeld = is_resource($bareHolder) && trim((string) fgets($barePipes[1])) === 'held';
$bareStarted = microtime(true);
$bareKeys = _stattic_runtime_signing_jwks($bareRoot, 'spacefast-runtime-next', true);
$bareElapsed = microtime(true) - $bareStarted;
if (is_resource($bareHolder)) {
    fwrite($barePipes[0], "\n");
    fclose($barePipes[0]);
    fclose($barePipes[1]);
    proc_close($bareHolder);
}
if ($bareConfigured !== false) putenv('SPACEFAST_RUNTIME_JWKS_B64=' . $bareConfigured);
check(
    $bareHeld && $rotationKids($bareKeys) === ['spacefast-runtime-next'] && $bareElapsed < 1.0,
    'key rotation: a box with no local anchors verifies a fresh published key without waiting'
);
_stattic_job_runner_unit_rm_recursive(dirname($bareRoot, 2));

// Before its first published read completes, a box trusts its configured keys:
// a token signed by one verifies at once, even while another process holds the
// read reservation for that first read.
$firstRoot = _stattic_job_runner_unit_temp_private_root() . '/runtime-root/storage';
@mkdir($firstRoot . '/runtime', 0700, true);
_stattic_runtime_write_json_atomic(_stattic_runtime_platform_jwks_path($firstRoot), ['attempted_at' => time()]);
$firstHolder = proc_open(
    [PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "held\n"; fgets(STDIN);', _stattic_runtime_platform_jwks_path($firstRoot) . '.lock'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
    $firstPipes
);
$firstHeld = is_resource($firstHolder) && trim((string) fgets($firstPipes[1])) === 'held';
$firstStarted = microtime(true);
$firstKeys = _stattic_runtime_signing_jwks($firstRoot, 'runtime', true);
$firstElapsed = microtime(true) - $firstStarted;
if (is_resource($firstHolder)) {
    fwrite($firstPipes[0], "\n");
    fclose($firstPipes[0]);
    fclose($firstPipes[1]);
    proc_close($firstHolder);
}
check(
    $firstHeld && $rotationKids($firstKeys) === ['runtime'] && $firstElapsed < 1.0,
    'key rotation: a configured key verifies without waiting on the first published read'
);
_stattic_job_runner_unit_rm_recursive(dirname($firstRoot, 2));

// A published set on disk this box can't read is neither "no set" nor a set
// to fetch over: no key verifies (not even a local anchor the set may have
// retired), the answer is retryable, and the file is left as it is.
$unreadableRoot = _stattic_job_runner_unit_temp_private_root() . '/runtime-root/storage';
@mkdir($unreadableRoot . '/runtime', 0700, true);
$unreadablePath = _stattic_runtime_platform_jwks_path($unreadableRoot);
file_put_contents($unreadablePath, '{not json');
$unreadableReason = null;
$unreadableKeys = _stattic_runtime_signing_jwks($unreadableRoot, 'runtime', true, $unreadableReason);
check(
    $unreadableKeys === []
        && $unreadableReason === 'jwks_fetch_failed'
        && file_get_contents($unreadablePath) === '{not json',
    'key rotation: an unreadable published set verifies nothing, answers retryable, and is never overwritten'
);
$unreadableReason = null;
check(
    _stattic_runtime_reserved_jwks_fetch($unreadableRoot, $unreadableReason) === null
        && $unreadableReason === 'jwks_fetch_failed'
        && file_get_contents($unreadablePath) === '{not json',
    'key rotation: the reserved read refuses to replace a set it cannot read'
);
// The serving and visitor lanes never fetch: an unreadable set reads as no
// fetched set, as it always did, so a preview cookie under a configured key
// is not cleared by a disk read that failed this instant.
check(
    _stattic_runtime_platform_jwks($unreadableRoot) === null,
    'key rotation: a read-only lane sees an unreadable set as no fetched set'
);
// The same through the shared verifier: a serving lane (the blob gate, which
// never fetches) still verifies a token under the configured key when the
// published set can't be read, while the management lane, which may fetch,
// answers retryable instead of trusting the local key.
$unreadableToken = static function (array $claims) use ($artifactSecretKey): string {
    $header = _stattic_base64url_encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => 'runtime'], JSON_UNESCAPED_SLASHES));
    $body = _stattic_base64url_encode(json_encode($claims + ['exp' => time() + 300, 'nbf' => time() - 5], JSON_UNESCAPED_SLASHES));
    return $header . '.' . $body . '.' . _stattic_base64url_encode(sodium_crypto_sign_detached($header . '.' . $body, $artifactSecretKey));
};
$blobClaims = _stattic_runtime_token_claims($unreadableRoot, $unreadableToken([
    'aud' => 'spacefast-blob-gate', 'space_id' => 'spc_unit', 'version_id' => 'ver_unit', 'sha256' => str_repeat('a', 64),
]), 'spacefast-blob-gate', ['instance_pinned' => false, 'allow_jwks_fetch' => false]);
$managementRejection = null;
$managementClaims = _stattic_runtime_token_claims($unreadableRoot, $unreadableToken([
    'aud' => 'stattic-runtime-management', 'runtime_instance_id' => 'rti_test', 'jti' => 'jti-unreadable',
]), 'stattic-runtime-management', ['allow_jwks_fetch' => true], $managementRejection);
check(
    is_array($blobClaims)
        && $managementClaims === null
        && ($managementRejection['reason'] ?? null) === 'jwks_fetch_failed',
    'key rotation: with the published set unreadable, a serving token still verifies and a management token answers retryable'
);
// A record that says a read completed but holds no usable set is not a set:
// a management lane answers retryable rather than trust a local key the
// published set may have retired.
_stattic_runtime_write_json_atomic($unreadablePath, ['fetched_at' => time(), 'attempted_at' => time(), 'jwks' => ['keys' => []]]);
$damagedRejection = null;
check(
    _stattic_runtime_token_claims($unreadableRoot, $unreadableToken([
        'aud' => 'stattic-runtime-management', 'runtime_instance_id' => 'rti_test', 'jti' => 'jti-damaged',
    ]), 'stattic-runtime-management', ['allow_jwks_fetch' => true], $damagedRejection) === null
        && ($damagedRejection['reason'] ?? null) === 'jwks_fetch_failed',
    'key rotation: a completed-read record with no usable set never lets a local key verify'
);
// Nor does any other shape no engine writes: a JSON null, a list, an empty
// object, or an attempt-only record that carries keys.
$shortKey = json_encode(['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'runtime', 'x' => _stattic_base64url_encode('short')]);
foreach ([
    'null', '[]', '{}', '{"attempted_at":1,"jwks":{"keys":[]}}', '{"fetched_at":"now","jwks":{"keys":[]}}',
    // An attempt-only record with a field no engine writes beside it.
    '{"attempted_at":1,"jwk":{"keys":[]}}',
    // A completed read whose only key's public part isn't an Ed25519 key.
    '{"fetched_at":' . time() . ',"attempted_at":' . time() . ',"jwks":{"keys":[' . $shortKey . ']}}',
    // A failure reason no read records: it would answer a 401 no read made.
    '{"attempted_at":' . time() . ',"failed_reason":"key_missing"}',
] as $damagedShape) {
    file_put_contents($unreadablePath, $damagedShape);
    $damagedRejection = null;
    check(
        _stattic_runtime_token_claims($unreadableRoot, $unreadableToken([
            'aud' => 'stattic-runtime-management', 'runtime_instance_id' => 'rti_test', 'jti' => 'jti-' . md5($damagedShape),
        ]), 'stattic-runtime-management', ['allow_jwks_fetch' => true], $damagedRejection) === null
            && ($damagedRejection['reason'] ?? null) === 'jwks_fetch_failed',
        "key rotation: a damaged record ({$damagedShape}) never lets a local key verify"
    );
}
// An attempt-only record, from before the box's first read completed, is
// valid: the local anchors decide, as before the first fetch.
_stattic_runtime_write_json_atomic($unreadablePath, ['attempted_at' => time() - 3600, 'failed_reason' => 'jwks_fetch_failed']);
check(
    is_array(_stattic_runtime_token_claims($unreadableRoot, $unreadableToken([
        'aud' => 'stattic-runtime-management', 'runtime_instance_id' => 'rti_test', 'jti' => 'jti-attempt-only',
    ]), 'stattic-runtime-management', ['read_only' => true])),
    'key rotation: an attempt-only record leaves the configured key to verify'
);
// A fresh published set that drops the configured key after a refresh that
// failed: the answer is that failure, from the same read, retryable.
_stattic_runtime_write_json_atomic($unreadablePath, [
    'fetched_at' => time(), 'attempted_at' => time(), 'jwks' => ['keys' => [$rotationNextJwk]],
    'failed_reason' => 'api_base_url_missing',
]);
$droppedRejection = null;
check(
    _stattic_runtime_token_claims($unreadableRoot, $unreadableToken([
        'aud' => 'stattic-runtime-management', 'runtime_instance_id' => 'rti_test', 'jti' => 'jti-dropped',
    ]), 'stattic-runtime-management', ['read_only' => true], $droppedRejection) === null
        && ($droppedRejection['reason'] ?? null) === 'api_base_url_missing',
    'key rotation: a dropped key after a failed refresh answers that failure on a read-only lane too'
);

// A published set its latest read fetched successfully decides alone: on a
// box with no local anchors, a key it lacks is missing (401), never the
// retryable failure of an earlier bootstrap attempt.
$decidesConfigured = getenv('SPACEFAST_RUNTIME_JWKS_B64');
putenv('SPACEFAST_RUNTIME_JWKS_B64');
@unlink($unreadableRoot . '/runtime/jwks.json');
_stattic_runtime_write_json_atomic($unreadablePath, [
    'fetched_at' => time(), 'attempted_at' => time(), 'jwks' => ['keys' => [$rotationNextJwk]],
]);
$decidesReason = null;
check(
    _stattic_runtime_signing_jwks($unreadableRoot, 'spacefast-runtime-gone', true, $decidesReason) === []
        && $decidesReason === 'key_missing',
    'key rotation: a successfully fetched set that lacks the key answers key_missing on a bare box'
);
// The verdict when no key verifies. On a bare box the bootstrap read can see an
// earlier failed attempt (its reason jwks_fetch_failed) and the published-set
// read then succeed with a set that lacks the key: that set decides.
check(
    _stattic_runtime_signing_key_verdict([$rotationNextJwk], null, [], 'jwks_fetch_failed') === 'key_missing',
    'key rotation: a successfully fetched set lacking the key decides key_missing over a stale bootstrap failure'
);
check(
    _stattic_runtime_signing_key_verdict([$rotationNextJwk], 'api_base_url_missing', [], null) === 'api_base_url_missing'
        && _stattic_runtime_signing_key_verdict([], 'jwks_fetch_failed', [], null) === 'jwks_fetch_failed',
    'key rotation: a published-set read that did not succeed answers its failure, retryable'
);
check(
    _stattic_runtime_signing_key_verdict(null, null, [], 'jwks_fetch_failed') === 'jwks_fetch_failed'
        && _stattic_runtime_signing_key_verdict(null, null, [], null) === 'key_missing'
        && _stattic_runtime_signing_key_verdict(null, null, [$rotationLocalJwk], 'jwks_fetch_failed') === 'key_missing',
    'key rotation: with no fetched set, a bare box answers its bootstrap read, a box with the kid locally key_missing'
);
if ($decidesConfigured !== false) putenv('SPACEFAST_RUNTIME_JWKS_B64=' . $decidesConfigured);
// A reserved read that fails answers the keys and the reason of the record it
// left under the reservation, together: the last good set and that failure.
_stattic_runtime_write_json_atomic($unreadablePath, [
    'fetched_at' => time() - 7200, 'attempted_at' => time() - 120, 'jwks' => ['keys' => [$rotationNextJwk]],
]);
putenv('SPACEFAST_API_BASE_URL=https://127.0.0.1:1');
$heldReason = null;
$held = null;
$heldFetched = _stattic_runtime_reserved_jwks_fetch($unreadableRoot, $heldReason, $held);
putenv('SPACEFAST_API_BASE_URL');
check(
    $heldFetched === null
        && $heldReason === 'jwks_fetch_failed'
        && is_array($held)
        && ($held['failed_reason'] ?? null) === 'jwks_fetch_failed'
        && $rotationKids($held['jwks']['keys'] ?? []) === ['spacefast-runtime-next'],
    'key rotation: a failed reserved read hands back the record it left, keys and reason together'
);
file_put_contents($unreadablePath, '{not json');
// A waiter whose reread fails after another worker's read answers no keys,
// never the copy it held before the wait (which the new read may have retired).
// The other worker holds the read reservation in a separate process, waits for
// this waiter's test-mode marker, then leaves the set unreadable and releases.
_stattic_runtime_write_json_atomic($unreadablePath, [
    'fetched_at' => time() - 7200, 'attempted_at' => time(), 'jwks' => ['keys' => [$rotationNextJwk]],
]);
@unlink($unreadablePath . '.waiting');
$unreadableHolder = proc_open(
    [PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "held\n"; $deadline = microtime(true) + 10; while (!file_exists($argv[3]) && microtime(true) < $deadline) { usleep(10000); } file_put_contents($argv[2], "{not json"); flock($h, LOCK_UN);', $unreadablePath . '.lock', $unreadablePath, $unreadablePath . '.waiting'],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
    $unreadablePipes
);
$unreadableHeld = is_resource($unreadableHolder) && trim((string) fgets($unreadablePipes[1])) === 'held';
$unreadableTestMode = getenv('SPACEFAST_RUNTIME_TEST_MODE');
putenv('SPACEFAST_RUNTIME_TEST_MODE=1');
$unreadableWaiter = null;
$unreadableWaitKeys = _stattic_runtime_platform_jwks($unreadableRoot, 'unknown_kid', $unreadableWaiter);
putenv($unreadableTestMode === false ? 'SPACEFAST_RUNTIME_TEST_MODE' : 'SPACEFAST_RUNTIME_TEST_MODE=' . $unreadableTestMode);
fclose($unreadablePipes[0]);
fclose($unreadablePipes[1]);
proc_close($unreadableHolder);
check(
    $unreadableHeld
        && file_exists($unreadablePath . '.waiting')
        && $unreadableWaitKeys === []
        && $unreadableWaiter === 'jwks_fetch_failed',
    'key rotation: a reread that fails after another read answers no keys, retryable'
);
_stattic_job_runner_unit_rm_recursive(dirname($unreadableRoot, 2));

// A replay marker that exists but can't be read is never "unspent".
$replayRoot = _stattic_job_runner_unit_temp_private_root() . '/runtime-root/storage';
@mkdir($replayRoot . '/runtime', 0700, true);
check(
    _stattic_jwt_jti_spent($replayRoot, 'unit-ns', 'jti-a', time()) === 'unspent'
        && _stattic_jwt_consume_jti($replayRoot, 'unit-ns', 'jti-a', time() + 60, time()) === 'ok'
        && _stattic_jwt_jti_spent($replayRoot, 'unit-ns', 'jti-a', time()) === 'spent',
    'replay guard: a token id reads unspent, then spent once claimed'
);
$replayMarker = _stattic_record_store_path(_stattic_jwt_replay_store($replayRoot), hash('sha256', 'unit-ns:jti-a'));
file_put_contents($replayMarker, '{not json');
check(
    _stattic_jwt_jti_spent($replayRoot, 'unit-ns', 'jti-a', time()) === 'unavailable',
    'replay guard: an unreadable marker reads unavailable, never unspent'
);
file_put_contents($replayMarker, '{}');
check(
    _stattic_jwt_jti_spent($replayRoot, 'unit-ns', 'jti-a', time()) === 'unavailable',
    'replay guard: a marker with no expiry reads unavailable, never unspent'
);
_stattic_job_runner_unit_rm_recursive(dirname($replayRoot, 2));

$mintBundleToken = static function (array $claims) use ($artifactSecretKey): string {
    $header = _stattic_base64url_encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => 'runtime'], JSON_UNESCAPED_SLASHES));
    $body = _stattic_base64url_encode(json_encode($claims, JSON_UNESCAPED_SLASHES));
    $signingInput = $header . '.' . $body;
    return $signingInput . '.' . _stattic_base64url_encode(sodium_crypto_sign_detached($signingInput, $artifactSecretKey));
};

// Verified against a real version directory, like the relay: a token naming a
// version this origin never had is a replay.
$bundleRoot = realpath(sys_get_temp_dir()) . '/sf-fx-bundle-' . bin2hex(random_bytes(6)) . '/.stattic/storage';
mkdir($bundleRoot . '/spaces/spc_1/versions/ver_1', 0o777, true);

$validClaims = [
    'aud' => 'spacefast-functions-bundle',
    'runtime_instance_id' => 'rti_test',
    'space_id' => 'spc_1',
    'version_id' => 'ver_1',
    'sha256' => 'sha256:' . $digest,
    'exp' => time() + 3600,
    'nbf' => time() - 5,
];

check(
    _stattic_artifact_bundle_token_valid($bundleRoot, $mintBundleToken($validClaims), 'spc_1', $digest, SPACEFAST_FUNCTIONS_TOKEN_AUDIENCES['bundle']),
    'bundle token: a correctly scoped, correctly signed token verifies'
);

// Every scope claim is load-bearing: a token surviving a change of space or
// digest would let one tenant replay a URL against another's source. The
// version need not be the one the host serves, but it must be one this Space
// holds.
foreach ([
    'space' => ['space_id' => 'spc_other'],
    'version' => ['version_id' => 'ver_missing'],
    'digest' => ['sha256' => 'sha256:' . str_repeat('b', 64)],
    'runtime' => ['runtime_instance_id' => 'rti_other'],
    'audience' => ['aud' => 'stattic-runtime-file-fetch'],
    // The sibling artifact kind is a foreign audience: a seed token must not
    // open the bundle it was minted beside.
    'artifact kind' => ['aud' => SPACEFAST_FUNCTIONS_TOKEN_AUDIENCES['seed']],
] as $label => $override) {
    check(
        !_stattic_artifact_bundle_token_valid($bundleRoot, $mintBundleToken(array_merge($validClaims, $override)), 'spc_1', $digest, SPACEFAST_FUNCTIONS_TOKEN_AUDIENCES['bundle']),
        'bundle token: refuses a token whose ' . $label . ' does not match'
    );
}

check(
    !_stattic_artifact_bundle_token_valid($bundleRoot, $mintBundleToken(array_merge($validClaims, ['exp' => time() - 1])), 'spc_1', $digest, SPACEFAST_FUNCTIONS_TOKEN_AUDIENCES['bundle']),
    'bundle token: refuses an expired token'
);
$noExp = $validClaims;
unset($noExp['exp']);
check(
    !_stattic_artifact_bundle_token_valid($bundleRoot, $mintBundleToken($noExp), 'spc_1', $digest, SPACEFAST_FUNCTIONS_TOKEN_AUDIENCES['bundle']),
    'bundle token: refuses a token with no expiry, so one cannot be unbounded by omission'
);

// A forged signature over correct claims must fail; without it every check
// above is advisory.
$forgedKeypair = sodium_crypto_sign_keypair();
$forgedHeader = _stattic_base64url_encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => 'runtime'], JSON_UNESCAPED_SLASHES));
$forgedBody = _stattic_base64url_encode(json_encode($validClaims, JSON_UNESCAPED_SLASHES));
$forgedInput = $forgedHeader . '.' . $forgedBody;
$forgedToken = $forgedInput . '.' . _stattic_base64url_encode(
    sodium_crypto_sign_detached($forgedInput, sodium_crypto_sign_secretkey($forgedKeypair))
);
check(
    !_stattic_artifact_bundle_token_valid($bundleRoot, $forgedToken, 'spc_1', $digest, SPACEFAST_FUNCTIONS_TOKEN_AUDIENCES['bundle']),
    'bundle token: refuses a token signed by a key that is not the runtime key'
);
_stattic_job_runner_unit_rm_recursive(dirname($bundleRoot, 2));

// --- Relay: the credential carries the grant ----------------------------------------

require_once __DIR__ . '/../engine/runtime/functions-relay.php';

// The relay verifies against a real version directory: a token naming a version
// this origin never had is a replay.
$relayRoot = realpath(sys_get_temp_dir()) . '/sf-fx-relay-' . bin2hex(random_bytes(6)) . '/.stattic/storage';
mkdir($relayRoot . '/spaces/spc_1/versions/ver_1', 0o777, true);

$relayClaims = [
    'aud' => 'spacefast-functions-relay',
    'ownership_revision' => null,
    'runtime_instance_id' => 'rti_test',
    'space_id' => 'spc_1',
    'version_id' => 'ver_1',
    'capabilities' => ['db.read', 'db.write'],
    'exp' => time() + 3600,
    'nbf' => time() - 5,
];

$verified = _stattic_functions_relay_claims($relayRoot, 'spc_1', $mintBundleToken($relayClaims), ['ownership_revision' => null]);
check($verified !== null, 'relay token: a correctly scoped, correctly signed token verifies');
check(_stattic_functions_relay_grant($verified ?? [], SPACEFAST_FUNCTIONS_RELAY_BROKERS['database']['capabilities']) === ['db.read', 'db.write'], 'relay token: the grant comes from the credential, not from a lookup');

// Each scope claim is load-bearing: a credential surviving these changes would
// be ambient authority, not a scoped grant.
foreach ([
    ['aud' => 'spacefast-functions-bundle'],
    ['space_id' => 'spc_other'],
    ['runtime_instance_id' => 'rti_other'],
    ['ownership_revision' => 'displaced-owner'],
    ['ownership_revision' => 123],
    ['version_id' => 'ver_missing'],
    ['exp' => time() - 1],
] as $index => $tamper) {
    check(
        _stattic_functions_relay_claims($relayRoot, 'spc_1', $mintBundleToken(array_merge($relayClaims, $tamper)), ['ownership_revision' => null]) === null,
        'relay token: refuses tampered claim set ' . $index
    );
}

// Requiring `exp` is what stops an unbounded token being minted by omission.
$relayNoExp = $relayClaims;
unset($relayNoExp['exp']);
check(_stattic_functions_relay_claims($relayRoot, 'spc_1', $mintBundleToken($relayNoExp), ['ownership_revision' => null]) === null, 'relay token: refuses a token with no expiry');

// A forged or expired request must be rejected before version storage is
// touched. The stream wrapper makes that filesystem effect observable.
final class SpacefastRelayStatProbe
{
    public static int $calls = 0;

    public function url_stat(string $path, int $flags): array|false
    {
        self::$calls++;
        return false;
    }
}
check(stream_wrapper_register('sfrelaystat', SpacefastRelayStatProbe::class), 'relay token: installs the storage stat probe');
$expiredRelayClaims = array_merge($relayClaims, ['exp' => time() - 1]);
SpacefastRelayStatProbe::$calls = 0;
check(
    _stattic_functions_relay_claims('sfrelaystat://private', 'spc_1', $mintBundleToken($expiredRelayClaims), ['ownership_revision' => null]) === null,
    'relay token: refuses an expired token when storage is unavailable'
);
check(SpacefastRelayStatProbe::$calls === 0, 'relay token: refuses an expired token before probing version storage');
stream_wrapper_unregister('sfrelaystat');

// Signed by a key that is not the runtime's; without this every other assertion
// here is advisory.
$relayForged = _stattic_base64url_encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => 'runtime'], JSON_UNESCAPED_SLASHES))
    . '.' . _stattic_base64url_encode(json_encode($relayClaims, JSON_UNESCAPED_SLASHES));
$relayForged .= '.' . _stattic_base64url_encode(sodium_crypto_sign_detached($relayForged, sodium_crypto_sign_secretkey($forgedKeypair)));
check(_stattic_functions_relay_claims($relayRoot, 'spc_1', $relayForged, ['ownership_revision' => null]) === null, 'relay token: refuses a token signed by a foreign key');

// A grant is only what the credential says.
foreach ([
    [null, []],
    ['db.read', []],
    // `next.cache` lives with the worker: claiming it grants no relay authority.
    [['db.read', 'next.cache', 'fetch', 'log', ''], ['db.read']],
    [['db.write'], ['db.write']],
] as [$claimed, $expected]) {
    check(
        _stattic_functions_relay_grant(['capabilities' => $claimed], SPACEFAST_FUNCTIONS_RELAY_BROKERS['database']['capabilities']) === $expected,
        'relay grant: ' . json_encode($claimed) . ' authorizes ' . json_encode($expected)
    );
}
check(_stattic_functions_relay_grant([], SPACEFAST_FUNCTIONS_RELAY_BROKERS['database']['capabilities']) === [], 'relay grant: a credential that says nothing authorizes nothing');

@rmdir($relayRoot . '/spaces/spc_1/versions/ver_1');
@rmdir($relayRoot . '/spaces/spc_1/versions');
@rmdir($relayRoot . '/spaces/spc_1');
@rmdir($relayRoot . '/spaces');

putenv('SPACEFAST_RUNTIME_INSTANCE_ID');
putenv('SPACEFAST_RUNTIME_JWKS_B64');

$signed = $mintBundleToken($validClaims);
$parsed = _stattic_artifact_parse_bundle_path('/__spacefast/functions/b/' . $digest . '/' . $signed . '/bundle.json');
check(
    is_array($parsed) && $parsed['digest'] === $digest && $parsed['token'] === $signed
        && $parsed['aud'] === SPACEFAST_FUNCTIONS_TOKEN_AUDIENCES['bundle'],
    'bundle path: a well-formed signed URL parses into digest, token and the bundle audience'
);

// One signed route serves both artifact kinds, and the terminal filename selects
// the token audience. Without a distinct audience per kind, the bundle URL (which
// ships in a dispatch header) would also read the version's cache seed.
$parsedSeed = _stattic_artifact_parse_bundle_path('/__spacefast/functions/b/' . $digest . '/' . $signed . '/seed.json');
check(
    is_array($parsedSeed) && $parsedSeed['digest'] === $digest && $parsedSeed['token'] === $signed
        && $parsedSeed['aud'] === SPACEFAST_FUNCTIONS_TOKEN_AUDIENCES['seed'],
    'bundle path: a seed URL parses under the seed audience'
);
check(
    SPACEFAST_FUNCTIONS_TOKEN_AUDIENCES['bundle'] !== SPACEFAST_FUNCTIONS_TOKEN_AUDIENCES['seed'],
    'bundle path: the two artifact kinds never share an audience'
);

// The digest is concatenated into a filesystem path, so anything but lowercase
// hex of the right length is refused first.
foreach ([
    '/__spacefast/functions/b/../../etc/passwd/a.b.c/bundle.json',
    '/__spacefast/functions/b/' . $digest . '/../bundle.json',
    '/__spacefast/functions/b/NOTHEX' . str_repeat('a', 58) . '/a.b.c/bundle.json',
    '/__spacefast/functions/b/' . str_repeat('a', 63) . '/a.b.c/bundle.json',
    '/__spacefast/functions/b/' . $digest . '/bundle.json',
    '/__spacefast/functions/b/' . $digest . '/a.b.c/extra/bundle.json',
    '/__spacefast/functions/b/' . $digest . '/a.b.c/other.json',
    // The kind map is matched exactly: a filename differing only in case names
    // no kind and no audience.
    '/__spacefast/functions/b/' . $digest . '/a.b.c/Seed.json',
    '/__spacefast/functions/b/' . $digest . '/a.b.c/seed.json/extra',
    // Not a compact JWS: refused lexically before any crypto runs.
    '/__spacefast/functions/b/' . $digest . '/notajwt/bundle.json',
    '/__spacefast/functions/b/' . $digest . '/a.b/bundle.json',
    '/__spacefast/functions/other/' . $digest . '/a.b.c/bundle.json',
    '/index.html',
] as $badPath) {
    check(
        _stattic_artifact_parse_bundle_path($badPath) === null,
        'bundle path: refuses ' . $badPath
    );
}

// ---------------------------------------------------------------------------------------
// Functions dispatch configuration: written beside the version's files, never inside them.

require_once __DIR__ . '/../engine/admin/management.php';

// The writer confines every path to private storage, so the fixture lives under
// a real `.stattic/storage` root. realpath'd because macOS's temp dir is a
// symlink and the confinement check resolves ancestors.
$configBase = realpath(sys_get_temp_dir()) . '/sf-fx-config-' . bin2hex(random_bytes(6)) . '/.stattic/storage';
$configRoot = $configBase . '/spaces/spc_fx/versions/ver_fx';
mkdir($configRoot, 0o777, true);

_stattic_runtime_write_functions_config_artifact($configRoot, [
    'runtimeKind' => 'functions',
    'artifact' => ['appName' => 'shop', 'mainModule' => 'index.js'],
    'host' => ['hostname' => 'fx.example', 'bundleUrl' => 'https://shop.example/b/x/t/bundle.json'],
    'grantedCapabilities' => ['db.read', 'db.write'],
    'relay' => ['url' => 'https://shop.example/__spacefast/functions/relay', 'token' => 'tok'],
    'usage' => ['url' => 'https://api.spacefast.app/v1/runtime/functions/usage', 'token' => 'usage-tok'],
    'purge' => ['token' => 'purge-tok'],
    'variables' => ['source' => 'spacefast-variables', 'names' => ['API_KEY']],
    'variableValues' => ['API_KEY' => 'k'],
    'inspect' => ['policy' => 'private'],
    // A key this engine does not know. It must not survive into the file the
    // origin reads.
    'somethingNewer' => ['grant' => 'everything'],
]);

$writtenPath = $configRoot . '/functions/config.json';
check(is_file($writtenPath), 'functions config: written for a Functions finalize');
// Beside the file tree, not in it: a publish reaches files/ and nothing else,
// so no upload can create or amend the document that carries the grant.
check(!is_file($configRoot . '/files/functions/config.json'), 'functions config: never inside published content');
check(!is_file($configRoot . '/files/__spacefast/functions/config.json'), 'functions config: not reachable under the content prefix');

$written = json_decode((string) file_get_contents($writtenPath), true);
check(is_array($written), 'functions config: valid JSON');
check(($written['runtimeKind'] ?? null) === 'functions', 'functions config: records its runtime kind');
check(($written['host']['hostname'] ?? null) === 'fx.example', 'functions config: keeps the dispatch host');
check(($written['grantedCapabilities'] ?? null) === ['db.read', 'db.write'], 'functions config: keeps the grant verbatim');
check(($written['relay']['token'] ?? null) === 'tok', 'functions config: keeps the relay credential');
// The unknown-key drop below is why this needs holding: a passthrough this
// writer does not name never reaches the origin.
check(($written['usage']['token'] ?? null) === 'usage-tok', 'functions config: keeps the usage credential');
check(($written['purge']['token'] ?? null) === 'purge-tok', 'functions config: keeps the purge credential');
check(($written['variableValues']['API_KEY'] ?? null) === 'k', 'functions config: keeps resolved variable values');
check(!array_key_exists('somethingNewer', $written), 'functions config: drops keys this engine does not know');

// A malformed or truncated grant fails closed.
foreach ([null, 'db.write', ['db.read', 5, ''], []] as $index => $badGrant) {
    $artifact = _stattic_runtime_functions_config_artifact(['grantedCapabilities' => $badGrant]);
    $expected = $index === 2 ? ['db.read'] : [];
    check($artifact['grantedCapabilities'] === $expected, 'functions config: grant ' . $index . ' fails closed');
    check($artifact['relay'] === null, 'functions config: absent relay reads as none, grant ' . $index);
}

// --- Functions routes: the compiled table is the only thing that dispatches ----------

// The buckets mirror the Zero route shape.
$compiledRoutes = _stattic_runtime_functions_routes_artifact([
    ['method' => null, 'path' => '/api', 'subtree' => true],
    ['method' => 'post', 'path' => '/submit'],
    ['method' => null, 'path' => '/api', 'subtree' => true],
    ['method' => null, 'path' => 'no-leading-slash'],
    ['method' => null, 'path' => '/blog/:slug'],
    'not-a-route',
]);
check(($compiledRoutes['artifact_kind'] ?? null) === 'functions_routes', 'functions routes: compiled artifact kind');
check(
    array_map(static fn($entry) => $entry['pattern'], $compiledRoutes['exact']) === ['/api', '/submit'],
    'functions routes: literal paths land in the exact bucket once each'
);
check(($compiledRoutes['exact'][1]['method'] ?? null) === 'POST', 'functions routes: methods are normalized uppercase');
check(
    array_map(static fn($entry) => $entry['pattern'], $compiledRoutes['by_first_segment']['api'] ?? [])
        === ['/api/:splat'],
    'functions routes: subtree expands into a :splat descendant'
);
check(isset($compiledRoutes['by_first_segment']['blog']), 'functions routes: dynamic patterns bucket by first literal segment');
check($compiledRoutes['fallback'] === [], 'functions routes: invalid patterns are dropped, not compiled');

_stattic_runtime_write_functions_config_artifact($configRoot, [
    'artifact' => ['routes' => [
        ['method' => null, 'path' => '/api', 'subtree' => true],
        ['method' => 'POST', 'path' => '/submit'],
        ['method' => 'GET', 'path' => '/hello'],
        ['method' => 'PUT', 'path' => '/hello'],
    ]],
]);
check(is_file($configRoot . '/functions/routes.php'), 'functions routes: written beside the config');
$fxRoutesVersionRoot = $configRoot;
check(
    _stattic_resolve_functions_route_action($fxRoutesVersionRoot, 'api/users/1', 'GET') === ['action' => 'dispatch_functions'],
    'functions routes: a subtree descendant dispatches'
);
check(
    _stattic_resolve_functions_route_action($fxRoutesVersionRoot, 'api', 'HEAD') === ['action' => 'dispatch_functions'],
    'functions routes: HEAD rides a method-free route'
);
check(
    _stattic_resolve_functions_route_action($fxRoutesVersionRoot, 'submit', 'POST') === ['action' => 'dispatch_functions'],
    'functions routes: a method-scoped route matches its method'
);
check(
    _stattic_resolve_functions_route_action($fxRoutesVersionRoot, 'submit', 'GET')
        === ['method_not_allowed' => true, 'allow' => ['POST']],
    'functions routes: a wrong method on a claimed path is a 405, not a miss'
);
check(
    _stattic_resolve_functions_route_action($fxRoutesVersionRoot, 'hello', 'DELETE')
        === ['method_not_allowed' => true, 'allow' => ['GET', 'HEAD', 'PUT']],
    'functions routes: the Allow set unions every method the path answers, GET carrying HEAD'
);
check(
    _stattic_resolve_functions_route_action($fxRoutesVersionRoot, 'nope', 'GET') === null,
    'functions routes: an unmatched path never dispatches'
);

array_map('unlink', glob($configRoot . '/functions/*') ?: []);
@rmdir($configRoot . '/functions');
@rmdir($configRoot);
@rmdir($configBase . '/spaces/spc_fx/versions');
@rmdir($configBase . '/spaces/spc_fx');
@rmdir($configBase . '/spaces');

// --- Functions dispatch: what the origin tells the host ------------------------------

$fxConfig = [
    'runtimeKind' => 'functions',
    'artifact' => [
        'mainModule' => 'index.js',
        'compatibilityDate' => '2026-07-01',
        'compatibilityFlags' => ['nodejs_compat', ''],
    ],
    'host' => ['hostname' => 'fx.example', 'bundleUrl' => 'https://shop.example/b/x/t/bundle.json'],
    'grantedCapabilities' => ['db.read', 'db.write'],
    'relay' => ['url' => 'https://shop.example/__spacefast/functions/relay', 'token' => 'relay-tok'],
    'usage' => ['url' => 'https://api.spacefast.app/v1/runtime/functions/usage', 'token' => 'usage-tok'],
    'purge' => ['token' => 'purge-tok'],
    'variableValues' => ['API_KEY' => 'k'],
];

// The dispatch credential is opaque here: a per-box JWT the control plane
// minted. Serving forwards it verbatim, so the fixture is a shape, not a secret.
$fxDispatchToken = 'eyJhbGciOiJFZERTQSJ9.eyJhdWQiOiJzcGFjZWZhc3QtZnVuY3Rpb25zLWRpc3BhdGNoIn0.c2ln';
$fxConfig['artifact']['d1'] = [['binding' => 'DB']];
$_SERVER['HTTP_CF_IPCOUNTRY'] = 'XX';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.99';
$_SERVER['SPACEFAST_VISITOR_IP'] = '198.51.100.7';
$_SERVER['GEOIP_COUNTRY_CODE'] = 'GB';
$_SERVER['GEOIP_CITY'] = 'London';
$fxHeaders = _stattic_functions_dispatch_headers($fxConfig, 'spc_1', 'ver_1', 'fxr_abc', $fxDispatchToken, 'https://shop.example', 'open');
check($fxHeaders['sf-fx-d1'] === 'DB', 'dispatch: imports the declared D1 binding');
// A route config from a control plane that grants no Functions scope (or names
// no key) sends no Space token, so the host's admission check stays what it was.
check(
    _stattic_functions_space_token(['space_id' => 'spc_1', 'authorization' => null]) === null
        && _stattic_functions_space_token(['space_id' => 'spc_1', 'authorization' => ['accessPage' => ['identity' => [
            'clientId' => 'spacefast-space:spc_1',
            'tokenUrl' => 'https://api.spacefast.test/v1/auth/oauth2/token',
            'resource' => 'https://api.spacefast.test/space-runtime',
            'kid' => 'kid_unit',
            'scope' => 'space-runtime:exchange space-runtime:callback space-runtime:connectors',
        ]]]]) === null,
    'dispatch: no Space token without the Functions scope'
);
check(!array_key_exists('sf-fx-assets', $fxHeaders), 'dispatch: a worker without an assets binding names none');
$fxAssetsConfig = $fxConfig;
$fxAssetsConfig['artifact']['assets'] = ['binding' => 'ASSETS', 'runWorkerFirst' => false, 'navigationFallback' => false];
check(
    _stattic_functions_dispatch_headers($fxAssetsConfig, 'spc_1', 'ver_1', 'r', 'd', 'https://shop.example', 'open')['sf-fx-assets'] === 'ASSETS',
    'dispatch: names the Wrangler assets binding'
);
check(json_decode(base64_decode($fxHeaders['sf-fx-visitor']), true) === ['ip' => '198.51.100.7', 'country' => 'GB', 'city' => 'London'], 'dispatch: visitor context uses only server-owned values');
unset($_SERVER['SPACEFAST_VISITOR_IP'], $_SERVER['GEOIP_COUNTRY_CODE'], $_SERVER['GEOIP_CITY']);
check(_stattic_functions_visitor_context() === [], 'dispatch: forged forwarding headers supply no visitor context');
unset($_SERVER['HTTP_CF_IPCOUNTRY'], $_SERVER['HTTP_CF_CONNECTING_IP']);
check($fxHeaders['sf-fx-bundle'] === 'https://shop.example/b/x/t/bundle.json', 'dispatch: carries the signed bundle URL');
check($fxHeaders['sf-fx-main'] === 'index.js', 'dispatch: carries the entry module');
check($fxHeaders['sf-fx-caps'] === 'db.read,db.write', 'dispatch: carries the grant the control plane decided');
check($fxHeaders['sf-fx-relay-token'] === 'relay-tok', 'dispatch: carries the relay credential');
// Egress scope is the origin's to decide and the host's to obey.
check($fxHeaders['sf-fx-egress'] === 'open', 'dispatch: carries the egress scope the origin derived');
check(
    _stattic_functions_dispatch_headers($fxConfig, 'spc_1', 'ver_1', 'r', 'd', 'https://shop.example', 'trusted')['sf-fx-egress'] === 'trusted',
    'dispatch: an unclaimed Space dispatches the trusted scope'
);
check($fxHeaders['sf-fx-dispatch-token'] === $fxDispatchToken, 'dispatch: forwards this box\'s own dispatch credential unaltered');
// A blank flag entry would be rejected by the runtime.
check($fxHeaders['sf-fx-compat-flags'] === 'nodejs_compat', 'dispatch: drops empty compatibility flags');
check(base64_decode($fxHeaders['sf-fx-env']) === '{"API_KEY":"k"}', 'dispatch: carries resolved variables as base64 JSON');
check($fxHeaders['sf-fx-log'] === 'https://shop.example/__spacefast/functions/logs', 'dispatch: log intake is on the space origin');
// The second destination: counts go to the control plane, logs stay here.
check($fxHeaders['sf-fx-usage'] === 'https://api.spacefast.app/v1/runtime/functions/usage', 'dispatch: usage intake is on the control plane');
check($fxHeaders['sf-fx-usage-token'] === 'usage-tok', 'dispatch: usage carries its own credential, not the relay one');
// The purge lane is addressed like log intake, on whichever hostname the visitor
// hit. Its credential is its own, minted beside the relay's.
check($fxHeaders['sf-fx-purge'] === 'https://shop.example/__spacefast/functions/purge', 'dispatch: purge intake is on the request host origin');
check($fxHeaders['sf-fx-purge-token'] === 'purge-tok', 'dispatch: purge carries its own credential, not the relay one');

// The cache seed is optional: a version without one starts cold rather than
// failing to dispatch. Absent means no header at all, since an empty
// `sf-fx-seed` would be a URL the host tries to fetch.
check(!isset($fxHeaders['sf-fx-seed']), 'dispatch: no seed URL when finalize minted none');
$fxSeed = $fxConfig;
$fxSeed['host']['seedUrl'] = 'https://shop.example/__spacefast/functions/b/y/t/seed.json';
$fxSeedHeaders = _stattic_functions_dispatch_headers($fxSeed, 'spc_1', 'ver_1', 'r', 'd', 'https://shop.example', 'open');
check(
    $fxSeedHeaders['sf-fx-seed'] === 'https://shop.example/__spacefast/functions/b/y/t/seed.json',
    'dispatch: carries the signed cache seed URL when the version has one'
);
$fxBlankSeed = $fxConfig;
$fxBlankSeed['host']['seedUrl'] = '';
$fxBlankSeedHeaders = _stattic_functions_dispatch_headers($fxBlankSeed, 'spc_1', 'ver_1', 'r', 'd', 'https://shop.example', 'open');
check(!isset($fxBlankSeedHeaders['sf-fx-seed']), 'dispatch: a blank seed URL is no seed, not an empty header');

$fxEmptyEnv = $fxConfig;
$fxEmptyEnv['variableValues'] = [];
$fxEmptyEnvHeaders = _stattic_functions_dispatch_headers($fxEmptyEnv, 'spc_1', 'ver_1', 'r', 'd', 'https://shop.example', 'open');
check(base64_decode($fxEmptyEnvHeaders['sf-fx-env']) === '{}', 'dispatch: an empty environment remains a JSON object');

// A grant without a relay to serve it is dropped here, not discovered inside
// tenant code.
$fxNoRelay = $fxConfig;
$fxNoRelay['relay'] = null;
$fxHeadersNoRelay = _stattic_functions_dispatch_headers($fxNoRelay, 'spc_1', 'ver_1', 'r', 'd', 'https://shop.example', 'open');
check($fxHeadersNoRelay['sf-fx-caps'] === '', 'dispatch: database capabilities without a relay are not granted');
check(!isset($fxHeadersNoRelay['sf-fx-relay']), 'dispatch: no relay URL when there is no relay');
check(!isset($fxHeadersNoRelay['sf-fx-log']), 'dispatch: no log channel without the credential that authorizes it');
// Usage is not the relay's to gate: the credential is the control plane's, so a
// version that cannot log is still counted.
check($fxHeadersNoRelay['sf-fx-usage-token'] === 'usage-tok', 'dispatch: usage survives an unusable relay');
// Purge is not the relay's to gate either: a worker that can reach nothing
// else must still be able to evict the pages it rendered.
check($fxHeadersNoRelay['sf-fx-purge-token'] === 'purge-tok', 'dispatch: purge survives an unusable relay');

// A config predating purge credentials must still dispatch; its revalidates
// just wait out the CDN's own TTL.
$fxNoPurge = $fxConfig;
unset($fxNoPurge['purge']);
$fxHeadersNoPurge = _stattic_functions_dispatch_headers($fxNoPurge, 'spc_1', 'ver_1', 'r', 'd', 'https://shop.example', 'open');
check(!isset($fxHeadersNoPurge['sf-fx-purge']) && !isset($fxHeadersNoPurge['sf-fx-purge-token']), 'dispatch: no purge channel without a minted credential');

// A config predating usage reporting must still dispatch, uncounted.
$fxNoUsage = $fxConfig;
unset($fxNoUsage['usage']);
$fxHeadersNoUsage = _stattic_functions_dispatch_headers($fxNoUsage, 'spc_1', 'ver_1', 'r', 'd', 'https://shop.example', 'open');
check(!isset($fxHeadersNoUsage['sf-fx-usage']), 'dispatch: no usage intake without one configured');
check($fxHeadersNoUsage['sf-fx-bundle'] === 'https://shop.example/b/x/t/bundle.json', 'dispatch: a config without usage still dispatches');

// The platform's own surfaces are never the worker's to answer.
foreach (['/identity', '/identity/session', '/__spacefast/functions/relay', '/__spacefast/storage', '/__spacefast/storage/123', '/__spacefast/storage/u/123', '/__spacefast/zero/run', '/__zero/run', '/__zero', '/__stattic/x', '/__spacefast', '/__spacefast/callback', '/__spacefast/oauth'] as $reserved) {
    check(!_stattic_functions_dispatchable($reserved, 'GET'), 'dispatch: refuses reserved path ' . $reserved);
}
foreach (['/', '/api/orders', '/posts/1', '/identity-kit', '/storage', '/storage/123', '/storagebox/file', '/Storage/report.pdf', '/Identity/logo.svg', '/__spacefastish/ok', '/__spacefast/oauth/app'] as $ordinary) {
    check(_stattic_functions_dispatchable($ordinary, 'GET'), 'dispatch: allows ' . $ordinary);
}
check(!_stattic_functions_dispatchable('/', 'TRACE'), 'dispatch: refuses TRACE');

// The functions runtime docs, the limits page and the functions_transport_failed
// error page quote this number; change them together.
check(
    str_starts_with(_stattic_functions_transport_failure_message(30.0), 'The function did not respond within 30 seconds, the time limit for a Functions request.'),
    'dispatch: a failure at the deadline names the 30-second limit'
);
check(
    _stattic_functions_transport_failure_message(0.2) === 'The function did not respond.',
    'dispatch: a failure before the deadline is not blamed on the time limit'
);

// A tenant's worker crosses the untrusted response relay, but it is still the
// application serving this hostname. Headers describing the internal hop,
// reaching outside the response, or steering the platform edge do not survive.
// A public space's worker keeps its own caching while nothing in its response
// revokes the grant, so the lane decides no policy and Cache-Control relays.
$fxPublicPolicy = _stattic_functions_response_cache_policy(false, [
    ['content-type', 'text/html'],
    ['vary', 'Accept-Encoding'],
    ['cache-control', 'public, s-maxage=30'],
]);
check($fxPublicPolicy['cache_control'] === null, 'dispatch cache: a clean worker response keeps worker-declared caching');
$fxRelayed = _stattic_relay_response_header_lines([
    ['content-length', '12'],
    ['transfer-encoding', 'chunked'],
    ['connection', 'keep-alive'],
    ['strict-transport-security', 'max-age=31536000'],
    ['content-encoding', 'br'],
    ['sf-fx-caps', 'db.read'],
    ['cf-ray', 'abc-DFW'],
    ['CF-Placement', 'local-DFW'],
    ['server', 'cloudflare'],
    ['nel', '{"report_to":"cf-nel","max_age":604800}'],
    ['report-to', '{"group":"cf-nel","endpoints":[{"url":"https://a.nel.cloudflare.com/report/v4"}]}'],
    ['report-to', '{"group":"cf-nel","endpoints":[{"url":"https://a.nel.cloudflare.com/report/v4"}]}, {"group":"cf-nel","endpoints":[{"url":"https://nel.cloudflare.com/report/v4"}]}'],
    ['report-to', '{"group":"cf-nel","endpoints":[{"url":"https://a.nel.cloudflare.com/report/v4"}]}, {"group":"tenant-errors","max_age":1e400,"endpoints":[{"url":"https://tenant.example/report"}]}'],
    ['x-accel-redirect', '/.stattic/storage/spaces/spc_other/versions/ver_1/files/index.html'],
    ['x-sendfile', '/etc/passwd'],
    ['surrogate-control', 'max-age=86400'],
    ['content-type', 'text/html'],
    ['cache-control', 'public, s-maxage=30'],
    ['x-custom', 'value'],
    ['cLeAr-SiTe-DaTa', '"cookies"'],
], $fxPublicPolicy, _stattic_functions_relay_response_lane());
$fxRelayedNames = array_map(static fn (array $line): string => strtolower($line[0]), $fxRelayed);
foreach ([
    'content-length',
    'transfer-encoding',
    'connection',
    'strict-transport-security',
    'content-encoding',
    'sf-fx-caps',
    'cf-ray',
    'cf-placement',
    'server',
    'nel',
    'report-to',
    'x-accel-redirect',
    'x-sendfile',
    'surrogate-control',
    'clear-site-data',
] as $stripped) {
    check(!in_array($stripped, $fxRelayedNames, true), 'dispatch: strips response header ' . $stripped);
}
check(in_array(['content-type', 'text/html'], $fxRelayed, true), 'dispatch: keeps the worker Content-Type');
check(in_array(['x-custom', 'value'], $fxRelayed, true), 'dispatch: keeps an ordinary worker header');
check(in_array(['cache-control', 'public, s-maxage=30'], $fxRelayed, true), 'dispatch: a public space keeps worker-declared caching');
check(
    _stattic_functions_edge_cache_directive($fxPublicPolicy, _stattic_cache_policy_apply_lines($fxPublicPolicy, $fxRelayed)) === SPACEFAST_EDGE_CACHE_OPT_IN,
    'dispatch cache: worker-declared public caching opts into the edge'
);

// A worker that declares no Cache-Control asked for nothing to be stored: the
// response leaves as no-store and the edge is told not to cache it, instead of
// replaying a database read to every later visitor.
$fxUndeclaredHeaders = [['content-type', 'application/json']];
$fxUndeclaredPolicy = _stattic_functions_response_cache_policy(false, $fxUndeclaredHeaders);
$fxUndeclaredLines = _stattic_cache_policy_apply_lines(
    $fxUndeclaredPolicy,
    _stattic_relay_response_header_lines($fxUndeclaredHeaders, $fxUndeclaredPolicy, _stattic_functions_relay_response_lane())
);
check($fxUndeclaredPolicy['cache_control'] === STATTIC_CACHE_CONTROL_NO_STORE, 'dispatch cache: a worker response without Cache-Control is no-store');
check(in_array(['Cache-Control', STATTIC_CACHE_CONTROL_NO_STORE], $fxUndeclaredLines, true), 'dispatch cache: the no-store default reaches the visitor');
check(
    _stattic_functions_edge_cache_directive($fxUndeclaredPolicy, $fxUndeclaredLines) === SPACEFAST_EDGE_CACHE_OPT_OUT,
    'dispatch cache: a worker response without Cache-Control opts out of the edge'
);

// The edge channel is the platform's: a worker cannot opt itself in or forge a verdict.
$fxSteering = _stattic_relay_response_header_lines(
    [['a8c-edge-cache', 'cache'], ['x-ac', 'HIT'], ['content-type', 'text/html']],
    $fxUndeclaredPolicy,
    _stattic_functions_relay_response_lane()
);
check($fxSteering === [['content-type', 'text/html']], 'dispatch: strips worker A8C-* and x-ac response headers');

// A Cloudflare-shaped value is what disqualifies these two, not the name.
$fxTenantReporting = _stattic_relay_response_header_lines([
    ['server', 'tenant-origin'],
    ['nel', '{"report_to":"tenant-cf-nel-errors","max_age":3600}'],
    ['report-to', '{"group":"tenant-cf-nel-errors","endpoints":[{"url":"https://cloudflare.com/tenant/report"}]}'],
    ['report-to', '{"group":"cf-nel","endpoints":[{"url":"https://a.nel.cloudflare.com/report/v4"}]}, {"group":"tenant-errors","endpoints":[{"url":"https://tenant.example/report,a"}]}'],
], $fxPublicPolicy, _stattic_functions_relay_response_lane());
check(count($fxTenantReporting) === 4, 'dispatch: a worker keeps its own Server and reporting endpoints');
check(
    json_decode($fxTenantReporting[3][1] ?? '', true) === [
        'group' => 'tenant-errors',
        'endpoints' => [['url' => 'https://tenant.example/report,a']],
    ],
    'dispatch: a combined Report-To drops internal hop groups and retains tenant endpoints including commas'
);

// The wp.cloud edge keys a stored response on host+path+query and ignores Vary,
// so worker-declared caching survives only while a URL-keyed store can honor it.
// `Vary: RSC` is the live case (a Next worker splitting flight and HTML across
// one URL): beside a public s-maxage it would be replayed to every variant, so
// any personalization or restriction signal revokes the grant to the proxy
// lane's exact no-store.
foreach ([
    [['vary', 'RSC']],
    [['vary', 'rsc, accept-encoding']],
    [['vary', '*']],
    [['set-cookie', 'session=tenant']],
    [['cache-control', 'private, max-age=30']],
    [['cache-control', 'no-cache']],
    [['pragma', 'no-cache']],
] as $fxRevokingResponse) {
    check(
        _stattic_functions_response_cache_policy(false, $fxRevokingResponse)['cache_control'] === STATTIC_CACHE_CONTROL_NO_STORE,
        'dispatch cache: worker response ' . json_encode($fxRevokingResponse) . ' revokes shared caching'
    );
}

// Cookies are application state, not internal host metadata. Host-scoped cookie
// lines reach the browser, while their presence replaces an otherwise public
// cache grant with no-store. No hostname can widen one to a parent domain: a
// managed parent is shared with sibling Spaces.
$fxCookieHeaders = [
    ['set-cookie', 'session=tenant; Path=/; HttpOnly'],
    ['set-cookie', 'preference=dark; Domain=.site.view.fast; Path=/; SameSite=Lax'],
    ['set-cookie', 'poison=sibling; Domain=view.fast; Path=/'],
    ['cache-control', 'public, s-maxage=600'],
];
$fxCookiePolicy = _stattic_functions_response_cache_policy(false, $fxCookieHeaders);
$fxCookieLines = _stattic_cache_policy_apply_lines(
    $fxCookiePolicy,
    _stattic_relay_response_header_lines(
        $fxCookieHeaders,
        $fxCookiePolicy,
        _stattic_functions_relay_response_lane('site.view.fast')
    )
);
check($fxCookiePolicy['cache_control'] === STATTIC_CACHE_CONTROL_NO_STORE, 'dispatch cache: application cookies force no-store');
check(
    array_values(array_filter($fxCookieLines, static fn (array $line): bool => strtolower($line[0]) === 'set-cookie')) === [
        ['set-cookie', 'session=tenant; Path=/; HttpOnly'],
        ['set-cookie', 'preference=dark; Domain=.site.view.fast; Path=/; SameSite=Lax'],
    ],
    'dispatch: preserves every host-scoped application Set-Cookie response header in order'
);
check(
    !in_array(['set-cookie', 'poison=sibling; Domain=view.fast; Path=/'], $fxCookieLines, true),
    'dispatch: an application cannot set a cookie on its parent domain'
);
check(!in_array(['cache-control', 'public, s-maxage=600'], $fxCookieLines, true), 'dispatch cache: cookie response drops worker public caching');
check(in_array(['Cache-Control', STATTIC_CACHE_CONTROL_NO_STORE], $fxCookieLines, true), 'dispatch cache: cookie response reaches the visitor as no-store');

// The full pipeline for the poisoned shape. Vary itself still relays: the
// visitor's browser cache honors it even though the edge cannot.
$fxPoisonedHeaders = [
    ['content-type', 'text/x-component'],
    ['vary', 'RSC'],
    ['cache-control', 'public, s-maxage=600'],
];
$fxRevokedPolicy = _stattic_functions_response_cache_policy(false, $fxPoisonedHeaders);
$fxRevokedLines = _stattic_cache_policy_apply_lines(
    $fxRevokedPolicy,
    _stattic_relay_response_header_lines($fxPoisonedHeaders, $fxRevokedPolicy, _stattic_functions_relay_response_lane())
);
check(!in_array(['cache-control', 'public, s-maxage=600'], $fxRevokedLines, true), 'dispatch cache: a revoked worker Cache-Control never relays');
check(in_array(['Cache-Control', STATTIC_CACHE_CONTROL_NO_STORE], $fxRevokedLines, true), 'dispatch cache: the decided no-store replaces it');
check(count(array_filter($fxRevokedLines, static fn (array $line): bool => strtolower($line[0]) === 'cache-control')) === 1, 'dispatch cache: exactly one Cache-Control on a revoked relay');
check(in_array(['vary', 'RSC'], $fxRevokedLines, true), 'dispatch cache: Vary itself still relays for the visitor browser cache');

// Private spaces: the platform decides the policy, so worker cache metadata is
// replaced even for a clean response. The space's privacy is the revocation.
$fxPrivatePolicy = _stattic_functions_response_cache_policy(true, [['cache-control', 'public, s-maxage=30']]);
check($fxPrivatePolicy['cache_control'] === STATTIC_CACHE_CONTROL_PRIVATE_NO_STORE, 'dispatch cache: a private space replaces worker cache policy outright');
$fxPrivateNames = array_map(
    static fn (array $line): string => strtolower($line[0]),
    _stattic_relay_response_header_lines(
        [['cache-control', 'public, s-maxage=30'], ['age', '9'], ['content-type', 'text/html']],
        $fxPrivatePolicy,
        _stattic_functions_relay_response_lane()
    )
);
check($fxPrivateNames === ['content-type'], 'dispatch: a private space drops worker cache metadata');
check(
    _stattic_functions_edge_cache_directive($fxPrivatePolicy, [['cache-control', 'public, s-maxage=30']]) === SPACEFAST_EDGE_CACHE_OPT_OUT,
    'dispatch cache: a private space never opts a worker response into the edge'
);

// Inbound: the platform's own dispatch headers can never be forged by a
// visitor, while Authorization belongs to the customer's application.
stage_inbound_headers([
    'Authorization' => 'Bearer tenant-api-key',
    'X-Sf-Authorization' => 'Bearer platform-secret',
    'Cookie' => 'cart=1; __Host-spacefast_session=s; spacefast_session_dev=d; __Host-sfi_session=app; theme=dark',
    'Sf-Fx-Caps' => 'db.write',
    'Sf-Fx-Egress' => 'open',
    'Spacefast-Access-Sub' => 'user:forged',
    'Accept-Encoding' => 'gzip',
    'Host' => 'shop.example',
    'Content-Type' => 'application/json',
]);
$fxForwarded = [];
foreach (_stattic_relay_request_headers(_stattic_functions_relay_request_lane()) as [$name, $value]) {
    $fxForwarded[strtolower($name)] = $value;
}
check($fxForwarded['authorization'] === 'Bearer tenant-api-key', 'dispatch: Authorization reaches the customer application unchanged');
check($fxForwarded['content-type'] === 'application/json', 'dispatch: ordinary request headers forward');
check($fxForwarded['cookie'] === 'cart=1; __Host-sfi_session=app; theme=dark', 'relay: Spacefast cookies stop at the runtime, application cookies forward in order');
$fxVisitorDispatch = _stattic_functions_dispatch_headers($fxConfig, 'spc_a', 'ver_a', 'req_a', 'dispatch-token', 'https://shop.example', 'trusted');
check($fxVisitorDispatch[SPACEFAST_FUNCTIONS_DISPATCH_HEADERS['visitorSession']] === $_SERVER['HTTP_COOKIE'], 'dispatch: the trusted host receives visitor evidence outside tenant headers');
stage_inbound_headers(['Cookie' => '__Host-spacefast_session=s']);
check(!isset(_stattic_relay_inbound_headers(true)['cookie']), 'relay: a Cookie header holding only Spacefast cookies is dropped whole');
foreach (['x-sf-authorization', 'sf-fx-caps', 'sf-fx-egress', 'spacefast-access-sub', 'accept-encoding', 'host'] as $denied) {
    check(!isset($fxForwarded[$denied]), 'dispatch: refuses to forward inbound ' . $denied);
}
stage_inbound_headers([
    'X-Injected' => "value\r\nX-Smuggled: yes",
]);
$fxGuarded = _stattic_relay_request_headers(_stattic_functions_relay_request_lane());
check($fxGuarded === [['X-Injected', 'valueX-Smuggled: yes']], 'relay: one guard strips control characters from every forwarded value');
stage_inbound_headers([]);

// A config that cannot produce a whole dispatch produces none: a half dispatch
// is a 502 where a 404 is the truth. Each scenario stages its own version root
// because the config reader memoizes per path for the process's life.
$fxCfgRoots = [];
$fxCfgStage = static function (?array $document) use (&$fxCfgRoots): string {
    $root = realpath(sys_get_temp_dir()) . '/sf-fx-cfg-' . bin2hex(random_bytes(6));
    mkdir($root . '/functions', 0o777, true);
    if ($document !== null) {
        file_put_contents($root . '/functions/config.json', (string) json_encode($document));
    }
    $fxCfgRoots[] = $root;
    return $root;
};
$fxRoot = $fxCfgStage(null);
check(_stattic_functions_config($fxRoot) === null, 'dispatch config: absent when no config file exists');
check(!_stattic_version_has_functions($fxRoot), 'dispatch config: a static version reports no worker');
foreach ([
    ['runtimeKind' => 'zero'],
    ['runtimeKind' => 'functions'],
    ['runtimeKind' => 'functions', 'host' => ['hostname' => 'fx.example'], 'artifact' => ['mainModule' => 'index.js', 'compatibilityDate' => '2026-07-01']],
    ['runtimeKind' => 'functions', 'host' => ['hostname' => 'fx.example', 'bundleUrl' => 'https://x/b'], 'artifact' => ['compatibilityDate' => '2026-07-01']],
] as $index => $incomplete) {
    $incompleteRoot = $fxCfgStage($incomplete);
    check(_stattic_functions_config($incompleteRoot) === null, 'dispatch config: incomplete config ' . $index . ' does not dispatch');
}
$fxRoot = $fxCfgStage($fxConfig);
check(_stattic_functions_config($fxRoot) !== null, 'dispatch config: a complete config dispatches');
check(_stattic_version_has_functions($fxRoot), 'dispatch config: a Functions version reports a worker');
foreach ($fxCfgRoots as $fxCfgRoot) {
    array_map('unlink', glob($fxCfgRoot . '/functions/*') ?: []);
    @rmdir($fxCfgRoot . '/functions');
    @rmdir($fxCfgRoot);
}

// The `__spacefast` namespace is private by default, so every visitor-facing
// Functions surface must be named public or it 403s before its handler.
check(_stattic_control_path_admits_visitor('/__spacefast/functions/relay'), 'front door: the relay is reachable');
check(_stattic_control_path_admits_visitor('/__spacefast/functions/logs'), 'front door: log intake is reachable');
check(_stattic_control_path_admits_visitor('/__spacefast/functions/b/' . str_repeat('a', 64) . '/t.o.k/bundle.json'), 'front door: signed bundle reads are reachable');
check(!_stattic_control_path_admits_visitor('/__spacefast/functions'), 'front door: the namespace root is not reachable');
// A tenant worker must never answer for the platform, whatever the spelling.
check(_stattic_path_is_reserved('/__spacefast/functions/relay'), 'front door: control paths stay reserved from tenant code');
check(_stattic_path_is_reserved('/__SPACEFAST/callback'), 'front door: a case-folded control namespace is still reserved');
check(_stattic_path_is_reserved('/__SF/notes'), 'front door: the old handoff namespace stays reserved while /__sf/redeem answers');
check(!_stattic_path_is_reserved('/__zeroish/page'), 'front door: reservation is whole-segment, not a string prefix');
// Canonical storage routes live under `/__spacefast/storage/*` and are
// admitted at the front door while staying reserved from tenant code.
check(_stattic_control_path_admits_visitor('/__spacefast/storage'), 'front door: canonical storage root is reachable');
check(_stattic_control_path_admits_visitor('/__spacefast/storage/private'), 'front door: canonical private storage upload is reachable');
check(_stattic_control_path_admits_visitor('/__spacefast/storage/' . str_repeat('a', 32)), 'front door: canonical authenticated storage object is reachable');
check(_stattic_control_path_admits_visitor('/__spacefast/storage/u/' . str_repeat('a', 32)), 'front door: canonical public storage object is reachable');
check(_stattic_control_path_entry_handler('/__spacefast/storage/u/' . str_repeat('a', 32)) === 'uploads_object', 'front door: canonical public storage maps to uploads_object');
check(_stattic_control_path_entry_handler('/__stattic/u/' . str_repeat('a', 32)) === 'uploads_object', 'front door: legacy public storage alias maps to uploads_object');
check(_stattic_control_path_entry_handler('/__spacefast/storage/' . str_repeat('a', 32)) === null, 'front door: canonical authenticated storage does not match uploads_object');
check(!_stattic_control_path_admits_visitor('/__SPACEFAST/storage'), 'front door: case-folded storage path refuses at the private namespace');
check(_stattic_path_is_reserved('/__spacefast/storage'), 'front door: canonical storage is reserved from tenant code');
check(_stattic_path_is_reserved('/__spacefast/storage/u/' . str_repeat('a', 32)), 'front door: canonical public storage is reserved from tenant code');

// The canonical Zero namespace admits exactly the control routes, on both
// spellings, and unknown paths under it stay refused and reserved.
check(_stattic_control_path_admits_visitor('/__zero/run'), 'front door: canonical zero run is reachable');
check(_stattic_control_path_admits_visitor('/__zero/auth/start'), 'front door: canonical zero auth start is reachable');
check(_stattic_control_path_admits_visitor('/__spacefast/zero/auth/gravatar/start'), 'front door: frozen-client zero auth alias stays reachable');
check(!_stattic_control_path_admits_visitor('/__zero/unknown'), 'front door: unknown canonical zero paths refuse');
check(_stattic_path_is_reserved('/__zero/anything'), 'front door: the canonical zero namespace is reserved from tenant code');
require_once __DIR__ . '/../engine/deprecated/zero-0.8/context.php';
check(_stattic_zero_legacy_control_path('/__zero/run') === '/__spacefast/zero/run', 'fold: canonical run folds to the legacy table key');
check(_stattic_zero_legacy_control_path('/__zero/auth/start') === '/__spacefast/zero/auth/gravatar/start', 'fold: auth start folds to the gravatar spelling');
check(_stattic_zero_legacy_control_path('/api/run') === null, 'fold: ordinary paths never fold');

// First's namespace is reserved before it has any handler: every path under it,
// any case, refuses at the front door exactly like an unknown `/__zero/*` path,
// and stays out of tenant reach. Whole-segment, like every namespace row.
foreach (['/__first', '/__first/client.js', '/__first/run', '/__FIRST/anything'] as $firstPath) {
    check(!_stattic_control_path_admits_visitor($firstPath), 'front door: First path refuses ' . $firstPath);
    check(_stattic_control_path_namespace_is_private($firstPath), 'front door: First path is private ' . $firstPath);
    check(_stattic_path_is_reserved($firstPath), 'front door: First path is reserved from tenant code ' . $firstPath);
}
check(!_stattic_path_is_reserved('/__firsthand/page'), 'front door: First reservation is whole-segment, not a string prefix');
check(!_stattic_path_is_reserved('/assets/__first-client.js'), 'front door: First reservation reaches the root segment only');
check(!_stattic_control_path_namespace_is_private('/assets/__first-client.js'), 'front door: a nested First lookalike is an ordinary path');
check(!_stattic_functions_dispatchable('/__first/run', 'GET'), 'dispatch: refuses the First namespace');

// The reservation keeps tenant files and routes out of `/__first`, but First's
// public API is meant to be called from elsewhere, so a redirect or proxy may
// point into it, on another host or on this Space. The control namespaces
// `/__zero` and `/__spacefast` stay closed to destinations, as before.
$hostRedirectCompiles = static fn (string $destination): bool => _stattic_runtime_compile_route(
    sys_get_temp_dir() . '/sf-no-private-root',
    'spc_destination',
    ['hostname' => 'old.example', 'target' => ['type' => 'host_redirect', 'destination' => $destination, 'status' => 308]],
) !== null;
foreach (['https://example.com/__first/api', 'https://example.com/__FIRST', '/__first/api/v1', '/__first', '__first/api'] as $destination) {
    check(_stattic_runtime_redirect_target_safe($destination, 'redirect'), 'destination: a redirect may target First ' . $destination);
    check($hostRedirectCompiles($destination), 'destination: a host redirect route may target First ' . $destination);
}
check(_stattic_runtime_redirect_target_safe('https://example.com/__first/api/v1', 'proxy'), 'destination: a proxy rule may target First on another host');
// Opening `/__first` to destinations lifts only the namespace rule: every other
// file rule still judges the rest of the path.
foreach (['/__first/.htaccess', '/__first/__spacefast/x', '/__first/a./b', '/__first/' . str_repeat('x', 1017)] as $destination) {
    check(!_stattic_runtime_redirect_target_safe($destination, 'redirect'), 'destination: other path rules still hold under First ' . substr($destination, 0, 40));
}
check(_stattic_runtime_redirect_target_safe('/__first/' . str_repeat('x', 1016), 'redirect'), 'destination: the path length limit under First is the ordinary one');
foreach (['/__zero/x', 'https://example.com/__zero/api', '/__spacefast/x', 'https://example.com/__spacefast/x', '/__SPACEFAST/x', '/__stattic/x'] as $destination) {
    check(!_stattic_runtime_redirect_target_safe($destination, 'redirect'), 'destination: a redirect may not target ' . $destination);
    check(!$hostRedirectCompiles($destination), 'destination: a host redirect route may not target ' . $destination);
}
// A refused proxy target renders the platform page and exits 0, so every proxy
// target check, allowed or refused, runs in its own process: an in-process
// refusal would end the suite early and report success.
$proxyTargetProbe = <<<'PHP'
define('STATTIC_RUNTIME_DISPATCH_CLI', true);
require $argv[1];
require_once $argv[2];
require_once $argv[3];
$parts = _stattic_assert_proxy_target_allowed($argv[4], STATTIC_EGRESS_SCOPE_OPEN);
echo "allowed " . $parts['path'] . "\n";
PHP;
$proxyTargetProbeOutput = static function (string $upstream) use ($proxyTargetProbe): string {
    $probeOutput = [];
    exec(
        escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($proxyTargetProbe) . ' '
            . escapeshellarg(__DIR__ . '/../engine/shared/context.php') . ' '
            . escapeshellarg(__DIR__ . '/../engine/shared/security-telemetry.php') . ' '
            . escapeshellarg(__DIR__ . '/../engine/runtime/proxy.php') . ' '
            . escapeshellarg($upstream) . ' 2>&1',
        $probeOutput,
    );
    return implode("\n", $probeOutput);
};
check(
    trim($proxyTargetProbeOutput('https://example.com/__first/api/v1')) === 'allowed /__first/api/v1',
    'destination: the proxy lane relays to a First API upstream'
);
foreach (['https://example.com/__zero/x', 'https://example.com/__spacefast/x', 'https://example.com/__SPACEFAST/callback'] as $upstream) {
    $probeText = $proxyTargetProbeOutput($upstream);
    check(
        str_contains($probeText, 'Proxy route cannot target runtime control paths.') && !str_contains($probeText, 'allowed'),
        'destination: a proxy may not target ' . $upstream
    );
}

// --- Operator journal: the 8 MiB cap bounds one file, the roll-aside keeps history ---

$logRoot = _stattic_job_runner_unit_temp_private_root();
$journalPath = $logRoot . '/runtime/journal.jsonl';
_stattic_runtime_append_journal($logRoot, ['event' => 'first']);
_stattic_runtime_append_journal($logRoot, ['event' => 'second'], false);
$liveJournal = (string) file_get_contents($journalPath);
check(
    substr_count($liveJournal, "\n") === 2
        && str_contains($liveJournal, '"first"') && str_contains($liveJournal, '"second"'),
    'journal: each append lands as one NDJSON line'
);

_stattic_runtime_append_journal($logRoot, [
    'event' => 'fat',
    'pad' => str_repeat('p', STATTIC_RUNTIME_JOURNAL_MAX_BYTES),
]);
_stattic_runtime_append_journal($logRoot, ['event' => 'after_roll']);
$liveJournal = (string) file_get_contents($journalPath);
check(
    str_contains($liveJournal, '"after_roll"') && !str_contains($liveJournal, '"first"'),
    'journal: a full file rolls aside and the append lands in a fresh one at the same path'
);
$rolledGenerations = glob($logRoot . '/runtime/journal-*.jsonl') ?: [];
check(
    count($rolledGenerations) === 1
        && str_contains((string) file_get_contents($rolledGenerations[0]), '"first"'),
    'journal: the rolled-aside generation keeps every record it held'
);

_stattic_job_runner_unit_rm_recursive(dirname(dirname($logRoot)));

// --- Management request id: the control plane's X-Request-Id, accepted only in its own shape ---

$savedRequestIdHeader = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
unset($_SERVER['HTTP_X_REQUEST_ID']);
_stattic_runtime_management_request_id(true);
check(
    _stattic_runtime_management_request_id() === null && _stattic_runtime_management_log_suffix() === '',
    'management request id: without the header, nothing is added'
);
foreach (['0123456789abcdef0123456789abcdef', 'req_A-1.b', str_repeat('z', 64)] as $acceptedRequestId) {
    $_SERVER['HTTP_X_REQUEST_ID'] = $acceptedRequestId;
    check(_stattic_security_request_correlation() === $acceptedRequestId, 'security event adopts ' . $acceptedRequestId);
    _stattic_runtime_management_request_id(true);
    check(
        _stattic_runtime_management_request_id() === $acceptedRequestId
            && _stattic_runtime_management_log_suffix() === ' request_id=' . $acceptedRequestId,
        'management request id: accepts ' . $acceptedRequestId
    );
}
$requestIdRoot = _stattic_job_runner_unit_temp_private_root();
_stattic_runtime_append_journal($requestIdRoot, ['event' => 'tagged']);
$taggedRecord = json_decode((string) file_get_contents($requestIdRoot . '/runtime/journal.jsonl'), true);
check(
    is_array($taggedRecord) && ($taggedRecord['request_id'] ?? null) === str_repeat('z', 64),
    'management request id: a journal record carries the captured id'
);
_stattic_job_runner_unit_rm_recursive(dirname(dirname($requestIdRoot)));
foreach (['', str_repeat('z', 65), 'has space', "line\nbreak", 'quote"', 'semi;colon', ['array']] as $rejectedRequestId) {
    $_SERVER['HTTP_X_REQUEST_ID'] = $rejectedRequestId;
    _stattic_runtime_management_request_id(true);
    check(
        _stattic_runtime_management_request_id() === null && _stattic_runtime_management_log_suffix() === '',
        'management request id: rejects ' . json_encode($rejectedRequestId)
    );
}
if ($savedRequestIdHeader === null) {
    unset($_SERVER['HTTP_X_REQUEST_ID']);
} else {
    $_SERVER['HTTP_X_REQUEST_ID'] = $savedRequestIdHeader;
}
_stattic_runtime_management_request_id(true);

// --- Runtime log writer: one line, into the stream the provider actually ships -------

// error_log() is the point of this writer, so the test redirects it and reads
// back what landed.
$runtimeLogPath = sys_get_temp_dir() . '/sf-runtime-log-' . bin2hex(random_bytes(6)) . '.log';
$previousErrorLog = (string) ini_get('error_log');
ini_set('error_log', $runtimeLogPath);

/** @return list<array<string,mixed>> every record the writer put in the log, decoded. */
$runtimeLogRecords = static function () use ($runtimeLogPath): array {
    $records = [];
    foreach (explode("\n", (string) @file_get_contents($runtimeLogPath)) as $line) {
        $marker = strpos($line, SPACEFAST_RUNTIME_LOG_MARKER);
        if ($marker === false) {
            continue;
        }
        $decoded = json_decode(substr($line, $marker + strlen(SPACEFAST_RUNTIME_LOG_MARKER)), true);
        if (is_array($decoded)) {
            $records[] = $decoded;
        }
    }
    return $records;
};
$runtimeLogLast = static function () use ($runtimeLogRecords): array {
    $records = $runtimeLogRecords();
    return array_last($records) ?? [];
};
// `metadata` is the one field whose JSON shape matters, and assoc decoding
// erases the object/array distinction, so it is asserted against the raw line.
$runtimeLogLastLine = static function () use ($runtimeLogPath): string {
    $lines = array_values(array_filter(
        explode("\n", (string) @file_get_contents($runtimeLogPath)),
        static fn (string $line): bool => str_contains($line, SPACEFAST_RUNTIME_LOG_MARKER)
    ));
    return array_last($lines) ?? '';
};

$cookieLogLane = _stattic_functions_relay_response_lane('site.view.fast', 'req_cookie', 'ver_cookie');
$cookieLogLane['filter_value']('set-cookie', 'poison=sibling; Domain=view.fast; Path=/');
$cookieLogRecord = $runtimeLogLast();
check(
    ($cookieLogRecord['requestId'] ?? null) === 'req_cookie'
        && ($cookieLogRecord['versionId'] ?? null) === 'ver_cookie'
        && ($cookieLogRecord['metadata'] ?? null) === ['code' => 'functions_cookie_domain_stripped', 'spacefast.source' => 'worker']
        && !str_contains((string) file_get_contents($runtimeLogPath), 'poison=sibling')
        && !str_contains((string) file_get_contents($runtimeLogPath), 'view.fast'),
    'dispatch log: stripped cookies carry request/version IDs without cookie values or domains'
);

_stattic_runtime_log_write(['level' => 'warn', 'message' => 'hello'], 'ver_writer');
$writtenRecord = $runtimeLogLast();
check(($writtenRecord['message'] ?? null) === 'hello', 'runtime log: the message survives the round trip through error_log');
check(($writtenRecord['level'] ?? null) === 'warn', 'runtime log: the level survives');
check(($writtenRecord['versionId'] ?? null) === 'ver_writer', 'runtime log: the origin stamps the version, the record never does');
check(is_string($writtenRecord['id'] ?? null) && $writtenRecord['id'] !== '', 'runtime log: every record is minted with an id');

// The version a worker claims is ignored: it may only file under the version
// its relay credential named.
_stattic_runtime_log_write(['message' => 'spoof', 'versionId' => 'ver_someone_else'], 'ver_writer');
check(($runtimeLogLast()['versionId'] ?? null) === 'ver_writer', 'runtime log: a record cannot file itself under another version');

// One record must be one line: the provider's shipper indexes by line, so a
// newline in tenant output would arrive as two documents.
$beforeMultilineCount = count($runtimeLogRecords());
_stattic_runtime_log_write(['message' => "first\nsecond\r\nthird"], 'ver_writer');
$multilineRecord = $runtimeLogLast();
check(($multilineRecord['message'] ?? null) === "first\nsecond\r\nthird", 'runtime log: a multi-line message keeps its newlines in the record');
check(count($runtimeLogRecords()) === $beforeMultilineCount + 1, 'runtime log: a multi-line message is still exactly one log line');

foreach ([
    ['LOG', 'info', 'log aliases to info'],
    ['Warning', 'warn', 'warning aliases to warn'],
    ['ERROR', 'error', 'a shouted level still resolves'],
    ['trace', 'info', 'an unknown level defaults to info'],
    [42, 'info', 'a non-string level defaults to info'],
] as [$levelValue, $expectedLevel, $levelLabel]) {
    _stattic_runtime_log_write(['level' => $levelValue, 'message' => 'x'], 'ver_writer');
    check(($runtimeLogLast()['level'] ?? null) === $expectedLevel, "runtime log: {$levelLabel}");
}

// A logged object renders rather than vanishing into "Array".
_stattic_runtime_log_write(['message' => ['order' => 7]], 'ver_writer');
check(($runtimeLogLast()['message'] ?? null) === '{"order":7}', 'runtime log: a logged object renders rather than vanishing');

// App output is untrusted bytes: a cut or a bad byte never drops the line.
$beforeBytesCount = count($runtimeLogRecords());
_stattic_runtime_log_write(['message' => str_repeat('a', SPACEFAST_RUNTIME_LOG_MESSAGE_MAX_BYTES - 1) . "\u{e9}"], 'ver_writer');
$cutRecord = $runtimeLogLast();
check(
    count($runtimeLogRecords()) === $beforeBytesCount + 1
        && ($cutRecord['message'] ?? null) === str_repeat('a', SPACEFAST_RUNTIME_LOG_MESSAGE_MAX_BYTES - 1),
    'runtime log: the size cap cuts on a character boundary and keeps the line'
);
_stattic_runtime_log_write(['message' => "bad \xff byte", 'metadata' => ['raw' => "\xfe"]], 'ver_writer');
$scrubbedRecord = $runtimeLogLast();
check(
    count($runtimeLogRecords()) === $beforeBytesCount + 2
        && ($scrubbedRecord['message'] ?? null) === "bad \u{fffd} byte"
        && ($scrubbedRecord['metadata']['raw'] ?? null) === "\u{fffd}",
    'runtime log: a byte that is not UTF-8 becomes U+FFFD instead of dropping the line'
);
_stattic_runtime_log_write(['message' => new TypeError('notes is undefined')], 'ver_writer');
check(($runtimeLogLast()['message'] ?? null) === 'TypeError: notes is undefined', 'runtime log: a throwable logs its class and message');
_stattic_runtime_log_write(['message' => new class implements Stringable {
    public function __toString(): string { throw new RuntimeException('boom'); }
}], 'ver_writer');
check(str_starts_with((string) ($runtimeLogLast()['message'] ?? ''), 'Stringable@anonymous'), 'runtime log: a __toString() that throws logs the class instead of escaping');

// Untrusted fields are dropped, never coerced; metadata always answers as an
// object so a caller can read it without a shape check.
_stattic_runtime_log_write(['message' => 'x', 'metadata' => [1, 2], 'requestId' => 12, 'handlerName' => []], 'ver_writer');
$coercedRecord = $runtimeLogLast();
check(str_contains($runtimeLogLastLine(), '"metadata":{"spacefast.source":"box"}'), 'runtime log: list metadata cannot answer as a JSON array');
check($coercedRecord['requestId'] === null && $coercedRecord['handlerName'] === null, 'runtime log: non-string ids are null, never coerced');

_stattic_runtime_log_write(['message' => 'kept', 'metadata' => ['pad' => str_repeat('p', SPACEFAST_RUNTIME_LOG_METADATA_MAX_BYTES)]], 'ver_writer');
check(
    ($runtimeLogLast()['message'] ?? null) === 'kept' && str_contains($runtimeLogLastLine(), '"metadata":{"spacefast.source":"box"}'),
    'runtime log: oversized metadata is dropped, the message survives, and the source stamp is kept'
);

// The writer names where a line came from; the record never does.
check(($writtenRecord['metadata'] ?? null) === ['spacefast.source' => 'box'], 'runtime log: a box line is stamped box by default');
_stattic_runtime_log_write(['message' => 'x', 'metadata' => ['spacefast.source' => 'worker', 'attempt' => 2]], 'ver_writer');
check(
    ($runtimeLogLast()['metadata'] ?? null) === ['spacefast.source' => 'box', 'attempt' => 2],
    'runtime log: a tenant-supplied source is overwritten by the writer'
);
_stattic_runtime_log_write(['message' => 'x'], 'ver_writer', 'worker');
check(($runtimeLogLast()['metadata']['spacefast.source'] ?? null) === 'worker', 'runtime log: the caller names the worker source');
_stattic_runtime_log_write(['message' => 'x'], 'ver_writer', 'elsewhere');
check(($runtimeLogLast()['metadata']['spacefast.source'] ?? null) === 'box', 'runtime log: an unknown source becomes box');

// DOING_CRON is a process-wide constant, so the job stamp is probed in its own process.
$cronLogProbe = <<<'PHP'
define('DOING_CRON', true);
require $argv[1];
ini_set('error_log', $argv[2]);
_stattic_runtime_log_write(['message' => 'from cron'], 'ver_cron');
_stattic_runtime_log_write(['message' => 'relayed'], 'ver_cron', 'worker');
PHP;
$cronLogPath = sys_get_temp_dir() . '/sf-runtime-log-cron-' . bin2hex(random_bytes(6)) . '.log';
exec(
    escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($cronLogProbe) . ' '
        . escapeshellarg(__DIR__ . '/../engine/shared/runtime-log.php') . ' '
        . escapeshellarg($cronLogPath) . ' 2>&1'
);
$cronSources = [];
foreach (explode("\n", (string) @file_get_contents($cronLogPath)) as $cronLine) {
    $cronMarker = strpos($cronLine, SPACEFAST_RUNTIME_LOG_MARKER);
    if ($cronMarker !== false) {
        $cronRecord = json_decode(substr($cronLine, $cronMarker + strlen(SPACEFAST_RUNTIME_LOG_MARKER)), true);
        $cronSources[] = $cronRecord['metadata']['spacefast.source'] ?? null;
    }
}
@unlink($cronLogPath);
check($cronSources === ['job', 'worker'], 'runtime log: a box line written during WP-Cron is stamped job; an explicit source is kept');

// A connector call that fails writes one line naming the role, tool, and code,
// and never the arguments.
$connectorAnswer = _stattic_spacepress_connectors_call(null, ['role' => '', 'tool' => 'issues.list', 'args' => ['secret' => 'customer-value']]);
$connectorRecord = $runtimeLogLast();
check(
    ($connectorAnswer['code'] ?? null) === 'connector_call_invalid'
        && ($connectorRecord['level'] ?? null) === 'warn'
        && ($connectorRecord['message'] ?? null) === 'Connector call failed: connector_call_invalid.'
        && ($connectorRecord['metadata'] ?? null) === ['code' => 'connector_call_invalid', 'state' => 'invalid_request', 'spacefast.source' => 'connector']
        && !str_contains($runtimeLogLastLine(), 'customer-value'),
    'runtime log: a refused connector call writes one connector line without its arguments'
);
_stattic_spacepress_connectors_log_failure(
    ['ok' => false, 'state' => 'error', 'code' => 'rate_limited', 'status' => 429, 'message' => ''],
    'ver_writer',
    'github',
    'issues.list',
    ['name' => 'listIssues'],
    'req_conn'
);
$connectorRecord = $runtimeLogLast();
check(
    ($connectorRecord['message'] ?? null) === 'Connector github.issues.list failed: rate_limited.'
        && ($connectorRecord['handlerName'] ?? null) === 'listIssues'
        && ($connectorRecord['requestId'] ?? null) === 'req_conn'
        && ($connectorRecord['metadata'] ?? null) === ['code' => 'rate_limited', 'state' => 'error', 'status' => 429, 'spacefast.source' => 'connector'],
    'runtime log: a connector error names the role, tool, code, and status'
);
$beforeConnectorCount = count($runtimeLogRecords());
foreach ([['ok' => true, 'state' => 'ok', 'data' => []], ['ok' => false, 'state' => 'running', 'message' => ''], ['ok' => false, 'state' => 'connect_required', 'message' => '']] as $quietAnswer) {
    _stattic_spacepress_connectors_log_failure($quietAnswer, 'ver_writer', 'github', 'issues.list', [], '');
}
check(count($runtimeLogRecords()) === $beforeConnectorCount, 'runtime log: answered, running, and connect-required calls write nothing');

// A message the shipper truncates mid-JSON is unparseable, so the writer
// bounds it first.
_stattic_runtime_log_write(['message' => str_repeat('m', SPACEFAST_RUNTIME_LOG_MESSAGE_MAX_BYTES * 2)], 'ver_writer');
check(strlen((string) ($runtimeLogLast()['message'] ?? '')) === SPACEFAST_RUNTIME_LOG_MESSAGE_MAX_BYTES, 'runtime log: an unbounded message is cut to the limit');

foreach ([
    [1753600000000, '2025-07-27T07:06:40.000Z', 'epoch milliseconds'],
    [1753600000, '2025-07-27T07:06:40.000Z', 'epoch seconds'],
    ['2026-07-27T10:11:12Z', '2026-07-27T10:11:12.000Z', 'an ISO instant'],
    ['2026-07-27T10:11:12+02:00', '2026-07-27T08:11:12.000Z', 'an offset instant normalized to UTC'],
] as [$timestampValue, $expectedTimestamp, $timestampLabel]) {
    _stattic_runtime_log_write(['message' => 'x', 'timestamp' => $timestampValue], 'ver_writer');
    check(($runtimeLogLast()['timestamp'] ?? null) === $expectedTimestamp, "runtime log: {$timestampLabel}");
}

// A broken clock must not cost the line.
_stattic_runtime_log_write(['message' => 'x', 'timestamp' => -5], 'ver_writer');
check(
    preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', (string) ($runtimeLogLast()['timestamp'] ?? '')) === 1,
    'runtime log: an impossible timestamp falls back to now rather than dropping the line'
);

ini_set('error_log', $previousErrorLog);
@unlink($runtimeLogPath);

// --- Brand document -----------------------------------------------------------------

// The compiled-in document is Spacefast's, so a site that configures nothing
// answers exactly as it always has.
$brandDefaults = _stattic_brand_resolve('');
check(
    $brandDefaults['name'] === 'Spacefast'
        && $brandDefaults['problem_docs_base_url'] === 'https://spacefast.com/docs/errors'
        && $brandDefaults['wordmark_url'] === ''
        && $brandDefaults['share_image_url'] === 'https://my.spacefast.com/app-icon-512x512.png',
    'brand: the compiled-in document is Spacefast'
);
check($brandDefaults['fonts'] === [], 'brand: the compiled-in document downloads no font');

$partnerBrand = _stattic_brand_resolve('{"name":"Partner Cloud","problemDocsBaseUrl":"https://partner.example/errors/","fonts":[]}');
check(
    $partnerBrand['name'] === 'Partner Cloud'
        && $partnerBrand['problem_docs_base_url'] === 'https://partner.example/errors/'
        && $partnerBrand['url'] === $brandDefaults['url']
        && $partnerBrand['fonts'] === []
        && $partnerBrand['help_url'] === '',
    'brand: an override replaces the members it names, may empty fonts, and omits default Spacefast help_url'
);
check(
    _stattic_brand_resolve('{"fonts":[{"url":"https://partner.example/f.woff2","family":"Sans","weight":"400","preload":true},{"family":"broken"}]}')['fonts']
        === [['url' => 'https://partner.example/f.woff2', 'family' => 'Sans', 'weight' => '400', 'preload' => true]],
    'brand: a font entry missing a member is dropped rather than emitted half-formed'
);
foreach (['', 'not json', '[]', 'null', '{}', '{"name":null,"url":"   ","helpUrl":""}'] as $brokenDocument) {
    check(
        _stattic_brand_resolve($brokenDocument) === $brandDefaults,
        "brand: a broken or blanked document falls back instead of unbranding the pages ({$brokenDocument})"
    );
}

// The runner mints its own problem documents, so an override has to reach the
// subprocess — and its absence must not invent an environment entry.
check(
    !array_key_exists('SPACEFAST_BRAND_JSON', _stattic_zero_runner_base_env()),
    'brand: an unconfigured site forwards no brand document to the runner'
);
$previousBrandDocument = getenv('SPACEFAST_BRAND_JSON');
putenv('SPACEFAST_BRAND_JSON={"name":"Partner Cloud"}');
check(
    (_stattic_zero_runner_base_env()['SPACEFAST_BRAND_JSON'] ?? null) === '{"name":"Partner Cloud"}',
    'brand: a configured document reaches the Zero runner subprocess verbatim'
);
if (is_string($previousBrandDocument)) {
    putenv('SPACEFAST_BRAND_JSON=' . $previousBrandDocument);
} else {
    putenv('SPACEFAST_BRAND_JSON');
}

// --- Platform error page help URL: fail-closed public host & white-label brand ---
require_once __DIR__ . '/../engine/shared/errors.php';
$previousHttpHost = $_SERVER['HTTP_HOST'] ?? null;
$previousPageServing = $GLOBALS['SPACEFAST_PAGE_SERVING'] ?? null;
$_SERVER['HTTP_HOST'] = 'secret-space.space.fast';
$GLOBALS['SPACEFAST_PAGE_SERVING'] = null;

// Host disclosure is decoupled from cacheability (`private => false` alone never discloses the hostname).
check(
    _stattic_page_allows_host_in_help_url('proxy-error', ['status' => 502]) === false,
    'errors: omitted allow_host_in_help_url fails closed and never assumes public'
);
check(
    _stattic_page_allows_host_in_help_url('suspended', ['status' => 402, 'private' => false]) === false,
    'errors: cacheable tombstone (private => false) without allow_host_in_help_url never discloses hostname'
);
check(
    _stattic_page_allows_host_in_help_url('method-not-allowed', ['status' => 405, 'private' => false]) === false,
    'errors: host-level 405 without allow_host_in_help_url fails closed even when private => false'
);
check(
    _stattic_page_allows_host_in_help_url('stats-privacy', ['status' => 200]) === false,
    'errors: stats-privacy without allow_host_in_help_url fails closed'
);
check(
    _stattic_page_allows_host_in_help_url('stats-privacy', ['status' => 200, 'private' => true, 'allow_host_in_help_url' => true]) === false,
    'errors: private stats-privacy page omits hostname even if allow_host_in_help_url is set'
);
check(
    _stattic_page_allows_host_in_help_url('stats-privacy', ['status' => 200, 'private' => false, 'allow_host_in_help_url' => true]) === true,
    'errors: explicitly public stats-privacy page with allow_host_in_help_url allows hostname'
);
check(
    _stattic_page_allows_host_in_help_url('404', ['status' => 404, 'private' => false, 'allow_host_in_help_url' => true]) === true,
    'errors: explicitly public 404 page with allow_host_in_help_url allows hostname'
);
// _stattic_access_private_cache_flag(true) is a one-way sticky latch for the
// rest of the PHP process, so probe it in its own process.
$privateCacheFlagProbe = <<<'PHP'
require_once $argv[1];
$_SERVER['HTTP_HOST'] = 'secret-space.space.fast';
$GLOBALS['SPACEFAST_PAGE_SERVING'] = null;
_stattic_access_private_cache_flag(true);
$isPublic = _stattic_page_allows_host_in_help_url('proxy-error', ['status' => 502, 'private' => false, 'allow_host_in_help_url' => true]);
$helpUrl = _stattic_platform_page_help_url('proxy-error', 'proxy_error', true);
echo json_encode(['public' => $isPublic, 'helpUrl' => $helpUrl], JSON_THROW_ON_ERROR);
PHP;
$privateCacheProbeOutput = [];
$privateCacheProbeStatus = 0;
exec(
    escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($privateCacheFlagProbe) . ' '
        . escapeshellarg(__DIR__ . '/../engine/shared/errors.php') . ' 2>&1',
    $privateCacheProbeOutput,
    $privateCacheProbeStatus
);
$privateCacheProbeResult = json_decode(trim(implode("\n", $privateCacheProbeOutput)), true);
check(
    $privateCacheProbeStatus === 0
        && is_array($privateCacheProbeResult)
        && ($privateCacheProbeResult['public'] ?? null) === false
        && ($privateCacheProbeResult['helpUrl'] ?? null) === 'https://my.spacefast.com/feedback?errorCode=proxy_error'
        && !str_contains((string) ($privateCacheProbeResult['helpUrl'] ?? ''), 'secret-space.space.fast'),
    'errors: private cache flag overrides allow_host_in_help_url and omits Space hostname'
);

$omittedHelpUrl = _stattic_platform_page_help_url('proxy-error', 'proxy_error');
check(
    $omittedHelpUrl === 'https://my.spacefast.com/feedback?errorCode=proxy_error'
        && !str_contains($omittedHelpUrl, 'secret-space.space.fast'),
    'errors: default help URL omits hostname unless positively public'
);
$publicHelpUrl = _stattic_platform_page_help_url('404', 'not_found', true);
check(
    $publicHelpUrl === 'https://my.spacefast.com/feedback?errorCode=not_found&url=https%3A%2F%2Fsecret-space.space.fast',
    'errors: positively public first-party Space error page carries errorCode and host url'
);
$firstParty404Html = _stattic_platform_page_html('404', 'Not Found', '', '', 'not_found', true);
check(
    str_contains($firstParty404Html, '<a class="sf-help" href="https://my.spacefast.com/feedback?errorCode=not_found&amp;url=https%3A%2F%2Fsecret-space.space.fast" rel="noreferrer">Need help?</a>'),
    'errors: built-in help anchor sets rel="noreferrer"'
);
$publicStatsHelpUrl = _stattic_platform_page_help_url('stats-privacy', 'stats_privacy', true);
check(
    $publicStatsHelpUrl === 'https://my.spacefast.com/feedback?errorCode=stats_privacy&url=https%3A%2F%2Fsecret-space.space.fast',
    'errors: positively public stats-privacy page carries host url'
);
$privateStatsHelpUrl = _stattic_platform_page_help_url('stats-privacy', 'stats_privacy', false);
check(
    $privateStatsHelpUrl === 'https://my.spacefast.com/feedback?errorCode=stats_privacy'
        && !str_contains($privateStatsHelpUrl, 'secret-space.space.fast'),
    'errors: private stats-privacy page omits host url'
);

// White-label partner with no support URL omits the footer help link completely.
$nameOnlyPartnerServing = [
    'brand' => [
        'name' => 'Beta Partner',
        'fonts' => [],
    ],
];
$nullHelpPartnerServing = [
    'brand' => [
        'name' => 'Beta Partner',
        'helpUrl' => null,
        'fonts' => [],
    ],
];
foreach ([$nameOnlyPartnerServing, $nullHelpPartnerServing] as $servingVariant) {
    check(
        _stattic_brand($servingVariant)['help_url'] === ''
            && _stattic_platform_page_help_url('404', 'not_found', true, $servingVariant) === '',
        'brand: white-label partner without supportUrl has empty help_url instead of inheriting Spacefast'
    );
    $partnerHtml = _stattic_platform_page_html('404', 'Not Found', '', '', 'not_found', true, $servingVariant);
    check(
        !str_contains($partnerHtml, 'class="sf-help"')
            && !str_contains($partnerHtml, 'Need help?')
            && !str_contains($partnerHtml, 'my.spacefast.com/feedback'),
        'errors: white-label partner without supportUrl omits footer Need help? link'
    );
}

// Box-level partner brand with explicit helpUrl: null also omits the help link.
$boxNullHelpBrand = _stattic_brand_resolve('{"name":"Box Partner","helpUrl":null,"fonts":[]}');
check(
    $boxNullHelpBrand['help_url'] === '',
    'brand: box-level SPACEFAST_BRAND_JSON with helpUrl: null omits help_url'
);

// Valid box-level partner brand without helpUrl omits Spacefast's feedback URL,
// while explicit helpUrl and invalid JSON keep their respective behaviors.
$previousBoxBrandEnv = getenv('SPACEFAST_BRAND_JSON');
putenv('SPACEFAST_BRAND_JSON={"name":"Box Partner"}');
check(
    _stattic_brand()['help_url'] === ''
        && _stattic_platform_page_help_url('404', 'not_found', true) === ''
        && !str_contains(_stattic_platform_page_html('404', 'Not Found', '', '', 'not_found', true), 'Need help?'),
    'brand: box-level SPACEFAST_BRAND_JSON partner without helpUrl omits Spacefast feedback link'
);
putenv('SPACEFAST_BRAND_JSON={"name":"Box Partner","helpUrl":"https://box-partner.example/support"}');
check(
    _stattic_brand()['help_url'] === 'https://box-partner.example/support'
        && _stattic_platform_page_help_url('404', 'not_found', true) === 'https://box-partner.example/support',
    'brand: box-level SPACEFAST_BRAND_JSON partner with explicit helpUrl preserves it'
);
putenv('SPACEFAST_BRAND_JSON=not json');
check(
    _stattic_brand()['help_url'] === $brandDefaults['help_url'],
    'brand: invalid box-level SPACEFAST_BRAND_JSON falls back to compiled-in defaults'
);
// Unicode White_Space (such as U+00A0) is trimmed identically to Rust's str::trim().
$nbspBrand = _stattic_brand_resolve('{"name":"\u00A0"}');
check(
    $nbspBrand === $brandDefaults
        && $nbspBrand['name'] === $brandDefaults['name']
        && $nbspBrand['help_url'] === $brandDefaults['help_url']
        && !_stattic_box_brand_is_partner('{"name":"\u00A0"}'),
    'brand: U+00A0-only brand name falls back to Spacefast defaults matching Rust'
);
$nbspTrimmedPartner = _stattic_brand_resolve('{"name":"\u00A0Box Partner\u00A0"}');
check(
    $nbspTrimmedPartner['name'] === 'Box Partner' && $nbspTrimmedPartner['help_url'] === '',
    'brand: U+00A0 padding around partner name is trimmed identically to Rust'
);
if (is_string($previousBoxBrandEnv)) {
    putenv('SPACEFAST_BRAND_JSON=' . $previousBoxBrandEnv);
} else {
    putenv('SPACEFAST_BRAND_JSON');
}

// White-label partner with explicit supportUrl (custom or Spacefast's URL) preserves it verbatim.
$customHelpPartnerServing = [
    'brand' => [
        'name' => 'Acme Cloud',
        'helpUrl' => 'https://acme.example/support',
        'fonts' => [],
    ],
];
$spacefastUrlPartnerServing = [
    'brand' => [
        'name' => 'Partner With Explicit Spacefast Support',
        'helpUrl' => 'https://my.spacefast.com/feedback',
        'fonts' => [],
    ],
];
check(
    _stattic_platform_page_help_url('404', 'not_found', true, $customHelpPartnerServing) === 'https://acme.example/support'
        && str_contains(
            _stattic_platform_page_html('404', 'Not Found', '', '', 'not_found', true, $customHelpPartnerServing),
            'href="https://acme.example/support"'
        ),
    'errors: white-label partner with explicit custom supportUrl preserves it verbatim'
);
check(
    _stattic_platform_page_help_url('404', 'not_found', true, $spacefastUrlPartnerServing) === 'https://my.spacefast.com/feedback'
        && str_contains(
            _stattic_platform_page_html('404', 'Not Found', '', '', 'not_found', true, $spacefastUrlPartnerServing),
            'href="https://my.spacefast.com/feedback"'
        ),
    'errors: white-label partner with explicit Spacefast supportUrl preserves it verbatim'
);

if ($previousHttpHost === null) {
    unset($_SERVER['HTTP_HOST']);
} else {
    $_SERVER['HTTP_HOST'] = $previousHttpHost;
}
$GLOBALS['SPACEFAST_PAGE_SERVING'] = $previousPageServing;

$trustedProviderEnv = _stattic_zero_runner_base_env([
    'variableValues' => ['DATABASE_URL' => 'mysql://provider.internal/app'],
    'databaseUrlSource' => 'provider',
]);
check(
    _stattic_egress_host_allowed('api.spacefast.com', 443, STATTIC_EGRESS_SCOPE_OPEN)
        && !_stattic_egress_host_allowed('api.spacefast.com', 443, STATTIC_EGRESS_SCOPE_TRUSTED)
        && !array_key_exists('SPACEFAST_ZERO_INTERNAL_HOSTS', $trustedProviderEnv),
    'tenant fetch: a claimed Space reaches the authenticated public API without widening anonymous egress'
);
check(
    ($trustedProviderEnv['SPACEFAST_ZERO_DATABASE_URL'] ?? null) === 'mysql://provider.internal/app'
        && ($trustedProviderEnv['SPACEFAST_ZERO_DATABASE_URL_SOURCE'] ?? null) === 'provider',
    'db egress: trusted provider provenance preserves an internal provider URL'
);

$applicationEnv = _stattic_zero_runner_base_env([
    'variableValues' => ['DATABASE_URL' => 'mysql://8.8.8.8/app'],
    'databaseUrlSource' => 'untrusted',
]);
check(
    ($applicationEnv['SPACEFAST_ZERO_DATABASE_URL_SOURCE'] ?? null) === 'application',
    'db egress: an unrecognized source cannot select provider authority'
);

$mysqlDeadlinePin = _stattic_db_broker_session_pin(30_000, '8.4.6');
check(
    str_ends_with($mysqlDeadlinePin, ', SESSION max_execution_time = 30000'),
    'db deadline: MySQL receives its millisecond session timeout'
);
$mariaDbDeadlinePin = _stattic_db_broker_session_pin(1_250, '11.8.9-MariaDB-ubu2404');
check(
    str_ends_with($mariaDbDeadlinePin, ', SESSION max_statement_time = 1.250'),
    'db deadline: MariaDB receives its second-based session timeout'
);

// --- Canonical storage byte sink ----------------------------------------------------

$sinkPath = sys_get_temp_dir() . '/spacefast-stream-sink-' . bin2hex(random_bytes(8));
$sink = _stattic_runtime_stream_sink_open($sinkPath, 11, 5);
check(is_object($sink), 'stream sink opens a fresh staging file');
if (is_object($sink)) {
    check(_stattic_runtime_stream_sink_write($sink, 'hello ') === 6, 'stream sink accepts first chunk');
    check(_stattic_runtime_stream_sink_write($sink, 'world') === 5, 'stream sink accepts second chunk');
    $streamed = _stattic_runtime_stream_sink_finish($sink);
    check(($streamed['ok'] ?? false) === true, 'stream sink finishes successfully');
    check(($streamed['size'] ?? null) === 11, 'stream sink records exact byte size');
    check(($streamed['prefix'] ?? null) === 'hello', 'stream sink captures only the requested prefix');
    check(($streamed['sha256'] ?? null) === hash('sha256', 'hello world'), 'stream sink computes canonical sha256');
    check(file_get_contents($sinkPath) === 'hello world', 'stream sink writes the exact bytes');
    @unlink($sinkPath);
}

$overflowPath = sys_get_temp_dir() . '/spacefast-stream-overflow-' . bin2hex(random_bytes(8));
$overflowSink = _stattic_runtime_stream_sink_open($overflowPath, 3);
check(is_object($overflowSink), 'bounded stream sink opens');
if (is_object($overflowSink)) {
    check(_stattic_runtime_stream_sink_write($overflowSink, 'four') === false, 'bounded stream sink rejects overflow');
    $overflow = _stattic_runtime_stream_sink_finish($overflowSink);
    check(($overflow['reason'] ?? null) === 'too_large', 'bounded stream sink reports overflow reason');
    check(!file_exists($overflowPath), 'failed stream sink removes partial staging bytes');
}

// ---------------------------------------------------------------------------------------
// Zero database dump: which tables it may address and the SQL it issues. Rows
// need a live MySQL (runtime/tests/zero-db-dump.test.ts); what is reachable is
// decided from the version's own compiled artifacts, right here.

$dumpRoot = realpath(sys_get_temp_dir()) . '/sf-zero-dump-' . bin2hex(random_bytes(6));
mkdir($dumpRoot . '/zero/runs', 0o777, true);
mkdir($dumpRoot . '/zero/endpoints', 0o777, true);

$dumpRunArtifact = static function (array $tables): array {
    return [
        'format' => 'stattic.zero.run.v1',
        'runId' => 'query_notes',
        'kind' => 'run',
        'db' => ['schemaHash' => 'sha256:' . str_repeat('b', 64), 'migrationOperations' => [], 'tables' => $tables],
    ];
};
file_put_contents($dumpRoot . '/zero/runs-index.json', json_encode([
    'format' => 'stattic.zero.runs-index.v1',
    'artifact_kind' => 'zero_runs_index',
    'runs' => [
        'query_notes' => 'zero/runs/query_notes.json',
        // Entries not resolving to a compiled run artifact inside the version
        // contribute nothing: a dump never follows a path out.
        'query_escape' => '../../../../etc/passwd',
        'query_absent' => 'zero/runs/gone.json',
    ],
], JSON_UNESCAPED_SLASHES));
file_put_contents($dumpRoot . '/zero/runs/query_notes.json', json_encode($dumpRunArtifact([
    'notes' => [
        'name' => 'notes',
        'physicalName' => 'sf_spc_zero_dump_notes_a7a32efcd0',
        'primaryKey' => 'id',
        'columns' => [
            'id' => ['physicalName' => 'note_id'],
            'createdAt' => ['physicalName' => 'note_created_at'],
            'title' => ['physicalName' => 'note_title'],
        ],
    ],
    // A logical name outside the contract's identifier shape: no caller could
    // ask for it, so it is dropped rather than reported.
    'not a name' => ['physicalName' => 'sf_spc_zero_dump_other_9ffe45e7b3'],
]), JSON_UNESCAPED_SLASHES));
file_put_contents($dumpRoot . '/zero/endpoints-index.json', json_encode([
    'format' => 'stattic.zero.endpoints-index.v1',
    'artifact_kind' => 'zero_endpoints_index',
    'endpoints' => ['GET /api/todos' => 'zero/endpoints/get_api_todos.json'],
], JSON_UNESCAPED_SLASHES));
file_put_contents($dumpRoot . '/zero/endpoints/get_api_todos.json', json_encode([
    'format' => 'stattic.zero.endpoint.v1',
    'endpointId' => 'GET /api/todos',
    'kind' => 'endpoint',
    // A capsule whose endpoint declares no primary key it can resolve.
    'db' => ['schemaHash' => 'sha256:placeholder', 'tables' => ['todos' => ['physicalName' => 'sf_spc_zero_dump_todos_b305997783']]],
], JSON_UNESCAPED_SLASHES));

$dumpArtifacts = _stattic_zero_db_program_artifacts($dumpRoot);
check(count($dumpArtifacts) === 2, 'zero dump: reads every compiled program artifact of the version');
$dumpScoped = _stattic_zero_db_scoped_tables('spc_zero_dump', $dumpArtifacts);
$dumpTables = $dumpScoped['tables'];
check(array_keys($dumpTables) === ['notes', 'todos'], 'zero dump: only well-formed declared tables are addressable');
check($dumpScoped['unscoped'] === [], 'zero dump: a capsule scoped to this space reports nothing out of scope');
check(($dumpTables['notes']['physical'] ?? null) === 'sf_spc_zero_dump_notes_a7a32efcd0', 'zero dump: table maps to its scoped physical name');
check(($dumpTables['notes']['orderBy'] ?? null) === 'note_id', 'zero dump: orders by the declared primary key column');
check(($dumpTables['notes']['createdAt'] ?? null) === 'note_created_at', 'zero export: maps the managed creation column to its legacy physical name');
check(($dumpTables['notes']['id'] ?? null) === 'note_id', 'zero export: maps the managed id column to its legacy physical name');
check($dumpTables['todos']['orderBy'] === null, 'zero dump: no declared primary key means no ORDER BY');

check(
    _stattic_zero_db_dump_operation($dumpTables['notes'], 25)
        === '{"sql":"SELECT * FROM `sf_spc_zero_dump_notes_a7a32efcd0` ORDER BY `note_id` LIMIT 25"}',
    'zero dump: issues a bounded, ordered read of the scoped table'
);
check(
    _stattic_zero_db_dump_operation($dumpTables['todos'], 1)
        === '{"sql":"SELECT * FROM `sf_spc_zero_dump_todos_b305997783` LIMIT 1"}',
    'zero dump: issues a bounded read without an order it cannot resolve'
);
check(
    _stattic_zero_db_count_operation($dumpTables['notes'])
        === '{"sql":"SELECT COUNT(*) AS `row_count` FROM `sf_spc_zero_dump_notes_a7a32efcd0`"}',
    'zero dump: counts the scoped table exactly'
);
check(_stattic_zero_db_count_value([['row_count' => 3]]) === 3, 'zero dump: reads a native integer count');
check(_stattic_zero_db_count_value([['row_count' => '1203']]) === 1203, 'zero dump: reads a decimal-text count');
check(_stattic_zero_db_count_value([]) === null, 'zero dump: no count row is a failed count, not zero');
check(
    _stattic_zero_db_estimate_operation(['notes' => $dumpTables['notes'], 'todos' => $dumpTables['todos']])
        === '{"sql":"SELECT TABLE_NAME AS `table_name`, TABLE_ROWS AS `table_rows` FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)","params":["sf_spc_zero_dump_notes_a7a32efcd0","sf_spc_zero_dump_todos_b305997783"]}',
    'zero dump: reads every scoped table\'s estimate in one statement, names as parameters'
);
check(
    _stattic_zero_db_needs_exact_count(null) && _stattic_zero_db_needs_exact_count(49999) && !_stattic_zero_db_needs_exact_count(50000),
    'zero dump: counts exactly below the estimate threshold, or when there is no estimate'
);
check(_stattic_zero_db_row_total(12, 9) === [12, true], 'zero dump: an exact count wins over the estimate');
check(_stattic_zero_db_row_total(null, 1200000) === [1200000, false], 'zero dump: without a count a large estimate stands in, marked');
check(_stattic_zero_db_row_total(null, 0) === [null, true], 'zero dump: a small estimate never stands in for a count that did not finish');
check(_stattic_zero_db_row_total(null, null) === [null, true], 'zero dump: with neither the total is unknown');
check(
    _stattic_zero_db_export_operation($dumpTables['notes'], 2, ['createdAt' => '2026-01-01T00:00:00.000Z', 'id' => '7'])
        === '{"sql":"SELECT * FROM `sf_spc_zero_dump_notes_a7a32efcd0` WHERE (`note_created_at` > ? OR (`note_created_at` = ? AND `note_id` > ?)) ORDER BY `note_created_at` ASC, `note_id` ASC LIMIT 3","params":["2026-01-01T00:00:00.000Z","2026-01-01T00:00:00.000Z","7"]}',
    'zero export: keysets over declared legacy physical columns'
);

$persistedOnly = _stattic_zero_db_scoped_tables('spc_zero_dump', [], [
    'artifact' => [
        'server' => [
            'schema' => [
                'notes' => ['name' => 'notes', 'columns' => [], 'indexes' => []],
            ],
        ],
    ],
]);
check(array_keys($persistedOnly['tables']) === ['notes'], 'zero export: persisted capsule schema inventories a table with no programs');
check(
    ($persistedOnly['tables']['notes']['physical'] ?? null) === 'sf_spc_zero_dump_notes_a7a32efcd0',
    'zero export: persisted-only inventory derives the scoped physical table name'
);

// --- The scoping rule itself: what a physical name has to be to be addressed.
//
// The expected names come from apps/control-plane/src/legacy/zero-0.8/db-scope.ts for the
// same inputs, so these assertions are a parity pin, not a restatement of the PHP.
check(
    _stattic_zero_db_expected_physical_name('spc_zero_dump', 'notes') === 'sf_spc_zero_dump_notes_a7a32efcd0',
    'zero dump: derives the control plane\'s scoped physical name'
);
check(
    _stattic_zero_db_expected_physical_name('spc_ZERO-Dump!!', 'Notes') === 'sf_spc_zero_dump_notes_c100dd526d',
    'zero dump: normalizes case and punctuation the way the control plane does'
);
check(
    _stattic_zero_db_expected_physical_name('spc_zero_dump', str_repeat('a', 80))
        === 'sf_spc_zero_dump_' . str_repeat('a', 36) . '_97b7ed23b4',
    'zero dump: truncates a long name to 64 characters, digest intact'
);
check(
    _stattic_zero_db_expected_physical_name('spc_other_space', 'notes') === 'sf_spc_other_space_notes_8d8f76bb72',
    'zero dump: another space derives a different name for the same table'
);

// Every name outside the capsule's table set (a WordPress core table, another
// Space's scoped table, a crafted fragment, or a mismatched digest) is reported
// out of scope before any connection exists.
$dumpForeign = [[
    'format' => 'stattic.zero.run.v1',
    'db' => ['tables' => [
        'wp_users' => ['physicalName' => 'wp_users'],
        'neighbour' => ['physicalName' => 'sf_spc_other_space_notes_8d8f76bb72'],
        'crafted' => ['physicalName' => 'notes` UNION SELECT * FROM wp_users -- '],
        'notes' => ['physicalName' => 'sf_spc_zero_dump_notes_0000000000'],
    ]],
]];
$dumpForeignScoped = _stattic_zero_db_scoped_tables('spc_zero_dump', $dumpForeign);
check($dumpForeignScoped['tables'] === [], 'zero dump: no out-of-scope name is addressable');
check(
    $dumpForeignScoped['unscoped'] === ['crafted', 'neighbour', 'notes', 'wp_users'],
    'zero dump: every out-of-scope name is reported'
);

foreach ([['', 25], ['0', 0], ['abc', 25], ['-5', 25], ['7', 7], ['100', 100], ['5000', 100]] as [$raw, $expected]) {
    $_GET = $raw === '' ? [] : ['limit' => $raw];
    check(_stattic_zero_db_dump_limit() === $expected, "zero dump: limit '{$raw}' resolves to {$expected}");
}
$_GET = [];

// The digest travels in a typed contract field, so a placeholder that is not a
// sha256 is reported absent rather than passed on to fail the caller's parse.
check(
    _stattic_zero_db_dump_schema_hash(['migrations' => ['schemaHash' => 'sha256:' . str_repeat('a', 64)]], $dumpArtifacts)
        === 'sha256:' . str_repeat('a', 64),
    'zero dump: reports the migration plan schema hash'
);
check(
    _stattic_zero_db_dump_schema_hash(['migrations' => ['schemaHash' => 'sha256:broker']], $dumpArtifacts)
        === 'sha256:' . str_repeat('b', 64),
    'zero dump: falls back to the compiled schema hash when the plan carries none it can report'
);
check(_stattic_zero_db_dump_schema_hash([], []) === null, 'zero dump: a version with no schema reports none');

array_map('unlink', glob($dumpRoot . '/zero/runs/*') ?: []);
array_map('unlink', glob($dumpRoot . '/zero/endpoints/*') ?: []);
array_map('unlink', glob($dumpRoot . '/zero/*.json') ?: []);
@rmdir($dumpRoot . '/zero/runs');
@rmdir($dumpRoot . '/zero/endpoints');
@rmdir($dumpRoot . '/zero');
@rmdir($dumpRoot);

// --- wp.cloud server-file offload ------------------------------------------------------

require_once __DIR__ . '/../engine/shared/server-file.php';

$serverFileRoot = sys_get_temp_dir() . '/stattic-server-file-' . getmypid();
@mkdir($serverFileRoot . '/spaces/space one/files', 0700, true);
@mkdir($serverFileRoot . '/runtime', 0700, true);
file_put_contents($serverFileRoot . '/spaces/space one/files/a b.bin', 'x');
file_put_contents($serverFileRoot . '/runtime/index.php', '<?php');
$serverFile = $serverFileRoot . '/spaces/space one/files/a b.bin';
// Nginx drops Origin-Agent-Cluster and Permissions-Policy across X-Accel, so a
// scriptable document must never be handed off, whatever its compiled lane.
foreach (['text/html; charset=utf-8', 'TEXT/HTML', 'image/svg+xml', 'application/xhtml+xml', 'text/xml', 'application/xml'] as $documentType) {
    check(
        _stattic_server_file_handoff_uri($serverFile, $serverFileRoot, ['Content-Type' => $documentType], 'fpm-fcgi') === null,
        'server file: documents stay on the PHP lane: ' . $documentType
    );
}
foreach (['image/png', 'text/css', 'application/javascript', 'application/json'] as $assetType) {
    check(
        _stattic_server_file_handoff_uri($serverFile, $serverFileRoot, ['content-type' => $assetType], 'fpm-fcgi') !== null,
        'server file: assets keep X-Accel: ' . $assetType
    );
}
check(
    _stattic_server_file_handoff_uri($serverFile, $serverFileRoot, ['content-type' => 'image/png'], 'cli-server') === null,
    'server file: only FPM hands off to Nginx'
);
check(
    _stattic_server_file_uri($serverFileRoot . '/spaces/space one/files/a b.bin', $serverFileRoot)
        === '/.stattic/storage/spaces/space%20one/files/a%20b.bin',
    'server file: maps a confined storage file to the fixed provider URI'
);
check(
    _stattic_server_file_uri($serverFileRoot . '/spaces/space one/../../etc/passwd', $serverFileRoot) === null,
    'server file: rejects paths outside the private root'
);
check(
    _stattic_server_file_uri($serverFileRoot . '/spaces/space one/files/missing.bin', $serverFileRoot) === null,
    'server file: rejects missing files'
);
check(
    _stattic_server_file_uri($serverFileRoot . '/runtime/index.php', $serverFileRoot) === null,
    'server file: rejects PHP-like storage paths'
);
check(
    _stattic_server_file_uri($serverFileRoot . '/spaces', $serverFileRoot) === null,
    'server file: rejects a directory target'
);
@unlink($serverFileRoot . '/spaces/space one/files/a b.bin');
@unlink($serverFileRoot . '/runtime/index.php');
@rmdir($serverFileRoot . '/spaces/space one/files');
@rmdir($serverFileRoot . '/spaces/space one');
@rmdir($serverFileRoot . '/spaces');
@rmdir($serverFileRoot . '/runtime');
@rmdir($serverFileRoot);

// --- DB broker value encoding -------------------------------------------------------

// These are the exact strings serde_json 1.0.151 prints for the same doubles,
// captured from the encoder db.rs feeds. PHP agrees on the shortest
// round-tripping digits but not the layout (it prints 1.0 as `1`, -0.0 as `-0`
// and 1e25 as `1.0e+25`), so the reformatter is pinned here.
foreach ([
    ['0.0', 0.0],
    ['-0.0', -0.0],
    ['1.0', 1.0],
    ['100.0', 100.0],
    ['0.1', 0.1],
    ['1.5', 1.5],
    ['0.30000000000000004', 0.30000000000000004],
    ['1000000000000000.0', 1e15],
    ['1e+16', 1e16],
    ['1e+21', 1e21],
    ['1e+25', 1e25],
    ['0.0001', 1e-4],
    ['0.00001', 1e-5],
    ['1e-6', 1e-6],
    ['1e-7', 1e-7],
    ['1.7976931348623157e+308', 1.7976931348623157e308],
    ['5e-324', 5e-324],
    ['2.2250738585072014e-308', 2.2250738585072014e-308],
    ['-1.25e-9', -1.25e-9],
    ['1234567890.12345', 1234567890.12345],
    ['9007199254740992.0', 9007199254740992.0],
    ['0.10000000149011612', 0.10000000149011612],
    ['3.4028234663852886e+38', 3.4028234663852886e38],
] as [$expected, $value]) {
    $actual = _stattic_db_broker_float_literal($value);
    check($actual === $expected, "db broker float: {$expected} (got {$actual})");
}
// serde_json cannot hold a non-finite float and writes null in its place.
check(_stattic_db_broker_float_literal(INF) === 'null', 'db broker float: infinity becomes null');
check(_stattic_db_broker_float_literal(NAN) === 'null', 'db broker float: NaN becomes null');

// mysqlnd renders only the fractional digits a column declares; the wire value
// always carries six, which is what db.rs formats.
foreach ([
    ['2024-01-15', '2024-01-15T00:00:00.000000Z'],
    ['2024-01-15 10:20:30', '2024-01-15T10:20:30.000000Z'],
    ['2024-01-15 10:20:30.123456', '2024-01-15T10:20:30.123456Z'],
    ['2024-01-15 10:20:30.500', '2024-01-15T10:20:30.500000Z'],
    ['0000-00-00', '0000-00-00T00:00:00.000000Z'],
] as [$input, $expected]) {
    check(_stattic_db_broker_datetime($input) === $expected, "db broker datetime: {$input}");
}

// MySQL sends TIME as days plus an hour remainder; mysqlnd flattens it to total
// hours, and db.rs prints the split form.
foreach ([
    ['10:20:30.123456', '0 10:20:30.123456'],
    ['10:20:30', '0 10:20:30.000000'],
    ['100:20:30', '4 04:20:30.000000'],
    ['-00:00:01', '-0 00:00:01.000000'],
    ['-100:20:30', '-4 04:20:30.000000'],
] as [$input, $expected]) {
    check(_stattic_db_broker_time($input) === $expected, "db broker time: {$input}");
}

// Bytes become a string when valid UTF-8 and standard base64 when not, matching
// db.rs's String::from_utf8 fallback.
check(_stattic_db_broker_bytes_json('abc') === '"abc"', 'db broker bytes: ascii stays a string');
check(_stattic_db_broker_bytes_json('') === '""', 'db broker bytes: empty stays a string');
check(_stattic_db_broker_bytes_json("\0") === '"\u0000"', 'db broker bytes: NUL is a valid UTF-8 string');
check(_stattic_db_broker_bytes_json("h\xc3\xa9llo") === "\"h\xc3\xa9llo\"", 'db broker bytes: UTF-8 passes through raw');
check(_stattic_db_broker_bytes_json("\xff") === '"/w=="', 'db broker bytes: invalid UTF-8 becomes base64');
check(_stattic_db_broker_bytes_json("\xc3\x28") === '"wyg="', 'db broker bytes: truncated sequence becomes base64');

// BIT(M) arrives from mysqlnd as an integer; db.rs sees the ceil(M/8) wire
// bytes, so they are rebuilt before encoding.
check(_stattic_db_broker_bit_bytes(1, 1) === "\x01", 'db broker bit: BIT(1)');
check(_stattic_db_broker_bit_bytes(255, 8) === "\xff", 'db broker bit: BIT(8)');
check(_stattic_db_broker_bit_bytes(65537, 17) === "\x01\x00\x01", 'db broker bit: BIT(17)');
check(
    _stattic_db_broker_bit_bytes('18446744073709551615', 64) === str_repeat("\xff", 8),
    'db broker bit: BIT(64) delivered as digits'
);

// Authorization follows the SQL, never the caller's result-shape hint. The rows
// mirror db.rs `statement_authorization_tests`: a row diverging between the
// engines is a grant that means something different per broker.
foreach ([
    'SELECT 1',
    "/* ordinary comment */ -- another comment\n SHOW TABLES",
    'DESCRIBE notes',
    'EXPLAIN SELECT * FROM notes',
] as $sql) {
    check(!_stattic_db_broker_statement_is_mutation($sql), "db broker grant: read: {$sql}");
}
foreach ([
    "INSERT INTO notes (body) VALUES ('write')",
    'WITH note AS (SELECT 1) SELECT * FROM note',
    '/*!50000 DELETE FROM notes */',
    'EXPLAIN ANALYZE SELECT * FROM notes',
    "SELECT 1 INTO OUTFILE '/tmp/notes'",
    "--not-a-comment\nSELECT 1",
] as $sql) {
    check(_stattic_db_broker_statement_is_mutation($sql), "db broker grant: mutation: {$sql}");
}

// mysqli reports "no rows" as -1 where the wire carried u64::MAX.
check(_stattic_db_broker_unsigned_literal(-1) === '18446744073709551615', 'db broker u64: -1 is u64::MAX');
check(_stattic_db_broker_unsigned_literal(0) === '0', 'db broker u64: zero');
check(_stattic_db_broker_unsigned_literal(42) === '42', 'db broker u64: small value');
check(
    _stattic_db_broker_unsigned_literal('18446744073709551615') === '18446744073709551615',
    'db broker u64: digits pass through'
);

// PHP's own trim() eats NUL, which is the one byte the SQL guard exists to
// catch; Rust's str::trim does not.
check(_stattic_db_broker_trim('  SELECT 1  ') === 'SELECT 1', 'db broker trim: ascii whitespace');
check(_stattic_db_broker_trim("SELECT 1\0") === "SELECT 1\0", 'db broker trim: a trailing NUL survives');
check(
    _stattic_db_broker_trim("\xc2\xa0SELECT 1\xe2\x80\xa8") === 'SELECT 1',
    'db broker trim: Unicode whitespace'
);

// The envelopes are assembled as text, so key order is pinned to the sort
// serde_json's BTreeMap-backed maps produce.
check(
    _stattic_db_broker_execute('not json')
        === '{"code":"zero_db_operation_invalid","message":"Zero DB operation could not be parsed.","ok":false}',
    'db broker envelope: error keys are sorted and ok is last'
);
check(
    _stattic_db_broker_execute(str_repeat('x', STATTIC_DB_OPERATION_MAX_BYTES + 1))
        === '{"code":"zero_db_operation_too_large","message":"Database operation is ' . (STATTIC_DB_OPERATION_MAX_BYTES + 1)
            . ' bytes; the limit is ' . STATTIC_DB_OPERATION_MAX_BYTES . '. Send fewer or smaller statements per call.","ok":false}',
    'db broker envelope: the size limit is checked before parsing'
);

// The functions purge intake normalizes paths for its request contract and
// coalescing signature; the eviction itself is always whole-host.
check(
    _stattic_runtime_purge_path_list([
        '/page?utm=a',
        '/page?utm=b#section',
        '/assets/app.css?v=2',
        'not-a-path',
        "/bad\npath",
    ]) === ['/page', '/assets/app.css'],
    'purge intake strips query and fragment before deduplication'
);

// --- Purge scope derivation ----------------------------------------------------------
//
// A content activation purges ONLY the live route's serving hostnames.
// Version-pinned hosts serve immutable bytes, so purging them would only evict
// warm copies. The full-alias sweep is owed once, on the public→private edge,
// where every alias may hold formerly-public responses.
$scopeIntent = [
    'space_id' => 'spc_scope',
    'routes' => [
        ['hostname' => 'v3--site.view.fast', 'path_prefix' => '/', 'mount' => 'strip_prefix', 'target' => ['type' => 'version', 'version_id' => 'ver_c'], 'options' => ['noindex' => true]],
        ['hostname' => 'site.view.fast', 'path_prefix' => '/', 'mount' => 'strip_prefix', 'target' => ['type' => 'route', 'route_name' => 'production'], 'options' => ['noindex' => false]],
        ['hostname' => 'v12--site.view.fast', 'path_prefix' => '/', 'mount' => 'strip_prefix', 'target' => ['type' => 'version', 'version_id' => 'ver_l'], 'options' => ['noindex' => true]],
        ['hostname' => 'custom.example', 'path_prefix' => '/', 'mount' => 'strip_prefix', 'target' => ['type' => 'route', 'route_name' => 'production'], 'options' => ['noindex' => false]],
        ['hostname' => 'ver-legacy--site.view.fast', 'path_prefix' => '/', 'mount' => 'strip_prefix', 'target' => ['type' => 'version', 'version_id' => 'ver_x'], 'options' => ['noindex' => true]],
        ['hostname' => 'www.custom.example', 'path_prefix' => '/', 'mount' => 'strip_prefix', 'target' => ['type' => 'host_redirect', 'destination' => 'https://custom.example', 'status' => 308], 'options' => ['noindex' => false]],
        ['hostname' => 'proxy.example', 'path_prefix' => '/', 'mount' => 'strip_prefix', 'target' => ['type' => 'host_proxy', 'upstream' => 'https://upstream.example'], 'options' => ['noindex' => false]],
    ],
];
$scopeRoot = realpath(sys_get_temp_dir()) . '/sf-purge-scope-' . bin2hex(random_bytes(6)) . '/.stattic/storage';
mkdir(_stattic_space_root($scopeRoot, 'spc_scope'), 0o777, true);
file_put_contents(
    _stattic_space_root($scopeRoot, 'spc_scope') . '/hostname-intent.json',
    json_encode($scopeIntent)
);
check(
    _stattic_runtime_affected_intent_hostnames($scopeRoot, 'spc_scope', 'production')
        === ['site.view.fast', 'custom.example', 'www.custom.example', 'proxy.example'],
    'activation purge scope keeps production serving hosts and never a version-pinned host'
);
check(
    _stattic_runtime_affected_intent_hostnames($scopeRoot, 'spc_scope', null, 'ver_l')
        === ['v12--site.view.fast'],
    'version-scoped derivation names only that version\'s own pinned host'
);

$scopeIntentPath = _stattic_space_root($scopeRoot, 'spc_scope') . '/hostname-intent.json';
$scopeIntentSnapshot = _stattic_runtime_read_json_strict($scopeIntentPath);
$replacementRoutes = [$scopeIntent['routes'][1]];
chmod($scopeIntentPath, 0o000);
_stattic_runtime_store_hostname_intent_from_snapshot(
    $scopeRoot,
    'spc_scope',
    $replacementRoutes,
    $scopeIntentSnapshot,
);
$storedReplacement = _stattic_runtime_read_json_strict($scopeIntentPath);
check(
    is_array($storedReplacement) && ($storedReplacement['routes'] ?? null) === $replacementRoutes,
    'activation stores hostname intent from its preflight snapshot without rereading the old document'
);

$scopePublic = ['v' => 4, 'public' => true, 'authorizationDigest' => str_repeat('a', 64)];
$scopePrivate = ['public' => false] + $scopePublic;
check(
    _stattic_runtime_exposure_needs_sweep($scopePublic, $scopePrivate)
        && _stattic_runtime_exposure_needs_sweep($scopePublic, null),
    'public→private (and public→unknown, fail-closed) triggers the access sweep'
);
check(
    !_stattic_runtime_exposure_needs_sweep($scopePrivate, $scopePublic)
        && !_stattic_runtime_exposure_needs_sweep($scopePublic, $scopePublic)
        && !_stattic_runtime_exposure_needs_sweep($scopePrivate, $scopePrivate)
        && _stattic_runtime_exposure_needs_sweep(null, $scopePrivate),
    'no other exposure transition triggers the access sweep'
);

check(
    _stattic_runtime_access_sweep_hostnames($scopeIntent, [
        'hostnames' => ['retired.example', 'custom.example'],
    ]) === [
        // Live hosts lead, version hosts newest→oldest, then the legacy shape
        // and redirect/proxy hosts, tombstones last. A tombstone duplicating a
        // served host keeps its serving-order slot.
        'site.view.fast',
        'custom.example',
        'v12--site.view.fast',
        'v3--site.view.fast',
        'ver-legacy--site.view.fast',
        'www.custom.example',
        'proxy.example',
        'retired.example',
    ],
    'access sweep covers every hostname, ordered live-first then newest→oldest'
);
check(
    _stattic_runtime_access_sweep_hostnames(null, null) === []
        && _stattic_runtime_access_sweep_hostnames(null, ['hostnames' => ['t.example']]) === ['t.example'],
    'access sweep tolerates a space with no stored intent'
);
// The disk-reading spelling. The space purge and the storage key rotation hold
// neither document, and derive the set only through this one collector.
file_put_contents(
    _stattic_space_root($scopeRoot, 'spc_scope') . '/tombstones.json',
    json_encode(['hostnames' => ['retired.example', 'site.view.fast']])
);
check(
    _stattic_runtime_space_sweep_hostnames(_stattic_space_root($scopeRoot, 'spc_scope'))
        === ['site.view.fast', 'retired.example'],
    'the disk-reading sweep spelling reads the current intent and tombstones in sweep order'
);

// Legacy tombstones.json without hostname_metadata preserves top-level reason/category
// on both add and replace via the O(1) lookup set.
file_put_contents(
    _stattic_space_root($scopeRoot, 'spc_scope') . '/tombstones.json',
    json_encode([
        'space_id' => 'spc_scope',
        'hostnames' => ['legacy-a.example', 'legacy-b.example'],
        'reason' => 'abuse',
        'category' => 'csam',
    ])
);
check(
    _stattic_runtime_store_space_tombstones($scopeRoot, 'spc_scope', ['legacy-a.example', 'new-c.example'], 'replace', null, null) === 2,
    'tombstone replace writes the requested hostname count'
);
$storedTombstones = json_decode((string) file_get_contents(_stattic_space_root($scopeRoot, 'spc_scope') . '/tombstones.json'), true);
check(
    ($storedTombstones['hostname_metadata']['legacy-a.example'] ?? null) === ['reason' => 'abuse', 'category' => 'csam']
        && ($storedTombstones['hostname_metadata']['new-c.example'] ?? null) === ['reason' => null, 'category' => null],
    'tombstone replace preserves legacy top-level metadata for retained hostnames only'
);
_stattic_job_runner_unit_rm_recursive(dirname(dirname($scopeRoot)));

// --- Version catalog + gate sidecars ------------------------------------------------
//
// A version id is written exactly once, so the catalog and the blob gate's lane
// map are derived ONCE into write-once PHP sidecars inside the version directory
// and served from opcache SHM after that. Everything a resolver may answer from
// lives in that directory (metadata.json or the sidecars), so deleting it IS the
// retirement: the next is_file probe finds nothing, a minted blob link stops
// resolving, and there is no pool cache anywhere to forget.

$catalogRoot = realpath(sys_get_temp_dir()) . '/sf-version-cache-' . bin2hex(random_bytes(6)) . '/.stattic/storage';
$catalogSpaceId = 'spc_cache_' . bin2hex(random_bytes(4));
$catalogVersionId = 'ver_cache_' . bin2hex(random_bytes(4));
$catalogVersionRoot = _stattic_version_root($catalogRoot, $catalogSpaceId, $catalogVersionId);
mkdir($catalogVersionRoot, 0o777, true);
$sourceSha = str_repeat('a', 64);
$servedSha = str_repeat('b', 64);
$variantSha = str_repeat('c', 64);
file_put_contents($catalogVersionRoot . '/metadata.json', json_encode([
    'spaceId' => $catalogSpaceId,
    'versionId' => $catalogVersionId,
    STATTIC_RUNTIME_VERSION_CATALOG_KEY => [
        'format' => STATTIC_RUNTIME_VERSION_CATALOG_FORMAT,
        'spaceId' => $catalogSpaceId,
        'versionId' => $catalogVersionId,
        'paths' => [
            'index.html' => [
                'source' => ['sha256' => $sourceSha, 'size' => 12, 'contentType' => 'text/html'],
                'served' => ['sha256' => $servedSha, 'size' => 20, 'contentType' => 'text/html'],
                'public' => true,
            ],
        ],
        'variants' => [
            'preview' => [
                'index.html' => ['sha256' => $variantSha, 'size' => 30, 'contentType' => 'text/html'],
            ],
        ],
    ],
]));

$catalog = _stattic_runtime_version_catalog($catalogRoot, $catalogSpaceId, $catalogVersionId);
$lanes = _stattic_runtime_catalog_lanes($catalog);
check(
    $lanes[STATTIC_RUNTIME_VERSION_BLOB_BASE_LANE] === [$sourceSha => 'text/html', $servedSha => 'text/html'],
    'gate lanes: the base lane holds both identities of every catalogued path'
);
check(
    $lanes['preview'] === [$variantSha => 'text/html'],
    'gate lanes: a channel lane holds that channel\'s variant objects'
);
check(
    _stattic_runtime_version_blob_mime($catalogRoot, $catalogSpaceId, $catalogVersionId, $sourceSha) === 'text/html'
        && _stattic_runtime_version_blob_mime($catalogRoot, $catalogSpaceId, $catalogVersionId, $servedSha) === 'text/html',
    'blob mime: either identity of a catalogued path resolves in the base lane'
);
check(
    _stattic_runtime_version_blob_mime($catalogRoot, $catalogSpaceId, $catalogVersionId, $variantSha, 'preview') === 'text/html'
        && _stattic_runtime_version_blob_mime($catalogRoot, $catalogSpaceId, $catalogVersionId, $variantSha) === null,
    'blob mime: a variant sha resolves only in its channel lane'
);
check(
    _stattic_runtime_version_blob_mime($catalogRoot, $catalogSpaceId, $catalogVersionId, $sourceSha, 'other') === null,
    'blob mime: a channel this version overrides nothing for resolves nothing'
);
check(
    _stattic_runtime_version_blob_mime($catalogRoot, $catalogSpaceId, 'ver_absent', $sourceSha) === null,
    'blob mime: a version with no readable catalog resolves nothing'
);
check(
    is_file($catalogVersionRoot . '/' . STATTIC_RUNTIME_VERSION_CATALOG_SIDECAR)
        && is_file($catalogVersionRoot . '/' . STATTIC_RUNTIME_VERSION_GATE_SIDECAR),
    'the first read derives both write-once sidecars beside the catalog'
);

// A version directory carrying only a gate sidecar (what a warm worker consults)
// resolves without metadata.json ever existing: warm reads never re-decode the
// catalog.
$sidecarOnlyVersion = 'ver_cache_warm_' . bin2hex(random_bytes(4));
$sidecarOnlyRoot = _stattic_version_root($catalogRoot, $catalogSpaceId, $sidecarOnlyVersion);
mkdir($sidecarOnlyRoot, 0o777, true);
check(
    _sf_php_cache_write($sidecarOnlyRoot . '/' . STATTIC_RUNTIME_VERSION_GATE_SIDECAR, [
        'spaceId' => $catalogSpaceId,
        'versionId' => $sidecarOnlyVersion,
        'lanes' => [STATTIC_RUNTIME_VERSION_BLOB_BASE_LANE => [$sourceSha => 'text/plain']],
    ]) && _stattic_runtime_version_blob_mime($catalogRoot, $catalogSpaceId, $sidecarOnlyVersion, $sourceSha) === 'text/plain',
    'a warm read answers from the gate sidecar alone'
);

// Identity is validated from the payload, never assumed from the path.
$mismatchVersion = 'ver_cache_mismatch_' . bin2hex(random_bytes(4));
$mismatchRoot = _stattic_version_root($catalogRoot, $catalogSpaceId, $mismatchVersion);
mkdir($mismatchRoot, 0o777, true);
_sf_php_cache_write($mismatchRoot . '/' . STATTIC_RUNTIME_VERSION_GATE_SIDECAR, [
    'spaceId' => $catalogSpaceId,
    'versionId' => 'ver_somebody_else',
    'lanes' => [STATTIC_RUNTIME_VERSION_BLOB_BASE_LANE => [$sourceSha => 'text/plain']],
]);
check(
    _stattic_runtime_version_blob_mime($catalogRoot, $catalogSpaceId, $mismatchVersion, $sourceSha) === null,
    'a sidecar bound to a different version is ignored, not trusted'
);

// Past the derived-cache ceiling the lane map shards by sha prefix: one small
// include per lookup whatever the version size, so a scan stays linear.
$bigVersion = 'ver_cache_big_' . bin2hex(random_bytes(4));
$bigRoot = _stattic_version_root($catalogRoot, $catalogSpaceId, $bigVersion);
mkdir($bigRoot, 0o777, true);
$bigPaths = [];
for ($i = 0; $i < 8000; $i += 1) {
    $sha = hash('sha256', 'big-' . $i);
    $bigPaths['file-' . $i . '.bin'] = [
        'source' => ['sha256' => $sha, 'size' => 1, 'contentType' => 'application/octet-stream'],
        'served' => ['sha256' => $sha, 'size' => 1, 'contentType' => 'application/octet-stream'],
        'public' => true,
    ];
}
file_put_contents($bigRoot . '/metadata.json', json_encode([
    STATTIC_RUNTIME_VERSION_CATALOG_KEY => [
        'format' => STATTIC_RUNTIME_VERSION_CATALOG_FORMAT,
        'spaceId' => $catalogSpaceId,
        'versionId' => $bigVersion,
        'paths' => $bigPaths,
        'variants' => [],
    ],
]));
$bigProbeSha = hash('sha256', 'big-1234');
check(
    _stattic_runtime_version_blob_mime($catalogRoot, $catalogSpaceId, $bigVersion, $bigProbeSha) === 'application/octet-stream',
    'an oversized lane map still resolves'
);
check(
    !is_file($bigRoot . '/' . STATTIC_RUNTIME_VERSION_GATE_SIDECAR)
        && is_file($bigRoot . '/' . STATTIC_RUNTIME_VERSION_GATE_SHARD_DIR . '/' . substr($bigProbeSha, 0, 2) . '.php'),
    'past the derived-cache ceiling the gate shards by sha prefix'
);
_stattic_job_runner_unit_rm_recursive(dirname(dirname($catalogRoot)));

// --- Edge purge dispatch (direct local site API) ---------------------------------------
//
// A mutation purges the provider edge by POSTing to the site's local edge-cache
// API over loopback. The wire round-trip belongs to the credential-gated
// wp.cloud suite (e2e-tests/direct); here the runtime's own decisions are proven
// without a box: whether there is an edge to call, and which hostnames it covers.

// Off wp.cloud the platform env is absent, so there is no endpoint and a purge
// is a successful no-op. (ATOMIC_* are not defined in the test process.)
check(
    !defined('ATOMIC_SITE_ID')
        && _stattic_runtime_edge_purge_endpoint() === null,
    'edge purge: no endpoint without the platform site env'
);

$offBoxRoot = realpath(sys_get_temp_dir()) . '/sf-purge-offbox-' . bin2hex(random_bytes(6)) . '/.stattic/storage';
mkdir($offBoxRoot, 0o777, true);
check(
    _stattic_runtime_purge_dispatch($offBoxRoot, ['a.example'], 'route_updated') === true
        && !is_file($offBoxRoot . '/runtime/journal.jsonl'),
    'edge purge: off-box dispatch is a no-op success and journals nothing'
);
$offBoxReceipt = _stattic_runtime_purge_now($offBoxRoot, [
    'hostnames' => ['a.example', 'b.example'],
    'reason' => 'route_updated',
]);
check(
    $offBoxReceipt === ['status' => 'ok', 'mode' => 'urls', 'urls' => 0],
    'edge purge: a mutation off-box reports no provider work'
);
check(
    _stattic_runtime_purge_now($offBoxRoot, ['hostnames' => []])
        === ['status' => 'ok', 'mode' => 'urls', 'urls' => 0],
    'edge purge: an unaddressable purge (no hostname) is ok/none'
);
_stattic_job_runner_unit_rm_recursive(dirname(dirname($offBoxRoot)));


// The subprocess env scope (engine-update's installer spawn).
putenv('SPACEFAST_TEST_UNSET_ME=present');
putenv('SPACEEFAST_UNRELATED=untouched');
$insideSeen = _stattic_runtime_with_subprocess_env(
    ['SPACEFAST_TEST_EXPORTED' => 'yes'],
    ['SPACEFAST_TEST_UNSET_ME'],
    static fn (): array => [
        'unset' => getenv('SPACEFAST_TEST_UNSET_ME'),
        'exported' => getenv('SPACEFAST_TEST_EXPORTED'),
        'inherited' => getenv('SPACEEFAST_UNRELATED'),
        'path' => getenv('PATH'),
    ],
);
check($insideSeen['unset'] === false, 'subprocess env scope: unset names removed inside');
check($insideSeen['exported'] === 'yes', 'subprocess env scope: extras exported inside');
check($insideSeen['inherited'] === 'untouched', 'subprocess env scope: host values inherited');
check($insideSeen['path'] !== false, 'subprocess env scope: PATH survives');
check(getenv('SPACEFAST_TEST_UNSET_ME') === 'present', 'subprocess env scope: unset names restored after');
check(getenv('SPACEFAST_TEST_EXPORTED') === false, 'subprocess env scope: extras removed after');
putenv('SPACEFAST_TEST_UNSET_ME');
putenv('SPACEEFAST_UNRELATED');

// --- Maintenance retention (admin/retention.php) -------------------------------------
//
// The bulk tick expires only bookkeeping that holds no customer data: security
// gap markers and expired publish pins. Compiled content releases, scratch
// trees and interrupted writes stay; nothing in the engine reclaims them.
$contentRetentionRoot = realpath(sys_get_temp_dir()) . '/sf-content-retention-' . bin2hex(random_bytes(6)) . '/.stattic/storage';
$contentSpaceRoot = $contentRetentionRoot . '/spaces/spc_retain/content';
mkdir($contentSpaceRoot . '/releases', 0o777, true);
$contentRevisions = [];
foreach (range(0, 5) as $index) {
    $revision = str_repeat(dechex($index), 64);
    $contentRevisions[] = $revision;
    mkdir($contentSpaceRoot . '/releases/' . $revision, 0o777, true);
    touch($contentSpaceRoot . '/releases/' . $revision, time() - (30 * 86400) + $index);
}
mkdir($contentSpaceRoot . '/compile-' . str_repeat('c', 24), 0o777, true);
touch($contentSpaceRoot . '/compile-' . str_repeat('c', 24), time() - 30 * 86400);
check(
    _stattic_private_tree_write_pointer($contentSpaceRoot . '/active-release', $contentRevisions[5]),
    'the compiled release pointer publishes through the shared verified write'
);
check(
    _stattic_private_tree_read_pointer($contentSpaceRoot . '/active-release', 128) === $contentRevisions[5],
    'the published pointer reads back as the revision that was written'
);
$scratchRoot = $contentRetentionRoot . '/spaces/spc_scratch/tmp';
mkdir($scratchRoot . '/php-fx-stale/nested', 0o777, true);
file_put_contents($scratchRoot . '/php-fx-stale/nested/file', 'scratch');
touch($scratchRoot . '/php-fx-stale', time() - 30 * 86400);
$tempPath = _sf_atomic_temp_path($contentSpaceRoot . '/pointer.json');
file_put_contents($tempPath, 'interrupted write');
touch($tempPath, 1);
$gapStore = _stattic_security_gap_store($contentRetentionRoot);
_stattic_record_store_ensure($gapStore);
_stattic_record_store_claim($gapStore, 'expired-gap', ['reported' => false], time() - 86401);
_stattic_record_store_claim($gapStore, 'recent-gap', ['reported' => true], time());
check(
    _stattic_runtime_job_housekeeping_retention($contentRetentionRoot, [], microtime(true) + 30),
    'a retention pass inside its budget finishes'
);
check(
    _stattic_record_store_read($gapStore, 'expired-gap')['state'] === 'absent'
        && _stattic_record_store_read($gapStore, 'recent-gap')['state'] === 'present',
    'maintenance bounds contention markers even when their journal delivery is unavailable'
);
$survivors = array_map('basename', glob($contentSpaceRoot . '/releases/*') ?: []);
sort($survivors);
$expectedSurvivors = $contentRevisions;
sort($expectedSurvivors);
check(
    $survivors === $expectedSurvivors
        && is_dir($contentSpaceRoot . '/compile-' . str_repeat('c', 24))
        && is_file($scratchRoot . '/php-fx-stale/nested/file')
        && is_file($tempPath),
    'retention keeps every compiled release, stale compile stage, scratch tree and interrupted write'
);
$blockedAtomicRoot = realpath(sys_get_temp_dir()) . '/sf-atomic-blocked-' . bin2hex(random_bytes(6)) . '/.stattic/storage';
mkdir($blockedAtomicRoot, 0777, true);
file_put_contents($blockedAtomicRoot . '/runtime', 'not a directory');
check(
    @_sf_atomic_put($blockedAtomicRoot . '/pointer.json', 'pending', false) === false
        && !file_exists($blockedAtomicRoot . '/pointer.json'),
    'atomic writes preserve their false failure contract when staging cannot be created'
);
$blockedAtomicSource = $blockedAtomicRoot . '/upload.tmp';
file_put_contents($blockedAtomicSource, 'upload bytes');
$moveProbe = <<<'PHP'
define('STATTIC_RUNTIME_DISPATCH_CLI', true);
require $argv[1];
require_once $argv[2];
@_stattic_runtime_move_private($argv[3], $argv[4]);
PHP;
$moveOutput = [];
$moveStatus = 1;
exec(
    escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($moveProbe) . ' '
        . escapeshellarg(__DIR__ . '/../engine/shared/storage.php') . ' '
        . escapeshellarg(__DIR__ . '/../engine/shared/response.php') . ' '
        . escapeshellarg($blockedAtomicSource) . ' '
        . escapeshellarg($blockedAtomicRoot . '/blob') . ' 2>&1',
    $moveOutput,
    $moveStatus
);
$moveResponse = json_decode(implode("\n", $moveOutput), true);
check(
    $moveStatus === 0 && ($moveResponse['status'] ?? null) === 500
        && ($moveResponse['body']['code'] ?? null) === 'runtime_mkdir_failed'
        && file_get_contents($blockedAtomicSource) === 'upload bytes'
        && !file_exists($blockedAtomicRoot . '/blob'),
    'private moves preserve the problem response and staged upload when atomic staging cannot be created'
);
_stattic_job_runner_unit_rm_recursive(dirname($blockedAtomicRoot, 2));
// The guard the kernel gained: nothing outside private storage is removable,
// and the private root itself is not inside itself.
check(
    !_stattic_private_tree_remove(realpath(sys_get_temp_dir()) . '/sf-not-private')
        && !_stattic_private_tree_remove($contentRetentionRoot)
        && !_stattic_private_tree_write_pointer(realpath(sys_get_temp_dir()) . '/sf-not-private', 'x'),
    'the shared private-tree guard refuses anything outside a .stattic/storage tree'
);
_stattic_runtime_rm_recursive($contentSpaceRoot);
check(
    !is_dir($contentSpaceRoot),
    'the engine-lane delete removes a whole tree through the shared walk'
);
_stattic_job_runner_unit_rm_recursive(dirname(dirname($contentRetentionRoot)));

// --- Provider database binding -----------------------------------------------
define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'provider_unit_db');
define('DB_USER', 'provider_unit_user');
define('DB_PASSWORD', 'provider-unit-secret');

$unboundDsn = _stattic_db_broker_dsn();
check(
    ($unboundDsn['code'] ?? '') === 'zero_db_url_missing',
    'an unbound broker cannot see the provider DB_* tuple'
);

_stattic_db_broker_bind_provider();
$boundDsn = _stattic_db_broker_dsn();
check(
    ($boundDsn['db'] ?? '') === 'provider_unit_db' && ($boundDsn['user'] ?? '') === 'provider_unit_user',
    'the broker binds provider DB_* credentials'
);
check(
    !array_key_exists('code', $boundDsn),
    'the bound broker resolves a connection instead of a missing-URL refusal'
);

// --- CLI private-root binding -------------------------------------------------
// A CLI lane resolved the storage path but never BOUND it, so
// `_stattic_config_value()` could not reach the installed `<privateRoot>/config.php`
// — the one config source provisioning owns end to end.
require_once __DIR__ . '/../engine/runtime/cli-invoke.php';

$cliPrivateRoot = sys_get_temp_dir() . '/sf-cli-root-' . bin2hex(random_bytes(6)) . '/storage';
mkdir($cliPrivateRoot, 0755, true);
file_put_contents(
    $cliPrivateRoot . '/config.php',
    "<?php\nreturn ['SPACEFAST_BRAND_JSON' => '{\"name\":\"Provider\"}'];\n"
);

check(
    _stattic_access_private_root() === '',
    'a CLI process starts with no private root bound'
);
check(
    _stattic_cli_private_root('/nonexistent-engine-root', $cliPrivateRoot) === $cliPrivateRoot,
    'an explicit --private-root is returned as the private root'
);
check(
    _stattic_access_private_root() === $cliPrivateRoot,
    'resolving a CLI private root binds it, so configuration reads can see it'
);
check(
    _stattic_config_value('SPACEFAST_BRAND_JSON') === '{"name":"Provider"}',
    'a CLI lane reads the installed engine config, including branding'
);

_stattic_job_runner_unit_rm_recursive(dirname($cliPrivateRoot));

// --- account identity issuer --------------------------------------------------------

require_once __DIR__ . '/../engine/shared/jwt.php'; // _stattic_runtime_api_base_url()

function _stattic_unit_identity_claims(string $issuer): array
{
    return [
        'identity' => ['issuer' => $issuer, 'subject' => 'usr_ada'],
        'principal' => 'account:usr_ada',
    ];
}

// Every non-production deployment issues over http, a port, or both. The
// session carrying this claim was signed by this runtime, so the check is a
// shape check; refusing those issuers threw away the whole session instead.
check(
    _stattic_access_account_identity(
        _stattic_unit_identity_claims('http://api.sf.localhost:4000/v1/auth')
    ) !== null,
    'identity issuer: a local http issuer with a port is accepted'
);
check(
    _stattic_access_account_identity(
        _stattic_unit_identity_claims('https://api.staging.spacefast.com/v1/auth')
    ) !== null,
    'identity issuer: a staging https issuer is accepted'
);
check(
    _stattic_access_account_identity(
        _stattic_unit_identity_claims('https://api.spacefast.com/v1/authorize')
    ) === null,
    'identity issuer: a path that is not /v1/auth is refused'
);

define('SPACEFAST_API_BASE_URL', 'http://api.sf.localhost:4000');
check(
    _stattic_runtime_api_base_url() === 'http://api.sf.localhost:4000',
    'identity issuer: the engine reads its configured API base'
);
check(
    _stattic_access_account_identity(
        _stattic_unit_identity_claims('http://api.sf.localhost:4000/v1/auth')
    ) !== null,
    'identity issuer: the configured API base issues account identity'
);
check(
    _stattic_access_account_identity(
        _stattic_unit_identity_claims('https://api.spacefast.com/v1/auth')
    ) === null,
    'identity issuer: another API base is refused once one is configured'
);

// --- content loader guards ----------------------------------------------------------

// The hook installer ships with the content kernel. A release whose identity
// tree is present without that kernel must load neither: calling
// spacefast_space_users_install_hooks() there fataled mu-plugin loading.
$loaderRoot = sys_get_temp_dir() . '/stattic-loader-unit-' . bin2hex(random_bytes(6));
$loaderRelease = $loaderRoot . '/.stattic/releases/r1';
mkdir($loaderRelease . '/wordpress/spacefast-identity', 0o777, true);
mkdir($loaderRoot . '/wp-content/mu-plugins', 0o777, true);
mkdir($loaderRelease . '/engine/shared', 0o777, true);
file_put_contents($loaderRelease . '/engine/shared/wordpress-rest.php', '<?php function _stattic_wordpress_rest_install_hooks(): void {}');
file_put_contents($loaderRoot . '/.stattic/active-release', 'releases/r1');
file_put_contents(
    $loaderRelease . '/wordpress/spacefast-identity/spacefast-identity.php',
    "<?php\n\$GLOBALS['SPACEFAST_UNIT_IDENTITY_LOADED'] = true;\n"
);
mkdir($loaderRelease . '/engine/loader', 0o777, true);
copy(__DIR__ . '/../engine/loader/wordpress.php', $loaderRelease . '/engine/loader/wordpress.php');
copy(
    __DIR__ . '/../custom-redirects.php',
    $loaderRoot . '/wp-content/mu-plugins/spacefast-content.php'
);
$loaderProbe = $loaderRoot . '/probe.php';
file_put_contents($loaderProbe, <<<'PHP'
<?php
$GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] = 'spc_unit';
require $argv[1];
echo isset($GLOBALS['SPACEFAST_UNIT_IDENTITY_LOADED']) ? "identity\n" : "skipped\n";
PHP);
$loaderOutput = [];
$loaderStatus = 1;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($loaderProbe) . ' '
        . escapeshellarg($loaderRoot . '/wp-content/mu-plugins/spacefast-content.php') . ' 2>&1',
    $loaderOutput,
    $loaderStatus
);
check(
    $loaderStatus === 0 && $loaderOutput === ['skipped'],
    'content loader: an identity tree without the content kernel loads neither instead of fataling'
);
_stattic_job_runner_unit_rm_recursive($loaderRoot);


// --- Sign in with Spacefast redirect URI ---------------------------------------------
// SpacePress Identity asks through `sp_identity_callback_url`; versions built
// before it name `/identity/provider/callback` through `home_url()`. Both land
// on the one callback a Space client accepts, and other providers keep theirs.
$callbackProbe = sys_get_temp_dir() . '/sf-unit-callback-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($callbackProbe, <<<'PHP'
<?php
$GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] = 'spc_unit';
$_SERVER['HTTP_HOST'] = 'space.example.test';
require $argv[1];
echo json_encode([
    spacefast_sp_provider_callback_url('https://space.example.test/__spacefast/auth/provider/callback?provider=spacefast', 'spacefast'),
    spacefast_sp_provider_callback_url('https://space.example.test/__spacefast/auth/provider/callback?provider=google', 'google'),
    spacefast_tp_provider_callback_url('https://space.example.test/identity/provider/callback?provider=spacefast', '/identity/provider/callback?provider=spacefast'),
    spacefast_tp_provider_callback_url('https://space.example.test/about', '/about'),
]);
PHP);
$callbackOutput = [];
$callbackStatus = 1;
exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($callbackProbe) . ' '
        . escapeshellarg(__DIR__ . '/../engine/wordpress/typedpress.php') . ' 2>&1',
    $callbackOutput,
    $callbackStatus
);
@unlink($callbackProbe);
check(
    $callbackStatus === 0 && json_decode(implode("\n", $callbackOutput), true) === [
        'https://space.example.test/__spacefast/oauth/typedpress',
        'https://space.example.test/__spacefast/auth/provider/callback?provider=google',
        'https://space.example.test/__spacefast/oauth/typedpress',
        'https://space.example.test/about',
    ],
    'Sign in with Spacefast: new and earlier SpacePress identity both send the Space callback; other providers keep theirs'
);

// --- Space Users session cookie ------------------------------------------------------
// A sibling host under the same parent domain can plant a Domain-scoped bare
// `sfi_session`; only the __Host- name may identify an app user over HTTPS.

$savedCookies = $_COOKIE;
$_COOKIE = ['sfi_session' => 'planted'];
check(_stattic_space_users_session_cookie() === null, 'space users: a bare sfi_session is ignored when cookies are secure');
$_COOKIE = ['sfi_session' => 'planted', '__Host-sfi_session' => 'own'];
check(_stattic_space_users_session_cookie() === 'own', 'space users: the __Host- session wins over a planted bare cookie');
$_COOKIE = ['__Host-sfi_session' => ['array']];
check(_stattic_space_users_session_cookie() === null, 'space users: a non-string session cookie is nobody');
putenv('SPACEFAST_INSECURE_COOKIES=1');
$_COOKIE = ['sfi_session' => 'dev'];
check(_stattic_space_users_session_cookie() === 'dev', 'space users: plain-HTTP development reads the bare session name');
putenv('SPACEFAST_INSECURE_COOKIES');
$_COOKIE = $savedCookies;

// --- Relay: a parsed multipart form re-encoded for the upstream --------------------
$relayDoc = tempnam(sys_get_temp_dir(), 'sf-relay-');
file_put_contents($relayDoc, "row two");
$relayFiles = [
    // items[1][doc]: a file inside an indexed row.
    'items' => [
        'name' => [1 => ['doc' => 'b.txt']],
        'full_path' => [1 => ['doc' => 'b.txt']],
        'type' => [1 => ['doc' => 'text/plain']],
        'tmp_name' => [1 => ['doc' => $relayDoc]],
        'error' => [1 => ['doc' => UPLOAD_ERR_OK]],
        'size' => [1 => ['doc' => 7]],
    ],
    // photos[]: a plain list of files, sent under a directory path.
    'photos' => [
        'name' => ['a "q".txt'],
        'full_path' => ['dir/a "q".txt'],
        'type' => ['text/plain'],
        'tmp_name' => [$relayDoc],
        'error' => [UPLOAD_ERR_OK],
        'size' => [7],
    ],
    // An empty file input.
    'attachment' => ['name' => '', 'full_path' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0],
];
$relayPost = [
    'message' => "two\r\nlines",
    'tags' => ['a', 'b'],
    'items' => [['name' => 'A', 'qty' => '1'], ['name' => 'B']],
    "quote\"d" => 'x',
];
$relayBody = _stattic_relay_multipart_body('XyZ', $relayPost, $relayFiles, null);
$relayPart = static fn (string $disposition, string $content, string $type = ''): string => "--XyZ\r\nContent-Disposition: form-data; {$disposition}\r\n"
    . ($type === '' ? '' : "Content-Type: {$type}\r\n") . "\r\n{$content}\r\n";
$relayExpected = $relayPart('name="message"', "two\r\nlines")
    . $relayPart('name="tags[]"', 'a')
    . $relayPart('name="tags[]"', 'b')
    . $relayPart('name="items[0][name]"', 'A')
    . $relayPart('name="items[0][qty]"', '1')
    . $relayPart('name="items[1][name]"', 'B')
    . $relayPart('name="quote%22d"', 'x')
    . $relayPart('name="items[1][doc]"; filename="b.txt"', 'row two', 'text/plain')
    . $relayPart('name="photos[]"; filename="dir/a %22q%22.txt"', 'row two', 'text/plain')
    . $relayPart('name="attachment"; filename=""', '')
    . "--XyZ--\r\n";
$relayBytes = isset($relayBody['stream']) ? stream_get_contents($relayBody['stream']) : '';
check($relayBytes === $relayExpected, 'relay multipart: rows keep their index, value lists read as [], names and filenames are quoted, an empty file input keeps its part');
check(($relayBody['size'] ?? null) === strlen($relayExpected), 'relay multipart: the declared size is the re-encoded byte count');

$relayRefusal = static fn (array $files): ?array => isset(($result = _stattic_relay_multipart_body('XyZ', ['a' => 'b'], $files))['stream'])
    ? null
    : $result;
$relayFile = static fn (int $error, int $size = 7): array => ['f' => ['name' => 'f.txt', 'full_path' => 'f.txt', 'type' => 'text/plain', 'tmp_name' => $relayDoc, 'error' => $error, 'size' => $size]];
check($relayRefusal($relayFile(UPLOAD_ERR_INI_SIZE, 0))['status'] === 413, 'relay multipart: a file over upload_max_filesize is refused as too large');
check($relayRefusal($relayFile(UPLOAD_ERR_CANT_WRITE, 0))['status'] === 500, 'relay multipart: a file PHP could not store is a server failure');
check($relayRefusal($relayFile(UPLOAD_ERR_OK, 99))['status'] === 500, 'relay multipart: a short read of the stored upload is a server failure, not too large');
// A buffer that takes no writes stands in for a full temp directory: php://temp
// opens fine and then loses everything past its memory threshold.
$relayReadOnly = fopen($relayDoc, 'rb');
check(
    (_stattic_relay_multipart_body('XyZ', ['a' => str_repeat('x', 64)], [], $relayReadOnly)['status'] ?? null) === 500,
    'relay multipart: a body that could not be buffered whole is a server failure, never a shorter form'
);

$relayCutShort = static fn (string $warning): ?int => _stattic_relay_form_cut_short($warning)['status'] ?? null;
check($relayCutShort('PHP Request Startup: Maximum number of allowable file uploads has been exceeded') === 413, 'relay cut short: past max_file_uploads is refused as too large');
check($relayCutShort('PHP Request Startup: Multipart body parts limit exceeded 3. To increase the limit change max_multipart_body_parts in php.ini.') === 413, 'relay cut short: past max_multipart_body_parts is refused');
check($relayCutShort('PHP Request Startup: File Upload Mime headers garbled') === 400, 'relay cut short: garbled part headers are a malformed request');
check(
    $relayCutShort('') === null
        && $relayCutShort('PHP Request Startup: Input variables exceeded 3. To increase the limit change max_input_vars in php.ini.') === null,
    'relay cut short: no warning, or one the query string or cookies can raise, leaves the form to PHP'
);

// Shapes PHP 8.5 produces with max_input_vars=3 and max_file_uploads=2.
$relayVarsWarning = 'PHP Request Startup: Input variables exceeded 3. To increase the limit change max_input_vars in php.ini.';
$relayVarsCutShort = static fn (string $warning, array $post, array $files = [], array $get = [], array $cookie = []): ?int
    => _stattic_relay_form_vars_cut_short($warning, $post, $files, $get, $cookie, 3, 2)['status'] ?? null;
check($relayVarsCutShort($relayVarsWarning, ['a' => '1', 'b' => '2', 'c' => '3']) === 413, 'relay vars cut short: fields past max_input_vars are refused, not forwarded as a shorter form');
check($relayVarsCutShort($relayVarsWarning, ['r' => [['x' => '1', 'y' => '2'], ['x' => '3']]]) === 413, 'relay vars cut short: nested rows count each value the way PHP does');
check($relayVarsCutShort($relayVarsWarning, ['a' => '3']) === 413, 'relay vars cut short: a body that repeated one name past the limit is refused while the query string and cookies are under it');
check(
    $relayVarsCutShort($relayVarsWarning, ['a' => '1', 'b' => '2', 'c' => '3'], [], [], ['w' => '1', 'x' => '2', 'y' => '3']) === 413,
    'relay vars cut short: a full body is refused even when the cookies raised the last warning'
);
check(
    $relayVarsCutShort($relayVarsWarning, ['a' => '1'], ['f' => ['name' => ['a', 'b'], 'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK]]], [], ['w' => '1', 'x' => '2', 'y' => '3']) === 413,
    'relay vars cut short: files at max_file_uploads are refused when a later warning could have hidden the file limit'
);
check($relayVarsCutShort($relayVarsWarning, ['a' => '1'], [], ['q' => '1', 'r' => '2', 's' => '3']) === null, 'relay vars cut short: a long query string with a small form forwards the form');
check($relayVarsCutShort($relayVarsWarning, ['a' => '1'], [], [], ['w' => '1', 'x' => '2', 'y' => '3']) === null, 'relay vars cut short: a long cookie header with a small form forwards the form');
check($relayVarsCutShort('', ['a' => '1', 'b' => '2', 'c' => '3']) === null, 'relay vars cut short: a form of exactly max_input_vars fields with no warning is whole');
unlink($relayDoc);

// --- Wrangler run_worker_first and D1 column affinity --------------------------------

$workerFirstRoot = sys_get_temp_dir() . '/sf-unit-worker-first-' . bin2hex(random_bytes(4));
mkdir($workerFirstRoot . '/functions', 0700, true);
$writeWorkerFirst = static function (mixed $rule) use ($workerFirstRoot): void {
    file_put_contents($workerFirstRoot . '/functions/config.json', json_encode([
        'runtimeKind' => 'functions',
        'artifact' => [
            'mainModule' => 'index.js',
            'compatibilityDate' => '2025-11-24',
            'assets' => ['binding' => null, 'runWorkerFirst' => $rule, 'navigationFallback' => false],
        ],
        'host' => ['hostname' => 'fx.example', 'bundleUrl' => 'https://shop.example/b/x/t/bundle.json'],
    ]));
};
$writeWorkerFirst(['/api/*', '!/api/docs/*', '/mcp', '/.well-known/oauth-*']);
foreach (['/api/', '/api/a/b', '/mcp', '/.well-known/oauth-authorization-server'] as $path) {
    check(_stattic_functions_worker_first($workerFirstRoot, $path), "worker first: {$path} reaches the worker first");
}
foreach (['/api', '/api/docs/intro', '/mcp/x', '/apix/y', '/', '/.well-knownXoauth-x'] as $path) {
    check(!_stattic_functions_worker_first($workerFirstRoot, $path), "worker first: {$path} keeps files first");
}
// The config is memoized per version, so each rule shape gets its own root.
$workerFirstAll = $workerFirstRoot . '-all';
mkdir($workerFirstAll . '/functions', 0700, true);
copy($workerFirstRoot . '/functions/config.json', $workerFirstAll . '/functions/config.json');
$allConfig = json_decode((string) file_get_contents($workerFirstAll . '/functions/config.json'), true);
$allConfig['artifact']['assets']['runWorkerFirst'] = true;
file_put_contents($workerFirstAll . '/functions/config.json', json_encode($allConfig));
check(_stattic_functions_worker_first($workerFirstAll, '/assets/app.js'), 'worker first: true puts the worker in front of every file');
check(!_stattic_functions_worker_first($workerFirstRoot . '-absent', '/api/x'), 'worker first: a version without Functions keeps files first');
foreach ([$workerFirstRoot, $workerFirstAll] as $root) {
    unlink($root . '/functions/config.json');
    rmdir($root . '/functions');
    rmdir($root);
}

require_once __DIR__ . '/../engine/shared/d1-sql.php';
$d1Migrate = static function (string $sql): string {
    $schema = [];
    return (new SpacefastD1Sql($sql))->migration('scope', $schema);
};
$d1Table = $d1Migrate('CREATE TABLE t (id BIGINT PRIMARY KEY, slug VARCHAR(64) NOT NULL, body NVARCHAR(255), '
    . 'n UNSIGNED BIG INT, score DOUBLE PRECISION, ratio FLOAT, data BLOB, done BOOLEAN DEFAULT 0)');
check(str_contains($d1Table, '`id` BIGINT PRIMARY KEY') && !str_contains($d1Table, 'AUTO_INCREMENT'), 'd1: BIGINT PRIMARY KEY is an ordinary key, not a rowid alias');
check(str_contains($d1Table, '`slug` LONGTEXT NOT NULL'), 'd1: VARCHAR(n) has TEXT affinity');
check(str_contains($d1Table, '`body` LONGTEXT'), 'd1: NVARCHAR has TEXT affinity');
check(str_contains($d1Table, '`n` BIGINT'), 'd1: a multi-word INT type has INTEGER affinity');
check(str_contains($d1Table, '`score` DOUBLE') && str_contains($d1Table, '`ratio` DOUBLE'), 'd1: DOUBLE PRECISION and FLOAT have REAL affinity');
check(str_contains($d1Table, '`data` LONGBLOB'), 'd1: BLOB stays BLOB');
check(str_contains($d1Table, '`done` BIGINT DEFAULT 0'), 'd1: BOOLEAN stores its 0 and 1 as integers');
check(str_contains($d1Migrate('CREATE TABLE r (id INTEGER PRIMARY KEY, v TEXT)'), '`id` BIGINT PRIMARY KEY AUTO_INCREMENT'), 'd1: INTEGER PRIMARY KEY still aliases the rowid');
foreach (['CREATE TABLE x (at DATETIME)', 'CREATE TABLE x (amount DECIMAL(10, 2))', 'CREATE TABLE x (id BIGINT PRIMARY KEY AUTOINCREMENT)'] as $refused) {
    $threw = false;
    try { $d1Migrate($refused); } catch (RuntimeException $error) { $threw = str_starts_with($error->getMessage(), 'D1_SQL_UNSUPPORTED'); }
    check($threw, "d1: refuses {$refused}");
}

$nestedD1 = static fn (int $depth): string => str_repeat('ABS(', $depth) . '1' . str_repeat(')', $depth);
$d1Schema = ['t' => ['id' => ['type' => 'INTEGER', 'primary' => true]]];
check(str_contains((new SpacefastD1Sql('SELECT ' . $nestedD1(32) . ' FROM t'))->query('scope', $d1Schema)['sql'], 'ABS('), 'd1: accepts bounded nested functions');
foreach ([
    'SELECT ' . $nestedD1(33) . ' FROM t',
    'CREATE TABLE t (id INTEGER DEFAULT (' . $nestedD1(32) . '))',
    'SELECT ' . implode('+', array_fill(0, 8193, '1')) . ' FROM t',
] as $sql) {
    $threw = false;
    try { new SpacefastD1Sql($sql); } catch (RuntimeException $error) { $threw = str_starts_with($error->getMessage(), 'D1_SQL_UNSUPPORTED:'); }
    check($threw, 'd1: refuses expression depth or token capacity before translation');
}

// Last on purpose: the request-varying mark is sticky for the process. A
// worker answer the SPA navigation rule could have claimed must not be stored,
// however public the worker says it is.
$publicWorker = [['Cache-Control', 'public, max-age=60']];
check(_stattic_functions_response_cache_policy(false, $publicWorker)['cache_control'] === null, 'navigation fallback: a public worker answer is otherwise its own to cache');
_stattic_cache_policy_request_varying(true);
check(_stattic_functions_response_cache_policy(false, $publicWorker)['cache_control'] === STATTIC_CACHE_CONTROL_NO_STORE, 'navigation fallback: a worker answer that varies by Sec-Fetch-Mode is no-store');

// Streaming insertion keeps lexical state across writes and never targets markup in raw text.
require_once __DIR__ . '/../engine/shared/html-insert.php';
$streamThrough = static function (string $html, array $payload) {
    $state = ['mode' => 'body', 'held' => '', 'lex' => []];
    $payload += ['head' => '', 'bodyStart' => '', 'bodyEnd' => '', 'sdk' => ''];
    $output = '';
    foreach (str_split($html, 3) as $chunk) {
        $state['held'] .= $chunk;
        $output .= _stattic_html_insert_body($state, $payload, false);
    }
    return $output . _stattic_html_insert_body($state, $payload, true);
};
$bodyPayload = ['bodyStart' => '<b>start</b>', 'bodyEnd' => '<b>end</b>'];
$streamHtml = '<!--<body>fake</body>--><html><head><script>const fake="<body></body>";</script></head><body data-value=">">real</body></html>';
check(
    $streamThrough($streamHtml, $bodyPayload) === str_replace('>real</body>', '><b>start</b>real<b>end</b></body>', $streamHtml),
    'dynamic injections target real body tags across chunk boundaries'
);
// `<!-->` ends a comment at once, as browsers parse it: the body after it is real.
$abrupt = '<!--><body>real</body>';
check($streamThrough($abrupt, $bodyPayload) === '<!--><body><b>start</b>real<b>end</b></body>', 'an abruptly closed comment does not hide the body that follows');
// A token too long to hold ends the anchor search, never the response: the
// bytes pass through unchanged and the SDK tag still lands at the end.
$sdkTag = '<script defer src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>';
$huge = '<html><body><!--' . str_repeat('x', STATTIC_HTML_INSERT_TOKEN_LIMIT_BYTES + 10) . '--></body></html>';
$relayed = $streamThrough($huge, $bodyPayload + ['sdk' => $sdkTag]);
check(str_ends_with($relayed, '</body></html>' . $sdkTag) && substr_count($relayed, $sdkTag) === 1, 'an oversized token still leaves the response with one engine SDK tag');
$headProbe = '<!--<head>fake--><script>"<head>"</script><html><head data-value=">">';
check(_stattic_splice_sdk_tag($headProbe, '<meta name="insert">') === $headProbe . '<meta name="insert">', 'head insertion skips comments, raw text, and quoted angle brackets');

// Retained pages can have long authored tokens anywhere before a baked block.
$retainedMarker = '<!--spacefast-static:fixture:head:start-->';
$longTokenText = str_repeat('x', 3 * STATTIC_HTML_INSERT_TOKEN_LIMIT_BYTES);
foreach ([
    'a comment' => ['<!--' . $longTokenText, substr($retainedMarker, 0, -3), '-', '-', '>'],
    'a declaration' => ['<!doctype ' . $longTokenText, $retainedMarker],
    'a quoted raw-text opener' => ['<SCRIPT data-text="' . $longTokenText, '>' . $retainedMarker, '">', $retainedMarker, '</scr', 'ipt>'],
] as $label => $tail) {
    $longStart = array_shift($tail);
    $lex = [];
    $held = '';
    $position = 0;
    $maxHeld = 0;
    $found = [];
    $visitMarker = static function (string $token, int $offset) use (&$found, &$position): bool {
        $found[] = [$token, $position + $offset];
        return true;
    };
    $chunks = [...str_split($longStart, 8192), ...$tail, substr($retainedMarker, 0, -2), '->'];
    foreach ($chunks as $index => $chunk) {
        $held .= $chunk;
        $read = _stattic_html_lex($held, $lex, $index === count($chunks) - 1, null, 0, $visitMarker, strlen($retainedMarker));
        $held = substr($held, $read);
        $position += $read;
        $maxHeld = max($maxHeld, strlen($held));
    }
    check($maxHeld <= STATTIC_HTML_INSERT_TOKEN_LIMIT_BYTES, "retained marker scan bounds the hold for {$label}");
    check($found === [[$retainedMarker, strlen($longStart) + strlen(implode('', $tail))]], "retained marker scan finds only the marker after {$label}");
}

// One head anchor rule for the runtime and the finalizer: both suites read
// these cases (crates/stattic-runtime-core/src/content/mod.rs reads them too).
$anchorFixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/html-head-anchor.json'), true, 512, JSON_THROW_ON_ERROR);
// The head filter over a whole stream written `$size` bytes at a time.
$filterHead = static function (string $html, int $size, array $payload = ['head' => '<meta name="injected">']): array {
    $state = ['mode' => 'head', 'held' => '', 'lex' => [], 'scan' => [], 'journaled' => true];
    $payload += ['head' => '', 'bodyStart' => '', 'bodyEnd' => '', 'sdk' => ''];
    $chunks = str_split($html, $size);
    $output = '';
    foreach ($chunks as $index => $chunk) {
        $output .= _stattic_html_insert_filter($state, $payload, $chunk, $index === count($chunks) - 1 ? PHP_OUTPUT_HANDLER_FINAL : 0);
    }
    return [$output, $state];
};
$bangComment = '<!-- header --!><html><head></head><body></body></html>';
$afterComment = str_replace('<head>', '<head>' . $sdkTag, $bangComment);
check(_stattic_splice_sdk_tag($bangComment, $sdkTag) === $afterComment, 'a bang-closed comment before the head permits the static SDK');
check($filterHead($bangComment, 1, ['sdk' => $sdkTag])[0] === $afterComment, 'a bang comment terminator split across writes permits the streamed SDK');
foreach ($anchorFixture['cases'] as $case) {
    $source = $case['html'] ?? $case['before'] . $case['after'];
    $expected = isset($case['html']) ? $case['html'] : $case['before'] . '<meta name="injected">' . $case['after'];
    check(_stattic_splice_sdk_tag($source, '<meta name="injected">') === $expected, "head anchor (static lane): {$case['name']}");
    check($filterHead($source, 3)[0] === $expected, "head anchor (streamed in 3-byte writes): {$case['name']}");
}
// Only the SDK gets the implied head. Direct and worker-relayed responses
// keep the author's bytes, with one tag even when both serving paths run.
$implicitPage = '<title>Comments</title><h1>Comments</h1>';
$implicitPayload = $bodyPayload + ['head' => '<script src="/customer.js"></script>', 'sdk' => $sdkTag];
foreach (['<!doctype html>', "\xEF\xBB\xBF\n<!-- exported -->\t<!DoCtYpE\fHTML >"] as $prologue) {
    $source = $prologue . $implicitPage;
    $expected = $prologue . $sdkTag . $implicitPage;
    check(_stattic_splice_sdk_tag($source, $sdkTag) === $expected, 'a static document with implied tags gets the SDK');
    check($filterHead($source, 3, $implicitPayload)[0] === $expected, 'a streamed document with implied tags gets only the SDK');
    check($filterHead($expected, 3, $implicitPayload)[0] === $expected, 'relaying this static document keeps one SDK');
    check($filterHead($source, 3, ['head' => $implicitPayload['head']])[0] === $source, 'without an SDK an implied document keeps its bytes');
}
foreach (['<!-- <!doctype html> -->', '<template><!doctype html></template>', '<!doctype htmlish>'] as $prefix) {
    $fragment = $prefix . '<p>Partial</p>';
    check($filterHead($fragment, 3, $implicitPayload)[0] === $fragment, 'a fragment with doctype-like text keeps its bytes');
}
$splitAfterDoctype = str_repeat(' ', STATTIC_HTML_INSERT_SCAN_LIMIT_BYTES - strlen('<!doctype html>')) . '<!doctype html>' . $sdkTag . $implicitPage;
check($filterHead($splitAfterDoctype, STATTIC_HTML_INSERT_SCAN_LIMIT_BYTES, $implicitPayload)[0] === $splitAfterDoctype, 'the SDK on a relayed page may start in the next chunk');
// Static serving can place the SDK at an explicit head beyond the stream's
// normal probe. Relaying that page must keep the static representation.
$lateHead = '<!doctype html><!--' . str_repeat('x', STATTIC_HTML_INSERT_SCAN_LIMIT_BYTES) . '--><html><head></head>';
$lateStatic = _stattic_splice_sdk_tag($lateHead, $sdkTag);
check($lateStatic === str_replace('<head>', '<head>' . $sdkTag, $lateHead), 'the static lane finds the late head');
foreach ([1024, strlen($lateStatic)] as $chunkSize) {
    check($filterHead($lateStatic, $chunkSize, $implicitPayload)[0] === $lateStatic, 'a relayed late head keeps its one static SDK tag');
}
// Without any head, a long page still gets its SDK at the doctype on both lanes.
foreach ([STATTIC_HTML_INSERT_SCAN_LIMIT_BYTES, STATTIC_HTML_STATIC_HEAD_BYTES] as $length) {
    $longImplicit = '<!doctype html>' . $implicitPage . '<p>' . str_repeat('x', $length) . '</p>';
    $longStatic = _stattic_splice_sdk_tag($longImplicit, $sdkTag);
    check($longStatic === '<!doctype html>' . $sdkTag . substr($longImplicit, strlen('<!doctype html>')), 'a long static document with implied tags gets the SDK');
    check($filterHead($longImplicit, 1024, $implicitPayload)[0] === $longStatic, 'a long streamed document with implied tags gets the SDK');
    check($filterHead($longStatic, 1024, $implicitPayload)[0] === $longStatic, 'relaying a long static document keeps one SDK');
}
// A body trickled in small writes is lexed once, not once per write: the head
// pass and the body pass each read a byte about once, so the bytes their
// searches actually move over stay within a small multiple of the body's
// length however the writes are cut. Each body keeps the anchor search open
// as long as it can. Rescanning an unfinished token from its start on every
// write reads it once per write and fails this.
foreach ([
    // 16 KiB of tags, then an attribute quote that never closes.
    'an unclosed quote after many tags' => str_repeat('<a>', 5400) . '<a title="' . str_repeat('x', 65536) . '">',
    // One tag whose attribute list fills the hold limit.
    'one long attribute list' => '<a ' . str_repeat("b='' ", 13000) . '>',
    // A comment with a dash every other byte.
    'a long comment of dashes' => '<html><head></head><body><!--' . str_repeat('-x', 32000) . '--></body></html>',
] as $label => $trickled) {
    $results = [];
    foreach ([16, 1024, strlen($trickled)] as $size) {
        $state = ['mode' => 'head', 'held' => '', 'lex' => [], 'scan' => [], 'journaled' => true];
        $payload = ['head' => '<meta name="injected">', 'bodyStart' => '<i>', 'bodyEnd' => '<b>', 'sdk' => $sdkTag];
        $chunks = str_split($trickled, $size);
        $output = '';
        foreach ($chunks as $index => $chunk) {
            $output .= _stattic_html_insert_filter($state, $payload, $chunk, $index === count($chunks) - 1 ? PHP_OUTPUT_HANDLER_FINAL : 0);
        }
        $scanned = ($state['scan']['lex']['scanned'] ?? 0) + ($state['lex']['scanned'] ?? 0);
        $results[] = $output;
        check($scanned > 0 && $scanned <= 3 * strlen($trickled), "the filter reads {$label} a bounded number of times in " . $size . "-byte writes ({$scanned} bytes for " . strlen($trickled) . ')');
    }
    check(count(array_unique($results)) === 1, "{$label}: the output does not depend on how the writes are cut");
}
// A tag preview token opens the owner's draft tags, so no log keeps it: not on
// a page URL, and not as the SDK loader's own `preview` parameter.
check(
    _stattic_redact_access_secrets('/docs/?a=1&spacefast_tag_preview=tok123&b=2#top') === '/docs/?a=1&spacefast_tag_preview=[redacted]&b=2#top',
    'a page URL keeps no tag preview token'
);
check(
    _stattic_redact_access_secrets('/__spacefast/sdk.js?v=1&preview=tok123') === '/__spacefast/sdk.js?v=1&preview=[redacted]',
    'the SDK loader URL keeps no tag preview token'
);
check(_stattic_redact_access_secrets('/blog/?preview=true') === '/blog/?preview=true', "a page's own preview parameter is not a token");
check(_stattic_redact_access_secrets('/__spacefast/functions/b/0123abcd/eyJhbGciOi.payload.sig/bundle.json') === '/__spacefast/functions/b/0123abcd/[redacted]/bundle.json', 'worker bundle reads redact their signed token');
// A name is matched as PHP reads it into $_GET, so an encoded spelling that
// still opens the drafts is redacted too, and so is every repeat of it.
check(
    _stattic_redact_access_secrets('/p?spacefast%5Ftag%5Fpreview=tok1&spacefast.tag+preview=tok2&x=1') === '/p?spacefast%5Ftag%5Fpreview=[redacted]&spacefast.tag+preview=[redacted]&x=1',
    'an encoded tag preview parameter name keeps no token'
);
check(
    _stattic_redact_access_secrets('/__spacefast/sdk.js?preview=tok1&preview=tok2&%70review=tok3') === '/__spacefast/sdk.js?preview=[redacted]&preview=[redacted]&%70review=[redacted]',
    'every repeat of the SDK loader preview parameter is redacted'
);
check(
    _stattic_redact_access_secrets('/a?__=one&b=2&__=two#frag&__=three') === '/a?__=[redacted]&b=2&__=[redacted]#frag&__=[redacted]',
    'every repeat of a share token is redacted, in the query and the fragment'
);
check(
    _stattic_redact_access_secrets('/a#token=x') === '/a#token=[redacted]' && _stattic_redact_access_secrets('/plain/path') === '/plain/path',
    'a fragment alone is scrubbed and a URL with no pairs is unchanged'
);
// Space Users native sign-in/link completion returns to `/__zero/auth/native`
// with no query params, and never rides nested inside another continuation.
check(
    _stattic_sign_in_return('/__zero/auth/native') === '/__zero/auth/native',
    'Space Users native completion path survives SIWS return sanitization'
);
check(
    _stattic_sign_in_return('/__zero/auth/native?extra=1#frag') === '/__zero/auth/native',
    'Space Users native completion path strips forged query and fragment'
);
check(
    _stattic_leaving_return('/__spacefast/unlock?return=%2F__zero%2Fauth%2Fnative') === '/__spacefast/unlock?return=%2F',
    'Space Users native completion path cannot be nested inside another continuation'
);
// The static lane decides from the version's record alone: a page it lists as
// undecorated gets the engine's tag, any other page and any version without
// the record get none, and nothing is read to find out.
// Analytics on, so the page has something for sdk.js to do.
$trackedSdk = ['config' => ['tracker' => ['src' => '/__spacefast/t.js', 'endpoint' => 'https://beacon.test', 'key' => 'pk']]];
// The owner's privacy banner rides with the tracker; anything unknown is the default.
require_once __DIR__ . '/../engine/runtime/tracker.php';
$bannerFor = static fn (array $tracker): ?string => _stattic_spacefast_tracker_config(['sdk' => ['config' => ['tracker' => $tracker]]])['banner'] ?? null;
check($bannerFor($trackedSdk['config']['tracker']) === 'gdpr', 'a tracker without a banner mode defaults to europe');
check($bannerFor($trackedSdk['config']['tracker'] + ['banner' => 'never']) === 'never', 'the owner\'s banner mode is carried');
check($bannerFor($trackedSdk['config']['tracker'] + ['banner' => 'eu']) === 'gdpr', 'an unknown banner mode is europe');
$recorded = ['sdk' => $trackedSdk, 'inject' => ['undecorated' => [str_repeat('a', 64)]]];
check(_stattic_static_page_sdk_tag($recorded, null, str_repeat('a', 64)) === $sdkTag, 'a page finalize could not decorate gets the engine SDK tag');
check(_stattic_static_page_sdk_tag($recorded, null, str_repeat('b', 64)) === '', 'a decorated page gets no engine SDK tag');
check(_stattic_static_page_sdk_tag(['sdk' => $trackedSdk, 'inject' => null], null, str_repeat('a', 64)) === '', 'a version from before the record gets no engine SDK tag');
// Nothing on (no Comments, bar, Remix, chip, analytics, tags or Users): no tag,
// so a default public live page runs no Spacefast JavaScript at all. A draft
// view still gets it.
check(_stattic_static_page_sdk_tag(['sdk' => ['config' => []], 'inject' => ['undecorated' => [str_repeat('a', 64)]]], null, str_repeat('a', 64)) === '', 'a page with nothing on gets no engine SDK tag');
check(_stattic_static_page_sdk_tag(['sdk' => ['config' => []], 'inject' => ['undecorated' => [str_repeat('a', 64)]]], 'tok', str_repeat('a', 64)) !== '', 'a draft view of it still gets the tag');
// A dynamic response always gets the engine's tag; the version's own baked
// SDK snippet never rides along beside it.
$_SERVER['REQUEST_METHOD'] = 'GET';
$dynamicPayload = _stattic_html_insert_payload(['sdk' => $trackedSdk, 'inject' => ['bodyEnd' => ['<div id="end"></div>', '<script async src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>']]]);
check($dynamicPayload['sdk'] === $sdkTag && $dynamicPayload['bodyEnd'] === '<div id="end"></div>', 'a dynamic response carries the engine SDK tag, not the baked one');

// The injection plan (shared/injection-plan.php). The served version's entry
// wins over the default, an item the entry leaves out is off unless it is
// essential, and a surface list is read against the host the request came on.
$plan = ['v' => 1,
    'default' => ['mode' => 'on', 'items' => ['sdk-tag' => true, 'tracker' => ['live'], 'meta' => true]],
    'versions' => ['ver_off' => ['mode' => 'off', 'items' => ['sdk-tag' => false]]]];
$withPlan = ['sdk' => ['config' => [], 'plan' => $plan], 'inject' => ['platform' => false]];
$planned = _stattic_injection_plan($withPlan, 'ver_live');
check($planned['mode'] === 'on' && $planned['items']['sdk-tag'] && $planned['items']['tracker'] && $planned['items']['meta'], 'a version without its own entry gets the default, and the plan outranks the legacy switches it replaces');
check(!_stattic_injection_plan($withPlan + ['immutable' => true], 'ver_live')['items']['tracker'], 'a live-only item is off on a version host');
$versionPlan = _stattic_injection_plan($withPlan, 'ver_off');
check($versionPlan['mode'] === 'off' && !$versionPlan['items']['sdk-tag'] && !$versionPlan['items']['meta'], "the served version's own entry replaces the default whole");
check($versionPlan['items']['security-headers'] && $versionPlan['items']['access-client'], 'essential items stay on whatever the entry says');
check(!$planned['items']['comments'] && !$planned['items']['snippets'], 'an item the plan leaves out is off');
// A version entry the engine cannot read is off, never the default it would fall back to.
$unreadable = ['sdk' => ['config' => [], 'plan' => ['v' => 1, 'default' => ['mode' => 'on', 'items' => ['sdk-tag' => true]], 'versions' => ['ver_bad' => 'nope']]]];
check(!_stattic_injection_plan($unreadable, 'ver_bad')['items']['sdk-tag'], 'an unreadable version entry is off, not the default');
check(_stattic_injection_plan($unreadable, 'ver_other')['items']['sdk-tag'], 'a version the plan does not name follows the default');
// The engine reads only the section the route PUT and the overlay rebuild, so
// that rebuild must keep the unreadable entry as off rather than drop it.
$kept = ['sdk' => ['config' => [], 'plan' => _stattic_injection_plan_section($unreadable['sdk']['plan'])]];
check(!_stattic_injection_plan($kept, 'ver_bad')['items']['sdk-tag'], 'an unreadable version entry stays off through the rebuilt section');
check(_stattic_injection_plan($kept, 'ver_other')['items']['sdk-tag'], 'the rebuilt section still serves the default to other versions');
// Nested surface lists are dropped without a PHP warning, and the item is off.
$warned = false;
set_error_handler(static function () use (&$warned): bool { $warned = true; return true; });
$nested = _stattic_injection_plan_section(['v' => 1, 'default' => ['mode' => 'on', 'items' => ['tracker' => [['live'], 'version']]], 'versions' => []]);
restore_error_handler();
check(!$warned && $nested['default']['items']['tracker'] === ['version'], 'a nested surface list is dropped without a warning');
check(!array_key_exists('future-item', _stattic_injection_plan(['sdk' => ['config' => [], 'plan' => ['v' => 1, 'default' => ['mode' => 'on', 'items' => ['future-item' => true]], 'versions' => []]]], null)['items']), 'an item the engine does not know is ignored');
// Without a plan, the legacy mapper gives the answers of the switches an
// older control plane sends, plus off for every sdk.js module.
$legacy = static fn (array $serving): array => _stattic_injection_plan($serving, 'ver_x')['items'];
$legacyOn = $legacy(['sdk' => ['config' => []], 'immutable' => true]);
check($legacyOn['sdk-tag'] && $legacyOn['tracker'] && $legacyOn['comments'] && $legacyOn['review'] && $legacyOn['tags-dynamic'] && $legacyOn['meta'], 'a plan-less section that is on leaves every item to what the section carries, on any surface');
foreach ([
    'Space off' => ['sdk' => ['injection' => false, 'config' => ['tracker' => ['src' => '/t.js']]]],
    'version off' => ['sdk' => ['config' => ['tracker' => ['src' => '/t.js']]], 'inject' => ['platform' => false]],
    'a plan with an unknown version' => ['sdk' => ['injection' => false, 'config' => [], 'plan' => ['v' => 3]]],
] as $label => $serving) {
    $items = $legacy($serving + ['users' => ['enabled' => true]]);
    $added = array_keys(array_filter($items, static fn (bool $on, string $id): bool => $on && !in_array(STATTIC_INJECTION_ITEMS[$id], ['essential', 'app', 'author'], true), ARRAY_FILTER_USE_BOTH));
    check($added === [], "{$label}: nothing Spacefast adds is on (" . implode(',', $added) . ')');
    check($items['snippets'] && $items['users-api'], "{$label}: author snippets and the Space's own app stay");
}
check(!$legacy([])['sdk-tag'], 'no SDK section is no SDK tag');
// The section the route PUT and the overlay keep: supported versions only, items reduced to
// booleans and known surfaces.
check(_stattic_injection_plan_section(['v' => 3, 'default' => ['mode' => 'on', 'items' => []]]) === null && _stattic_injection_plan_section(['v' => 1]) === null, 'a plan the engine cannot read is not kept');
check(_stattic_injection_plan_section(['v' => 1, 'default' => ['mode' => 'on', 'items' => ['tracker' => ['live', 'evil'], 'x' => 'yes']], 'versions' => ['ver_a' => 'nope']]) === ['v' => 1, 'default' => ['mode' => 'on', 'items' => ['tracker' => ['live']]], 'versions' => ['ver_a' => ['mode' => 'off', 'items' => []]]], 'a kept plan carries only booleans and known surfaces');
putenv('SPACEFAST_BROWSER_API_URL=https://api.example.test');
$plainHead = '<html><head><title>Page</title></head><body></body></html>';
check(_stattic_normalize_runtime_share_image($plainHead, true, 'page.example.test', '/', 'ver_test', false, true) === $plainHead, 'a public file-Off page keeps the author metadata opt-out when the dashboard restores additions');
check(str_contains(_stattic_normalize_runtime_share_image($plainHead, true, 'page.example.test', '/', 'ver_test', true, true), 'data-spacefast-auto-image="og:image"'), 'the same page restores its fallback when the author permits generated metadata');
putenv('SPACEFAST_BROWSER_API_URL');
// The HTML filter: with `tags-baked` off a dynamic response gets none of the
// version's recorded static tags, but always the author's own snippets.
$staticTag = '<!--spacefast-static:ga:head:start--><script src="https://www.googletagmanager.com/gtag/js?id=G-X"></script><!--spacefast-static:ga:head:end-->';
$offPayload = _stattic_html_insert_payload(['sdk' => ['injection' => false, 'config' => []], 'inject' => ['head' => [$staticTag, '<meta name="author">']]]);
check($offPayload['head'] === '<meta name="author">' && $offPayload['sdk'] === '', 'off drops the static tags and the SDK tag and keeps the author snippet');
check(_stattic_html_insert_payload(['sdk' => ['config' => []], 'inject' => ['head' => [$staticTag]]])['head'] === $staticTag, 'on keeps the static tags');
// A social card URL round-trips the decoded client path: each segment is
// encoded once, so a literal `%`, a space or a `#` in a file name survives the
// API's single decode of the `url` value.
check(
    _stattic_page_screenshot_card_url('https://api.example.test/v1/screenshots/page', 'h.test', '/docs/a%20b #1', 'ver_1')
        === 'https://api.example.test/v1/screenshots/page?url=https%3A%2F%2Fh.test%2Fdocs%2Fa%252520b%2520%25231&version=ver_1',
    'social card URL encodes the decoded path once per segment'
);

// SpacePress manifest and route claiming: `spacepress.hosted.v1` and legacy
// `typedpress.hosted.v1` manifests are SpacePress, and `/identity` is never claimed at the root.
$spacepressRoot = sys_get_temp_dir() . '/stattic-spacepress-manifest-' . bin2hex(random_bytes(4));
mkdir($spacepressRoot);
foreach (['{"format":"zero.v2"}', '{"format":', str_repeat('[', 40) . str_repeat(']', 40)] as $manifestBody) {
    file_put_contents($spacepressRoot . '/manifest.json', $manifestBody);
    check(_stattic_spacepress_manifest($spacepressRoot) === null, 'a non-SpacePress manifest is not SpacePress: ' . substr($manifestBody, 0, 24));
}
file_put_contents($spacepressRoot . '/manifest.json', '{"format":"typedpress.hosted.v1","appHash":"a"}');
$tpManifest = _stattic_spacepress_manifest($spacepressRoot);
check(($tpManifest['appHash'] ?? null) === 'a', 'legacy typedpress.hosted.v1 manifest stays recognized for pre-cutover Spaces');
check(_stattic_spacepress_path_claimed('/identity', $tpManifest), 'legacy typedpress.hosted.v1 claims /identity');
check(_stattic_spacepress_path_claimed('/identity/login', $tpManifest), 'legacy typedpress.hosted.v1 claims /identity/*');
check(_stattic_spacepress_path_claimed('/typedpress-admin', $tpManifest), 'legacy typedpress.hosted.v1 claims /typedpress-admin');
check(_stattic_spacepress_path_claimed('/typedpress-admin/posts', $tpManifest), 'legacy typedpress.hosted.v1 claims /typedpress-admin/*');
check(_stattic_spacepress_path_claimed('/__tp/assets/client.js', $tpManifest), 'legacy typedpress.hosted.v1 claims /__tp/*');
check(_stattic_spacepress_path_claimed('/wp-json/typedpress-identity/v1/session', $tpManifest), 'legacy typedpress.hosted.v1 claims /wp-json/typedpress-identity/*');
check(_stattic_spacepress_path_claimed('/wp-json/typedpress/v1/actions/ping', $tpManifest), 'legacy typedpress.hosted.v1 claims /wp-json/typedpress/v1/*');
check(_stattic_spacepress_uses_legacy_prefix($tpManifest, []), 'legacy typedpress.hosted.v1 uses legacy prefix');
file_put_contents($spacepressRoot . '/manifest.json', '{"format":"spacepress.hosted.v1","appHash":"a","pagePaths":["/","/posts/:slug"],"routes":[{"path":"/api/custom/*rest"}]}');
$spManifest = _stattic_spacepress_manifest($spacepressRoot);
check(($spManifest['appHash'] ?? null) === 'a', 'a SpacePress manifest is read');
check(!_stattic_spacepress_uses_legacy_prefix($spManifest, []), 'native SpacePress defaults to Atomic table prefix');
check(_stattic_spacepress_uses_legacy_prefix($spManifest, ['legacy_prefix' => true]), 'upgraded SpacePress with legacy_prefix keeps sfz_<sha>_ prefix');
check(_stattic_spacepress_uses_legacy_prefix($spManifest, ['zero_generation' => 'tp_v1']), 'pre-sync tp_v1 overlay keeps sfz_<sha>_ prefix');
check(str_contains(_stattic_spacepress_wp_bootstrap('/priv', 'spc_1', 'ver_1', false, true), "'legacy_prefix' => true"), 'SpacePress worker bootstrap carries legacy_prefix into child authority');
check(!str_contains(_stattic_spacepress_wp_bootstrap('/priv', 'spc_1', 'ver_1', false, false), 'legacy_prefix'), 'native SpacePress worker bootstrap omits legacy_prefix');
check(_stattic_spacepress_same_variables(['B' => '2', 'A' => '1'], ['A' => '1', 'B' => '2']), 'SpacePress variable sets match in any order');
check(!_stattic_spacepress_same_variables(['A' => '1.0'], ['A' => '1']), 'SpacePress variable sets compare numeric strings exactly');
check(!_stattic_spacepress_same_variables(['A' => '1e3'], ['A' => '1000']), 'SpacePress variable sets compare exponent strings exactly');
check(!_stattic_spacepress_same_variables(['A' => '1'], ['A' => '1', 'B' => '2']), 'SpacePress variable sets differ by a missing name');
check(_stattic_spacepress_path_claimed('/wp-json/spacepress/v1/actions/ping', $spManifest), 'SpacePress claims /wp-json/spacepress/v1/*');
check(_stattic_spacepress_path_claimed('/wp-json/spacepress-identity/v1/session', $spManifest), 'SpacePress claims /wp-json/spacepress-identity/v1/*');
check(_stattic_spacepress_path_claimed('/__spacefast/auth/login', $spManifest), 'SpacePress claims /__spacefast/auth/*');
check(_stattic_spacepress_path_claimed('/wp-admin/new/posts', $spManifest), 'SpacePress claims /wp-admin/new/*');
check(_stattic_spacepress_path_claimed('/posts/hello-world', $spManifest), 'SpacePress claims declared dynamic pagePaths');
check(_stattic_spacepress_path_claimed('/api/custom/a/b', $spManifest), 'SpacePress claims declared splat routes');
check(!_stattic_spacepress_path_claimed('/identity', $spManifest), 'SpacePress never claims /identity at root');
check(!_stattic_spacepress_path_claimed('/identity/account', $spManifest), 'SpacePress never claims /identity/* at root');
check(!_stattic_spacepress_path_claimed('/typedpress-admin', $spManifest), 'SpacePress never claims /typedpress-admin');
check(!_stattic_spacepress_path_claimed('/__tp/assets/client.js', $spManifest), 'SpacePress never claims /__tp/*');
check(!_stattic_spacepress_path_claimed('/unclaimed-page', $spManifest), 'SpacePress leaves unclaimed paths for CF Workers / SPA / 404');
check(_stattic_spacepress_html_insert_path_allowed('/', $spManifest), 'SpacePress allows HTML injection on root page');
check(_stattic_spacepress_html_insert_path_allowed('/posts/hello-world', $spManifest), 'SpacePress allows HTML injection on declared page routes');
check(_stattic_spacepress_html_insert_path_allowed('/identity/account', $spManifest), 'native SpacePress allows HTML injection on app-declared /identity pages');
foreach (['/wp-json', '/wp-json/spacepress/v1/actions/ping', '/wp-admin', '/wp-admin/new', '/wp-admin/new/posts', '/WP-ADMIN/new/posts', '/__spacefast/auth', '/__spacefast/auth/login', '/about.md', '/posts/hello.MD'] as $excludedPath) {
    check(!_stattic_spacepress_html_insert_path_allowed($excludedPath, $spManifest), 'SpacePress excludes ' . $excludedPath . ' from HTML injection');
}
foreach (['/typedpress-admin', '/typedpress-admin/posts', '/identity', '/identity/login', '/__tp/assets/client.js'] as $legacyExcludedPath) {
    check(!_stattic_spacepress_html_insert_path_allowed($legacyExcludedPath, $tpManifest), 'legacy TypedPress excludes ' . $legacyExcludedPath . ' from HTML injection');
}
check(!_stattic_spacepress_is_prerendering(), 'prerendering is false when no Prebuilt class is loaded');
if (!class_exists('\TypedPress\Render\Prebuilt', false)) {
    eval('namespace TypedPress\Render; final class Prebuilt { public static bool $active = false; public static function prerendering(): bool { return self::$active; } }');
}
\TypedPress\Render\Prebuilt::$active = false;
check(!_stattic_spacepress_is_prerendering(), 'legacy TypedPress Prebuilt::prerendering() false keeps injection enabled');
\TypedPress\Render\Prebuilt::$active = true;
check(_stattic_spacepress_is_prerendering(), 'legacy TypedPress Prebuilt::prerendering() true suppresses injection on prerender loopbacks');
\TypedPress\Render\Prebuilt::$active = false;
unlink($spacepressRoot . '/manifest.json');
rmdir($spacepressRoot);

// --- the whole-Space role a TypedPress app lends on each request -------------

require_once __DIR__ . '/../engine/shared/space-roles.php';
foreach ([
    [[], 'viewer', null],
    [['page.view'], 'viewer', 'subscriber'],
    [['page.view', 'comments.read', 'comments.write'], 'commenter', 'subscriber'],
    [['page.view', 'content.publish'], 'editor', 'editor'],
    [['comments.write', 'access.manage'], 'manager', 'administrator'],
] as [$capabilities, $expected, $expectedWpRole]) {
    check(_stattic_space_role_for_capabilities($capabilities) === $expected, 'space role: ' . json_encode($capabilities) . ' is ' . $expected);
    check(_stattic_wordpress_role_for_capabilities($capabilities) === $expectedWpRole, 'wp role: ' . json_encode($capabilities) . ' is ' . var_export($expectedWpRole, true));
}
$wholeSpaceGrant = static fn (string $id, string $subject, array $capabilities, array $extra = []): array => [
    'id' => $id,
    'generation' => 1,
    'audience' => ['kind' => 'external', 'issuer' => 'spacefast-share', 'subject' => $subject],
    'resources' => ['include' => ['/**'], 'exclude' => []],
    'capabilities' => $capabilities,
    'constraints' => [],
    'target' => ['kind' => 'live'],
    'source' => ['kind' => 'system', 'reference' => 'role-test:' . $id],
    ...$extra,
];
$roleAuthority = static fn (string $subject): string => 'external:' . hash('sha256', "spacefast-share\0" . $subject);
$roleProjection = _stattic_compile_authorization_projection([
    'generation' => 1,
    'sessionVersion' => 0,
    'fence' => 'none',
    'acquireUrl' => 'https://access.spacefast.test/acquire/role-test',
    'spaceClaimed' => true,
    'grants' => [
        $wholeSpaceGrant('grt_manager', 'manager', ['page.view', 'comments.read', 'comments.write', 'content.publish', 'access.manage']),
        $wholeSpaceGrant('grt_viewer', 'viewer', ['page.view']),
        // Two Grants that each fall short of a role never add up to one.
        $wholeSpaceGrant('grt_split_view', 'split', ['page.view']),
        $wholeSpaceGrant('grt_split_publish', 'split', ['content.publish']),
        // Access to one folder, one preview, or a few uses is not a role in the app.
        $wholeSpaceGrant('grt_folder', 'folder', ['page.view', 'content.publish', 'access.manage'], ['resources' => ['include' => ['/notes/**'], 'exclude' => []]]),
        $wholeSpaceGrant('grt_excluding', 'excluding', ['page.view', 'access.manage'], ['resources' => ['include' => ['/**'], 'exclude' => ['/admin/**']]]),
        $wholeSpaceGrant('grt_preview', 'preview', ['page.view', 'access.manage'], ['target' => ['kind' => 'branch', 'branch' => 'feature']]),
        $wholeSpaceGrant('grt_limited', 'limited', ['page.view', 'access.manage'], ['constraints' => ['maxUses' => 3]]),
        $wholeSpaceGrant('grt_lapsed', 'lapsed', ['page.view', 'access.manage'], ['constraints' => ['expiresAt' => '2001-01-01T00:00:00Z']]),
        $wholeSpaceGrant('grt_needs_email', 'unverified', ['page.view', 'content.publish'], ['constraints' => ['requireVerifiedEmail' => true]]),
    ],
]);
check(is_array($roleProjection), 'space role: the fixture projection compiles');
if (is_array($roleProjection)) {
    $roleOf = static fn (string $subject, bool $verified = false): ?string => _stattic_whole_space_role(
        $roleProjection,
        [$roleAuthority($subject)],
        $verified ? [$roleAuthority($subject)] : []
    );
    check($roleOf('manager') === 'manager', 'space role: a whole-Space manager Grant lends manager');
    check($roleOf('viewer') === 'viewer', 'space role: a whole-Space viewer Grant lends viewer');
    check($roleOf('split') === 'viewer', 'space role: capabilities never combine across Grants');
    foreach (['folder', 'excluding', 'preview', 'limited', 'lapsed'] as $subject) {
        check($roleOf($subject) === null, 'space role: no role from a ' . $subject . ' Grant');
    }
    check($roleOf('unverified') === null && $roleOf('unverified', true) === 'editor', 'space role: a Grant that needs a verified email lends only to a verified session');
    check($roleOf('nobody') === null, 'space role: an account with no Grant holds no role');
    check(_stattic_whole_space_role($roleProjection, [$roleAuthority('manager'), $roleAuthority('viewer')], []) === 'manager', 'space role: the strongest single Grant decides');
}

// --- real-authority Space sessions: capped authorities, ended session ids ---

$capGrant = static fn (string $id, array $audience, array $capabilities): array => [
    'id' => $id,
    'generation' => 1,
    'audience' => $audience,
    'resources' => ['include' => ['/**'], 'exclude' => []],
    'capabilities' => $capabilities,
    'constraints' => [],
    'target' => ['kind' => 'live'],
    'source' => ['kind' => 'system', 'reference' => 'cap-test:' . $id],
];
$capSid = str_repeat('a', 64);
$capOtherSid = str_repeat('b', 64);
$capRaw = [
    'generation' => 1,
    'sessionVersion' => 0,
    'sessionKey' => str_repeat('cd', 32),
    'fence' => 'none',
    'acquireUrl' => 'https://access.spacefast.test/acquire/cap-test',
    'accessPage' => [
        'displayName' => null,
        'accountUrl' => null,
        'connections' => [],
        'exchange' => ['passwordUrl' => 'https://access.spacefast.test/p', 'requestUrl' => 'https://access.spacefast.test/r', 'credential' => str_repeat('y', 32)],
    ],
    'spaceClaimed' => true,
    'teamId' => 'team_cap',
    'membershipEpoch' => 0,
    'grants' => [
        $capGrant('grt_cap_team', ['kind' => 'team', 'teamId' => 'team_cap'], ['page.view', 'comments.read', 'comments.write', 'content.publish', 'access.manage']),
        $capGrant('grt_cap_person_publish', ['kind' => 'person', 'personId' => 'per_cap'], ['content.publish']),
    ],
];
$capProjection = _stattic_compile_authorization_projection($capRaw);
check(is_array($capProjection), 'real-authority: the fixture projection compiles');
check(
    _stattic_compile_authorization_projection([...$capRaw, 'endedSessions' => ['not-a-session']]) === null
        && _stattic_compile_authorization_projection([...$capRaw, 'endedSessions' => array_fill(0, 1025, $capSid)]) === null,
    'real-authority: a malformed or oversized ended-session list refuses the projection'
);
if (is_array($capProjection)) {
    $spaceOriginCap = ['page.view', 'comments.read', 'comments.write'];
    $decide = static fn (array $authorities, array $caps = []): array => _stattic_grant_decision(
        $capProjection, '/', ['kind' => 'live'], $authorities, [], '', '', false, true, authorityCapabilities: $caps
    )['capabilities'];
    $uncapped = $decide(['member:mem_cap']);
    sort($uncapped);
    check(in_array('access.manage', $uncapped, true), 'real-authority: an uncapped member session holds what its Grant gives');
    $capped = $decide(['member:mem_cap'], ['member:mem_cap' => $spaceOriginCap]);
    sort($capped);
    check($capped === ['comments.read', 'comments.write', 'page.view'], 'real-authority: the Space-origin cap holds a manager Grant to view and comment');
    check(
        $decide(['person:per_cap'], ['person:per_cap' => $spaceOriginCap]) === [],
        'real-authority: a Grant whose capabilities the cap removes entirely admits nothing'
    );
    check(
        $decide(['member:mem_cap', 'person:per_cap'], ['person:per_cap' => $spaceOriginCap]) !== []
            && !in_array('content.publish', $decide(['member:mem_cap', 'person:per_cap'], ['member:mem_cap' => $spaceOriginCap, 'person:per_cap' => $spaceOriginCap]), true),
        'real-authority: each authority is capped on its own, and caps never add up to more'
    );
    $narrowed = $decide(['member:mem_cap'], ['member:mem_cap' => ['page.view']]);
    check($narrowed === ['page.view'], 'real-authority: the cap never exceeds the consented capabilities');

    // A session signed under the cap carries it in its signed claims, and the
    // claim version an older engine refuses.
    $capServing = ['space_id' => 'spc_cap', 'authorization' => [...$capProjection, 'sessionKey' => str_repeat('cd', 32)]];
    $GLOBALS['SPACEFAST_PAGE_SERVING'] = $capServing;
    $now = time();
    $entry = static fn (string $reference, ?array $cap, ?string $origin = null): array => [
        'reference' => $reference,
        'generation' => (string) _stattic_authority_generation($capProjection, $reference),
        'emailVerifiedUntil' => null,
        'openedAt' => $now,
        'lastSeenAt' => $now,
        ...($cap !== null ? ['capabilities' => $cap] : []),
        ...($origin !== null ? ['origin' => $origin] : []),
    ];
    $capClaims = [
        'v' => 1,
        'sid' => $capSid,
        'principal' => 'account:ps1_cap',
        'authorities' => [$entry('member:mem_cap', $spaceOriginCap), $entry('person:per_cap', $spaceOriginCap, $capOtherSid)],
        'sessionVersion' => 0,
        'accessGeneration' => 0,
        'spaceId' => 'spc_cap',
        'host' => 'cap.test',
        'iat' => $now,
        'exp' => $now + 900,
    ];
    $capCookie = _stattic_access_session_encode($capServing, 'cap.test', $capClaims);
    $decoded = is_string($capCookie) ? _stattic_access_session_decode($capServing, 'cap.test', $capCookie) : null;
    $payload = is_string($capCookie)
        ? json_decode(_stattic_base64url_decode(explode('.', substr($capCookie, strlen('sfv2_')))[0]), true)
        : null;
    check(
        is_array($decoded) && ($payload['v'] ?? null) === 2
            && ($decoded['authorities'][0]['capabilities'] ?? null) === $spaceOriginCap
            && !array_key_exists('origin', $decoded['authorities'][0])
            && ($decoded['authorities'][1]['origin'] ?? null) === $capOtherSid,
        'real-authority: a capped session is signed as claim version 2 with its cap, and a carried authority keeps the session that acquired it'
    );
    check(
        _stattic_identity_authority_capabilities(['authorityEntries' => $decoded['authorities'] ?? []]) === [
            'member:mem_cap' => $spaceOriginCap,
            'person:per_cap' => $spaceOriginCap,
        ],
        'real-authority: the session identity names each capped authority'
    );
    // Ending a session drops what it acquired, and only that.
    $endedRaw = _stattic_compile_authorization_projection([...$capRaw, 'endedSessions' => [$capOtherSid]]);
    $remaining = is_array($endedRaw) && is_array($decoded) ? _stattic_access_session_unended_entries($decoded, $endedRaw) : null;
    check(
        is_array($remaining) && array_column($remaining, 'reference') === ['member:mem_cap'],
        'real-authority: an ended session id ends the authorities that session acquired'
    );
    $allEnded = _stattic_compile_authorization_projection([...$capRaw, 'endedSessions' => [$capSid, $capOtherSid]]);
    check(
        is_array($allEnded) && is_array($decoded) && _stattic_access_session_unended_entries($decoded, $allEnded) === [],
        'real-authority: ending every session the authorities came from leaves the session nothing'
    );
    // Past the list's bound, a cutoff ends every capped authority opened at or
    // before it, and leaves an uncapped one (another lane) alone.
    $cutoffRaw = _stattic_compile_authorization_projection([...$capRaw, 'endedBefore' => $now]);
    $withUncapped = is_array($decoded)
        ? [...$decoded, 'authorities' => [...$decoded['authorities'], $entry('member:mem_other', null)]]
        : null;
    $afterCutoff = is_array($cutoffRaw) && is_array($withUncapped) ? _stattic_access_session_unended_entries($withUncapped, $cutoffRaw) : null;
    check(
        is_array($afterCutoff) && array_column($afterCutoff, 'reference') === ['member:mem_other'],
        'real-authority: an overflow cutoff ends every capped authority opened before it, early and never late'
    );
    $earlierCutoff = _stattic_compile_authorization_projection([...$capRaw, 'endedBefore' => $now - 60]);
    check(
        is_array($earlierCutoff) && is_array($decoded) && count(_stattic_access_session_unended_entries($decoded, $earlierCutoff)) === 2,
        'real-authority: a session opened after the cutoff keeps its authorities'
    );
    check(
        _stattic_compile_authorization_projection([...$capRaw, 'endedBefore' => 'soon']) === null,
        'real-authority: a malformed cutoff refuses the projection'
    );
    // A handoff's `spaceOrigin` is validated before anything is opened.
    check(
        _stattic_handoff_capability_cap([]) === null
            && _stattic_handoff_capability_cap(['spaceOrigin' => ['authorities' => ['member:mem_cap'], 'capabilities' => $spaceOriginCap]]) === $spaceOriginCap
            && _stattic_handoff_capability_cap(['spaceOrigin' => ['authorities' => ['member:mem_cap'], 'capabilities' => ['root']]]) === false
            && _stattic_handoff_capability_cap(['spaceOrigin' => ['authorities' => [], 'capabilities' => $spaceOriginCap]]) === false,
        'real-authority: a handoff names a valid cap and real authorities, or is refused'
    );
    check(
        _stattic_callback_authorities(['claims' => [
            'authorities' => ['external:' . str_repeat('e', 64)],
            'spaceOrigin' => ['authorities' => ['member:mem_cap', 'person:per_cap'], 'capabilities' => $spaceOriginCap],
        ]]) === ['member:mem_cap', 'person:per_cap'],
        'real-authority: a capped handoff opens its real authorities, never the consent authority it names for older engines'
    );
    // Merging an uncapped handoff for an already-capped authority preserves the
    // existing cap (and origin); merging two capped handoffs keeps their intersection.
    $mergedUncapped = _stattic_merge_authority_lru(
        [$entry('member:mem_cap', $spaceOriginCap, $capOtherSid)],
        ['member:mem_cap'],
        $capProjection,
        true,
        $now + 10,
        null,
        null,
        null
    );
    check(
        count($mergedUncapped) === 1
            && ($mergedUncapped[0]['capabilities'] ?? null) === $spaceOriginCap
            && ($mergedUncapped[0]['origin'] ?? null) === $capOtherSid,
        'real-authority: an uncapped merge never strips an existing authority cap or origin'
    );
    $mergedNarrower = _stattic_merge_authority_lru(
        [$entry('member:mem_cap', $spaceOriginCap, $capOtherSid)],
        ['member:mem_cap'],
        $capProjection,
        true,
        $now + 10,
        null,
        ['page.view', 'access.manage'],
        $capSid
    );
    check(
        count($mergedNarrower) === 1
            && ($mergedNarrower[0]['capabilities'] ?? null) === ['page.view']
            && ($mergedNarrower[0]['origin'] ?? null) === $capSid,
        'real-authority: merging two capped entries intersects their capability caps'
    );
    // Ending an account session whose cookie also carries a guest link authority
    // drops the account identity back to anonymous while keeping the link alive.
    $capWithLinkRaw = [
        ...$capRaw,
        'grants' => [
            ...$capRaw['grants'],
            [
                'id' => 'grt_cap_link',
                'generation' => 1,
                'audience' => ['kind' => 'link', 'linkId' => 'lnk_cap'],
                'resources' => ['include' => ['/**'], 'exclude' => []],
                'capabilities' => ['page.view'],
                'constraints' => [],
                'target' => ['kind' => 'live'],
                'source' => ['kind' => 'managed', 'reference' => 'grt_cap_link'],
            ],
        ],
    ];
    $capWithLinkProjection = _stattic_compile_authorization_projection([
        ...$capWithLinkRaw,
        'endedSessions' => [$capOtherSid],
    ]);
    $capLinkBase = sys_get_temp_dir() . '/sf-cap-link-' . bin2hex(random_bytes(6));
    $capLinkTmp = $capLinkBase . '/.stattic/storage';
    mkdir($capLinkTmp, 0700, true);
    $prevPrivateRoot = $GLOBALS['SPACEFAST_ACCESS_PRIVATE_ROOT'] ?? null;
    $GLOBALS['SPACEFAST_ACCESS_PRIVATE_ROOT'] = $capLinkTmp;
    try {
        check(is_array($capWithLinkProjection), 'real-authority: link+account projection compiles');
        if (is_array($capWithLinkProjection)) {
            $linkServing = ['space_id' => 'spc_cap', 'authorization' => [...$capWithLinkProjection, 'sessionKey' => str_repeat('cd', 32)]];
            $GLOBALS['SPACEFAST_PAGE_SERVING'] = $linkServing;
            $linkClaims = [
                'v' => 1,
                'sid' => $capSid,
                'principal' => 'account:ps1_cap',
                'profile' => ['name' => 'Cap Owner'],
                'authorities' => [
                    [
                        'reference' => 'member:mem_cap',
                        'generation' => (string) _stattic_authority_generation($capWithLinkProjection, 'member:mem_cap'),
                        'emailVerifiedUntil' => null,
                        'openedAt' => $now,
                        'lastSeenAt' => $now,
                        'capabilities' => $spaceOriginCap,
                        'origin' => $capOtherSid,
                    ],
                    [
                        'reference' => 'link:lnk_cap',
                        'generation' => (string) _stattic_authority_generation($capWithLinkProjection, 'link:lnk_cap'),
                        'emailVerifiedUntil' => null,
                        'openedAt' => $now,
                        'lastSeenAt' => $now,
                    ],
                ],
                'sessionVersion' => 0,
                'accessGeneration' => 0,
                'spaceId' => 'spc_cap',
                'host' => 'cap.test',
                'iat' => $now,
                'exp' => $now + 900,
            ];
            _stattic_access_session_record_write($capLinkTmp, $capSid, [
                'sid' => $capSid,
                'spaceId' => 'spc_cap',
                'openedAt' => $now,
                'lastSeenAt' => $now,
            ]);
            $mixedCookie = _stattic_access_session_encode($linkServing, 'cap.test', $linkClaims);
            $verifiedMixed = is_string($mixedCookie)
                ? _stattic_access_session_verify($mixedCookie, $linkServing, 'cap.test')
                : null;
            check(
                is_array($verifiedMixed)
                    && ($verifiedMixed['authorities'] ?? null) === ['link:lnk_cap']
                    && ($verifiedMixed['sessionRecord']['principal'] ?? null) === STATTIC_SESSION_PRINCIPAL_ANONYMOUS
                    && !isset($verifiedMixed['profile']),
                'real-authority: ending the account session clears the account principal when only a guest link remains'
            );
        }
    } finally {
        if ($prevPrivateRoot === null) {
            unset($GLOBALS['SPACEFAST_ACCESS_PRIVATE_ROOT']);
        } else {
            $GLOBALS['SPACEFAST_ACCESS_PRIVATE_ROOT'] = $prevPrivateRoot;
        }
        foreach (glob($capLinkTmp . '/sessions/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($capLinkTmp . '/sessions');
        @rmdir($capLinkTmp);
        @rmdir($capLinkBase . '/.stattic');
        @rmdir($capLinkBase);
    }
    unset($GLOBALS['SPACEFAST_PAGE_SERVING']);
}

// --- Zero v2 version state and advisory lock integration ----------------------------
require_once __DIR__ . '/../engine/deprecated/zero-v2/zero-v2.php';
require_once __DIR__ . '/../engine/shared/lock.php';
$zeroStateRoot = realpath(sys_get_temp_dir()) . '/sf-zero-state-' . bin2hex(random_bytes(5));
$zeroPrivateRoot = $zeroStateRoot . '/.stattic/storage';
$zeroVersionRoot = $zeroPrivateRoot . '/spaces/spc_zstate/versions/ver_1';
mkdir($zeroVersionRoot . '/.zero-compiled', 0775, true);
check(_stattic_zero_v2_version_state($zeroVersionRoot) === 'absent', 'zero v2 state is absent without manifest.json');
file_put_contents($zeroVersionRoot . '/.zero-compiled/manifest.json', '{}');
check(_stattic_zero_v2_version_state($zeroVersionRoot) === 'uninitialized', 'zero v2 state is uninitialized with manifest.json but no ready.json');
file_put_contents($zeroVersionRoot . '/.zero-compiled/ready.json', '{"version_id":"ver_1"}');
check(_stattic_zero_v2_version_state($zeroVersionRoot) === 'ready', 'zero v2 state is ready once ready.json exists');

$lockHandle1 = _stattic_zero_v2_lock($zeroPrivateRoot, 'spc_zstate');
$lockPath = $zeroPrivateRoot . '/spaces/spc_zstate/zero-v2-finalize.lock';
$registry = &_stattic_lock_registry();
check(is_resource($lockHandle1) && isset($registry[$lockPath]) && $registry[$lockPath]['depth'] === 1, 'zero v2 lock acquires through _stattic_lock_acquire registry');
$lockHandle2 = _stattic_zero_v2_lock($zeroPrivateRoot, 'spc_zstate');
check($lockHandle2 === $lockHandle1 && $registry[$lockPath]['depth'] === 2, 'zero v2 lock re-enters cleanly via _stattic_lock_acquire');
_stattic_lock_release($lockHandle2);
check(isset($registry[$lockPath]) && $registry[$lockPath]['depth'] === 1, 'nested zero v2 lock release decrements depth');
_stattic_lock_release($lockHandle1);
check(!isset($registry[$lockPath]), 'outermost zero v2 lock release clears registry entry');
@unlink($lockPath);
@unlink($zeroVersionRoot . '/.zero-compiled/ready.json');
@unlink($zeroVersionRoot . '/.zero-compiled/manifest.json');
@rmdir($zeroVersionRoot . '/.zero-compiled');
@rmdir($zeroVersionRoot);
@rmdir($zeroPrivateRoot . '/spaces/spc_zstate/versions');
@rmdir($zeroPrivateRoot . '/spaces/spc_zstate');
@rmdir($zeroPrivateRoot . '/spaces');
@rmdir($zeroPrivateRoot);
@rmdir($zeroStateRoot . '/.stattic');
@rmdir($zeroStateRoot);

// --- content-page.php does not leak Space globals on non-match ----------------------
require_once __DIR__ . '/../engine/deprecated/content/content-page.php';
$cpRoot = realpath(sys_get_temp_dir()) . '/sf-content-page-globals-' . bin2hex(random_bytes(5));
$cpPrivate = $cpRoot . '/.stattic/storage';
mkdir($cpPrivate . '/spaces/spc_cp', 0775, true);
file_put_contents($cpRoot . '/wp-load.php', "<?php\n");
file_put_contents($cpPrivate . '/spaces/spc_cp/wordpress-routes.json', json_encode(['/missing' => ['postId' => 99, 'postType' => 'page']]));
$savedReentry = $GLOBALS['SPACEFAST_RUNTIME_DOCUMENT_ROOT_REENTRY'] ?? null;
unset(
    $GLOBALS['SPACEFAST_RUNTIME_DOCUMENT_ROOT_REENTRY'],
    $GLOBALS['SPACEFAST_CONTENT_SPACE_ID'],
    $GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'],
    $GLOBALS['SPACEFAST_CONTENT_PUBLIC_PAGE_REQUEST'],
    $GLOBALS['SPACEFAST_CONTENT_PINNED_MODEL_REVISION'],
);
$fallbackResult = _stattic_wordpress_fallback_try_serve(
    ['private_root' => $cpPrivate, 'space_id' => 'spc_cp', 'version_id' => 'ver_1', 'serving' => []],
    '/missing',
    'GET'
);
check(
    $fallbackResult === false
        && !isset($GLOBALS['SPACEFAST_CONTENT_SPACE_ID'])
        && !isset($GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'])
        && !isset($GLOBALS['SPACEFAST_CONTENT_PINNED_MODEL_REVISION']),
    'content-page fallback restores Space globals when wp-load declines to match'
);
if ($savedReentry !== null) {
    $GLOBALS['SPACEFAST_RUNTIME_DOCUMENT_ROOT_REENTRY'] = $savedReentry;
}
@unlink($cpPrivate . '/spaces/spc_cp/wordpress-routes.json');
@rmdir($cpPrivate . '/spaces/spc_cp');
@rmdir($cpPrivate . '/spaces');
@rmdir($cpPrivate);
@rmdir($cpRoot . '/.stattic');
@unlink($cpRoot . '/wp-load.php');
@rmdir($cpRoot);

// --- Zero v2 post-response Action Scheduler drain -----------------------------------
// A child process, so its WordPress and Action Scheduler stand-ins stay out of this file.
$zeroDrainScript = <<<'PHP'
<?php
declare(strict_types=1);

require_once $argv[1] . '/shared/context.php';
require_once $argv[1] . '/shared/storage.php';
require_once $argv[1] . '/shared/artifacts.php';
require_once $argv[1] . '/shared/http.php';
require_once $argv[1] . '/deprecated/zero-v2/zero-v2.php';

$GLOBALS['test_filters'] = [];
$GLOBALS['test_user'] = 0;
function add_filter(string $tag, callable|string $fn, int $priority = 10, int $args = 1): bool {
    $GLOBALS['test_filters'][$tag][] = $fn;
    return true;
}
function remove_filter(string $tag, callable|string $fn, int $priority = 10): bool {
    foreach ($GLOBALS['test_filters'][$tag] ?? [] as $id => $candidate) {
        if ($candidate === $fn) unset($GLOBALS['test_filters'][$tag][$id]);
    }
    return true;
}
function apply_filters(string $tag, mixed $value, mixed ...$args): mixed {
    foreach ($GLOBALS['test_filters'][$tag] ?? [] as $fn) $value = $fn($value, ...$args);
    return $value;
}
function get_current_user_id(): int { return $GLOBALS['test_user']; }
function wp_set_current_user(int $id): void { $GLOBALS['test_user'] = $id; }
final class ActionScheduler {
    public static int $runs = 0;
    public static ?Closure $job = null;
    public static function store(): object { return new class { public function has_pending_actions_due(): bool { return true; } }; }
    public static function runner(): object { return new class { public function run(string $context): void { ActionScheduler::$runs++; (ActionScheduler::$job)(); } }; }
}

$tmp = realpath(sys_get_temp_dir()) . '/sf-zero-drain-' . bin2hex(random_bytes(5));
$privateRoot = $tmp . '/.stattic/storage';
$spaceId = 'spc_zero_drain';
$spaceRoot = $privateRoot . '/spaces/' . $spaceId;
foreach (['ver_a', 'ver_b'] as $version) {
    mkdir($spaceRoot . '/versions/' . $version . '/.zero-compiled', 0775, true);
    file_put_contents($spaceRoot . '/versions/' . $version . '/.zero-compiled/ready.json', '{}');
}
$live = static function (string $version) use ($spaceRoot): void {
    $overlay = 'overlay-' . bin2hex(random_bytes(3)) . '.php';
    file_put_contents($spaceRoot . '/' . $overlay, '<?php return ' . var_export([
        'schema' => STATTIC_RUNTIME_ARTIFACT_SCHEMA_MAX,
        'open' => true,
        'zero_generation' => 'v2',
        'versions' => ['production' => $version],
    ], true) . ";\n");
    file_put_contents($spaceRoot . '/space.json', json_encode(['schema' => STATTIC_RUNTIME_ARTIFACT_SCHEMA_MAX, 'overlay' => $overlay]));
};
$results = [];
$drain = static function (float $seconds = 5.0) use ($privateRoot, $spaceId): int {
    $before = ActionScheduler::$runs;
    _stattic_zero_v2_drain($privateRoot, $spaceId, 'ver_a', $seconds);
    return ActionScheduler::$runs - $before;
};
$lockFree = static function () use ($spaceRoot): bool {
    $handle = fopen($spaceRoot . '/zero-v2-worker.lock', 'c+');
    $free = flock($handle, LOCK_EX | LOCK_NB);
    fclose($handle);
    return $free;
};
ActionScheduler::$job = static function (): void {};
$live('ver_a');

// FPM did not confirm the response as sent: the jobs wait for the worker.
_stattic_response_finished_before_deferred(false);
$results['unconfirmed response skips'] = $drain() === 0;
_stattic_response_finished_before_deferred(true);

// Production moved to another version after this request bound ver_a.
$live('ver_b');
$results['version skew skips'] = $drain() === 0 && $lockFree();
$live('ver_a');

// The worker holds the lock: skip at once rather than wait.
$held = fopen($spaceRoot . '/zero-v2-worker.lock', 'c+');
flock($held, LOCK_EX);
$started = microtime(true);
$results['held worker lock skips without waiting'] = $drain() === 0 && microtime(true) - $started < 1;
flock($held, LOCK_UN);
fclose($held);

// Jobs see no visitor; the request's identity returns afterwards.
wp_set_current_user(77);
$_COOKIE = ['__Host-spacefast_session' => 'secret'];
$_SERVER['HTTP_COOKIE'] = '__Host-spacefast_session=secret';
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer secret';
$GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'] = ['subject' => 'usr_visitor'];
$GLOBALS['SPACEFAST_SPACE_USERS_AUTH'] = ['userId' => 'usr_visitor'];
$seen = [];
ActionScheduler::$job = static function () use (&$seen): void {
    $seen = [
        'user' => get_current_user_id(),
        'determined' => apply_filters('determine_current_user', 77),
        'cookies' => $_COOKIE,
        'headers' => [$_SERVER['HTTP_COOKIE'] ?? null, $_SERVER['HTTP_AUTHORIZATION'] ?? null],
        'principal' => $GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'] ?? null,
        // Pinned to null, so Space Users never re-reads the cleared cookies.
        'space_users' => array_key_exists('SPACEFAST_SPACE_USERS_AUTH', $GLOBALS) ? $GLOBALS['SPACEFAST_SPACE_USERS_AUTH'] : 'unset',
    ];
};
$results['live binding runs'] = $drain() === 1 && $lockFree();
$results['jobs run without the visitor'] = $seen === [
    'user' => 0,
    'determined' => 0,
    'cookies' => [],
    'headers' => [null, null],
    'principal' => null,
    'space_users' => null,
];
$results['visitor restored after the drain'] = get_current_user_id() === 77
    && $_COOKIE === ['__Host-spacefast_session' => 'secret']
    && $_SERVER['HTTP_COOKIE'] === '__Host-spacefast_session=secret'
    && $_SERVER['HTTP_AUTHORIZATION'] === 'Bearer secret'
    && $GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'] === ['subject' => 'usr_visitor']
    && $GLOBALS['SPACEFAST_SPACE_USERS_AUTH'] === ['userId' => 'usr_visitor'];

// The limit stops new actions only: a started action keeps its calls' normal timeouts.
$timed = [];
ActionScheduler::$job = static function () use (&$timed): void {
    $timed['args'] = apply_filters('http_request_args', ['timeout' => 30], 'https://example.test/hook')['timeout'];
    $timed['before'] = apply_filters('action_scheduler_maximum_execution_time_likely_to_be_exceeded', false, null, 1);
    usleep(150000);
    $timed['after'] = apply_filters('action_scheduler_maximum_execution_time_likely_to_be_exceeded', false, null, 1);
};
$drain(0.1);
$results['started action keeps its HTTP timeout'] = $timed['args'] === 30;
$results['next action may start before the limit'] = $timed['before'] === false;
$results['no new action after the limit'] = $timed['after'] === true;
$results['limit cleared after the drain'] = apply_filters('action_scheduler_maximum_execution_time_likely_to_be_exceeded', false, null, 1) === false;

$failed = array_keys(array_filter($results, static fn (bool $ok): bool => !$ok));
echo $failed === [] ? 'ok' : 'FAIL: ' . implode(', ', $failed);
exec('rm -rf ' . escapeshellarg($tmp));
PHP;
$zeroDrainFile = tempnam(sys_get_temp_dir(), 'sf-zero-drain-');
file_put_contents($zeroDrainFile, $zeroDrainScript);
$zeroDrainOut = [];
exec(
    escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file= ' . escapeshellarg($zeroDrainFile) . ' ' . escapeshellarg(realpath(__DIR__ . '/../engine')) . ' 2>&1',
    $zeroDrainOut
);
@unlink($zeroDrainFile);
check(end($zeroDrainOut) === 'ok', 'Zero v2 post-response drain: ' . implode("\n", $zeroDrainOut));

// --- Per-Space brand override & white-label Space Bar config ------------------------
require_once __DIR__ . '/../engine/shared/brand.php';
require_once __DIR__ . '/../engine/runtime/space-bar.php';
$baseBrand = _stattic_brand();
$partnerServing = [
    'brand' => [
        'name' => 'Acme Cloud',
        'url' => 'https://acme.example/help',
        'helpUrl' => 'https://acme.example/help',
        'problemDocsBaseUrl' => 'https://acme.example/docs/errors',
        'fonts' => [],
    ],
];
$partnerBrand = _stattic_brand($partnerServing);
check(
    $partnerBrand['name'] === 'Acme Cloud'
        && $partnerBrand['url'] === 'https://acme.example/help'
        && $partnerBrand['help_url'] === 'https://acme.example/help'
        && $partnerBrand['problem_docs_base_url'] === 'https://acme.example/docs/errors'
        && $partnerBrand['fonts'] === [],
    'per-Space serving brand overrides name, url, help_url, problem_docs_base_url, and fonts'
);
check(
    _stattic_brand()['name'] === $baseBrand['name'],
    'per-Space brand override does not mutate the box-level brand singleton'
);
$wlBar = _stattic_spacefast_bar_projection([
    'sdk' => [
        'config' => [
            'bar' => [
                'frame_url' => 'https://handoff.acme.example/bar/spc_wl',
                'dashboard_url' => null,
                'public_spaces' => true,
                'white_label' => true,
                'brand_name' => 'Acme Cloud',
                'brand_logo' => 'https://cdn.acme.example/logo.svg',
            ],
        ],
    ],
]);
check(
    is_array($wlBar)
        && $wlBar['frame'] === 'https://handoff.acme.example/bar/spc_wl'
        && $wlBar['dashboard'] === null
        && $wlBar['white_label'] === true
        && $wlBar['brand_name'] === 'Acme Cloud'
        && $wlBar['brand_logo'] === 'https://cdn.acme.example/logo.svg',
    'space-bar.php accepts white-label bar config with nullable dashboard_url'
);
$invalidWlBar = _stattic_spacefast_bar_projection([
    'sdk' => [
        'config' => [
            'bar' => [
                'frame_url' => 'https://handoff.acme.example/bar/spc_wl',
                'dashboard_url' => 'javascript:alert(1)',
                'white_label' => true,
            ],
        ],
    ],
]);
check(
    $invalidWlBar === null,
    'space-bar.php rejects non-https dashboard_url even on white-label bar config'
);
$previewsOnlyServing = [
    'sdk' => [
        'config' => [
            'bar' => [
                'frame_url' => 'https://access.spacefast.com/bar/spc_prev',
                'dashboard_url' => 'https://my.spacefast.com/spaces/spc_prev',
                'public_spaces' => true,
                'previews_only' => true,
            ],
        ],
    ],
];
check(
    _stattic_spacefast_bar_config($previewsOnlyServing, 'app.space.fast') === null,
    'space-bar.php hides previews_only bar on live hosts'
);
$previewsOnlyImmutable = _stattic_spacefast_bar_config(
    [...$previewsOnlyServing, 'immutable' => true],
    'ver-1--app.space.fast'
);
check(
    is_array($previewsOnlyImmutable) && $previewsOnlyImmutable['previews_only'] === true,
    'space-bar.php keeps previews_only bar on immutable preview hosts'
);
$previewsOnlyBranch = _stattic_spacefast_bar_config(
    [...$previewsOnlyServing, 'immutable' => false, 'route_name' => 'branch-feat-ui'],
    'br-feat-ui--app.space.fast'
);
check(
    is_array($previewsOnlyBranch) && $previewsOnlyBranch['previews_only'] === true,
    'space-bar.php keeps previews_only bar on branch preview hosts'
);

// --- identity app origins ------------------------------------------------------
// Each identity plugin vouches only for its own REST namespace: SpacePress's
// registered app origins open `spacepress-identity`, never `zero-identity`,
// and no registered origin opens an admin route.
require_once __DIR__ . '/../engine/shared/wordpress-rest.php';
eval('namespace TypedPress\\Identity; class DB {} class Plugin { public static DB $db; } class OAuth { public static function allowedOrigin(DB $db, string $origin): bool { return $origin === "https://app.example.test"; } }');
\TypedPress\Identity\Plugin::$db = new \TypedPress\Identity\DB();
$savedOrigin = [$_SERVER['HTTP_ORIGIN'] ?? null, $_SERVER['HTTP_HOST'] ?? null];
$_SERVER['HTTP_HOST'] = 'shop.space.test';
$identityOrigin = static function (string $origin, string $route): bool {
    $_SERVER['HTTP_ORIGIN'] = $origin;
    return _stattic_wordpress_identity_app_origin_allowed($route);
};
check($identityOrigin('https://app.example.test', '/spacepress-identity/v1/account'), 'identity origin: previously compiled SpacePress sites keep registered origins');
eval('namespace SpacePress\\Identity; class DB {} class Plugin { public static DB $db; } class OAuth { public static function allowedOrigin(DB $db, string $origin): bool { return $origin === "https://new.example.test"; } }');
\SpacePress\Identity\Plugin::$db = new \SpacePress\Identity\DB();
check(!$identityOrigin('https://app.example.test', '/spacepress-identity/v1/account'), 'identity origin: current plugin owns the route');
check($identityOrigin('https://new.example.test', '/spacepress-identity/v1/account'), 'identity origin: a registered SpacePress app origin reads SpacePress identity');
check(!$identityOrigin('https://other.example.test', '/spacepress-identity/v1/account'), 'identity origin: an unregistered origin is refused');
check(!$identityOrigin('https://app.example.test', '/spacepress-identity/v1/admin/applications'), 'identity origin: a registered origin never opens SpacePress identity admin');
check(!$identityOrigin('https://app.example.test', '/zero-identity/v1/account'), 'identity origin: SpacePress registrations do not vouch for Zero identity');
check(!$identityOrigin('https://app.example.test', '/spacefast/v1/account'), 'identity origin: non-identity routes are never opened');
[$_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_HOST']] = $savedOrigin;

// --- blocking admission limit and flock slot pool ------------------------------
require_once __DIR__ . '/../engine/shared/admission.php';
check(
    _stattic_admission_blocking_limit([]) === 6,
    'blocking limit: first publish without an overlay uses the standard 10-worker box (6 slots)'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['concurrency' => 10]]) === 7,
    'blocking limit: overlay without php_workers caps saved concurrency=10 at the standard box ceiling'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['concurrency' => 1]]) === 1,
    'blocking limit: overlay without php_workers honors a lower override'
);
putenv('SPACEFAST_PHP_CONNS=2');
check(
    _stattic_admission_blocking_limit([]) === 1,
    'blocking limit: a box-level SPACEFAST_PHP_CONNS=2 still bounds a Space without an overlay'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['php_workers' => 4]]) === 1,
    'blocking limit: a projected php_workers never raises a smaller box-level SPACEFAST_PHP_CONNS'
);
putenv('SPACEFAST_PHP_CONNS=04');
check(
    _stattic_admission_blocking_limit([]) === 2,
    'blocking limit: a zero-padded SPACEFAST_PHP_CONNS=04 is four workers'
);
putenv('SPACEFAST_PHP_CONNS');
check(
    _stattic_admission_blocking_limit(['admission' => ['php_workers' => 10]]) === 6,
    'blocking limit: synced 10-worker serving uses 6 slots'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['php_workers' => 10, 'concurrency' => 10]]) === 7,
    'blocking limit: saved concurrency=10 on 10-worker box keeps 3-worker callback reserve'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['php_workers' => 10, 'concurrency' => 20]]) === 7,
    'blocking limit: high override on 10-worker box is capped at 7'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['php_workers' => 10, 'concurrency' => 2]]) === 2,
    'blocking limit: low per-Space concurrency override is honored'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['php_workers' => 4]]) === 2,
    'blocking limit: 4-worker box caps default below callback reserve (2 slots)'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['php_workers' => 4, 'concurrency' => 10]]) === 2,
    'blocking limit: 4-worker box caps saved concurrency override at 2 slots'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['php_workers' => 4, 'concurrency' => 1]]) === 1,
    'blocking limit: 4-worker box honors override below ceiling'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['php_workers' => 2]]) === 1,
    'blocking limit: 2-worker box leaves 1 worker for callbacks'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['php_workers' => 24, 'concurrency' => 20]]) === 20,
    'blocking limit: larger 24-worker box honors override up to ceiling'
);
check(
    _stattic_admission_blocking_limit(['admission' => ['php_workers' => 24, 'concurrency' => 24]]) === 21,
    'blocking limit: larger 24-worker box still reserves 3 callback workers'
);
$slotBase = realpath(sys_get_temp_dir()) . '/sf-slot-unit-' . bin2hex(random_bytes(5));
$slotPrivateRoot = $slotBase . '/.stattic/storage';
mkdir($slotPrivateRoot . '/runtime', 0775, true);
$slotDir = $slotPrivateRoot . '/runtime/admission/blocking/spc_slot_unit';
$slotA = _stattic_admission_slot_acquire($slotDir, 2);
$slotB = _stattic_admission_slot_acquire($slotDir, 2);
$slotC = _stattic_admission_slot_acquire($slotDir, 2);
check(
    ($slotA['status'] ?? null) === 'acquired' && ($slotB['status'] ?? null) === 'acquired',
    'admission slot pool: acquires up to configured limit'
);
check(($slotC['status'] ?? null) === 'busy', 'admission slot pool: reports busy once all slots are held');
if (is_callable($slotA['release'] ?? null)) {
    ($slotA['release'])();
}
$slotD = _stattic_admission_slot_acquire($slotDir, 2);
check(($slotD['status'] ?? null) === 'acquired', 'admission slot pool: reuses freed slot immediately');
if (is_callable($slotB['release'] ?? null)) {
    ($slotB['release'])();
}
if (is_callable($slotD['release'] ?? null)) {
    ($slotD['release'])();
}
check(
    (_stattic_admission_slot_acquire($slotDir, 0)['status'] ?? null) === 'busy',
    'admission slot pool: zero effective limit sheds immediately as busy'
);
// Shrinking the limit accounts for holders still on higher-index slot files.
$shrink0 = _stattic_admission_slot_acquire($slotDir, 4);
$shrink1 = _stattic_admission_slot_acquire($slotDir, 4);
$shrink2 = _stattic_admission_slot_acquire($slotDir, 4);
$shrink3 = _stattic_admission_slot_acquire($slotDir, 4);
if (is_callable($shrink0['release'] ?? null)) ($shrink0['release'])();
if (is_callable($shrink1['release'] ?? null)) ($shrink1['release'])();
// Slots 2 and 3 remain held from before shrink -> at new limit 2, 0 slots remain.
check(
    (_stattic_admission_slot_acquire($slotDir, 2)['status'] ?? null) === 'busy',
    'admission slot pool: shrink accounts for active holders on higher-index slots'
);
if (is_callable($shrink2['release'] ?? null)) ($shrink2['release'])();
// Now 1 higher-index slot remains held -> limit 2 allows 1 new slot, then sheds.
$shrinkAfterOne = _stattic_admission_slot_acquire($slotDir, 2);
$shrinkBusy = _stattic_admission_slot_acquire($slotDir, 2);
check(
    ($shrinkAfterOne['status'] ?? null) === 'acquired' && ($shrinkBusy['status'] ?? null) === 'busy',
    'admission slot pool: admits as higher-index holders drain while honoring new limit'
);
if (is_callable($shrinkAfterOne['release'] ?? null)) ($shrinkAfterOne['release'])();
if (is_callable($shrink3['release'] ?? null)) ($shrink3['release'])();
// Shrink release order: hold slots 0, 1, 2 -> release slot 0 (leaving 1 and 2
// held = 2 total). Requesting at limit 2 must NOT acquire slot 0 and over-admit!
$mix0 = _stattic_admission_slot_acquire($slotDir, 3);
$mix1 = _stattic_admission_slot_acquire($slotDir, 3);
$mix2 = _stattic_admission_slot_acquire($slotDir, 3);
if (is_callable($mix0['release'] ?? null)) ($mix0['release'])();
check(
    (_stattic_admission_slot_acquire($slotDir, 2)['status'] ?? null) === 'busy',
    'admission slot pool: shrink with slot 1 + slot 2 held sheds even when slot 0 is free'
);
if (is_callable($mix1['release'] ?? null)) ($mix1['release'])();
if (is_callable($mix2['release'] ?? null)) ($mix2['release'])();
// Unreadable overflow slot during shrink must fail closed as unavailable, not
// count as free and over-admit.
$err0 = _stattic_admission_slot_acquire($slotDir, 2);
$err1 = _stattic_admission_slot_acquire($slotDir, 2);
if (is_callable($err0['release'] ?? null)) ($err0['release'])();
chmod($slotDir . '/slot-1.lock', 0444);
$errAttempt = _stattic_admission_slot_acquire($slotDir, 1);
check(
    ($errAttempt['status'] ?? null) === 'unavailable',
    'admission slot pool: unreadable overflow slot during shrink fails closed as unavailable'
);
chmod($slotDir . '/slot-1.lock', 0664);
if (is_callable($err1['release'] ?? null)) ($err1['release'])();
// Unreadable slot directory listing must fail closed as unavailable instead of
// treating overflow as empty and falling through to the fast path.
if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    $dirErr1 = _stattic_admission_slot_acquire($slotDir, 2);
    $dirErr2 = _stattic_admission_slot_acquire($slotDir, 2);
    if (is_callable($dirErr1['release'] ?? null)) ($dirErr1['release'])();
    chmod($slotDir, 0111);
    $dirListingAttempt = _stattic_admission_slot_acquire($slotDir, 1);
    chmod($slotDir, 0775);
    check(
        ($dirListingAttempt['status'] ?? null) === 'unavailable',
        'admission slot pool: unreadable slot directory fails closed as unavailable'
    );
    if (is_callable($dirErr2['release'] ?? null)) ($dirErr2['release'])();
}
// Legacy forward-cutover bridge counts fresh old-engine JSON counters and ignores stale ones.
$legacyGen = str_repeat('a', 32);
$legacyPrefix = $slotPrivateRoot . '/runtime/admission/spc_slot_unit';
check(
    _stattic_admission_legacy_inflight($slotPrivateRoot, 'spc_slot_unit') === 0,
    'legacy bridge: absent legacy counters report zero in-flight holders'
);
file_put_contents($legacyPrefix . '.json.generation', json_encode(['generation' => $legacyGen]));
file_put_contents($legacyPrefix . '.json.' . $legacyGen, json_encode(['count' => 3, 'updated_at' => time()]));
file_put_contents($legacyPrefix . '.functions-dispatch.json.generation', json_encode(['generation' => $legacyGen]));
file_put_contents($legacyPrefix . '.functions-dispatch.json.' . $legacyGen, json_encode(['count' => 2, 'updated_at' => time()]));
check(
    _stattic_admission_legacy_inflight($slotPrivateRoot, 'spc_slot_unit') === 3,
    'legacy bridge: reads fresh old-engine holders under pointer lock without double-counting dispatches'
);
// Concurrent readers (LOCK_SH) must never contend with each other on legacy .generation files.
$legacySharedScript = sprintf(
    '$fp = fopen(%s, "rb"); flock($fp, LOCK_SH); echo "SHARED\n"; flush(); fgets(STDIN); flock($fp, LOCK_UN); fclose($fp);',
    var_export($legacyPrefix . '.json.generation', true)
);
$legacySharedPipes = [];
$legacySharedLocker = proc_open(
    [PHP_BINARY, '-r', $legacySharedScript],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $legacySharedPipes
);
check(is_resource($legacySharedLocker), 'legacy bridge: spawned shared lock holder process');
check(trim((string) fgets($legacySharedPipes[1])) === 'SHARED', 'legacy bridge: shared lock holder acquired generation lock');
check(
    _stattic_admission_legacy_inflight($slotPrivateRoot, 'spc_slot_unit') === 3,
    'legacy bridge: concurrent shared readers do not contend or 503'
);
fwrite($legacySharedPipes[0], "done\n");
fclose($legacySharedPipes[0]);
fclose($legacySharedPipes[1]);
fclose($legacySharedPipes[2]);
proc_close($legacySharedLocker);
// Exclusive writer contention on the legacy .generation pointer lock must fail immediately without waiting.
$legacyLockScript = sprintf(
    '$fp = fopen(%s, "c+"); flock($fp, LOCK_EX); echo "LOCKED\n"; flush(); fgets(STDIN); flock($fp, LOCK_UN); fclose($fp);',
    var_export($legacyPrefix . '.json.generation', true)
);
$legacyLockerPipes = [];
$legacyLocker = proc_open(
    [PHP_BINARY, '-r', $legacyLockScript],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $legacyLockerPipes
);
check(is_resource($legacyLocker), 'legacy bridge: spawned lock holder process');
$legacyLockedLine = fgets($legacyLockerPipes[1]);
check(trim((string) $legacyLockedLine) === 'LOCKED', 'legacy bridge: lock holder acquired generation lock');
$legacyLockStart = microtime(true);
$legacyContended = _stattic_admission_legacy_inflight($slotPrivateRoot, 'spc_slot_unit');
$legacyLockElapsed = microtime(true) - $legacyLockStart;
fwrite($legacyLockerPipes[0], "done\n");
fclose($legacyLockerPipes[0]);
fclose($legacyLockerPipes[1]);
fclose($legacyLockerPipes[2]);
proc_close($legacyLocker);
check(
    $legacyContended === null && $legacyLockElapsed < 1.0,
    'legacy bridge: contended generation lock fails closed immediately without waiting'
);
file_put_contents($legacyPrefix . '.json.' . $legacyGen, json_encode(['count' => 3, 'updated_at' => time() - 300]));
file_put_contents($legacyPrefix . '.functions-dispatch.json.' . $legacyGen, json_encode(['count' => 2, 'updated_at' => time() - 300]));
check(
    _stattic_admission_legacy_inflight($slotPrivateRoot, 'spc_slot_unit') === 0,
    'legacy bridge: stale legacy counters past bridge window are ignored'
);
check(
    !is_file($legacyPrefix . '.json.generation') && !is_file($legacyPrefix . '.functions-dispatch.json.generation'),
    'legacy bridge: stale legacy counter files are unlinked once observed stale'
);
// A stale corrupt/empty .generation leftover must return 0 and self-clean rather than permanently 503ing.
file_put_contents($legacyPrefix . '.json.generation', '');
touch($legacyPrefix . '.json.generation', time() - 300);
check(
    _stattic_admission_legacy_inflight($slotPrivateRoot, 'spc_slot_unit') === 0
        && !is_file($legacyPrefix . '.json.generation'),
    'legacy bridge: stale empty generation leftover returns zero and is unlinked'
);
// Ingest overlay lookup distinguishes first publish (absent) from unreadable/corrupt or broken overlay reference.
check(
    _stattic_admission_serving_for_space($slotPrivateRoot, 'spc_first_publish') === ['space_id' => 'spc_first_publish', 'admission' => []],
    'ingest overlay: verifiably absent space.json returns empty overlay'
);
$corruptSpaceDir = $slotPrivateRoot . '/spaces/spc_corrupt_overlay';
mkdir($corruptSpaceDir, 0775, true);
file_put_contents($corruptSpaceDir . '/space.json', '{not-json');
check(
    _stattic_admission_serving_for_space($slotPrivateRoot, 'spc_corrupt_overlay') === null,
    'ingest overlay: corrupt space.json fails closed as null (503) instead of raising limit'
);
file_put_contents($corruptSpaceDir . '/space.json', json_encode(['schema' => 4, 'overlay' => 'missing-overlay.php']));
check(
    _stattic_admission_serving_for_space($slotPrivateRoot, 'spc_corrupt_overlay') === null,
    'ingest overlay: broken overlay reference fails closed as null (503) instead of widening limit'
);
file_put_contents($corruptSpaceDir . '/space.json', 'null');
check(
    _stattic_admission_serving_for_space($slotPrivateRoot, 'spc_corrupt_overlay') === null,
    'ingest overlay: literal JSON null in space.json fails closed as null (503)'
);
@unlink($corruptSpaceDir . '/space.json');
@rmdir($corruptSpaceDir);
@rmdir($slotPrivateRoot . '/spaces');
$blockedSlotParent = $slotPrivateRoot . '/runtime/admission/not-a-dir';
file_put_contents($blockedSlotParent, 'blocker');
$slotUnavailable = _stattic_admission_slot_acquire($blockedSlotParent . '/spc_slot_unit', 2);
check(
    ($slotUnavailable['status'] ?? null) === 'unavailable',
    'admission slot pool: reports storage fault as unavailable rather than busy'
);
@unlink($blockedSlotParent);
@unlink($slotDir . '/slot-0.lock');
@unlink($slotDir . '/slot-1.lock');
@unlink($slotDir . '/slot-2.lock');
@unlink($slotDir . '/slot-3.lock');
@rmdir($slotDir);
@rmdir(dirname($slotDir));
@rmdir(dirname(dirname($slotDir)));
@rmdir(dirname(dirname(dirname($slotDir))));
@rmdir($slotPrivateRoot);
@rmdir($slotBase . '/.stattic');
@rmdir($slotBase);

// --- visitor proof expiry aligns principal lifetime ----------------------------
$vpNow = time();
$makeVp = static function (int $exp): string {
    $sidB64 = rtrim(strtr(base64_encode(str_repeat('a', 32)), '+/', '-_'), '=');
    $sigB64 = rtrim(strtr(base64_encode(str_repeat('s', 64)), '+/', '-_'), '=');
    return 'vp1.spacefast-runtime-v1.' . $sidB64 . '.1.' . $exp . '.' . $sigB64;
};
$freshVp = $makeVp($vpNow + 600);
$expiredVp = $makeVp($vpNow - 60);
check(_stattic_access_visitor_proof_exp($freshVp) === $vpNow + 600, 'visitor proof exp: reads integer exp from compact vp1 proof');
check(_stattic_access_visitor_proof_exp('not-a-proof') === null, 'visitor proof exp: rejects malformed tokens');

$vpBase = realpath(sys_get_temp_dir()) . '/sf-vp-unit-' . bin2hex(random_bytes(5));
$vpRoot = $vpBase . '/.stattic/storage';
mkdir($vpRoot . '/runtime', 0775, true);
$savedAccessPrivateRoot = $GLOBALS['SPACEFAST_ACCESS_PRIVATE_ROOT'] ?? null;
$savedPageServing = $GLOBALS['SPACEFAST_PAGE_SERVING'] ?? null;
_stattic_access_private_root($vpRoot);
$vpServing = [
    'space_id' => 'spc_vp_unit',
    'session_version' => 1,
    'authorization' => [
        'generation' => 1,
        'sessionKey' => bin2hex(random_bytes(32)),
        'accessPage' => [
            'displayName' => 'VP Unit',
            'exchange' => [
                'credential' => str_repeat('k', 32),
                'passwordUrl' => 'https://api.spacefast.com/v1/access/password',
                'requestUrl' => 'https://api.spacefast.com/v1/access/request',
            ],
        ],
    ],
];
$GLOBALS['SPACEFAST_PAGE_SERVING'] = $vpServing;
$vpSid1 = hash('sha256', 'vp-sid-1');
$vpStored1 = null;
$vpCred1 = _stattic_access_session_create(
    $vpServing,
    [
        'sub' => 'account:usr_vp',
        'exp' => $vpNow + 60,
        'claims' => [
            'spaceId' => 'spc_vp_unit',
            'sid' => $vpSid1,
            'principal' => 'account:usr_vp',
            'visitorProof' => $freshVp,
        ],
    ],
    'vp.space.test',
    1,
    ['generation' => 1],
    [['reference' => 'member:usr_vp', 'generation' => hash('sha256', 'vp-gen'), 'openedAt' => $vpNow, 'lastSeenAt' => $vpNow]],
    $vpStored1,
    []
);
check($vpCred1 !== null && is_array($vpStored1), 'visitor proof session: issues session with proof');
check(($vpStored1['principalExpiresAt'] ?? null) === $vpNow + 600, 'visitor proof session: caps principalExpiresAt at proof exp');
check(($vpStored1['vp'] ?? null) === $freshVp, 'visitor proof session: stores fresh proof');

$vpSid2 = hash('sha256', 'vp-sid-2');
$vpStored2 = null;
$vpCred2 = _stattic_access_session_create(
    $vpServing,
    [
        'sub' => 'link:tok_vp',
        'exp' => $vpNow + 60,
        'claims' => [
            'spaceId' => 'spc_vp_unit',
            'sid' => $vpSid2,
        ],
    ],
    'vp.space.test',
    1,
    ['generation' => 1],
    [['reference' => 'link:tok_vp', 'generation' => hash('sha256', 'vp-gen'), 'openedAt' => $vpNow, 'lastSeenAt' => $vpNow]],
    $vpStored2,
    [
        'principal' => 'account:usr_vp',
        'identity' => ['accountId' => 'usr_vp', 'email' => 'vp@example.test', 'displayName' => 'VP'],
        'vp' => $expiredVp,
    ]
);
check($vpCred2 !== null && is_array($vpStored2), 'visitor proof inherit: attaches non-naming authority');
check(!isset($vpStored2['vp']), 'visitor proof inherit: drops expired proof on attach');
check(($vpStored2['principal'] ?? null) === STATTIC_SESSION_PRINCIPAL_ANONYMOUS, 'visitor proof inherit: clears expired account principal with expired proof');
check(!isset($vpStored2['identity'], $vpStored2['principalExpiresAt']), 'visitor proof inherit: clears carried identity with expired proof');
$otherFreshVp = $makeVp($vpNow + 900);
check(
    _stattic_access_identity_visitor_proof(['claims' => ['visitorProof' => $freshVp]]) === $freshVp,
    'visitor proof identity: reads visitorProof from bearer claims'
);
check(
    _stattic_access_identity_visitor_proof(['claims' => ['vp' => $freshVp]]) === $freshVp,
    'visitor proof identity: falls back to vp in claims when visitorProof is absent'
);
check(
    _stattic_access_identity_visitor_proof([
        'sessionRecord' => ['vp' => $freshVp],
        'claims' => ['visitorProof' => $otherFreshVp],
    ]) === $freshVp,
    'visitor proof identity: prefers sessionRecord vp over claims fallback'
);
_stattic_access_session_record_delete($vpRoot, $vpSid1);
_stattic_access_session_record_delete($vpRoot, $vpSid2);
if ($savedPageServing === null) {
    unset($GLOBALS['SPACEFAST_PAGE_SERVING']);
} else {
    $GLOBALS['SPACEFAST_PAGE_SERVING'] = $savedPageServing;
}
if ($savedAccessPrivateRoot === null) {
    unset($GLOBALS['SPACEFAST_ACCESS_PRIVATE_ROOT']);
} else {
    $GLOBALS['SPACEFAST_ACCESS_PRIVATE_ROOT'] = $savedAccessPrivateRoot;
}
@rmdir($vpRoot . '/runtime/access-sessions');
@rmdir($vpRoot . '/runtime');
@rmdir($vpRoot);
@rmdir($vpBase . '/.stattic');
@rmdir($vpBase);

// --- SpacePress preview SQLite parity helpers ----------------------------------------

require_once __DIR__ . '/../engine/wordpress/preview-db-driver.php';

check(SPACEFAST_PREVIEW_SQLITE_BUSY_TIMEOUT === 50000, 'preview SQLite busy timeout matches InnoDB 50s budget');
check(spacefast_sqlite_like('%émile%', 'Émile Zola') === 1, 'preview SQLite LIKE folds Unicode case');
check(spacefast_sqlite_like('%emile%', 'Émile Zola') === 1, 'preview SQLite LIKE folds accents');
check(spacefast_sqlite_like('100\\%%', '100% sure', '\\', true) === 1, 'preview SQLite LIKE honors escaped percent');
check(spacefast_sqlite_like('under\\_%', 'under_score', '\\', true) === 1, 'preview SQLite LIKE honors escaped underscore');
check(spacefast_sqlite_like('under\\_%', 'underXscore', '\\', true) === 0, 'preview SQLite LIKE does not treat escaped underscore as wildcard');
check(spacefast_sqlite_like('a', null) === null && spacefast_sqlite_like(null, 'a') === null, 'preview SQLite LIKE returns NULL on NULL input');
check(spacefast_sqlite_like('a', 'a', null, true) === null, 'preview SQLite LIKE returns NULL on NULL escape');
check(spacefast_sqlite_like('_', '한') === 1, 'preview SQLite LIKE matches one Hangul syllable with _');
check(spacefast_sqlite_like('_', "\u{1100}\u{1161}\u{11AB}") === 1, 'preview SQLite LIKE matches decomposed Hangul jamo as one character');
check(spacefast_sqlite_like('caf_', 'Café') === 1, 'preview SQLite LIKE _ matches an accented Latin letter');
check(spacefast_sqlite_like('cafe', "Cafe\u{0301}") === 1, 'preview SQLite LIKE folds a combining accent');

$sqliteParityPdo = PHP_VERSION_ID >= 80400 ? new Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
spacefast_sqlite_register_collation($sqliteParityPdo);
spacefast_sqlite_register_like($sqliteParityPdo);
$sqliteParityPdo->exec('CREATE TABLE t (v TEXT COLLATE NOCASE UNIQUE)');
$sqliteParityPdo->exec("INSERT INTO t (v) VALUES ('Émile@example.com'), ('chloé@example.com'), ('pad@example.com')");
check(
    $sqliteParityPdo->query("SELECT v FROM t WHERE v = 'émile@example.com'")->fetchColumn() === 'Émile@example.com',
    'preview SQLite NOCASE collation folds Unicode case'
);
check(
    $sqliteParityPdo->query("SELECT v FROM t WHERE v = 'chloe@example.com'")->fetchColumn() === 'chloé@example.com',
    'preview SQLite NOCASE collation folds accents'
);
check(
    $sqliteParityPdo->query("SELECT v FROM t WHERE v = 'pad@example.com   '")->fetchColumn() === 'pad@example.com',
    'preview SQLite NOCASE collation ignores trailing spaces (PAD SPACE)'
);
check(
    (int) $sqliteParityPdo->query("SELECT 'Émile Zola' LIKE '%emile%' ESCAPE '\\'")->fetchColumn() === 1,
    'preview SQLite 3-arg LIKE UDF overrides built-in SQLite LIKE'
);
check(
    (int) $sqliteParityPdo->query("SELECT 'Émile Zola' LIKE '%emile%'")->fetchColumn() === 1,
    'preview SQLite 2-arg LIKE UDF overrides built-in SQLite LIKE'
);
$contractFailedCleanly = false;
try {
    spacefast_sqlite_assert_plugin_contract();
} catch (RuntimeException $e) {
    $contractFailedCleanly = str_contains($e->getMessage(), 'WP_SQLite_DB');
}
check($contractFailedCleanly, 'preview SQLite plugin contract guard fails cleanly when plugin classes are absent');
unset($sqliteParityPdo, $contractFailedCleanly);

// A preview seeded before the parity collation built its NOCASE indexes in
// SQLite's built-in order (ASCII lowercase, then bytes), where `_` sorts after
// `-`, `.` and digits; ICU sorts it before them.
$sqliteNocaseDir = sys_get_temp_dir() . '/sf-nocase-' . bin2hex(random_bytes(6));
mkdir($sqliteNocaseDir);
$sqliteNocaseOpen = static fn (string $path): PDO => PHP_VERSION_ID >= 80400
    ? new Pdo\Sqlite('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION])
    : new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$sqliteNocaseLegacy = static function (string $path, array $values) use ($sqliteNocaseOpen): void {
    $pdo = $sqliteNocaseOpen($path);
    $pdo->exec('CREATE TABLE o (id INTEGER PRIMARY KEY, name TEXT NOT NULL COLLATE NOCASE UNIQUE)');
    $insert = $pdo->prepare('INSERT INTO o (name) VALUES (?)');
    foreach ($values as $value) {
        $insert->execute([$value]);
    }
};
$sqliteNocaseRows = ['widget_block', 'theme_mods_a', 'a_b', '-x', 'a-b', 'a.b', 'a1', 'widget-x', 'theme.mods', '_z', 'Zed'];

$legacyPath = $sqliteNocaseDir . '/legacy.sqlite';
$sqliteNocaseLegacy($legacyPath, $sqliteNocaseRows);
$stale = $sqliteNocaseOpen($legacyPath);
spacefast_sqlite_register_collation($stale);
check(
    $stale->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok'],
    'preview SQLite parity NOCASE over a built-in NOCASE index is out of order without a reindex'
);
$stale = null;
$reopened = $sqliteNocaseOpen($legacyPath);
check(spacefast_sqlite_prepare_nocase($reopened, $legacyPath, 1000), 'preview SQLite reindexes a built-in NOCASE database to the parity collation');
check($reopened->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok'], 'preview SQLite reindexed database passes integrity_check');
check(
    (int) $reopened->query('PRAGMA user_version')->fetchColumn() === spacefast_sqlite_nocase_marker(),
    'preview SQLite stamps the NOCASE marker after reindexing'
);
$lookup = $reopened->prepare('SELECT name FROM o WHERE name = ?');
$found = [];
foreach (['WIDGET_BLOCK', 'theme_mods_a', 'A_B', '-X'] as $value) {
    $lookup->execute([$value]);
    $found[] = $lookup->fetchColumn();
}
check($found === ['widget_block', 'theme_mods_a', 'a_b', '-x'], 'preview SQLite reindexed NOCASE lookups find every row');
$duplicate = null;
try {
    $reopened->exec("INSERT INTO o (name) VALUES ('Widget_Block')");
} catch (PDOException $e) {
    $duplicate = $e->getMessage();
}
check(is_string($duplicate) && str_contains($duplicate, 'UNIQUE constraint failed'), 'preview SQLite reindexed UNIQUE NOCASE index rejects a duplicate widget_block');
$reopened = null;

$second = $sqliteNocaseOpen($legacyPath);
check(spacefast_sqlite_prepare_nocase($second, $legacyPath, 1000), 'preview SQLite reopens a stamped database with the parity collation');
check($second->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok'], 'preview SQLite stamped database stays in order on reopen');
$second = null;

$freshPath = $sqliteNocaseDir . '/fresh.sqlite';
$fresh = $sqliteNocaseOpen($freshPath);
check(spacefast_sqlite_prepare_nocase($fresh, $freshPath, 1000), 'preview SQLite new database uses the parity collation');
check((int) $fresh->query('PRAGMA user_version')->fetchColumn() === spacefast_sqlite_nocase_marker(), 'preview SQLite new database is stamped at once');
$fresh = null;

// Rows distinct in SQLite's order but equal under the parity collation keep
// the built-in order rather than lose a row to fit a UNIQUE index.
$collidingPath = $sqliteNocaseDir . '/colliding.sqlite';
$sqliteNocaseLegacy($collidingPath, ['cafe', 'café']);
$colliding = $sqliteNocaseOpen($collidingPath);
check(!spacefast_sqlite_prepare_nocase($colliding, $collidingPath, 1000), 'preview SQLite keeps built-in NOCASE when stored rows collide under the parity collation');
check($colliding->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) === ['ok'], 'preview SQLite colliding database stays in order');
check((int) $colliding->query('SELECT COUNT(*) FROM o')->fetchColumn() === 2, 'preview SQLite colliding database keeps every row');
$colliding = null;
$collidingAgain = $sqliteNocaseOpen($collidingPath);
check(!spacefast_sqlite_prepare_nocase($collidingAgain, $collidingPath, 1000), 'preview SQLite remembers a database that keeps built-in NOCASE');
$collidingAgain = null;

foreach (glob($sqliteNocaseDir . '/*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($sqliteNocaseDir);
unset($sqliteNocaseDir, $sqliteNocaseOpen, $sqliteNocaseLegacy, $sqliteNocaseRows, $legacyPath, $stale, $reopened, $lookup, $found, $duplicate, $second, $freshPath, $fresh, $collidingPath, $colliding, $collidingAgain);

// SpacePress lifecycle machines (spacepress-lifecycle-machine.php), pure.
$spPreview = static fn (array $overrides = []): array => _sf_sp_preview_read_state($overrides + [
    'state' => null, 'ready' => null, 'pinned_build' => null, 'version_build' => 'b1',
    'scope' => true, 'database' => false, 'store' => true,
]);
$spRequest = static fn (array $state, string $lock, int $now = 1000): array => _sf_sp_preview_transition($state, ['type' => 'request', 'lock' => $lock, 'now' => $now]);
check($spPreview()['phase'] === 'unseeded', 'a preview with no markers is unseeded');
check($spRequest($spPreview(), 'shared')['decision'] === 'escalate', 'an unseeded preview asks for the exclusive lock before it seeds');
check($spRequest($spPreview(), 'exclusive')['decision'] === 'seed', 'an unseeded preview seeds under the exclusive lock');
check($spRequest($spPreview(), 'busy')['decision'] === 'preparing', 'a preview another request holds answers preparing');
// Legacy hydration: an older engine's ready marker and pin.
$legacyMarker = ['version_id' => 'ver_a', 'build' => 'b1'];
$legacyReady = ['ready' => $legacyMarker, 'pinned_build' => 'b1', 'database' => true];
check($spRequest($spPreview($legacyReady), 'shared')['decision'] === 'serve', 'a legacy pinned preview serves under the shared lock');
$legacyUnpinned = $spPreview(['pinned_build' => null] + $legacyReady);
check($spRequest($legacyUnpinned, 'shared')['decision'] === 'escalate' && $spRequest($legacyUnpinned, 'exclusive')['decision'] === 'repair_metadata', 'repinning needs the exclusive lock');
check($spRequest($spPreview(['version_build' => 'b2', 'pinned_build' => null] + $legacyReady), 'exclusive')['decision'] === 'unavailable', 'a missing pin is never replaced with a different build');
$readyState = ['state' => ['phase' => 'ready', 'build' => 'b1']] + $legacyReady;
check($spRequest($spPreview($readyState), 'shared')['decision'] === 'serve', 'a whole ready preview serves');
foreach (['scope', 'database'] as $part) {
    check($spRequest($spPreview([$part => false] + $readyState), 'exclusive')['decision'] === 'unavailable', "a ready preview missing $part preserves its data");
}
check($spRequest($spPreview(['store' => false] + $readyState), 'exclusive')['decision'] === 'repair_metadata', 'a missing store link does not reset the database');
check($spRequest($spPreview(['pinned_build' => 'b2'] + $readyState), 'exclusive')['decision'] === 'unavailable', 'conflicting build metadata never resets the database');
check($spRequest($spPreview(['database' => true]), 'exclusive')['decision'] === 'unavailable', 'a database without seed records is preserved');
$corrupt = $spPreview(['database_corrupt' => true] + $readyState);
check($spRequest($corrupt, 'shared')['decision'] === 'escalate' && $spRequest($corrupt, 'exclusive')['decision'] === 'seed', 'confirmed corruption is handled under both locks');
// A seeder that died before the loader receipt leaves `seeding`.
$dead = $spPreview(['state' => ['phase' => 'seeding', 'build' => null], 'database' => true]);
check($spRequest($dead, 'shared')['decision'] === 'escalate' && $spRequest($dead, 'exclusive')['decision'] === 'seed', 'a dead seeder\'s preview seeds again');
// Failure and backoff.
$seeding = $spRequest($spPreview(), 'exclusive')['state'];
$failed = _sf_sp_preview_transition($seeding, ['type' => 'seed_failed', 'now' => 1000]);
check($failed['state']['phase'] === 'failed' && $failed['state']['failures'] === 1 && $failed['state']['retry_after'] === 1005, 'a failed seed backs off 5 seconds');
$failedRead = $spPreview(['state' => $failed['state']]);
$backoff = $spRequest($failedRead, 'shared', 1002);
check($backoff['decision'] === 'backoff' && $backoff['retry_after'] === 3, 'a failed preview is not seeded again before retry_after');
$retry = $spRequest($failedRead, 'exclusive', 1005);
check($retry['decision'] === 'seed' && $retry['state']['failures'] === 1, 'a failed preview seeds again after retry_after, keeping its failure count');
$again = _sf_sp_preview_transition(['phase' => 'seeding'] + $retry['state'], ['type' => 'seed_failed', 'now' => 2000]);
check($again['state']['retry_after'] === 2010, 'the backoff doubles');
check(_sf_sp_preview_retry_seconds(50) === 120, 'the backoff stops at two minutes');
$ok = _sf_sp_preview_transition($seeding, ['type' => 'seed_succeeded', 'build' => 'b1']);
check($ok['state'] === ['phase' => 'ready', 'build' => 'b1', 'failures' => 0, 'retry_after' => null], 'a finished seed is ready on its build');
$illegal = static function (callable $fn): bool { try { $fn(); return false; } catch (InvalidArgumentException) { return true; } };
check($illegal(fn () => _sf_sp_preview_transition(['phase' => 'ready'], ['type' => 'seed_succeeded', 'build' => 'b1'])), 'only a seeding preview becomes ready');
check($illegal(fn () => _sf_sp_preview_transition(['phase' => 'ready'], ['type' => 'seed_failed', 'now' => 1])), 'only a seeding preview fails');
check($illegal(fn () => _sf_sp_preview_transition(['phase' => 'bogus'], ['type' => 'request', 'lock' => 'shared'])), 'an unknown preview phase is refused');
// Prune safety: a reader's shared lock keeps the preview.
check(_sf_sp_preview_transition($spPreview($readyState), ['type' => 'prune', 'lock' => 'busy'])['decision'] === 'skip', 'a preview a request still holds is not pruned');
check(_sf_sp_preview_transition($spPreview($readyState), ['type' => 'prune', 'lock' => 'exclusive'])['decision'] === 'prune', 'a preview nobody holds is pruned');

// Serving lane.
check(_sf_sp_production_host(['route_name' => 'production']) && _sf_sp_production_host([]), 'a production host serves live');
check(!_sf_sp_production_host(['immutable' => true]) && !_sf_sp_production_host(['route_name' => 'branch-x']), 'a version or branch host does not');
check(_sf_sp_serving_lane(false, 'ver_a', 'ver_a') === 'live' && _sf_sp_serving_lane(false, 'ver_a', 'ver_b') === 'preview' && _sf_sp_serving_lane(false, null, 'ver_b') === 'preview', 'a version host serves live only for the live version');

// Version lifecycle.
$spVersion = static fn (array $overrides = []): array => _sf_sp_version_read_state($overrides + [
    'version_id' => 'ver_b', 'lifecycle' => null, 'finalized' => null, 'ready' => null,
    'live_version_id' => 'ver_a', 'current_version_id' => 'ver_a',
]);
check($spVersion()['phase'] === 'compiling', 'a version with no markers is compiling');
$legacyFinalized = $spVersion(['finalized' => ['version_id' => 'ver_b', 'baseline_version_id' => 'ver_a']]);
check($legacyFinalized['phase'] === 'preview_only' && $legacyFinalized['baseline_version_id'] === 'ver_a', 'a legacy finalized marker reads as preview_only with its baseline');
check($spVersion(['finalized' => ['version_id' => 'ver_b']])['baseline_version_id'] === false, 'a finalized marker without a baseline records none');
check($spVersion(['ready' => ['version_id' => 'ver_b'], 'live_version_id' => 'ver_b', 'current_version_id' => 'ver_b'])['phase'] === 'live_active', 'the live initialized version is live_active');
check($spVersion(['ready' => ['version_id' => 'ver_b'], 'current_version_id' => 'ver_b'])['phase'] === 'live_initialized', 'an initialized version not yet routed is live_initialized');
check($spVersion(['ready' => ['version_id' => 'ver_b']])['phase'] === 'superseded', 'an initialized version another one followed is superseded');
check($spVersion(['finalized' => ['version_id' => 'ver_b', 'baseline_version_id' => 'ver_a'], 'lifecycle' => ['phase' => 'live_initialized']])['phase'] === 'preview_only', 'a lifecycle that says initialized without a ready marker initializes again');
$init = _sf_sp_version_transition($legacyFinalized, ['type' => 'initialize', 'checks_live' => true, 'expected_live_version_id' => 'ver_a']);
check($init['decision'] === 'initialize' && $init['recompile'] === false && $init['state']['phase'] === 'initializing', 'a promote checked against the live version initializes');
check(_sf_sp_version_transition($legacyFinalized, ['type' => 'initialize', 'checks_live' => true, 'expected_live_version_id' => 'ver_z'])['code'] === 'spacepress_promote_live_changed', 'a promote checked against another live version is refused');
check(_sf_sp_version_transition($spVersion(['finalized' => ['baseline_version_id' => 'ver_a'], 'live_version_id' => 'ver_b']), ['type' => 'initialize', 'checks_live' => true, 'expected_live_version_id' => 'ver_z'])['decision'] === 'initialize', 'a replay after its own route switch passes the live check');
check(_sf_sp_version_transition($spVersion(['finalized' => ['baseline_version_id' => 'ver_0']]), ['type' => 'initialize'])['recompile'] === true, 'a stale baseline compiles again');
check(_sf_sp_version_transition($spVersion(['finalized' => ['baseline_version_id' => 'ver_0'], 'current_version_id' => 'ver_b']), ['type' => 'initialize'])['recompile'] === false, 'an initialize that moved the baseline pointer to itself resumes');
$legacyRecompile = $spVersion([
    'finalized' => ['baseline_version_id' => 'ver_a'],
    'lifecycle' => ['phase' => 'preview_only', 'baseline_version_id' => 'ver_0'],
]);
check(_sf_sp_version_transition($legacyRecompile, ['type' => 'initialize'])['recompile'] === false, 'a retry uses the recompile baseline recorded by an older engine');
check(_sf_sp_version_transition($init['state'], ['type' => 'recompiled', 'baseline_version_id' => null])['state']['baseline_version_id'] === null, 'a recompile can record a null baseline');
check(_sf_sp_version_transition($spVersion(['ready' => ['version_id' => 'ver_b']]), ['type' => 'initialize', 'checks_live' => true, 'expected_live_version_id' => 'ver_z'])['decision'] === 'noop', 'a rollback to an initialized version has nothing to migrate, whatever is live');
check(_sf_sp_version_transition($spVersion(), ['type' => 'initialize'])['code'] === 'version_not_found', 'an unfinalized version does not initialize');
$failedInit = _sf_sp_version_transition($init['state'] + ['live_version_id' => 'ver_a', 'current_version_id' => 'ver_a'], ['type' => 'initialize_failed', 'error' => 'boom']);
check($failedInit['state']['phase'] === 'preview_only' && $failedInit['state']['last_error'] === 'boom' && $failedInit['state']['baseline_version_id'] === 'ver_a', 'a failed initialize goes back to preview_only and keeps its baseline');
check(_sf_sp_version_transition($init['state'] + ['live_version_id' => null, 'current_version_id' => null], ['type' => 'initialized'])['state']['phase'] === 'live_initialized', 'an initialize records live_initialized');
check(_sf_sp_version_transition($legacyFinalized, ['type' => 'activate', 'route_name' => 'production'])['code'] === 'spacepress_promote_initialize_required', 'a preview_only version never goes live by a route write');
check(_sf_sp_version_transition($spVersion(['lifecycle' => ['phase' => 'initializing', 'baseline_version_id' => 'ver_a']]), ['type' => 'activate', 'route_name' => 'production'])['code'] === 'spacepress_promote_initialize_required', 'an initializing version never goes live');
check(_sf_sp_version_transition($legacyFinalized, ['type' => 'activate', 'route_name' => 'branch-x'])['decision'] === 'allow', 'other routes serve a preview_only version');
check(_sf_sp_version_transition($spVersion(), ['type' => 'activate', 'route_name' => 'branch-x'])['code'] === 'zero_v2_not_initialized', 'an unfinalized version serves on no route');
check(_sf_sp_version_transition($spVersion(['ready' => ['version_id' => 'ver_b']]), ['type' => 'activate', 'route_name' => 'production'])['decision'] === 'allow', 'an initialized version goes live');
check(_sf_sp_version_transition($spVersion(['ready' => ['version_id' => 'ver_b']]), ['type' => 'finalized', 'baseline_version_id' => 'ver_x'])['decision'] === 'noop', 'a replayed finalize never forgets an initialize');

// The preview and version lifecycles on disk.
$spRoot = realpath(sys_get_temp_dir()) . '/sf-sp-lifecycle-' . bin2hex(random_bytes(6)) . '/.stattic/storage';
$spSpace = 'spc_lifecycle';
$spCompiled = $spRoot . '/spaces/' . $spSpace . '/versions/ver_b/.spacepress-compiled';
mkdir($spCompiled . '/store/runtime', 0777, true);
mkdir($spCompiled . '/store/app', 0777, true);
mkdir($spCompiled . '/store/build', 0777, true);
file_put_contents($spCompiled . '/manifest.json', json_encode(['format' => SPACEFAST_SPACEPRESS_MANIFEST_FORMAT, 'build' => str_repeat('b', 64)]));
mkdir($spRoot . '/spaces/' . $spSpace . '/routes', 0777, true);
file_put_contents($spRoot . '/spaces/' . $spSpace . '/routes/production.json', json_encode(['route_name' => 'production', 'version_id' => 'ver_a']));
check(!_stattic_spacepress_finalized($spCompiled), 'a compiling version is not finalized');
_stattic_spacepress_version_store($spCompiled, _sf_sp_version_transition(_stattic_spacepress_version_state($spCompiled, 'ver_b'), ['type' => 'finalized', 'baseline_version_id' => 'ver_a'])['state']);
check(_stattic_spacepress_finalized($spCompiled), 'a finalized version is finalized');
check(json_decode((string) file_get_contents($spCompiled . '/finalized.json'), true) === ['version_id' => 'ver_b', 'baseline_version_id' => 'ver_a'], 'the lifecycle keeps the marker older engines read');
check(_stattic_spacepress_version_state($spCompiled, 'ver_b')['phase'] === 'preview_only', 'the stored lifecycle reads back as preview_only');
check(_stattic_spacepress_serving_lane($spRoot, $spSpace, 'ver_b', ['immutable' => true]) === 'preview', 'a version host serves a version production does not name as a preview');
check(_stattic_spacepress_serving_lane($spRoot, $spSpace, 'ver_b', ['route_name' => 'production']) === 'live', 'a production host serves live');
check(_stattic_spacepress_serving_lane($spRoot, $spSpace, 'ver_a') === 'live' && _stattic_runtime_version_is_preview($spRoot, $spSpace, 'ver_b'), 'a hostless lane reads the production route');
$spPublishedSpace = 'spc_published_route';
mkdir($spRoot . '/spaces/' . $spPublishedSpace . '/routes', 0777, true);
file_put_contents($spRoot . '/spaces/' . $spPublishedSpace . '/routes/production.json', json_encode(['route_name' => 'production', 'version_id' => 'ver_b']));
_stattic_runtime_write_space_overlay($spRoot, $spPublishedSpace, ['open' => false, 'versions' => ['production' => 'ver_a']]);
check(_stattic_spacepress_serving_lane($spRoot, $spPublishedSpace, 'ver_a') === 'live'
    && _stattic_runtime_version_is_preview($spRoot, $spPublishedSpace, 'ver_b'), 'hostless binding follows the published version after a source pointer changes');
check(_stattic_spacepress_serving_lane($spRoot, $spPublishedSpace, 'ver_a', ['immutable' => true]) === 'live'
    && _stattic_spacepress_serving_lane($spRoot, $spPublishedSpace, 'ver_b', ['immutable' => true]) === 'preview', 'immutable hosts use the same live database binding as the published route');
check(_stattic_spacepress_is_preview($spRoot, $spSpace, 'ver_b', ['immutable' => true]), 'the binder binds the version host as a preview');
file_put_contents($spRoot . '/spaces/' . $spSpace . '/routes/production.json', '{not json');
check(_stattic_spacepress_is_preview($spRoot, $spSpace, 'ver_b', ['immutable' => true]), 'an unreadable live route binds as a preview, never as live');
file_put_contents($spRoot . '/spaces/' . $spSpace . '/routes/production.json', json_encode(['route_name' => 'production', 'version_id' => 'ver_a']));

// A preview directory: readiness, state markers and prune locking.
$spPreviews = $spRoot . '/spaces/' . $spSpace . '/previews';
$spDir = _stattic_spacepress_preview_dir($spRoot, $spSpace, 'ver_b');
mkdir($spDir . '/store/ready', 0777, true);
foreach (['runtime', 'app', 'build'] as $entry) symlink($spCompiled . '/store/' . $entry, $spDir . '/store/' . $entry);
file_put_contents($spDir . '/scope', str_repeat('a', 32));
copy($spCompiled . '/manifest.json', $spDir . '/manifest.json');
(static function (string $path): void {
    $sqlite = new PDO('sqlite:' . $path);
    $sqlite->exec('CREATE TABLE t (v TEXT); INSERT INTO t VALUES (\'kept\');');
})($spDir . '/database.sqlite');
check(_stattic_spacepress_preview_database_sound($spDir . '/database.sqlite'), 'a real SQLite preview database is sound');
$spSound = (string) file_get_contents($spDir . '/database.sqlite');
file_put_contents($spDir . '/database.sqlite', substr($spSound, 0, 100) . str_repeat("\xff", strlen($spSound) - 100));
check(!_stattic_spacepress_preview_database_sound($spDir . '/database.sqlite'), 'SQLite refuses a database whose pages are garbage');
file_put_contents($spDir . '/database.sqlite', $spSound);
check(!_stattic_spacepress_preview_ready($spRoot, $spSpace, 'ver_b'), 'cron sees no ready preview before its state says ready');
_stattic_spacepress_preview_store_state($spDir, 'ver_b', ['phase' => 'ready', 'build' => str_repeat('b', 64), 'failures' => 0, 'retry_after' => null]);
check(_stattic_spacepress_preview_ready($spRoot, $spSpace, 'ver_b'), 'cron sees a ready preview');
check(json_decode((string) file_get_contents($spDir . '/ready.json'), true)['build'] === str_repeat('b', 64), 'a ready preview keeps the marker older engines read');
unlink($spDir . '/database.sqlite');
check(!_stattic_spacepress_preview_ready($spRoot, $spSpace, 'ver_b'), 'cron sees no ready preview once its database is gone');
file_put_contents($spDir . '/database.sqlite', $spSound);
file_put_contents($spDir . '/database-corrupt', str_repeat('b', 32));
check(_stattic_spacepress_preview_ready($spRoot, $spSpace, 'ver_b'), 'a corruption receipt from another scope does not affect readiness');
file_put_contents($spDir . '/database-corrupt', str_repeat('a', 32));
check(!_stattic_spacepress_preview_ready($spRoot, $spSpace, 'ver_b'), 'a preview with a current corruption receipt needs repair');
unlink($spDir . '/database-corrupt');
_stattic_spacepress_preview_store_state($spDir, 'ver_b', ['phase' => 'failed', 'build' => null, 'failures' => 1, 'retry_after' => time() + 5]);
check(!is_file($spDir . '/ready.json'), 'a preview that is not ready has no marker an older engine would serve');
_stattic_spacepress_preview_store_state($spDir, 'ver_b', ['phase' => 'ready', 'build' => str_repeat('b', 64), 'failures' => 0, 'retry_after' => null]);
// A reader in another process holds the preview: prune leaves it.
$spReader = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_SH); echo "held\n"; fgets(STDIN);', $spDir . '/.preview.lock'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $spReaderPipes);
check(trim((string) fgets($spReaderPipes[1])) === 'held', 'the reader holds the preview lock');
_stattic_spacepress_preview_prune_one($spPreviews, 'ver_b');
check(is_dir($spDir) && _stattic_spacepress_preview_ready($spRoot, $spSpace, 'ver_b'), 'a prune never removes a preview a request still serves');
fwrite($spReaderPipes[0], "\n");
fclose($spReaderPipes[0]);
fclose($spReaderPipes[1]);
proc_close($spReader);
// An older engine's seeder holds only .seed.lock.
$spSeeder = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "held\n"; fgets(STDIN);', $spDir . '/.seed.lock'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $spSeederPipes);
check(trim((string) fgets($spSeederPipes[1])) === 'held', 'an older seeder holds the seed lock');
_stattic_spacepress_preview_prune_one($spPreviews, 'ver_b');
check(is_dir($spDir), 'a prune never removes a preview an older engine still seeds');
fwrite($spSeederPipes[0], "\n");
fclose($spSeederPipes[0]);
fclose($spSeederPipes[1]);
proc_close($spSeeder);
_stattic_spacepress_preview_prune_one($spPreviews, 'ver_b');
check(!is_dir($spDir) && glob($spPreviews . '/.pruned-*') === [], 'a preview nobody holds is pruned whole');
_stattic_runtime_rm_recursive($spRoot);
unset($spSound, $spPreview, $spRequest, $legacyReady, $legacyUnpinned, $readyState, $damaged, $dead, $seeding, $failed, $failedRead, $backoff, $retry, $again, $ok, $illegal, $spVersion, $legacyFinalized, $init, $failedInit, $spRoot, $spSpace, $spCompiled, $spPreviews, $spDir, $spReader, $spReaderPipes, $spSeeder, $spSeederPipes);

check(
    _stattic_access_url_with_params('/pricing#spacefastCommentThread=cmt_1', ['sf_access' => 'no-grant'])
        === '/pricing?sf_access=no-grant#spacefastCommentThread=cmt_1',
    'access url params insert before fragment on bare path'
);
check(
    _stattic_access_url_with_params('/pricing?tab=a#spacefastCommentThread=cmt_1&spacefastComment=c_2', ['sf_access' => 'no-grant'])
        === '/pricing?tab=a&sf_access=no-grant#spacefastCommentThread=cmt_1&spacefastComment=c_2',
    'access url params append to existing query before fragment'
);

// --- Live 403 access gate: sole-lane open request form and signed request-watch cookie ---

$soleRequestLanes = [
    'account' => null,
    'password' => false,
    'request' => true,
    'exchange' => null,
    'serving' => [],
];
$soleRequestHtml = _stattic_access_lanes_fragment(
    $soleRequestLanes,
    'private.space.fast',
    '/docs/',
    '',
    null,
    null,
    null
);
check(
    str_contains($soleRequestHtml, '<div class="sf-access-request"><form')
        && !str_contains($soleRequestHtml, '<details')
        && !str_contains($soleRequestHtml, 'sf-access-or'),
    'sole request-access lane renders open without details wrapper or divider'
);

$multiLanes = [
    'account' => 'https://api.spacefast.test/oauth/authorize',
    'password' => false,
    'request' => true,
    'exchange' => null,
    'serving' => [],
];
$multiLanesHtml = _stattic_access_lanes_fragment(
    $multiLanes,
    'private.space.fast',
    '/docs/',
    '',
    null,
    null,
    null
);
check(
    str_contains($multiLanesHtml, '<details class="sf-access-request">'),
    'multi-lane access gate keeps request-access form collapsed inside details'
);

$watchServing = [
    'space_id' => 'spc_req_watch_unit',
    'authorization' => [
        ...(is_array($unclaimedProjection) ? $unclaimedProjection : []),
        'sessionKey' => bin2hex(random_bytes(32)),
    ],
];
$watchExpiryIso = gmdate('Y-m-d\TH:i:s\Z', time() + 300);
$rawExchangeWatch = _stattic_access_request_watch_from_exchange_body([
    'data' => [
        'status' => 'sent',
        'watch' => [
            'wsUrl' => 'wss://cast.spacefast.test/_ws/socket',
            'topic' => 'room:res_1:access-request~2arq_1',
            'token' => 'jwt_token_1',
            'expiresAt' => $watchExpiryIso,
        ],
    ],
]);
check(
    is_array($rawExchangeWatch) && ($rawExchangeWatch['token'] ?? null) === 'jwt_token_1',
    'request watch extracts directly from already-decoded exchange response arrays'
);
$normalizedWatch = _stattic_access_request_watch_normalize($rawExchangeWatch);
check(
    is_array($normalizedWatch)
        && $normalizedWatch['wsUrl'] === 'wss://cast.spacefast.test/_ws/socket'
        && $normalizedWatch['topic'] === 'room:res_1:access-request~2arq_1'
        && $normalizedWatch['token'] === 'jwt_token_1',
    'request watch normalization accepts valid wss Cast watch payload'
);
check(
    _stattic_access_request_watch_normalize([
        'wsUrl' => 'https://evil.example/ws',
        'topic' => 'room:res_1:access-request~2arq_1',
        'token' => 'jwt_token_1',
        'expiresAt' => $watchExpiryIso,
    ]) === null,
    'request watch normalization rejects non-websocket URLs'
);
check(
    _stattic_access_request_watch_normalize([
        'wsUrl' => 'wss://cast.spacefast.test/_ws/socket',
        'topic' => 'room:res_1:access-request~2arq_1',
        'token' => 'jwt_token_1',
        'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 10),
    ]) === null,
    'request watch normalization rejects expired watch tokens'
);

$watchCookieName = _stattic_access_request_watch_cookie_name();
$savedWatchCookie = $_COOKIE[$watchCookieName] ?? null;
$encodedWatch = _stattic_signed_cookie_encode(
    $watchServing,
    'private.space.fast',
    'sfrw1_',
    'request-watch',
    2400,
    [
        'wsUrl' => 'wss://cast.spacefast.test/_ws/socket',
        'topic' => 'room:res_1:access-request~2arq_1',
        'token' => 'jwt_token_1',
        'exp' => time() + 300,
        'scope' => '/docs',
    ]
);
check(is_string($encodedWatch) && str_starts_with($encodedWatch, 'sfrw1_'), 'request watch cookie encodes with HMAC');
$_COOKIE[$watchCookieName] = (string) $encodedWatch;
$readWatch = _stattic_access_request_watch_read($watchServing, 'private.space.fast', '/docs/guide');
check(
    is_array($readWatch) && $readWatch['topic'] === 'room:res_1:access-request~2arq_1',
    'request watch cookie verifies on matching host and covered scope'
);
check(
    _stattic_access_request_watch_read($watchServing, 'private.space.fast', '/admin') === null,
    'request watch cookie rejects uncovered scopes'
);
check(
    _stattic_access_request_watch_read($watchServing, 'other.space.fast', '/docs/guide') === null,
    'request watch cookie rejects mismatched hostnames'
);
$_COOKIE[$watchCookieName] = substr((string) $encodedWatch, 0, -1) . (str_ends_with((string) $encodedWatch, 'a') ? 'b' : 'a');
check(
    _stattic_access_request_watch_read($watchServing, 'private.space.fast', '/docs/guide') === null,
    'request watch cookie rejects tampered signatures'
);
if ($savedWatchCookie === null) {
    unset($_COOKIE[$watchCookieName]);
} else {
    $_COOKIE[$watchCookieName] = $savedWatchCookie;
}

$watchLanesHtml = _stattic_access_lanes_fragment(
    $multiLanes,
    'private.space.fast',
    '/docs/',
    'request-sent',
    null,
    '/docs',
    null,
    $readWatch
);
check(
    str_contains($watchLanesHtml, 'data-sf-access-watch=')
        && str_contains($watchLanesHtml, 'wss://cast.spacefast.test/_ws/socket')
        && str_contains($watchLanesHtml, '/__spacefast/sign-in?return=%2Fdocs%2F'),
    'request-sent lanes emit signed watch metadata with sign-in approveHref'
);

// Preview gate heading: version and branch previews name the requested host and
// explain it is a preview of the Space, while respecting hideDetails.
$liveHeading = _stattic_access_gate_heading(
    ['route_name' => 'production'],
    ['displayName' => 'spacepress-todo-example.preview.space'],
    'spacepress-todo-example.preview.space'
);
check(
    $liveHeading === ['title' => 'spacepress-todo-example.preview.space is private', 'contextFragment' => ''],
    'live gate heading uses Space displayName without preview context'
);
$legacyLiveHeading = _stattic_access_gate_heading(
    ['route_name' => 'live'],
    ['displayName' => 'Design Handbook'],
    'design.example'
);
check(
    $legacyLiveHeading === ['title' => 'Design Handbook is private', 'contextFragment' => ''],
    'legacy live route_name stays on the live gate heading'
);
$versionPreviewHeading = _stattic_access_gate_heading(
    ['immutable' => true, 'version_id' => 'ver_6'],
    ['displayName' => 'spacepress-todo-example.preview.space'],
    'spacepress-todo-example--v6.preview.space:443'
);
check(
    $versionPreviewHeading['title'] === 'spacepress-todo-example--v6.preview.space is private'
        && str_contains($versionPreviewHeading['contextFragment'], 'This is a preview of spacepress-todo-example.preview.space.'),
    'version preview gate names the requested host and identifies it as a preview of the Space'
);
$titledPreviewHeading = _stattic_access_gate_heading(
    ['immutable' => true, 'version_id' => 'ver_6'],
    ['displayName' => 'Design Handbook'],
    'design-handbook--v6.preview.space'
);
check(
    $titledPreviewHeading['title'] === 'design-handbook--v6.preview.space is private'
        && str_contains($titledPreviewHeading['contextFragment'], 'This is a preview of Design Handbook.'),
    'version preview gate with custom public title names the preview host and Space title'
);
$branchPreviewHeading = _stattic_access_gate_heading(
    ['route_name' => 'staging'],
    ['displayName' => 'Design Handbook'],
    'staging--design-handbook.preview.space'
);
check(
    $branchPreviewHeading['title'] === 'staging--design-handbook.preview.space is private'
        && str_contains($branchPreviewHeading['contextFragment'], 'This is a preview of Design Handbook.'),
    'branch preview gate names the requested branch host and Space'
);
$hiddenPreviewHeading = _stattic_access_gate_heading(
    [
        'immutable' => true,
        'version_id' => 'ver_6',
        'authorization' => ['accessPage' => ['publicPreview' => ['hideDetails' => true]]],
    ],
    ['displayName' => 'Secret Roadmap'],
    'secret--v6.preview.space'
);
check(
    $hiddenPreviewHeading['title'] === 'secret--v6.preview.space is private'
        && str_contains($hiddenPreviewHeading['contextFragment'], 'This is a private preview.')
        && !str_contains($hiddenPreviewHeading['contextFragment'], 'Secret Roadmap'),
    'hideDetails preview gate names the preview host without disclosing the Space name'
);

// Uploads native serving: atomic `c -> v/<tag>` symlink flip and mixed-rollout `/wp-content/uploads/a` fallback
check(
    _stattic_v4_uploads_asset_fallback_path('/wp-content/uploads/a/_next/static/chunks/main.js') === '/_next/static/chunks/main.js',
    'uploads asset fallback strips /wp-content/uploads/a for Next immutable chunks'
);
check(
    _stattic_v4_uploads_asset_fallback_path('/wp-content/uploads/a/_astro/hero.a1b2c3d4.css') === '/_astro/hero.a1b2c3d4.css',
    'uploads asset fallback strips /wp-content/uploads/a for Astro immutable assets'
);
check(
    _stattic_v4_uploads_asset_fallback_path('/wp-content/uploads/a/../secret') === null
        && _stattic_v4_uploads_asset_fallback_path('/wp-content/uploads/a/') === null
        && _stattic_v4_uploads_asset_fallback_path('/wp-content/uploads/c/index.html') === null
        && _stattic_v4_uploads_asset_fallback_path('/index.html') === null
        && _stattic_v4_uploads_live_fallback_path('/wp-content/uploads/c/index.html') === '/index.html'
        && _stattic_v4_uploads_live_fallback_path('/wp-content/uploads/c/../secret') === null
        && _stattic_v4_uploads_live_fallback_path('/wp-content/uploads/a/chunk.js') === null,
    'uploads fallbacks strip /wp-content/uploads/{a,c} safely and reject traversal'
);
$uploadsLinkBox = sys_get_temp_dir() . '/sf-uploads-link-' . bin2hex(random_bytes(4));
$uploadsPrivateRoot = $uploadsLinkBox . '/.stattic/storage';
$uploadsPublicRoot = $uploadsLinkBox . '/wp-content/uploads';
mkdir($uploadsPrivateRoot, 0755, true);
mkdir($uploadsPublicRoot . '/v/1', 0755, true);
mkdir($uploadsPublicRoot . '/v/2', 0755, true);
file_put_contents($uploadsPublicRoot . '/v/1/index.html', '<h1>v1</h1>');
file_put_contents($uploadsPublicRoot . '/v/2/index.html', '<h1>v2</h1>');
check(
    _stattic_runtime_activate_uploads_live_link($uploadsPrivateRoot, 'missing') === false
        && _stattic_runtime_activate_uploads_live_link($uploadsPrivateRoot, '../evil') === false,
    'uploads live link ignores missing versions and rejects traversal tags'
);
check(
    _stattic_runtime_activate_uploads_live_link($uploadsPrivateRoot, '1') === true
        && readlink($uploadsPublicRoot . '/c') === 'v/1'
        && file_get_contents($uploadsPublicRoot . '/c/index.html') === '<h1>v1</h1>',
    'uploads live link activates v/1 via relative symlink c -> v/1'
);
check(
    _stattic_runtime_activate_uploads_live_link($uploadsPrivateRoot, '2') === true
        && readlink($uploadsPublicRoot . '/c') === 'v/2'
        && file_get_contents($uploadsPublicRoot . '/c/index.html') === '<h1>v2</h1>',
    'uploads live link atomically flips c -> v/2 on next release'
);
check(
    _stattic_runtime_activate_uploads_live_link($uploadsPrivateRoot, '1') === true
        && readlink($uploadsPublicRoot . '/c') === 'v/1',
    'uploads live link atomically rolls back c -> v/1'
);
// Activating a version whose uploads dir was pruned unlinks stale `c` so Nginx falls back to serve.php
check(
    _stattic_runtime_activate_uploads_live_link($uploadsPrivateRoot, 'pruned-v0') === false
        && !is_link($uploadsPublicRoot . '/c'),
    'uploads live link unlinks stale c when target version uploads tree is absent'
);
// If replacing `c` fails AND stale `c` cannot be removed (e.g. non-empty directory),
// activation must serialize on `routes/index.lock` and fail closed instead of
// leaving stale `c` serving old files.
mkdir($uploadsPublicRoot . '/c', 0755, true);
file_put_contents($uploadsPublicRoot . '/c/stale.html', 'stale');
$lockPath = $uploadsPrivateRoot . '/routes/index.lock';
@mkdir(dirname($lockPath), 0755, true);
$holderScript = sprintf(
    '$f = fopen(%s, "c+"); flock($f, LOCK_EX); echo "locked\n"; fflush(STDOUT); fgets(STDIN); flock($f, LOCK_UN); fclose($f);',
    var_export($lockPath, true)
);
$holder = proc_open([PHP_BINARY, '-r', $holderScript], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $holderPipes);
check(is_resource($holder) && trim((string) fgets($holderPipes[1])) === 'locked', 'lock holder acquired routes/index.lock');
$activatorScript = sprintf(
    'require_once %s; try { _stattic_runtime_activate_uploads_live_link(%s, "1"); echo "ok\n"; } catch (RuntimeException) { echo "threw\n"; }',
    var_export(dirname(__DIR__) . '/engine/admin/management.php', true),
    var_export($uploadsPrivateRoot, true)
);
$activator = proc_open([PHP_BINARY, '-r', $activatorScript], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $activatorPipes);
stream_set_blocking($activatorPipes[1], false);
$read = [$activatorPipes[1]];
$write = null;
$except = null;
$blockedWhileLocked = stream_select($read, $write, $except, 0, 150000) === 0;
fclose($holderPipes[0]);
fclose($holderPipes[1]);
fclose($holderPipes[2]);
proc_close($holder);
stream_set_blocking($activatorPipes[1], true);
$activatorOut = trim((string) stream_get_contents($activatorPipes[1]));
fclose($activatorPipes[0]);
fclose($activatorPipes[1]);
fclose($activatorPipes[2]);
proc_close($activator);
unlink($uploadsPublicRoot . '/c/stale.html');
rmdir($uploadsPublicRoot . '/c');
check(
    $blockedWhileLocked && $activatorOut === 'threw',
    'uploads live link waits for routes/index.lock and throws when stale c cannot be replaced or removed'
);
check(
    _stattic_runtime_activate_uploads_live_link($uploadsPrivateRoot, '1') === true
        && readlink($uploadsPublicRoot . '/c') === 'v/1',
    'uploads live link restores c -> v/1 for subsequent pruning assertions'
);

// Retired uploads v/<tag> pruning: keeps active `c` target, published versions, and keepRecent window; cleans `.pruned-*` leftovers; never touches `a/`
mkdir($uploadsPublicRoot . '/a/_next', 0755, true);
file_put_contents($uploadsPublicRoot . '/a/_next/chunk.js', 'ok');
mkdir($uploadsPublicRoot . '/v/3', 0755, true);
file_put_contents($uploadsPublicRoot . '/v/3/index.html', '<h1>v3</h1>');
mkdir($uploadsPublicRoot . '/v/4', 0755, true);
file_put_contents($uploadsPublicRoot . '/v/4/index.html', '<h1>v4</h1>');
mkdir($uploadsPublicRoot . '/v/.pruned-stale-1', 0755, true);
file_put_contents($uploadsPublicRoot . '/v/.pruned-stale-1/old.html', 'old');
touch($uploadsPublicRoot . '/v/2', time() - 300);
touch($uploadsPublicRoot . '/v/3', time() - 200);
touch($uploadsPublicRoot . '/v/4', time() - 100);
$prunedCount = _stattic_runtime_prune_uploads_versions($uploadsPrivateRoot, 'spc_prune_test', [], 1);
check(
    $prunedCount === 2
        && is_dir($uploadsPublicRoot . '/v/1')
        && !is_dir($uploadsPublicRoot . '/v/2')
        && !is_dir($uploadsPublicRoot . '/v/3')
        && is_dir($uploadsPublicRoot . '/v/4')
        && !is_dir($uploadsPublicRoot . '/v/.pruned-stale-1')
        && is_file($uploadsPublicRoot . '/a/_next/chunk.js'),
    'uploads prune removes retired v/<tag> trees while preserving active c target, keepRecent window, and global a/ pool'
);
// Fail-closed: corrupt route pointer prevents any pruning
mkdir($uploadsPrivateRoot . '/spaces/spc_prune_corrupt/routes', 0755, true);
file_put_contents($uploadsPrivateRoot . '/spaces/spc_prune_corrupt/routes/production.json', '{invalid-json');
check(
    _stattic_runtime_prune_uploads_versions($uploadsPrivateRoot, 'spc_prune_corrupt', [], 0) === 0
        && is_dir($uploadsPublicRoot . '/v/4'),
    'uploads prune fails closed when a route pointer is unreadable'
);
// SpacePress uploads assets URL & unrestricted public exposure check
$unrestrictedPublicConfig = [
    'public_exposure' => ['public' => true],
    'authorization' => [
        'fence' => 'none',
        'spaceClaimed' => true,
        'accessPage' => [],
        'grants' => [
            [
                'audience' => ['kind' => 'public'],
                'capabilities' => ['page.view'],
                'target' => ['kind' => 'live'],
                'resources' => ['include' => ['/**'], 'exclude' => []],
                'constraints' => [],
            ],
        ],
    ],
];
$partialPublicConfig = $unrestrictedPublicConfig;
$partialPublicConfig['authorization']['grants'][0]['resources']['exclude'] = ['/admin/**'];
$unclaimedPublicConfig = $unrestrictedPublicConfig;
$unclaimedPublicConfig['authorization']['spaceClaimed'] = false;

check(
    _stattic_runtime_config_allows_public_uploads($unrestrictedPublicConfig) === true
        && _stattic_runtime_config_allows_public_uploads($partialPublicConfig) === false
        && _stattic_runtime_config_allows_public_uploads($unclaimedPublicConfig) === false
        && _stattic_runtime_config_allows_public_uploads(['public_exposure' => ['public' => true]]) === false,
    'public uploads gate requires claimed unrestricted site-wide live public grant'
);
mkdir($uploadsPublicRoot . '/a/sp', 0755, true);
file_put_contents($uploadsPublicRoot . '/a/sp/bundle.js', 'sp-live');
check(
    _stattic_spacepress_uploads_assets_url($uploadsPrivateRoot, $unrestrictedPublicConfig) === SPACEFAST_SPACEPRESS_UPLOADS_ASSETS_URL
        && _stattic_spacepress_uploads_assets_url($uploadsPrivateRoot, $partialPublicConfig) === SPACEFAST_SPACEPRESS_ASSETS_URL
        && _stattic_spacepress_uploads_assets_url($uploadsPrivateRoot, ['public_exposure' => ['public' => false]]) === SPACEFAST_SPACEPRESS_ASSETS_URL,
    'spacepress uploads assets URL activates only for unrestricted public Spaces (or wp_uploads privacy_model)'
);
// Orphan uploads/a/ pruning: deletes nlink===1 orphan (when minAge elapsed), preserves nlink>1 hardlinked asset, skips a/sp and dotfiles
$casBlob = $uploadsPrivateRoot . '/cas-live-blob';
file_put_contents($casBlob, 'live-chunk');
link($casBlob, $uploadsPublicRoot . '/a/_next/live.js');
$orphanAsset = $uploadsPublicRoot . '/a/_next/orphan.js';
file_put_contents($orphanAsset, 'orphan-chunk');
file_put_contents($uploadsPublicRoot . '/a/_next/.sf-a-inflight', 'tmp');
check(
    _stattic_runtime_prune_orphan_uploads_assets($uploadsPrivateRoot, 3600) === 0
        && is_file($orphanAsset),
    'uploads orphan asset prune respects ctime grace window even when file mtime is old'
);
$orphansRemoved = _stattic_runtime_prune_orphan_uploads_assets($uploadsPrivateRoot, 0);
check(
    $orphansRemoved === 2
        && !is_file($orphanAsset)
        && is_file($uploadsPublicRoot . '/a/_next/live.js')
        && is_file($uploadsPublicRoot . '/a/_next/.sf-a-inflight')
        && is_file($uploadsPublicRoot . '/a/sp/bundle.js'),
    'uploads orphan asset prune removes eligible nlink===1 orphans while keeping CAS-linked assets, dotfiles, and a/sp/'
);
// Retiring uploads tree on privatization removes c, v/, and a/
_stattic_runtime_retire_uploads_tree($uploadsPrivateRoot);
check(
    !is_link($uploadsPublicRoot . '/c')
        && !is_dir($uploadsPublicRoot . '/v')
        && !is_dir($uploadsPublicRoot . '/a'),
    'retiring uploads tree removes live symlink c, v/, and a/ on Space privatization'
);
_stattic_runtime_rm_uploads_tree($uploadsLinkBox);

// --- Internal SpacePress source bundle resolution (includeInternal) ---
$spBundleBase = realpath(sys_get_temp_dir()) . '/sf-sp-bundle-resolve-' . bin2hex(random_bytes(6));
$spBundleRoot = $spBundleBase . '/.stattic/storage';
$spBundleSpace = 'spc_bundle_resolve';
$spBundleVersion = 'ver_bundle_resolve';
$spBundleVersionRoot = _stattic_version_root($spBundleRoot, $spBundleSpace, $spBundleVersion);
mkdir($spBundleVersionRoot, 0o777, true);
$spBundleSha = str_repeat('a', 64);
file_put_contents(
    $spBundleVersionRoot . '/metadata.json',
    json_encode([
        'spaceId' => $spBundleSpace,
        'versionId' => $spBundleVersion,
        STATTIC_RUNTIME_VERSION_CATALOG_KEY => [
            'format' => STATTIC_RUNTIME_VERSION_CATALOG_FORMAT,
            'spaceId' => $spBundleSpace,
            'versionId' => $spBundleVersion,
            'paths' => [
                '.spacepress-source/app.spacepress.json' => [
                    'source' => ['sha256' => $spBundleSha, 'size' => 128, 'contentType' => 'application/json'],
                    'public' => false,
                ],
            ],
            'variants' => [],
        ],
    ])
);
check(
    _stattic_runtime_resolve_version_file($spBundleRoot, $spBundleSpace, $spBundleVersion, '.spacepress-source/app.spacepress.json', 'source', false, false) === null,
    'version file resolution keeps internal SpacePress bundles hidden by default'
);
$spBundleResolved = _stattic_runtime_resolve_version_file($spBundleRoot, $spBundleSpace, $spBundleVersion, '.spacepress-source/app.spacepress.json', 'source', false, true);
check(
    is_array($spBundleResolved) && ($spBundleResolved['sha'] ?? null) === $spBundleSha && ($spBundleResolved['size'] ?? null) === 128,
    'version file resolution returns internal SpacePress bundles when includeInternal is enabled'
);
_stattic_job_runner_unit_rm_recursive($spBundleBase);

// --- SpacePress wp-login Share routing & native admin-embed protocol unit checks ---
require_once __DIR__ . '/../engine/shared/admin-embed.php';
require_once __DIR__ . '/../engine/wordpress/typedpress.php';

check(
    _stattic_content_admin_wp_login_return_path('demo.space.fast', '/dashboard?tab=1') === '/dashboard?tab=1',
    'wp-login return path keeps root-relative paths with query'
);
check(
    _stattic_content_admin_wp_login_return_path('demo.space.fast', 'https://demo.space.fast/posts?p=2') === '/posts?p=2',
    'wp-login return path normalizes same-host absolute URLs'
);
check(
    _stattic_content_admin_wp_login_return_path('demo.space.fast', 'https://evil.test/phish') === '/',
    'wp-login return path rejects cross-host absolute URLs'
);
check(
    _stattic_content_admin_wp_login_return_path('demo.space.fast', '//evil.test/phish') === '/',
    'wp-login return path rejects protocol-relative URLs'
);
check(
    _stattic_content_admin_wp_login_return_path('demo.space.fast', 'https://user@demo.space.fast/admin') === '/',
    'wp-login return path rejects URLs with userinfo'
);
check(
    _stattic_content_admin_wp_login_return_path('127.0.0.1:8080', 'http://127.0.0.1:8080/dashboard?tab=1') === '/dashboard?tab=1',
    'wp-login return path preserves matching host:port authorities'
);
check(
    _stattic_content_admin_wp_login_return_path('demo.space.fast', 'https://demo.space.fast:443/posts') === '/posts'
        && _stattic_content_admin_wp_login_return_path('demo.space.fast:443', 'https://demo.space.fast/posts') === '/posts',
    'wp-login return path accepts explicit default scheme ports matching host authority'
);
check(
    _stattic_content_admin_wp_login_return_path('demo.space.fast', 'https://demo.space.fast:8443/dashboard') === '/'
        && _stattic_content_admin_wp_login_return_path('127.0.0.1:8080', 'http://127.0.0.1/dashboard') === '/'
        && _stattic_content_admin_wp_login_return_path('127.0.0.1:8080', 'http://127.0.0.1:9999/dashboard') === '/'
        && _stattic_content_admin_wp_login_return_path('demo.space.fast:443', 'http://demo.space.fast/dashboard') === '/',
    'wp-login return path rejects mismatched ports'
);
$loginHookProbe = <<<'PHP'
$hooks = [];
function add_filter(string $tag, callable|string $fn, int $priority = 10, int $args = 1): bool {
    $GLOBALS['hooks'][$tag][] = [$priority, $fn];
    return true;
}
function add_action(string $tag, callable|string $fn, int $priority = 10, int $args = 1): bool {
    return add_filter($tag, $fn, $priority, $args);
}
function has_action(string $tag, callable|string|false $fn = false): bool|int {
    foreach ($GLOBALS['hooks'][$tag] ?? [] as [$priority, $cb]) {
        if ($fn === false || $cb === $fn) return $priority;
    }
    return false;
}
require_once $argv[1];
$GLOBALS['SPACEFAST_PAGE_SERVING'] = ['users' => ['enabled' => false]];
spacefast_tp_install_login_hooks();
$withoutAccounts = has_action('login_form', 'spacefast_tp_render_login_form_spacefast_option');
$GLOBALS['hooks'] = [];
$GLOBALS['SPACEFAST_PAGE_SERVING'] = ['users' => ['enabled' => true]];
spacefast_tp_install_login_hooks();
$withAccounts = has_action('login_form', 'spacefast_tp_render_login_form_spacefast_option');
echo json_encode(['without' => $withoutAccounts, 'with' => $withAccounts]);
PHP;
$loginHookCmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($loginHookProbe) . ' ' . escapeshellarg(__DIR__ . '/../engine/wordpress/typedpress.php');
$loginHookOut = json_decode((string) shell_exec($loginHookCmd), true);
check(
    is_array($loginHookOut) && ($loginHookOut['without'] ?? null) === false && ($loginHookOut['with'] ?? null) === 20,
    'login_form hook is absent without app accounts (keeping LoginForm cacheable) and registered with app accounts'
);
check(
    _stattic_spacepress_has_app_accounts(['users' => ['enabled' => false]], ['summary' => ['identity' => false]]) === false,
    'has_app_accounts is false when neither Space Users nor SpacePress identity is enabled'
);
check(
    _stattic_spacepress_has_app_accounts(['users' => ['enabled' => true]], null) === true,
    'has_app_accounts is true when Space Users is enabled'
);
check(
    _stattic_spacepress_has_app_accounts([], ['summary' => ['identity' => true]]) === true,
    'has_app_accounts is true when SpacePress manifest summary.identity is true'
);
check(
    _stattic_spacepress_has_app_accounts([], ['identity' => true]) === true,
    'has_app_accounts is true when legacy top-level manifest.identity is true'
);

$savedEmbedOrigin = $GLOBALS['SPACEFAST_ADMIN_EMBED_ORIGIN'] ?? null;
$savedEmbedNative = $GLOBALS['SPACEFAST_ADMIN_EMBED_NATIVE'] ?? null;
$savedGetTheme = $_GET['theme'] ?? null;
$GLOBALS['SPACEFAST_ADMIN_EMBED_ORIGIN'] = 'https://my.spacefast.test';
$GLOBALS['SPACEFAST_ADMIN_EMBED_NATIVE'] = false;
$_GET['theme'] = 'dark';
$nativeBoot = _stattic_admin_embed_boot_context([
    'embed' => false,
    'theme' => null,
    'return_path' => '/posts/hello',
]);
check(
    $nativeBoot['embed'] === true
        && $nativeBoot['theme'] === 'dark'
        && $nativeBoot['return_path'] === null
        && ($GLOBALS['SPACEFAST_ADMIN_EMBED_NATIVE'] ?? false) === true,
    'admin-embed enables native spacepress:* boot context, syncs theme, and clears return_path'
);
$nativeHead = _stattic_admin_embed_head_markup('https://my.spacefast.test', true);
check(
    str_contains($nativeHead, 'id="spacefast-admin-embed-guard"')
        && str_contains($nativeHead, 'spacepress:theme')
        && !str_contains($nativeHead, 'id="spacefast-admin-embed"'),
    'native admin-embed head prints origin guard without legacy reporter script'
);
$legacyBoot = _stattic_admin_embed_boot_context(['mount_url' => '/wp-admin/new/']);
check(
    !array_key_exists('embed', $legacyBoot)
        && ($GLOBALS['SPACEFAST_ADMIN_EMBED_NATIVE'] ?? true) === false,
    'admin-embed keeps legacy fallback mode for pre-1.0 bundles without embed/theme boot keys'
);
$legacyHead = _stattic_admin_embed_head_markup('https://my.spacefast.test', false);
check(
    str_contains($legacyHead, 'id="spacefast-admin-embed"')
        && !str_contains($legacyHead, 'id="spacefast-admin-embed-guard"'),
    'legacy admin-embed head keeps spacefast:admin fallback reporter'
);
check(
    spacefast_sp_admin_return_link_compat(['mount_url' => '/wp-admin/new/']) === ['mount_url' => '/wp-admin/new/'],
    'return-link compat is a no-op while SPACEFAST_ADMIN_EMBED_ORIGIN is active'
);
if ($savedEmbedOrigin === null) unset($GLOBALS['SPACEFAST_ADMIN_EMBED_ORIGIN']); else $GLOBALS['SPACEFAST_ADMIN_EMBED_ORIGIN'] = $savedEmbedOrigin;
if ($savedEmbedNative === null) unset($GLOBALS['SPACEFAST_ADMIN_EMBED_NATIVE']); else $GLOBALS['SPACEFAST_ADMIN_EMBED_NATIVE'] = $savedEmbedNative;
if ($savedGetTheme === null) unset($_GET['theme']); else $_GET['theme'] = $savedGetTheme;

if ($failures !== []) {
    fwrite(STDERR, "unit.php FAILED:\n");
    foreach ($failures as $failure) {
        fwrite(STDERR, "  - {$failure}\n");
    }
    exit(1);
}
echo "unit.php ok ({$assertions} assertions)\n";
