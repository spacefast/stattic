//! Validation and normalization for the current Spacefast config schema.

use super::access::normalized_public_patterns;
use super::diagnostics::{diagnostic, DiagnosticSeverity, PrepareDiagnostic};
use super::jsonc::parse as parse_jsonc;
use super::traffic_rules::js_len;
use crate::protocol::{
    CONFIG_ACCESS_PUBLIC_PATTERN_LIMIT, CONFIG_ACCESS_RESOURCE_PATTERN_INPUT_MAX_BYTES,
    CONFIG_BUILD_TIMEOUT_MAX_SECONDS, CONFIG_BUILD_TIMEOUT_MIN_SECONDS, CONFIG_FALLBACK_STATUS_MAX,
    CONFIG_FALLBACK_STATUS_MIN, CONFIG_FILE_MAX_BYTES, CONFIG_INJECT_SNIPPET_LIMIT,
    CONFIG_INJECT_SNIPPET_MAX_BYTES, CONFIG_META_DESCRIPTION_MAX_CHARS,
    CONFIG_META_IMAGE_MAX_CHARS, CONFIG_META_TITLE_MAX_CHARS, CONFIG_PAGES_COLOR_MAX_CHARS,
    CONFIG_PAGES_FONT_FAMILY_MAX_CHARS, CONFIG_PAGES_LOGO_MAX_CHARS, CONFIG_PAGES_NAME_MAX_CHARS,
    CONFIG_SPACE_NAME_MAX_CHARS, CONFIG_SUPERPOWERS_INTEGRATION_ID_MAX_CHARS,
    CONFIG_SUPERPOWERS_OVERRIDE_LIMIT, CONFIG_SUPERPOWERS_OVERRIDE_REASON_MAX_CHARS,
    CONFIG_SUPERPOWERS_TAG_ID_MAX_CHARS, CONFIG_SUPERPOWERS_TAG_NAME_MAX_CHARS,
    CONFIG_TEMPLATE_LIMIT,
};
use regex::Regex;
use serde_json::{json, Map, Value};
use std::sync::OnceLock;

const KNOWN_CONFIG_KEYS: &[&str] = &[
    "$schema",
    "access",
    // Control-plane-only analytics settings, starting with the author's
    // analytics profile. Passed through verbatim like `system`: the control
    // plane validates it in TypeScript at finalize, and the serving engine
    // never reads it.
    "analytics",
    // Inline SpacePress application config declared in `spacefast.config.ts`
    // (or evaluated into `sf.jsonc`). Accepted here without unknown-key
    // diagnostics; the SpacePress compiler owns its schema.
    "app",
    "build",
    "cache",
    "cleanUrls",
    // The behavior date this config was written against. Recorded on the
    // version at finalize; a config that names none is pinned to the day it
    // was published.
    "compatibilityDate",
    // Connector roles the Space's pages call. Validated here so a bad role
    // blocks the publish with a diagnostic; the control plane freezes them.
    "connectors",
    "crons",
    "fallback",
    "firewall",
    // Routing rules in the same grammar the `_redirects` / `_headers` files
    // use. They pass through this lane untouched: the strict v1 compiler
    // validates them and the routing compiler merges them behind the files.
    "headers",
    "index",
    "inject",
    "listing",
    "markdownNegotiation",
    "meta",
    "name",
    "placement",
    // Control-plane-only public identity (title, description, icon, accent,
    // preview image). Passed through verbatim like `system`: the control
    // plane validates it in TypeScript and freezes it on the version; the
    // serving engine never reads it.
    "public",
    "redirects",
    "rewrites",
    "runtime",
    "security",
    "sell",
    "space",
    "spaceBar",
    "superpowers",
    // Control-plane-only system-space manifest. Recognized here so it is not
    // stripped as an unknown key, then passed through verbatim: the control
    // plane parses and validates it in TypeScript (it never rides the Rust
    // effective-config lane the serving engine reads).
    "system",
    "templates",
    "theme",
];

const RUNTIME_KINDS: &[&str] = &["zero", "functions"];

// Replaced by the `runtime` declaration; never silently ignored like other
// unknown keys, because it is the one key whose loss changes what gets served.
const REMOVED_FUNCTIONS_KEY: &str = "functions";

/// Other platforms' routing vocabulary. We have one matcher grammar; naming it
/// three more ways would be three more things to keep in sync.
const ROUTING_CONFIG_KEYS: &[&str] = &["proxies", "proxy", "routes"];

/// A version's own Tag Manager entries; see `parse_config`.
const FILE_TAGS_KEY: &str = "tags";

pub fn parse_config(
    raw: &str,
    path: &str,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) -> Option<Value> {
    if raw.len() > CONFIG_FILE_MAX_BYTES {
        let mut item = diagnostic(
            DiagnosticSeverity::Error,
            "config_file_too_large",
            format!("{path} supports up to {CONFIG_FILE_MAX_BYTES} bytes."),
            Some(path.into()),
        );
        item.details.insert("size".into(), Value::from(raw.len()));
        item.details
            .insert("limit".into(), Value::from(CONFIG_FILE_MAX_BYTES));
        diagnostics.push(item);
        return None;
    }
    let parsed = match parse_jsonc(raw) {
        Ok(value) => value,
        Err(error) => {
            diagnostics.push(diagnostic(
                DiagnosticSeverity::Error,
                "config_invalid",
                format!("{path} is not valid JSONC: {error}"),
                Some(path.into()),
            ));
            return None;
        }
    };
    let Value::Object(mut object) = parsed else {
        diagnostics.push(diagnostic(
            DiagnosticSeverity::Error,
            "config_invalid",
            format!("{path} must contain a JSON object."),
            Some(path.into()),
        ));
        return None;
    };

    let mut keys = object.keys().cloned().collect::<Vec<_>>();
    keys.sort();
    for key in keys {
        if KNOWN_CONFIG_KEYS.contains(&key.as_str()) {
            continue;
        }
        // Tag Manager entries for this version (design 3.4) are passed through
        // for the control plane, which validates and freezes them at finalize.
        // They keep the unknown-key warning an older build wrote, word for
        // word, so a version's diagnostics are the same on every engine; the
        // control plane drops it once it serves the entries (FILE_TAGS_KEY).
        if key == FILE_TAGS_KEY {
            diagnostics.push(diagnostic(
                DiagnosticSeverity::Warning,
                "config_invalid",
                format!("Unknown {path} key \"{key}\" was ignored."),
                Some(key.clone()),
            ));
            continue;
        }
        let (severity, code, message) = if key == REMOVED_FUNCTIONS_KEY {
            // The runtime declaration replaced this key outright: warning-and-
            // strip would publish static files under a config that asked for a
            // worker, so it blocks with its own code instead.
            (
                DiagnosticSeverity::Error,
                "config_functions_key_removed",
                format!(
                    "The \"{REMOVED_FUNCTIONS_KEY}\" key was removed from {path}; declare runtime.kind \"functions\" instead."
                ),
            )
        } else if ROUTING_CONFIG_KEYS.contains(&key.as_str()) {
            (
                DiagnosticSeverity::Error,
                "config_invalid",
                format!("Routing never lives in {path}; move \"{key}\" into _redirects/_headers."),
            )
        } else {
            (
                DiagnosticSeverity::Warning,
                "config_invalid",
                format!("Unknown {path} key \"{key}\" was ignored."),
            )
        };
        diagnostics.push(diagnostic(severity, code, message, Some(key.clone())));
        object.remove(&key);
    }
    validate_config_caps(&object, diagnostics);
    validate_config_shape(&mut object, path, diagnostics);
    if diagnostics
        .iter()
        .any(|item| item.severity == DiagnosticSeverity::Error)
    {
        None
    } else {
        Some(Value::Object(object))
    }
}

fn validate_config_caps(object: &Map<String, Value>, diagnostics: &mut Vec<PrepareDiagnostic>) {
    if let Some(templates) = object.get("templates").and_then(Value::as_array) {
        if templates.len() > CONFIG_TEMPLATE_LIMIT {
            let mut item = diagnostic(
                DiagnosticSeverity::Error,
                "config_templates_over_limit",
                format!("templates supports up to {CONFIG_TEMPLATE_LIMIT} entries."),
                Some("templates".into()),
            );
            item.details
                .insert("count".into(), Value::from(templates.len()));
            item.details
                .insert("limit".into(), Value::from(CONFIG_TEMPLATE_LIMIT));
            diagnostics.push(item);
        }
    }
    if let Some(name) = object.get("name").and_then(Value::as_str) {
        // JavaScript String.length over the trimmed value, matching the stored
        // column and the shared contract's cap.
        let length = js_len(name.trim());
        if length > CONFIG_SPACE_NAME_MAX_CHARS {
            let mut item = diagnostic(
                DiagnosticSeverity::Error,
                "config_name_too_long",
                format!("name supports up to {CONFIG_SPACE_NAME_MAX_CHARS} characters."),
                Some("name".into()),
            );
            item.details.insert("length".into(), Value::from(length));
            item.details
                .insert("limit".into(), Value::from(CONFIG_SPACE_NAME_MAX_CHARS));
            diagnostics.push(item);
        }
    }
    if let Some(meta) = object.get("meta").and_then(Value::as_object) {
        for (key, limit) in [
            ("title", CONFIG_META_TITLE_MAX_CHARS),
            ("description", CONFIG_META_DESCRIPTION_MAX_CHARS),
            ("image", CONFIG_META_IMAGE_MAX_CHARS),
            ("favicon", CONFIG_META_IMAGE_MAX_CHARS),
        ] {
            if let Some(value) = meta.get(key).and_then(Value::as_str) {
                // Match JavaScript String.length used by the existing public
                // contract: Unicode scalar values outside the BMP occupy two
                // UTF-16 code units.
                let length = value.encode_utf16().count();
                if length > limit {
                    let mut item = diagnostic(
                        DiagnosticSeverity::Error,
                        "config_meta_too_long",
                        format!("meta.{key} supports up to {limit} characters."),
                        Some(format!("meta.{key}")),
                    );
                    item.details.insert("length".into(), Value::from(length));
                    item.details.insert("limit".into(), Value::from(limit));
                    diagnostics.push(item);
                }
            }
        }
    }
    let Some(inject) = object.get("inject") else {
        return;
    };
    let Some(inject) = inject.as_object() else {
        diagnostics.push(diagnostic(
            DiagnosticSeverity::Error,
            "inject_invalid",
            "inject must be an object with static-placement snippet arrays.".into(),
            Some("inject".into()),
        ));
        return;
    };
    for key in ["head", "bodyStart", "bodyEnd", "noscript"] {
        let Some(value) = inject.get(key) else {
            continue;
        };
        let Some(snippets) = value.as_array() else {
            diagnostics.push(diagnostic(
                DiagnosticSeverity::Error,
                "inject_invalid",
                format!("inject.{key} must be an array of snippet strings."),
                Some(format!("inject.{key}")),
            ));
            continue;
        };
        if snippets.len() > CONFIG_INJECT_SNIPPET_LIMIT {
            diagnostics.push(diagnostic(
                DiagnosticSeverity::Error,
                "inject_invalid",
                format!("inject.{key} supports up to {CONFIG_INJECT_SNIPPET_LIMIT} snippets."),
                Some(format!("inject.{key}")),
            ));
        }
        for (index, snippet) in snippets.iter().enumerate() {
            let Some(snippet) = snippet.as_str() else {
                diagnostics.push(diagnostic(
                    DiagnosticSeverity::Error,
                    "inject_invalid",
                    format!("inject.{key}[{index}] must be a string."),
                    Some(format!("inject.{key}.{index}")),
                ));
                continue;
            };
            if snippet.len() > CONFIG_INJECT_SNIPPET_MAX_BYTES {
                diagnostics.push(diagnostic(
                    DiagnosticSeverity::Error,
                    "inject_snippet_too_large",
                    format!(
                        "inject.{key}[{index}] supports up to {CONFIG_INJECT_SNIPPET_MAX_BYTES} bytes."
                    ),
                    Some(format!("inject.{key}.{index}")),
                ));
            }
        }
    }
}

