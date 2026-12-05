//! Zero-config Markdown sites: a folder of `.md` files with no `spacepress.config.ts`, no
//! `package.json` and nothing authored under `sp/` builds as a SpacePress site.
//!
//! Nothing the folder holds runs as code. SpacePress writes the project it would otherwise need,
//! in memory, over the real files ([`Overlay`]):
//!
//! - `spacepress.config.ts`: `defineConfig({})`, so the app is named after the folder;
//! - one `sp/app/<route>/page.md` per Markdown file, each a real WordPress Page
//!   ([`crate::content_page`]): the file is its first version, and an edit made on the site is kept
//!   until the file changes again while the Page is unedited;
//! - `sp/app/layout.tsx` and `sp/app/site.css`: a readable column, with a navigation bar once there
//!   is more than one page.
//!
//! Routes: `index.md` (else `README.md`) in a folder is that folder's page; any other file is
//! `/<folder>/<file name>`, lowercased with other characters as `-`. When no file is at `/`, the
//! only page, or else the first top-level one, is the home page. Front matter keys a `page.md`
//! reads (`title`, `description`, `status`, `canonical`, `robots`, `id`) are kept and any other key
//! is dropped. A page with neither a `title` nor a leading `# Heading` is titled from its file name.
//! A relative link to another Markdown file points at its route, and a relative link or image to a
//! static file (`./photo.png`) ships that file as a public file at its path in the folder. Files
//! nothing links to are never published.

use crate::diag::{Code, Diag, Span};
use crate::loader::Fs;
use serde_json::{Map, Value};
use std::collections::{BTreeMap, BTreeSet};
use std::path::{Path, PathBuf};
use std::rc::Rc;

/// Folders a Markdown site never reads pages from: SpacePress's own and the usual tool folders.
const SKIPPED_DIRS: &[&str] = &["node_modules", "public", "emails", "vendor", "target"];

/// A Markdown folder as the project SpacePress writes for it.
pub struct Site {
    /// The generated files, by absolute path below the project.
    pub files: BTreeMap<PathBuf, String>,
    /// Static files the pages link to: (path below the project, real path).
    pub assets: Vec<(String, PathBuf)>,
    /// How many pages the folder has.
    pub pages: usize,
}

struct Page {
    /// The Markdown file, relative to the project, `/`-separated.
    rel: String,
    real: PathBuf,
    segments: Vec<String>,
    /// The front matter, when the file has one, and the body after it.
    front: Option<Map<String, Value>>,
    body: String,
    title: String,
}

impl Page {
    fn route(&self) -> String {
        format!("/{}", self.segments.join("/"))
    }
}

/// Whether `project` is a zero-config Markdown site: no config, no `package.json`, no authored
/// `sp/` files, no code the loader would run anyway (an `emails/` template or Astro's
/// `src/content.config.ts`), and at least one Markdown file. `Ok(None)` when it is not one, so a
/// folder that holds code always builds as a project, never as plain Markdown.
pub fn detect(fs: &dyn Fs, project: &Path) -> Result<Option<Site>, Diag> {
    let root = crate::project_root::ProjectRoot::new(fs, project).map_err(|e| Diag::new(Span::NONE, e.to_string()))?;
    let scoped = root.scoped(fs);
    detect_within(&scoped, root.real())
}

