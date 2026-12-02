//! `defineConfig({ style })`: the site's look as plain data, no preset names in the compiler.
//!
//! A style is colors for the light and dark modes (the shadcn/ui and Tailwind v4 semantic roles),
//! a radius, fonts, layout widths and extra tokens. Starters ship as plain objects from
//! `"spacepress/styles"` ([`STARTERS`]); a project spreads one and overrides what it wants, or imports
//! a style from a package. The compiler only reads the result: [`Config::from_json`] checks it and
//! [`Config::resolve`] fills what it leaves out from [`base`], SpacePress's neutral style.
//!
//! [`Resolved`] is what every output is generated from (`crate::theme`): the theme.json WordPress
//! merges into Global Styles, the CSS variables, the Tailwind tokens, the host token sheet and the
//! manifest's `style` entry, with [`login_fonts`] for the sign-in screen. This module does no I/O and
//! builds for wasm32, so a host validates a style with the same code the build runs.

use indexmap::IndexMap;
use serde_json::{Value, json};

/// The semantic color roles, as CSS variable names, in the order the palette lists them.
pub const COLOR_TOKENS: &[&str] = &[
    "background",
    "foreground",
    "card",
    "card-foreground",
    "popover",
    "popover-foreground",
    "primary",
    "primary-foreground",
    "secondary",
    "secondary-foreground",
    "muted",
    "muted-foreground",
    "accent",
    "accent-foreground",
    "destructive",
    "destructive-foreground",
    "border",
    "input",
    "ring",
];

/// The camelCase key a role has in `style.colors.light` (`card-foreground` is `cardForeground`).
pub fn color_key(token: &str) -> String {
    let mut out = String::new();
    let mut upper = false;
    for c in token.chars() {
        if c == '-' {
            upper = true;
        } else if upper {
            out.push(c.to_ascii_uppercase());
            upper = false;
        } else {
            out.push(c);
        }
    }
    out
}

const RADIUS_DEFAULT: &str = "0.625rem";
const SANS_DEFAULT: &str = "ui-sans-serif, system-ui, -apple-system, \"Segoe UI\", sans-serif";
const MONO_DEFAULT: &str = "ui-monospace, SFMono-Regular, Menlo, Consolas, monospace";
const CONTENT_DEFAULT: &str = "40rem";
const WIDE_DEFAULT: &str = "64rem";

/// Whether the site has a dark variant, and which one shows first.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Default)]
pub enum Appearance {
    /// Light only (the default).
    #[default]
    Light,
    /// Light and dark, following the visitor's system setting; a `.dark` or `.light` class on an
    /// element (or the root) picks one.
    System,
    /// Dark only.
    Dark,
}

impl Appearance {
    pub fn as_str(self) -> &'static str {
        match self {
            Appearance::Light => "light",
            Appearance::System => "system",
            Appearance::Dark => "dark",
        }
    }
}

/// `defineConfig({ style })` as the build read it: only what the config set.
#[derive(Debug, Clone, PartialEq, Eq, Default)]
pub struct Config {
    pub appearance: Appearance,
    /// Light and dark colors by role (CSS names, `card-foreground`).
    pub light: IndexMap<String, String>,
    pub dark: IndexMap<String, String>,
    pub radius: Option<String>,
    pub sans: Option<String>,
    pub heading: Option<String>,
    pub mono: Option<String>,
    pub content_width: Option<String>,
    pub wide_width: Option<String>,
    pub tokens: Vec<(String, String)>,
}