fn validate_config_shape(
    object: &mut Map<String, Value>,
    config_path: &str,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let invalid = |diagnostics: &mut Vec<PrepareDiagnostic>, path: &str, expected: &str| {
        config_invalid(
            diagnostics,
            if path.is_empty() { config_path } else { path },
            expected,
        );
    };
    if let Some(value) = object.get("index") {
        if !(value.as_str().is_some_and(|value| !value.is_empty()) || value == &Value::Bool(false))
        {
            invalid(diagnostics, "index", "a non-empty string or false");
        }
    }
    if let Some(value) = object.get("fallback") {
        let valid = value.as_str().is_some_and(|value| !value.is_empty())
            || value == &Value::Bool(false)
            || value.as_object().is_some_and(|fallback| {
                fallback
                    .get("path")
                    .and_then(Value::as_str)
                    .is_some_and(|path| !path.is_empty())
                    && fallback
                        .get("status")
                        .and_then(nonnegative_integer)
                        .is_some_and(|status| {
                            (CONFIG_FALLBACK_STATUS_MIN..=CONFIG_FALLBACK_STATUS_MAX)
                                .contains(&status)
                        })
            });
        if !valid {
            invalid(
                diagnostics,
                "fallback",
                "a non-empty string, false, or { path, status } object",
            );
        }
    }
    if let Some(fallback) = object.get_mut("fallback").and_then(Value::as_object_mut) {
        fallback.retain(|key, _| matches!(key.as_str(), "path" | "status"));
    }
    for key in ["$schema", "space"] {
        if object.get(key).is_some_and(|value| {
            !value
                .as_str()
                .is_some_and(|value| key == "$schema" || !value.is_empty())
        }) {
            invalid(diagnostics, key, "a string");
        }
    }
    for key in ["cleanUrls", "listing", "markdownNegotiation"] {
        validate_optional_bool(object, key, key, diagnostics);
    }
    if let Some(value) = object.get("spaceBar") {
        let valid = value.is_boolean()
            || value
                .as_str()
                .is_some_and(|mode| matches!(mode, "off" | "previews" | "everywhere"));
        if !valid {
            invalid(
                diagnostics,
                "spaceBar",
                r#"a boolean or one of "off", "previews", "everywhere""#,
            );
        }
    }
    if let Some(values) = object.get("templates") {
        if !values.as_array().is_some_and(|values| {
            values
                .iter()
                .all(|value| value.as_str().is_some_and(|value| !value.is_empty()))
        }) {
            invalid(diagnostics, "templates", "an array of non-empty strings");
        }
    }
    if let Some(meta) = object.get_mut("meta") {
        if let Some(meta) = meta.as_object_mut() {
            meta.retain(|key, _| {
                matches!(
                    key.as_str(),
                    "title" | "description" | "image" | "favicon" | "generate"
                )
            });
            validate_optional_bool(meta, "generate", "meta.generate", diagnostics);
            for key in ["title", "description", "image", "favicon"] {
                if meta.get(key).is_some_and(|value| {
                    value
                        .as_str()
                        .is_none_or(|value| key == "title" && value.is_empty())
                }) {
                    invalid(diagnostics, &format!("meta.{key}"), "a string");
                }
            }
        } else {
            invalid(diagnostics, "meta", "an object");
        }
    }
    validate_space_name(object, diagnostics);
    if object.get("compatibilityDate").is_some_and(|value| {
        value
            .as_str()
            .is_none_or(|date| !compatibility_date_pattern().is_match(date))
    }) {
        push_shape_error(diagnostics, "compatibilityDate", "a YYYY-MM-DD date");
    }
    if object.get("app").is_some_and(|value| !value.is_object()) {
        invalid(diagnostics, "app", "an object");
    }
    validate_crons_config(object, diagnostics);
    validate_traffic_rules_config(object, diagnostics);
    validate_runtime_config(object, diagnostics);
    validate_sell_config(object, diagnostics);
    validate_connectors_config(object, diagnostics);
    validate_build_config(object, diagnostics);
    validate_access_config(object, diagnostics);
    validate_placement_config(object, diagnostics);
    validate_superpowers_config(object, diagnostics);
    validate_space_theme(object, diagnostics);
    validate_public_identity(object, diagnostics);
    validate_security_config(object, diagnostics);
    if let Some(inject) = object.get_mut("inject").and_then(Value::as_object_mut) {
        inject
            .retain(|key, _| matches!(key.as_str(), "head" | "bodyStart" | "bodyEnd" | "noscript"));
    }
}

pub(crate) const CONNECTOR_ROLES_MAX: usize = 32;
const CONNECTOR_ROLE_TOOLS_MAX: usize = 200;

fn validate_security_config(object: &Map<String, Value>, diagnostics: &mut Vec<PrepareDiagnostic>) {
    let Some(security) = object.get("security") else {
        return;
    };
    let Some(security_obj) = security.as_object() else {
        config_invalid(diagnostics, "security", "an object");
        return;
    };
    let Some(secrets) = security_obj.get("secrets") else {
        return;
    };
    let Some(secrets_obj) = secrets.as_object() else {
        config_invalid(diagnostics, "security.secrets", "an object");
        return;
    };
    let Some(allowlist) = secrets_obj.get("allowlist") else {
        return;
    };
    let Some(allowlist_obj) = allowlist.as_object() else {
        config_invalid(diagnostics, "security.secrets.allowlist", "an object");
        return;
    };
    let limit = crate::secret_scan::CONFIG_SECRET_ALLOWLIST_LIMIT;
    for key in ["fingerprints", "paths", "rules"] {
        let Some(value) = allowlist_obj.get(key) else {
            continue;
        };
        let Some(items) = value.as_array() else {
            config_invalid(
                diagnostics,
                &format!("security.secrets.allowlist.{key}"),
                "an array of non-empty strings",
            );
            continue;
        };
        if items.len() > limit {
            diagnostics.push(diagnostic(
                DiagnosticSeverity::Error,
                "config_invalid",
                format!("security.secrets.allowlist.{key} supports up to {limit} entries."),
                Some(format!("security.secrets.allowlist.{key}")),
            ));
            continue;
        }
        if !items
            .iter()
            .all(|v| v.as_str().is_some_and(|s| !s.trim().is_empty()))
        {
            config_invalid(
                diagnostics,
                &format!("security.secrets.allowlist.{key}"),
                "an array of non-empty strings",
            );
        }
    }
    if let Some(entries) = allowlist_obj.get("entries") {
        let Some(list) = entries.as_array() else {
            config_invalid(
                diagnostics,
                "security.secrets.allowlist.entries",
                "an array of allowlist entry objects",
            );
            return;
        };
        if list.len() > limit {
            diagnostics.push(diagnostic(
                DiagnosticSeverity::Error,
                "config_invalid",
                format!("security.secrets.allowlist.entries supports up to {limit} entries."),
                Some("security.secrets.allowlist.entries".into()),
            ));
            return;
        }
        for (idx, entry) in list.iter().enumerate() {
            let Some(obj) = entry.as_object() else {
                config_invalid(
                    diagnostics,
                    &format!("security.secrets.allowlist.entries.{idx}"),
                    "an object with path, ruleId, or fingerprint",
                );
                continue;
            };
            let has_field = ["path", "ruleId", "fingerprint"].iter().any(|field| {
                obj.get(*field)
                    .and_then(Value::as_str)
                    .is_some_and(|s| !s.trim().is_empty())
            });
            let valid_fields = obj.iter().all(|(field, value)| {
                matches!(field.as_str(), "path" | "ruleId" | "fingerprint")
                    && value.as_str().is_some_and(|s| !s.trim().is_empty())
            });
            if !has_field || !valid_fields {
                config_invalid(
                    diagnostics,
                    &format!("security.secrets.allowlist.entries.{idx}"),
                    "an object with at least one non-empty string among path, ruleId, fingerprint",
                );
            }
        }
    }
}

