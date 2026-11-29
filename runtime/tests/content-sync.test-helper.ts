// Drives the real source-sync kernel against the real pinned serializers: the
// WordPress php-toolkit for Markdown and Automattic's blocks-engine transformer
// for HTML. Nothing here stubs the serializer or the block layer, because what
// those pinned bytes actually do to a document IS the lane — a substitute would
// prove nothing about what a repo file ends up holding.
//
// One driver, two formats. The reconciliation is format-blind, so re-running it
// per format would be nine copies of one proof; each format's suite asserts
// only what its own serializer decides.
import {
  copyFileSync,
  mkdirSync,
  mkdtempSync,
  realpathSync,
  symlinkSync,
  writeFileSync,
} from "node:fs";
import os from "node:os";
import path from "node:path";

import { fetchBlocksEnginePlugin } from "../../scripts/fetch-blocks-engine.mjs";
import { fetchToolkitPhar } from "../../scripts/fetch-wp-php-toolkit.mjs";

const repoRoot = path.resolve(import.meta.dir, "../..");
const kernel = path.join(repoRoot, "runtime/engine/wordpress/content-kernel.php");
const SPACE_ID = "spc_alpha";
const BINDING = "sync.projects-body";
/**
 * A compile-class binding: `.tsx` compiles into blocks and nothing writes back
 * to it, so the editor taking its page over produces a NEW HTML file rather
 * than a reconciliation. Declared beside the two-way binding because one
 * release carries both classes.
 */
export const TSX_BINDING =
  "sync.pages." + new Bun.CryptoHasher("sha256").update("/docs/about").digest("hex").slice(0, 32);
export const TSX_SOURCE = "pages/docs/about.tsx";
/** Where a post the editor created — no file behind it — materializes. */
export const MATERIALIZE_DIRECTORY = "content/posts";

export type SyncFormat = "md" | "html";

/** One source path per format, so a binding's format and its extension agree. */
const SOURCE = {
  md: "content/projects/launch.md",
  html: "content/projects/launch.html",
} as const satisfies Record<SyncFormat, string>;

// Both pinned artifacts are build dependencies, like the runtime engine zip:
// fetched once, cached outside the tree, and required rather than skipped
// around, so a missing one fails loudly instead of quietly proving less.
const toolkitPhar = await fetchToolkitPhar();
const blocksEnginePlugin = await fetchBlocksEnginePlugin();

/**
 * A release root the real `spacefast_content_model_read_release` will accept: the
 * binding the kernel resolves has to come from a verified ContentModelRelease, not
 * from the request, so the test builds one instead of stubbing the lookup.
 */
function releaseRoot(format: SyncFormat) {
  const root = realpathSync(mkdtempSync(path.join(os.tmpdir(), "spacefast-source-sync-")));
  const storage = path.join(root, ".stattic/storage");
  const revision = `sha256:${"a".repeat(64)}`;
  const dir = path.join(storage, `spaces/${SPACE_ID}/content-model/releases`, revision.slice(7));
  mkdirSync(dir, { recursive: true });
  const engineRelease = path.join(root, ".stattic/releases/test-engine");
  mkdirSync(engineRelease, { recursive: true });
  symlinkSync(path.join(repoRoot, "runtime/engine"), path.join(engineRelease, "engine"));
  writeFileSync(path.join(root, ".stattic/active-release"), "releases/test-engine");
  const loader = path.join(root, "wp-content/mu-plugins/spacefast-content.php");
  mkdirSync(path.dirname(loader), { recursive: true });
  copyFileSync(path.join(repoRoot, "runtime/custom-redirects.php"), loader);
  // Core loads the page cache drop-in before any plugin, as wp-settings.php does,
  // and anything printed while booting (a notice, a plugin's stray echo) lands in
  // its buffer.
  const pageCache = path.join(root, "wp-content/advanced-cache.php");
  writeFileSync(pageCache, PAGE_CACHE);
  writeFileSync(
    path.join(root, "wp-load.php"),
    `<?php require ${JSON.stringify(pageCache)}; echo $GLOBALS['bootOutput'] ?? ''; require ${JSON.stringify(loader)};`,
  );
  // The content model's own digest is over the generated PHP, and the kernel checks
  // it, so this writes the real one rather than a placeholder.
  const php = contentModelPhp(revision, format);
  writeFileSync(path.join(dir, "content-model.php"), php);
  writeFileSync(
    path.join(dir, "content-model.sha256"),
    `sha256:${new Bun.CryptoHasher("sha256").update(php).digest("hex")}`,
  );
  return { storage, revision, releaseDir: dir };
}

/**
 * The provider's page cache, as a wp.cloud box runs it: Batcache, whose
 * `x-nananana: Batcache-Hit` a stale document carried live. Upstream
 * Automattic/batcache's contract, reduced to what a document render meets: it
 * runs inside core's boot, so a stored copy is answered there, before any
 * plugin or engine lane runs; and whatever the request prints is stored unless
 * batcache_cancel() ran. Upstream admits a URL on its second request within two
 * minutes. This one admits on the first, which only makes a stale copy easier
 * to catch. Every render in a scenario is the same URL, so there is one copy.
 */