/// A value that lands inside a declaration in a generated stylesheet: it may not end the
/// declaration, open or close a block, start a comment, or close a `<style>` element, and its
/// parentheses, brackets and quotes must balance, as a CSS declaration value's must.
pub fn css_value(value: &str, what: &str) -> Result<String, String> {
    let value = value.trim();
    if value.is_empty() || value.len() > 200 {
        return Err(format!("{what} must be a CSS value of 1 to 200 characters"));
    }
    let single = || format!("{what} holds `{value}`, which isn't a single CSS value");
    if value.contains("/*")
        || value
            .chars()
            .any(|c| matches!(c, ';' | '{' | '}' | '<' | '>' | '\\' | '!') || c.is_control())
    {
        return Err(single());
    }
    let mut open: Vec<char> = Vec::new();
    let mut quote: Option<char> = None;
    for c in value.chars() {
        if let Some(q) = quote {
            if c == q {
                quote = None;
            }
            continue;
        }
        match c {
            '"' | '\'' => quote = Some(c),
            '(' | '[' => open.push(c),
            ')' | ']' => {
                let expected = if c == ')' { '(' } else { '[' };
                if open.pop() != Some(expected) {
                    return Err(format!("{what} holds `{value}`, whose `{c}` closes nothing"));
                }
            }
            _ => {}
        }
    }
    if quote.is_some() || !open.is_empty() {
        return Err(format!("{what} holds `{value}`, which leaves a quote or bracket open"));
    }
    Ok(value.to_string())
}

fn token_name(name: &str) -> Result<(), String> {
    let ok = name.chars().next().is_some_and(|c| c.is_ascii_lowercase())
        && name
            .chars()
            .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '-')
        && !name.ends_with('-')
        && name.len() <= 64;
    if !ok {
        return Err(format!(
            "style.tokens has `{name}`; a token name is lowercase letters, digits and `-`, starting with a letter"
        ));
    }
    if ["wp-", "sp-", "radius-", "font-", "color-"]
        .iter()
        .any(|p| name.starts_with(p))
        || ["radius", "font-sans", "font-heading", "font-mono"].contains(&name)
        || COLOR_TOKENS.contains(&name)
    {
        return Err(format!(
            "style.tokens has `{name}`, a name SpacePress or WordPress sets; set colors under `colors`, `radius` and `fonts` on their own, or pick another name"
        ));
    }
    Ok(())
}

fn object<'a>(value: &'a Value, what: &str, keys: &str) -> Result<Option<&'a serde_json::Map<String, Value>>, String> {
    match value {
        Value::Null => Ok(None),
        Value::Object(o) => Ok(Some(o)),
        _ => Err(format!("{what} must be an object: {{ {keys} }}")),
    }
}

fn string(value: &Value, what: &str) -> Result<Option<String>, String> {
    match value {
        Value::Null => Ok(None),
        Value::String(s) => css_value(s, what).map(Some),
        other => Err(format!("{what} must be a string, not {other}")),
    }
}

impl Config {
    /// Reads the config's `style` value (static data, as `defineConfig` evaluated it).
    pub fn from_json(value: &Value) -> Result<Config, String> {
        const KEYS: &str = "appearance, colors, radius, fonts, layout, tokens";
        let Some(style) = object(value, "`style`", KEYS)? else {
            return Ok(Config::default());
        };
        let mut config = Config::default();
        for (key, v) in style {
            match key.as_str() {
                "appearance" => {
                    config.appearance = match v {
                        Value::Null => Appearance::Light,
                        Value::String(s) if s == "light" => Appearance::Light,
                        Value::String(s) if s == "dark" => Appearance::Dark,
                        Value::String(s) if s == "system" => Appearance::System,
                        other => {
                            return Err(format!(
                                "style.appearance is \"light\", \"dark\" or \"system\", not {other}"
                            ));
                        }
                    }
                }
                "colors" => {
                    let Some(colors) = object(v, "style.colors", "light, dark")? else {
                        continue;
                    };
                    for (mode, v) in colors {
                        let target = match mode.as_str() {
                            "light" => &mut config.light,
                            "dark" => &mut config.dark,
                            other => return Err(format!("style.colors has no `{other}`; use light, dark")),
                        };
                        let Some(roles) = object(v, &format!("style.colors.{mode}"), "background, primary, …")?
                        else {
                            continue;
                        };
                        for (role, v) in roles {
                            let Some(token) = COLOR_TOKENS.iter().find(|t| color_key(t) == *role) else {
                                let roles: Vec<String> = COLOR_TOKENS.iter().map(|t| color_key(t)).collect();
                                return Err(format!(
                                    "style.colors.{mode} has no `{role}`; the roles are {}",
                                    roles.join(", ")
                                ));
                            };
                            if let Some(value) = string(v, &format!("style.colors.{mode}.{role}"))? {
                                target.insert(token.to_string(), value);
                            }
                        }
                    }
                }
                "radius" => config.radius = string(v, "style.radius")?,
                "fonts" => {
                    let Some(fonts) = object(v, "style.fonts", "sans, heading, mono")? else {
                        continue;
                    };
                    for (font, v) in fonts {
                        let value = string(v, &format!("style.fonts.{font}"))?;
                        match font.as_str() {
                            "sans" => config.sans = value,
                            "heading" => config.heading = value,
                            "mono" => config.mono = value,
                            other => return Err(format!("style.fonts has no `{other}`; use sans, heading, mono")),
                        }
                    }
                }
                "layout" => {
                    let Some(layout) = object(v, "style.layout", "contentWidth, wideWidth")? else {
                        continue;
                    };
                    for (width, v) in layout {
                        let value = string(v, &format!("style.layout.{width}"))?;
                        match width.as_str() {
                            "contentWidth" => config.content_width = value,
                            "wideWidth" => config.wide_width = value,
                            other => {
                                return Err(format!("style.layout has no `{other}`; use contentWidth, wideWidth"));
                            }
                        }
                    }
                }
                "tokens" => {
                    let Some(tokens) = object(v, "style.tokens", "name: value")? else {
                        continue;
                    };
                    for (name, v) in tokens {
                        token_name(name)?;
                        if let Some(value) = string(v, &format!("style.tokens.{name}"))? {
                            config.tokens.push((name.clone(), value));
                        }
                    }
                }
                other => return Err(format!("style has no option `{other}`; use {KEYS}")),
            }
        }
        Ok(config)
    }