fn detect_within(fs: &dyn Fs, project: &Path) -> Result<Option<Site>, Diag> {
    if fs.exists(&project.join(crate::layout::CONFIG))
        || fs.exists(&project.join("package.json"))
        || fs.exists(&project.join(crate::astro_content::CONFIG))
        || holds_tsx(fs, &project.join(crate::loader::EMAILS_DIR))
    {
        return Ok(None);
    }
    let sp = project.join(crate::layout::ROOT);
    if fs.is_dir(&sp) {
        let entries = fs
            .read_dir(&sp)
            .map_err(|e| Diag::new(Span::NONE, format!("can't read {}: {e}", sp.display())))?;
        let authored = entries.iter().any(|path| {
            let name = path.file_name().unwrap_or_default().to_string_lossy();
            !(name.starts_with('.') || matches!(name.as_ref(), "_generated" | "dist" | "theme.json"))
        });
        if authored {
            return Ok(None);
        }
    }
    let mut files = Vec::new();
    markdown_files(fs, project, project, &mut files)?;
    if files.is_empty() {
        return Ok(None);
    }
    files.sort();
    let mut pages = Vec::new();
    for (rel, real) in files {
        pages.push(read_page(fs, project, rel, real)?);
    }
    place(fs, &mut pages)?;
    let routes: BTreeMap<PathBuf, String> = pages.iter().map(|p| (p.real.clone(), p.route())).collect();
    let mut assets = BTreeSet::new();
    let mut out = BTreeMap::new();
    let app = project.join(crate::layout::ROOT).join(crate::app::APP_DIR);
    for page in &pages {
        let body = rewrite_links(fs, project, page, &routes, &mut assets);
        let mut dir = app.clone();
        dir.extend(&page.segments);
        out.insert(dir.join(crate::content_page::FILE), page_md(page, &body));
    }
    out.insert(
        project.join(crate::layout::CONFIG),
        "// Written by SpacePress for a folder of Markdown files; nothing on disk.\nimport { defineConfig } from \"spacepress\";\n\nexport default defineConfig({});\n".into(),
    );
    out.insert(app.join("layout.tsx"), layout_tsx(&pages));
    out.insert(app.join("site.css"), SITE_CSS.into());
    Ok(Some(Site {
        files: out,
        assets: assets
            .into_iter()
            .map(|rel: String| (rel.clone(), project.join(&rel)))
            .collect(),
        pages: pages.len(),
    }))
}

/// The static files a zero-config site's pages link to, as public files (path, bytes). Empty for
/// any other project.
pub fn public_files(project: &Path) -> std::io::Result<Vec<(String, Vec<u8>)>> {
    let root = crate::project_root::ProjectRoot::new(&crate::loader::Disk, project)?;
    let fs = root.scoped(&crate::loader::Disk);
    let Some(site) = detect_within(&fs, root.real()).map_err(|d| std::io::Error::other(d.message))? else {
        return Ok(Vec::new());
    };
    site.assets
        .into_iter()
        .map(|(rel, real)| Ok((rel, fs.read(&real)?)))
        .collect()
}

/// Whether `dir` holds a `.tsx` file at any depth, walked as the loader finds email templates: never
/// through a symlink, so a link cycle can't loop and a file only a link reaches doesn't count.
fn holds_tsx(fs: &dyn Fs, dir: &Path) -> bool {
    if fs.is_symlink(dir) {
        return false;
    }
    let mut stack = vec![dir.to_path_buf()];
    while let Some(dir) = stack.pop() {
        if !fs.is_dir(&dir) {
            continue;
        }
        for path in fs.read_dir(&dir).unwrap_or_default() {
            if fs.is_symlink(&path) {
                continue;
            }
            if fs.is_dir(&path) {
                stack.push(path);
            } else if path.extension().is_some_and(|e| e.eq_ignore_ascii_case("tsx")) {
                return true;
            }
        }
    }
    false
}

fn markdown_files(fs: &dyn Fs, project: &Path, dir: &Path, out: &mut Vec<(String, PathBuf)>) -> Result<(), Diag> {
    let entries = fs
        .read_dir(dir)
        .map_err(|e| Diag::new(Span::NONE, format!("can't read {}: {e}", dir.display())))?;
    for path in entries {
        let name = path.file_name().unwrap_or_default().to_string_lossy().into_owned();
        if name.starts_with(['.', '_']) || fs.is_symlink(&path) {
            continue;
        }
        if fs.is_dir(&path) {
            let top = dir == project && (name == crate::layout::ROOT || SKIPPED_DIRS.contains(&name.as_str()));
            if !top && name != "node_modules" {
                markdown_files(fs, project, &path, out)?;
            }
        } else if path.extension().is_some_and(|e| e.eq_ignore_ascii_case("md")) && fs.is_file(&path) {
            let rel = path
                .strip_prefix(project)
                .unwrap_or(&path)
                .to_string_lossy()
                .replace('\\', "/");
            out.push((rel, path));
        }
    }
    Ok(())
}