const PAGE_CACHE = String.raw`<?php
global $batcache;
$batcache = (object) ['cancel' => false];
function batcache_cancel(): void
{
    global $batcache;
    $batcache->cancel = true;
}
$batcacheCopy = __DIR__ . '/batcache-copy.html';
if (is_file($batcacheCopy)) {
    die(file_get_contents($batcacheCopy));
}
ob_start(static function (string $output) use ($batcacheCopy): string {
    global $batcache;
    if ($batcache->cancel === false && trim($output) !== '') {
        file_put_contents($batcacheCopy, $output);
    }
    return $output;
});
`;

/** One built-in resource, in the release's own PHP spelling. */
function resource(id: string, postType: string) {
  return `['id' => '${id}', 'label' => '${id}', 'kind' => 'builtin', 'postType' => '${postType}', 'publicRead' => true, 'fields' => []]`;
}

function contentModelPhp(revision: string, format: SyncFormat) {
  // PHP array literal, written directly: the compiler's exporter is a different
  // lane's unit, and this test only needs one valid release on disk.
  const binding = [
    `'id' => '${BINDING}'`,
    `'resourceId' => 'projects'`,
    `'fieldId' => 'project-body'`,
    `'source' => '${SOURCE[format]}'`,
    `'format' => '${format}'`,
    `'slug' => 'launch'`,
    `'postType' => 'post'`,
    `'fieldStorage' => 'post_content'`,
  ].join(", ");
  const tsxBinding = [
    `'id' => '${TSX_BINDING}'`,
    `'resourceId' => 'pages'`,
    `'fieldId' => 'page-body'`,
    `'source' => '${TSX_SOURCE}'`,
    `'publicPath' => '/docs/about'`,
    `'format' => 'tsx'`,
    `'slug' => 'page.${TSX_BINDING.slice(11)}'`,
    `'postType' => 'page'`,
    `'fieldStorage' => 'post_content'`,
  ].join(", ");
  // Task 1's release field, resolved to its post type and storage exactly as a
  // binding is: where a document WordPress created and no file backs yet goes.
  const materialization = [
    `'resourceId' => 'posts'`,
    `'fieldId' => 'post-body'`,
    `'directory' => '${MATERIALIZE_DIRECTORY}'`,
    `'suffix' => '.md'`,
    `'format' => 'md'`,
    `'postType' => 'post'`,
    `'fieldStorage' => 'post_content'`,
  ].join(", ");
  return [
    "<?php",
    "declare(strict_types=1);",
    "",
    "return [",
    "    'format' => 'spacefast.wordpress-content-model.php',",
    "    'version' => 1,",
    `    'revision' => '${revision}',`,
    `    'postTypes' => [${resource("posts", "post")}, ${resource("pages", "page")}],`,
    "    'scfFieldGroups' => [], 'tables' => [],",
    "    'pages' => [], 'abilities' => [], 'hooks' => [],",
    `    'syncBindings' => [[${binding}], [${tsxBinding}]],`,
    `    'materializations' => [[${materialization}], ['resourceId' => 'pages', 'fieldId' => 'page-body', 'directory' => 'pages', 'suffix' => '.md', 'format' => 'md', 'postType' => 'page', 'fieldStorage' => 'post_content']],`,
    "];",
    "",
  ].join("\n");
}

/**
 * WordPress stubs for exactly the surface the sync kernel touches. Serialization
 * is deliberately absent: the PHAR defines the real parse_blocks() and
 * WP_HTML_Tag_Processor this kernel reads blocks through, and the blocks-engine
 * plugin defines the real HTML transformer.
 */