    /// [`base`] with this config's values over it. A `#hex` background a config changes without its
    /// foreground gets readable text: primary, secondary, accent and destructive on a light or dark
    /// background, and `ring` follows `primary`.
    pub fn resolve(&self) -> Resolved {
        let (mut light, mut dark) = base();
        for (mode, set) in [(&mut light, &self.light), (&mut dark, &self.dark)] {
            for (role, value) in set {
                mode.insert(role.clone(), value.clone());
            }
            for role in [
                "primary",
                "secondary",
                "accent",
                "destructive",
                "card",
                "popover",
                "muted",
            ] {
                let on = format!("{role}-foreground");
                if set.contains_key(role)
                    && !set.contains_key(&on)
                    && let Some(text) = on_color(&set[role])
                {
                    mode.insert(on, text);
                }
            }
            if set.contains_key("background")
                && !set.contains_key("foreground")
                && let Some(text) = on_color(&set["background"])
            {
                mode.insert("foreground".into(), text);
            }
            if set.contains_key("primary") && !set.contains_key("ring") {
                mode.insert("ring".into(), set["primary"].clone());
            }
        }
        let radius = match self.radius.as_deref() {
            None => RADIUS_DEFAULT.to_string(),
            Some("none") => "0rem".into(),
            Some("sm") => "0.25rem".into(),
            Some("md") => "0.5rem".into(),
            Some("lg") => "0.75rem".into(),
            Some("xl") => "1rem".into(),
            Some("full") => "9999px".into(),
            Some(other) => other.to_string(),
        };
        let sans = self.sans.clone().unwrap_or_else(|| SANS_DEFAULT.into());
        Resolved {
            appearance: self.appearance,
            light,
            dark,
            radius,
            heading: self.heading.clone().unwrap_or_else(|| sans.clone()),
            sans,
            mono: self.mono.clone().unwrap_or_else(|| MONO_DEFAULT.into()),
            content_width: self.content_width.clone().unwrap_or_else(|| CONTENT_DEFAULT.into()),
            wide_width: self.wide_width.clone().unwrap_or_else(|| WIDE_DEFAULT.into()),
            extra: self.tokens.iter().cloned().collect(),
        }
    }
}

pub type Colors = IndexMap<String, String>;

/// `defineConfig({ style })` resolved: every value each output is generated from.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Resolved {
    pub appearance: Appearance,
    /// Each color role's light and dark value, in [`COLOR_TOKENS`] order.
    pub light: Colors,
    pub dark: Colors,
    /// The base radius (`--radius`); the preset sizes are derived from it.
    pub radius: String,
    pub sans: String,
    pub heading: String,
    pub mono: String,
    pub content_width: String,
    pub wide_width: String,
    /// `style.tokens`: extra variables, the same in both modes.
    pub extra: Colors,
}