/// A Diag at `line` of the Markdown file itself.
fn at(real: &Path, text: &str, line: usize, message: impl Into<String>) -> Diag {
    let file = crate::diag::register_file(real, text);
    let start = text
        .split_inclusive('\n')
        .take(line.saturating_sub(1))
        .map(str::len)
        .sum::<usize>() as u32;
    Diag::new(
        Span {
            file,
            start,
            end: start,
        },
        message,
    )
    .code(Code::Schema)
}

fn read_page(fs: &dyn Fs, project: &Path, rel: String, real: PathBuf) -> Result<Page, Diag> {
    let text = fs
        .read_to_string(&real)
        .map_err(|e| Diag::new(Span::NONE, format!("can't read {rel}: {e}")))?
        .replace("\r\n", "\n");
    let (front, body) = if text.starts_with("---\n") {
        let doc = crate::sync::front_matter::parse_document(&text).map_err(|e| at(&real, &text, e.line, e.message))?;
        let kept: Map<String, Value> = doc
            .front
            .into_iter()
            .filter(|(key, _)| crate::content_page::KEYS.contains(&key.as_str()))
            .collect();
        (Some(kept), doc.body)
    } else {
        (None, text.clone())
    };
    let path = Path::new(&rel);
    let stem = path.file_stem().unwrap_or_default().to_string_lossy().into_owned();
    let index = matches!(stem.to_ascii_lowercase().as_str(), "index" | "readme");
    let mut segments = Vec::new();
    for part in path.parent().into_iter().flat_map(Path::components) {
        segments.push(segment(&real, &text, &part.as_os_str().to_string_lossy())?);
    }
    if !index {
        segments.push(segment(&real, &text, &stem)?);
    }
    let title = match front.as_ref().and_then(|f| f.get("title")) {
        Some(Value::String(t)) if !t.trim().is_empty() => t.trim().to_string(),
        _ => match crate::content_page::leading_heading(&body) {
            Some((heading, _)) => heading,
            None => {
                // An index page is named after its folder, and the folder's root after the project.
                let named = if index {
                    path.parent()
                        .and_then(Path::file_name)
                        .or_else(|| project.file_name())
                        .map(|n| n.to_string_lossy().into_owned())
                        .unwrap_or(stem)
                } else {
                    stem
                };
                humanize(&named)
            }
        },
    };
    Ok(Page {
        rel,
        real,
        segments,
        front,
        body,
        title,
    })
}

/// One URL segment from a file or folder name: `Install Guide` is `install-guide`.
fn segment(real: &Path, text: &str, name: &str) -> Result<String, Diag> {
    if !name.chars().any(|c| c.is_ascii_alphanumeric()) {
        return Err(
            at(real, text, 1, format!("`{name}` has no letters or digits for its URL"))
                .help("rename it with ASCII letters or digits, or add `_` in front of its name to leave it out"),
        );
    }
    Ok(crate::extract::slugify_name(name))
}

/// `getting_started` reads `Getting started`.
fn humanize(name: &str) -> String {
    let words = name.replace(['-', '_'], " ");
    let words = words.split_whitespace().collect::<Vec<_>>().join(" ");
    let mut chars = words.chars();
    match chars.next() {
        Some(first) => first.to_uppercase().chain(chars).collect(),
        None => "Home".into(),
    }
}

