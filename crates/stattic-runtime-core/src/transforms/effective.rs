use serde::{Deserialize, Serialize};
use serde_json::{json, Map, Value};
use std::collections::BTreeSet;
use unicode_normalization::UnicodeNormalization;

use crate::config::current::CONNECTOR_ROLES_MAX;
use crate::serving_paths::{carries_hex_digest, is_private_serving_path, precompressed_source};

/// Overlay-writable keys the effective config takes by REPLACEMENT: whatever
/// the overlay declares stands in for the file's value, and a key the overlay
/// is silent about keeps the file's.
const CONFIG_KEYS: &[&str] = &[
    "index",
    "fallback",
    "cleanUrls",
    "listing",
    "spaceBar",
    "meta",
    "superpowers",
    "templates",
    "theme",
    "pages",
    "build",
    "placement",
    "markdownNegotiation",
    "inject",
    "access",
    "firewall",
    "cache",
];

/// Overlay-writable rule lists that CONCATENATE instead of replacing, overlay
/// entries first.
///
/// These three are ordered rule sections: first match wins for `redirects` and
/// `rewrites`, and `headers` applies in order. A dashboard rule therefore has
/// to sit AHEAD of the file's rules to take precedence — and replacing the
/// list would silently delete rules the publisher committed, which is not what
/// "override this one rule" means. So the effective list is the overlay's
/// entries followed by the file's, and a `sf.jsonc` rule the overlay says
/// nothing about still runs.
const LIST_PREPEND_CONFIG_KEYS: &[&str] = &["redirects", "rewrites", "headers"];

/// Overlay-writable maps that merge ENTRY BY ENTRY: an overlay entry replaces
/// the file's entry of the same name, an overlay `null` removes it, and an
/// entry the overlay is silent about keeps the file's. `connectors` is keyed by
/// role, so a dashboard override of one role leaves the committed others alone.
const MAP_MERGE_CONFIG_KEYS: &[&str] = &["connectors"];