/// SpacePress's neutral style, which a config's values go over: Tailwind's neutral grays,
/// shadcn/ui's layout of roles. Each foreground meets WCAG AA (4.5:1) on its background.
pub fn base() -> (Colors, Colors) {
    let g = [
        "#fafafa", "#f5f5f5", "#e5e5e5", "#d4d4d4", "#a3a3a3", "#737373", "#525252", "#404040", "#262626", "#171717",
        "#0a0a0a",
    ];
    let pairs = |values: [&str; 19]| -> Colors {
        COLOR_TOKENS
            .iter()
            .zip(values)
            .map(|(k, v)| (k.to_string(), v.to_string()))
            .collect()
    };
    let light = pairs([
        "#ffffff", g[10], "#ffffff", g[10], "#ffffff", g[10], g[9], g[0], g[1], g[9], g[1], g[6], g[1], g[9],
        "#b91c1c", "#ffffff", g[2], g[2], g[4],
    ]);
    let dark = pairs([
        g[10], g[0], g[9], g[0], g[9], g[0], g[2], g[9], g[8], g[0], g[8], g[4], g[8], g[0], "#f87171", g[10], g[8],
        g[8], g[5],
    ]);
    (light, dark)
}

/// WCAG relative luminance of a `#rgb`/`#rrggbb` color; `None` for other syntaxes.
pub fn luminance(color: &str) -> Option<f64> {
    let hex = color.strip_prefix('#')?;
    let hex: String = match hex.len() {
        3 => hex.chars().flat_map(|c| [c, c]).collect(),
        6 => hex.to_string(),
        _ => return None,
    };
    let channel = |i: usize| -> Option<f64> {
        let c = u8::from_str_radix(hex.get(i..i + 2)?, 16).ok()? as f64 / 255.0;
        Some(if c <= 0.04045 {
            c / 12.92
        } else {
            ((c + 0.055) / 1.055).powf(2.4)
        })
    };
    Some(0.2126 * channel(0)? + 0.7152 * channel(2)? + 0.0722 * channel(4)?)
}

/// The WCAG contrast ratio of two `#hex` colors.
pub fn contrast(a: &str, b: &str) -> Option<f64> {
    let (a, b) = (luminance(a)?, luminance(b)?);
    let (hi, lo) = if a > b { (a, b) } else { (b, a) };
    Some((hi + 0.05) / (lo + 0.05))
}

/// Text that reads on a `#hex` color: white or near-black, whichever contrasts more. Either one
/// reaches 4.5:1 on any color, since their contrasts with it multiply to 21:1 over 1.06.
pub fn on_color(color: &str) -> Option<String> {
    let l = luminance(color)?;
    Some(
        if 1.05 / (l + 0.05) >= (l + 0.05) / 0.053 {
            "#ffffff"
        } else {
            "#0a0a0a"
        }
        .into(),
    )
}

