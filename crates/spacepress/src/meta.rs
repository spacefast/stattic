//! `defineConfig({ meta })`: the site's public identity, the part of a Space anyone may see even when
//! the Space itself is private. Its title, description, logo, favicon and Open Graph image go in every
//! page's `<head>`, on the sign-in and access screens, and in the manifest's `meta` entry for a host.
//!
//! An image is an `https://` URL, a file under `public/` (served where it is, `/favicon.ico`), or any
//! other image file in the project, which the build copies into the app plugin's assets named by a
//! hash of its bytes. Without `favicon` or `ogImage` the build looks for the conventional files
//! ([`FAVICONS`], [`OG_IMAGES`]). Paths stay inside the project. The module does no I/O: the caller
//! reads files through a closure, so native builds, the browser and a host share one validator.

use serde_json::{Value, json};
use std::path::{Component, Path, PathBuf};

/// The image types a logo, favicon or Open Graph image may be.
pub const IMAGE_EXTENSIONS: &[&str] = &["svg", "png", "jpg", "jpeg", "webp", "avif", "ico", "gif"];

/// Where the build looks for a favicon when `meta.favicon` is left out, in order. `{dir}` is the
/// project's SpacePress directory (`sp`).
pub const FAVICONS: &[&str] = &[
    "favicon.ico",
    "favicon.svg",
    "favicon.png",
    "public/favicon.ico",
    "public/favicon.svg",
    "public/favicon.png",
    "{dir}/app/favicon.ico",
    "{dir}/app/icon.svg",
    "{dir}/app/icon.png",
];

/// Where the build looks for an Open Graph image when `meta.ogImage` is left out, in order.
pub const OG_IMAGES: &[&str] = &["opengraph-image.png", "public/opengraph-image.png", "public/og.png"];

/// `defineConfig({ meta })` as written.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct Config {
    pub title: Option<String>,
    pub description: Option<String>,
    pub logo: Option<String>,
    pub favicon: Option<String>,
    pub og_image: Option<String>,
}

/// Where a resolved image is served from.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Image {
    /// An `https://` URL, as written.
    Url(String),
    /// A file under `public/`, by its site path (`/favicon.ico`).
    Public(String),
    /// A project file copied into the app plugin's assets: its asset file name and bytes.
    Asset { file: String, bytes: Vec<u8> },
}

impl Image {
    /// The manifest's and schema.php's entry: `{ url, kind, asset? }`. An asset's `url` is its path
    /// below the app plugin (`sp/app/assets/<file>`); the runtime makes it absolute.
    pub fn json(&self) -> Value {
        match self {
            Image::Url(url) => json!({ "kind": "url", "url": url }),
            Image::Public(path) => json!({ "kind": "public", "url": path }),
            Image::Asset { file, .. } => {
                json!({ "kind": "asset", "url": format!("{}/{file}", crate::assets::DIR), "asset": file })
            }
        }
    }
}

/// `defineConfig({ meta })` resolved.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct Resolved {
    pub title: Option<String>,
    pub description: Option<String>,
    pub logo: Option<Image>,
    pub favicon: Option<Image>,
    pub og_image: Option<Image>,
}

impl Resolved {
    pub fn is_empty(&self) -> bool {
        *self == Resolved::default()
    }

    /// The manifest's `meta` entry; schema.php carries the same.
    pub fn json(&self) -> Value {
        let mut out = serde_json::Map::new();
        for (key, value) in [("title", &self.title), ("description", &self.description)] {
            if let Some(value) = value {
                out.insert(key.into(), Value::String(value.clone()));
            }
        }
        for (key, image) in [
            ("logo", &self.logo),
            ("favicon", &self.favicon),
            ("ogImage", &self.og_image),
        ] {
            if let Some(image) = image {
                out.insert(key.into(), image.json());
            }
        }
        Value::Object(out)
    }

    /// The managed copies to ship in the app plugin's assets.
    pub fn assets(&self) -> impl Iterator<Item = (&str, &[u8])> {
        [&self.logo, &self.favicon, &self.og_image]
            .into_iter()
            .flatten()
            .filter_map(|image| match image {
                Image::Asset { file, bytes } => Some((file.as_str(), bytes.as_slice())),
                _ => None,
            })
    }
}