/// Connector roles, keyed by role name. Mirrors `connectorRoleEntrySchema` in
/// packages/common/src/contracts/connector-roles.ts. Blocking: a role that
/// cannot be frozen would publish a page whose data calls never resolve.
fn validate_connectors_config(
    object: &Map<String, Value>,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let Some(value) = object.get("connectors") else {
        return;
    };
    let Some(roles) = value.as_object() else {
        config_invalid(diagnostics, "connectors", "an object of connector roles");
        return;
    };
    if roles.len() > CONNECTOR_ROLES_MAX {
        diagnostics.push(diagnostic(
            DiagnosticSeverity::Error,
            "config_invalid",
            format!("connectors supports up to {CONNECTOR_ROLES_MAX} roles."),
            Some("connectors".into()),
        ));
    }
    static ROLE: OnceLock<Regex> = OnceLock::new();
    static CACHE: OnceLock<Regex> = OnceLock::new();
    let role_pattern =
        ROLE.get_or_init(|| Regex::new("^[a-z][a-zA-Z0-9]*$").expect("role regex compiles"));
    let cache_pattern =
        CACHE.get_or_init(|| Regex::new("^(0|[0-9]+(s|m))$").expect("cache regex compiles"));
    for (name, entry) in roles {
        let path = format!("connectors.{name}");
        if name.len() > 64 || !role_pattern.is_match(name) {
            config_invalid(
                diagnostics,
                &path,
                "a role name in camelCase that starts with a lowercase letter",
            );
        }
        let Some(entry) = entry.as_object() else {
            config_invalid(diagnostics, &path, "an object");
            continue;
        };
        for key in entry.keys() {
            if !matches!(
                key.as_str(),
                "connector" | "as" | "tools" | "args" | "cache"
            ) {
                config_invalid(
                    diagnostics,
                    &format!("{path}.{key}"),
                    "one of connector, as, tools, args, cache",
                );
            }
        }
        if !entry
            .get("connector")
            .and_then(Value::as_str)
            .is_some_and(|slug| {
                (1..=128).contains(&js_len(slug))
                    && slug.starts_with(|c: char| c.is_ascii_lowercase() || c.is_ascii_digit())
                    && slug
                        .chars()
                        .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '-')
            })
        {
            config_invalid(
                diagnostics,
                &format!("{path}.connector"),
                "a connector slug",
            );
        }
        if entry
            .get("as")
            .is_some_and(|kind| !matches!(kind.as_str(), Some("team" | "personal" | "visitor")))
        {
            config_invalid(
                diagnostics,
                &format!("{path}.as"),
                "\"team\", \"personal\", or \"visitor\"",
            );
        }
        let tools_valid = match entry.get("tools") {
            Some(Value::String(all)) => all == "*",
            Some(Value::Array(tools)) => {
                (1..=CONNECTOR_ROLE_TOOLS_MAX).contains(&tools.len())
                    && tools.iter().all(|tool| {
                        tool.as_str()
                            .is_some_and(|tool| (1..=512).contains(&js_len(tool)))
                    })
            }
            _ => false,
        };
        if !tools_valid {
            config_invalid(
                diagnostics,
                &format!("{path}.tools"),
                &format!("\"*\" or a list of 1 to {CONNECTOR_ROLE_TOOLS_MAX} tool names"),
            );
        }
        if let Some(args) = entry.get("args") {
            let valid = args.as_object().is_some_and(|tools| {
                tools.iter().all(|(tool, pinned)| {
                    (1..=512).contains(&js_len(tool))
                        && pinned.as_object().is_some_and(|values| {
                            values.keys().all(|key| (1..=256).contains(&js_len(key)))
                        })
                })
            });
            if !valid {
                config_invalid(
                    diagnostics,
                    &format!("{path}.args"),
                    "an object of tool name to pinned argument values, with names of 1 to 512 and argument names of 1 to 256 characters",
                );
            }
        }
        if entry.get("cache").is_some_and(|cache| {
            !cache
                .as_str()
                .is_some_and(|cache| cache_pattern.is_match(cache))
        }) {
            config_invalid(
                diagnostics,
                &format!("{path}.cache"),
                "a duration such as \"30s\" or \"5m\", or \"0\"",
            );
        }
    }
}

/// Sell is file-owned and control-plane-only. Reject an invalid declaration rather than stripping it.
pub(super) fn validate_sell_config(
    object: &Map<String, Value>,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let Some(sell) = object.get("sell") else {
        return;
    };
    let Some(sell) = sell.as_object() else {
        config_invalid(diagnostics, "sell", "an object");
        return;
    };
    if sell
        .keys()
        .any(|key| !matches!(key.as_str(), "mode" | "products"))
    {
        config_invalid(
            diagnostics,
            "sell",
            "an object containing only mode and products",
        );
    }
    if let Some(mode) = sell.get("mode") {
        if !matches!(mode.as_str(), Some("test" | "live")) {
            config_invalid(diagnostics, "sell.mode", "test or live");
        }
    }
    let valid_path = sell
        .get("products")
        .and_then(Value::as_str)
        .is_some_and(|path| {
            !path.is_empty()
                && js_len(path) <= 1024
                && !path.starts_with('/')
                && !path.contains('\\')
                && !path.contains('\0')
                && path
                    .strip_prefix("./")
                    .unwrap_or(path)
                    .split('/')
                    .all(|segment| !matches!(segment, "" | "." | ".." | "public"))
        });
    if !valid_path {
        config_invalid(
            diagnostics,
            "sell.products",
            "a relative project path outside public directories, without traversal",
        );
    }
}

/// File-owned space display name. The cap itself is reported by
/// `validate_config_caps` with the stable `config_name_too_long` code; this
/// only rejects shapes that can never name a space and stores the trimmed
/// value so the compiled config carries exactly what gets stamped.
fn validate_space_name(object: &mut Map<String, Value>, diagnostics: &mut Vec<PrepareDiagnostic>) {
    let Some(value) = object.get_mut("name") else {
        return;
    };
    let Some(raw) = value.as_str() else {
        push_shape_error(diagnostics, "name", "a non-empty string");
        return;
    };
    let trimmed = raw.trim();
    if trimmed.is_empty() {
        push_shape_error(diagnostics, "name", "a non-empty string");
        return;
    }
    *value = Value::String(trimmed.into());
}

/// Scheduled requests against this version's own paths. Blocking on purpose:
/// a cron that cannot be compiled would publish a version whose declared
/// schedule silently never runs.
fn validate_crons_config(
    object: &mut Map<String, Value>,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let Some(value) = object.get("crons") else {
        return;
    };
    for issue in super::crons::validate(value).1 {
        let path = match issue.location() {
            Some((index, field)) => format!("crons.{index}.{field}"),
            None => "crons".to_string(),
        };
        let severity = if issue.is_error() {
            DiagnosticSeverity::Error
        } else {
            DiagnosticSeverity::Warning
        };
        diagnostics.push(diagnostic(
            severity,
            issue.code(),
            issue.message(),
            Some(path),
        ));
    }
}

/// Requests to block, challenge, or serve past the cache. Blocking on purpose,
/// for the same reason crons are: publishing a version whose declared firewall
/// rule silently never fires is worse than refusing the publish.
fn validate_traffic_rules_config(
    object: &Map<String, Value>,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    for issue in super::traffic_rules::validate(object) {
        let path = issue.dotted_path();
        diagnostics.push(diagnostic(
            DiagnosticSeverity::Error,
            issue.code,
            issue.message,
            Some(path),
        ));
    }
}

/// The one runtime declaration. Blocking on purpose: once a version's config
/// declares a runtime, publishing static files under it would be a silent lie,
/// so an unusable declaration fails the publish instead of degrading.
fn validate_runtime_config(
    object: &mut Map<String, Value>,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let Some(value) = object.get_mut("runtime") else {
        return;
    };
    let Some(runtime) = value.as_object_mut() else {
        diagnostics.push(diagnostic(
            DiagnosticSeverity::Error,
            "config_runtime_invalid_kind",
            "runtime must be an object declaring a kind of \"zero\" or \"functions\".".into(),
            Some("runtime".into()),
        ));
        return;
    };
    let declared = runtime.get("kind").and_then(Value::as_str);
    let Some(kind) = declared
        .filter(|kind| RUNTIME_KINDS.contains(kind))
        .map(str::to_owned)
    else {
        let mut item = diagnostic(
            DiagnosticSeverity::Error,
            "config_runtime_invalid_kind",
            "runtime.kind must be \"zero\" or \"functions\".".into(),
            Some("runtime.kind".into()),
        );
        if let Some(declared) = declared {
            item.details.insert("kind".into(), Value::from(declared));
        }
        diagnostics.push(item);
        return;
    };

    if kind == "zero" {
        crate::legacy_zero::normalize_runtime(runtime, diagnostics);
        return;
    }

    retain_runtime_keys(
        runtime,
        &["kind", "entry", "compatibilityDate"],
        diagnostics,
    );
    // Functions keeps zero-config detection: `entry` is optional, but naming one
    // that cannot be a module is an error rather than a silent static publish.
    if runtime
        .get("entry")
        .is_some_and(|value| value.as_str().is_none_or(|entry| entry.trim().is_empty()))
    {
        diagnostics.push(diagnostic(
            DiagnosticSeverity::Error,
            "config_runtime_entry_missing",
            "runtime.entry must name a module when present; omit it to detect the worker instead."
                .into(),
            Some("runtime.entry".into()),
        ));
    }
    if runtime.get("compatibilityDate").is_some_and(|value| {
        value
            .as_str()
            .is_none_or(|date| !compatibility_date_pattern().is_match(date))
    }) {
        push_shape_error(
            diagnostics,
            "runtime.compatibilityDate",
            "a YYYY-MM-DD date",
        );
    }
}

fn validate_access_config(
    object: &mut Map<String, Value>,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let Some(access) = object.get_mut("access") else {
        return;
    };
    match normalized_public_patterns(access) {
        Ok(patterns) => {
            *access = json!({ "public": patterns });
        }
        Err((path, message)) => diagnostics.push(diagnostic(
            DiagnosticSeverity::Error,
            "config_invalid",
            message,
            Some(path),
        )),
    }
}

fn validate_build_config(
    object: &mut Map<String, Value>,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let Some(build) = object.get_mut("build") else {
        return;
    };
    let Some(build) = build.as_object_mut() else {
        push_shape_error(diagnostics, "build", "an object");
        return;
    };
    const STRING_KEYS: [&str; 8] = [
        "rootDirectory",
        "installDirectory",
        "installCommand",
        "buildCommand",
        "outputDirectory",
        "ignoredBuildCommand",
        "frameworkPreset",
        "platformPreset",
    ];
    const EXTRA_KEYS: [&str; 2] = ["allowUnsupportedPlatformFeatures", "timeoutSeconds"];
    for key in build
        .keys()
        .filter(|key| !STRING_KEYS.contains(&key.as_str()) && !EXTRA_KEYS.contains(&key.as_str()))
        .cloned()
        .collect::<Vec<_>>()
    {
        push_shape_error(
            diagnostics,
            &format!("build.{key}"),
            "a supported build setting",
        );
    }
    for key in STRING_KEYS {
        if build.get(key).is_some_and(|value| {
            value != &Value::Null && value.as_str().is_none_or(|value| value.trim().is_empty())
        }) {
            push_shape_error(
                diagnostics,
                &format!("build.{key}"),
                "a non-empty string or null",
            );
        }
        if let Some(value) = build
            .get(key)
            .and_then(Value::as_str)
            .map(|value| value.trim().to_string())
        {
            build.insert(key.into(), Value::String(value));
        }
    }
    validate_optional_bool(
        build,
        "allowUnsupportedPlatformFeatures",
        "build.allowUnsupportedPlatformFeatures",
        diagnostics,
    );
    if build.get("timeoutSeconds").is_some_and(|value| {
        !nonnegative_integer(value).is_some_and(|value| {
            (CONFIG_BUILD_TIMEOUT_MIN_SECONDS..=CONFIG_BUILD_TIMEOUT_MAX_SECONDS).contains(&value)
        })
    }) {
        push_shape_error(
            diagnostics,
            "build.timeoutSeconds",
            "an integer from 60 to 7200",
        );
    }
}

