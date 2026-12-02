<?php
declare(strict_types=1);

// THE platform SDK tag, and the streaming filter that carries the version's
// injections into dynamic HTML (D44–D46, D77, D94, D95).
//
// The SDK is idempotent: its bootstrap latches every side effect on
// `window.Spacefast` (runtime/spacefast-sdk.php), so a page that loads it twice
// runs it once. The engine therefore never looks for an existing tag:
//   * finalize bakes the tag into every static page it can decorate
//     (`SPACEFAST_SDK_INJECT` in apps/control-plane/src/versions/lifecycle.ts),
//     so an engine rollback, which rebuilds no version, never strips it;
//   * the static lane adds the engine's tag only to a page the version's
//     injection record lists as undecorated (no `<body>`), a set lookup with
//     no blob read. A version without the record baked every page itself;
//   * every dynamic lane (the function proxy and `env.ASSETS.fetch`, route
//     proxies, Zero, WordPress pages) always gets the engine's tag. A page
//     that already carries one boots once.
// Exactly one applier, none at the edge (D47).
//
// HTML this filter changes is a different representation from the upstream's,
// so the upstream's validators never describe it: they are dropped, and the
// dynamic lanes withhold a document request's conditionals from the upstream
// (_stattic_html_insert_withholds_validators), or a 304 would reuse markup an
// older version injected.
//
// The rules that make it safe to run on a stream:
//   * Uncompressed text/html with a whole body, whatever its status, never an
//     event stream or a byte range (D46/D77).
//   * The head snippets and the SDK tag go after the first `<head` start tag
//     (or `<html` with no head) inside the first 16 KiB, never one inside
//     `<template>`, `<svg>` or `<math>`, and bytes are held only until that
//     is settled (D94). When the document omits both tags, its leading HTML5
//     doctype can still take the SDK. Fragments pass through unchanged.
//     Bytes are lexed once however the body is chunked.
//   * Past the head, bytes stream through and only a bounded partial token is
//     held for the bodyStart and bodyEnd anchors. A token longer than 64 KiB
//     ends that search: the rest is relayed as it is, and the SDK tag, when it
//     is still to place, is appended at the end.
//   * The upstream Content-Length is removed and the body goes out chunked
//     (D95): the insert changes the length, and with an output handler
//     installed PHP owns the framing.
require_once __DIR__ . '/context.php';
require_once __DIR__ . '/injection-plan.php';

const STATTIC_HTML_INSERT_SCAN_LIMIT_BYTES = 16384;
const STATTIC_HTML_STATIC_HEAD_BYTES = 65536;
// What a stream may hold while one token is still open: an attribute list,
// a comment, or the closing tag of a raw-text element.
const STATTIC_HTML_INSERT_TOKEN_LIMIT_BYTES = 65536;

const STATTIC_HTML_RAW_TEXT_ELEMENTS = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript'];

function _stattic_html_lex_tag_end(string $html, int $length, int $i, ?string &$quote, int &$scanned): ?int
{
    while (true) {
        if ($quote !== null) {
            $close = strpos($html, $quote, $i);
            $scanned += ($close === false ? $length : $close) - $i;
            if ($close === false) {
                return null;
            }
            $i = $close + 1;
            $quote = null;
        }
        $run = strcspn($html, '"\'>', $i);
        $scanned += $run;
        $i += $run;
        if ($i >= $length) {
            return null;
        }
        if ($html[$i] === '>') {
            return $i + 1;
        }
        $quote = $html[$i++];
    }
}

function _stattic_html_lex_context_tag(string $html, int $offset): ?array
{
    static $pattern = '~\G<(/?)(svg|math|foreignobject|desc|mi|mo|mn|ms|mtext|'
        . implode('|', STATTIC_HTML_RAW_TEXT_ELEMENTS) . ')(?=[\s/>])~i';
    return preg_match($pattern, $html, $match, 0, $offset) === 1
        ? [strtolower($match[2]), $match[1] !== '/'] : null;
}

function _stattic_html_lex_update_context(array &$state, ?array $tag, bool $selfClosing): void
{
    if ($tag === null) {
        return;
    }
    [$name, $start] = $tag;
    $contexts = $state['contexts'] ?? [];
    $foreign = in_array(end($contexts), ['svg', 'math'], true);
    if (!$start) {
        if (end($contexts) === $name) {
            array_pop($contexts);
        }
    } elseif ($name === 'svg' || $name === 'math') {
        if (!$selfClosing) {
            $contexts[] = $name;
        }
    } elseif ($foreign) {
        // These elements switch their children back to HTML, including SVG
        // title. The enclosing SVG title itself is never an HTML raw-text tag.
        if (!$selfClosing && in_array($name, ['foreignobject', 'desc', 'title', 'mi', 'mo', 'mn', 'ms', 'mtext'], true)) {
            $contexts[] = $name;
        }
    } elseif (in_array($name, STATTIC_HTML_RAW_TEXT_ELEMENTS, true)) {
        $state['raw'] = $name;
    }
    $state['contexts'] = $contexts;
}

/**
 * Splits HTML into the tokens a browser's tokenizer would, as far as placing
 * an anchor needs: comments, start and end tags with quoted attributes, and
 * the raw text inside script, style and the other raw-text elements, which is
 * never markup. Calls `$visit($kind, $name, $token, $offset)` per tag, where
 * kind is `start` or `end`; returning false stops the walk. The optional
 * comment visitor receives complete marker comments and their offsets.
 * With a null tag visitor, the scanner only needs marker comments up to
 * `$commentLimit` bytes. It releases irrelevant token prefixes while keeping
 * the tokenizer state needed to recognize their end and resume the walk.
 *
 * Resumable over a stream: `$state` carries the raw-text element still open
 * and how far into an unfinished token the walk already looked, and the
 * return value is the offset of the first byte not yet consumed. The caller
 * keeps the bytes from there and calls again with more appended, passing that
 * offset as `$offset` when the bytes before it stay in the buffer. Each call
 * examines only bytes no earlier call did, plus a few at the boundary, so a
 * body trickled a few bytes at a time costs what one write does.
 * `$state['scanned']` adds up how far each search step moved, the bytes the
 * walk actually read. With `$final` the unfinished tail is consumed as text.
 */