/// Settles each page's URL: `index.md` over `README.md` in a folder, a home page when none is at
/// `/`, and one file per URL.
fn place(fs: &dyn Fs, pages: &mut [Page]) -> Result<(), Diag> {
    // `index.md` and `README.md` in one folder: the README keeps its own name.
    let indexes: BTreeSet<Vec<String>> = pages
        .iter()
        .filter(|p| {
            p.rel
                .rsplit('/')
                .next()
                .is_some_and(|n| n.eq_ignore_ascii_case("index.md"))
        })
        .map(|p| p.segments.clone())
        .collect();
    for page in pages.iter_mut() {
        let name = page.rel.rsplit('/').next().unwrap_or_default();
        if name.eq_ignore_ascii_case("readme.md") && indexes.contains(&page.segments) {
            page.segments.push("readme".into());
        }
    }
    if !pages.iter().any(|p| p.segments.is_empty()) {
        let home = pages.iter().position(|p| !p.rel.contains('/')).unwrap_or(0);
        pages[home].segments.clear();
    }
    let mut seen: BTreeMap<String, &str> = BTreeMap::new();
    for page in pages.iter() {
        if let Some(other) = seen.insert(page.route(), &page.rel) {
            let text = fs.read_to_string(&page.real).unwrap_or_default();
            return Err(at(
                &page.real,
                &text,
                1,
                format!("{other} and {} both serve {}", page.rel, page.route()),
            )
            .help("rename one of them; a URL has one page"));
        }
    }
    Ok(())
}

/// A URL a Markdown link names that is a file in the folder: not absolute, no scheme, no fragment only.
fn local_target(project: &Path, page: &Page, url: &str) -> Option<PathBuf> {
    let path = url.split(['#', '?']).next()?;
    if path.is_empty() || path.starts_with('/') || path.contains(':') || path.contains('\\') {
        return None;
    }
    let mut out = page.real.parent()?.to_path_buf();
    for part in path.split('/') {
        match part {
            "" | "." => {}
            ".." => {
                out.pop();
            }
            part => out.push(part),
        }
    }
    out.starts_with(project).then_some(out)
}

/// The body with each relative link to a page pointing at its route, and each relative link or
/// image to a static file at its public path (recorded in `assets`).
fn rewrite_links(
    fs: &dyn Fs,
    project: &Path,
    page: &Page,
    routes: &BTreeMap<PathBuf, String>,
    assets: &mut BTreeSet<String>,
) -> String {
    use pulldown_cmark::{Event, Parser, Tag};
    let mut edits: Vec<(std::ops::Range<usize>, String)> = Vec::new();
    for (event, range) in Parser::new(&page.body).into_offset_iter() {
        let url = match event {
            Event::Start(Tag::Link { dest_url, .. } | Tag::Image { dest_url, .. }) => dest_url,
            _ => continue,
        };
        let Some(target) = local_target(project, page, &url) else {
            continue;
        };
        let suffix = &url[url.find(['#', '?']).unwrap_or(url.len())..];
        let new = if let Some(route) = routes.get(&target) {
            format!("{route}{suffix}")
        } else {
            let rel = target
                .strip_prefix(project)
                .unwrap_or(&target)
                .to_string_lossy()
                .replace('\\', "/");
            let shippable = crate::assets::kind(&target) == Some(crate::assets::Kind::File)
                && crate::assets::root_public_path(&rel)
                && !fs.is_symlink(&target)
                && fs.is_file(&target)
                && fs.canonicalize(&target).is_ok();
            if !shippable {
                continue;
            }
            assets.insert(rel.clone());
            format!("/{rel}{suffix}")
        };
        // The destination as written, inside the link's own source (a reference link's is elsewhere).
        let source = &page.body[range.clone()];
        if let Some(found) = source.rfind(&*url) {
            let start = range.start + found;
            edits.push((start..start + url.len(), new));
        }
    }
    let mut body = page.body.clone();
    edits.sort_by_key(|(r, _)| std::cmp::Reverse(r.start));
    for (range, new) in edits {
        body.replace_range(range, &new);
    }
    body
}

/// The `page.md` SpacePress writes for a Markdown file: the front matter keys it reads, as JSON
/// scalars and flow maps (which the front matter reader takes), and a title when the file has none.
fn page_md(page: &Page, body: &str) -> String {
    let mut front = page.front.clone().unwrap_or_default();
    if !front.contains_key("title") && crate::content_page::leading_heading(body).is_none() {
        front.insert("title".into(), page.title.clone().into());
    }
    if front.is_empty() {
        return body.to_string();
    }
    let mut out = String::from("---\n");
    for (key, value) in &front {
        out.push_str(&format!("{key}: {value}\n"));
    }
    out.push_str("---\n");
    out.push_str(body);
    out
}