const WP_STUBS = String.raw`
$posts = [];
$meta = [];
$nextId = 100;
$wpdb = new class {
  public string $prefix = 'wp_';
  private array $snapshot = [];
  public function prepare(string $query, mixed ...$values): string { return $query; }
  public function get_var(string $query): mixed { return null; }
  public function query(string $query): int|false {
    if ($query === 'COMMIT' && !empty($GLOBALS['failNextCommit'])) {
      $GLOBALS['failNextCommit'] = false;
      return false;
    }
    if ($query === 'START TRANSACTION') $this->snapshot = [$GLOBALS['posts'], $GLOBALS['meta']];
    if ($query === 'ROLLBACK' && $this->snapshot !== []) [$GLOBALS['posts'], $GLOBALS['meta']] = $this->snapshot;
    return 1;
  }
};

// The kernel registers its WordPress hooks at require time. The PHAR's compat
// layer already defines some of them, so each is only filled in when missing.
foreach (['add_action', 'add_filter', 'remove_action', 'remove_filter'] as $hook) {
  if (!function_exists($hook)) {
    eval("function {$hook}() {}");
  }
}
foreach (['__return_false', '__return_true', '__return_zero', '__return_empty_string'] as $fn) {
  if (!function_exists($fn)) {
    eval("function {$fn}() { return null; }");
  }
}

function wp_insert_post(array $post, bool $returnError = false): int {
  global $posts, $nextId;
  $id = (int) ($post['ID'] ?? 0);
  if ($id === 0) { $id = $nextId++; }
  $existing = $posts[$id] ?? [];
  $posts[$id] = array_merge($existing, $post, ['ID' => $id]);
  return $id;
}
function get_post(int $id): ?object {
  global $posts;
  return isset($posts[$id]) ? (object) $posts[$id] : null;
}
function get_posts(array $args): array {
  global $posts, $meta;
  $out = [];
  foreach ($posts as $id => $post) {
    $ok = true;
    foreach (($args['meta_query'] ?? []) as $key => $clause) {
      if ($key === 'relation' || !is_array($clause)) continue;
      if (($meta[$id][$clause['key']] ?? null) !== $clause['value']) { $ok = false; }
    }
    $status = $args['post_status'] ?? 'publish';
    if (is_array($status) && !in_array($post['post_status'] ?? '', $status, true)) $ok = false;
    if ($status === 'any' && in_array($post['post_status'] ?? '', ['trash', 'auto-draft', 'inherit'], true)) $ok = false;
    if (is_string($status) && $status !== 'any' && ($post['post_status'] ?? '') !== $status) $ok = false;
    if (isset($args['name']) && ($post['post_name'] ?? null) !== $args['name']) $ok = false;
    if (isset($args['post_name__in']) && !in_array($post['post_name'] ?? '', $args['post_name__in'], true)) $ok = false;
    if (isset($args['post_type']) && $args['post_type'] !== 'any'
        && ($post['post_type'] ?? null) !== $args['post_type']) $ok = false;
    if ($ok) $out[] = (object) $post;
  }
  return $out;
}
function update_post_meta(int $id, string $key, mixed $value): void {
  global $meta; $meta[$id][$key] = $value;
}
function wp_update_post(array $post, bool $error = false): int { return wp_insert_post($post, $error); }
function wp_untrash_post(int $id): object|false {
  global $posts;
  if (!isset($posts[$id])) return false;
  $posts[$id]['post_status'] = 'draft';
  return get_post($id);
}
function wp_trash_post(int $id): object|false {
  $post = get_post($id);
  if (!$post) return false;
  update_post_meta($id, '_wp_trash_meta_status', $post->post_status);
  wp_insert_post(['ID' => $id, 'post_status' => 'trash']);
  return get_post($id);
}
function delete_post_meta(int $id, string $key): bool {
  global $meta; unset($meta[$id][$key]); return true;
}
function get_post_meta(int $id, string $key, bool $single = false): mixed {
  global $meta; return $meta[$id][$key] ?? '';
}
function is_wp_error(mixed $value): bool { return false; }
function home_url(string $path): string { return "https://space.test" . $path; }
function get_permalink(object|int $post): string {
  $post = is_object($post) ? $post : get_post($post);
  return spacefast_content_model_page_link(home_url('/' . ($post->post_name ?? '')), (int) ($post->ID ?? 0));
}
function get_date_from_gmt(string $value): string { return $value; }
function sanitize_title(string $value): string { return strtolower($value); }
function wp_save_post_revision(int $id): int { return $id + 1000; }
function wp_get_post_revisions(int $id, array $args = []): array {
  return [(object) ['ID' => $id + 1000]];
}
`;

export type Step =
  | {
      op: "activatePage";
      text: string;
      format: SyncFormat | "tsx";
      release?: string;
      invalidDigest?: boolean;
      fieldStorage?: "post_content" | "_zero_posts_body";
    }
  | { op: "inspectPage" }
  | { op: "forgetLedgerStorage" }
  | { op: "inspectReceipts" }
  | { op: "removePage"; prepareOnly?: boolean }
  | { op: "commitPage"; stale?: boolean }
  | {
      op: "renderPage";
      snapshot?: { text: string; format: SyncFormat | "tsx" };
      clearActiveRelease?: boolean;
      assets?: string[];
      islandsBootUrl?: string;
      /**
       * Serve it through WordPress's own front controller: the auto_prepend
       * pass hands the request on, core boots with the page cache's buffer
       * around everything printed after it, and the content loader resumes the
       * lane at wp_loaded. Without it the lane boots core itself inside a buffer
       * of its own, which it discards along with the page cache's.
       */
      wordpressFrontController?: boolean;
      /** What core prints while it boots, such as a PHP notice. */
      bootOutput?: string;
    }
  | { op: "reconcile"; state: "initial" | "bound"; text: string; baseRevision?: string }
  | { op: "inspectSource" }
  | { op: "resolveSource"; text: string }
  | { op: "prepareEditorSave"; blocks: string; autosave?: boolean }
  | {
      op: "editInWordPress";
      blocks?: string;
      fieldStorage?: "post_content" | "_zero_posts_body";
      title?: string;
      slug?: string;
      status?: string;
      dateGmt?: string;
    }
  | { op: "legacyMediaLedger" }
  // `ackOp` closes an operation other than the most recent one, which is how a
  // test reaches back to a receipt the store may since have evicted.
  | { op: "acknowledge"; baseRevision: string; ackOp?: number }
  // A document WordPress owns: created in the editor, carrying the Space meta
  // every other path stamps and no sync external id, because no file backs it.
  | {
      op: "createInWordPress";
      slug: string;
      blocks: string;
      postType?: "post" | "page";
      bound?: boolean;
      spaceId?: string;
      source?: string;
    }
  | { op: "lookupPage"; adopt?: boolean }
  // `post` materializes the editor-created document; `binding` is the
  // compile-class takeover, which names the binding instead.
  | { op: "materialize"; target: "post" | "binding"; failCommit?: boolean };

