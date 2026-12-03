<?php
declare(strict_types=1);

// The platform brand document: one flat, host-owned record of every string the
// serving engine puts a product name on.
//
// There is exactly one document per site and the Spacefast values are compiled
// in as its defaults, so a bare Spacefast site configures nothing and answers
// byte-for-byte as it always has. A white-label host sets the document once and
// every branded surface follows: the problem-document `type` base, the built-in
// error/gate pages (wordmark, help link, powered-by line, font preloads), the
// share-preview fallback image and the outbound mail Message-ID domain.
//
// This mirrors `Brand` in crates/stattic-runtime-policy/src/brand.rs, which the
// Zero runner and the page compiler resolve from — same members, same defaults,
// same "an override supplies only what it wants" rule. PHP cannot import it:
// change one, change the other.
//
// NOT in this document: `$schema` URLs, manifest format tags, slot markers and
// the `X-Spacefast-*` response headers. Those are format identifiers that
// tooling matches on; they never vary per site.

require_once __DIR__ . '/context.php';

// Read through the standard config lane — a wp-config constant, a process
// environment variable, or the Atomic persistent-data blob — so the document
// resolves identically on a box, in the runner subprocess and in tests.
const STATTIC_BRAND_CONFIG_KEY = 'SPACEFAST_BRAND_JSON';

/**
 * The compiled-in document. Members:
 *
 * - `name`      Product name. Also the wordmark's accessible label and the noun
 *               in "… could not serve this page".
 * - `url`       Primary marketing URL, behind the powered-by lockup.
 * - `help_url`  Where a stuck visitor is sent from a built-in page.
 * - `tagline`   The one line of copy under the powered-by wordmark.
 * - `problem_docs_base_url`  Base for RFC 9457 `type` URIs: `{base}/{code}`.
 * - `wordmark_url`  Image replacing the compiled-in SVG wordmark. Empty keeps
 *               the built-in mark, which is why the default path is byte-stable.
 * - `share_image_url`  The fallback the finalizer writes when a page
 *               declares no preview image.
 * - `fonts`     Faces the built-in pages embed and preload, in CSS order. Empty
 *               is legitimate: a host whose pages use system stacks downloads
 *               nothing.
 *
 * The font default is `STATTIC_PLATFORM_PAGE_FONTS`, which stays in context.php
 * because it is paired with its own mirror in packages/common.
 *
 * @return array<string,mixed>
 */
function _stattic_brand_defaults(): array
{
    $fonts = [];
    foreach (STATTIC_PLATFORM_PAGE_FONTS as $url => [$family, $weight, $preload]) {
        $fonts[] = ['url' => $url, 'family' => $family, 'weight' => $weight, 'preload' => $preload];
    }
    return [
        'name' => 'Spacefast',
        'url' => 'https://spacefast.com',
        'help_url' => 'https://my.spacefast.com/feedback',
        'tagline' => 'Best way to share what your agent made',
        'problem_docs_base_url' => 'https://spacefast.com/docs/errors',
        'wordmark_url' => '',
        'share_image_url' => 'https://my.spacefast.com/app-icon-512x512.png',
        'fonts' => $fonts,
    ];
}

// camelCase on the wire (the Rust document's spelling), snake_case in PHP.
const STATTIC_BRAND_STRING_MEMBERS = [
    'name' => 'name',
    'url' => 'url',
    'helpUrl' => 'help_url',
    'tagline' => 'tagline',
    'problemDocsBaseUrl' => 'problem_docs_base_url',
    'wordmarkUrl' => 'wordmark_url',
    'shareImageUrl' => 'share_image_url',
];

/**
 * Trim Unicode White_Space from both ends of a brand string so PHP matches
 * Rust's `str::trim()` (`char::is_whitespace`) identically.
 */
function _stattic_brand_trim(string $value): string
{
    $trimmed = preg_replace('/\A\p{White_Space}+|\p{White_Space}+\z/u', '', $value);
    return is_string($trimmed) ? $trimmed : trim($value);
}