/// A column of text, with a bar of links to every page once there is more than one.
fn layout_tsx(pages: &[Page]) -> String {
    let text = |s: &str| serde_json::to_string(s).expect("JSON of a string");
    let nav = if pages.len() > 1 {
        let links: String = pages
            .iter()
            .filter(|p| !p.segments.is_empty())
            .map(|p| {
                format!(
                    "          <Link href={{{}}}>{{{}}}</Link>\n",
                    text(&p.route()),
                    text(&p.title)
                )
            })
            .collect();
        let home = pages
            .iter()
            .find(|p| p.segments.is_empty())
            .map_or("Home", |p| p.title.as_str());
        format!(
            "      <header className=\"sp-md-header\">\n        <Link href=\"/\" className=\"sp-md-home\">{{{}}}</Link>\n        <nav>\n{links}        </nav>\n      </header>\n",
            text(home)
        )
    } else {
        String::new()
    };
    format!(
        "// Written by SpacePress for a folder of Markdown files; nothing on disk.\nimport {{ Link, type LayoutProps }} from \"spacepress/app\";\nimport \"./site.css\";\n\nexport const template = \"blank\";\n\nexport default function Site({{ children }}: LayoutProps) {{\n  return (\n    <div className=\"sp-md-site\">\n{nav}      <main>{{children}}</main>\n    </div>\n  );\n}}\n"
    )
}

const SITE_CSS: &str = ".sp-md-site{box-sizing:border-box;max-width:44rem;margin:0 auto;padding:2.5rem 1.25rem 4rem;font-size:1.0625rem;line-height:1.65}\n.sp-md-header{display:flex;flex-wrap:wrap;align-items:baseline;gap:.5rem 1.5rem;margin-bottom:2.5rem}\n.sp-md-header nav{display:flex;flex-wrap:wrap;gap:.5rem 1rem}\n.sp-md-home{font-weight:600;text-decoration:none}\n.sp-md-site img{max-width:100%;height:auto}\n.sp-md-site pre{overflow-x:auto}\n";

/// The project's file system with the generated files on top. A generated file wins over a real
/// one at the same path; a real file's path never changes.
pub struct Overlay {
    pub inner: Rc<dyn Fs>,
    pub files: BTreeMap<PathBuf, String>,
}

impl Overlay {
    fn virtual_dir(&self, path: &Path) -> bool {
        self.files.keys().any(|file| file != path && file.starts_with(path))
    }

    /// Whether `path` is one of the generated files.
    pub fn generated(&self, path: &Path) -> bool {
        self.files.contains_key(path)
    }
}

impl Fs for Overlay {
    fn read_dir(&self, path: &Path) -> std::io::Result<Vec<PathBuf>> {
        let mut entries: BTreeSet<PathBuf> = if self.inner.is_dir(path) {
            self.inner.read_dir(path)?.into_iter().collect()
        } else if self.virtual_dir(path) {
            BTreeSet::new()
        } else {
            return self.inner.read_dir(path);
        };
        for file in self.files.keys() {
            if let Ok(rest) = file.strip_prefix(path)
                && let Some(first) = rest.components().next()
            {
                entries.insert(path.join(first));
            }
        }
        Ok(entries.into_iter().collect())
    }
    fn is_symlink(&self, path: &Path) -> bool {
        !self.generated(path) && !self.virtual_dir(path) && self.inner.is_symlink(path)
    }
    fn allow_packages(&self) -> bool {
        self.inner.allow_packages()
    }
    fn captured(&self) -> bool {
        self.inner.captured()
    }
    fn read_to_string(&self, path: &Path) -> std::io::Result<String> {
        match self.files.get(path) {
            Some(text) => Ok(text.clone()),
            None => self.inner.read_to_string(path),
        }
    }
    fn read(&self, path: &Path) -> std::io::Result<Vec<u8>> {
        match self.files.get(path) {
            Some(text) => Ok(text.clone().into_bytes()),
            None => self.inner.read(path),
        }
    }
    fn is_file(&self, path: &Path) -> bool {
        self.generated(path) || self.inner.is_file(path)
    }
    fn is_dir(&self, path: &Path) -> bool {
        !self.generated(path) && (self.virtual_dir(path) || self.inner.is_dir(path))
    }
    fn exists(&self, path: &Path) -> bool {
        self.generated(path) || self.virtual_dir(path) || self.inner.exists(path)
    }
    fn canonicalize(&self, path: &Path) -> std::io::Result<PathBuf> {
        // A folder that is also on disk (the project itself) is the one on disk.
        if self.generated(path) || (self.virtual_dir(path) && !self.inner.is_dir(path)) {
            Ok(path.to_path_buf())
        } else {
            self.inner.canonicalize(path)
        }
    }
}