export type SyncLedger = {
  version: 1;
  bindingId: string;
  source: string;
  format: SyncFormat;
  fieldStorage: string;
  baseText: string;
  textDigest: string;
  blocksDigest: string;
  metadataDigest?: string;
  wordpressRevisionId: number;
  serializerVersion: 1;
  revision: string;
  lastDirection: "push" | "pull";
};

type PreparedSourceWrite = {
  state: string;
  source: string;
  text: string;
  expectedSourceRevision: string;
  textDigest: string;
};

export type SyncReceipt = {
  // A reconciliation and the acknowledgement that closes it are both spellings
  // of the same ledger-carrying receipt.
  format: "spacefast.content-sync" | "spacefast.content-sync-ack-receipt";
  status: string;
  ledger: SyncLedger;
  sourceWrite?: PreparedSourceWrite;
};

/** The receipt a materialization answers with, pinned by Task 6's contract. */
export type MaterializeReceipt = {
  format: "spacefast.content-materialize";
  version: 1;
  status: string;
  operationId: string;
  sourceWrite: PreparedSourceWrite;
};

/** The scenario driver's own marker for a step that is not a kernel call. */
type DriverReceipt = {
  format: "test.driver";
  status: string;
  postId?: number | null;
  postSlug?: string;
  postStatus?: string;
  postTitle?: string;
  retired?: boolean;
  postDateGmt?: string;
  permalink?: string;
  blocks?: string;
  externalId?: string;
  spaceId?: string;
  ledger?: SyncLedger;
  activeRevision?: string;
  html?: string;
  receiptCount?: number;
  receiptBytes?: number;
};

type SyncRepresentation = { text: string; digest: string; revision: string };

export type SyncProblem = {
  code: string;
  message?: string;
  details?: { base: SyncRepresentation; source: SyncRepresentation; wordpress: SyncRepresentation };
};

export type StepResult =
  | { ok: true; receipt: SyncReceipt | MaterializeReceipt | DriverReceipt }
  | { ok: false; error: SyncProblem };