/// The starters `"spacepress/styles"` exports, as the plain objects a config spreads.
pub fn starters() -> Vec<(&'static str, Value)> {
    let palette = |light: (&str, &str), dark: (&str, &str)| {
        json!({ "colors": {
            "light": { "primary": light.0, "primaryForeground": light.1, "ring": light.0 },
            "dark": { "primary": dark.0, "primaryForeground": dark.1, "ring": dark.0 }
        } })
    };
    let gray = |g: [&str; 11]| {
        json!({ "colors": {
            "light": {
                "foreground": g[10], "cardForeground": g[10], "popoverForeground": g[10],
                "primary": g[9], "primaryForeground": g[0], "secondary": g[1], "secondaryForeground": g[9],
                "muted": g[1], "mutedForeground": g[6], "accent": g[1], "accentForeground": g[9],
                "border": g[2], "input": g[2], "ring": g[4]
            },
            "dark": {
                "background": g[10], "foreground": g[0], "card": g[9], "cardForeground": g[0],
                "popover": g[9], "popoverForeground": g[0], "primary": g[2], "primaryForeground": g[9],
                "secondary": g[8], "secondaryForeground": g[0], "muted": g[8], "mutedForeground": g[4],
                "accent": g[8], "accentForeground": g[0], "border": g[8], "input": g[8], "ring": g[5]
            }
        } })
    };
    vec![
        ("defaultStyle", json!({})),
        (
            "editorial",
            json!({
                "radius": "sm",
                "fonts": {
                    "sans": "\"Source Sans 3\", ui-sans-serif, system-ui, sans-serif",
                    "heading": "Fraunces, Georgia, serif",
                    "mono": "\"IBM Plex Mono\", ui-monospace, monospace"
                },
                "layout": { "contentWidth": "42rem", "wideWidth": "64rem" },
                "colors": {
                    "light": { "background": "#fffdf8", "foreground": "#1c1917", "primary": "#9a3412", "primaryForeground": "#ffffff", "ring": "#9a3412", "muted": "#f5f0e6", "mutedForeground": "#57534e", "border": "#e7e0d2", "input": "#e7e0d2" },
                    "dark": { "background": "#1c1917", "foreground": "#fafaf9", "primary": "#fdba74", "primaryForeground": "#1c1917", "ring": "#fdba74", "muted": "#292524", "mutedForeground": "#a8a29e", "border": "#44403c", "input": "#44403c" }
                }
            }),
        ),
        (
            "studio",
            json!({
                "appearance": "system",
                "radius": "lg",
                "fonts": { "sans": "Inter, ui-sans-serif, system-ui, sans-serif", "mono": "\"JetBrains Mono\", ui-monospace, monospace" },
                "layout": { "contentWidth": "48rem", "wideWidth": "80rem" },
                "colors": {
                    "light": { "primary": "#4f46e5", "primaryForeground": "#ffffff", "ring": "#4f46e5", "accent": "#eef2ff", "accentForeground": "#312e81" },
                    "dark": { "background": "#09090b", "card": "#18181b", "popover": "#18181b", "primary": "#818cf8", "primaryForeground": "#1e1b4b", "ring": "#818cf8", "accent": "#27272a", "accentForeground": "#fafafa", "border": "#27272a", "input": "#27272a" }
                }
            }),
        ),
        (
            "docs",
            json!({
                "appearance": "system",
                "radius": "md",
                "fonts": { "sans": "Inter, ui-sans-serif, system-ui, sans-serif", "mono": "\"JetBrains Mono\", ui-monospace, monospace" },
                "layout": { "contentWidth": "46rem", "wideWidth": "72rem" },
                "colors": {
                    "light": { "primary": "#0f766e", "primaryForeground": "#ffffff", "ring": "#0f766e" },
                    "dark": { "primary": "#5eead4", "primaryForeground": "#042f2e", "ring": "#5eead4" }
                }
            }),
        ),
        (
            "slate",
            gray([
                "#f8fafc", "#f1f5f9", "#e2e8f0", "#cbd5e1", "#94a3b8", "#64748b", "#475569", "#334155", "#1e293b",
                "#0f172a", "#020617",
            ]),
        ),
        (
            "zinc",
            gray([
                "#fafafa", "#f4f4f5", "#e4e4e7", "#d4d4d8", "#a1a1aa", "#71717a", "#52525b", "#3f3f46", "#27272a",
                "#18181b", "#09090b",
            ]),
        ),
        (
            "stone",
            gray([
                "#fafaf9", "#f5f5f4", "#e7e5e4", "#d6d3d1", "#a8a29e", "#78716c", "#57534e", "#44403c", "#292524",
                "#1c1917", "#0c0a09",
            ]),
        ),
        ("indigo", palette(("#4f46e5", "#ffffff"), ("#818cf8", "#1e1b4b"))),
        ("emerald", palette(("#047857", "#ffffff"), ("#34d399", "#022c22"))),
        ("amber", palette(("#b45309", "#ffffff"), ("#fbbf24", "#1c1917"))),
        ("rose", palette(("#e11d48", "#ffffff"), ("#fb7185", "#1c0a0f"))),
    ]
}