/// Loads the project at `project`: its `spacepress.config.ts`, or, for a folder of Markdown files
/// with none, the project SpacePress writes for it. The second value is the generated paths, which
/// no lint fix may write to.
pub fn load(fs: Rc<dyn Fs>, project: &Path) -> Result<(crate::loader::Program, BTreeSet<PathBuf>), Vec<Diag>> {
    let root =
        crate::project_root::ProjectRoot::new(&*fs, project).map_err(|e| vec![Diag::new(Span::NONE, e.to_string())])?;
    let project = root.real();
    let entry = project.join(crate::layout::CONFIG);
    if fs.is_file(&entry) {
        return crate::loader::load_from(fs, &entry).map(|program| (program, BTreeSet::new()));
    }
    let Some(site) = detect_within(&root.scoped(&*fs), project).map_err(|d| vec![d])? else {
        return Err(vec![
            Diag::new(Span::NONE, format!("no spacepress.config.ts in {}", project.display()))
                .help("add spacepress.config.ts, or put Markdown files (`index.md`, `about.md`) in the folder to build them as a site")
                .code(Code::Import),
        ]);
    };
    let generated = site.files.keys().cloned().collect();
    let overlay = Overlay {
        inner: fs,
        files: site.files,
    };
    crate::loader::load_from(Rc::new(overlay), &entry).map(|program| (program, generated))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn memory(files: &[(&str, &str)]) -> crate::wasm::Memory {
        crate::wasm::Memory::new(
            files
                .iter()
                .map(|(path, source)| (PathBuf::from(path), source.to_string()))
                .collect(),
        )
    }

    fn routes(site: &Site) -> Vec<String> {
        site.files
            .keys()
            .filter_map(|p| p.strip_prefix("/p/sp/app").ok())
            .filter(|p| p.ends_with("page.md"))
            .map(|p| p.to_string_lossy().into_owned())
            .collect()
    }

    #[test]
    fn a_single_markdown_file_is_the_home_page() {
        let fs = memory(&[("/p/hello.md", "Hello there.\n")]);
        let site = detect(&fs, Path::new("/p")).unwrap().unwrap();
        assert_eq!(routes(&site), ["page.md"]);
        assert_eq!(
            site.files[Path::new("/p/sp/app/page.md")],
            "---\ntitle: \"Hello\"\n---\nHello there.\n"
        );
        assert!(
            !site.files[Path::new("/p/sp/app/layout.tsx")].contains("<nav>"),
            "one page has no navigation"
        );
    }

    #[test]
    fn index_and_readme_are_folder_pages_and_the_rest_are_slugs() {
        let fs = memory(&[
            ("/p/index.md", "# Welcome\n"),
            ("/p/README.md", "# Read me\n"),
            (
                "/p/About Us.md",
                "---\ntitle: About\ndate: 2026-01-01\ntags: [a]\n---\nSee [home](index.md#top) and ![x](img/a.png).\n",
            ),
            ("/p/guides/index.md", "# Guides\n"),
            ("/p/guides/install_steps.md", "# Install\n"),
            ("/p/img/a.png", "png"),
            ("/p/secret.txt", "not linked"),
            ("/p/_drafts/wip.md", "# WIP\n"),
            ("/p/node_modules/x/readme.md", "# no\n"),
            ("/p/sp/_generated/db.d.ts", ""),
        ]);
        let site = detect(&fs, Path::new("/p")).unwrap().unwrap();
        assert_eq!(
            routes(&site),
            [
                "about-us/page.md",
                "guides/install-steps/page.md",
                "guides/page.md",
                "page.md",
                "readme/page.md"
            ]
        );
        // Unknown front matter is dropped; links point at routes and public files.
        assert_eq!(
            site.files[Path::new("/p/sp/app/about-us/page.md")],
            "---\ntitle: \"About\"\n---\nSee [home](/#top) and ![x](/img/a.png).\n"
        );
        assert_eq!(site.assets, [("img/a.png".to_string(), PathBuf::from("/p/img/a.png"))]);
        let layout = &site.files[Path::new("/p/sp/app/layout.tsx")];
        assert!(
            layout.contains(r#"<Link href={"/guides/install-steps"}>{"Install"}</Link>"#),
            "{layout}"
        );
        assert!(
            layout.contains(r#"className="sp-md-home">{"Welcome"}</Link>"#),
            "{layout}"
        );
    }

    #[test]
    fn without_an_index_the_first_top_level_page_is_home() {
        let fs = memory(&[("/p/docs/a.md", "# A\n"), ("/p/b.md", "# B\n"), ("/p/c.md", "# C\n")]);
        let site = detect(&fs, Path::new("/p")).unwrap().unwrap();
        assert_eq!(routes(&site), ["c/page.md", "docs/a/page.md", "page.md"]);
    }

    #[test]
    fn projects_with_code_or_a_config_are_not_markdown_sites() {
        for files in [
            &[("/p/a.md", ""), ("/p/spacepress.config.ts", "")][..],
            &[("/p/a.md", ""), ("/p/package.json", "{}")],
            &[("/p/a.md", ""), ("/p/sp/app/page.tsx", "")],
            &[("/p/notes.txt", "")],
            // Code the loader runs whether or not there is a config.
            &[("/p/a.md", ""), ("/p/emails/welcome.tsx", "export default () => null;")],
            &[
                ("/p/a.md", ""),
                ("/p/emails/team/invite.tsx", "export default () => null;"),
            ],
            &[
                ("/p/a.md", ""),
                ("/p/src/content.config.ts", "export const collections = {};"),
            ],
        ] {
            assert!(detect(&memory(files), Path::new("/p")).unwrap().is_none(), "{files:?}");
        }
    }

    #[test]
    fn two_files_for_one_url_are_refused() {
        let fs = memory(&[
            ("/p/index.md", "# A\n"),
            ("/p/x/a b.md", "# B\n"),
            ("/p/x/a-b.md", "# C\n"),
        ]);
        let error = detect(&fs, Path::new("/p")).err().unwrap();
        assert_eq!(error.message, "x/a b.md and x/a-b.md both serve /x/a-b");
    }

    #[test]
    fn the_generated_project_compiles_with_content_pages() {
        let fs: Rc<dyn Fs> = Rc::new(memory(&[
            ("/p/index.md", "# Welcome\n\nHi.\n"),
            ("/p/about.md", "---\ndescription: Who we are.\n---\nWe write.\n"),
        ]));
        let (program, generated) = load(fs, Path::new("/p")).unwrap_or_else(|d| panic!("{d:?}"));
        assert!(generated.contains(Path::new("/p/sp/app/layout.tsx")));
        let built = crate::pipeline::build(
            Path::new("/p"),
            &program,
            || Ok(crate::pipeline::Previous::none()),
            |_| None,
        )
        .unwrap_or_else(|d| panic!("{d:?}"));
        let content = &built.schema.app.as_ref().unwrap().content;
        let mut pages: Vec<_> = content
            .values()
            .map(|p| (p.path.as_str(), p.title.as_str(), p.description.as_deref()))
            .collect();
        pages.sort();
        assert_eq!(
            pages,
            [("/", "Welcome", None), ("/about", "About", Some("Who we are."))]
        );
    }
}