export async function runScenario(format: SyncFormat, steps: Step[]): Promise<StepResult[]> {
  const { storage, revision, releaseDir } = releaseRoot(format);
  const script = `<?php
declare(strict_types=1);
${WP_STUBS}
require_once 'phar://' . ${JSON.stringify(toolkitPhar)} . '/vendor/autoload.php';
$GLOBALS['SPACEFAST_CONTENT_SPACE_ID'] = ${JSON.stringify(SPACE_ID)};
$GLOBALS['SPACEFAST_CONTENT_BLOCKS_ENGINE_PLUGIN'] = ${JSON.stringify(blocksEnginePlugin)};
$GLOBALS['SPACEFAST_CONTENT_PRIVATE_ROOT'] = ${JSON.stringify(storage)};
$GLOBALS['SPACEFAST_CONTENT_MODEL_RELEASE_ROOT'] = ${JSON.stringify(releaseDir)};
$GLOBALS['SPACEFAST_CONTENT_MODEL_REVISION'] = ${JSON.stringify(revision)};
require_once ${JSON.stringify(kernel)};
function select_and_commit_test_model(string $revision, bool $stale = false): array {
  require_once ${JSON.stringify(path.join(repoRoot, "runtime/engine/shared/storage.php"))};
  $storage = ${JSON.stringify(storage)};
  $space = ${JSON.stringify(SPACE_ID)};
  $version = 'ver_' . substr(hash('sha256', $revision), 0, 32);
  $reference = json_encode(['revision' => $revision]);
  $sha = hash('sha256', $reference);
  $blob = _stattic_runtime_blob_path($storage, $space, $sha);
  if (!is_dir(dirname($blob))) mkdir(dirname($blob), 0775, true);
  file_put_contents($blob, $reference);
  _stattic_runtime_write_json_atomic(_stattic_version_root($storage, $space, $version) . '/metadata.json', [
    'catalog' => ['format' => STATTIC_RUNTIME_VERSION_CATALOG_FORMAT, 'spaceId' => $space, 'versionId' => $version,
      'paths' => ['_spacefast/pages/documents/model.json' => ['source' => ['sha256' => $sha, 'size' => strlen($reference), 'contentType' => 'application/json']]], 'variants' => []],
  ]);
  _stattic_runtime_write_json_atomic(_stattic_route_pointer_path($storage, $space, 'production'), ['version_id' => $version]);
  return spacefast_content_handle_request(['operation' => 'model.commit', 'revision' => $revision, 'versionId' => $stale ? 'ver_wrong' : $version]);
}

$steps = json_decode(${JSON.stringify(JSON.stringify(steps))}, true);
$results = [];
$op = 0;
$lastLedgerRevision = null;
$lastLedgerText = null;
foreach ($steps as $step) {
  // "@previous" chains a step onto the ledger the step before it produced,
  // which is what a real caller does with the revision from its last receipt.
  if (($step['text'] ?? null) === '@previous') {
    $step['text'] = $lastLedgerText ?? '';
  }
  if (($step['baseRevision'] ?? null) === '@previous') {
    $step['baseRevision'] = $lastLedgerRevision ?? 'unset';
  }
  if ($step['op'] === 'prepareEditorSave') {
    $binding = spacefast_content_model_sync_binding(${JSON.stringify(BINDING)});
    $post = spacefast_content_sync_find_post(${JSON.stringify(BINDING)}, $binding, false);
    $prepared = (object) ['ID' => $post->ID, 'post_content' => $step['blocks']];
    if (!empty($step['autosave'])) define('DOING_AUTOSAVE', true);
    $result = spacefast_content_sync_prepare_editor_save($prepared, ['id' => $post->ID]);
    if (!($result instanceof WP_Error) && empty($step['autosave'])) wp_insert_post((array) $result);
    $results[] = $result instanceof WP_Error
      ? ['ok' => false, 'error' => ['code' => $result->code, 'status' => $result->data['status'], 'message' => $result->message]]
      : ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'accepted', 'content' => $result->post_content]];
    continue;
  }
  if ($step['op'] === 'editInWordPress') {
    // Stand in for a human editing in wp-admin: the post content changes
    // underneath the ledger, which is exactly what the pull path reconciles.
    global $posts;
    foreach ($posts as $id => $post) {
      foreach (['blocks' => 'post_content', 'title' => 'post_title', 'slug' => 'post_name', 'status' => 'post_status', 'dateGmt' => 'post_date_gmt'] as $field => $column) {
        if (!array_key_exists($field, $step)) continue;
        if ($field === 'blocks' && ($step['fieldStorage'] ?? 'post_content') !== 'post_content') {
          update_post_meta($id, $step['fieldStorage'], $step[$field]);
        } else {
          $posts[$id][$column] = $step[$field];
        }
      }
    }
    $results[] = ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'edited']];
    continue;
  }
  if ($step['op'] === 'legacyMediaLedger') {
    $binding = spacefast_content_model_sync_binding(${JSON.stringify(BINDING)});
    $post = spacefast_content_sync_find_post(${JSON.stringify(BINDING)}, $binding, false);
    $postId = (int) $post->ID;
    $ledger = get_post_meta($postId, SPACEFAST_CONTENT_SYNC_LEDGER_META, true);
    $spaceHash = substr(hash('sha256', ${JSON.stringify(SPACE_ID)}), 0, 32);
    $relativePrefix = '/__spacefast/content-media/' . $spaceHash;
    $absolutePrefix = 'https://box.test' . $relativePrefix;
    $ledger['baseText'] = str_replace($relativePrefix, $absolutePrefix, $ledger['baseText']);
    $ledger['textDigest'] = spacefast_content_sync_digest_text($ledger['baseText']);
    $posts[$postId]['post_content'] = str_replace($relativePrefix, $absolutePrefix, $posts[$postId]['post_content']);
    $ledger['blocksDigest'] = spacefast_content_sync_digest_text($posts[$postId]['post_content']);
    $ledger['revision'] = spacefast_content_sync_revision($ledger);
    spacefast_content_sync_store_ledger($postId, $ledger);
    $lastLedgerRevision = $ledger['revision'];
    $lastLedgerText = $ledger['baseText'];
    $results[] = ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'legacy-ledger', 'revision' => $ledger['revision']]];
    continue;
  }
  if ($step['op'] === 'forgetLedgerStorage') {
    $binding = spacefast_content_model_sync_binding(${JSON.stringify(TSX_BINDING)});
    $post = spacefast_content_sync_find_post(${JSON.stringify(TSX_BINDING)}, $binding, false);
    $ledger = spacefast_content_sync_ledger((int) $post->ID);
    unset($ledger['fieldStorage']);
    $ledger['revision'] = spacefast_content_sync_revision($ledger);
    spacefast_content_sync_store_ledger((int) $post->ID, $ledger);
    $results[] = ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'legacy-ledger']];
    continue;
  }
  if ($step['op'] === 'createInWordPress') {
    // wp-admin creating a document: the Space meta every write path stamps, and
    // deliberately no sync external id, because no file backs it yet.
    $createdId = wp_insert_post([
      'post_type' => $step['postType'] ?? 'post',
      'post_status' => 'draft',
      'post_name' => $step['slug'],
      'post_title' => $step['slug'],
      'post_content' => $step['blocks'],
    ]);
    update_post_meta($createdId, SPACEFAST_CONTENT_SPACE_META, $step['spaceId'] ?? ${JSON.stringify(SPACE_ID)});
    if (!empty($step['bound'])) update_post_meta($createdId, SPACEFAST_CONTENT_EXTERNAL_ID_META, SPACEFAST_CONTENT_SYNC_EXTERNAL_ID_PREFIX . ${JSON.stringify(TSX_BINDING)});
    if (isset($step['source'])) update_post_meta($createdId, SPACEFAST_CONTENT_SOURCE_MATERIALIZED_META, $step['source']);
    $GLOBALS['createdPostId'] = $createdId;
    $results[] = ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'created', 'postId' => $createdId]];
    continue;
  }
  try {
    if ($step['op'] === 'activatePage') {
      $model = require ${JSON.stringify(path.join(releaseDir, "content-model.php"))};
      $binding = $model['syncBindings'][1];
      $binding['format'] = $step['format'];
      $binding['fieldStorage'] = $step['fieldStorage'] ?? 'post_content';
      $binding['source'] = preg_replace('/\\\\.tsx$/', '.' . $step['format'], $binding['source']);
      $digest = 'sha256:' . hash('sha256', $step['text']);
      $binding['documentSeed'] = ['text' => $step['text'], 'sha256' => !empty($step['invalidDigest']) ? 'sha256:' . str_repeat('0', 64) : $digest];
      if ($step['format'] === 'tsx') $binding['compiled'] = ['sha256' => $digest];
      $model['syncBindings'] = [$binding];
      $model['revision'] = 'sha256:' . hash('sha256', json_encode($step));
      $php = '<?php return ' . var_export($model, true) . ';';
      spacefast_content_model_stage_release($model['revision'], $php, 'sha256:' . hash('sha256', $php));
      spacefast_content_handle_request(['operation' => 'model.activate', 'revision' => $model['revision']]);
      select_and_commit_test_model($model['revision']);
      $GLOBALS['firstPublishedRevision'] ??= $model['revision'];
      $GLOBALS['publishedPageSnapshot'] = [...$binding['documentSeed'], 'bindingId' => $binding['id'], 'format' => $binding['format'], 'modelRevision' => $model['revision']];
      $results[] = ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'activated']];
      continue;
    }
    if ($step['op'] === 'removePage') {
      $model = spacefast_content_model_active_release();
      $model['syncBindings'] = [];
      $model['revision'] = 'sha256:' . hash('sha256', json_encode($model));
      $php = '<?php return ' . var_export($model, true) . ';';
      spacefast_content_model_stage_release($model['revision'], $php, 'sha256:' . hash('sha256', $php));
      spacefast_content_handle_request(['operation' => 'model.activate', 'revision' => $model['revision']]);
      $GLOBALS['preparedRemovalRevision'] = $model['revision'];
      if (empty($step['prepareOnly'])) select_and_commit_test_model($model['revision']);
      $results[] = ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'removed']];
      continue;
    }
    if ($step['op'] === 'commitPage') {
      select_and_commit_test_model($GLOBALS['preparedRemovalRevision'], $step['stale'] ?? false);
      $results[] = ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'committed']];
      continue;
    }
    if ($step['op'] === 'inspectReceipts') {
      $binding = spacefast_content_model_sync_binding(${JSON.stringify(BINDING)});
      $post = spacefast_content_sync_find_post(${JSON.stringify(BINDING)}, $binding, false);
      $book = get_post_meta((int) $post->ID, SPACEFAST_CONTENT_SYNC_RECEIPT_META, true);
      $results[] = ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'inspected',
        'receiptCount' => count($book), 'receiptBytes' => strlen(serialize($book)),
      ]];
      continue;
    }
    if ($step['op'] === 'inspectSource') {
      $results[] = ['ok' => true, 'receipt' => spacefast_content_handle_request([
        'operation' => 'source.inspect', 'bindingId' => ${JSON.stringify(BINDING)},
      ])];
      continue;
    }
    if ($step['op'] === 'inspectPage') {
      $originalModel = require ${JSON.stringify(path.join(releaseDir, "content-model.php"))};
      $binding = spacefast_content_model_sync_binding(${JSON.stringify(TSX_BINDING)}) ?? $originalModel['syncBindings'][1];
      $found = spacefast_content_sync_find_post(${JSON.stringify(TSX_BINDING)}, $binding, false);
      $id = is_object($found) ? (int) $found->ID : 0;
      $results[] = ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'inspected',
        'retired' => spacefast_content_source_is_retired($id), 'postDateGmt' => $found->post_date_gmt ?? null,
        'postTitle' => $found->post_title ?? null, 'postId' => $id, 'postSlug' => $found->post_name ?? null, 'postStatus' => $found->post_status ?? null, 'blocks' => $found->post_content ?? null,
        'externalId' => get_post_meta($id, SPACEFAST_CONTENT_EXTERNAL_ID_META, true),
        'spaceId' => get_post_meta($id, SPACEFAST_CONTENT_SPACE_META, true),
        'permalink' => spacefast_content_model_page_link('https://space.test/' . ($found->post_name ?? ''), $id),
        'ledger' => spacefast_content_sync_ledger($id),
        'activeRevision' => _stattic_private_tree_read_pointer(${JSON.stringify(storage + "/spaces/" + SPACE_ID + "/content-model/active-release")}, 128),
      ]];
      continue;
    }
    if ($step['op'] === 'renderPage') {
      $route = ['id' => 'page.' . substr(${JSON.stringify(TSX_BINDING)}, 11), 'path' => '/docs/about', 'render' => 'document', 'bindingId' => ${JSON.stringify(TSX_BINDING)}, 'params' => []];
      $snapshot = isset($step['snapshot']) ? [...$step['snapshot'], 'bindingId' => $route['bindingId'], 'modelRevision' => $GLOBALS['firstPublishedRevision'], 'sha256' => 'sha256:' . hash('sha256', $step['snapshot']['text'])] : $GLOBALS['publishedPageSnapshot'];
      if (isset($step['islandsBootUrl'])) $snapshot['islandsBootUrl'] = $step['islandsBootUrl'];
      if (!empty($step['clearActiveRelease'])) { unset($GLOBALS['SPACEFAST_CONTENT_MODEL_RELEASE_ROOT'], $GLOBALS['SPACEFAST_CONTENT_MODEL_REVISION']); }
      $context = ['space_id' => ${JSON.stringify(SPACE_ID)}, 'private_root' => ${JSON.stringify(storage)}, 'serving' => ['immutable' => isset($step['snapshot'])], 'version_id' => 'ver_' . substr(hash('sha256', json_encode($snapshot)), 0, 32), 'version_dir' => '/sealed', 'root' => []];
      $renderScript = '<?php ' . base64_decode('${Buffer.from(WP_STUBS).toString("base64")}');
      foreach (['SPACEFAST_CONTENT_SPACE_ID', 'SPACEFAST_CONTENT_PRIVATE_ROOT', 'SPACEFAST_CONTENT_BLOCKS_ENGINE_PLUGIN'] as $key) {
        $renderScript .= '$GLOBALS[' . var_export($key, true) . '] = ' . var_export($GLOBALS[$key], true) . ';';
      }
      $renderScript .= '$posts = ' . var_export($posts, true) . '; $meta = ' . var_export($meta, true) . ';';
      $renderScript .= 'require_once ' . var_export('phar://' . ${JSON.stringify(toolkitPhar)} . '/vendor/autoload.php', true) . ';';
      $renderScript .= 'require_once ' . var_export(${JSON.stringify(path.join(repoRoot, "runtime/engine/deprecated/content/content-page.php"))}, true) . ';';
      $renderScript .= 'define("STATTIC_RUNTIME_THEME_STYLESHEET_URL", "/theme.css"); define("STATTIC_RUNTIME_RESPONSE_ENTRY_BLOB", "b"); define("STATTIC_RUNTIME_RESPONSE_ENTRY_LENGTH", "l");';
      $renderScript .= '$snapshotBytes = ' . var_export(json_encode($snapshot), true) . ';';
      $renderScript .= 'require_once ' . var_export(${JSON.stringify(path.join(repoRoot, "runtime/engine/shared/storage.php"))}, true) . ';';
      $renderScript .= '$context = ' . var_export($context, true) . '; $route = ' . var_export($route, true) . ';';
      $renderScript .= '$versionRoot = _stattic_version_root($context["private_root"], $context["space_id"], $context["version_id"]); if (!is_dir($versionRoot)) mkdir($versionRoot, 0775, true);';
      $renderScript .= 'file_put_contents($versionRoot . "/metadata.json", json_encode(["catalog" => ["format" => STATTIC_RUNTIME_VERSION_CATALOG_FORMAT, "spaceId" => $context["space_id"], "versionId" => $context["version_id"], "paths" => ["_spacefast/pages/documents/" . $route["id"] . ".json" => ["source" => ["sha256" => hash("sha256", $snapshotBytes), "size" => strlen($snapshotBytes), "contentType" => "application/json"]]], "variants" => []]]));';
      $renderScript .= '$assets = ' . var_export($step['assets'] ?? [], true) . ';';
      $renderScript .= '$bootOutput = ' . var_export($step['bootOutput'] ?? '', true) . ';';
      $renderScript .= 'function _stattic_v4_entry($dir, $root, $key) { return in_array($key, $GLOBALS["assets"], true) ? [] : null; }';
      $renderScript .= 'function _stattic_v4_blob_contents($context, $sha) { return $GLOBALS["snapshotBytes"]; }';
      $serve = '_stattic_wordpress_page_try_serve(' . var_export($context, true) . ', "/docs/about", "GET", ' . var_export($route, true) . ')';
      if (!empty($step['wordpressFrontController'])) {
        $renderScript .= '$GLOBALS["SPACEFAST_RUNTIME_DOCUMENT_ROOT_REENTRY"] = true;';
        $renderScript .= 'if (!' . $serve . ') exit("The lane did not hand the request on.");';
        $renderScript .= 'require_once ' . var_export(dirname(${JSON.stringify(storage)}, 2) . '/wp-load.php', true) . ';';
        $renderScript .= '$GLOBALS["SPACEFAST_RUNTIME_DOCUMENT_ROOT_REENTRY"] = false;';
      }
      $renderScript .= $serve . ';';
      $renderPath = tempnam(sys_get_temp_dir(), 'sf-page-render-');
      file_put_contents($renderPath, $renderScript);
      $html = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($renderPath));
      unlink($renderPath);
      $results[] = ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'rendered', 'html' => $html]];
      continue;
    }
    if ($step['op'] === 'lookupPage') {
      $found = spacefast_content_sync_find_post(${JSON.stringify(TSX_BINDING)}, spacefast_content_model_sync_binding(${JSON.stringify(TSX_BINDING)}), $step['adopt'] ?? false);
      $results[] = ['ok' => true, 'receipt' => ['format' => 'test.driver', 'status' => 'lookup', 'postId' => $found->ID ?? null]];
      continue;
    }
    if ($step['op'] === 'materialize') {
      $GLOBALS['failNextCommit'] = $step['failCommit'] ?? false;
      $op++;
      // Verbatim the body \`materializeRuntimeContentSource\` sends: the
      // operation, the post, the operation id, and \`bindingId\` only on the
      // takeover. The control plane names the post on both calls, so the
      // takeover arm has to keep resolving through the binding with a
      // \`postId\` sitting right beside it.
      $request = [
        'operation' => 'source.materialize',
        'postId' => $GLOBALS['createdPostId'] ?? 0,
        'operationId' => 'op_' . str_pad((string) $op, 6, '0', STR_PAD_LEFT),
      ];
      if ($step['target'] === 'binding') {
        $request['bindingId'] = ${JSON.stringify(TSX_BINDING)};
      }
      $results[] = [
        'ok' => true,
        'receipt' => spacefast_content_handle_request($request),
      ];
      continue;
    }
    if ($step['op'] === 'acknowledge') {
      // An acknowledgement closes the operation that prepared the write, so it
      // carries that operation's id rather than starting a new one.
      $request = [
        'operation' => 'source.acknowledge',
        'format' => 'spacefast.content-sync-ack',
        'version' => 1,
        'bindingId' => ${JSON.stringify(BINDING)},
        'operationId' => 'op_' . str_pad((string) ($step['ackOp'] ?? $op), 6, '0', STR_PAD_LEFT),
        'baseRevision' => $step['baseRevision'],
      ];
    } elseif ($step['op'] === 'resolveSource') {
      $op++;
      $observed = spacefast_content_inspect_source(['bindingId' => ${JSON.stringify(BINDING)}]);
      $request = [
        'operation' => 'source.resolve',
        'bindingId' => ${JSON.stringify(BINDING)},
        'source' => ${JSON.stringify(SOURCE[format])},
        'text' => $step['text'],
        'observedSourceRevision' => 'git-1',
        'expectedBaseRevision' => $lastLedgerRevision,
        'expectedWordpressDigest' => $observed['wordpressDigest'],
        'operationId' => 'op_' . str_pad((string) $op, 6, '0', STR_PAD_LEFT),
      ];
    } else {
      $op++;
      $request = [
        'operation' => 'source.reconcile',
        'state' => $step['state'],
        'bindingId' => ${JSON.stringify(BINDING)},
        'source' => ${JSON.stringify(SOURCE[format])},
        'text' => $step['text'],
        'observedSourceRevision' => 'git-' . $op,
        'operationId' => 'op_' . str_pad((string) $op, 6, '0', STR_PAD_LEFT),
      ];
      if (isset($step['baseRevision'])) { $request['baseRevision'] = $step['baseRevision']; }
    }
    $receipt = spacefast_content_handle_request($request);
    if (isset($receipt['ledger']['revision'])) {
      $lastLedgerRevision = $receipt['ledger']['revision'];
      $lastLedgerText = $receipt['ledger']['baseText'];
    }
    $results[] = ['ok' => true, 'receipt' => $receipt];
  } catch (Spacefast_Content_Conflict $conflict) {
    $results[] = ['ok' => false, 'error' => ['code' => $conflict->codeName, 'details' => $conflict->details()]];
  } catch (Spacefast_Content_Error $error) {
    $results[] = ['ok' => false, 'error' => ['code' => $error->codeName, 'message' => $error->getMessage()]];
  }
}
echo json_encode($results, JSON_UNESCAPED_SLASHES);
`;
  const scriptPath = path.join(
    mkdtempSync(path.join(os.tmpdir(), "spacefast-sync-script-")),
    "s.php",
  );
  writeFileSync(scriptPath, script);
  const run = Bun.spawnSync([process.env.PHP_BINARY ?? "php", scriptPath]);
  const stdout = run.stdout.toString();
  if (!run.success || stdout.trim() === "") {
    throw new Error(`sync kernel failed: ${run.stderr.toString()}\n${stdout}`);
  }
  // SAFETY: the scenario script emits exactly this shape, one entry per step,
  // and every field the assertions read is checked below before it is used.
  return JSON.parse(stdout) as StepResult[];
}

export function receipt(result: StepResult): SyncReceipt {
  if (!result.ok) throw new Error(`expected a receipt, got ${JSON.stringify(result.error)}`);
  if (
    result.receipt.format === "spacefast.content-materialize" ||
    result.receipt.format === "test.driver"
  ) {
    throw new Error(`expected a sync receipt, got ${JSON.stringify(result.receipt)}`);
  }
  return result.receipt;
}

export function materialized(result: StepResult): MaterializeReceipt {
  if (!result.ok) throw new Error(`expected a receipt, got ${JSON.stringify(result.error)}`);
  if (result.receipt.format !== "spacefast.content-materialize") {
    throw new Error(`expected a materialize receipt, got ${JSON.stringify(result.receipt)}`);
  }
  return result.receipt;
}

export function problem(result: StepResult) {
  if (result.ok) throw new Error(`expected a failure, got ${JSON.stringify(result.receipt)}`);
  return result.error;
}