function _stattic_html_lex(string $html, array &$state, bool $final, ?callable $visit, int $offset = 0, ?callable $visitComment = null, int $commentLimit = 0): int
{
    $length = strlen($html);
    // How many bytes of the token at `$offset` an earlier call already scanned
    // without finding its end, and the quote it stopped inside, if any.
    $partial = $state['partial'] ?? 0;
    $partialQuote = $state['quote'] ?? null;
    $state['partial'] = 0;
    $state['quote'] = null;
    $resumeAt = $offset;
    $unfinished = static function (int $lt, int $through, ?string $quote = null) use (&$state, $final, $length): int {
        if ($final) {
            return $length;
        }
        $state['partial'] = $through - $lt;
        $state['quote'] = $quote;
        return $lt;
    };
    // Every search below adds the distance it moved (to what it found, or to
    // the end): the bytes the walk actually read.
    $state['scanned'] ??= 0;
    $discard = $state['discard'] ?? null;
    if ($discard !== null) {
        if ($discard === 'tag') {
            $end = _stattic_html_lex_tag_end($html, $length, $offset, $partialQuote, $state['scanned']);
            if ($end === null) {
                $state['quote'] = $partialQuote;
                if ($length > 0) {
                    $state['discardSlash'] = $html[$length - 1] === '/';
                }
                return $length;
            }
            $selfClosing = $end > 1 ? $html[$end - 2] === '/' : $state['discardSlash'];
            _stattic_html_lex_update_context($state, $state['discardTag'], $selfClosing);
        } elseif ($discard === 'comment') {
            $close = preg_match('~--!?>~', $html, $match, PREG_OFFSET_CAPTURE, $offset) === 1 ? $match[0] : null;
            $state['scanned'] += ($close[1] ?? $length) - $offset;
            if ($close === null) {
                return $final ? $length : max($offset, $length - 3);
            }
            $end = $close[1] + strlen($close[0]);
        } else {
            $close = strpos($html, $discard, $offset);
            $state['scanned'] += ($close === false ? $length : $close) - $offset;
            if ($close === false) {
                return $final ? $length : max($offset, $length - strlen($discard) + 1);
            }
            $end = $close + strlen($discard);
        }
        unset($state['discard'], $state['discardTag'], $state['discardSlash']);
        $offset = $end;
    }
    while ($offset < $length) {
        $raw = $state['raw'] ?? null;
        if ($raw !== null) {
            if (preg_match('~</' . $raw . '(?=[\s/>])~i', $html, $match, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                $state['scanned'] += $length - $offset;
                // The raw text continues past this buffer; keep only enough to
                // recognize a closing tag that straddles the boundary.
                return $final ? $length : max($offset, $length - (strlen($raw) + 3));
            }
            $state['scanned'] += $match[0][1] - $offset;
            $offset = $match[0][1];
            $state['raw'] = null;
        }
        $lt = strpos($html, '<', $offset);
        $state['scanned'] += ($lt === false ? $length : $lt) - $offset;
        if ($lt === false) {
            return $length;
        }
        $next = $html[$lt + 1] ?? null;
        if ($next === null) {
            return $final ? $length : $lt;
        }
        if ($next === '!' || $next === '?' || ($next === '/' && !ctype_alpha($html[$lt + 2] ?? ($final ? ' ' : 'a')))) {
            if (!$final && $next === '!' && $length - $lt < 4 && str_starts_with('<!--', substr($html, $lt))) {
                return $lt;
            }
            $from = $lt === $resumeAt ? $lt + $partial : $lt;
            if (substr($html, $lt, 4) === '<!--') {
                // `<!-->` and `<!--->` end a comment at once, as browsers do.
                foreach (['<!-->', '<!--->'] as $abrupt) {
                    if (substr($html, $lt, strlen($abrupt)) === $abrupt) {
                        $offset = $lt + strlen($abrupt);
                        continue 2;
                    }
                }
                $start = max($lt + 4, $from);
                $close = preg_match('~--!?>~', $html, $match, PREG_OFFSET_CAPTURE, $start) === 1 ? $match[0] : null;
                $state['scanned'] += ($close[1] ?? $length) - $start;
                if ($close === null) {
                    // The last three bytes may begin a terminator split across reads.
                    $through = max($lt + 4, $length - 3);
                    if ($visit === null && !$final && $length - $lt > max(5, $commentLimit)) {
                        $state['discard'] = 'comment';
                        return $through;
                    }
                    return $unfinished($lt, $through);
                }
                $offset = $close[1] + strlen($close[0]);
                if ($visitComment !== null && $offset - $lt <= $commentLimit) {
                    if ($visitComment(substr($html, $lt, $offset - $lt), $lt) === false) {
                        return $offset;
                    }
                }
                continue;
            }
            $start = max($lt + 2, $from);
            $close = strpos($html, '>', $start);
            $state['scanned'] += ($close === false ? $length : $close) - $start;
            if ($close === false) {
                if ($visit === null && !$final) {
                    $state['discard'] = '>';
                    return $length;
                }
                return $unfinished($lt, $length);
            }
            $offset = $close + 1;
            continue;
        }
        if (!ctype_alpha($next) && $next !== '/') {
            $offset = $lt + 1;
            continue;
        }
        $resumed = $lt === $resumeAt && $partial > 0;
        $i = $resumed ? $lt + $partial : $lt + 1;
        $quote = $resumed ? $partialQuote : null;
        $end = _stattic_html_lex_tag_end($html, $length, $i, $quote, $state['scanned']);
        if ($end === null) {
            if ($visit === null && !$final && $length - $lt > STATTIC_HTML_INSERT_TOKEN_LIMIT_BYTES) {
                $state['discard'] = 'tag';
                $state['discardTag'] = _stattic_html_lex_context_tag($html, $lt);
                $state['discardSlash'] = $html[$length - 1] === '/';
                $state['quote'] = $quote;
                return $length;
            }
            return $unfinished($lt, $length, $quote);
        }
        if ($visit === null) {
            _stattic_html_lex_update_context($state, _stattic_html_lex_context_tag($html, $lt), $html[$end - 2] === '/');
            $offset = $end;
            continue;
        }
        $token = substr($html, $lt, $end - $lt);
        if (preg_match('~^<(/?)([a-z][^\s/>]*)~i', $token, $parsed) !== 1) {
            $offset = $end;
            continue;
        }
        $name = strtolower($parsed[2]);
        $kind = $parsed[1] === '/' ? 'end' : 'start';
        if ($visit($kind, $name, $token, $lt) === false) {
            return $end;
        }
        if ($kind === 'start' && in_array($name, STATTIC_HTML_RAW_TEXT_ELEMENTS, true)) {
            $state['raw'] = $name;
        }
        $offset = $end;
    }
    return $length;
}

/**
 * Where head markup goes: just past the first `<head` start tag, else the
 * first `<html` one, among tokens starting in the first `$limit` bytes. Null
 * when there is neither; false while the bytes held so far cannot settle it
 * (a `<head` may still arrive inside the window).
 *
 * Neither tag counts inside `<template>`, `<svg>` or `<math>`: a browser
 * never makes one there the document's head, so markup placed after it would
 * never run. The finalizer applies the same rule to the pages it decorates
 * (`head_anchor` in crates/stattic-runtime-core/src/content/mod.rs); the
 * cases both suites read are in runtime/tests/fixtures/html-head-anchor.json.
 *
 * Resumable: `$scan` keeps where the previous call over the same, growing
 * buffer stopped, so a body that arrives in small chunks is lexed once, not
 * once per chunk.
 */
function _stattic_html_head_anchor(string $html, bool $final, int $limit, array &$scan): int|false|null
{
    $scan += ['offset' => 0, 'lex' => [], 'inert' => 0, 'root' => null];
    $head = null;
    $consumed = _stattic_html_lex($html, $scan['lex'], $final, static function (string $kind, string $name, string $token, int $offset) use (&$head, &$scan, $limit): bool {
        if ($offset >= $limit) {
            return false;
        }
        if ($name === 'template' || $name === 'svg' || $name === 'math') {
            if ($kind === 'end') {
                $scan['inert'] = max(0, $scan['inert'] - 1);
            } elseif ($name === 'template' || !str_ends_with($token, '/>')) {
                // `<svg/>` is empty; `<template/>` still opens, as in a browser.
                $scan['inert']++;
            }
            return true;
        }
        if ($kind !== 'start' || $scan['inert'] > 0) {
            return true;
        }
        if ($name === 'head') {
            $head = $offset + strlen($token);
            return false;
        }
        if ($name === 'html') {
            $scan['root'] ??= $offset + strlen($token);
        }
        return true;
    }, $scan['offset']);
    $scan['offset'] = $consumed;
    $settled = $head !== null
        || $final
        || $consumed >= $limit
        || strlen($html) >= $limit + STATTIC_HTML_INSERT_TOKEN_LIMIT_BYTES;
    return $settled ? ($head ?? $scan['root']) : false;
}

// A complete HTML document can omit html, head and body. Put the SDK just
// after its doctype to preserve standards mode.
function _stattic_html_doctype_end(string $html, int $limit): ?int
{
    // Only a BOM, HTML whitespace and comments can precede the doctype.
    $doctype = '~\A (?:\xEF\xBB\xBF)?
        (?: [\t\n\f\r ]++ | <!-- (?> -?> | .*? --!?> ) )*+
        <!doctype [\t\n\f\r ]+ html [\t\n\f\r ]* > ~isx';
    return preg_match($doctype, substr($html, 0, $limit), $match) === 1 ? strlen($match[0]) : null;
}

// The engine's SDK tag, or '' when the plan has `sdk-tag` off for the served
// version. `defer`, not `async`: the loader's placeholder orb reads
// `document.body`, which an async head script can run before. A tag-preview
// request names its draft release on the script URL; a baked tag needs no
// token, since sdk.js reads the draft from the page URL.
function _stattic_spacefast_sdk_tag(array $serving, ?string $previewToken): string
{
    if (!_stattic_injection_on($serving, 'sdk-tag') || !_stattic_spacefast_sdk_needed($serving, $previewToken)) {
        return '';
    }
    $src = STATTIC_SPACEFAST_SDK_PATH . ($previewToken === null ? '' : '?preview=' . rawurlencode($previewToken));
    return '<script defer src="' . $src . '" data-spacefast-sdk="v1"></script>';
}

/**
 * Whether this page has anything for `sdk.js` to do. A public live Space with
 * Comments, the bar, Remix, the referral chip, analytics, tags and Space Users
 * all off gets no tag from the engine at all: 0 bytes of Spacefast JavaScript.
 * Read from the plan and the projection only, never from the page's visitor,
 * so every visitor of a page gets the same bytes. A draft (`?preview=`) always
 * needs it, and so does a page on an immutable version host while visual
 * review is on: the review frame is only known in the browser (its window
 * name), and it only ever opens a version host. A live page stays at 0 bytes.
 */
function _stattic_spacefast_sdk_needed(array $serving, ?string $previewToken): bool
{
    if ($previewToken !== null) {
        return true;
    }
    if (!empty($serving['immutable']) && _stattic_injection_on($serving, 'review')) {
        return true;
    }
    $sdk = is_array($serving['sdk'] ?? null) ? $serving['sdk'] : [];
    $config = is_array($sdk['config'] ?? null) ? $sdk['config'] : [];
    $hasTagBody = is_string($sdk['body'] ?? null) || is_string($sdk['body_sha256'] ?? null);
    $comments = is_array($config['comments'] ?? null) ? $config['comments'] : [];
    $surface = empty($serving['immutable']) ? 'live' : 'preview';
    foreach ([
        'tags-dynamic' => $hasTagBody,
        'remix' => $hasTagBody,
        'referral-chip' => $hasTagBody,
        'space-bar' => is_array($config['bar'] ?? null),
        'tracker' => is_array($config['tracker'] ?? null),
        'comments' => ($comments[$surface] ?? null) === true,
        'users-api' => ($serving['users']['enabled'] ?? null) === true,
        'zero-realtime' => ($serving['zero_generation'] ?? null) === 'v2',
    ] as $item => $present) {
        if ($present && _stattic_injection_on($serving, $item)) {
            return true;
        }
    }
    return false;
}

function _stattic_spacefast_tag_preview_token(string $requestMethod): ?string
{
    if (!in_array($requestMethod, ['GET', 'HEAD'], true)) {
        return null;
    }
    $raw = $_GET[STATTIC_TAG_PREVIEW_QUERY_NAME] ?? null;
    return is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
}

/**
 * The SDK tag a static page served from blob `$blobSha` gets added in its
 * head, or ''. Use the version's injection record to find pages that finalize
 * did not decorate or that rely on serve-time additions. Never reads the blob.
 */
function _stattic_static_page_sdk_tag(array $serving, ?string $previewToken, string $blobSha): string
{
    $inject = $serving['inject'] ?? [];
    $undecorated = $inject['undecorated'] ?? null;
    $runtimeLoader = ($inject['sdk_loader_runtime'] ?? null) === true;
    $bodyEnd = is_array($inject['bodyEnd'] ?? null) ? $inject['bodyEnd'] : [];
    $hasBakedLoader = in_array('<script defer src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>', $bodyEnd, true)
        || in_array('<script async src="/__spacefast/sdk.js" data-spacefast-sdk="v1"></script>', $bodyEnd, true);
    // A page without the baked tag takes the engine's when its version was
    // finalized for serve-time additions, or when its own file opted out and
    // the route's file-Off profile turns the tag back on. Without a route
    // profile a file-opted-out version's `sdk-tag` item is off, so the engine
    // adds nothing and the page is decided as before, by the undecorated
    // record alone.
    $fileOptOut = ($inject['platform'] ?? null) === false;
    return (($runtimeLoader || $fileOptOut) && !$hasBakedLoader)
        || (is_array($undecorated) && in_array($blobSha, $undecorated, true))
        ? _stattic_spacefast_sdk_tag($serving, $previewToken)
        : '';
}

/**
 * Closed-cutover routes use the legacy fallback plan and serve their original
 * static bytes. Open-cutover routes match the full recorded injection group
 * in order, then remove only the affected Tag snippets within it.
 *
 * @return array<string, array{name: string, snippets: list<array{string, bool}>}>
 */
function _stattic_static_tag_filter_groups(array $serving): array
{
    if (!in_array($serving['sdk']['plan']['v'] ?? null, STATTIC_INJECTION_PLAN_VERSIONS, true)) {
        return [];
    }
    $allowed = _stattic_static_tag_allowlist($serving);
    $tagsOn = _stattic_injection_on($serving, 'tags-baked');
    if ($tagsOn && $allowed === null) {
        return [];
    }
    $groups = [];
    foreach (['head' => 'head', 'bodyStart' => 'body-start', 'bodyEnd' => 'body-end', 'noscript' => 'noscript'] as $placement => $name) {
        $snippets = [];
        $hasSuppressed = false;
        foreach (($serving['inject'][$placement] ?? []) as $snippet) {
            if (!is_string($snippet)) {
                continue;
            }
            $suppress = _stattic_is_baked_tag($snippet, $placement)
                && (!$tagsOn || !isset($allowed[hash('sha256', $snippet)]));
            $snippets[] = [$snippet, $suppress];
            $hasSuppressed = $hasSuppressed || $suppress;
        }
        if ($hasSuppressed) {
            $groups["<!-- spacefast:{$name} -->"] = ['name' => $name, 'snippets' => $snippets];
        }
    }
    return $groups;
}

function _stattic_is_baked_tag(string $snippet, string $placement): bool
{
    if (!str_starts_with($snippet, '<!--spacefast-static:')) {
        return false;
    }
    $close = strpos($snippet, '-->');
    if ($close === false) {
        return false;
    }
    $opening = substr($snippet, 0, $close + 3);
    return str_ends_with($opening, ':' . $placement . ':start-->')
        && str_ends_with($snippet, substr($opening, 0, -strlen('start-->')) . 'end-->');
}

/** A reviewed Space may restore only baked snippets in the approved graph. */
function _stattic_static_tag_allowlist(array $serving): ?array
{
    $plan = $serving['sdk']['plan'] ?? null;
    if (!in_array($plan['v'] ?? null, STATTIC_INJECTION_PLAN_VERSIONS, true) || !array_key_exists('bakedTagDigests', $plan)) {
        return null;
    }
    $digests = $plan['bakedTagDigests'];
    return array_fill_keys(is_array($digests) ? array_filter($digests, 'is_string') : [], true);
}

/** The bytes lol_html preserves when it reserializes a tag with one rewritten URL. */
function _stattic_static_tag_attributes(string $token, string $name): array
{
    preg_match_all('~([^\s=/>]+)(?:\s*=\s*(?:"([^"]*)"|\x27([^\x27]*)\x27|([^\s>]+)))?~',
        $token, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL, 1 + strlen($name));
    $values = [];
    $raw = [];
    foreach ($matches as [$attribute, $key, $double, $single, $unquoted]) {
        $key = strtolower($key);
        $values[$key] ??= trim($double ?? $single ?? $unquoted ?? '');
        $raw[] = [$key, $attribute];
    }
    return [$values, $raw];
}

function _stattic_static_tag_meta_key(string $value): string
{
    // The finalizer trims Unicode whitespace before recognizing a meta key.
    $space = '[\p{Z}\x{0085}\x09-\x0d]';
    return strtolower(preg_replace('~^' . $space . '+|' . $space . '+$~uD', '', $value) ?? $value);
}

function _stattic_static_tag_url_signature(string $token, string $name, string $target): array
{
    [$values, $raw] = _stattic_static_tag_attributes($token, $name);
    foreach ($raw as &$attribute) {
        if ($attribute[0] === $target) {
            $attribute[1] = $target;
            break;
        }
    }
    unset($attribute);
    return [$values[$target] ?? null, [substr($token, 0, 1 + strlen($name)), $raw, str_ends_with($token, '/>')]];
}

/** Find the local icon and preview image URLs a released finalizer may have rewritten. */
function _stattic_static_tag_url_rewrites(string $block): array
{
    $rewrites = [];
    $scan = [];
    _stattic_html_lex($block, $scan, true, static function (string $kind, string $name, string $token, int $offset) use (&$rewrites): bool {
        if ($kind !== 'start' || ($name !== 'meta' && $name !== 'link')) {
            return true;
        }
        [$values] = _stattic_static_tag_attributes($token, $name);
        if ($name === 'link' && preg_match('~(?:^|\s)(?:icon|apple-touch-icon(?:-precomposed)?)(?:\s|$)~i', $values['rel'] ?? '') === 1) {
            $target = 'href';
        } elseif ($name === 'meta' && (array_intersect(
            array_map('_stattic_static_tag_meta_key', [$values['property'] ?? '', $values['name'] ?? '']),
            ['og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src'],
        ) !== [])) {
            $target = 'content';
        } else {
            return true;
        }
        $value = str_replace(["\t", "\r", "\n", '\\'], ['', '', '', '/'], $values[$target] ?? '');
        if ($value !== '' && preg_match('~^(?://|[a-z][a-z0-9+.\-]*:)~i', $value) !== 1) {
            $rewrites[$offset] = [$name, $target, $token];
        }
        return true;
    });
    return $rewrites;
}

/** Compare a recorded block, allowing only the finalizer's two URL rewrites. */
function _stattic_match_static_tag_block($source, int $start, string $block): ?int
{
    if (fseek($source, $start) !== 0) {
        throw new RuntimeException('Could not seek to a static HTML tag block.');
    }
    if (stream_get_contents($source, strlen($block)) === $block) {
        return $start + strlen($block);
    }
    $rewrites = _stattic_static_tag_url_rewrites($block);
    if ($rewrites === [] || fseek($source, $start) !== 0) {
        return null;
    }
    $offset = 0;
    foreach ($rewrites as $at => [$name, $target, $token]) {
        $length = $at - $offset;
        if ($length > 0 && stream_get_contents($source, $length) !== substr($block, $offset, $length)) {
            return null;
        }
        $tagStart = ftell($source);
        if ($tagStart === false) {
            return null;
        }
        $offset = $at + strlen($token);
        if (stream_get_contents($source, strlen($token)) === $token) {
            continue;
        }
        if (fseek($source, $tagStart) !== 0) {
            return null;
        }
        $rendered = '';
        $scanned = 0;
        $quote = null;
        $end = null;
        // The finalizer reads up to 2 MiB of HTML source. A relative URL may
        // include its base path, and percent-encoding can triple those bytes.
        $limit = 3 * (2 * 1024 * 1024 + strlen($token));
        while (!feof($source) && strlen($rendered) < $limit) {
            $read = strlen($rendered);
            $chunk = fread($source, min(65536, $limit - $read));
            if ($chunk === false) {
                return null;
            }
            $rendered .= $chunk;
            $end = _stattic_html_lex_tag_end($rendered, strlen($rendered), $read, $quote, $scanned);
            if ($end !== null) {
                break;
            }
        }
        if ($end === null || fseek($source, $tagStart + $end) !== 0) {
            return null;
        }
        [, $expected] = _stattic_static_tag_url_signature($token, $name, $target);
        [$url, $actual] = _stattic_static_tag_url_signature(substr($rendered, 0, $end), $name, $target);
        if ($actual !== $expected || $url === null || preg_match(
            $target === 'href'
                ? '~^/(?:favicon\.ico|apple-touch-icon(?:-[^/;]*)?\.png);sf-icon(?:[?#].*)?$~D'
                : '~^(?:/|[a-z][a-z0-9+.\-]*:)~i',
            $url,
        ) !== 1) {
            return null;
        }
    }
    $tail = strlen($block) - $offset;
    if (stream_get_contents($source, $tail) !== substr($block, $offset)) {
        return null;
    }
    $end = ftell($source);
    return $end === false ? null : $end;
}

/** Verify the recorded snippets occupy the end of a compiler-emitted group. */
function _stattic_match_static_tag_group($source, int $start, string $closing, array $snippets): ?array
{
    $ranges = [];
    foreach ($snippets as [$snippet, $suppress]) {
        $end = _stattic_match_static_tag_block($source, $start, $snippet);
        if ($end === null || fread($source, 1) !== "\n") {
            return null;
        }
        if ($suppress) {
            $ranges[] = [$start, $end];
        }
        $start = $end + 1;
    }
    return stream_get_contents($source, strlen($closing)) === $closing
        ? [$start + strlen($closing), $ranges]
        : null;
}

/**
 * The compiler may add metadata ahead of the recorded head snippets. Find
 * their first line and validate the whole suffix, including the outer closing
 * marker. The other placements consist entirely of recorded snippets.
 */
function _stattic_find_static_tag_group($source, int $afterOpening, array $group): ?array
{
    if (fseek($source, $afterOpening) !== 0 || fread($source, 1) !== "\n") {
        return null;
    }
    $closingComment = "<!-- /spacefast:{$group['name']} -->";
    $closing = $closingComment . "\n";
    if ($group['name'] !== 'head') {
        return _stattic_match_static_tag_group($source, $afterOpening + 1, $closing, $group['snippets']);
    }
    $prefix = "\n";
    foreach ($group['snippets'] as [$snippet]) {
        if ($snippet === '') {
            $prefix .= "\n";
            continue;
        }
        $rewrites = _stattic_static_tag_url_rewrites($snippet);
        $firstRewrite = array_key_first($rewrites);
        $stableBytes = $firstRewrite === null ? 32 : min(32, $firstRewrite + 1 + strlen($rewrites[$firstRewrite][0]));
        $prefix .= substr($snippet, 0, $stableBytes);
        break;
    }
    $buffer = "\n";
    $position = $afterOpening;
    $readAt = $afterOpening + 1;
    $overlap = strlen($prefix) - 1;
    $scan = [];
    $scanOffset = 0;
    $close = null;
    $visitClose = static function (string $comment, int $offset) use ($closingComment, &$close): bool {
        if ($comment !== $closingComment) {
            return true;
        }
        $close = $offset;
        return false;
    };
    while (!feof($source)) {
        $chunk = fread($source, 65536);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $readAt += strlen($chunk);
        $buffer .= $chunk;
        // Metadata can include an authored title with comment-shaped text in
        // a quoted attribute. Only a real comment ends the group's prefix.
        $scanned = _stattic_html_lex($buffer, $scan, feof($source), null, $scanOffset, $visitClose, strlen($closingComment));
        $offset = 0;
        while (($candidate = strpos($buffer, $prefix, $offset)) !== false && ($close === null || $candidate < $close)) {
            $matched = _stattic_match_static_tag_group($source, $position + $candidate + 1, $closing, $group['snippets']);
            if ($matched !== null) {
                return $matched;
            }
            $offset = $candidate + 1;
        }
        if ($close !== null || fseek($source, $readAt) !== 0) {
            break;
        }
        $through = min($scanned, max($offset, strlen($buffer) - $overlap));
        $buffer = substr($buffer, $through);
        $position += $through;
        $scanOffset = $scanned - $through;
    }
    return null;
}

/**
 * Remove only the version's recorded tags, including after the head window. Use a
 * seekable stream so GET, HEAD, validators and byte ranges see the same bytes.
 *
 * @param resource $source
 * @param array<string, array{name: string, snippets: list<array{string, bool}>}> $groups
 * @return resource|null
 */
function _stattic_static_without_tag_blocks($source, array $groups)
{
    $scan = [];
    $held = '';
    $position = 0;
    $copied = 0;
    $filtered = null;
    $open = null;
    $commentLimit = max(array_map('strlen', array_keys($groups)));
    $comment = static function (string $token, int $offset) use ($groups, &$open): bool {
        if (!isset($groups[$token])) {
            return true;
        }
        $open = [$token, $offset];
        return false;
    };
    while (!feof($source)) {
        $chunk = fread($source, 65536);
        if ($chunk === false) {
            throw new RuntimeException('Could not read static HTML.');
        }
        $held .= $chunk;
        $read = 0;
        while ($read < strlen($held)) {
            $read = _stattic_html_lex($held, $scan, feof($source), null, $read, $comment, $commentLimit);
            if ($open === null) break;
            [$marker, $start] = $open;
            $open = null;
            $readAt = ftell($source);
            if ($readAt === false) {
                throw new RuntimeException('Could not read the static HTML offset.');
            }
            $matched = _stattic_find_static_tag_group($source, $position + $start + strlen($marker), $groups[$marker]);
            if ($matched === null) {
                if (fseek($source, $readAt) !== 0) {
                    throw new RuntimeException('Could not resume scanning static HTML.');
                }
                continue;
            }
            [$end, $ranges] = $matched;
            $read = $end - $position;
            $filtered ??= fopen('php://temp', 'w+b');
            foreach ($ranges as [$from, $to]) {
                $count = $from - $copied;
                if ($filtered === false || fseek($source, $copied) !== 0
                    || ($count > 0 && stream_copy_to_stream($source, $filtered, $count) !== $count)
                ) {
                    throw new RuntimeException('Could not filter a static HTML tag block.');
                }
                $copied = $to;
            }
            if (fseek($source, max($end, $readAt)) !== 0) {
                throw new RuntimeException('Could not resume scanning static HTML.');
            }
        }
        $held = substr($held, $read);
        $position += $read;
    }
    if ($filtered !== null) {
        if (fseek($source, $copied) !== 0 || stream_copy_to_stream($source, $filtered) === false) {
            throw new RuntimeException('Could not finish filtering static HTML.');
        }
        rewind($filtered);
    }
    rewind($source);
    return $filtered;
}

// What a dynamic lane's response gets: the version's own snippets by placement,
// and the engine's SDK tag. The baked SDK snippet is left out of the bodyEnd
// placement, so the response gets one tag from this filter. The static tags
// finalize recorded beside the snippets (each one marked
// `<!--spacefast-static:…-->`) go in only while the plan has `tags-baked` on;
// the author's own snippets always do, since no switch removes them. A static
// page a worker relays from its assets binding already carries the snippets
// finalize baked; for that response the filter keeps only the SDK tag
// (_stattic_html_insert_payload_for_response).
function _stattic_html_insert_payload(array $serving): array
{
    $inject = is_array($serving['inject'] ?? null) ? $serving['inject'] : [];
    $tagsBaked = _stattic_injection_on($serving, 'tags-baked');
    $allowed = _stattic_static_tag_allowlist($serving);
    $snippets = static fn (string $placement): string => implode('', array_filter(
        is_array($inject[$placement] ?? null) ? $inject[$placement] : [],
        static fn ($snippet): bool => is_string($snippet)
            && !str_contains($snippet, 'data-spacefast-sdk=')
            && (!str_starts_with($snippet, '<!--spacefast-static:')
                || ($tagsBaked && ($allowed === null || isset($allowed[hash('sha256', $snippet)]))))
    ));
    return [
        'head' => $snippets('head'),
        'bodyStart' => $snippets('noscript') . $snippets('bodyStart'),
        'bodyEnd' => $snippets('bodyEnd'),
        'sdk' => _stattic_spacefast_sdk_tag(
            $serving,
            _stattic_spacefast_tag_preview_token(_stattic_runtime_request_method())
        ),
    ];
}

/**
 * The header the assets lane stamps on a finalize-decorated page it serves to
 * a worker, and that the dispatch filter verifies and removes. `env.ASSETS`
 * is a separate request from the worker back to this origin, so the two share
 * no process; the stamp rides the worker's response. It is an HMAC under this
 * box's key over the dispatch's nonce (random, minted per dispatch, never
 * taken from a request header), the Space, the version and the blob, so a
 * worker can strip it (its page gets the snippets again, as before the stamp)
 * or forward it unchanged, but never mint one for another page, and a stamp
 * captured on one dispatch never verifies on another. Within one dispatch the
 * worker can copy a valid stamp onto other HTML it returns, which suppresses
 * only its own Space's snippets there, something its owner can do anyway by
 * removing them. The `sf-fx-` prefix keeps it out of every response the
 * visitor sees.
 */
const STATTIC_HTML_INSERT_DECORATED_HEADER = 'sf-fx-decorated';

/** The nonce for one dispatch: what binds a decorated stamp to it alone. */
function _stattic_html_insert_dispatch_nonce(): string
{
    return bin2hex(random_bytes(16));
}

function _stattic_html_insert_decorated_stamp(string $privateRoot, string $nonce, string $spaceId, string $versionId, string $blobSha): ?string
{
    if (
        preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1
        || $spaceId === '' || $versionId === ''
        || preg_match('/^[a-f0-9]{64}$/', $blobSha) !== 1
    ) {
        return null;
    }
    $key = _stattic_lazy_minted_secret($privateRoot, 'html-insert-key', 32);
    return is_string($key)
        ? $blobSha . '.' . hash_hmac(
            'sha256',
            implode("\0", ['html-insert-decorated:v2', $nonce, $spaceId, $versionId, $blobSha]),
            $key
        )
        : null;
}

/**
 * Whether finalize decorated the page served from `$blobSha`, read from the
 * version's injection record: every page it does not list as undecorated.
 */
function _stattic_html_insert_blob_decorated(array $serving, string $blobSha): bool
{
    $inject = $serving['inject'] ?? null;
    if (!is_array($inject)) {
        // A version from before the record names no page either way; it is
        // stamped never, and the relayed page keeps today's insertion.
        return false;
    }
    $undecorated = is_array($inject['undecorated'] ?? null) ? $inject['undecorated'] : [];
    return !in_array($blobSha, $undecorated, true);
}

/**
 * The payload for one dynamic response: the request's payload, or only its SDK
 * tag when the response carries a valid decorated stamp for this dispatch's
 * nonce, Space and version. `$headerPairs` is the upstream's header list as
 * the relay received it.
 */
function _stattic_html_insert_payload_for_response(array $payload, array $headerPairs, string $privateRoot, string $nonce, string $spaceId, string $versionId): array
{
    foreach ($headerPairs as $pair) {
        if (!is_array($pair) || strtolower(trim((string) ($pair[0] ?? ''))) !== STATTIC_HTML_INSERT_DECORATED_HEADER) {
            continue;
        }
        $value = trim((string) ($pair[1] ?? ''));
        $blobSha = strstr($value, '.', true);
        $expected = is_string($blobSha)
            ? _stattic_html_insert_decorated_stamp($privateRoot, $nonce, $spaceId, $versionId, $blobSha)
            : null;
        if ($expected !== null && hash_equals($expected, $value)) {
            return ['head' => '', 'bodyStart' => '', 'bodyEnd' => '', 'sdk' => $payload['sdk']];
        }
    }
    return $payload;
}

// Whether a dynamic lane keeps this request's conditionals from its upstream.
// Decided before any response exists, so on the request's own statement that
// it loads a document: the filter drops the validators of the HTML it changes,
// and an upstream 304 must never stand in for a page whose injection moved.
// Subresources keep revalidating against the upstream.
function _stattic_html_insert_withholds_validators(array $payload): bool
{
    if (implode('', $payload) === '') {
        return false;
    }
    $destination = strtolower(trim((string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')));
    return in_array($destination, ['document', 'iframe', 'frame'], true)
        || str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'text/html');
}

const STATTIC_HTML_INSERT_WITHHELD_REQUEST_HEADERS = ['if-none-match', 'if-modified-since'];

/**
 * Splices `$markup` in just past the head anchor of a buffered page, or
 * returns it unchanged. A page with neither `<head` nor `<html` in the window
 * is a fragment and keeps its bytes.
 */
function _stattic_splice_head_markup(string $html, string $markup): string
{
    if ($markup === '') {
        return $html;
    }
    // The static lane's head window is the compiler's 64 KiB, all of it held.
    $scan = [];
    $at = _stattic_html_head_anchor($html, true, STATTIC_HTML_STATIC_HEAD_BYTES, $scan);
    return !is_int($at) ? $html : substr($html, 0, $at) . $markup . substr($html, $at);
}


/**
 * Places the SDK in an explicit or implied document head on a static page.
 */
function _stattic_splice_sdk_tag(string $html, string $sdk): string
{
    if ($sdk === '') {
        return $html;
    }
    // The static lane's head window is the compiler's 64 KiB, all of it held.
    $scan = [];
    $at = _stattic_html_head_anchor($html, true, STATTIC_HTML_STATIC_HEAD_BYTES, $scan)
        ?? _stattic_html_doctype_end($html, STATTIC_HTML_STATIC_HEAD_BYTES);
    return !is_int($at) ? $html : substr($html, 0, $at) . $sdk . substr($html, $at);
}


// Installs the filter for the response about to be written. Call it as late as
// possible, after the response headers are registered and immediately before
// the first body byte, so no platform error page can ever be filtered.
function _stattic_html_insert_stream_begin(array $payload): void
{
    if (!empty($GLOBALS['SPACEFAST_HTML_INSERT_ACTIVE'])) {
        return;
    }
    if (implode('', $payload) === '') {
        return;
    }
    // Headers already on the wire means the Content-Length we must strip is
    // gone too, and a wrong length truncates the response. Leave it alone.
    if (headers_sent()) {
        return;
    }
    $state = ['mode' => 'probe', 'held' => '', 'lex' => [], 'scan' => [], 'journaled' => false];
    $GLOBALS['SPACEFAST_HTML_INSERT_ACTIVE'] = true;
    // chunk_size 1: hand every write to the callback instead of buffering the
    // whole response, which is what makes this a streaming filter.
    ob_start(
        static function (string $chunk, int $phase) use (&$state, &$payload): string {
            if (($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0) {
                $GLOBALS['SPACEFAST_HTML_INSERT_ACTIVE'] = false;
            }
            if (($phase & PHP_OUTPUT_HANDLER_CLEAN) !== 0) {
                // Only reset before any bytes have left this buffer (probe/head);
                // once body/tail/off has emitted the head, ob_clean() cannot
                // retract it, so re-probing would inject the SDK and snippets twice.
                if (
                    ($phase & PHP_OUTPUT_HANDLER_FINAL) === 0
                    && ($state['mode'] === 'probe' || $state['mode'] === 'head')
                ) {
                    $journaled = $state['journaled'];
                    $state = ['mode' => 'probe', 'held' => '', 'lex' => [], 'scan' => [], 'journaled' => $journaled];
                }
                return '';
            }
            return _stattic_html_insert_filter($state, $payload, $chunk, $phase);
        },
        1
    );
}

// Deterministic end of the filtered response: flushes whatever the filter still
// holds through the FINAL phase. Callers that `exit` would get this from PHP's
// shutdown anyway; doing it explicitly keeps the decision at the call site.
function _stattic_html_insert_stream_end(): void
{
    if (empty($GLOBALS['SPACEFAST_HTML_INSERT_ACTIVE'])) {
        return;
    }
    $GLOBALS['SPACEFAST_HTML_INSERT_ACTIVE'] = false;
    ob_end_flush();
}

function _stattic_html_insert_filter(array &$state, array &$payload, string $chunk, int $phase): string
{
    $final = ($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0;
    if ($state['mode'] === 'off') {
        return $chunk;
    }
    if ($state['mode'] === 'tail') {
        // The anchors are past; only the SDK tag is still to place.
        return $final ? $chunk . $payload['sdk'] : $chunk;
    }
    if ($state['mode'] === 'probe') {
        if (($chunk === '' && $final) || !_stattic_html_insert_eligible()) {
            $state['mode'] = 'off';
            return $chunk;
        }
        // D95. With an output handler installed PHP frames the body itself, so
        // the only wrong answer here is a stale upstream length.
        header_remove('Content-Length');
        $state['mode'] = 'head';
    }
    $state['held'] .= $chunk;
    if ($state['mode'] === 'head') {
        $held = $state['held'];
        $anchor = $state['implicitAnchor'] ?? _stattic_html_head_anchor($held, $final, STATTIC_HTML_INSERT_SCAN_LIMIT_BYTES, $state['scan']);
        if ($anchor === false) {
            return '';
        }
        if ($anchor === null) {
            $anchor = _stattic_html_doctype_end($held, STATTIC_HTML_INSERT_SCAN_LIMIT_BYTES);
            if ($anchor === null) {
                _stattic_html_insert_journal_miss($state);
            }
            if ($anchor === null || $payload['sdk'] === '') {
                $state['held'] = '';
                $state['mode'] = 'off';
                return $held;
            }
            // Save the fallback across writes, so the prologue is read once.
            $state['implicitAnchor'] = $anchor;
        }
        if (isset($state['implicitAnchor'])) {
            $sdk = $payload['sdk'];
            $alreadyInserted = substr_compare($held, $sdk, $anchor, strlen($sdk)) === 0;
            // A worker may relay a static page whose explicit head lies beyond
            // the stream's normal probe. Test the same prefix as static serving
            // once before placing an SDK at the doctype.
            if (!$alreadyInserted && !$final && strlen($held) < STATTIC_HTML_STATIC_HEAD_BYTES) {
                return '';
            }
            $lateAnchor = null;
            if (!$alreadyInserted && strlen($held) > STATTIC_HTML_INSERT_SCAN_LIMIT_BYTES) {
                $staticScan = [];
                $prefix = substr($held, 0, STATTIC_HTML_STATIC_HEAD_BYTES);
                $lateAnchor = _stattic_html_head_anchor($prefix, true, STATTIC_HTML_STATIC_HEAD_BYTES, $staticScan);
            }
            if ($alreadyInserted || $lateAnchor !== null) {
                $state['held'] = '';
                $state['mode'] = 'off';
                return $held;
            }
            // Only the SDK can use an implied head. Customer snippets follow
            // the same placement rules as the finalizer.
            $payload = ['sdk' => $sdk, 'head' => '', 'bodyStart' => '', 'bodyEnd' => ''];
        }
        // Nothing has been emitted yet, so headers can still change. The
        // upstream's validators describe bytes this filter is about to change,
        // and a 304 against them would reuse markup another version injected.
        // A partial that keeps its bytes keeps them too.
        header_remove('ETag');
        header_remove('Last-Modified');
        $state['held'] = substr($held, 0, $anchor) . $payload['sdk'] . $payload['head'] . substr($held, $anchor);
        $payload['sdk'] = '';
        $state['mode'] = 'body';
    }
    return _stattic_html_insert_body($state, $payload, $final);
}

/**
 * The body pass over what the filter holds: emits every byte it has decided
 * and keeps only an unfinished token. bodyStart goes after the first `<body>`
 * start tag and bodyEnd before the first `</body>`. An SDK tag the head could
 * not take goes at the end of the stream.
 */
function _stattic_html_insert_body(array &$state, array &$payload, bool $final): string
{
    $sdk = $payload['sdk'];
    if ($payload['bodyStart'] === '' && $payload['bodyEnd'] === '') {
        $out = $state['held'];
        $state['held'] = '';
        if ($final) {
            $state['mode'] = 'off';
            return $out . $sdk;
        }
        $state['mode'] = $sdk === '' ? 'off' : 'tail';
        return $out;
    }
    $held = $state['held'];
    $out = '';
    $cursor = 0;
    $consumed = _stattic_html_lex(
        $held,
        $state['lex'],
        $final,
        static function (string $kind, string $name, string $token, int $offset) use (&$payload, &$out, &$cursor, $held): bool {
            if ($name !== 'body') {
                return true;
            }
            if ($kind === 'start' && $payload['bodyStart'] !== '') {
                $end = $offset + strlen($token);
                $out .= substr($held, $cursor, $end - $cursor) . $payload['bodyStart'];
                $cursor = $end;
                $payload['bodyStart'] = '';
            } elseif ($kind === 'end' && $payload['bodyEnd'] !== '') {
                $out .= substr($held, $cursor, $offset - $cursor) . $payload['bodyEnd'];
                $cursor = $offset;
                $payload['bodyEnd'] = '';
            }
            return $payload['bodyStart'] !== '' || $payload['bodyEnd'] !== '';
        }
    );
    $out .= substr($held, $cursor, $consumed - $cursor);
    $rest = substr($held, $consumed);
    $state['held'] = $rest;
    if ($final) {
        $state['mode'] = 'off';
        $state['held'] = '';
        return $out . $rest . $sdk;
    }
    if ($payload['bodyStart'] === '' && $payload['bodyEnd'] === '') {
        // Both anchors placed: the rest streams as it is.
        $state['held'] = '';
        $state['mode'] = $sdk === '' ? 'off' : 'tail';
        return $out . $rest;
    }
    if (strlen($rest) > STATTIC_HTML_INSERT_TOKEN_LIMIT_BYTES) {
        // A token this long is not one the filter can place anything around:
        // the rest is relayed as it is, and the SDK tag still lands at the end.
        $state['held'] = '';
        $state['mode'] = $sdk === '' ? 'off' : 'tail';
        return $out . $rest;
    }
    return $out;
}

// D46/D77. Decided at the first written byte, not at install time: the proxy
// and function lanes register their response headers between the two.
// Every whole HTML document is changed, a 404 or 500 page as much as a 200,
// so a Space's error page reads the same on every lane. A byte range never
// is: a 206, or any response with Content-Range, would no longer match the
// range it declares. A 204 or 304 has no body to change.
function _stattic_html_insert_eligible(): bool
{
    if (headers_sent() || in_array(http_response_code(), [204, 206, 304], true)) {
        return false;
    }
    $contentType = null;
    foreach (headers_list() as $line) {
        $separator = strpos($line, ':');
        if ($separator === false) {
            continue;
        }
        $name = strtolower(trim(substr($line, 0, $separator)));
        $value = strtolower(trim(substr($line, $separator + 1)));
        if ($name === 'x-accel-buffering' && $value === 'no') {
            return false; // A real stream (D77): never hold its bytes.
        }
        if ($name === 'content-type') {
            $contentType = $value;
        }
        if ($name === 'content-encoding' && $value !== '' && $value !== 'identity') {
            return false; // Compressed bytes: no anchor can be found in them.
        }
        if ($name === 'content-range') {
            return false; // Part of a document, whatever its status says.
        }
    }
    // No declared type is not HTML as far as this filter is concerned: the
    // insert is never applied on a guess.
    return $contentType !== null
        && (str_starts_with($contentType, 'text/html;') || $contentType === 'text/html');
}

// D45/D94: a page with no anchor is served unchanged, and the miss is recorded
// once per request. The journal is the only sink (D53), and it is guarded
// because this file is also reachable from lanes that never load storage.php.
function _stattic_html_insert_journal_miss(array &$state): void
{
    if ($state['journaled']) {
        return;
    }
    $state['journaled'] = true;
    if (!function_exists('_stattic_runtime_append_journal') || !function_exists('_stattic_access_private_root')) {
        return;
    }
    $privateRoot = _stattic_access_private_root();
    if ($privateRoot === '') {
        return;
    }
    _stattic_runtime_append_journal(
        $privateRoot,
        [
            'event' => 'html_insert_anchor_missing',
            // The journal outlives the request; an access token in the URL must
            // not.
            'path' => is_string($_SERVER['REQUEST_URI'] ?? null)
                ? substr(_stattic_redact_access_secrets($_SERVER['REQUEST_URI']), 0, 256)
                : '',
        ],
        false
    );
}

/**
 * The API route that serves a public page's social card. The engine's
 * configured browser-facing API origin names it first: that is what every
 * provisioned box has, and a page author can never point it elsewhere. Only an
 * engine with no such origin falls back to the route the finalizer baked into
 * the tag (`<route>?url=<immutable page URL>`). '' when neither names one.
 */
function _stattic_page_screenshot_route(string $bakedImageUrl): string
{
    $apiBase = rtrim(_stattic_config_value('SPACEFAST_BROWSER_API_URL'), '/');
    if (filter_var($apiBase, FILTER_VALIDATE_URL) && in_array(parse_url($apiBase, PHP_URL_SCHEME), ['http', 'https'], true)) {
        return $apiBase . '/v1/screenshots/page';
    }
    $parsed = parse_url($bakedImageUrl);
    if (is_array($parsed)) {
        parse_str((string) ($parsed['query'] ?? ''), $query);
        if (isset($query['url']) && is_string($query['url']) && in_array($parsed['scheme'] ?? '', ['http', 'https'], true) && ($parsed['host'] ?? '') !== '') {
            return $parsed['scheme'] . '://' . $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '') . ($parsed['path'] ?? '');
        }
    }
    return '';
}

/**
 * The address a social card is asked for: the request's decoded client path
 * spelled as a URL again, segment by segment, so a file whose name holds a
 * literal `%`, a space or a `#` round-trips through the card URL's query
 * value and back to the same file.
 */
function _stattic_page_screenshot_card_url(string $route, string $host, string $path, string $versionId): string
{
    $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));
    return $route . '?url=' . rawurlencode('https://' . $host . $encodedPath) . '&version=' . rawurlencode($versionId);
}

/**
 * Normalize only platform-owned fallback tags. `$public` says the fallback is
 * served: anonymous visitors read this page today and the plan has `meta` on
 * for the served version. A served fallback names the page's social card on
 * the API, at the address the visitor asked for and the version that answered
 * it, so the card's URL changes with every deploy. Otherwise the marked tags
 * are removed.
 */
function _stattic_normalize_auto_share_image(string $html, bool $public, string $host, string $path, string $versionId): string
{
    $edits = [];
    $state = [];
    $route = null;
    _stattic_html_lex($html, $state, false, static function (string $kind, string $name, string $token, int $offset) use (&$edits, &$route, $public, $host, $path, $versionId): bool {
        if (($kind === 'end' && $name === 'head') || ($kind === 'start' && $name === 'body')) {
            return false;
        }
        if ($kind !== 'start' || $name !== 'meta') {
            return true;
        }
        // Consume complete quoted values so marker-like text in another
        // attribute cannot turn an authored tag into a platform fallback.
        preg_match_all('~([^\s=/>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]*)))?~', substr($token, 5), $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $attributes = [];
        foreach ($matches as $match) {
            $key = strtolower($match[1]);
            if (!array_key_exists($key, $attributes)) {
                $attributes[$key] = $match[2] ?? $match[3] ?? $match[4] ?? '';
            }
        }
        $marker = $attributes['data-spacefast-auto-image'] ?? '';
        if ($marker !== 'og:image' && $marker !== 'twitter:card') {
            return true;
        }
        // A page nobody may read anonymously carries no fallback image. A
        // public one names its capture on the API; when no route is known
        // (a page baked before the route existed on an engine with no API
        // base), the baked brand image stands as finalize wrote it.
        $replacement = '';
        if ($public) {
            if ($marker === 'og:image') {
                $route = _stattic_page_screenshot_route(html_entity_decode((string) ($attributes['content'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($route === '') {
                    return true;
                }
                $url = _stattic_page_screenshot_card_url($route, $host, $path, $versionId);
                $replacement = '<meta data-spacefast-auto-image="og:image" property="og:image" content="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
            } else {
                // The card follows the image. Finalize writes the image tag
                // first; a hand-written page may not, so settle the route here.
                $route ??= _stattic_page_screenshot_route('');
                if ($route === '') {
                    return true;
                }
                $replacement = '<meta name="twitter:card" content="summary_large_image" data-spacefast-auto-image="twitter:card">';
            }
        }
        $edits[] = [$offset, strlen($token), $replacement];
        return true;
    });
    foreach (array_reverse($edits) as [$offset, $length, $replacement]) {
        $html = substr_replace($html, $replacement, $offset, $length);
    }
    return $html;
}

/**
 * `_stattic_normalize_auto_share_image` for a version finalized for serve-time
 * additions (`sdk_loader_runtime`): it also drops metadata finalize marked as
 * generated when the switch is off for this request, and restores the share
 * image fallback for a version whose own file opted out. Only such versions
 * reach it; every other version keeps the function above, unchanged.
 */
function _stattic_normalize_runtime_share_image(string $html, bool $public, string $host, string $path, string $versionId, bool $meta, bool $restoreFallback): string
{
    $edits = [];
    $state = [];
    $route = null;
    $completeHead = false;
    $shareCard = false;
    $twitterCard = false;
    _stattic_html_lex($html, $state, false, static function (string $kind, string $name, string $token, int $offset) use (&$edits, &$route, &$completeHead, &$shareCard, &$twitterCard, $meta, $public, $host, $path, $versionId): bool {
        if ($kind === 'end' && $name === 'head') {
            $completeHead = true;
            return false;
        }
        if ($kind === 'start' && $name === 'body') {
            return false;
        }
        if ($kind !== 'start' || !in_array($name, ['meta', 'link'], true)) {
            return true;
        }
        // Consume complete quoted values so marker-like text in another
        // attribute cannot turn an authored tag into a platform fallback.
        preg_match_all('~([^\s=/>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]*)))?~', substr($token, strlen($name) + 1), $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $attributes = [];
        foreach ($matches as $match) {
            $key = strtolower($match[1]);
            if (!array_key_exists($key, $attributes)) {
                $attributes[$key] = $match[2] ?? $match[3] ?? $match[4] ?? '';
            }
        }
        if (!$meta && ($attributes['data-spacefast-generated-meta'] ?? '') === 'v1') {
            $edits[] = [$offset, strlen($token), ''];
            return true;
        }
        $property = strtolower($attributes['property'] ?? $attributes['name'] ?? '');
        $shareCard = $shareCard || in_array($property, ['og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image'], true);
        $twitterCard = $twitterCard || $property === 'twitter:card';
        $marker = $attributes['data-spacefast-auto-image'] ?? '';
        if ($marker !== 'og:image' && $marker !== 'twitter:card') {
            return true;
        }
        // A page nobody may read anonymously carries no fallback image. A
        // public one names its capture on the API; when no route is known
        // (a page baked before the route existed on an engine with no API
        // base), the baked brand image stands as finalize wrote it.
        $replacement = '';
        if ($public) {
            if ($marker === 'og:image') {
                $route = _stattic_page_screenshot_route(html_entity_decode((string) ($attributes['content'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($route === '') {
                    return true;
                }
                $url = _stattic_page_screenshot_card_url($route, $host, $path, $versionId);
                $replacement = '<meta data-spacefast-auto-image="og:image" property="og:image" content="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
            } else {
                // The card follows the image. Finalize writes the image tag
                // first; a hand-written page may not, so settle the route here.
                $route ??= _stattic_page_screenshot_route('');
                if ($route === '') {
                    return true;
                }
                $replacement = '<meta name="twitter:card" content="summary_large_image" data-spacefast-auto-image="twitter:card">';
            }
        }
        $edits[] = [$offset, strlen($token), $replacement];
        return true;
    });
    foreach (array_reverse($edits) as [$offset, $length, $replacement]) {
        $html = substr_replace($html, $replacement, $offset, $length);
    }
    if ($restoreFallback && $meta && $public && $completeHead && !$shareCard) {
        $route = _stattic_page_screenshot_route('');
        if ($route !== '') {
            $url = htmlspecialchars(_stattic_page_screenshot_card_url($route, $host, $path, $versionId), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $card = '<meta data-spacefast-auto-image="og:image" property="og:image" content="' . $url . '">';
            if (!$twitterCard) {
                $card .= '<meta data-spacefast-auto-image="twitter:card" name="twitter:card" content="summary_large_image">';
            }
            $html = _stattic_splice_head_markup($html, $card);
        }
    }
    return $html;
}