fn validate_placement_config(
    object: &mut Map<String, Value>,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let Some(placement) = object.get_mut("placement") else {
        return;
    };
    let Some(placement) = placement.as_object_mut() else {
        push_shape_error(diagnostics, "placement", "an object");
        return;
    };
    for key in placement
        .keys()
        .filter(|key| !matches!(key.as_str(), "burstable" | "edge"))
        .cloned()
        .collect::<Vec<_>>()
    {
        push_shape_error(
            diagnostics,
            &format!("placement.{key}"),
            "a supported placement setting",
        );
    }
    validate_optional_bool(placement, "burstable", "placement.burstable", diagnostics);
    validate_optional_bool(placement, "edge", "placement.edge", diagnostics);
}

fn validate_superpowers_config(
    object: &mut Map<String, Value>,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let Some(value) = object.get_mut("superpowers") else {
        return;
    };
    let Some(superpowers) = value.as_object_mut() else {
        push_shape_error(diagnostics, "superpowers", "an object");
        return;
    };
    superpowers.retain(|key, _| {
        matches!(
            key.as_str(),
            "injection"
                | "enabled"
                | "disable_all_injection"
                | "googleAnalytics"
                | "googleTagManager"
                | "javascriptTags"
                | "tags"
        )
    });
    // The control plane reads the switch from the frozen file. A value other
    // than "on" or "off" is dropped silently, exactly as the key was before it
    // existed, so no existing file's diagnostics change.
    if superpowers
        .get("injection")
        .is_some_and(|value| !matches!(value.as_str(), Some("on" | "off")))
    {
        superpowers.remove("injection");
    }
    for key in ["enabled", "disable_all_injection"] {
        validate_optional_bool(superpowers, key, &format!("superpowers.{key}"), diagnostics);
    }
    for (key, id) in [
        ("googleAnalytics", "measurementId"),
        ("googleTagManager", "containerId"),
    ] {
        let Some(value) = superpowers.get_mut(key) else {
            continue;
        };
        let Some(integration) = value.as_object_mut() else {
            push_shape_error(diagnostics, &format!("superpowers.{key}"), "an object");
            continue;
        };
        integration.retain(|field, _| field == "enabled" || field == id);
        validate_optional_bool(
            integration,
            "enabled",
            &format!("superpowers.{key}.enabled"),
            diagnostics,
        );
        trim_optional_string(
            integration,
            id,
            CONFIG_SUPERPOWERS_INTEGRATION_ID_MAX_CHARS,
            false,
            &format!("superpowers.{key}.{id}"),
            diagnostics,
        );
    }

    if let Some(value) = superpowers.get_mut("javascriptTags") {
        let Some(tags) = value.as_array_mut() else {
            push_shape_error(diagnostics, "superpowers.javascriptTags", "an array");
            return;
        };
        if tags.len() > CONFIG_INJECT_SNIPPET_LIMIT {
            push_shape_error(
                diagnostics,
                "superpowers.javascriptTags",
                "at most 16 entries",
            );
        }
        for (index, value) in tags.iter_mut().enumerate() {
            let path = format!("superpowers.javascriptTags.{index}");
            let Some(tag) = value.as_object_mut() else {
                push_shape_error(diagnostics, &path, "an object");
                continue;
            };
            tag.retain(|key, _| matches!(key.as_str(), "id" | "name" | "enabled" | "code"));
            trim_optional_string(
                tag,
                "id",
                CONFIG_SUPERPOWERS_TAG_ID_MAX_CHARS,
                false,
                &format!("{path}.id"),
                diagnostics,
            );
            trim_optional_string(
                tag,
                "name",
                CONFIG_SUPERPOWERS_TAG_NAME_MAX_CHARS,
                false,
                &format!("{path}.name"),
                diagnostics,
            );
            validate_optional_bool(tag, "enabled", &format!("{path}.enabled"), diagnostics);
            if tag
                .get("code")
                .and_then(Value::as_str)
                .is_none_or(|value| js_len(value) > CONFIG_INJECT_SNIPPET_MAX_BYTES)
            {
                push_shape_error(
                    diagnostics,
                    &format!("{path}.code"),
                    "a string up to 8192 bytes",
                );
            }
        }
    }

    let Some(value) = superpowers.get_mut("tags") else {
        return;
    };
    let Some(tags) = value.as_object_mut() else {
        push_shape_error(diagnostics, "superpowers.tags", "an object");
        return;
    };
    tags.retain(|key, _| matches!(key.as_str(), "inheritance" | "requireReview"));
    validate_optional_bool(
        tags,
        "requireReview",
        "superpowers.tags.requireReview",
        diagnostics,
    );
    let Some(value) = tags.get_mut("inheritance") else {
        return;
    };
    let Some(inheritance) = value.as_object_mut() else {
        push_shape_error(diagnostics, "superpowers.tags.inheritance", "an object");
        return;
    };
    inheritance.retain(|key, _| matches!(key.as_str(), "inherited" | "overrides"));
    validate_optional_bool(
        inheritance,
        "inherited",
        "superpowers.tags.inheritance.inherited",
        diagnostics,
    );
    let Some(value) = inheritance.get_mut("overrides") else {
        return;
    };
    let Some(overrides) = value.as_array_mut() else {
        push_shape_error(
            diagnostics,
            "superpowers.tags.inheritance.overrides",
            "an array",
        );
        return;
    };
    if overrides.len() > CONFIG_SUPERPOWERS_OVERRIDE_LIMIT {
        push_shape_error(
            diagnostics,
            "superpowers.tags.inheritance.overrides",
            "at most 128 entries",
        );
    }
    for (index, value) in overrides.iter_mut().enumerate() {
        let path = format!("superpowers.tags.inheritance.overrides.{index}");
        let Some(override_value) = value.as_object_mut() else {
            push_shape_error(diagnostics, &path, "an object");
            continue;
        };
        override_value.retain(|key, _| matches!(key.as_str(), "tagId" | "disabled" | "reason"));
        trim_required_string(
            override_value,
            "tagId",
            usize::MAX,
            &format!("{path}.tagId"),
            diagnostics,
        );
        if !override_value.contains_key("disabled") {
            override_value.insert("disabled".into(), Value::Bool(false));
        } else if !override_value["disabled"].is_boolean() {
            push_shape_error(diagnostics, &format!("{path}.disabled"), "a boolean");
        }
        if override_value
            .get("reason")
            .is_some_and(|value| !value.is_null())
        {
            trim_optional_string(
                override_value,
                "reason",
                CONFIG_SUPERPOWERS_OVERRIDE_REASON_MAX_CHARS,
                false,
                &format!("{path}.reason"),
                diagnostics,
            );
        }
    }
}

fn trim_optional_string(
    object: &mut Map<String, Value>,
    key: &str,
    limit: usize,
    require_nonempty: bool,
    path: &str,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let Some(value) = object.get(key) else {
        return;
    };
    let Some(raw) = value.as_str() else {
        push_shape_error(diagnostics, path, "a string");
        return;
    };
    let trimmed = raw.trim();
    if js_len(trimmed) > limit || (require_nonempty && trimmed.is_empty()) {
        push_shape_error(diagnostics, path, "a valid bounded string");
    } else {
        object.insert(key.into(), Value::String(trimmed.into()));
    }
}

fn trim_required_string(
    object: &mut Map<String, Value>,
    key: &str,
    limit: usize,
    path: &str,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    if !object.contains_key(key) {
        push_shape_error(diagnostics, path, "a non-empty string");
        return;
    }
    trim_optional_string(object, key, limit, true, path, diagnostics);
}

fn validate_space_theme(object: &mut Map<String, Value>, diagnostics: &mut Vec<PrepareDiagnostic>) {
    let Some(value) = object.get_mut("theme") else {
        return;
    };
    let Some(theme) = value.as_object_mut() else {
        push_shape_error(diagnostics, "theme", "an object");
        return;
    };
    theme.retain(|key, _| {
        matches!(
            key.as_str(),
            "accent" | "background" | "logo" | "name" | "font" | "hideSpacefastBranding"
        )
    });
    for key in ["accent", "background"] {
        if let Some(value) = theme.get_mut(key) {
            let Some(raw) = value.as_str() else {
                push_shape_error(diagnostics, &format!("theme.{key}"), "a CSS color string");
                continue;
            };
            let trimmed = raw.trim();
            if js_len(trimmed) > CONFIG_PAGES_COLOR_MAX_CHARS
                || !pages_color_pattern().is_match(trimmed)
            {
                push_shape_error(diagnostics, &format!("theme.{key}"), "a safe CSS color");
            } else {
                *value = Value::String(trimmed.into());
            }
        }
    }
    if let Some(value) = theme.get_mut("logo") {
        let Some(raw) = value.as_str() else {
            push_shape_error(
                diagnostics,
                "theme.logo",
                "an https URL or root-relative path",
            );
            return;
        };
        let trimmed = raw.trim();
        if js_len(trimmed) > CONFIG_PAGES_LOGO_MAX_CHARS || !pages_logo_pattern().is_match(trimmed)
        {
            push_shape_error(
                diagnostics,
                "theme.logo",
                "an https URL or root-relative path",
            );
        } else {
            *value = Value::String(trimmed.into());
        }
    }
    validate_trimmed_page_theme_string(
        theme,
        "name",
        CONFIG_PAGES_NAME_MAX_CHARS,
        pages_name_pattern(),
        diagnostics,
    );
    validate_trimmed_page_theme_string(
        theme,
        "font",
        CONFIG_PAGES_FONT_FAMILY_MAX_CHARS,
        pages_font_pattern(),
        diagnostics,
    );
    validate_optional_bool(
        theme,
        "hideSpacefastBranding",
        "theme.hideSpacefastBranding",
        diagnostics,
    );
}