/// The families WordPress.com's font CDN serves (`fonts-api.wp.com/css2`, checked 2026-11-30): what
/// the sign-in screen may load. Anything else falls back to the system stack there.
pub const LOGIN_FONTS: &[&str] = &[
    "Abril Fatface",
    "Albert Sans",
    "Alegreya",
    "Archivo",
    "Arvo",
    "Atkinson Hyperlegible",
    "Barlow",
    "Bebas Neue",
    "Bitter",
    "Bricolage Grotesque",
    "Cabin",
    "Cardo",
    "Commissioner",
    "Cormorant Garamond",
    "Crimson Pro",
    "Crimson Text",
    "DM Mono",
    "DM Sans",
    "DM Serif Display",
    "Domine",
    "EB Garamond",
    "Epilogue",
    "Figtree",
    "Fira Code",
    "Fira Sans",
    "Fraunces",
    "Geist",
    "Geist Mono",
    "Hanken Grotesk",
    "IBM Plex Mono",
    "IBM Plex Sans",
    "IBM Plex Serif",
    "Inconsolata",
    "Instrument Serif",
    "Inter",
    "JetBrains Mono",
    "Josefin Sans",
    "Karla",
    "Lato",
    "Lexend",
    "Libre Baskerville",
    "Libre Caslon Text",
    "Libre Franklin",
    "Literata",
    "Lora",
    "Manrope",
    "Merriweather",
    "Merriweather Sans",
    "Montserrat",
    "Mulish",
    "Newsreader",
    "Noto Sans",
    "Noto Serif",
    "Nunito",
    "Onest",
    "Open Sans",
    "Oswald",
    "Outfit",
    "Overpass",
    "Playfair Display",
    "Plus Jakarta Sans",
    "Poppins",
    "PT Sans",
    "PT Serif",
    "Public Sans",
    "Raleway",
    "Red Hat Display",
    "Red Hat Mono",
    "Roboto",
    "Roboto Mono",
    "Rokkitt",
    "Rubik",
    "Schibsted Grotesk",
    "Sora",
    "Source Code Pro",
    "Source Sans 3",
    "Source Serif 4",
    "Space Grotesk",
    "Space Mono",
    "Spectral",
    "Syne",
    "Ubuntu Mono",
    "Unbounded",
    "Urbanist",
    "Work Sans",
];

const LOGIN_CDN: &str = "https://fonts-api.wp.com/css2";

/// The first family of a font stack, unquoted: `"Source Sans 3", sans-serif` is `Source Sans 3`.
fn first_family(stack: &str) -> &str {
    stack.split(',').next().unwrap_or("").trim().trim_matches(['"', '\''])
}

/// What the sign-in screen loads for the style's fonts: one `fonts-api.wp.com` stylesheet per
/// allowed family, and each slot's stack, which is the system fallback when its family isn't allowed.
pub fn login_fonts(style: &Resolved) -> Value {
    let mut stylesheets: Vec<String> = Vec::new();
    let mut families = serde_json::Map::new();
    for (slot, stack, fallback) in [
        ("sans", &style.sans, "system-ui, -apple-system, sans-serif"),
        ("heading", &style.heading, "Georgia, serif"),
        ("mono", &style.mono, "ui-monospace, monospace"),
    ] {
        let family = first_family(stack);
        let allowed = LOGIN_FONTS.iter().find(|f| f.eq_ignore_ascii_case(family));
        let value = match allowed {
            Some(family) => {
                let url = format!(
                    "{LOGIN_CDN}?family={}:wght@400;600;700&display=swap",
                    family.replace(' ', "+")
                );
                if !stylesheets.contains(&url) {
                    stylesheets.push(url);
                }
                // A heading set in a sans family falls back to the sans stack, not Georgia.
                let serif = stack.contains("serif") && !stack.contains("sans-serif");
                let fallback = if slot == "heading" && !serif {
                    "system-ui, -apple-system, sans-serif"
                } else {
                    fallback
                };
                format!("'{family}', {fallback}")
            }
            None => fallback.to_string(),
        };
        families.insert(slot.into(), Value::String(value));
    }
    json!({ "stylesheets": stylesheets, "families": families })
}

#[cfg(test)]
mod tests {
    use super::*;

    fn config(value: Value) -> Config {
        Config::from_json(&value).unwrap()
    }

