import { expect, test } from "bun:test";
import path from "node:path";

const repoRoot = path.resolve(import.meta.dir, "../..");
const modulePath = path.join(repoRoot, "runtime/engine/shared/content-admin.php");
const principalModulePath = path.join(repoRoot, "runtime/engine/shared/content-principal.php");

test("content admin tickets are one-use and sessions are host-bound and tamper-evident", async () => {
  const script = String.raw`
$GLOBALS['records'] = [];
$GLOBALS['authorizations'] = [];
const STATTIC_LOCK_WAIT = 'wait';
function _stattic_record_store(string $root, array $descriptor = []): array { return ['root' => $root]; }
function _stattic_record_store_ensure(array $store): void {}
function _stattic_record_store_sweep(array $store, ?int $now = null): int { return 0; }
function _stattic_record_store_claim(array $store, string $id, array $record, int $expiresAt): bool {
  if (isset($GLOBALS['records'][$id])) return false;
  $GLOBALS['records'][$id] = $record;
  return true;
}
function _stattic_record_store_delete(array $store, string $id): void { unset($GLOBALS['records'][$id]); }
function _stattic_record_store_mutate(array $store, string $id, callable $critical): mixed {
  return $critical($GLOBALS['records'][$id] ?? null);
}
function _stattic_lazy_minted_secret(string $root, string $name, int $bytes): ?string {
  return str_repeat('ab', $bytes);
}
function _stattic_runtime_instance_id(): string { return 'rti_content'; }
function _stattic_base64url_encode(string $value): string {
  return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}
function _stattic_cookies_secure(): bool { return true; }
function _stattic_id_valid(string $value): bool {
  return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $value) === 1;
}
function _stattic_absolute_url_origin(string $value): ?string {
  $parts = parse_url($value);
  if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) return null;
  return $parts['scheme'] . '://' . $parts['host']
    . (isset($parts['port']) ? ':' . $parts['port'] : '');
}
function _sf_pointer_read(string $name, string $path): array {
  return array_key_exists($path, $GLOBALS['authorizations'])
    ? ['kind' => 'present', 'value' => $GLOBALS['authorizations'][$path]]
    : ['kind' => 'absent'];
}
function _stattic_space_write_lock_with(
  string $privateRoot,
  string $spaceId,
  string $mode,
  ?callable $unavailable,
  callable $critical
): mixed { return $critical(); }
function _stattic_runtime_write_json_atomic(string $path, array $value): void {
  $GLOBALS['authorizations'][$path] = $value;
}
require $argv[1];
require $argv[2];
$assertion = [
  'format' => 'spacefast.principal',
  'version' => 1,
  'audience' => [
    'spaceId' => 'spc_123',
    'runtimeInstanceId' => 'rti_content',
    'host' => 'https://space.example',
  ],
  'sessionVersion' => 3,
  'accessGeneration' => 7,
  'nonce' => 'principal-nonce-1234',
  'issuedAt' => 990,
  'expiresAt' => 1050,
  'wordpressRole' => 'editor',
  'actor' => ['kind' => 'user', 'id' => 'usr_123'],
  'subject' => ['issuer' => 'https://api.spacefast.test/v1/auth', 'subject' => 'usr_123'],
  'profile' => ['displayName' => 'Ada'],
];
$serviceAssertion = $assertion;
$serviceAssertion['actor'] = ['kind' => 'service', 'id' => 'api-key:key_123'];
unset($serviceAssertion['subject']);
$anonymousAssertion = $assertion;
$anonymousAssertion['actor'] = ['kind' => 'anonymous'];
$anonymousAssertion['wordpressRole'] = null;
unset($anonymousAssertion['subject'], $anonymousAssertion['profile']);
$principal = _stattic_content_principal_assertion($assertion, 'spc_123', 'space.example', 1000);
$authorization = _stattic_content_admin_apply_authorization('/private', [
  'spaceId' => 'spc_123',
  'accessGeneration' => 7,
]);
$wordpressAccess = ['surface' => 'wordpress'];
$zeroCollectionsAccess = [
  'surface' => 'zero',
  'initialScreen' => 'collections',
  'allowedScreens' => ['collections'],
];
$zeroUsersAccess = [
  'surface' => 'zero',
  'initialScreen' => 'users',
  'allowedScreens' => ['collections', 'users'],
];
$ticket = _stattic_content_admin_mint_ticket('/private', 'space.example', $principal, $authorization, 'editor', 'https://my.spacefast.test', $wordpressAccess, 'https://public.example', 1000);
$first = _stattic_content_admin_consume_ticket('/private', $ticket['token'], 'space.example', 1001);
$again = _stattic_content_admin_consume_ticket('/private', $ticket['token'], 'space.example', 1001);
$wrongHostTicket = _stattic_content_admin_mint_ticket('/private', 'space.example', $principal, $authorization, 'editor', 'https://my.spacefast.test', $wordpressAccess, 'https://public.example', 1000);
$wrongHost = _stattic_content_admin_consume_ticket('/private', $wrongHostTicket['token'], 'other.example', 1001);
// A landing screen rides the ticket, and only from the closed set. The launch
// entrypoint refuses an unrecognized one outright; the mint refuses to carry it
// either way, so a record can never name a screen redemption would honour.
$usersTicket = _stattic_content_admin_mint_ticket('/private', 'space.example', $principal, $authorization, 'editor', 'https://my.spacefast.test', $zeroUsersAccess, 'https://public.example', 1000);
$usersLaunch = _stattic_content_admin_consume_ticket('/private', $usersTicket['token'], 'space.example', 1001);
$inventedTicket = _stattic_content_admin_mint_ticket('/private', 'space.example', $principal, $authorization, 'editor', 'https://my.spacefast.test', [
  'surface' => 'zero',
  'initialScreen' => 'plugins',
  'allowedScreens' => ['collections'],
], 'https://public.example', 1000);
$duplicateTicket = _stattic_content_admin_mint_ticket('/private', 'space.example', $principal, $authorization, 'editor', 'https://my.spacefast.test', [
  'surface' => 'zero',
  'initialScreen' => 'collections',
  'allowedScreens' => ['collections', 'collections'],
], 'https://public.example', 1000);
$reorderedTicket = _stattic_content_admin_mint_ticket('/private', 'space.example', $principal, $authorization, 'editor', 'https://my.spacefast.test', [
  'surface' => 'zero',
  'initialScreen' => 'users',
  'allowedScreens' => ['users', 'collections'],
], 'https://public.example', 1000);
$session = _stattic_content_admin_mint_session('/private', 'space.example', 42, $principal, $authorization, 'editor', 'https://my.spacefast.test', $zeroCollectionsAccess, 'https://public.example', 1000);
$valid = _stattic_content_admin_verify_session('/private', $session['token'], 'space.example', 1001);
[$payload, $signature] = explode('.', $session['token']);
$tamperedClaims = json_decode(_stattic_content_admin_base64url_decode($payload), true);
$tamperedClaims['public_origin'] = 'https://another-space.example';
$tampered = _stattic_base64url_encode(json_encode($tamperedClaims)) . '.' . $signature;
$nextAuthorization = _stattic_content_admin_apply_authorization('/private', [
  'spaceId' => 'spc_123',
  'accessGeneration' => 8,
]);
$revoked = _stattic_content_admin_verify_session('/private', $session['token'], 'space.example', 1001);
$staleProjection = _stattic_content_admin_apply_authorization('/private', [
  'spaceId' => 'spc_123',
  'accessGeneration' => 7,
]);
// A record at this Space's path that names another Space, with the very
// generation a session carries, is not this Space's record: the session and a
// ticket minted at that generation no longer match it.
$foreignSession = _stattic_content_admin_mint_session('/private', 'space.example', 42, $principal, $nextAuthorization, 'editor', 'https://my.spacefast.test', $zeroCollectionsAccess, 'https://public.example', 1000);
$foreignTicket = _stattic_content_admin_mint_ticket('/private', 'space.example', $principal, $nextAuthorization, 'editor', 'https://my.spacefast.test', $wordpressAccess, 'https://public.example', 1000);
$GLOBALS['authorizations'][_stattic_content_admin_authorization_path('/private', 'spc_123')] = [
  'space_id' => 'spc_other',
  'access_generation' => 8,
];
$foreignRecord = [
  'session' => _stattic_content_admin_verify_session('/private', $foreignSession['token'], 'space.example', 1001),
  'ticket_matches' => _stattic_content_admin_authorization_matches('/private', $nextAuthorization),
];
echo json_encode([
  'first' => $first,
  'again' => $again,
  'users_access' => $usersLaunch['access'],
  'invented_ticket' => $inventedTicket,
  'duplicate_ticket' => $duplicateTicket,
  'reordered_ticket' => $reorderedTicket,
  'wrong_host_ticket' => $wrongHost,
  'valid' => $valid,
  'revoked' => $revoked,
  'stale_projection' => $staleProjection,
  'foreign_record' => $foreignRecord,
  'wrong_host_session' => _stattic_content_admin_verify_session('/private', $session['token'], 'other.example', 1001),
  'expired_session' => _stattic_content_admin_verify_session('/private', $session['token'], 'space.example', 5001),
  'expiry_boundary' => _stattic_content_admin_verify_session('/private', $session['token'], 'space.example', 4600),
  'tampered_session' => _stattic_content_admin_verify_session('/private', $tampered, 'space.example', 1001),
  'principal' => $principal,
  'wrong_audience' => _stattic_content_principal_assertion(
    array_replace_recursive($assertion, ['audience' => ['spaceId' => 'spc_other']]),
    'spc_123',
    'space.example',
    1000
  ),
  'expired_assertion' => _stattic_content_principal_assertion($assertion, 'spc_123', 'space.example', 1050),
  'email_is_not_identity' => _stattic_content_principal_assertion(
    $assertion + ['email' => 'same@example.com'],
    'spc_123',
    'space.example',
    1000
  ),
  // The role is not optional and not free-form: it is the control plane's Grant
  // decision, so an assertion that omits it or invents one is not an assertion.
  'role_missing' => _stattic_content_principal_assertion(
    array_diff_key($assertion, ['wordpressRole' => null]),
    'spc_123',
    'space.example',
    1000
  ),
  'role_unknown' => _stattic_content_principal_assertion(
    array_replace($assertion, ['wordpressRole' => 'author']),
    'spc_123',
    'space.example',
    1000
  ),
  'anonymous_with_role' => _stattic_content_principal_assertion(
    array_replace($anonymousAssertion, ['wordpressRole' => 'editor']),
    'spc_123',
    'space.example',
    1000
  ),
  'service' => _stattic_content_principal_assertion($serviceAssertion, 'spc_123', 'space.example', 1000),
  'anonymous' => _stattic_content_principal_assertion($anonymousAssertion, 'spc_123', 'space.example', 1000),
  // The editor lane is /wp-admin, /wp-json AND /?rest_route=: the admin
  // screens save through the REST API, which answers on the query form when
  // pretty permalinks are off. A gate that answers one and not the others has
  // a hole.
  'paths' => [
    _stattic_content_admin_request_path('/wp-admin'),
    _stattic_content_admin_request_path('/wp-admin/edit.php'),
    _stattic_content_admin_request_path('/wp-admin/new'),
    _stattic_content_admin_request_path('/wp-admin/new/screens/todo-admin-screen'),
    _stattic_content_admin_request_path('/wp-admin/new/', ['rest_route' => '/wp/v2/posts']),
    _stattic_content_admin_request_path('/wp-json'),
    _stattic_content_admin_request_path('/wp-json/wp/v2/posts'),
    _stattic_content_admin_request_path('/', ['rest_route' => '/wp/v2/types']),
    _stattic_content_admin_request_path('/'),
    _stattic_content_admin_request_path('/wp-adminx'),
    _stattic_content_admin_request_path('/wp-login.php'),
    _stattic_content_admin_request_path('/index.html'),
  ],
]);
`;
  const process = Bun.spawn(["php", "-r", script, modulePath, principalModulePath], {
    cwd: repoRoot,
    stderr: "pipe",
    stdout: "pipe",
  });
  const [exitCode, stdout, stderr] = await Promise.all([
    process.exited,
    new Response(process.stdout).text(),
    new Response(process.stderr).text(),
  ]);

  expect({ exitCode, stderr }).toEqual({ exitCode: 0, stderr: "" });
  expect(JSON.parse(stdout)).toEqual({
    first: {
      principal: {
        kind: "user",
        actor_id: "usr_123",
        session_version: 3,
        access_generation: 7,
        nonce: "principal-nonce-1234",
        expires_at: 1050,
        wordpress_role: "editor",
        profile: { display_name: "Ada" },
        issuer: "https://api.spacefast.test/v1/auth",
        subject: "usr_123",
      },
      authorization: { space_id: "spc_123", access_generation: 7 },
      wordpress_role: "editor",
      frame_origin: "https://my.spacefast.test",
      public_origin: "https://public.example",
      access: { surface: "wordpress" },
    },
    again: null,
    users_access: {
      surface: "zero",
      initial_screen: "users",
      allowed_screens: ["collections", "users"],
    },
    invented_ticket: null,
    duplicate_ticket: null,
    reordered_ticket: null,
    wrong_host_ticket: null,
    valid: {
      user_id: 42,
      principal: {
        kind: "user",
        actor_id: "usr_123",
        session_version: 3,
        access_generation: 7,
        nonce: "principal-nonce-1234",
        expires_at: 1050,
        wordpress_role: "editor",
        profile: { display_name: "Ada" },
        issuer: "https://api.spacefast.test/v1/auth",
        subject: "usr_123",
      },
      space_id: "spc_123",
      access_generation: 7,
      wordpress_role: "editor",
      frame_origin: "https://my.spacefast.test",
      public_origin: "https://public.example",
      access: {
        surface: "zero",
        initial_screen: "collections",
        allowed_screens: ["collections"],
      },
      expires_at: 4600,
    },
    revoked: null,
    stale_projection: { space_id: "spc_123", access_generation: 8 },
    foreign_record: { session: null, ticket_matches: false },
    wrong_host_session: null,
    expired_session: null,
    expiry_boundary: null,
    tampered_session: null,
    principal: {
      kind: "user",
      actor_id: "usr_123",
      session_version: 3,
      access_generation: 7,
      nonce: "principal-nonce-1234",
      expires_at: 1050,
      wordpress_role: "editor",
      profile: { display_name: "Ada" },
      issuer: "https://api.spacefast.test/v1/auth",
      subject: "usr_123",
    },
    wrong_audience: null,
    expired_assertion: null,
    email_is_not_identity: null,
    role_missing: null,
    role_unknown: null,
    anonymous_with_role: null,
    service: {
      kind: "service",
      actor_id: "api-key:key_123",
      session_version: 3,
      access_generation: 7,
      nonce: "principal-nonce-1234",
      expires_at: 1050,
      wordpress_role: "editor",
      profile: { display_name: "Ada" },
    },
    anonymous: {
      kind: "anonymous",
      session_version: 3,
      access_generation: 7,
      nonce: "principal-nonce-1234",
      expires_at: 1050,
      wordpress_role: null,
    },
    paths: [true, true, false, false, true, true, true, true, false, false, true, false],
  });
});