/// The Space's public identity (`public`), for the control plane to freeze at
/// finalize. Mirrors `spacePublicIdentitySchema` in
/// packages/common/src/contracts/space-config.ts. A field that would fail
/// there is a `config_invalid` diagnostic at its own path (as `theme.logo`
/// is), and is dropped, so the control plane never meets a value it would
/// refuse. Unknown fields are dropped.
pub(super) fn validate_public_identity(
    object: &mut Map<String, Value>,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let Some(value) = object.get_mut("public") else {
        return;
    };
    let Some(public) = value.as_object_mut() else {
        push_shape_error(diagnostics, "public", "an object");
        object.remove("public");
        return;
    };
    public.retain(|key, _| {
        matches!(
            key.as_str(),
            "title" | "description" | "icon" | "accent" | "ogImage" | "hideOnPrivateLinks"
        )
    });
    let mut text = |key: &str, limit: usize, allow_empty: bool, expected: &str| {
        let Some(value) = public.get(key) else {
            return;
        };
        let trimmed = value.as_str().map(str::trim);
        match trimmed {
            Some(trimmed) if js_len(trimmed) <= limit && (allow_empty || !trimmed.is_empty()) => {
                let trimmed = trimmed.to_string();
                public.insert(key.into(), Value::String(trimmed));
            }
            _ => {
                push_shape_error(diagnostics, &format!("public.{key}"), expected);
                public.remove(key);
            }
        }
    };
    text(
        "title",
        CONFIG_META_TITLE_MAX_CHARS,
        false,
        "a non-empty string",
    );
    text(
        "description",
        CONFIG_META_DESCRIPTION_MAX_CHARS,
        true,
        "a string",
    );
    for (key, limit) in [
        ("icon", CONFIG_PAGES_LOGO_MAX_CHARS),
        ("ogImage", CONFIG_META_IMAGE_MAX_CHARS),
    ] {
        let Some(value) = public.get(key) else {
            continue;
        };
        match value.as_str().map(str::trim) {
            Some(trimmed) if js_len(trimmed) <= limit && pages_logo_pattern().is_match(trimmed) => {
                let trimmed = trimmed.to_string();
                public.insert(key.into(), Value::String(trimmed));
            }
            _ => {
                push_shape_error(
                    diagnostics,
                    &format!("public.{key}"),
                    "an https URL or root-relative path",
                );
                public.remove(key);
            }
        }
    }
    if let Some(value) = public.get("accent") {
        match value.as_str().map(str::trim) {
            Some(trimmed)
                if js_len(trimmed) <= CONFIG_PAGES_COLOR_MAX_CHARS
                    && pages_color_pattern().is_match(trimmed) =>
            {
                let trimmed = trimmed.to_string();
                public.insert("accent".into(), Value::String(trimmed));
            }
            _ => {
                push_shape_error(diagnostics, "public.accent", "a safe CSS color");
                public.remove("accent");
            }
        }
    }
    if public
        .get("hideOnPrivateLinks")
        .is_some_and(|value| !value.is_boolean())
    {
        push_shape_error(diagnostics, "public.hideOnPrivateLinks", "a boolean");
        public.remove("hideOnPrivateLinks");
    }
}

fn validate_trimmed_page_theme_string(
    theme: &mut Map<String, Value>,
    key: &str,
    limit: usize,
    pattern: &Regex,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let Some(value) = theme.get_mut(key) else {
        return;
    };
    let Some(raw) = value.as_str() else {
        push_shape_error(diagnostics, &format!("theme.{key}"), "a string");
        return;
    };
    let trimmed = raw.trim();
    if trimmed.is_empty() || js_len(trimmed) > limit || !pattern.is_match(trimmed) {
        push_shape_error(
            diagnostics,
            &format!("theme.{key}"),
            "a safe display string",
        );
    } else {
        *value = Value::String(trimmed.into());
    }
}

const PAGES_COLOR_PATTERN: &str = r"^(?:#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})|rgba?\([0-9.,\s%/]{1,64}\)|hsla?\([0-9.,\s%deg/]{1,64}\)|[a-zA-Z]{3,30})$";
const PAGES_LOGO_PATTERN: &str = r#"^(?:https://[^\s\"'<>\\]+|/[^\s\"'<>\\]*)$"#;
const PAGES_FONT_PATTERN: &str = r#"^[A-Za-z0-9 ,'\"-]+$"#;
// ASCII digits only: the `regex` crate's `\d` matches any Unicode digit, which
// the TS schemas (and every date parser) would refuse.
const COMPATIBILITY_DATE_PATTERN: &str = r"^[0-9]{4}-[0-9]{2}-[0-9]{2}$";

fn pages_color_pattern() -> &'static Regex {
    static PATTERN: OnceLock<Regex> = OnceLock::new();
    PATTERN.get_or_init(|| Regex::new(PAGES_COLOR_PATTERN).expect("pages color regex compiles"))
}

fn pages_logo_pattern() -> &'static Regex {
    static PATTERN: OnceLock<Regex> = OnceLock::new();
    PATTERN.get_or_init(|| Regex::new(PAGES_LOGO_PATTERN).expect("pages logo regex compiles"))
}

fn pages_name_pattern() -> &'static Regex {
    static PATTERN: OnceLock<Regex> = OnceLock::new();
    PATTERN.get_or_init(|| Regex::new(r"(?s)^.+$").expect("pages name regex compiles"))
}

fn pages_font_pattern() -> &'static Regex {
    static PATTERN: OnceLock<Regex> = OnceLock::new();
    PATTERN.get_or_init(|| Regex::new(PAGES_FONT_PATTERN).expect("pages font regex compiles"))
}

fn compatibility_date_pattern() -> &'static Regex {
    static PATTERN: OnceLock<Regex> = OnceLock::new();
    PATTERN.get_or_init(|| {
        Regex::new(COMPATIBILITY_DATE_PATTERN).expect("compatibility date regex compiles")
    })
}

fn nonnegative_integer(value: &Value) -> Option<u64> {
    if let Some(value) = value.as_u64() {
        return Some(value);
    }
    let value = value.as_f64()?;
    (value.is_finite() && value >= 0.0 && value.fract() == 0.0 && value <= u64::MAX as f64)
        .then_some(value as u64)
}

/// Public editor schema emitted through the generated routing protocol.
/// Validation still runs through `parse_config`; this artifact only describes
/// that Rust-owned contract for autocomplete and OpenAPI consumers.
pub fn public_json_schema() -> Value {
    let closed_object = |properties: Value| {
        json!({
            "type": "object",
            "properties": properties,
            "additionalProperties": false
        })
    };
    let nullable_build_string = || {
        json!({
            "oneOf": [
                { "type": "string", "pattern": "\\S" },
                { "type": "null" }
            ]
        })
    };
    let integration = |id: &str| {
        closed_object(json!({
            "enabled": { "type": "boolean" },
            (id): {
                "type": "string",
                "maxLength": CONFIG_SUPERPOWERS_INTEGRATION_ID_MAX_CHARS
            }
        }))
    };
    let superpowers = closed_object(json!({
        "injection": { "type": "string", "enum": ["on", "off"] },
        "enabled": { "type": "boolean" },
        "disable_all_injection": { "type": "boolean" },
        "googleAnalytics": integration("measurementId"),
        "googleTagManager": integration("containerId"),
        "javascriptTags": {
            "type": "array",
            "maxItems": CONFIG_INJECT_SNIPPET_LIMIT,
            "items": {
                "type": "object",
                "required": ["code"],
                "properties": {
                    "id": {
                        "type": "string",
                        "maxLength": CONFIG_SUPERPOWERS_TAG_ID_MAX_CHARS
                    },
                    "name": {
                        "type": "string",
                        "maxLength": CONFIG_SUPERPOWERS_TAG_NAME_MAX_CHARS
                    },
                    "enabled": { "type": "boolean" },
                    "code": {
                        "type": "string",
                        "maxLength": CONFIG_INJECT_SNIPPET_MAX_BYTES
                    }
                },
                "additionalProperties": false
            }
        },
        "tags": closed_object(json!({
            "inheritance": closed_object(json!({
                "inherited": { "type": "boolean" },
                "overrides": {
                    "type": "array",
                    "maxItems": CONFIG_SUPERPOWERS_OVERRIDE_LIMIT,
                    "items": {
                        "type": "object",
                        "required": ["tagId"],
                        "properties": {
                            "tagId": { "type": "string", "minLength": 1 },
                            "disabled": { "type": "boolean" },
                            "reason": {
                                "oneOf": [
                                    {
                                        "type": "string",
                                        "maxLength": CONFIG_SUPERPOWERS_OVERRIDE_REASON_MAX_CHARS
                                    },
                                    { "type": "null" }
                                ]
                            }
                        },
                        "additionalProperties": false
                    }
                }
            })),
            "requireReview": { "type": "boolean" }
        }))
    }));

    let theme = closed_object(json!({
        "accent": {
            "type": "string",
            "maxLength": CONFIG_PAGES_COLOR_MAX_CHARS,
            "pattern": PAGES_COLOR_PATTERN
        },
        "background": {
            "type": "string",
            "maxLength": CONFIG_PAGES_COLOR_MAX_CHARS,
            "pattern": PAGES_COLOR_PATTERN
        },
        "logo": {
            "type": "string",
            "maxLength": CONFIG_PAGES_LOGO_MAX_CHARS,
            "pattern": PAGES_LOGO_PATTERN
        },
        "name": {
            "type": "string",
            "minLength": 1,
            "maxLength": CONFIG_PAGES_NAME_MAX_CHARS
        },
        "font": {
            "type": "string",
            "minLength": 1,
            "maxLength": CONFIG_PAGES_FONT_FAMILY_MAX_CHARS,
            "pattern": PAGES_FONT_PATTERN
        },
        "hideSpacefastBranding": { "type": "boolean" }
    }));

    let build = closed_object(json!({
        "rootDirectory": nullable_build_string(),
        "installDirectory": nullable_build_string(),
        "installCommand": nullable_build_string(),
        "buildCommand": nullable_build_string(),
        "outputDirectory": nullable_build_string(),
        "ignoredBuildCommand": nullable_build_string(),
        "frameworkPreset": nullable_build_string(),
        "platformPreset": nullable_build_string(),
        "allowUnsupportedPlatformFeatures": { "type": "boolean" },
        "timeoutSeconds": {
            "type": "integer",
            "minimum": CONFIG_BUILD_TIMEOUT_MIN_SECONDS,
            "maximum": CONFIG_BUILD_TIMEOUT_MAX_SECONDS
        }
    }));

    let placement = closed_object(json!({
        "burstable": { "type": "boolean" },
        "edge": { "type": "boolean" }
    }));

    // Runtime is a documented public key, not a hidden one: the published docs
    // teach `sf.jsonc#runtime`, so editors and agents get it too.
    let runtime = json!({
        "oneOf": [
            crate::legacy_zero::runtime_schema(),
            {
                "type": "object",
                "required": ["kind"],
                "properties": {
                    "kind": { "const": "functions" },
                    "entry": { "type": "string", "minLength": 1 },
                    "compatibilityDate": { "type": "string", "pattern": COMPATIBILITY_DATE_PATTERN }
                },
                "additionalProperties": false
            }
        ]
    });

    // Scheduled requests. Documented like `runtime`: the published docs teach
    // `sf.jsonc#crons`, so editors and agents complete it too. The fragment
    // lives next to its validator in `config::crons`.
    let crons = super::crons::json_schema();

    super::traffic_rules::extend_json_schema(json!({
        "$schema": "http://json-schema.org/draft-07/schema#",
        "$id": "https://spacefast.com/schemas/sf.json",
        "title": "Spacefast space configuration (sf.jsonc)",
        "type": "object",
        "properties": {
            "$schema": { "type": "string" },
            "space": { "type": "string", "minLength": 1 },
            "name": {
                "type": "string",
                "minLength": 1,
                "maxLength": CONFIG_SPACE_NAME_MAX_CHARS
            },
            "runtime": runtime,
            "compatibilityDate": {
                "type": "string",
                "pattern": COMPATIBILITY_DATE_PATTERN,
                "description": "The date this config was written against (YYYY-MM-DD). Each version records it; a config without one is pinned to its publish date."
            },
            "access": {
                "anyOf": [
                    {
                        "const": "public",
                        "description": "Shorthand for { \"public\": [\"/**\"] }: the whole live space is public."
                    },
                    {
                        "type": "object",
                        "required": ["public"],
                        "properties": {
                            "public": {
                                "type": "array",
                                "maxItems": CONFIG_ACCESS_PUBLIC_PATTERN_LIMIT,
                                "items": { "type": "string", "minLength": 1, "maxLength": CONFIG_ACCESS_RESOURCE_PATTERN_INPUT_MAX_BYTES + 1 }
                            }
                        },
                        "additionalProperties": false
                    }
                ]
            },
            "index": { "oneOf": [{ "type": "string", "minLength": 1 }, { "const": false }] },
            "fallback": {
                "oneOf": [
                    { "type": "string", "minLength": 1 },
                    {
                        "type": "object",
                        "required": ["path", "status"],
                        "properties": {
                            "path": { "type": "string", "minLength": 1 },
                            "status": {
                                "type": "integer",
                                "minimum": CONFIG_FALLBACK_STATUS_MIN,
                                "maximum": CONFIG_FALLBACK_STATUS_MAX
                            }
                        },
                        "additionalProperties": false
                    }
                ]
            },
            "cleanUrls": { "type": "boolean" },
            "listing": { "type": "boolean" },
            "markdownNegotiation": { "type": "boolean" },
            "spaceBar": {
                "oneOf": [
                    { "type": "boolean" },
                    { "type": "string", "enum": ["off", "previews", "everywhere"] }
                ]
            },
            "meta": {
                "type": "object",
                "properties": {
                    "title": { "type": "string", "minLength": 1, "maxLength": CONFIG_META_TITLE_MAX_CHARS },
                    "description": { "type": "string", "maxLength": CONFIG_META_DESCRIPTION_MAX_CHARS },
                    "image": { "type": "string", "maxLength": CONFIG_META_IMAGE_MAX_CHARS },
                    "favicon": { "type": "string", "maxLength": CONFIG_META_IMAGE_MAX_CHARS },
                    "generate": {
                        "type": "boolean",
                        "description": "Set to false to omit automatically generated metadata on uploaded HTML pages."
                    }
                },
                "additionalProperties": false
            },
            "templates": {
                "type": "array",
                "maxItems": CONFIG_TEMPLATE_LIMIT,
                "items": { "type": "string", "minLength": 1 }
            },
            "crons": crons,
            "system": super::system::json_schema(),
            "sell": sell_json_schema(),
            "app": {
                "type": "object",
                "description": "Inline SpacePress application configuration."
            },
            "superpowers": superpowers,
            "theme": theme,
            "build": build,
            "placement": placement
        },
        "additionalProperties": true
    }))
}

