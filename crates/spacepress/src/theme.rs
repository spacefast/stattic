//! The project's styles as WordPress holds them (docs/decisions/2026-11-15-styles-from-wordpress.md).
//!
//! `sp/theme.json` is a theme.json document the project commits: written by hand, or by
//! `spacepress styles pull` from what was designed in a site's Styles screen. The build ships it in the
//! app plugin (`sp/app/theme.json`), where the runtime merges it over the active theme's
//! theme.json, below the site owner's Global Styles (`SpacePress\Wp\ThemeStyles`).
//!
//! The build always writes `sp/_generated/theme.css`: Tailwind v4 `@theme` tokens for the
//! active theme's semantic roles and the presets the build knows (`spacepress-default`, with
//! the project's file over it). Their values are the `--sp--*` runtime aliases and the
//! `--wp--preset--*` variables WordPress prints on every page. A
//! Tailwind utility such as `bg-primary` then reads the site's current color, including the
//! owner's edits. SpacePress itself runs no Tailwind: the project runs Tailwind's CLI (docs/pages.md).

use serde_json::Value;

/// The committed file, beside `spacepress.config.ts`.
pub const FILE: &str = "sp/theme.json";
/// The generated token sheet.
pub const TOKENS: &str = "sp/_generated/theme.css";
/// Where the app plugin carries the file, below its root.
pub const SHIPPED: &str = "sp/app/theme.json";

/// SpacePress's minimal block theme, which renders when no installed theme is active (`Hardening::blockTheme`).
const DEFAULT_THEME: &str = include_str!("../runtime/SpacePress/theme/spacepress-default/theme.json");

/// The keys `sp/theme.json` may hold. Templates, template parts and patterns are a theme's files,
/// not styles; a project that wants them ships a theme.
const KEYS: &[&str] = &["$schema", "version", "title", "description", "settings", "styles"];

