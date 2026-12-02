//! Additive platform-source merging for a version's Content-Security-Policy.
//!
//! The control plane decides WHICH origins the platform needs in a published
//! page (its own API origin, the Cast endpoints, avatar hosts) — those come
//! from its environment and are validated against the host the version will
//! actually serve from. This module owns only the CSP mechanics: which
//! directives platform sources belong in, which directive a missing one
//! inherits from, and how tokens merge.
//!
//! The merge is strictly additive. A directive that is absent AND has no
//! browser fallback is already unrestricted for that resource type, so nothing
//! is created — inventing a platform-only directive there would NARROW the
//! publisher's policy.

use std::collections::BTreeMap;

/// Directive names platform sources may be merged into, in the order a newly
/// created directive is appended to the policy.
const PLATFORM_DIRECTIVES: [&str; 6] = [
    "script-src",
    "script-src-elem",
    "connect-src",
    "img-src",
    "frame-src",
    "font-src",
];

/// Directives a missing one inherits from, highest precedence first — the same
/// walk a browser performs.
fn directive_fallbacks(name: &str) -> &'static [&'static str] {
    match name {
        "script-src-elem" => &["script-src", "default-src"],
        "frame-src" => &["child-src", "default-src"],
        _ => &["default-src"],
    }
}

/// Platform sources to merge, keyed by directive name. Unknown directive names
/// are ignored: this side owns the directive vocabulary.
pub type PlatformCspSources = BTreeMap<String, Vec<String>>;

struct Directive {
    /// The publisher's own spelling, so an existing directive keeps its case.
    name: String,
    tokens: Vec<String>,
}

/// Each comma-separated policy is enforced independently. A directive in one
/// policy must never become the fallback for a directive in another.
pub fn merge_platform_csp_value(value: &str, sources: &PlatformCspSources) -> String {
    value
        .split(',')
        .map(|policy| merge_policy(policy, sources))
        .collect::<Vec<_>>()
        .join(", ")
}

fn merge_policy(policy: &str, sources: &PlatformCspSources) -> String {
    let mut order: Vec<String> = Vec::new();
    let mut directives: BTreeMap<String, Directive> = BTreeMap::new();
    for part in policy.split(';') {
        let part = part.trim();
        if part.is_empty() {
            continue;
        }
        let mut fields = part.split_whitespace();
        let Some(raw_name) = fields.next() else {
            continue;
        };
        let key = raw_name.to_ascii_lowercase();
        // CSP uses the first declaration of a directive.
        if directives.contains_key(&key) {
            continue;
        }
        order.push(key.clone());
        directives.insert(
            key,
            Directive {
                name: raw_name.to_string(),
                tokens: fields.map(str::to_string).collect(),
            },
        );
    }

    for name in PLATFORM_DIRECTIVES {
        let Some(additions) = sources.get(name).filter(|additions| !additions.is_empty()) else {
            continue;
        };
        if !directives.contains_key(name) {
            let Some(base) = directive_fallbacks(name)
                .iter()
                .find_map(|fallback| directives.get(*fallback))
            else {
                continue;
            };
            let directive = Directive {
                name: name.to_string(),
                tokens: base.tokens.clone(),
            };
            directives.insert(name.to_string(), directive);
            order.push(name.to_string());
        }
        let directive = directives.get_mut(name).expect("declared or inherited");
        directive
            .tokens
            .retain(|token| !token.eq_ignore_ascii_case("'none'"));
        // Additions are bare origins or schemes. Publisher paths, nonces and
        // hashes can be case-sensitive, so never deduplicate publisher tokens.
        for source in additions {
            if !source.is_empty()
                && !directive
                    .tokens
                    .iter()
                    .any(|token| token.eq_ignore_ascii_case(source))
            {
                directive.tokens.push(source.clone());
            }
        }
    }

    order
        .iter()
        .filter_map(|key| directives.get(key))
        .map(|directive| {
            let mut rendered = directive.name.clone();
            for token in &directive.tokens {
                rendered.push(' ');
                rendered.push_str(token);
            }
            rendered
        })
        .collect::<Vec<_>>()
        .join("; ")
}

#[cfg(test)]
mod tests {
    use super::*;

    fn sources() -> PlatformCspSources {
        PlatformCspSources::from([
            (
                "script-src".to_string(),
                vec!["https://api.test".to_string()],
            ),
            (
                "connect-src".to_string(),
                vec![
                    "https://api.test".to_string(),
                    "wss://cast.test".to_string(),
                ],
            ),
            (
                "img-src".to_string(),
                vec!["https://gravatar.com".to_string()],
            ),
            (
                "frame-src".to_string(),
                vec!["https://api.test".to_string()],
            ),
            ("font-src".to_string(), vec!["data:".to_string()]),
        ])
    }

    #[test]
    fn platform_sources_extend_declared_directives_and_inherit_a_fallback() {
        let merged = merge_platform_csp_value(
            "default-src 'self'; script-src 'self' 'unsafe-inline'",
            &sources(),
        );
        assert_eq!(
            merged,
            "default-src 'self'; script-src 'self' 'unsafe-inline' https://api.test; \
connect-src 'self' https://api.test wss://cast.test; img-src 'self' https://gravatar.com; \
frame-src 'self' https://api.test; font-src 'self' data:"
        );
    }

    #[test]
    fn frame_src_inherits_child_src_before_default_src() {
        let merged = merge_platform_csp_value(
            "default-src 'self'; child-src https://embeds.example",
            &sources(),
        );
        assert_eq!(
            merged,
            "default-src 'self'; child-src https://embeds.example; \
script-src 'self' https://api.test; connect-src 'self' https://api.test wss://cast.test; \
img-src 'self' https://gravatar.com; frame-src https://embeds.example https://api.test; \
font-src 'self' data:"
        );
    }

    #[test]
    fn each_policy_keeps_its_own_fallbacks_and_case_sensitive_sources() {
        let sources = PlatformCspSources::from([
            ("frame-src".into(), vec!["https://frame.test".into()]),
            ("font-src".into(), vec!["data:".into()]),
        ]);
        assert_eq!(
            merge_platform_csp_value(
                "child-src https://frame.test/A https://frame.test/a; child-src *; script-src 'nonce-AbC' 'strict-dynamic', default-src 'none'; font-src 'self'; style-src 'sha256-AbC'",
                &sources,
            ),
            "child-src https://frame.test/A https://frame.test/a; script-src 'nonce-AbC' 'strict-dynamic'; frame-src https://frame.test/A https://frame.test/a https://frame.test, default-src 'none'; font-src 'self' data:; style-src 'sha256-AbC'; frame-src https://frame.test"
        );
    }

    #[test]
    fn an_unrestricted_resource_type_is_never_narrowed_and_none_never_survives() {
        // No `default-src`, no `img-src`: images are unrestricted, and creating
        // a platform-only `img-src` would be the first restriction on them.
        let merged = merge_platform_csp_value("script-src 'none'", &sources());
        assert_eq!(
            merged, "script-src https://api.test",
            "'none' cannot coexist with the sources the platform needs"
        );
    }

    #[test]
    fn declared_spelling_and_duplicate_sources_survive_the_merge() {
        let merged = merge_platform_csp_value(
            "Script-Src 'self' https://API.test; default-src 'self'",
            &PlatformCspSources::from([(
                "script-src".to_string(),
                vec!["https://api.test".to_string()],
            )]),
        );
        assert_eq!(
            merged,
            "Script-Src 'self' https://API.test; default-src 'self'"
        );
    }
}