#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct ResolveEffectiveInput {
    #[serde(default)]
    pub manifest_paths: Vec<String>,
    #[serde(default)]
    pub file_config: Option<Map<String, Value>>,
    #[serde(default)]
    pub overlay: Option<Map<String, Value>>,
    #[serde(default)]
    pub template_entries: Vec<String>,
    /// Whether the published tree carries a Functions worker. Derived from the
    /// version's compiled metadata, never from a declared kind — and
    /// independent of whether the same tree also carries a capsule.
    #[serde(default)]
    pub has_worker: bool,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ResolveEffectiveOutput {
    pub config: Map<String, Value>,
    pub serving: Value,
    pub runtime_payload_base: Value,
    pub issues: Vec<EffectiveIssue>,
    pub templates: Vec<String>,
    pub template_issues: Vec<EffectiveIssue>,
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct RuntimePayloadInput {
    pub serving: Value,
    #[serde(default)]
    pub options: Map<String, Value>,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct EffectiveIssue {
    pub severity: &'static str,
    pub code: &'static str,
    pub message: String,
    pub path: &'static str,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub details: Option<Value>,
}

pub fn resolve_effective_config(input: ResolveEffectiveInput) -> ResolveEffectiveOutput {
    let manifest = input.manifest_paths.into_iter().collect::<BTreeSet<_>>();
    let (templates, template_issues) = resolve_templates(&input.template_entries, &manifest);
    let public_manifest = manifest
        .iter()
        .filter(|path| {
            // Companions have public URLs but do not change the inferred page mode.
            !is_private_serving_path(path)
                && !precompressed_source(path).is_some_and(|source| manifest.contains(source))
        })
        .cloned()
        .collect::<BTreeSet<_>>();
    let public_html = public_manifest
        .iter()
        .filter(|path| html_path(path))
        .cloned()
        .collect::<Vec<_>>();
    let root_html = public_html
        .iter()
        .filter(|path| !path.contains('/'))
        .cloned()
        .collect::<Vec<_>>();
    let has_root_index = public_manifest.contains("index.html");
    let single_public_file_html = (public_manifest.len() == 1)
        .then(|| public_manifest.first().cloned())
        .flatten()
        .filter(|path| html_path(path));
    let inferred_index = if has_root_index {
        Some("index.html".to_string())
    } else if single_public_file_html.is_some() {
        single_public_file_html
    } else if root_html.len() == 1 {
        root_html.first().cloned()
    } else {
        None
    };
    let explicit_serving_shape = input
        .file_config
        .as_ref()
        .is_some_and(has_explicit_serving_shape)
        || input
            .overlay
            .as_ref()
            .is_some_and(has_explicit_serving_shape);

    // Content-inferred defaults. A Functions version is an application even
    // when it carries no root HTML: unresolved requests, `/` included, belong
    // to its worker, so it never falls back to a directory listing. Static
    // versions keep the content inference — a root index.html means website
    // mode, any other single root HTML becomes the homepage rewrite, and no
    // inferable index means files mode.
    let listing_default = inferred_index.is_none() && !input.has_worker;
    let mut config = Map::new();
    // `listing` is defaulted AFTER the merge (below), because the inferred
    // default depends on the merged `fallback`.
    for layer in [input.file_config.as_ref(), input.overlay.as_ref()]
        .into_iter()
        .flatten()
    {
        for key in CONFIG_KEYS {
            if let Some(value) = layer.get(*key) {
                config.insert((*key).into(), value.clone());
            }
        }
    }
    // The publish-only switch is consumed from the committed file by finalize.
    if config
        .get_mut("meta")
        .and_then(Value::as_object_mut)
        .is_some_and(|meta| meta.remove("generate").is_some() && meta.is_empty())
    {
        config.remove("meta");
    }
    // The rule sections merge the other way round: overlay entries first, then
    // the file's, so a dashboard rule matches ahead of a committed one without
    // deleting it. A layer that declares something other than a list has no
    // entries to contribute, so that key falls back to replacement and the
    // config validators report the shape.
    for key in LIST_PREPEND_CONFIG_KEYS {
        let declared = [input.overlay.as_ref(), input.file_config.as_ref()]
            .into_iter()
            .flatten()
            .filter_map(|layer| layer.get(*key))
            .collect::<Vec<_>>();
        let Some(overlay_first) = declared.first() else {
            continue;
        };
        let value = if declared.iter().all(|value| value.is_array()) {
            Value::Array(
                declared
                    .iter()
                    .filter_map(|value| value.as_array())
                    .flatten()
                    .cloned()
                    .collect(),
            )
        } else {
            (*overlay_first).clone()
        };
        config.insert((*key).into(), value);
    }

    let mut issues = Vec::new();
    for key in MAP_MERGE_CONFIG_KEYS {
        let file = input
            .file_config
            .as_ref()
            .and_then(|layer| layer.get(*key))
            .and_then(Value::as_object);
        let overlay = input
            .overlay
            .as_ref()
            .and_then(|layer| layer.get(*key))
            .and_then(Value::as_object);
        if file.is_none() && overlay.is_none() {
            continue;
        }
        let mut merged = file.cloned().unwrap_or_default();
        for (name, entry) in overlay.into_iter().flatten() {
            if entry.is_null() {
                merged.remove(name);
            } else {
                merged.insert(name.clone(), entry.clone());
            }
        }
        // The file and the overlay are each capped, but disjoint role sets can
        // add up past the cap. Report it here and freeze no roles.
        if merged.len() > CONNECTOR_ROLES_MAX {
            issues.push(EffectiveIssue {
                severity: "error",
                code: "config_invalid",
                message: format!(
                    "connectors supports up to {CONNECTOR_ROLES_MAX} roles; the config file and the Space's overrides declare {} together.",
                    merged.len()
                ),
                path: "connectors",
                details: Some(json!({ "count": merged.len(), "max": CONNECTOR_ROLES_MAX })),
            });
            continue;
        }
        config.insert((*key).into(), Value::Object(merged));
    }

    // Earlier CLIs saved their SPA guess into Space settings. A saved path
    // this version does not ship is stale, not a decision: drop it, say so,
    // and let inference decide. A fallback in `sf.jsonc` stays binding.
    let file_declares_fallback = input
        .file_config
        .as_ref()
        .is_some_and(|file| file.contains_key("fallback"));
    let stale_settings_fallback = (!file_declares_fallback)
        .then(|| normalize_fallback(config.get("fallback")))
        .flatten()
        .and_then(|value| value.get("path").and_then(Value::as_str).map(str::to_owned))
        .filter(|path| !manifest.contains(path));
    if let Some(path) = stale_settings_fallback {
        issues.push(EffectiveIssue {
            severity: "warning",
            code: "settings_fallback_ignored",
            message: format!(
                "The Space's saved fallback /{path} is not in this version, so it was ignored. Set \"fallback\" in sf.jsonc to choose one."
            ),
            path: "fallback",
            details: Some(json!({ "path": path })),
        });
        config.remove("fallback");
    }
    // `"fallback": false` is the opt-out from SPA inference; any declared
    // value, `false` included, means the publisher decided.
    let inferred_fallback = (!config.contains_key("fallback")
        && !input.has_worker
        && config.get("index") != Some(&Value::Bool(false))
        && config.get("listing") != Some(&Value::Bool(true)))
    .then(|| infer_spa_fallback(&public_manifest))
    .flatten();
    if let Some((path, signal)) = inferred_fallback {
        issues.push(EffectiveIssue {
            severity: "info",
            code: "spa_fallback_inferred",
            message: format!(
                "This looks like a single-page app, so routes with no file serve /{path} with 200. Commit a 404.html or set \"fallback\": false in sf.jsonc to turn this off."
            ),
            path: "fallback",
            details: Some(json!({ "path": path, "signal": signal })),
        });
        config.insert("fallback".into(), json!({ "path": path, "status": 200 }));
    }
    let fallback = normalize_fallback(config.get("fallback"));
    if let Some(path) = fallback
        .as_ref()
        .and_then(|value| value.get("path"))
        .and_then(Value::as_str)
    {
        if !manifest.contains(path) {
            issues.push(EffectiveIssue {
                severity: "error",
                code: "config_invalid",
                message: format!(
                    "fallback path \"/{path}\" is not a committed file in this version."
                ),
                path: "fallback.path",
                details: Some(json!({ "path": path })),
            });
        }
    }
    // A 200 fallback is a homepage declaration: it names the shell that owns
    // every unresolved application route, `/` first among them. Inferring a
    // directory listing there would compile a real `/` entry that shadows the
    // shell and turns the app into a file browser. A 404 fallback is a custom
    // not-found page, not SPA routing, so it leaves files mode alone. An
    // explicit `listing` still wins — this only changes the inferred default.
    let spa_fallback = fallback
        .as_ref()
        .and_then(|value| value.get("status"))
        .and_then(Value::as_u64)
        == Some(200);
    // Without a root `index.html`, that shell is also the homepage: an app
    // shell beside prerendered pages (`_shell.html` + `about.html`) is not an
    // ambiguous pile of root documents. A Functions version keeps `/` for its
    // worker, which hands the shell only to browser navigations.
    let fallback_homepage = (!has_root_index && spa_fallback && !input.has_worker)
        .then(|| {
            fallback
                .as_ref()
                .and_then(|value| value.get("path"))
                .and_then(Value::as_str)
                .filter(|path| manifest.contains(*path))
                .map(str::to_owned)
        })
        .flatten();
    let inferred_index = fallback_homepage.clone().or(inferred_index);
    let declared_index = config.get_mut("index").and_then(|value| {
        let path = value.as_str()?.trim_start_matches('/').to_owned();
        *value = Value::String(path.clone());
        Some(path)
    });
    let listing_override = config.get("listing").and_then(Value::as_bool);
    let listing = listing_override.unwrap_or(listing_default && !spa_fallback);
    let listing_inferred = listing && listing_override.is_none();
    config
        .entry("listing")
        .or_insert_with(|| Value::Bool(listing));
    // `index` names the homepage only. A directory URL always resolves its
    // `index.html`, the file every static generator and prerenderer writes, so
    // pinning an app shell as the homepage never hides prerendered subpages.
    let index = config
        .entry("index")
        .or_insert_with(|| {
            inferred_index
                .clone()
                .map_or(Value::Bool(false), Value::String)
        })
        .clone();
    // A committed file wins over the fallback, as on every major static host:
    // a prerendered `about.html` answers `/about` and the app shell takes only
    // what no file claims.
    let clean_urls = config
        .get("cleanUrls")
        .and_then(Value::as_bool)
        .unwrap_or(true);
    let pages_theme = config
        .get("theme")
        .and_then(Value::as_object)
        .filter(|value| !value.is_empty())
        .cloned()
        .map(Value::Object);
    let inject = config
        .get("inject")
        .cloned()
        .filter(|value| !value.is_null());
    let meta = config.get("meta").cloned().filter(|value| !value.is_null());

    if fallback_homepage.is_none()
        && inferred_index
            .as_deref()
            .is_some_and(|value| value != "index.html")
        && index.as_str() == inferred_index.as_deref()
    {
        let selected = inferred_index.as_deref().expect("checked inferred index");
        issues.push(EffectiveIssue {
            severity: "info",
            code: "single_html_index",
            message: format!("{selected} is the root HTML file selected for this version, so it serves as the homepage: / rewrites to /{selected}."),
            path: "index",
            details: Some(json!({
                "path": selected,
                "publicFileCount": public_manifest.len(),
                "publicHtmlCount": public_html.len(),
                "rootHtmlCount": root_html.len()
            })),
        });
    }
    // Folders answer only their `index.html`, as on every major static host. A
    // custom `index` names the homepage alone, so explain how to make a
    // nested file with the same name answer its own folder URL.
    // Only a name the publisher wrote counts: an inferred homepage (the lone
    // root file, a 200-fallback shell, a root `404.html`) never renamed folder
    // indexes, and its nested namesakes lose nothing.
    if let Some(name) = declared_index
        .as_deref()
        .filter(|name| *name != "index.html")
    {
        let suffix = format!("/{name}");
        let folders = public_manifest
            .iter()
            .filter_map(|path| path.strip_suffix(&suffix))
            .filter(|folder| !public_manifest.contains(&format!("{folder}/index.html")))
            .collect::<Vec<_>>();
        if let Some(first) = folders.first() {
            issues.push(EffectiveIssue {
                severity: "warning",
                code: "custom_index_not_folder_index",
                message: format!(
                    "index \"{name}\" names only the homepage. To serve {first}/{name} at /{first}/, rename it to {first}/index.html."
                ),
                path: "index",
                details: Some(json!({
                    "index": name,
                    "folders": folders.iter().map(|folder| format!("/{folder}/")).collect::<Vec<_>>()
                })),
            });
        }
    }
    if inferred_index.is_none() && index == Value::Bool(false) && listing && !explicit_serving_shape
    {
        let (message, details) = if public_html.is_empty() {
            (
                "Spacefast generated a file page because this version has no homepage.".into(),
                json!({ "publicHtmlCount": 0, "rootHtmlCount": 0 }),
            )
        } else {
            (
                format!(
                    "Spacefast generated a file page because {} HTML files could be the homepage. Set an index to choose one.",
                    public_html.len()
                ),
                json!({ "publicHtmlCount": public_html.len(), "rootHtmlCount": root_html.len() }),
            )
        };
        issues.push(EffectiveIssue {
            severity: "info",
            code: "files_mode_inferred",
            message,
            path: "listing",
            details: Some(details),
        });
    }
    // The inferred default above never produces this pair any more, so reaching
    // here means the publisher asked for both. They still contradict each other:
    // a listing compiles a real `/` entry, and the runtime answers an exact key
    // before it ever consults the fallback — so the shell that was named as the
    // homepage silently never serves as one. Say so rather than let a homepage
    // quietly become a file browser.
    if listing && spa_fallback {
        let path = fallback
            .as_ref()
            .and_then(|value| value.get("path"))
            .and_then(Value::as_str)
            .unwrap_or_default()
            .to_string();
        issues.push(EffectiveIssue {
            severity: "warning",
            code: "listing_shadows_fallback",
            message: format!(
                "listing is on and fallback \"/{path}\" is configured, so the directory listing answers / and the fallback never serves as the homepage. Turn listing off to make /{path} the homepage, or drop the fallback to keep the file listing."
            ),
            path: "listing",
            details: Some(json!({ "fallbackPath": path })),
        });
    }

    let mut serving = json!({
        "index": index,
        "fallback": fallback,
        "cleanUrls": clean_urls,
        "listing": listing,
        "viewer": listing,
        "meta": meta,
        "pagesTheme": pages_theme,
        "inject": inject,
    });
    let mut runtime = Map::new();
    runtime.insert("index".into(), serving["index"].clone());
    runtime.insert("fallback".into(), serving["fallback"].clone());
    runtime.insert("clean_urls".into(), Value::Bool(clean_urls));
    runtime.insert("listing".into(), Value::Bool(listing));
    runtime.insert("viewer".into(), Value::Bool(listing));
    if listing_inferred {
        serving["listingInferred"] = Value::Bool(true);
        runtime.insert("listingInferred".into(), Value::Bool(true));
    }
    runtime.insert("meta".into(), serving["meta"].clone());
    if let Some(inject) = inject {
        runtime.insert("inject".into(), inject);
    }

    ResolveEffectiveOutput {
        config,
        serving,
        runtime_payload_base: Value::Object(runtime),
        issues,
        templates,
        template_issues,
    }
}

/// The ceiling on a version's own entries script: 32 entries of a few KB each.
const VERSION_PART_MAX_BYTES: usize = 128 * 1024;

pub fn build_runtime_payload(input: RuntimePayloadInput) -> Value {
    let serving = input.serving.as_object().cloned().unwrap_or_default();
    let user_inject = serving.get("inject").and_then(Value::as_object);
    let platform_inject = input
        .options
        .get("platformInject")
        .and_then(Value::as_object);
    let mut inject = Map::new();
    for key in ["head", "bodyStart", "bodyEnd", "noscript"] {
        let values = user_inject
            .and_then(|source| source.get(key))
            .and_then(Value::as_array)
            .into_iter()
            .flatten()
            .chain(
                platform_inject
                    .and_then(|source| source.get(key))
                    .and_then(Value::as_array)
                    .into_iter()
                    .flatten(),
            )
            .cloned()
            .collect::<Vec<_>>();
        if !values.is_empty() {
            inject.insert(key.into(), Value::Array(values));
        }
    }

    let mut payload = Map::new();
    for (source, target) in [
        ("index", "index"),
        ("fallback", "fallback"),
        ("cleanUrls", "clean_urls"),
        ("listing", "listing"),
        ("viewer", "viewer"),
        ("meta", "meta"),
    ] {
        payload.insert(
            target.into(),
            serving.get(source).cloned().unwrap_or(Value::Null),
        );
    }
    if serving.get("listingInferred").and_then(Value::as_bool) == Some(true) {
        payload.insert("listingInferred".into(), Value::Bool(true));
    }
    if !inject.is_empty() {
        payload.insert("inject".into(), Value::Object(inject));
    }
    if let Some(generate) = input.options.get("platformMeta").and_then(Value::as_bool) {
        payload.insert("platform_meta".into(), Value::Bool(generate));
    }
    if input
        .options
        .get("platformInjection")
        .and_then(Value::as_bool)
        == Some(false)
    {
        payload.insert("platform_injection".into(), Value::Bool(false));
    }
    if input
        .options
        .get("runtimeSdkLoader")
        .and_then(Value::as_bool)
        == Some(true)
    {
        payload.insert("sdk_loader_runtime".into(), Value::Bool(true));
    }
    // The version's own Tag Manager entries (its `sf.jsonc` `tags`), compiled
    // at finalize into one script that hands them to the tag runtime as data
    // (runtime.sdk.version-part.v1). Stored in the version's root, so it lives
    // and is collected with the version.
    if let Some(part) = input
        .options
        .get("versionPart")
        .and_then(Value::as_str)
        .filter(|part| !part.is_empty() && part.len() <= VERSION_PART_MAX_BYTES)
    {
        payload.insert("entries".into(), Value::String(part.into()));
    }
    if let Some(sdk) = input.options.get("spacefastSdk").and_then(Value::as_object) {
        let mut lowered = Map::new();
        if let Some(value) = trimmed(sdk.get("castApiBase")) {
            let normalized = value.trim_end_matches('/');
            if !normalized.is_empty() {
                lowered.insert("cast_api_base".into(), Value::String(normalized.into()));
            }
        }
        if let Some(value) = trimmed(sdk.get("castWsUrl")) {
            lowered.insert("cast_ws_url".into(), Value::String(value.into()));
        }
        if let Some(value) = trimmed(sdk.get("castResourceKey")) {
            lowered.insert("cast_resource_key".into(), Value::String(value.into()));
        }
        if let Some(value) = sdk.get("publishedComments").and_then(Value::as_bool) {
            lowered.insert("published_comments".into(), Value::Bool(value));
        }
        if !lowered.is_empty() {
            payload.insert("spacefast_sdk".into(), Value::Object(lowered));
        }
    }
    if let Some(page_pointers) = input
        .options
        .get("pagePointers")
        .filter(|value| !value.is_null())
    {
        payload.insert("pages".into(), page_pointers.clone());
    } else {
        let pages_theme = if input.options.contains_key("pagesThemeOverride") {
            input.options.get("pagesThemeOverride")
        } else {
            serving.get("pagesTheme")
        }
        .filter(|value| !value.is_null());
        let theme_vars = input
            .options
            .get("pagesThemeVars")
            .and_then(Value::as_str)
            .filter(|value| !value.is_empty());
        let white_label = input
            .options
            .get("pagesWhiteLabel")
            .and_then(Value::as_bool)
            == Some(true);
        if pages_theme.is_some() || theme_vars.is_some() || white_label {
            let mut pages = Map::new();
            if let Some(theme) = pages_theme {
                pages.insert("theme".into(), theme.clone());
            }
            if let Some(vars) = theme_vars {
                pages.insert("theme_vars".into(), Value::String(vars.into()));
            }
            if white_label {
                pages.insert("white_label".into(), Value::Bool(true));
            }
            payload.insert("pages".into(), Value::Object(pages));
        }
    }
    Value::Object(payload)
}

fn trimmed(value: Option<&Value>) -> Option<&str> {
    value
        .and_then(Value::as_str)
        .map(str::trim)
        .filter(|value| !value.is_empty())
}

fn resolve_templates(
    entries: &[String],
    manifest: &BTreeSet<String>,
) -> (Vec<String>, Vec<EffectiveIssue>) {
    let mut templates = Vec::new();
    let mut issues = Vec::new();
    for entry in entries {
        let canonical = match normalize_version_path(entry) {
            Some(path) => path,
            None => {
                issues.push(EffectiveIssue {
                    severity: "error",
                    code: "config_invalid",
                    message: format!("templates entry {entry:?} is not a valid path."),
                    path: "templates",
                    details: None,
                });
                continue;
            }
        };
        if let Some((code, message)) = static_path_violation(&canonical) {
            issues.push(EffectiveIssue {
                severity: "error",
                code,
                message: format!("templates entry {canonical:?}: {message}"),
                path: "templates",
                details: None,
            });
            continue;
        }
        if !manifest.contains(&canonical) {
            issues.push(EffectiveIssue {
                severity: "warning",
                code: "template_not_in_version",
                message: format!("templates entry {canonical:?} is not a committed file in this version and was skipped."),
                path: "templates",
                details: Some(json!({ "path": canonical })),
            });
            continue;
        }
        templates.push(canonical);
    }
    (templates, issues)
}

fn normalize_version_path(input: &str) -> Option<String> {
    let normalized = input
        .replace('\\', "/")
        .trim_start_matches('/')
        .nfc()
        .collect::<String>();
    let mut segments = Vec::new();
    for segment in normalized.split('/') {
        if segment.is_empty() || segment == "." {
            continue;
        }
        if segment == ".." {
            return None;
        }
        segments.push(segment);
    }
    (!segments.is_empty()).then(|| segments.join("/"))
}

fn static_path_violation(path: &str) -> Option<(&'static str, &'static str)> {
    if path.len() > 1024 {
        return Some((
            "path_too_long",
            "File paths support up to 1024 bytes in canonical form.",
        ));
    }
    let lower = path.to_ascii_lowercase();
    let segments = path.split('/').collect::<Vec<_>>();
    if segments
        .iter()
        .any(|segment| segment.ends_with('.') || segment.ends_with(' '))
    {
        return Some(("invalid_file_path", "File path is invalid."));
    }
    let basename = segments.last().expect("normalized path has a segment");
    if [".htaccess", ".user.ini", "spacefast.config.ts"]
        .contains(&basename.to_ascii_lowercase().as_str())
    {
        return Some((
            "static_control_file_not_supported",
            "Static deploys cannot upload execution-control files.",
        ));
    }
    if segments.iter().any(|segment| {
        let segment = segment.to_ascii_lowercase();
        segment.starts_with("__spacefast") || segment.starts_with("__stattic")
    }) || [
        ".spacefast/storage",
        ".spacefast/engine",
        ".stattic/storage",
        ".stattic/engine",
    ]
    .iter()
    .any(|prefix| lower == *prefix || lower.starts_with(&format!("{prefix}/")))
        || [
            ".well-known/spacefast-runtime",
            ".well-known/stattic-runtime",
        ]
        .contains(&lower.as_str())
    {
        return Some((
            "static_runtime_control_path_not_supported",
            "Static deploys cannot upload runtime control paths.",
        ));
    }
    None
}

fn normalize_fallback(value: Option<&Value>) -> Option<Value> {
    match value {
        Some(Value::String(path)) => Some(json!({
            "path": path.trim_start_matches('/'),
            "status": 200,
        })),
        Some(Value::Object(value)) => {
            let path = value.get("path")?.as_str()?.trim_start_matches('/');
            let status = if value.get("status").and_then(Value::as_u64) == Some(404) {
                404
            } else {
                200
            };
            Some(json!({ "path": path, "status": status }))
        }
        _ => None,
    }
}

/// Where a build that ships a client-side router left its shell, so routes
/// with no file reach it with 200: Surge's and SvelteKit's `200.html`,
/// TanStack Start's `_shell.html`, else a root `index.html` beside a bundler's
/// output with no root `404.html` (Cloudflare Pages' rule). A bundler signs its
/// output: a framework directory, or a content-hashed script directly under
/// `assets/` or under `static/js/`, so a multi-page site keeps its real 404s.
/// Committed files still win, so prerendered pages beside the shell keep their
/// own URLs.
fn infer_spa_fallback(public_manifest: &BTreeSet<String>) -> Option<(&'static str, &'static str)> {
    if public_manifest.contains("200.html") {
        return Some(("200.html", "200.html"));
    }
    if public_manifest.contains("_shell.html") {
        return Some(("_shell.html", "_shell.html"));
    }
    let bundled = public_manifest.iter().any(|path| {
        // Vite writes hashed chunks to a flat `assets/`, CRA to `static/js/`. A
        // nested `assets/js/main.js` or an unhashed `assets/app.js` is how
        // hand-written and generator-built multi-page sites lay out scripts.
        let hashed_script = (path.ends_with(".js") || path.ends_with(".mjs"))
            && (path
                .strip_prefix("assets/")
                .is_some_and(|rest| !rest.contains('/'))
                || path.starts_with("static/js/"))
            && (has_rollup_chunk_hash(path)
                || carries_hex_digest(path.rsplit('/').next().unwrap_or_default()));
        hashed_script
            || path.starts_with("_app/")
            || path.starts_with("_next/static/")
            || path.starts_with("_nuxt/")
            || path == "asset-manifest.json"
    });
    (bundled && public_manifest.contains("index.html") && !public_manifest.contains("404.html"))
        .then_some(("index.html", "app_shell"))
}

/// The 8-character hash bundlers put after a separator: Vite and Rollup's
/// base64url `index-k9x_2qzb.js`, esbuild's `chunk-ABCD1234.js`, Parcel's
/// `index.1a2b3c4d.js`. Longer webpack digests are hex and checked apart.
/// A tail that reads as words (`home-Carousel`, `app-v2-final`, `my-Slider01`)
/// is how people name scripts by hand, so it does not count. That rejects
/// well under 0.5% of real hashes, so a build rarely flips between publishes.
fn has_rollup_chunk_hash(path: &str) -> bool {
    let name = path.rsplit('/').next().unwrap_or_default();
    let stem = name
        .strip_suffix(".js")
        .or_else(|| name.strip_suffix(".mjs"))
        .unwrap_or(name)
        .as_bytes();
    if stem.len() < 10 {
        return false;
    }
    let (head, hash) = stem.split_at(stem.len() - 8);
    matches!(head.last(), Some(b'-' | b'.'))
        && hash
            .iter()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'_' | b'-'))
        && !hash.split(|byte| *byte == b'-').all(reads_as_word)
}

