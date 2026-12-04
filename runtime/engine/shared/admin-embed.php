<?php
declare(strict_types=1);

// SpacePress Admin inside the dashboard's own frame (`?embed=1`).
//
// The dashboard opens the signed editor launch (content-admin.php) in a
// cross-origin <iframe>. A third-party frame keeps only a partitioned,
// `SameSite=None` cookie, and carries no Space session: the editor session the
// launch minted is all it has. So on a SpacePress version, a request for
// SpacePress Admin (`/wp-admin/new*`) or its browser files
// from the compiled runtime admin plugin that presents a valid embedded editor
// session for this Space on this host runs as that session, the way the
// WordPress REST lane (loader/request.php) already runs it. Anything else
// keeps the visitor lane's enforcement unchanged.
//
// A session is embedded only when its signed launch landed on SpacePress Admin
// with `embed=1` (_stattic_content_admin_embedded). The control plane signs
// that landing only for the dashboard's own launch, which only a signed-in
// team member with write access to the Space can ask for. A Space bar launch
// or a WordPress sign-in never carries it, so neither an outside editor nor an
// app user can reach this lane.
//
// An embedded page is framed only by the dashboard origin the launch carried
// (and by SpacePress Admin's own pages on this host),
// renders without WordPress's or Spacefast's chrome, and reports its route,
// title and unsaved state to that one origin.

require_once __DIR__ . '/content-admin.php';

/** The body class an embedded document carries. */
const SPACEFAST_ADMIN_EMBED_BODY_CLASS = 'spacefast-admin-embed';
/** The message type the embedded document posts to the dashboard. */
const SPACEFAST_ADMIN_EMBED_MESSAGE = 'spacefast:admin';

/**
 * Whether this request may run as an editor session instead of a Space
 * visitor: SpacePress Admin at any method, or one of its browser files on a
 * read. `$rawPath` is the request's path as sent: an encoded separator or dot,
 * a backslash, or a doubled slash never qualifies, so a spelling that would
 * resolve elsewhere can't borrow this lane.
 */
function _stattic_admin_embed_request_eligible(string $rawPath, string $path, string $method): bool
{
    if (
        $rawPath !== $path
        || str_contains($rawPath, '%')
        || str_contains($rawPath, '\\')
        || str_contains($rawPath, '//')
        || preg_match('#(?:^|/)\.\.?(?:/|$)#', $rawPath) === 1
    ) {
        return false;
    }
    if (_stattic_content_admin_is_spacepress_admin($path)) {
        return true;
    }
    return in_array($method, ['GET', 'HEAD'], true)
        && preg_match('~^/wp-content/(?:spacepress-assets|uploads/a/sp)/runtime/[a-f0-9]{64}/spacepress-admin/(?:routes\.js|classic-screen\.js|build/[A-Za-z0-9_./-]+)$~D', $path) === 1;
}

/**
 * The embedded editor session this request presents for `$spaceId`, verified
 * by the one session verifier (signature, expiry, host, access generation), or
 * null. A session whose launch did not ask for the embedded admin is not one.
 */
function _stattic_admin_embed_session(string $privateRoot, string $spaceId, string $requestHost): ?array
{
    $token = $_COOKIE[_stattic_content_admin_cookie_name()] ?? null;
    if (!is_string($token) || $token === '' || $requestHost === '') {
        return null;
    }
    $session = _stattic_content_admin_verify_session($privateRoot, $token, $requestHost);
    return is_array($session)
        && hash_equals((string) $session['space_id'], $spaceId)
        && _stattic_content_admin_embedded($session['access'])
        ? $session
        : null;
}

/**
 * Enter the editor session for an eligible SpacePress request, from serve.php
 * before visitor enforcement. Returns true when the session verified and the
 * request now runs as it; false leaves the request to the visitor lane exactly
 * as before. Every global set here comes from the verified session.
 */