/// Generated TypeScript structures for the normalized config returned by the
/// Rust ABI. These are declarations only; no TypeScript parser or validator is
/// generated alongside them.
pub const TYPESCRIPT_CONFIG_TYPES: &str = r#"
export type SpaceTheme = {
  accent?: string;
  background?: string;
  logo?: string;
  name?: string;
  font?: string;
  hideSpacefastBranding?: boolean;
};

export type SpaceBuildSettings = {
  rootDirectory?: string | null;
  installDirectory?: string | null;
  installCommand?: string | null;
  buildCommand?: string | null;
  outputDirectory?: string | null;
  ignoredBuildCommand?: string | null;
  frameworkPreset?: string | null;
  platformPreset?: string | null;
  allowUnsupportedPlatformFeatures?: boolean;
  timeoutSeconds?: number;
};

export type SpacePlacementConfig = {
  burstable?: boolean;
  edge?: boolean;
};

export type SpaceConfig = {
  index?: string | false;
  fallback?: string | { path: string; status: number };
  cleanUrls?: boolean;
  listing?: boolean;
  spaceBar?: boolean | "off" | "previews" | "everywhere";
  meta?: { title?: string; description?: string; image?: string; favicon?: string };
  superpowers?: {
    injection?: "on" | "off";
    enabled?: boolean;
    disable_all_injection?: boolean;
    googleAnalytics?: { enabled?: boolean; measurementId?: string };
    googleTagManager?: { enabled?: boolean; containerId?: string };
    javascriptTags?: Array<{ id?: string; name?: string; enabled?: boolean; code: string }>;
    tags?: {
      inheritance?: {
        inherited?: boolean;
        overrides?: Array<{ tagId: string; disabled?: boolean; reason?: string | null }>;
      };
      requireReview?: boolean;
    };
  };
  templates?: string[];
  theme?: SpaceTheme;
  build?: SpaceBuildSettings;
  placement?: SpacePlacementConfig;
  markdownNegotiation?: boolean;
  inject?: { head?: string[]; bodyStart?: string[]; bodyEnd?: string[]; noscript?: string[] };
};

export type SpaceRuntimeZeroConfig = {
  kind: "zero";
  server: string;
  client: string;
};

export type SpaceRuntimeFunctionsConfig = {
  kind: "functions";
  entry?: string;
  compatibilityDate?: string;
};

export type SpaceRuntimeConfig = SpaceRuntimeZeroConfig | SpaceRuntimeFunctionsConfig;

export type SpaceConfigJsonValue =
  | string
  | number
  | boolean
  | null
  | SpaceConfigJsonObject
  | SpaceConfigJsonValue[];

export type SpaceConfigJsonObject = {
  [key: string]: SpaceConfigJsonValue;
};

export type SpaceConfigFile = SpaceConfig & {
  $schema?: string;
  space?: string;
  name?: string;
  compatibilityDate?: string;
  app?: SpaceConfigJsonObject;
  runtime?: SpaceRuntimeConfig;
  sell?: { mode?: "test" | "live"; products: string };
  access?: { public: string[] };
};
"#;

/// Strips everything a runtime kind does not declare, warning per key the way
/// top-level unknown keys warn: a `database` or `fetch` left over from when
/// capabilities were config would otherwise vanish without a word.
pub(crate) fn retain_runtime_keys(
    runtime: &mut Map<String, Value>,
    known: &[&str],
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    let mut unknown: Vec<String> = runtime
        .keys()
        .filter(|key| !known.contains(&key.as_str()))
        .cloned()
        .collect();
    unknown.sort();
    for key in unknown {
        diagnostics.push(diagnostic(
            DiagnosticSeverity::Warning,
            "config_invalid",
            format!("Unknown runtime key \"{key}\" was ignored."),
            Some(format!("runtime.{key}")),
        ));
        runtime.remove(&key);
    }
}

fn validate_optional_bool(
    object: &Map<String, Value>,
    key: &str,
    path: &str,
    diagnostics: &mut Vec<PrepareDiagnostic>,
) {
    if object.get(key).is_some_and(|value| !value.is_boolean()) {
        push_shape_error(diagnostics, path, "a boolean");
    }
}

fn push_shape_error(diagnostics: &mut Vec<PrepareDiagnostic>, path: &str, expected: &str) {
    diagnostics.push(diagnostic(
        DiagnosticSeverity::Error,
        "config_invalid",
        format!("Expected {expected}"),
        Some(path.into()),
    ));
}

pub(super) fn sell_json_schema() -> Value {
    json!({
        "type": "object",
        "properties": {
            "mode": { "type": "string", "enum": ["test", "live"], "default": "test" },
            "products": { "type": "string", "minLength": 1, "maxLength": 1024 }
        },
        "required": ["products"],
        "additionalProperties": false
    })
}

fn config_invalid(diagnostics: &mut Vec<PrepareDiagnostic>, path: &str, expected: &str) {
    diagnostics.push(diagnostic(
        DiagnosticSeverity::Error,
        "config_invalid",
        format!("Expected {expected}"),
        Some(path.to_string()),
    ));
}

#[cfg(test)]
mod tests {
    use super::DiagnosticSeverity;
    use super::{parse_config, public_json_schema};
    use crate::protocol::{
        CONFIG_ACCESS_PUBLIC_PATTERN_LIMIT, CONFIG_BUILD_TIMEOUT_MAX_SECONDS,
        CONFIG_SPACE_NAME_MAX_CHARS, CONFIG_SUPERPOWERS_OVERRIDE_LIMIT,
    };
    use serde_json::json;

    #[test]
    fn public_schema_describes_nested_config_features_and_limits() {
        let schema = public_json_schema();

        assert_eq!(
            schema.pointer("/properties/build/properties/timeoutSeconds/maximum"),
            Some(&json!(CONFIG_BUILD_TIMEOUT_MAX_SECONDS))
        );
        assert_eq!(
            schema.pointer(
                "/properties/superpowers/properties/tags/properties/inheritance/properties/overrides/maxItems"
            ),
            Some(&json!(CONFIG_SUPERPOWERS_OVERRIDE_LIMIT))
        );
        assert_eq!(
            schema.pointer("/properties/theme/properties/hideSpacefastBranding/type"),
            Some(&json!("boolean"))
        );
        assert_eq!(
            schema.pointer("/properties/theme/properties/logo/type"),
            Some(&json!("string"))
        );
        assert_eq!(
            schema.pointer("/properties/access/anyOf/0/const"),
            Some(&json!("public"))
        );
        assert_eq!(
            schema.pointer("/properties/access/anyOf/1/properties/public/maxItems"),
            Some(&json!(CONFIG_ACCESS_PUBLIC_PATTERN_LIMIT))
        );
    }

    #[test]
    fn public_schema_keeps_hidden_runtime_config_undocumented() {
        let schema = public_json_schema();
        let properties = schema["properties"]
            .as_object()
            .expect("schema properties are an object");

        assert!(!properties.contains_key("inject"));
        assert_eq!(schema["additionalProperties"], json!(true));
    }