// A parity guard: the grant→WordPress-role mapping has two callers because the
// two lanes learn the capabilities at different moments (see
// _stattic_wordpress_role_for_capabilities). Both read the one role table, the
// PHP side through its generated copy, so this runs both over the same inputs
// and fails when they diverge.
test("the runtime's Space and WordPress roles match the control plane's for every capability set", async () => {
  const [
    { wordpressRoleForGrantCapabilities },
    { accessRoleForCapabilities },
    { GRANT_CAPABILITIES },
  ] = await Promise.all([
    import("../../packages/common/src/contracts/principal-assertion.ts"),
    import("../../packages/common/src/contracts/access-core.ts"),
    import("../../packages/common/src/contracts/grants-core.ts"),
  ]);
  // Every subset of the capabilities: the precedence between them is the
  // whole answer, and there are only 2^5 of them.
  const cases = Array.from({ length: 2 ** GRANT_CAPABILITIES.length }, (_, mask) =>
    GRANT_CAPABILITIES.filter((_, bit) => (mask & (1 << bit)) !== 0),
  );

  const script = String.raw`
require $argv[1];
$cases = json_decode($argv[2], true);
echo json_encode(array_map(
  static fn (array $capabilities): array => [
    _stattic_space_role_for_capabilities($capabilities),
    _stattic_wordpress_role_for_capabilities($capabilities),
  ],
  $cases
));
`;
  const process = Bun.spawn(["php", "-r", script, modulePath, JSON.stringify(cases)], {
    cwd: repoRoot,
    stderr: "pipe",
    stdout: "pipe",
  });
  const [exitCode, stdout, stderr] = await Promise.all([
    process.exited,
    new Response(process.stdout).text(),
    new Response(process.stderr).text(),
  ]);
  expect(exitCode, stderr).toBe(0);
  expect(JSON.parse(stdout)).toEqual(
    cases.map((c) => [accessRoleForCapabilities(c), wordpressRoleForGrantCapabilities(c)]),
  );
});