function _stattic_admin_embed_enter(
    string $privateRoot,
    string $spaceId,
    string $requestHost,
    string $rawPath,
    string $path,
    string $method
): bool {
    if (!_stattic_admin_embed_request_eligible($rawPath, $path, $method)) {
        return false;
    }
    // The partitioned cookie already stays inside the dashboard's frame; an
    // unsafe method also has to come from the admin's own pages.
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        require_once __DIR__ . '/request-origin.php';
        if (!_stattic_access_same_origin_post($requestHost)) {
            return false;
        }
    }
    $session = _stattic_admin_embed_session($privateRoot, $spaceId, $requestHost);
    if ($session === null) {
        return false;
    }
    $GLOBALS['SPACEFAST_CONTENT_ADMIN_USER_ID'] = $session['user_id'];
    $GLOBALS['SPACEFAST_CONTENT_ADMIN_SESSION_EXPIRES_AT'] = $session['expires_at'];
    $GLOBALS['SPACEFAST_CONTENT_PRINCIPAL'] = $session['principal'];
    $GLOBALS['SPACEFAST_CONTENT_WORDPRESS_ROLE'] = $session['wordpress_role'];
    // The editor session names who WordPress runs as; no Space visitor role
    // is lent on top of it.
    $GLOBALS['SPACEFAST_SPACE_ROLE'] = null;
    $GLOBALS['SPACEFAST_ADMIN_EMBED_SESSION'] = true;
    if (function_exists('_stattic_authenticated_response')) {
        _stattic_authenticated_response(true);
    }
    _stattic_access_private_cache_flag(true);
    if (_stattic_content_admin_is_spacepress_admin($path)) {
        _stattic_content_admin_enter_wordpress(
            $privateRoot,
            $session['space_id'],
            $session['frame_origin'],
            $session['access'],
            $session['public_origin']
        );
        _stattic_admin_embed_begin($session['frame_origin']);
    }
    return true;
}

/**
 * Mark this response as the embedded admin: framed only by the dashboard
 * origin, no chrome, and reporting to that origin. `$frameOrigin` is the
 * signed origin the launch carried.
 */
function _stattic_admin_embed_begin(string $frameOrigin): void
{
    $origin = _stattic_content_admin_frame_origin($frameOrigin);
    if ($origin === null) {
        return;
    }
    $GLOBALS['SPACEFAST_ADMIN_EMBED_ORIGIN'] = $origin;
    $GLOBALS['SPACEFAST_ADMIN_EMBED_NATIVE'] = false;
    // The dashboard frames the embedded admin, and SpacePress Admin frames its
    // own pages (a classic wp-admin screen, the site preview) inside it, so
    // every ancestor is the dashboard or this Space's own admin. No one else.
    header("Content-Security-Policy: frame-ancestors 'self' " . $origin, true);
}

/**
 * WordPress hooks for the embedded admin, installed by loader/wordpress.php
 * once WordPress is loading. Idempotent; a request that is not the embedded
 * admin installs none.
 */
function _stattic_admin_embed_install_hooks(): void
{
    static $installed = false;
    if ($installed || !is_string($GLOBALS['SPACEFAST_ADMIN_EMBED_ORIGIN'] ?? null)) {
        return;
    }
    $installed = true;
    add_filter('show_admin_bar', '__return_false', PHP_INT_MAX);
    add_filter('sp_admin_boot_context', '_stattic_admin_embed_boot_context', PHP_INT_MAX);
    add_filter('sp_admin_body_class', '_stattic_admin_embed_body_class', PHP_INT_MAX);
    add_filter('admin_body_class', '_stattic_admin_embed_body_class', PHP_INT_MAX);
    // A SpacePress Admin that sends its own framing policy names the same one origin.
    add_filter('sp_admin_frame_ancestors', '_stattic_admin_embed_frame_ancestors', PHP_INT_MAX);
    // Priority 0 so the capture-phase `spacepress:theme` origin guard registers
    // before any admin boot module or head script can listen for messages.
    add_action('admin_head', '_stattic_admin_embed_print_head', 0);
}