    #[test]
    fn public_schema_documents_file_owned_name_and_runtime() {
        let schema = public_json_schema();

        assert_eq!(
            schema.pointer("/properties/name/maxLength"),
            Some(&json!(CONFIG_SPACE_NAME_MAX_CHARS))
        );
        assert_eq!(
            schema.pointer("/properties/runtime/oneOf/0/properties/kind/const"),
            Some(&json!("zero"))
        );
        assert_eq!(
            schema.pointer("/properties/runtime/oneOf/0/required"),
            Some(&json!(["kind", "server"]))
        );
        assert_eq!(
            schema.pointer("/properties/runtime/oneOf/1/properties/kind/const"),
            Some(&json!("functions"))
        );
        assert_eq!(
            schema.pointer("/properties/runtime/oneOf/1/required"),
            Some(&json!(["kind"]))
        );
    }

    #[test]
    fn superpowers_injection_is_kept_and_other_values_are_dropped_silently() {
        let mut diagnostics = Vec::new();
        let config = parse_config(
            r#"{ "superpowers": { "injection": "off" } }"#,
            "sf.jsonc",
            &mut diagnostics,
        );
        assert_eq!(diagnostics, Vec::new());
        assert_eq!(
            config,
            Some(json!({ "superpowers": { "injection": "off" } }))
        );

        let mut diagnostics = Vec::new();
        let config = parse_config(
            r#"{ "superpowers": { "injection": false } }"#,
            "sf.jsonc",
            &mut diagnostics,
        );
        assert_eq!(diagnostics, Vec::new());
        assert_eq!(config, Some(json!({ "superpowers": {} })));
    }

    #[test]
    fn top_level_tags_pass_through_for_the_control_plane() {
        let mut diagnostics = Vec::new();
        let config = parse_config(
            r#"{ "tags": [{ "template": "google-analytics", "measurementId": "G-EXAMPLE001" }] }"#,
            "sf.jsonc",
            &mut diagnostics,
        );
        // The warning an older build wrote for the key, word for word.
        assert_eq!(diagnostics.len(), 1);
        assert_eq!(diagnostics[0].severity, DiagnosticSeverity::Warning);
        assert_eq!(diagnostics[0].code, "config_invalid");
        assert_eq!(
            diagnostics[0].message,
            "Unknown sf.jsonc key \"tags\" was ignored."
        );
        assert_eq!(diagnostics[0].path.as_deref(), Some("tags"));
        assert_eq!(
            config,
            Some(
                json!({ "tags": [{ "template": "google-analytics", "measurementId": "G-EXAMPLE001" }] })
            )
        );
    }

    #[test]
    fn committed_config_keeps_name_and_runtime_declarations() {
        let mut diagnostics = Vec::new();
        let config = parse_config(
            r#"{
                "name": "  guestbook  ",
                "runtime": { "kind": "zero", "server": " server/index.ts " },
                "sell": { "mode": "test", "products": "./sell/products.json" },
                "meta": { "title": "Guestbook", "favicon": "/favicon.svg" },
                "connectors": { "issues": { "connector": "github", "tools": ["issues.list"], "args": { "issues.list": { "repo": "a/b" } }, "cache": "5m" } },
                "listing": true
            }"#,
            "sf.jsonc",
            &mut diagnostics,
        );