// The query spelling of REST (`/?rest_route=`) addresses the same resource as
// the pretty spelling but arrives at `/`. It must canonicalize to the SAME
// `/wp-json` path the pretty spelling names, or a Grant that scopes `/wp-json`
// would bind only one of the two ways to call the identical endpoint.
test("the REST access path canonicalizes the query spelling onto /wp-json", async () => {
  const cases = [
    ["/wp-json", {}],
    ["/wp-json/wp/v2/posts", {}],
    ["/", { rest_route: "/wp/v2/posts" }],
    ["/", { rest_route: "/" }],
    ["/", { rest_route: "" }],
    ["/", { rest_route: "wp/v2/posts" }],
    ["/", { rest_route: [] }],
    ["/", {}],
    ["/about", {}],
    ["/wp-json/wp/v2/posts", { rest_route: "/spacefast/v1/redirects" }],
    ["/about", { rest_route: "/wp/v2/posts" }],
    ["/feed/", { rest_route: "" }],
    ["/zero-admin", { rest_route: "/wp/v2/posts" }],
    ["/zero-admin/users", { rest_route: "/wp/v2/posts" }],
    ["/wp%2Djson/wp/v2/users", {}],
    ["/index.php/wp-json/wp/v2/users/", {}],
    // The dashboard runs for any /zero-admin path, so its checks see that path.
    ["/zero-admin/..%2Fwp-json/wp/v2/users", {}],
  ] as const;

  const script = String.raw`
require $argv[1];
$cases = json_decode($argv[2], true);
echo json_encode(array_map(
  static fn (array $case): array => [_stattic_content_rest_access_path($case[0], $case[1]), _stattic_content_rest_request_path($case[0], $case[1])],
  $cases
));
`;
  const process = Bun.spawn(["php", "-r", script, modulePath, JSON.stringify(cases)], {
    cwd: repoRoot,
    stderr: "pipe",
    stdout: "pipe",
  });
  const [exitCode, stdout, stderr] = await Promise.all([
    process.exited,
    new Response(process.stdout).text(),
    new Response(process.stderr).text(),
  ]);
  expect(exitCode, stderr).toBe(0);
  expect(JSON.parse(stdout)).toEqual([
    ["/wp-json", true],
    ["/wp-json/wp/v2/posts", true],
    ["/wp-json/wp/v2/posts", true],
    ["/wp-json", true],
    ["/", false],
    ["/wp-json/wp/v2/posts", true],
    ["/", false],
    ["/", false],
    ["/about", false],
    ["/wp-json/spacefast/v1/redirects", true],
    ["/wp-json/wp/v2/posts", true],
    ["/feed/", false],
    ["/zero-admin", true],
    ["/zero-admin/users", true],
    ["/wp-json/wp/v2/users", true],
    ["/wp-json/wp/v2/users/", true],
    ["/zero-admin/..%2Fwp-json/wp/v2/users", false],
  ]);
});