/** Valid `light`/`dark` host theme from the boot context or current request query, or null. */
function _stattic_admin_embed_theme(mixed $candidate = null): ?string
{
    if (is_string($candidate) && in_array($candidate, ['light', 'dark'], true)) {
        return $candidate;
    }
    $raw = $_GET['theme'] ?? null;
    if (!is_string($raw) && is_string($_GET['p'] ?? null)) {
        $query = parse_url($_GET['p'], PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            parse_str($query, $routeQuery);
            $raw = $routeQuery['theme'] ?? null;
        }
    }
    return is_string($raw) && in_array($raw, ['light', 'dark'], true) ? $raw : null;
}

/**
 * Enable SpacePress 1.0's native `spacepress:*` embed protocol (`embed` and
 * `theme` in `sp_admin_boot_context`) when the mounted bundle supports it, and
 * fall back to the origin-bound `spacefast:admin` reporter for older bundles.
 */
function _stattic_admin_embed_boot_context(array $context): array
{
    $native = array_key_exists('embed', $context) && array_key_exists('theme', $context);
    $GLOBALS['SPACEFAST_ADMIN_EMBED_NATIVE'] = $native;
    if ($native) {
        $context['embed'] = true;
        $context['theme'] = _stattic_admin_embed_theme($context['theme'] ?? null);
        $context['return_path'] = null;
        return $context;
    }
    if (array_key_exists('embed', $context)) {
        $context['embed'] = false;
    }
    return $context;
}

/** @return list<string> */
function _stattic_admin_embed_frame_ancestors(): array
{
    $origin = $GLOBALS['SPACEFAST_ADMIN_EMBED_ORIGIN'] ?? null;
    return is_string($origin) ? ["'self'", $origin] : [];
}

function _stattic_admin_embed_body_class(mixed $classes): string
{
    $classes = is_string($classes) ? trim($classes) : '';
    $list = $classes === '' ? [] : preg_split('/\s+/', $classes);
    if (!is_array($list)) {
        $list = [];
    }
    if (($GLOBALS['SPACEFAST_ADMIN_EMBED_NATIVE'] ?? false) === true && !in_array('is-embedded', $list, true)) {
        $list[] = 'is-embedded';
    }
    if (!in_array(SPACEFAST_ADMIN_EMBED_BODY_CLASS, $list, true)) {
        $list[] = SPACEFAST_ADMIN_EMBED_BODY_CLASS;
    }
    return implode(' ', $list);
}

/** `admin_head`: chrome-free style plus either the native origin guard or the legacy fallback reporter. */
function _stattic_admin_embed_print_head(): void
{
    $origin = $GLOBALS['SPACEFAST_ADMIN_EMBED_ORIGIN'] ?? null;
    if (!is_string($origin)) {
        return;
    }
    echo _stattic_admin_embed_head_markup(
        $origin,
        ($GLOBALS['SPACEFAST_ADMIN_EMBED_NATIVE'] ?? false) === true,
        (int) ($GLOBALS['SPACEFAST_CONTENT_ADMIN_SESSION_EXPIRES_AT'] ?? 0)
    );
}

/**
 * Capture-phase parent-origin guard for SpacePress 1.0's native
 * `spacepress:theme` listener. Stops any `spacepress:theme` message that did
 * not come from the framing parent window at the signed dashboard origin before
 * the bundled boot module can observe it.
 */