/**
 * Layer a decoded override map onto an existing resolved brand document.
 *
 * @param array<string,mixed> $brand
 * @param array<string,mixed> $overrides
 * @return array<string,mixed>
 */
function _stattic_brand_apply_overrides(array $brand, array $overrides): array
{
    if (array_is_list($overrides)) {
        return $brand;
    }
    foreach (STATTIC_BRAND_STRING_MEMBERS as $wireName => $key) {
        $value = $overrides[$wireName] ?? null;
        if (is_string($value)) {
            $trimmed = _stattic_brand_trim($value);
            if ($trimmed !== '') {
                $brand[$key] = $trimmed;
            }
        }
    }
    // Explicit `helpUrl: null` on a partner brand document means "omit the help
    // link" rather than inheriting Spacefast's feedback URL. A blanked string `""`
    // keeps the broken-document fallback semantics.
    if (array_key_exists('helpUrl', $overrides) && $overrides['helpUrl'] === null) {
        $brand['help_url'] = '';
    }
    // Fonts are the one member an override may legitimately empty.
    if (is_array($overrides['fonts'] ?? null) && array_is_list($overrides['fonts'])) {
        $brand['fonts'] = _stattic_brand_fonts($overrides['fonts']);
    }
    return $brand;
}

/**
 * The per-Space brand override carried on the active serving projection, if any.
 *
 * @return array<string,mixed>|null
 */
function _stattic_serving_brand_override(?array $serving = null): ?array
{
    $active = $serving ?? (is_array($GLOBALS['SPACEFAST_PAGE_SERVING'] ?? null) ? $GLOBALS['SPACEFAST_PAGE_SERVING'] : null);
    $override = is_array($active) ? ($active['brand'] ?? null) : null;
    return is_array($override) && $override !== [] && !array_is_list($override) ? $override : null;
}

/**
 * True when a box-level brand document replaces the compiled-in Spacefast
 * defaults (a white-label partner host).
 */
function _stattic_box_brand_is_partner(string $doc, ?array $resolved = null): bool
{
    if ($doc === '') {
        return false;
    }
    $decoded = json_decode($doc, true);
    if (!is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
        return false;
    }
    if (
        array_key_exists('helpUrl', $decoded)
        && ($decoded['helpUrl'] === null || (is_string($decoded['helpUrl']) && _stattic_brand_trim($decoded['helpUrl']) !== ''))
    ) {
        return true;
    }
    return ($resolved ?? _stattic_brand_resolve($doc)) !== _stattic_brand_defaults();
}

/**
 * True when a per-Space serving override or valid box-level brand document
 * replaces the compiled-in Spacefast defaults (a white-label partner).
 */
function _stattic_brand_is_partner(?array $serving = null): bool
{
    if (_stattic_serving_brand_override($serving) !== null) {
        return true;
    }
    return _stattic_box_brand_is_partner(_stattic_config_value(STATTIC_BRAND_CONFIG_KEY));
}

/**
 * The document this site (and active Space, when overridden) resolves to.
 *
 * @return array<string,mixed>
 */
function _stattic_brand(?array $serving = null): array
{
    static $cachedDoc = null;
    static $cachedBase = null;
    $doc = _stattic_config_value(STATTIC_BRAND_CONFIG_KEY);
    if ($cachedDoc !== $doc || !is_array($cachedBase)) {
        $cachedDoc = $doc;
        $cachedBase = _stattic_brand_resolve($doc);
    }
    $override = _stattic_serving_brand_override($serving);
    if ($override === null) {
        return $cachedBase;
    }
    $resolved = _stattic_brand_apply_overrides($cachedBase, $override);
    // A per-Space brand override is only projected for white-label partner
    // Spaces. Unless the partner supplied an explicit support URL, omit the
    // built-in help link instead of inheriting Spacefast's feedback URL.
    $partnerHelpUrl = $override['helpUrl'] ?? null;
    $trimmedPartnerHelpUrl = is_string($partnerHelpUrl) ? _stattic_brand_trim($partnerHelpUrl) : '';
    $resolved['help_url'] = $trimmedPartnerHelpUrl !== '' ? $trimmedPartnerHelpUrl : '';
    return $resolved;
}