    #[test]
    fn the_base_style_fills_every_role_in_both_modes() {
        let style = Config::default().resolve();
        for colors in [&style.light, &style.dark] {
            assert_eq!(colors.keys().map(String::as_str).collect::<Vec<_>>(), COLOR_TOKENS);
        }
        assert_eq!(style.light["background"], "#ffffff");
        assert_eq!(style.dark["background"], "#0a0a0a");
        assert_eq!(style.radius, "0.625rem");
        assert_eq!(style.appearance, Appearance::Light);
        assert_eq!(style.content_width, "40rem");
    }

    #[test]
    fn every_foreground_reads_on_its_background_in_every_starter() {
        for (name, starter) in starters() {
            let style = config(starter).resolve();
            for (mode, colors) in [("light", &style.light), ("dark", &style.dark)] {
                for role in [
                    "background",
                    "card",
                    "popover",
                    "primary",
                    "secondary",
                    "muted",
                    "accent",
                    "destructive",
                ] {
                    let on = if role == "background" {
                        "foreground".to_string()
                    } else {
                        format!("{role}-foreground")
                    };
                    let ratio = contrast(&colors[role], &colors[&on]).unwrap();
                    assert!(ratio >= 4.5, "{name} {mode} {on} on {role}: {ratio:.2}");
                }
            }
        }
    }

    #[test]
    fn overrides_go_over_the_base_and_pick_readable_text() {
        let style = config(json!({
            "colors": {
                "light": { "primary": "#facc15", "accent": "#1e3a8a", "muted": "oklch(0.97 0 0)" },
                "dark": { "background": "#ffffff" }
            },
            "radius": "lg",
            "fonts": { "sans": "Inter, sans-serif", "mono": "JetBrains Mono" },
            "layout": { "contentWidth": "44rem" },
            "tokens": { "sidebar": "#f8fafc" }
        }))
        .resolve();
        assert_eq!(style.light["primary"], "#facc15");
        assert_eq!(style.light["primary-foreground"], "#0a0a0a", "yellow takes dark text");
        assert_eq!(style.light["ring"], "#facc15");
        assert_eq!(style.light["accent-foreground"], "#ffffff", "navy takes white text");
        assert_eq!(style.light["muted"], "oklch(0.97 0 0)");
        assert_eq!(
            style.light["muted-foreground"], "#525252",
            "a color it can't read keeps the base text"
        );
        assert_eq!(style.dark["primary"], "#e5e5e5", "dark keeps the base primary");
        assert_eq!(
            style.dark["foreground"], "#0a0a0a",
            "a changed background picks its text"
        );
        assert_eq!(style.radius, "0.75rem");
        assert_eq!(style.heading, "Inter, sans-serif", "headings follow sans unless set");
        assert_eq!(style.content_width, "44rem");
        assert_eq!(style.wide_width, "64rem");
        assert_eq!(style.extra["sidebar"], "#f8fafc");
        // An explicit foreground is kept as written.
        let set = config(json!({ "colors": { "light": { "primary": "#facc15", "primaryForeground": "#ffffff" } } }))
            .resolve();
        assert_eq!(set.light["primary-foreground"], "#ffffff");
        for (radius, value) in [
            ("none", "0rem"),
            ("sm", "0.25rem"),
            ("md", "0.5rem"),
            ("xl", "1rem"),
            ("full", "9999px"),
            ("4px", "4px"),
        ] {
            assert_eq!(config(json!({ "radius": radius })).resolve().radius, value);
        }
    }

    #[test]
    fn starters_compose_with_spread() {
        let studio = starters().into_iter().find(|(n, _)| *n == "studio").unwrap().1;
        let mut composed = studio.clone();
        composed["colors"]["light"]["primary"] = json!("#0f766e");
        let style = config(composed).resolve();
        assert_eq!(style.light["primary"], "#0f766e");
        assert_eq!(style.appearance, Appearance::System);
        assert_eq!(style.light["accent"], "#eef2ff", "the rest of the starter stays");
    }