        assert_eq!(diagnostics, Vec::new());
        assert_eq!(
            config,
            Some(json!({
                "name": "guestbook",
                "sell": { "mode": "test", "products": "./sell/products.json" },
                "runtime": {
                    "kind": "zero",
                    "server": "server/index.ts",
                    "client": "client/index.tsx"
                },
                "meta": { "title": "Guestbook", "favicon": "/favicon.svg" },
                "connectors": { "issues": { "connector": "github", "tools": ["issues.list"], "args": { "issues.list": { "repo": "a/b" } }, "cache": "5m" } },
                "listing": true
            }))
        );
    }

    #[test]
    fn a_connector_role_that_cannot_be_frozen_blocks_the_publish() {
        let mut diagnostics = Vec::new();
        let config = parse_config(
            r#"{"connectors":{"Bad":{"connector":"github","as":"owner","tools":[],"cache":"1h"},"marker":{"connector":"(unspecified)","tools":"*"},"pinned":{"connector":"github","tools":"*","args":{"issues.list":{"":1}}}}}"#,
            "sf.jsonc",
            &mut diagnostics,
        );
        assert_eq!(config, None);
        let paths: Vec<_> = diagnostics
            .iter()
            .filter(|item| item.severity == DiagnosticSeverity::Error)
            .map(|item| item.path.as_deref().unwrap_or(""))
            .collect();
        assert_eq!(
            paths,
            vec![
                "connectors.Bad",
                "connectors.Bad.as",
                "connectors.Bad.tools",
                "connectors.Bad.cache",
                "connectors.marker.connector",
                "connectors.pinned.args"
            ]
        );
    }

    #[test]
    fn functions_runtime_keeps_optional_entries_and_warns_on_unknown_fields() {
        let mut diagnostics = Vec::new();
        let config = parse_config(
            r#"{"runtime":{"kind":"functions","entry":"handler.ts","database":true,"compatibilityDate":"2026-07-01","bogus":1}}"#,
            "sf.jsonc",
            &mut diagnostics,
        );

        // `database` is no longer config — every worker has one — so it is
        // diagnosed like any other stray key, not silently accepted.
        let ignored: Vec<_> = diagnostics
            .iter()
            .map(|item| (item.severity, item.code.as_str(), item.path.as_deref()))
            .collect();
        assert_eq!(
            ignored,
            vec![
                (
                    DiagnosticSeverity::Warning,
                    "config_invalid",
                    Some("runtime.bogus")
                ),
                (
                    DiagnosticSeverity::Warning,
                    "config_invalid",
                    Some("runtime.database")
                ),
            ]
        );
        assert_eq!(
            config.and_then(|value| value.pointer("/runtime").cloned()),
            Some(json!({
                "kind": "functions",
                "entry": "handler.ts",
                "compatibilityDate": "2026-07-01"
            }))
        );

        let mut bare_diagnostics = Vec::new();
        let bare = parse_config(
            r#"{"runtime":{"kind":"functions"}}"#,
            "sf.jsonc",
            &mut bare_diagnostics,
        );
        assert_eq!(bare_diagnostics, Vec::new());
        assert_eq!(
            bare.and_then(|value| value.pointer("/runtime").cloned()),
            Some(json!({ "kind": "functions" }))
        );
    }

    /// The cron grammar is proven in `config::crons`; what this lane adds is
    /// that `crons` survives as a known key and that a rejected entry blocks
    /// the publish at the path the author can find it by.
    #[test]
    fn crons_survive_the_current_lane_and_a_bad_entry_blocks_the_publish() {
        let mut diagnostics = Vec::new();
        let config = parse_config(
            r#"{"crons":[{"path":"/api/cron/digest","schedule":"twicedaily"}]}"#,
            "sf.jsonc",
            &mut diagnostics,
        );
        assert_eq!(diagnostics, Vec::new());
        assert_eq!(
            config.and_then(|value| value.pointer("/crons").cloned()),
            Some(json!([{ "path": "/api/cron/digest", "schedule": "twicedaily" }]))
        );

        let mut diagnostics = Vec::new();
        assert_eq!(
            parse_config(
                r#"{"crons":[{"path":"/api/cron/digest","schedule":"nightly"}]}"#,
                "sf.jsonc",
                &mut diagnostics,
            ),
            None
        );
        assert_eq!(
            diagnostics
                .iter()
                .map(|item| (item.code.as_str(), item.path.as_deref()))
                .collect::<Vec<_>>(),
            [("config_cron_invalid_schedule", Some("crons.0.schedule"))]
        );
    }

    /// The rule grammar is proven in `config::traffic_rules`; what this lane
    /// adds is that `firewall` and `cache` survive as known keys and that a
    /// rejected rule blocks the publish at its own dotted path.
    #[test]
    fn traffic_rules_survive_the_current_lane_and_a_bad_rule_blocks_the_publish() {
        let declared = r#"{"firewall":[{"action":"block","match":{"path":"/wp-login.php*"}}],"cache":{"bypass":[{"match":{"query":{"preview":{"op":"exists"}}}}]}}"#;
        let mut diagnostics = Vec::new();
        let config = parse_config(declared, "sf.jsonc", &mut diagnostics);
        assert_eq!(diagnostics, Vec::new());
        assert_eq!(
            config,
            Some(serde_json::from_str::<serde_json::Value>(declared).expect("valid JSON"))
        );

        let mut diagnostics = Vec::new();
        assert_eq!(
            parse_config(
                r#"{"firewall":[{"action":"challenge","status":403,"match":{"path":"/x"}}]}"#,
                "sf.jsonc",
                &mut diagnostics,
            ),
            None
        );
        assert_eq!(
            diagnostics
                .iter()
                .map(|item| (item.code.as_str(), item.path.as_deref()))
                .collect::<Vec<_>>(),
            [("config_invalid", Some("firewall.0.status"))]
        );
    }

    /// A `public` field the control plane would refuse is a config diagnostic at
    /// its own path, as `theme.logo` is, never a throw during finalize.
    #[test]
    fn reports_an_invalid_public_identity_field_at_its_path() {
        let mut diagnostics = Vec::new();
        let config = parse_config(
            r#"{ "public": { "title": " Acme ", "icon": "http://x/i.png", "accent": "url(x)", "hideOnPrivateLinks": "yes" } }"#,
            "sf.jsonc",
            &mut diagnostics,
        );
        assert_eq!(config, None);
        let paths: Vec<_> = diagnostics
            .iter()
            .filter(|diagnostic| diagnostic.code == "config_invalid")
            .filter_map(|diagnostic| diagnostic.path.clone())
            .collect();
        assert_eq!(
            paths,
            ["public.icon", "public.accent", "public.hideOnPrivateLinks"]
        );
        // A valid block comes through trimmed, its unknown fields dropped.
        let mut clean = Vec::new();
        let config = parse_config(
            r#"{ "public": { "title": " Acme ", "icon": "/i.png", "extra": 1 } }"#,
            "sf.jsonc",
            &mut clean,
        );
        assert!(clean.is_empty(), "{clean:?}");
        assert_eq!(
            config.and_then(|value| value.pointer("/public").cloned()),
            Some(json!({ "title": "Acme", "icon": "/i.png" }))
        );
    }

    /// The `system` manifest, `analytics` and `public` are control-plane-only: the crate
    /// recognizes the keys so they are not stripped as unknown, then passes them
    /// through verbatim for the control plane to parse and validate. This lane
    /// must not strip them, not warn `config_invalid`, and not mutate them.
    #[test]
    fn control_plane_keys_survive_the_current_lane_verbatim() {
        let mut diagnostics = Vec::new();
        let system = json!({
            "presentation": {
                "name": "Acme",
                "supportUrl": "https://acme.example/support",
                "contacts": { "security": "https://acme.example/security" }
            },
            "hostnames": { "apex": "acme.example" },
            "api": {
                "origin": "https://api.acme.example",
                "allowedOrigins": ["https://app.acme.example"]
            },
            "tokenIssuers": [
                { "issuer": "https://acme.example", "keys": [{ "kid": "k1", "publicKey": "PUB" }] }
            ],
            "subscriptions": [
                { "url": "https://acme.example/hooks", "events": ["version.published"] }
            ]
        });
        let analytics = json!({
            "profile": { "subject": { "name": "Acme", "form": "site" }, "goals": [] }
        });
        let public = json!({
            "title": "Acme Briefing",
            "description": "Roadmap notes for partners.",
            "hideOnPrivateLinks": true
        });
        let config = parse_config(
            &format!(
                r#"{{ "name": "acme", "system": {system}, "analytics": {analytics}, "public": {public} }}"#
            ),
            "sf.jsonc",
            &mut diagnostics,
        );

        assert_eq!(diagnostics, Vec::new());
        assert_eq!(
            config
                .as_ref()
                .and_then(|value| value.pointer("/system").cloned()),
            Some(system)
        );
        assert_eq!(
            config
                .as_ref()
                .and_then(|value| value.pointer("/analytics").cloned()),
            Some(analytics)
        );
        assert_eq!(
            config.and_then(|value| value.pointer("/public").cloned()),
            Some(public)
        );
    }

    #[test]
    fn invalid_runtime_and_name_declarations_block_the_publish() {
        let cases = [
            (r#"{"sell":{"products":"../paid.json"}}"#, "config_invalid"),
            (
                r#"{"sell":{"products":"sell/products.json","mode":"preview"}}"#,
                "config_invalid",
            ),
            (
                r#"{"runtime":{"kind":"zero"}}"#,
                "config_runtime_entry_missing",
            ),
            (
                r#"{"runtime":{"kind":"zero","server":"server.ts","client":"   "}}"#,
                "config_runtime_entry_missing",
            ),
            (
                r#"{"runtime":{"kind":"functions","entry":"  "}}"#,
                "config_runtime_entry_missing",
            ),
            (
                r#"{"runtime":{"kind":"wordpress"}}"#,
                "config_runtime_invalid_kind",
            ),
            (r#"{"runtime":{}}"#, "config_runtime_invalid_kind"),
            (r#"{"runtime":"functions"}"#, "config_runtime_invalid_kind"),
            (
                r#"{"runtime":["functions"]}"#,
                "config_runtime_invalid_kind",
            ),
            (
                r#"{"functions":{"entry":"handler.ts"}}"#,
                "config_functions_key_removed",
            ),
        ];
        for (raw, code) in cases {
            let mut diagnostics = Vec::new();
            assert_eq!(
                parse_config(raw, "sf.jsonc", &mut diagnostics),
                None,
                "{raw}"
            );
            assert!(
                diagnostics
                    .iter()
                    .any(|item| item.severity == DiagnosticSeverity::Error && item.code == code),
                "{raw} -> {diagnostics:?}"
            );
        }

        let long_name = "n".repeat(CONFIG_SPACE_NAME_MAX_CHARS + 1);
        let mut diagnostics = Vec::new();
        assert_eq!(
            parse_config(
                &format!(r#"{{"name":"{long_name}"}}"#),
                "sf.jsonc",
                &mut diagnostics
            ),
            None
        );
        let issue = diagnostics
            .iter()
            .find(|item| item.code == "config_name_too_long")
            .expect("name cap reports config_name_too_long");
        assert_eq!(issue.severity, DiagnosticSeverity::Error);
        assert_eq!(
            issue.details.get("limit"),
            Some(&json!(CONFIG_SPACE_NAME_MAX_CHARS))
        );

        for raw in [r#"{"name":"   "}"#, r#"{"name":42}"#] {
            let mut diagnostics = Vec::new();
            assert_eq!(
                parse_config(raw, "sf.jsonc", &mut diagnostics),
                None,
                "{raw}"
            );
            assert!(diagnostics
                .iter()
                .any(|item| item.severity == DiagnosticSeverity::Error
                    && item.path.as_deref() == Some("name")));
        }
    }

    #[test]
    fn the_removed_functions_key_blocks_while_other_unknown_keys_still_warn() {
        let mut diagnostics = Vec::new();
        assert_eq!(
            parse_config(
                r#"{"functions":{"entry":"handler.ts"},"somethingElse":1}"#,
                "sf.jsonc",
                &mut diagnostics
            ),
            None
        );

        let removed = diagnostics
            .iter()
            .find(|item| item.path.as_deref() == Some("functions"))
            .expect("the removed functions key is diagnosed");
        assert_eq!(removed.severity, DiagnosticSeverity::Error);
        assert_eq!(removed.code, "config_functions_key_removed");
        assert_eq!(
            removed.message,
            "The \"functions\" key was removed from sf.jsonc; declare runtime.kind \"functions\" instead."
        );

        let unknown = diagnostics
            .iter()
            .find(|item| item.path.as_deref() == Some("somethingElse"))
            .expect("unrelated unknown keys are still diagnosed");
        assert_eq!(unknown.severity, DiagnosticSeverity::Warning);
        assert_eq!(unknown.code, "config_invalid");
    }

    #[test]
    fn runtime_functions_rejects_malformed_optional_fields() {
        for raw in [
            r#"{"runtime":{"kind":"functions","compatibilityDate":"2026-7-1"}}"#,
            r#"{"runtime":{"kind":"functions","compatibilityDate":true}}"#,
        ] {
            let mut diagnostics = Vec::new();
            assert_eq!(
                parse_config(raw, "sf.jsonc", &mut diagnostics),
                None,
                "{raw}"
            );
            assert!(
                diagnostics
                    .iter()
                    .any(|item| item.severity == DiagnosticSeverity::Error),
                "{raw}"
            );
        }
    }

    #[test]
    fn committed_config_preserves_normalized_public_access_patterns() {
        let mut diagnostics = Vec::new();
        let config = parse_config(
            r#"{"access":{"public":["/assets//**","!/assets/private/**"]}}"#,
            "sf.jsonc",
            &mut diagnostics,
        );

        assert!(diagnostics.is_empty());
        assert_eq!(
            config.and_then(|value| value.pointer("/access/public").cloned()),
            Some(json!(["/assets/**", "!/assets/private/**"]))
        );
    }

    #[test]
    fn committed_config_normalizes_the_public_shorthand_to_everything() {
        let mut diagnostics = Vec::new();
        let config = parse_config(r#"{"access":"public"}"#, "sf.jsonc", &mut diagnostics);

        assert!(diagnostics.is_empty());
        assert_eq!(
            config.and_then(|value| value.pointer("/access/public").cloned()),
            Some(json!(["/**"]))
        );

        let mut diagnostics = Vec::new();
        assert_eq!(
            parse_config(r#"{"access":"private"}"#, "sf.jsonc", &mut diagnostics),
            None
        );
        assert!(diagnostics
            .iter()
            .any(|item| item.severity == DiagnosticSeverity::Error
                && item.message.contains("shorthand")));
    }

    #[test]
    fn compatibility_date_is_a_day_and_nothing_else() {
        let mut diagnostics = Vec::new();
        let config = parse_config(
            r#"{"compatibilityDate":"2026-11-15"}"#,
            "sf.jsonc",
            &mut diagnostics,
        );
        assert!(diagnostics.is_empty());
        assert_eq!(
            config.and_then(|value| value.get("compatibilityDate").cloned()),
            Some(json!("2026-11-15"))
        );

        let mut diagnostics = Vec::new();
        assert_eq!(
            parse_config(
                r#"{"compatibilityDate":"next week"}"#,
                "sf.jsonc",
                &mut diagnostics
            ),
            None
        );
        // Unicode digits are refused like any other non-date text.
        let mut unicode = Vec::new();
        assert_eq!(
            parse_config(
                r#"{"compatibilityDate":"２０２６-１１-１５"}"#,
                "sf.jsonc",
                &mut unicode
            ),
            None
        );
        assert_eq!(
            diagnostics
                .iter()
                .map(|item| item.path.as_deref())
                .collect::<Vec<_>>(),
            vec![Some("compatibilityDate")]
        );
    }

    #[test]
    fn public_access_rejects_ambiguous_patterns() {
        for raw in [
            r#"{"access":{"public":["!/private/**"]}}"#,
            r#"{"access":{"public":["/docs/*.html"]}}"#,
            r#"{"access":{"public":["/docs/**","/docs/**"]}}"#,
        ] {
            let mut diagnostics = Vec::new();
            assert_eq!(parse_config(raw, "sf.jsonc", &mut diagnostics), None);
            assert!(diagnostics
                .iter()
                .any(|item| item.severity == DiagnosticSeverity::Error));
        }
    }

    #[test]
    fn inline_spacepress_app_section_is_accepted_without_unknown_key_diagnostics() {
        let mut diagnostics = Vec::new();
        let config = parse_config(
            r#"{"cleanUrls":true,"app":{"name":"blog","collections":{"posts":{}}}}"#,
            "sf.jsonc",
            &mut diagnostics,
        );
        assert_eq!(diagnostics, Vec::new());
        assert_eq!(
            config.as_ref().and_then(|value| value.get("app")),
            Some(&json!({"name": "blog", "collections": {"posts": {}}}))
        );

        let mut bad = Vec::new();
        assert_eq!(
            parse_config(r#"{"app":"invalid"}"#, "sf.jsonc", &mut bad),
            None
        );
        assert!(bad.iter().any(|item| item.path.as_deref() == Some("app")));
    }

    #[test]
    fn space_bar_surface_and_boolean_values_are_accepted_and_invalid_values_fail_at_path() {
        for raw in [
            r#"{"spaceBar":false}"#,
            r#"{"spaceBar":true}"#,
            r#"{"spaceBar":"off"}"#,
            r#"{"spaceBar":"previews"}"#,
            r#"{"spaceBar":"everywhere"}"#,
        ] {
            let mut diagnostics = Vec::new();
            let config = parse_config(raw, "sf.jsonc", &mut diagnostics);
            assert_eq!(diagnostics, Vec::new(), "unexpected diagnostics for {raw}");
            assert!(config
                .as_ref()
                .and_then(|value| value.get("spaceBar"))
                .is_some());
        }

        let mut bad = Vec::new();
        assert_eq!(
            parse_config(r#"{"spaceBar":"never"}"#, "sf.jsonc", &mut bad),
            None
        );
        assert!(bad
            .iter()
            .any(|item| item.path.as_deref() == Some("spaceBar")));
    }
}