/**
 * The defaults with an override document layered over them.
 *
 * A malformed override, a non-object, or a member blanked to whitespace all keep
 * the compiled-in value: a broken brand override must never take a site's error
 * pages down with it, and an unnamed product is a configuration mistake rather
 * than a request.
 *
 * @return array<string,mixed>
 */
function _stattic_brand_resolve(string $document): array
{
    $defaults = _stattic_brand_defaults();
    $decoded = json_decode($document, true);
    if (!is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
        return $defaults;
    }
    $brand = _stattic_brand_apply_overrides($defaults, $decoded);
    // Valid partner brand documents omit Spacefast's feedback URL unless they
    // explicitly configure a non-empty helpUrl; malformed or blanked documents
    // fall back to the compiled-in Spacefast defaults.
    $explicitNullHelp = array_key_exists('helpUrl', $decoded) && $decoded['helpUrl'] === null;
    $trimmedHelpUrl = is_string($decoded['helpUrl'] ?? null)
        ? _stattic_brand_trim($decoded['helpUrl'])
        : '';
    $explicitHelpUrl = $trimmedHelpUrl !== '' ? $trimmedHelpUrl : null;
    if ($explicitNullHelp || $explicitHelpUrl !== null || $brand !== $defaults) {
        $brand['help_url'] = $explicitHelpUrl ?? '';
    }
    return $brand;
}

/**
 * @param list<mixed> $entries
 * @return list<array{url:string,family:string,weight:string,preload:bool}>
 */
function _stattic_brand_fonts(array $entries): array
{
    $fonts = [];
    foreach ($entries as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $url = is_string($entry['url'] ?? null) ? _stattic_brand_trim($entry['url']) : '';
        $family = is_string($entry['family'] ?? null) ? _stattic_brand_trim($entry['family']) : '';
        $weight = is_string($entry['weight'] ?? null) ? _stattic_brand_trim($entry['weight']) : '';
        if ($url === '' || $family === '' || $weight === '') {
            continue;
        }
        $fonts[] = [
            'url' => $url,
            'family' => $family,
            'weight' => $weight,
            'preload' => ($entry['preload'] ?? false) === true,
        ];
    }
    return $fonts;
}

/** One member of the resolved document, as a string. */
function _stattic_brand_value(string $key, ?array $serving = null): string
{
    $value = _stattic_brand($serving)[$key] ?? '';
    return is_string($value) ? $value : '';
}

/**
 * The override document to hand a subprocess that resolves brand itself (the
 * Zero runner), or '' when this site is on the compiled-in defaults and the
 * subprocess would resolve the same document from nothing.
 */
function _stattic_brand_config_env(?array $serving = null): string
{
    $override = _stattic_serving_brand_override($serving);
    $boxDoc = _stattic_config_value(STATTIC_BRAND_CONFIG_KEY);
    if ($override === null) {
        return $boxDoc;
    }
    $base = json_decode($boxDoc, true);
    $merged = is_array($base) && !array_is_list($base) ? array_merge($base, $override) : $override;
    // A per-Space partner override without an explicit helpUrl suppresses any
    // inherited box or Spacefast help link in the subprocess too.
    $partnerHelpUrl = $override['helpUrl'] ?? null;
    if (!is_string($partnerHelpUrl) || _stattic_brand_trim($partnerHelpUrl) === '') {
        $merged['helpUrl'] = null;
    }
    $encoded = json_encode($merged, JSON_UNESCAPED_SLASHES);
    return is_string($encoded) ? $encoded : $boxDoc;
}