test("access-rules.php loads _stattic_wordpress_role_for_capabilities without content-admin.php", async () => {
  const accessRulesPath = path.join(repoRoot, "runtime/engine/runtime/access-rules.php");
  const script = String.raw`
require_once $argv[1];
echo json_encode([
  'defined' => function_exists('_stattic_wordpress_role_for_capabilities'),
  'content_admin_loaded' => function_exists('_stattic_content_admin_request_path'),
  'role' => _stattic_wordpress_role_for_capabilities(['page.view', 'access.manage']),
]);
`;
  const proc = Bun.spawn(["php", "-r", script, accessRulesPath], {
    cwd: repoRoot,
    stderr: "pipe",
    stdout: "pipe",
  });
  const [exitCode, stdout, stderr] = await Promise.all([
    proc.exited,
    new Response(proc.stdout).text(),
    new Response(proc.stderr).text(),
  ]);
  expect(exitCode, stderr).toBe(0);
  expect(JSON.parse(stdout)).toEqual({
    defined: true,
    content_admin_loaded: false,
    role: "administrator",
  });
});

test("editor landings preserve classic paths and open canonical embedded SpacePress routes directly", async () => {
  const script = String.raw`
require_once $argv[1];
echo json_encode([
  'spacepress_root' => _stattic_content_admin_landing(['surface' => 'wordpress', 'path' => '/wp-admin/new/']),
  'embedded_root' => _stattic_content_admin_landing(['surface' => 'wordpress', 'path' => '/wp-admin/new?embed=1', 'embedded' => true]),
  'encoded_path' => _stattic_content_admin_landing(['surface' => 'wordpress', 'path' => '/wp-admin/new/collections%2Fposts?embed=1', 'embedded' => true]),
  'spacepress_edit' => _stattic_content_admin_landing(['surface' => 'wordpress', 'path' => '/wp-admin/new/collections/posts/hello-world']),
  'classic_edit' => _stattic_content_admin_landing(['surface' => 'wordpress', 'path' => '/wp-admin/post.php?post=12&action=edit']),
  'classic_default' => _stattic_content_admin_landing(['surface' => 'wordpress']),
]);
`;
  const proc = Bun.spawn(["php", "-r", script, modulePath], {
    cwd: repoRoot,
    stderr: "pipe",
    stdout: "pipe",
  });
  const [exitCode, stdout, stderr] = await Promise.all([
    proc.exited,
    new Response(proc.stdout).text(),
    new Response(proc.stderr).text(),
  ]);
  expect(exitCode, stderr).toBe(0);
  expect(JSON.parse(stdout)).toEqual({
    spacepress_root: "/wp-admin/new/",
    embedded_root: "/wp-admin/admin.php?page=spacepress-admin&p=%2F%3Fembed%3D1",
    encoded_path: "/wp-admin/new/collections%2Fposts?embed=1",
    spacepress_edit: "/wp-admin/new/collections/posts/hello-world",
    classic_edit: "/wp-admin/post.php?post=12&action=edit&classic=1",
    classic_default: "/wp-admin/index.php?classic=1",
  });
});