/// One preset kind: its path under `settings`, the key holding its value, WordPress's variable
/// name and the Tailwind v4 theme namespace it maps to.
struct Preset {
    path: [&'static str; 2],
    wp: &'static str,
    /// The token's name before the slug: Tailwind's namespace, and for spacing a `wp-` so WordPress's
    /// numeric slugs (`20`…`80`) don't replace Tailwind's own `p-4`-style scale.
    tailwind: &'static str,
}

/// In the order WordPress lists them (`WP_Theme_JSON::PRESETS_METADATA`), the kinds Tailwind v4 has a
/// namespace for. Gradients, duotone, aspect ratios and dimensions have none and are left out.
const PRESETS: &[Preset] = &[
    Preset {
        path: ["color", "palette"],
        wp: "color",
        tailwind: "color",
    },
    Preset {
        path: ["typography", "fontSizes"],
        wp: "font-size",
        tailwind: "text",
    },
    Preset {
        path: ["typography", "fontFamilies"],
        wp: "font-family",
        tailwind: "font",
    },
    Preset {
        path: ["spacing", "spacingSizes"],
        wp: "spacing",
        tailwind: "spacing-wp",
    },
    Preset {
        path: ["shadow", "presets"],
        wp: "shadow",
        tailwind: "shadow",
    },
    Preset {
        path: ["border", "radiusSizes"],
        wp: "border-radius",
        tailwind: "radius",
    },
];

/// Stable roles of the active theme, resolved by WordPress at request time, not baked into a build.
const RUNTIME_TOKENS: &[(&str, &str)] = &[
    ("color-wp-background", "color--background"),
    ("color-wp-foreground", "color--foreground"),
    ("color-wp-link", "color--link"),
    ("font-wp-body", "font-family--body"),
    ("text-wp-body", "font-size--body"),
    ("leading-wp-body", "line-height--body"),
    ("spacing-wp-block", "spacing--block"),
    ("spacing-wp-page", "spacing--page"),
    ("container-wp-content", "width--content"),
    ("container-wp-wide", "width--wide"),
];

/// Checks `sp/theme.json`'s text: a theme.json object with only settings and styles.
pub fn parse(text: &str) -> Result<Value, String> {
    let value: Value = serde_json::from_str(text).map_err(|e| format!("{FILE} isn't valid JSON: {e}"))?;
    let Some(object) = value.as_object() else {
        return Err(format!("{FILE} must be a theme.json object"));
    };
    if !object.get("version").is_some_and(Value::is_u64) {
        return Err(format!("{FILE} needs a theme.json \"version\" (3)"));
    }
    if let Some(key) = object.keys().find(|k| !KEYS.contains(&k.as_str())) {
        return Err(format!(
            "{FILE} holds \"{key}\"; it carries settings and styles only (templates, parts and patterns belong to a theme)"
        ));
    }
    for key in ["settings", "styles"] {
        if object.get(key).is_some_and(|v| !v.is_object()) {
            return Err(format!("{FILE}: \"{key}\" must be an object"));
        }
    }
    Ok(value)
}

/// A preset slug as WordPress names its variable (`_wp_to_kebab_case`): words are runs of
/// lowercase letters (after at most one capital), capitals, or digits, joined by `-`. `xLarge` is
/// `x-large`, `2xl` is `2-xl`. Characters outside ASCII letters and digits only separate words.
pub fn kebab(slug: &str) -> String {
    let chars: Vec<char> = slug.chars().collect();
    let mut words: Vec<String> = Vec::new();
    let mut i = 0;
    while i < chars.len() {
        let c = chars[i];
        if c.is_ascii_digit() {
            let start = i;
            while i < chars.len() && chars[i].is_ascii_digit() {
                i += 1;
            }
            words.push(chars[start..i].iter().collect());
        } else if c.is_ascii_uppercase() {
            let start = i;
            while i < chars.len() && chars[i].is_ascii_uppercase() {
                i += 1;
            }
            // `XMLHttp`: the last capital starts the next word when lowercase follows it.
            if i < chars.len() && chars[i].is_ascii_lowercase() && i - start > 1 {
                i -= 1;
                words.push(chars[start..i].iter().collect());
                continue;
            }
            while i < chars.len() && chars[i].is_ascii_lowercase() {
                i += 1;
            }
            words.push(chars[start..i].iter().collect());
        } else if c.is_ascii_lowercase() {
            let start = i;
            while i < chars.len() && chars[i].is_ascii_lowercase() {
                i += 1;
            }
            words.push(chars[start..i].iter().collect());
        } else {
            i += 1;
        }
    }
    words.join("-").to_ascii_lowercase()
}

/// The presets of one kind the theme layer holds: the project's list replaces the default theme's
/// list, as WordPress merges one origin's presets (`WP_Theme_JSON::merge`).
fn presets<'a>(project: Option<&'a Value>, default: &'a Value, preset: &Preset) -> Vec<&'a Value> {
    let at = |doc: &'a Value| -> Option<&'a Vec<Value>> { doc["settings"][preset.path[0]][preset.path[1]].as_array() };
    project
        .and_then(at)
        .or_else(|| at(default))
        .map(|list| list.iter().collect())
        .unwrap_or_default()
}

/// `sp/_generated/theme.css` for the theme.json the app ships (parsed by [`parse`]). With
/// `defineConfig({ style })` it also maps the semantic variables (`--primary`, `--radius`, …) to
/// Tailwind utilities (`bg-primary`, `rounded-lg`, `font-heading`) and carries the runtime sheet.
pub fn tokens(project: &Value, theme: Option<&Resolved>) -> String {
    // The light palette the runtime sheet restores: generated, with the project's checked colors over it.
    let light = theme
        .map(|style| site_palette(style, Some(project)))
        .unwrap_or_default();
    let default: Value = serde_json::from_str(DEFAULT_THEME).expect("spacepress-default's theme.json is JSON");
    let mut out = [
        "/* Generated by `spacepress build`: active-theme roles and project preset names. Do not edit.",
        " * Tailwind v4 theme tokens whose values are the variables WordPress prints on every page, so a",
        " * utility such as `bg-<color>` follows the site's Global Styles. In the stylesheet Tailwind's CLI reads:",
        " *   @import \"tailwindcss/theme.css\" layer(theme);",
        " *   @import \"./sp/_generated/theme.css\";",
        " *   @import \"tailwindcss/utilities.css\";",
        " * Without Tailwind, write the WordPress variables themselves: var(--wp--preset--color--<slug>). */",
        "@theme inline {",
        "",
    ]
    .join("\n");
    for (name, property) in RUNTIME_TOKENS {
        out.push_str(&format!("  --{name}: var(--sp--{property});\n"));
    }
    for preset in PRESETS {
        let mut seen = std::collections::BTreeSet::new();
        for item in presets(Some(project), &default, preset) {
            let Some(slug) = item["slug"].as_str().map(kebab).filter(|s| !s.is_empty()) else {
                continue;
            };
            // Two slugs with one variable name: WordPress prints the later; one token is enough.
            let name = format!("{}-{slug}", preset.tailwind);
            if seen.insert(slug.clone()) && !RUNTIME_TOKENS.iter().any(|(token, _)| *token == name) {
                out.push_str(&format!(
                    "  --{}-{slug}: var(--wp--preset--{}--{slug});\n",
                    preset.tailwind, preset.wp
                ));
            }
        }
    }
    if let Some(theme) = theme {
        let mut names: Vec<&str> = COLOR_TOKENS.to_vec();
        names.extend(
            base_colors(theme)
                .keys()
                .map(String::as_str)
                .filter(|k| !COLOR_TOKENS.contains(k)),
        );
        for name in names {
            // A palette color of the same slug is already `--color-<slug>`: the semantic one names it too.
            if !out.contains(&format!("  --color-{name}:")) {
                out.push_str(&format!("  --color-{name}: var(--{name});\n"));
            }
        }
        for (slug, _) in radius_sizes(&theme.radius) {
            if !out.contains(&format!("  --radius-{slug}:")) {
                out.push_str(&format!(
                    "  --radius-{slug}: var(--wp--preset--border-radius--{slug});\n"
                ));
            }
        }
        for name in ["sans", "heading", "mono"] {
            if !out.contains(&format!("  --font-{name}:")) {
                out.push_str(&format!("  --font-{name}: var(--font-{name});\n"));
            }
        }
    }
    out.push_str("}\n");
    if let Some(theme) = theme {
        // The same variables the app plugin inlines, for a stylesheet that runs outside WordPress.
        out.push_str("\n/* defineConfig({ style }): the semantic variables over WordPress's presets. */\n");
        out.push_str(&runtime_css(theme, &light));
    }
    out
}

// ---------------------------------------------------------------------------------------------
// `defineConfig({ style })` (`crate::style`), compiled into a theme.json the app plugin ships below
// the project's `sp/theme.json` (WordPress Global Styles, so the public site and the block editor
// canvas share one palette, type, radius and width), the semantic CSS variables printed with it,
// and a standalone token sheet a host can load to style its own UI to match the Space.
// ---------------------------------------------------------------------------------------------

use crate::style::{Appearance, COLOR_TOKENS, Colors, Resolved};

/// The generated theme.json in the app plugin, with the project's file merged over it ([`combine`]);
/// the runtime applies it in place of [`SHIPPED`], which `spacepress styles pull` still starts from.
pub const PRESET_SHIPPED: &str = "sp/app/theme-preset.json";
/// The app plugin's runtime sheet: semantic aliases over WordPress's preset variables and the dark
/// overrides, inlined on the site and in the editor canvas (`SpacePress\Wp\ThemeStyles`).
pub const RUNTIME_SHIPPED: &str = "sp/app/theme.css";
/// The host token sheet in the project and in the app plugin: build-time values, no WordPress variables.
pub const HOST_TOKENS: &str = "sp/_generated/theme-tokens.css";
pub const HOST_SHIPPED: &str = "sp/app/theme-tokens.css";

fn title(slug: &str) -> String {
    let mut out = slug.replace('-', " ");
    if let Some(first) = out.get(0..1) {
        out.replace_range(0..1, &first.to_ascii_uppercase());
    }
    out
}

/// The radius sizes (`--wp--preset--border-radius--<slug>`, Tailwind `rounded-<slug>`), from the base.
fn radius_sizes(radius: &str) -> [(&'static str, String); 4] {
    [
        ("sm", format!("calc({radius} - 4px)")),
        ("md", format!("calc({radius} - 2px)")),
        ("lg", radius.to_string()),
        ("xl", format!("calc({radius} + 4px)")),
    ]
}

/// The colors the palette holds: the dark ones for a dark-only site.
fn base_colors(style: &Resolved) -> &Colors {
    if style.appearance == Appearance::Dark {
        &style.dark
    } else {
        &style.light
    }
}

/// The theme.json document (settings and styles) WordPress merges into its theme layer, so the site
/// and the block editor canvas render with these presets. Never written by hand.
pub fn theme_json(style: &Resolved) -> Value {
    let palette: Vec<Value> = base_colors(style)
        .iter()
        .map(|(slug, color)| serde_json::json!({ "slug": slug, "name": title(slug), "color": color }))
        .collect();
    let radius: Vec<Value> = radius_sizes(&style.radius)
        .into_iter()
        .map(|(slug, size)| serde_json::json!({ "slug": slug, "name": slug.to_ascii_uppercase(), "size": size }))
        .collect();
    serde_json::json!({
        "$schema": "https://schemas.wp.org/wp/7.1/theme.json",
        "version": 3,
        "settings": {
            "color": { "palette": palette },
            "typography": { "fontFamilies": [
                { "slug": "sans", "name": "Sans", "fontFamily": style.sans },
                { "slug": "heading", "name": "Heading", "fontFamily": style.heading },
                { "slug": "mono", "name": "Mono", "fontFamily": style.mono }
            ] },
            "border": { "radius": true, "radiusSizes": radius },
            "layout": { "contentSize": style.content_width, "wideSize": style.wide_width }
        },
        "styles": {
            "color": { "background": "var:preset|color|background", "text": "var:preset|color|foreground" },
            "typography": { "fontFamily": "var:preset|font-family|sans" },
            "elements": {
                "heading": { "typography": { "fontFamily": "var:preset|font-family|heading" } },
                "link": { "color": { "text": "var:preset|color|primary" } },
                "button": {
                    "color": { "background": "var:preset|color|primary", "text": "var:preset|color|primary-foreground" },
                    "border": { "radius": "var:preset|border-radius|md" }
                }
            },
            "blocks": {
                "core/code": { "typography": { "fontFamily": "var:preset|font-family|mono" } },
                "core/preformatted": { "typography": { "fontFamily": "var:preset|font-family|mono" } }
            }
        }
    })
}

/// The palette the site ends up with: the generated one with the project's `sp/theme.json` colors
/// over it by slug ([`combine`]), in palette order. The forced-light `.light` class restores these,
/// so a project color survives a switch to dark and back.
pub fn palette(layered: &Value) -> Colors {
    layered["settings"]["color"]["palette"]
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(|c| Some((c["slug"].as_str()?.to_string(), c["color"].as_str()?.to_string())))
        .collect()
}

/// The generated palette with the project's palette colors over it by slug, for the generated
/// stylesheets. `sp/theme.json` isn't checked as `style` is, and these values go into the sheets a
/// host loads: a project color that isn't a single CSS value is left out, and the generated one stays.
pub fn site_palette(style: &Resolved, project: Option<&Value>) -> Colors {
    let mut out = palette(&theme_json(style));
    if let Some(project) = project {
        for (slug, value) in palette(project) {
            if let Ok(value) = crate::style::css_value(&value, "a palette color") {
                out.insert(slug, value);
            }
        }
    }
    out
}

/// `--background: var(--wp--preset--color--background)` and the rest: the semantic names, read where
/// they are used, so an owner's palette edit in the Styles screen reaches them.
fn aliases(style: &Resolved) -> String {
    base_colors(style)
        .keys()
        .map(|slug| format!("--{slug}:var(--wp--preset--color--{slug});"))
        .collect()
}

fn color_presets(colors: &Colors) -> String {
    colors
        .iter()
        .filter(|(slug, _)| COLOR_TOKENS.contains(&slug.as_str()))
        .map(|(slug, color)| format!("--wp--preset--color--{slug}:{color};"))
        .collect()
}

/// The runtime sheet: semantic variables over WordPress's presets, and the dark variant. `light` is
/// the site's effective light palette ([`palette`]). The app plugin inlines it on the site and in the
/// editor canvas; `sp/_generated/theme.css` carries it too.
pub fn runtime_css(style: &Resolved, light: &Colors) -> String {
    let mut root = aliases(style);
    root.push_str(&format!("--radius:{};", style.radius));
    for name in ["sans", "heading", "mono"] {
        root.push_str(&format!("--font-{name}:var(--wp--preset--font-family--{name});"));
    }
    for (name, value) in &style.extra {
        root.push_str(&format!("--{name}:{value};"));
    }
    match style.appearance {
        Appearance::Light => format!(":root{{{root}}}\n"),
        Appearance::Dark => format!(":root{{color-scheme:dark;{root}}}\n"),
        Appearance::System => {
            let dark = format!("color-scheme:dark;{}{}", color_presets(&style.dark), aliases(style));
            let light = format!("color-scheme:light;{}{}", color_presets(light), aliases(style));
            format!(
                ":root{{color-scheme:light;{root}}}\n@media (prefers-color-scheme: dark){{:root:not(.light){{{dark}}}}}\n:root.dark,.dark{{{dark}}}\n:root.light,.light{{{light}}}\n"
            )
        }
    }
}

/// `sp/_generated/theme-tokens.css`: the same names with their build-time values, for a host to style
/// its own UI (an access gate, a toolbar) like the Space without WordPress's variables.
pub fn host_css(style: &Resolved, light: &Colors) -> String {
    let block = |selector: &str, scheme: &str, colors: &Colors, rest: bool, indent: &str| -> String {
        let mut out = format!("{indent}{selector} {{\n{indent}  color-scheme: {scheme};\n");
        for (slug, color) in colors.iter().filter(|(s, _)| COLOR_TOKENS.contains(&s.as_str())) {
            out.push_str(&format!("{indent}  --{slug}: {color};\n"));
        }
        if rest {
            out.push_str(&format!("{indent}  --radius: {};\n", style.radius));
            for (name, value) in [
                ("sans", &style.sans),
                ("heading", &style.heading),
                ("mono", &style.mono),
            ] {
                out.push_str(&format!("{indent}  --font-{name}: {value};\n"));
            }
            for (name, value) in &style.extra {
                out.push_str(&format!("{indent}  --{name}: {value};\n"));
            }
        }
        out + indent + "}\n"
    };
    let mut out = String::from(
        "/* Generated by `spacepress build` from defineConfig({ style }). Do not edit.\n * The Space's theme tokens with their build-time values, for a host's own UI. */\n",
    );
    match style.appearance {
        Appearance::Light => out.push_str(&block(":root", "light", light, true, "")),
        Appearance::Dark => out.push_str(&block(":root", "dark", &style.dark, true, "")),
        Appearance::System => {
            out.push_str(&block(":root", "light", light, true, ""));
            out.push_str("@media (prefers-color-scheme: dark) {\n");
            out.push_str(&block(":root:not(.light)", "dark", &style.dark, false, "  "));
            out.push_str("}\n");
            out.push_str(&block(":root.dark, .dark", "dark", &style.dark, false, ""));
            out.push_str(&block(":root.light, .light", "light", light, false, ""));
        }
    }
    out
}

/// The `style` entry of `spacepress-manifest.json`: what a host needs without parsing CSS, with the
/// sign-in screen's fonts ([`crate::style::login_fonts`]).
pub fn summary(style: &Resolved, light: &Colors, css: &str) -> Value {
    let map = |colors: &Colors| -> Value {
        Value::Object(
            colors
                .iter()
                .filter(|(k, _)| COLOR_TOKENS.contains(&k.as_str()))
                .map(|(k, v)| (crate::style::color_key(k), Value::String(v.clone())))
                .collect(),
        )
    };
    let mut out = serde_json::json!({
        "appearance": style.appearance.as_str(),
        "radius": style.radius,
        "fonts": { "sans": style.sans, "heading": style.heading, "mono": style.mono },
        "layout": { "contentWidth": style.content_width, "wideWidth": style.wide_width },
        "colors": { "light": map(light), "dark": map(&style.dark) },
        "loginFonts": crate::style::login_fonts(style),
        "css": css,
    });
    if !style.extra.is_empty() {
        out["tokens"] = Value::Object(
            style
                .extra
                .iter()
                .map(|(k, v)| (k.clone(), Value::String(v.clone())))
                .collect(),
        );
    }
    out
}

/// The document the app plugin ships: the generated one with the project's `sp/theme.json` over it.
/// Objects merge; preset lists merge by slug, so a project palette adds colors (or replaces one of the
/// same slug) and the semantic ones stay; any other value is replaced.
pub fn combine(generated: Option<Value>, project: Option<Value>) -> Option<Value> {
    fn slugged(list: &[Value]) -> bool {
        list.iter().all(|item| item["slug"].is_string())
    }
    fn merge(base: &mut Value, over: Value) {
        match (base, over) {
            (Value::Array(base), Value::Array(over)) if slugged(base) && slugged(&over) => {
                for item in over {
                    match base.iter_mut().find(|b| b["slug"] == item["slug"]) {
                        Some(slot) => *slot = item,
                        None => base.push(item),
                    }
                }
            }
            (Value::Object(base), Value::Object(over)) => {
                for (key, value) in over {
                    match base.get_mut(&key) {
                        Some(slot) => merge(slot, value),
                        None => {
                            base.insert(key, value);
                        }
                    }
                }
            }
            (slot, over) => *slot = over,
        }
    }
    match (generated, project) {
        (Some(mut generated), Some(project)) => {
            merge(&mut generated, project);
            Some(generated)
        }
        (generated, project) => generated.or(project),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn slugs_are_named_as_wordpress_names_their_variables() {
        for (slug, name) in [
            ("primary", "primary"),
            ("vivid-red", "vivid-red"),
            ("xLarge", "x-large"),
            ("x-large", "x-large"),
            ("2xl", "2-xl"),
            ("40", "40"),
            ("XMLHttp", "xml-http"),
            ("Brand Blue", "brand-blue"),
            ("accent_2", "accent-2"),
            ("", ""),
        ] {
            assert_eq!(kebab(slug), name, "{slug}");
        }
    }

    #[test]
    fn tokens_map_each_preset_to_its_wordpress_variable() {
        let project = json!({
            "version": 3,
            "settings": {
                "color": { "palette": [
                    { "slug": "primary", "color": "#123456", "name": "Primary" },
                    { "slug": "accentTwo", "color": "#abcdef", "name": "Accent" },
                    { "slug": "accent-two", "color": "#000", "name": "Duplicate" },
                    { "color": "#fff", "name": "No slug" }
                ], "gradients": [{ "slug": "dusk", "gradient": "linear-gradient(#000,#fff)" }] },
                "typography": { "fontSizes": [{ "slug": "small", "size": "0.875rem" }, { "slug": "2xl", "size": "2rem" }] },
                "spacing": { "spacingSizes": [{ "slug": "40", "size": "1rem" }] },
                "shadow": { "presets": [{ "slug": "soft", "shadow": "0 1px 2px #0003" }] },
                "border": { "radiusSizes": [{ "slug": "md", "size": "6px" }] }
            }
        });
        let css = tokens(&project, None);
        let body: Vec<&str> = css
            .split("@theme inline {\n")
            .nth(1)
            .unwrap()
            .lines()
            .filter(|l| *l != "}")
            .collect();
        assert_eq!(
            body,
            [
                "  --color-wp-background: var(--sp--color--background);",
                "  --color-wp-foreground: var(--sp--color--foreground);",
                "  --color-wp-link: var(--sp--color--link);",
                "  --font-wp-body: var(--sp--font-family--body);",
                "  --text-wp-body: var(--sp--font-size--body);",
                "  --leading-wp-body: var(--sp--line-height--body);",
                "  --spacing-wp-block: var(--sp--spacing--block);",
                "  --spacing-wp-page: var(--sp--spacing--page);",
                "  --container-wp-content: var(--sp--width--content);",
                "  --container-wp-wide: var(--sp--width--wide);",
                "  --color-primary: var(--wp--preset--color--primary);",
                "  --color-accent-two: var(--wp--preset--color--accent-two);",
                "  --text-small: var(--wp--preset--font-size--small);",
                "  --text-2-xl: var(--wp--preset--font-size--2-xl);",
                // The project sets no font families: SpacePress's default theme's stay.
                "  --font-system: var(--wp--preset--font-family--system);",
                "  --spacing-wp-40: var(--wp--preset--spacing--40);",
                "  --shadow-soft: var(--wp--preset--shadow--soft);",
                "  --radius-md: var(--wp--preset--border-radius--md);",
            ]
        );
        assert!(css.starts_with("/* Generated by `spacepress build`"));
        assert!(css.ends_with("}\n"));
    }

    #[test]
    fn a_palette_color_that_is_not_one_css_value_never_reaches_generated_css() {
        let style = crate::style::Config {
            appearance: crate::style::Appearance::System,
            ..Default::default()
        }
        .resolve();
        let project = json!({ "version": 3, "settings": { "color": { "palette": [
            { "slug": "primary", "color": "#fff;}body{display:none}", "name": "Primary" },
            { "slug": "brand", "color": "#123456", "name": "Brand" }
        ] } } });
        let light = site_palette(&style, Some(&project));
        assert_eq!(light["primary"], "#171717", "the generated primary stays");
        assert_eq!(light["brand"], "#123456");
        for css in [runtime_css(&style, &light), host_css(&style, &light)] {
            assert!(!css.contains("display:none"), "{css}");
        }
    }

    #[test]
    fn only_a_theme_json_object_of_settings_and_styles_is_accepted() {
        assert!(parse(r#"{"version":3,"settings":{},"styles":{"css":"a{}"}}"#).is_ok());
        assert!(parse(r#"{"$schema":"https://schemas.wp.org/wp/7.2/theme.json","version":3}"#).is_ok());
        for (text, says) in [
            ("[]", "must be a theme.json object"),
            ("{", "isn't valid JSON"),
            (r#"{"settings":{}}"#, "needs a theme.json \"version\""),
            (r#"{"version":3,"templateParts":[]}"#, "holds \"templateParts\""),
            (r#"{"version":3,"styles":[]}"#, "\"styles\" must be an object"),
        ] {
            let error = parse(text).unwrap_err();
            assert!(error.contains(says), "{text}: {error}");
        }
    }

    #[test]
    fn runtime_roles_exist_without_a_project_theme_and_keep_their_meaning() {
        let defaults = tokens(&Value::Null, None);
        for (name, property) in RUNTIME_TOKENS {
            assert!(defaults.contains(&format!("--{name}: var(--sp--{property});")));
        }
        let project = json!({"version": 3, "settings": {"color": {"palette": [
            {"slug": "wp-background", "color": "#123456", "name": "Reserved role"}
        ]}}});
        let css = tokens(&project, None);
        assert_eq!(css.matches("--color-wp-background:").count(), 1);
        assert!(css.contains("--color-wp-background: var(--sp--color--background);"));
    }
}