/// `final`, `Carousel`, `Slider01`, `v2`, `2024`: a lowercase or capitalized
/// word with optional trailing digits, or a number.
fn reads_as_word(piece: &[u8]) -> bool {
    let letters = piece
        .iter()
        .take_while(|byte| byte.is_ascii_alphabetic())
        .count();
    let (word, digits) = piece.split_at(letters);
    digits.iter().all(u8::is_ascii_digit)
        && (word.is_empty() && !digits.is_empty()
            || word.first().is_some_and(u8::is_ascii_alphabetic)
                && word[1..].iter().all(u8::is_ascii_lowercase))
}

fn has_explicit_serving_shape(config: &Map<String, Value>) -> bool {
    config.contains_key("index") || config.contains_key("listing")
}

fn html_path(path: &str) -> bool {
    !path.is_empty() && {
        let lower = path.to_ascii_lowercase();
        lower.ends_with(".html") || lower.ends_with(".htm")
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn artifact_paths_reject_executable_project_configuration() {
        assert_eq!(
            super::static_path_violation("nested/SPACEFAST.CONFIG.TS"),
            Some((
                "static_control_file_not_supported",
                "Static deploys cannot upload execution-control files."
            )),
        );
    }

    #[test]
    fn rollup_chunk_hashes_without_an_uppercase_letter_still_count() {
        for name in [
            "assets/index-k9x_2qzb.js",
            "assets/index-a1b2c3d4.js",
            "assets/index-BuPq_-1x.js",
            "assets/vendor-zzzz9zzz.mjs",
        ] {
            assert!(has_rollup_chunk_hash(name), "{name}");
        }
        for name in [
            "assets/app-register.js",
            "assets/home-Carousel.js",
            "assets/app-v2-final.js",
            "assets/my-Slider01.js",
            "assets/main.js",
            "assets/jquery-3.7.1.min.js",
            "assets/index-12.js",
            "assets/index-abcdefgh.css",
        ] {
            assert!(!has_rollup_chunk_hash(name), "{name}");
        }
    }

    #[test]
    fn infers_single_html_and_builds_wire_payload() {
        let output = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: vec!["landing.html".into()],
            file_config: None,
            overlay: None,
            template_entries: Vec::new(),
            has_worker: false,
        });
        assert_eq!(output.serving["index"], "landing.html");
        assert_eq!(output.runtime_payload_base["clean_urls"], true);
        assert_eq!(output.issues[0].code, "single_html_index");
    }

    #[test]
    fn runtime_payload_preserves_compiled_page_pointers() {
        let page_pointers = json!({
            "routes": {
                "/": {
                    "pages": {
                        "not-found": "page-not-found"
                    },
                    "index": "page-index"
                }
            },
            "previews": {
                "index.html": "preview-index"
            }
        });
        let output = build_runtime_payload(RuntimePayloadInput {
            serving: json!({
                "index": "index.html",
                "fallback": null,
                "cleanUrls": true,
                "listing": false,
                "viewer": false,
                "meta": null
            }),
            options: Map::from_iter([("pagePointers".into(), page_pointers.clone())]),
        });
        assert_eq!(output["pages"], page_pointers);
    }

    #[test]
    fn the_version_part_reaches_the_payload_within_its_ceiling() {
        let payload = |part: &str| {
            build_runtime_payload(RuntimePayloadInput {
                serving: json!({ "index": "index.html", "fallback": null, "cleanUrls": true,
                    "listing": false, "viewer": false, "meta": null }),
                options: Map::from_iter([("versionPart".into(), json!(part))]),
            })
        };
        assert_eq!(payload("x=1;")["entries"], json!("x=1;"));
        assert!(payload("").get("entries").is_none());
        assert!(payload(&"x".repeat(VERSION_PART_MAX_BYTES + 1))
            .get("entries")
            .is_none());
    }

    /// Traffic rules are overlay-writable config like the rest: the dashboard
    /// layer replaces the file's `firewall` outright rather than merging into
    /// it, and a key the overlay is silent about keeps the file's value.
    #[test]
    fn the_overlay_replaces_a_traffic_rules_key_it_declares() {
        let firewall = |path: &str| json!([{ "action": "block", "match": { "path": path } }]);
        let cache =
            json!({ "bypass": [{ "match": { "query": { "preview": { "op": "exists" } } } }] });
        let output = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: vec!["index.html".into()],
            file_config: Some(Map::from_iter([
                ("firewall".into(), firewall("/wp-login.php*")),
                ("cache".into(), cache.clone()),
            ])),
            overlay: Some(Map::from_iter([("firewall".into(), firewall("/admin/*"))])),
            template_entries: Vec::new(),
            has_worker: false,
        });
        assert_eq!(output.config.get("firewall"), Some(&firewall("/admin/*")));
        assert_eq!(output.config.get("cache"), Some(&cache));
    }

    /// The rule sections are ordered and first-match-wins, so the overlay
    /// cannot replace them the way it replaces `firewall`: a dashboard rule
    /// has to run AHEAD of the committed ones, and the committed ones have to
    /// survive underneath. Each key merges on its own, and a section only one
    /// layer declares is that layer's list.
    #[test]
    fn the_overlay_prepends_its_rule_lists_ahead_of_the_file_rules() {
        let redirect = |source: &str| json!({ "source": source, "destination": "/new" });
        let rewrite = |source: &str| json!({ "source": source, "destination": "/app.html" });
        let header =
            |source: &str| json!({ "source": source, "headers": [{ "key": "X-A", "value": "1" }] });
        let output = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: vec!["index.html".into()],
            file_config: Some(Map::from_iter([
                ("redirects".into(), json!([redirect("/file")])),
                ("headers".into(), json!([header("/file")])),
            ])),
            overlay: Some(Map::from_iter([
                ("redirects".into(), json!([redirect("/overlay")])),
                ("rewrites".into(), json!([rewrite("/overlay")])),
            ])),
            template_entries: Vec::new(),
            has_worker: false,
        });
        assert_eq!(
            output.config.get("redirects"),
            Some(&json!([redirect("/overlay"), redirect("/file")]))
        );
        assert_eq!(
            output.config.get("rewrites"),
            Some(&json!([rewrite("/overlay")]))
        );
        assert_eq!(
            output.config.get("headers"),
            Some(&json!([header("/file")]))
        );
    }

    /// Connector roles merge per role: the overlay replaces the one role it
    /// names, removes a role it sets to null, adds a role the file lacks, and
    /// leaves every other committed role alone.
    #[test]
    fn the_overlay_merges_connector_roles_one_role_at_a_time() {
        let role = |connector: &str| json!({ "connector": connector, "tools": "*" });
        let output = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: vec!["index.html".into()],
            file_config: Some(Map::from_iter([(
                "connectors".into(),
                json!({ "issues": role("github"), "board": role("linear"), "kept": role("notion") }),
            )])),
            overlay: Some(Map::from_iter([(
                "connectors".into(),
                json!({ "issues": role("gitlab"), "board": null, "added": role("slack") }),
            )])),
            template_entries: Vec::new(),
            has_worker: false,
        });
        assert_eq!(
            output.config.get("connectors"),
            Some(
                &json!({ "issues": role("gitlab"), "kept": role("notion"), "added": role("slack") })
            )
        );
        let overlay_only = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: vec!["index.html".into()],
            file_config: None,
            overlay: Some(Map::from_iter([(
                "connectors".into(),
                json!({ "gone": null, "added": role("slack") }),
            )])),
            template_entries: Vec::new(),
            has_worker: false,
        });
        assert_eq!(
            overlay_only.config.get("connectors"),
            Some(&json!({ "added": role("slack") }))
        );
        // Each layer is under the cap; together they are over it.
        let roles = |prefix: &str| {
            Value::Object(Map::from_iter(
                (0..20).map(|index| (format!("{prefix}{index}"), role("github"))),
            ))
        };
        let over_cap = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: vec!["index.html".into()],
            file_config: Some(Map::from_iter([("connectors".into(), roles("file"))])),
            overlay: Some(Map::from_iter([("connectors".into(), roles("set"))])),
            template_entries: Vec::new(),
            has_worker: false,
        });
        assert_eq!(over_cap.config.get("connectors"), None);
        assert!(over_cap
            .issues
            .iter()
            .any(|issue| issue.severity == "error" && issue.path == "connectors"));
    }

    #[test]
    fn clean_urls_default_on_behind_an_spa_fallback() {
        let resolve = |extra: Option<(&str, Value)>| {
            let mut file_config =
                Map::from_iter([("fallback".into(), Value::String("/index.html".into()))]);
            if let Some((key, value)) = extra {
                file_config.insert(key.into(), value);
            }
            resolve_effective_config(ResolveEffectiveInput {
                manifest_paths: vec!["index.html".into()],
                file_config: Some(file_config),
                overlay: None,
                template_entries: Vec::new(),
                has_worker: false,
            })
        };
        assert_eq!(resolve(None).serving["cleanUrls"], true);
        assert_eq!(
            resolve(Some(("cleanUrls", Value::Bool(false)))).serving["cleanUrls"],
            false
        );
    }

    /// A custom `index` names only the homepage, so a folder holding that name
    /// and no `index.html` is called out instead of silently losing its page.
    #[test]
    fn a_custom_index_warns_about_folders_it_no_longer_serves() {
        let output = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: vec![
                "home.htm".into(),
                "docs/home.htm".into(),
                "guide/home.htm".into(),
                "guide/index.html".into(),
            ],
            file_config: Some(Map::from_iter([(
                "index".into(),
                Value::String("home.htm".into()),
            )])),
            overlay: None,
            template_entries: Vec::new(),
            has_worker: false,
        });
        let warning = output
            .issues
            .iter()
            .find(|issue| issue.code == "custom_index_not_folder_index")
            .expect("custom index warning");
        assert_eq!(warning.severity, "warning");
        assert_eq!(
            warning.details,
            Some(json!({ "index": "home.htm", "folders": ["/docs/"] }))
        );
    }

    /// An inferred homepage never renamed folder indexes, so nested files that
    /// share its name are not reported as lost pages.
    #[test]
    fn an_inferred_index_does_not_warn_about_same_named_folder_files() {
        let output = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: vec!["404.html".into(), "docs/404.html".into()],
            file_config: None,
            overlay: None,
            template_entries: Vec::new(),
            has_worker: false,
        });
        assert_eq!(output.serving["index"], "404.html");
        assert!(output
            .issues
            .iter()
            .all(|issue| issue.code != "custom_index_not_folder_index"));
    }

    /// A build that ships a client-side router gets its shell as the 200
    /// fallback with no config, whichever publish path it took. Each row is
    /// one signal or one veto.
    #[test]
    fn a_client_side_app_infers_its_spa_fallback() {
        let resolve = |paths: &[&str], file_config: Option<Value>, has_worker: bool| {
            resolve_effective_config(ResolveEffectiveInput {
                manifest_paths: paths.iter().map(|path| (*path).to_string()).collect(),
                file_config: file_config.and_then(|value| value.as_object().cloned()),
                overlay: None,
                template_entries: Vec::new(),
                has_worker,
            })
        };
        let vite = ["index.html", "about.html", "assets/index-DiwrgTda.js"];
        for (label, paths, config, worker, expected) in [
            (
                "200.html wins over index.html",
                &["index.html", "200.html", "404.html", "_nuxt/a.js"][..],
                None,
                false,
                Some(("200.html", "200.html")),
            ),
            (
                "_shell.html",
                &["_shell.html", "sign-in/index.html"][..],
                None,
                false,
                Some(("_shell.html", "_shell.html")),
            ),
            (
                "index.html beside a bundle, prerendered pages too",
                &vite[..],
                None,
                false,
                Some(("index.html", "app_shell")),
            ),
            (
                "a root 404.html means routes can miss",
                &["index.html", "404.html", "_next/static/a.js"][..],
                None,
                false,
                None,
            ),
            (
                "scripts nested under assets/ are not a bundle",
                &["index.html", "generic.html", "assets/js/main.js"][..],
                None,
                false,
                None,
            ),
            (
                "no bundle is a plain site",
                &["index.html", "about.html", "style.css"][..],
                None,
                false,
                None,
            ),
            (
                "a worker keeps unmatched routes",
                &vite[..],
                None,
                true,
                None,
            ),
            (
                "fallback false opts out",
                &vite[..],
                Some(json!({ "fallback": false })),
                false,
                None,
            ),
            (
                "files mode opts out",
                &vite[..],
                Some(json!({ "listing": true })),
                false,
                None,
            ),
        ] {
            let output = resolve(paths, config, worker);
            let inferred = output
                .issues
                .iter()
                .find(|issue| issue.code == "spa_fallback_inferred");
            match expected {
                Some((path, signal)) => {
                    assert_eq!(
                        output.serving["fallback"],
                        json!({ "path": path, "status": 200 }),
                        "{label}"
                    );
                    assert_eq!(
                        inferred.and_then(|issue| issue.details.clone()),
                        Some(json!({ "path": path, "signal": signal })),
                        "{label}"
                    );
                }
                None => {
                    assert_eq!(output.serving["fallback"], Value::Null, "{label}");
                    assert!(inferred.is_none(), "{label}");
                }
            }
        }
        // An explicit fallback is never second-guessed.
        let explicit = resolve(&vite, Some(json!({ "fallback": "/about.html" })), false);
        assert_eq!(
            explicit.serving["fallback"],
            json!({ "path": "about.html", "status": 200 })
        );
        // A saved settings fallback this version does not ship is stale: it
        // warns and inference decides. The same path in sf.jsonc still fails.
        let with_overlay = |file_config: Option<Value>| {
            resolve_effective_config(ResolveEffectiveInput {
                manifest_paths: vite.iter().map(|path| (*path).to_string()).collect(),
                file_config: file_config.and_then(|value| value.as_object().cloned()),
                overlay: json!({ "fallback": "/_shell.html" }).as_object().cloned(),
                template_entries: Vec::new(),
                has_worker: false,
            })
        };
        let stale = with_overlay(None);
        let codes = |output: &ResolveEffectiveOutput| {
            output
                .issues
                .iter()
                .map(|issue| (issue.severity, issue.code))
                .collect::<Vec<_>>()
        };
        assert!(codes(&stale).contains(&("warning", "settings_fallback_ignored")));
        assert!(!codes(&stale)
            .iter()
            .any(|(severity, _)| *severity == "error"));
        assert_eq!(
            stale.serving["fallback"],
            json!({ "path": "index.html", "status": 200 })
        );
        let declared = resolve(&vite, Some(json!({ "fallback": "/_shell.html" })), false);
        assert!(codes(&declared).contains(&("error", "config_invalid")));
    }

    /// Two root HTML files and no `index.html` leave no inferable homepage, so
    /// the version serves in files mode — UNLESS the publisher already declared
    /// one. A 200 fallback names the shell that owns `/`, and inferring a
    /// listing over it compiles a real `/` entry that shadows the shell and
    /// turns an app into a file browser. A 404 fallback is a custom not-found
    /// page, not SPA routing, so a genuine file drop that ships one still lists.
    #[test]
    fn multiple_root_html_files_without_index_use_files_mode() {
        let manifest = || {
            vec![
                "home.html".to_string(),
                "about.html".to_string(),
                "404.html".to_string(),
            ]
        };
        let resolve = |file_config: Option<Map<String, Value>>| {
            resolve_effective_config(ResolveEffectiveInput {
                manifest_paths: manifest(),
                file_config,
                overlay: None,
                template_entries: Vec::new(),
                has_worker: false,
            })
        };

        let inferred = resolve(None);
        assert_eq!(inferred.serving["index"], false);
        assert_eq!(inferred.serving["listing"], true);
        assert!(inferred
            .issues
            .iter()
            .any(|issue| issue.code == "files_mode_inferred"));

        let chosen = resolve(json!({ "index": "home.html" }).as_object().cloned());
        assert_eq!(chosen.serving["index"], "home.html");
        assert_eq!(chosen.serving["listing"], true);
        assert_eq!(chosen.serving["listingInferred"], true);

        let spa = resolve(Some(Map::from_iter([(
            "fallback".into(),
            Value::String("/home.html".into()),
        )])));
        assert_eq!(spa.serving["listing"], false);
        assert_eq!(spa.config["listing"], false);
        assert!(!spa
            .issues
            .iter()
            .any(|issue| issue.code == "files_mode_inferred"));

        let custom_not_found = resolve(Some(Map::from_iter([(
            "fallback".into(),
            json!({ "path": "/404.html", "status": 404 }),
        )])));
        assert_eq!(custom_not_found.serving["listing"], true);

        // An explicit `listing` still wins — the fallback only moves the
        // inferred default. The publisher gets a warning instead, because the
        // listing they asked for will shadow the shell at `/`.
        let explicit = resolve(Some(Map::from_iter([
            ("fallback".into(), Value::String("/home.html".into())),
            ("listing".into(), Value::Bool(true)),
        ])));
        assert_eq!(explicit.serving["listing"], true);
        let warning = explicit
            .issues
            .iter()
            .find(|issue| issue.code == "listing_shadows_fallback")
            .expect("listing/fallback contradiction is reported");
        assert_eq!(warning.severity, "warning");
    }

    #[test]
    fn private_files_do_not_change_single_public_html_inference() {
        let output = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: vec!["page.html".into(), "_headers".into(), ".hidden.html".into()],
            file_config: None,
            overlay: None,
            template_entries: Vec::new(),
            has_worker: false,
        });
        assert_eq!(output.serving["index"], "page.html");
        assert_eq!(output.serving["listing"], false);
    }

    #[test]
    fn one_root_html_with_public_assets_is_the_inferred_index() {
        let output = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: vec!["page.html".into(), "app.js".into()],
            file_config: None,
            overlay: None,
            template_entries: Vec::new(),
            has_worker: false,
        });
        assert_eq!(output.serving["index"], "page.html");
        assert_eq!(output.serving["listing"], false);
    }

    /// A Functions version is an application: its worker owns every unresolved
    /// request, `/` included, so a tree with no inferable root HTML must serve
    /// neither an index nor a directory listing. The same tree without a worker
    /// keeps files mode.
    #[test]
    fn a_functions_version_without_root_html_serves_no_index_and_no_listing() {
        let manifest = || vec!["assets/app.js".to_string(), "data/items.json".to_string()];

        let worker = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: manifest(),
            file_config: None,
            overlay: None,
            template_entries: Vec::new(),
            has_worker: true,
        });
        assert_eq!(worker.serving["index"], false);
        assert_eq!(worker.serving["listing"], false);
        assert_eq!(worker.serving["viewer"], false);
        assert_eq!(worker.config["listing"], false);
        assert!(
            !worker
                .issues
                .iter()
                .any(|issue| issue.code == "files_mode_inferred"),
            "a worker version never falls back to files mode"
        );

        let static_version = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: manifest(),
            file_config: None,
            overlay: None,
            template_entries: Vec::new(),
            has_worker: false,
        });
        assert_eq!(static_version.serving["index"], false);
        assert_eq!(static_version.serving["listing"], true);
        assert_eq!(static_version.issues[0].code, "files_mode_inferred");

        // An app shell behind a 200 fallback is a static version's homepage,
        // but a worker keeps `/` and hands the shell only to navigations.
        let shell = |has_worker| {
            resolve_effective_config(ResolveEffectiveInput {
                manifest_paths: vec!["_shell.html".into(), "about.html".into()],
                file_config: Some(Map::from_iter([(
                    "fallback".into(),
                    Value::String("/_shell.html".into()),
                )])),
                overlay: None,
                template_entries: Vec::new(),
                has_worker,
            })
            .serving["index"]
                .clone()
        };
        assert_eq!(shell(false), "_shell.html");
        assert_eq!(shell(true), false);
    }

    #[test]
    fn hidden_control_and_sidecar_paths_do_not_change_single_html_inference() {
        for companion in ["SF.JSONC", "docs/page.html.gz"] {
            let output = resolve_effective_config(ResolveEffectiveInput {
                manifest_paths: vec!["docs/page.html".into(), companion.into()],
                file_config: None,
                overlay: None,
                template_entries: Vec::new(),
                has_worker: false,
            });
            assert_eq!(output.serving["index"], "docs/page.html", "{companion}");
            assert_eq!(output.serving["listing"], false, "{companion}");
        }

        let uppercase_convention = resolve_effective_config(ResolveEffectiveInput {
            manifest_paths: vec!["docs/page.html".into(), "_HEADERS".into()],
            file_config: None,
            overlay: None,
            template_entries: Vec::new(),
            has_worker: false,
        });
        assert_eq!(uppercase_convention.serving["index"], false);
        assert_eq!(uppercase_convention.serving["listing"], true);
    }
}