    #[test]
    fn style_mistakes_are_named() {
        for (value, says) in [
            (json!([]), "`style` must be an object"),
            (json!({ "preset": "zinc" }), "style has no option `preset`"),
            (json!({ "appearance": "auto" }), "style.appearance is"),
            (json!({ "colors": { "dim": {} } }), "style.colors has no `dim`"),
            (
                json!({ "colors": { "light": { "brand": "#000" } } }),
                "has no `brand`; the roles are",
            ),
            (
                json!({ "colors": { "light": { "card-foreground": "#000" } } }),
                "has no `card-foreground`",
            ),
            (
                json!({ "colors": { "light": { "primary": 3 } } }),
                "style.colors.light.primary must be a string",
            ),
            (
                json!({ "radius": "red; } body { display: none" }),
                "isn't a single CSS value",
            ),
            (json!({ "radius": "</style>" }), "isn't a single CSS value"),
            (json!({ "radius": "1px /* x */" }), "isn't a single CSS value"),
            (json!({ "radius": "1px !important" }), "isn't a single CSS value"),
            (json!({ "radius": "" }), "1 to 200 characters"),
            (json!({ "tokens": { "sidebar": ")" } }), "closes nothing"),
            (
                json!({ "tokens": { "sidebar": "calc(1px" } }),
                "leaves a quote or bracket open",
            ),
            (json!({ "tokens": { "sidebar": "a]" } }), "closes nothing"),
            (
                json!({ "fonts": { "sans": "\"Inter, sans-serif" } }),
                "leaves a quote or bracket open",
            ),
            (json!({ "fonts": { "serif": "Georgia" } }), "style.fonts has no `serif`"),
            (json!({ "layout": { "width": "1px" } }), "style.layout has no `width`"),
            (json!({ "tokens": { "Brand": "#000" } }), "a token name is lowercase"),
            (
                json!({ "tokens": { "wp-x": "#000" } }),
                "a name SpacePress or WordPress sets",
            ),
            (
                json!({ "tokens": { "primary": "#000" } }),
                "a name SpacePress or WordPress sets",
            ),
        ] {
            let error = Config::from_json(&value).unwrap_err();
            assert!(error.contains(says), "{value}: {error}");
        }
        for ok in [
            "oklch(0.6 0.2 260)",
            "calc(var(--radius) - 2px)",
            "\"Source Sans 3\", sans-serif",
            "'a)b', serif",
            "color-mix(in srgb, red 20%, blue)",
        ] {
            assert_eq!(css_value(ok, "x").unwrap(), ok);
        }
    }

    #[test]
    fn appearance_takes_its_three_names() {
        for (value, appearance) in [
            ("light", Appearance::Light),
            ("dark", Appearance::Dark),
            ("system", Appearance::System),
        ] {
            assert_eq!(config(json!({ "appearance": value })).appearance, appearance);
        }
    }

    #[test]
    fn login_fonts_load_only_from_the_wordpress_com_cdn() {
        let style = config(json!({ "fonts": {
            "sans": "\"Source Sans 3\", sans-serif",
            "heading": "Fraunces, Georgia, serif",
            "mono": "\"Berkeley Mono\", monospace"
        } }))
        .resolve();
        let fonts = login_fonts(&style);
        assert_eq!(
            fonts["stylesheets"],
            json!([
                "https://fonts-api.wp.com/css2?family=Source+Sans+3:wght@400;600;700&display=swap",
                "https://fonts-api.wp.com/css2?family=Fraunces:wght@400;600;700&display=swap"
            ])
        );
        assert_eq!(
            fonts["families"]["sans"],
            "'Source Sans 3', system-ui, -apple-system, sans-serif"
        );
        assert_eq!(fonts["families"]["heading"], "'Fraunces', Georgia, serif");
        assert_eq!(
            fonts["families"]["mono"], "ui-monospace, monospace",
            "a font the CDN doesn't serve falls back"
        );
        let system = login_fonts(&Config::default().resolve());
        assert_eq!(system["stylesheets"], json!([]));
        assert_eq!(system["families"]["sans"], "system-ui, -apple-system, sans-serif");
        // The same family in two slots loads once.
        let inter = login_fonts(&config(json!({ "fonts": { "sans": "Inter", "heading": "Inter" } })).resolve());
        assert_eq!(inter["stylesheets"].as_array().unwrap().len(), 1);
        assert_eq!(
            inter["families"]["heading"],
            "'Inter', system-ui, -apple-system, sans-serif"
        );
    }
}