fn text(value: &Value, what: &str, max: usize) -> Result<Option<String>, String> {
    match value {
        Value::Null => Ok(None),
        Value::String(s) if s.trim().is_empty() => Err(format!("meta.{what} is empty; leave it out instead")),
        Value::String(s) if s.chars().count() > max => Err(format!("meta.{what} is longer than {max} characters")),
        Value::String(s) if s.chars().any(char::is_control) => Err(format!("meta.{what} holds a control character")),
        Value::String(s) => Ok(Some(s.trim().to_string())),
        other => Err(format!("meta.{what} must be a string, not {other}")),
    }
}

impl Config {
    /// Reads the config's `meta` value (static data, as `defineConfig` evaluated it).
    pub fn from_json(value: &Value) -> Result<Config, String> {
        const KEYS: &str = "title, description, logo, favicon, ogImage";
        let object = match value {
            Value::Null => return Ok(Config::default()),
            Value::Object(o) => o,
            _ => return Err(format!("`meta` must be an object: {{ {KEYS} }}")),
        };
        let mut config = Config::default();
        for (key, v) in object {
            match key.as_str() {
                "title" => config.title = text(v, "title", 200)?,
                "description" => config.description = text(v, "description", 500)?,
                "logo" => config.logo = text(v, "logo", 2048)?,
                "favicon" => config.favicon = text(v, "favicon", 2048)?,
                "ogImage" => config.og_image = text(v, "ogImage", 2048)?,
                other => return Err(format!("meta has no option `{other}`; use {KEYS}")),
            }
        }
        Ok(config)
    }

    /// Resolves each image: `read` returns a project file's bytes by its path relative to the project
    /// root, or `None` when there is no such file. `dir` is the SpacePress directory (`sp`).
    pub fn resolve(&self, dir: &str, read: impl Fn(&str) -> Option<Vec<u8>>) -> Result<Resolved, String> {
        let discover = |candidates: &[&str]| -> Option<String> {
            candidates
                .iter()
                .map(|c| {
                    if dir == "." {
                        c.replace("{dir}/", "").replace("{dir}", ".")
                    } else {
                        c.replace("{dir}", dir)
                    }
                })
                .find(|c| read(c).is_some())
        };
        let favicon = self.favicon.clone().or_else(|| discover(FAVICONS));
        let og_image = self.og_image.clone().or_else(|| discover(OG_IMAGES));
        Ok(Resolved {
            title: self.title.clone(),
            description: self.description.clone(),
            logo: self.logo.as_deref().map(|s| image(s, "logo", &read)).transpose()?,
            favicon: favicon.as_deref().map(|s| image(s, "favicon", &read)).transpose()?,
            og_image: og_image.as_deref().map(|s| image(s, "og", &read)).transpose()?,
        })
    }
}

/// A project-relative path with no `..`, no root, and no empty or `.` segments: `./public/a.svg` is
/// `public/a.svg`. A backslash is refused outright: on Unix it is part of a name, so `..\\x` would
/// pass as one component and then read as `../x`.
fn project_path(spec: &str) -> Option<String> {
    if spec.contains('\\') {
        return None;
    }
    let path = Path::new(spec);
    let mut out = PathBuf::new();
    for component in path.components() {
        match component {
            Component::CurDir => {}
            Component::Normal(part) => out.push(part),
            _ => return None,
        }
    }
    let out = out.to_str()?.to_string();
    (!out.is_empty()).then_some(out)
}