function _stattic_admin_embed_guard_script(string $origin, int $sessionExpiresAt = 0): string
{
    $encoded = json_encode(
        ['origin' => $origin, 'expiresAt' => $sessionExpiresAt],
        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    return '<script id="spacefast-admin-embed-guard">((cfg)=>{'
        . 'const origin=cfg.origin;'
        . 'const reporterReplaceState=window.history?.replaceState;'
        . 'const adminMount="/wp-admin/new";'
        . 'const usesMount=()=>{const p=window.location?.pathname||"";return p===adminMount||p.startsWith(adminMount+"/");};'
        . 'const usesQuery=()=>window.location?.pathname==="/wp-admin/admin.php"&&new URLSearchParams(window.location.search).get("page")==="spacepress-admin";'
        . 'const canNav=()=>cfg.expiresAt>0&&Date.now()<cfg.expiresAt*1000&&Number.isInteger(window.history?.state?.__TSR_index)&&window.history?.replaceState!==reporterReplaceState&&(usesMount()||usesQuery());'
        . 'const editorDirty=()=>{try{const d=window.wp?.data;return d?.select?.("core/editor")?.isEditedPostDirty?.()===true||(d?.select?.("core")?.__experimentalGetDirtyEntityRecords?.()?.length||0)>0;}catch{return false;}};'
        . 'const listeners=new Set();const captureListeners=new Set();const bootstrapListeners=new Set();'
        . 'const isCapture=(o)=>o===true||o?.capture===true;'
        . 'let announced=false;'
        . 'const announce=()=>{if(announced||window.parent===window||!canNav())return;announced=true;window.parent.postMessage({type:"spacefast:admin:nav",collectionNavigationExpiresAt:cfg.expiresAt},origin);};'
        . 'const finishRouterSetup=()=>{if(bootstrapListeners.size===1&&window.history?.replaceState!==reporterReplaceState){for(const l of bootstrapListeners)captureListeners.delete(l);}bootstrapListeners.clear();announce();};'
        . 'const isDirty=()=>listeners.size>0||captureListeners.size>0||typeof window.onbeforeunload==="function"||editorDirty();'
        . 'const rawAdd=window.addEventListener;const rawRemove=window.removeEventListener;'
        . 'if(typeof rawAdd==="function"){'
        . 'window.addEventListener=function(type,listener,options){'
        . 'if(type==="beforeunload"&&listener){'
        . '(isCapture(options)?captureListeners:listeners).add(listener);'
        . 'if(isCapture(options)&&!announced&&window.history?.replaceState===reporterReplaceState&&Number.isInteger(window.history?.state?.__TSR_index)){'
        . 'if(bootstrapListeners.size===0)queueMicrotask(finishRouterSetup);'
        . 'bootstrapListeners.add(listener);'
        . '}'
        . '}'
        . 'return rawAdd.call(this,type,listener,options);'
        . '};'
        . '}'
        . 'if(typeof rawRemove==="function"){'
        . 'window.removeEventListener=function(type,listener,options){'
        . 'if(type==="beforeunload"&&listener)(isCapture(options)?captureListeners:listeners).delete(listener);'
        . 'return rawRemove.call(this,type,listener,options);'
        . '};'
        . '}'
        . 'rawAdd?.call(window,"message",(event)=>{'
        . 'if(event.data?.type==="spacepress:theme"){'
        . 'if(window.parent===window||event.source!==window.parent||event.origin!==origin){'
        . 'event.stopImmediatePropagation();'
        . '}'
        . 'return;'
        . '}'
        . 'if(event.data?.type!=="spacefast:admin:navigate")return;'
        . 'if(window.parent===window||event.source!==window.parent||event.origin!==origin||!canNav())return;'
        . 'const col=event.data.collection;'
        . 'const isCol=typeof col==="string"&&/^[A-Za-z][A-Za-z0-9_]*$/.test(col);'
        . 'if(!isCol&&col!=="")return;'
        . 'if(isDirty()){'
        . 'window.parent.postMessage({type:"spacefast:admin",route:window.location.pathname+window.location.search+window.location.hash,title:window.document?.title||"",dirty:true,blockedCollection:col,collectionNavigationExpiresAt:cfg.expiresAt},origin);'
        . 'return;'
        . '}'
        . 'const route=isCol?"/collections/"+col:"/";'
        . 'const pretty=usesMount();'
        . 'const target=new URL(pretty?adminMount+(route==="/"?"":route):"/wp-admin/admin.php",window.location.origin);'
        . 'if(!pretty){target.searchParams.set("page","spacepress-admin");target.searchParams.set("p",route);}'
        . 'target.searchParams.set("embed","1");'
        . 'window.history.replaceState(window.history.state,"",target.href);'
        . '},true);'
        . 'if(cfg.expiresAt>0&&window.document){'
        . 'const watch=()=>{const app=window.document.getElementById("spacepress-admin-app");if(!app)return;const mo=new MutationObserver(()=>{if(app.firstElementChild&&canNav()){mo.disconnect();announce();}});mo.observe(app,{childList:true});announce();};'
        . 'if(window.document.readyState==="loading")rawAdd?.call(window,"DOMContentLoaded",watch,{once:true});else watch();'
        . 'rawAdd?.call(window,"load",announce,{once:true});'
        . '}'
        . '})(' . $encoded . ');</script>';
}

/**
 * The style that hides wp-admin's and Spacefast's own chrome, paired with
 * either the capture-phase `spacepress:theme` parent-origin guard (when the
 * mounted SpacePress bundle speaks the native `spacepress:*` protocol) or the
 * origin-bound `spacefast:admin` fallback reporter for older pre-1.0 bundles.
 */
function _stattic_admin_embed_head_markup(string $origin, bool $native = false, int $sessionExpiresAt = 0): string
{
    $class = SPACEFAST_ADMIN_EMBED_BODY_CLASS;
    $style = <<<CSS
.{$class} :is(#wpadminbar, #adminmenumain, #wpfooter, .spacepress-admin-layout__sidebar-region, .spacepress-admin-layout__mobile-sidebar-drawer, spacefast-bar) { display: none !important; }
.{$class} #wpcontent, .{$class}.folded #wpcontent { margin-left: 0 !important; }
html.wp-toolbar:has(body.{$class}) { padding-top: 0 !important; }
CSS;
    $styleTag = '<style id="spacefast-admin-embed-style">' . $style . '</style>';
    if ($native) {
        return $styleTag . _stattic_admin_embed_guard_script($origin, $sessionExpiresAt);
    }
    $config = json_encode(
        ['origin' => $origin, 'type' => SPACEFAST_ADMIN_EMBED_MESSAGE, 'bodyClass' => $class, 'expiresAt' => $sessionExpiresAt],
        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
    $script = <<<JS
(() => {
  const config = {$config};
  if (window.parent === window) return;
  document.documentElement.classList.add("is-embedded");
  let ready = false;
  let dirty = false;
  let last = "";
  const adminMount = "/wp-admin/new";
  const usesMount = () => location.pathname === adminMount || location.pathname.startsWith(adminMount + "/");
  const usesQuery = () => location.pathname === "/wp-admin/admin.php"
    && new URLSearchParams(location.search).get("page") === "spacepress-admin";
  const canNavigateCollections = () => Date.now() < config.expiresAt * 1000
    && Number.isInteger(history.state?.__TSR_index) && history.replaceState !== reporterReplaceState
    && (usesMount() || usesQuery());
  const report = () => {
    if (!ready) return;
    if (document.body) document.body.classList.add(config.bodyClass);
    const message = {
      type: config.type,
      route: location.pathname + location.search + location.hash,
      title: document.title,
      dirty,
      ...(canNavigateCollections() ? { collectionNavigationExpiresAt: config.expiresAt } : {}),
    };
    const key = JSON.stringify(message);
    if (key === last) return;
    last = key;
    window.parent.postMessage(message, config.origin);
  };
  for (const method of ["pushState", "replaceState"]) {
    const original = history[method];
    history[method] = function (...args) {
      const result = original.apply(this, args);
      queueMicrotask(report);
      return result;
    };
  }
  // The admin mounts its browser router after this head script. Its history
  // wrapper observes external replaceState calls and loads the matching route.
  const reporterReplaceState = history.replaceState;
  addEventListener("message", (event) => {
    if (!ready || event.origin !== config.origin || event.source !== window.parent || !canNavigateCollections()) return;
    const data = event.data;
    const isCollection = typeof data?.collection === "string" && /^[A-Za-z][A-Za-z0-9_]*$/.test(data.collection);
    const isHome = data?.collection === "";
    if (data?.type !== "spacefast:admin:navigate" || (!isCollection && !isHome)) return;
    check();
    if (dirty) {
      window.parent.postMessage({
        type: config.type, route: location.pathname + location.search + location.hash,
        title: document.title, dirty, blockedCollection: data.collection,
      }, config.origin);
      return;
    }
    const route = isCollection ? "/collections/" + data.collection : "/";
    const pretty = usesMount();
    const target = new URL(pretty ? adminMount + (route === "/" ? "" : route) : "/wp-admin/admin.php", location.origin);
    if (!pretty) {
      target.searchParams.set("page", "spacepress-admin");
      target.searchParams.set("p", route);
    }
    target.searchParams.set("embed", "1");
    history.replaceState(history.state, "", target.href);
  });
  addEventListener("popstate", report);
  addEventListener("hashchange", report);
  const listeners = new Set();
  const captureListeners = new Set();
  const capture = (options) => options === true || options?.capture === true;
  // TanStack seeds the history entry, installs a permanent capturing
  // beforeunload listener, then wraps replaceState, all in one call. It does
  // this even on clean lists. Keep every other warning, including capturing
  // ones, and keep them all if multiple listeners could be the router's.
  const bootstrapListeners = new Set();
  const finishRouterSetup = () => {
    if (bootstrapListeners.size === 1 && history.replaceState !== reporterReplaceState) {
      for (const listener of bootstrapListeners) captureListeners.delete(listener);
    }
    bootstrapListeners.clear();
    check();
  };
  const add = window.addEventListener;
  const remove = window.removeEventListener;
  window.addEventListener = function (type, listener, options) {
    if (type === "beforeunload" && listener) {
      (capture(options) ? captureListeners : listeners).add(listener);
      if (capture(options) && !ready && history.replaceState === reporterReplaceState && Number.isInteger(history.state?.__TSR_index)) {
        if (bootstrapListeners.size === 0) queueMicrotask(finishRouterSetup);
        bootstrapListeners.add(listener);
      } else {
        queueMicrotask(check);
      }
    }
    return add.call(this, type, listener, options);
  };
  window.removeEventListener = function (type, listener, options) {
    if (type === "beforeunload" && (capture(options) ? captureListeners : listeners).delete(listener)) queueMicrotask(check);
    return remove.call(this, type, listener, options);
  };
  const editorDirty = () => {
    try {
      const editor = window.wp?.data?.select?.("core/editor");
      const dirtyEntities = window.wp?.data?.select?.("core")?.__experimentalGetDirtyEntityRecords?.();
      return editor?.isEditedPostDirty?.() === true || (dirtyEntities?.length ?? 0) > 0;
    } catch {
      return false;
    }
  };
  function check() {
    const next = listeners.size > 0 || captureListeners.size > 0 || typeof window.onbeforeunload === "function" || editorDirty();
    if (next !== dirty) {
      dirty = next;
      report();
    }
  }
  try {
    window.wp?.data?.subscribe?.(check);
  } catch {}
  const watch = () => {
    const title = document.querySelector("title");
    if (title) new MutationObserver(report).observe(title, { childList: true, characterData: true, subtree: true });
    new MutationObserver(report).observe(document.head, { childList: true });
    const app = document.getElementById("spacepress-admin-app");
    if (!app) return;
    const mounted = () => {
      if (!app.firstElementChild) return;
      ready = true;
      observer.disconnect();
      report();
    };
    const observer = new MutationObserver(mounted);
    observer.observe(app, { childList: true });
    mounted();
  };
  if (document.readyState === "loading") addEventListener("DOMContentLoaded", watch, { once: true });
  else watch();
  addEventListener("load", () => {
    try {
      window.wp?.data?.subscribe?.(check);
    } catch {}
    check();
    report();
  }, { once: true });
})();
JS;
    return $styleTag . '<script id="spacefast-admin-embed">' . $script . '</script>';
}