fn image(spec: &str, role: &str, read: &impl Fn(&str) -> Option<Vec<u8>>) -> Result<Image, String> {
    let key = match role {
        "og" => "ogImage",
        other => other,
    };
    if let Some(rest) = spec.strip_prefix("https://") {
        if rest.is_empty()
            || rest.starts_with('/')
            || spec.chars().any(|c| c.is_whitespace() || matches!(c, '"' | '<' | '>'))
        {
            return Err(format!("meta.{key} `{spec}` isn't a URL"));
        }
        return Ok(Image::Url(spec.to_string()));
    }
    if let Some((scheme, _)) = spec.split_once(':')
        && !scheme.is_empty()
        && scheme
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || matches!(c, '+' | '-' | '.'))
    {
        return Err(format!(
            "meta.{key} uses `{scheme}:`; give an https:// URL or a file in the project"
        ));
    }
    let Some(rel) = project_path(spec) else {
        return Err(format!(
            "meta.{key} `{spec}` leaves the project; give a path inside it, such as ./public/{}",
            if role == "og" { "og.png" } else { "favicon.svg" }
        ));
    };
    let ext = rel
        .rsplit_once('.')
        .map(|(_, e)| e.to_ascii_lowercase())
        .unwrap_or_default();
    if !IMAGE_EXTENSIONS.contains(&ext.as_str()) {
        return Err(format!(
            "meta.{key} `{spec}` isn't an image; use {}",
            IMAGE_EXTENSIONS.join(", ")
        ));
    }
    let Some(bytes) = read(&rel) else {
        return Err(format!("meta.{key} `{spec}` doesn't exist"));
    };
    if let Some(public) = rel.strip_prefix("public/")
        && crate::assets::root_public_path(public)
    {
        return Ok(Image::Public(format!("/{public}")));
    }
    use sha2::Digest;
    let hash = crate::hex(&sha2::Sha256::digest(&bytes)[..6]);
    Ok(Image::Asset {
        file: format!("meta-{role}-{hash}.{ext}"),
        bytes,
    })
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::BTreeMap;

    fn files(list: &[(&str, &[u8])]) -> impl Fn(&str) -> Option<Vec<u8>> {
        let map: BTreeMap<String, Vec<u8>> = list.iter().map(|(p, b)| (p.to_string(), b.to_vec())).collect();
        move |path: &str| map.get(path).cloned()
    }

    fn config(value: Value) -> Config {
        Config::from_json(&value).unwrap()
    }

    #[test]
    fn explicit_images_resolve_by_where_they_live() {
        let read = files(&[
            ("logo.svg", b"<svg/>"),
            ("public/favicon.svg", b"svg"),
            ("assets/og.png", b"png"),
        ]);
        let meta = config(json!({
            "title": "  Kitchen  ",
            "description": "Recipes",
            "logo": "./logo.svg",
            "favicon": "./public/favicon.svg",
            "ogImage": "assets/og.png"
        }))
        .resolve("sp", read)
        .unwrap();
        assert_eq!(meta.title.as_deref(), Some("Kitchen"));
        assert_eq!(meta.favicon, Some(Image::Public("/favicon.svg".into())));
        let Some(Image::Asset { file, bytes }) = &meta.logo else {
            panic!("{meta:?}")
        };
        assert!(file.starts_with("meta-logo-") && file.ends_with(".svg"), "{file}");
        assert_eq!(bytes, b"<svg/>");
        let Some(Image::Asset { file: og, .. }) = &meta.og_image else {
            panic!()
        };
        assert!(og.starts_with("meta-og-") && og.ends_with(".png"));
        assert_eq!(meta.assets().count(), 2, "public files aren't copied");
        let json = meta.json();
        assert_eq!(json["favicon"], json!({ "kind": "public", "url": "/favicon.svg" }));
        assert_eq!(json["logo"]["kind"], "asset");
        assert_eq!(json["logo"]["url"], format!("sp/app/assets/{file}"));
        assert_eq!(json["logo"]["asset"], file.as_str());
        let url = config(json!({ "logo": "https://cdn.example.com/logo.svg" }))
            .resolve("sp", files(&[]))
            .unwrap();
        assert_eq!(
            url.json()["logo"],
            json!({ "kind": "url", "url": "https://cdn.example.com/logo.svg" })
        );
    }

    #[test]
    fn a_public_file_the_site_root_does_not_serve_is_copied() {
        // WordPress answers /favicon.ico itself, so public/favicon.ico isn't linked at the root.
        let meta = config(json!({ "favicon": "public/favicon.ico" }))
            .resolve("sp", files(&[("public/favicon.ico", b"i")]))
            .unwrap();
        assert!(
            matches!(&meta.favicon, Some(Image::Asset { file, .. }) if file.starts_with("meta-favicon-") && file.ends_with(".ico"))
        );
    }

    #[test]
    fn the_same_bytes_get_the_same_asset_name() {
        let a = config(json!({ "logo": "a.png" }))
            .resolve("sp", files(&[("a.png", b"x")]))
            .unwrap();
        let b = config(json!({ "logo": "b/c.png" }))
            .resolve("sp", files(&[("b/c.png", b"x")]))
            .unwrap();
        let c = config(json!({ "logo": "a.png" }))
            .resolve("sp", files(&[("a.png", b"y")]))
            .unwrap();
        assert_eq!(a.json()["logo"], b.json()["logo"]);
        assert_ne!(a.json()["logo"], c.json()["logo"]);
    }

    #[test]
    fn favicons_and_og_images_are_found_in_order() {
        let read = files(&[
            ("public/favicon.svg", b"s"),
            ("sp/app/icon.png", b"p"),
            ("public/og.png", b"o"),
        ]);
        let meta = Config::default().resolve("sp", read).unwrap();
        assert_eq!(meta.favicon, Some(Image::Public("/favicon.svg".into())));
        assert_eq!(meta.og_image, Some(Image::Public("/og.png".into())));
        let root = Config::default()
            .resolve(
                "site",
                files(&[("site/app/icon.svg", b"s"), ("opengraph-image.png", b"o")]),
            )
            .unwrap();
        assert!(
            matches!(&root.favicon, Some(Image::Asset { file, .. }) if file.starts_with("meta-favicon-") && file.ends_with(".svg"))
        );
        assert!(matches!(&root.og_image, Some(Image::Asset { .. })));
        let first = Config::default()
            .resolve("sp", files(&[("favicon.ico", b"i"), ("public/favicon.ico", b"p")]))
            .unwrap();
        assert!(
            matches!(&first.favicon, Some(Image::Asset { file, .. }) if file.ends_with(".ico")),
            "the root file wins"
        );
        assert!(Config::default().resolve("sp", files(&[])).unwrap().is_empty());
        let root_dir = Config::default()
            .resolve(".", files(&[("app/icon.svg", b"s")]))
            .unwrap();
        assert!(
            matches!(&root_dir.favicon, Some(Image::Asset { file, .. }) if file.starts_with("meta-favicon-") && file.ends_with(".svg")),
            "dir='.' should discover app/icon.svg without a './' prefix"
        );
    }

    #[test]
    fn meta_mistakes_are_named() {
        let read = files(&[("notes.txt", b"t"), ("logo.svg", b"s")]);
        for (value, says) in [
            (json!([]), "`meta` must be an object"),
            (json!({ "name": "x" }), "meta has no option `name`"),
            (json!({ "title": 3 }), "meta.title must be a string"),
            (json!({ "title": " " }), "meta.title is empty"),
            (json!({ "title": "a\u{0}b" }), "control character"),
            (json!({ "logo": "../logo.svg" }), "leaves the project"),
            (json!({ "logo": "/etc/logo.svg" }), "leaves the project"),
            (json!({ "logo": "..\\..\\home\\u\\photo.png" }), "leaves the project"),
            (json!({ "logo": "img\\logo.svg" }), "leaves the project"),
            (json!({ "logo": "javascript:alert(1)" }), "uses `javascript:`"),
            (json!({ "logo": "data:image/svg+xml,<svg/>" }), "uses `data:`"),
            (json!({ "logo": "http://example.com/logo.svg" }), "uses `http:`"),
            (json!({ "logo": "file:///etc/passwd" }), "uses `file:`"),
            (json!({ "logo": "https://" }), "isn't a URL"),
            (json!({ "logo": "https://a.test/\"onload" }), "isn't a URL"),
            (json!({ "logo": "notes.txt" }), "isn't an image"),
            (json!({ "favicon": "missing.ico" }), "doesn't exist"),
        ] {
            let error = Config::from_json(&value)
                .and_then(|c| c.resolve("sp", &read))
                .unwrap_err();
            assert!(error.contains(says), "{value}: {error}");
        }
        assert!(Config::from_json(&json!({ "title": "x".repeat(201) })).is_err());
    }
}
