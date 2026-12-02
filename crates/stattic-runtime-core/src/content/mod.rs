//! The content pipeline: markdown and Gutenberg documents rendered to HTML,
//! the `_layout.html` cascade, `theme.json` compilation, and structural HTML
//! decoration (meta tags, favicons, injected snippets) for finalized versions.
//! Markdown pages and `theme.json` are retired: they run only for a Space that
//! already used them ([`LegacyContent`]); SpacePress owns both now.

mod frontmatter;
mod gutenberg;
mod includes;
mod markdown;
mod support;
mod theme_css;

use lol_html::{doc_comments, element, end_tag, text, HtmlRewriter, RewriteStrSettings};

/// Streams HTML through `lol_html` into a no-op sink for analysis-only passes,
/// avoiding allocating and copying the entire document into a discarded `String`.
fn scan_html(
    html: &str,
    settings: RewriteStrSettings<'_, '_>,
) -> std::result::Result<(), lol_html::errors::RewritingError> {
    #[cfg(test)]
    tests::PARSES.with(|parses| parses.set(parses.get() + 1));
    let mut rewriter = HtmlRewriter::new(settings.into(), |_: &[u8]| {});
    rewriter.write(html.as_bytes())?;
    rewriter.end()
}
use regex::Regex;
use serde_json::{json, Map, Value};
use std::cell::{Cell, RefCell};
use std::collections::{BTreeMap, BTreeSet};
use std::fmt::Write as _;
use std::path::Path;
use std::rc::Rc;
use std::sync::OnceLock;

use stattic_runtime_policy::brand::Brand;

use crate::finalize::{
    file_meta_from_parts, invalid, read_bounded, write_generated, AdoptablePath, FileMeta,
    FinalizeError, Result,
};
use crate::protocol::{THEME_STYLESHEET_PATH, THEME_STYLESHEET_URL};
use gutenberg::{block_page, gutenberg_document_shell, render_files_mode_gutenberg};
pub use markdown::markdown_fragment;
pub(crate) use markdown::markdown_output_path;
use markdown::{markdown_is_draft, markdown_page};
use support::{
    first_heading, inject_snippets, marked_block, path_dir, resolve_layout_override, string_in,
    string_in_opt, title_from_path,
};

pub(crate) use support::{escape_attr, escape_html};
use theme_css::compile_theme;

pub(crate) const PIPELINE_SOURCE_MAX_BYTES: usize = 2 * 1024 * 1024;

/// Staged bytes the renderer reads; other assets are addressed by metadata.
pub(crate) fn is_pipeline_source(path: &str) -> bool {
    includes::is_html(path) || is_markdown_path(path) || path == "theme.json"
}

pub(crate) fn is_markdown_path(path: &str) -> bool {
    let lower = path.to_ascii_lowercase();
    lower.ends_with(".md") || lower.ends_with(".markdown")
}

/// A pipeline-rendered page and the metadata its layout and decoration need.
#[derive(Debug)]
pub(crate) struct Page {
    pub(crate) source_path: String,
    pub(crate) output_path: String,
    pub(crate) content: String,
    pub(crate) title: String,
    pub(crate) description: Option<String>,
    pub(crate) image: Option<String>,
    pub(crate) date: Option<String>,
    pub(crate) layout: Option<String>,
    pub(crate) draft: bool,
    /// `raw: true` — publish the source file itself and render no page from it.
    pub(crate) raw: bool,
    pub(crate) layout_rendered: bool,
}

/// What one content-pipeline run produced.
#[derive(Clone)]
pub struct HtmlPipelineOutcome {
    /// The source paths that must stay private.
    pub private: BTreeSet<String>,
    /// The distinct paths the pipeline wrote.
    pub generated: BTreeSet<String>,
    /// How many of them the decoration pass rewrote.
    pub decorated: usize,
    /// The paths whose previous served identity was adopted verbatim: proven
    /// source-unchanged under a matching context digest, so no byte of theirs
    /// was read, rendered, decorated or installed this run.
    pub adopted: BTreeSet<String>,
    /// The file paths the served HTML advertises as its link-preview image
    /// (`og:image`, `twitter:image` and their variants), resolved but not yet
    /// checked against the files this version ships.
    pub preview_images: BTreeSet<String>,
    pub preview_image_hosts: BTreeMap<String, BTreeSet<String>>,
    /// The HTML paths body decoration skipped (no `<body>`), so the baked
    /// bodyEnd snippets, the SDK tag among them, are not in their bytes.
    pub undecorated: BTreeSet<String>,
}

/// Bound content keeps its source bytes for synchronization, but a resource's
/// readership also governs static representations of those bytes.
pub(crate) fn private_bound_sources(serving: &Map<String, Value>) -> BTreeSet<String> {
    serving
        .get("private_sources")
        .and_then(Value::as_array)
        .into_iter()
        .flatten()
        .filter_map(Value::as_str)
        .map(str::to_string)
        .collect()
}

/// The retired static content features this Space keeps because it already
/// used them. `false` publishes without the feature. Every version stores its
/// decision in `metadata.json`, and its successors inherit it.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, serde::Serialize, serde::Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct LegacyContent {
    /// `.md`/`.markdown` files render to pages; otherwise they serve as files.
    pub markdown: bool,
    /// A root `theme.json` compiles into the theme stylesheet.
    pub theme_json: bool,
}

const MARKDOWN_PAGES_FIX: &str =
    "Move each page to `sp/app/<route>/page.md` in a SpacePress project (`sf init`), or publish HTML.";
const THEME_JSON_FIX: &str = "Move it to `sp/theme.json` in a SpacePress project (`sf init`), or put the styles in a stylesheet your pages link.";

/// Site-wide configuration and origins used to render a version's HTML.
#[derive(Clone, Copy)]
pub struct HtmlPipelineContext<'a> {
    pub serving: &'a Map<String, Value>,
    pub metadata: &'a Map<String, Value>,
    pub viewer: &'a Map<String, Value>,
    pub assigned_hostnames: &'a [String],
    pub share_image_source: Option<ShareImageSource<'a>>,
    pub legacy_content: LegacyContent,
}

/// Runs the content pipeline over the committed files, writing generated
/// output through `files`, and returns the source paths that must stay
/// private plus what it wrote.
pub fn materialize_html_pipeline(
    files_root: &Path,
    files: &mut BTreeMap<String, FileMeta>,
    context: HtmlPipelineContext<'_>,
    adoptable: &BTreeMap<String, AdoptablePath>,
    diagnostics: &mut Vec<Value>,
) -> Result<HtmlPipelineOutcome> {
    let HtmlPipelineContext {
        serving,
        metadata,
        viewer,
        assigned_hostnames,
        share_image_source,
        legacy_content,
    } = context;
    let absent = Map::new();
    let config = serving
        .get("config")
        .and_then(Value::as_object)
        .unwrap_or(&absent);
    let platform_meta = config
        .get("platform_meta")
        .and_then(Value::as_bool)
        .unwrap_or(false);
    let files_mode_gutenberg = metadata.get("mode").and_then(Value::as_str) == Some("files")
        && [
            metadata
                .get("content")
                .and_then(Value::as_object)
                .and_then(|content| content.get("format"))
                .and_then(Value::as_str),
            metadata.get("content_format").and_then(Value::as_str),
            metadata.get("template").and_then(Value::as_str),
        ]
        .into_iter()
        .flatten()
        .any(|value| value == "gutenberg-blocks");
    let bound_private = private_bound_sources(serving);
    let mut private = bound_private.clone();
    let mut generated = BTreeSet::new();
    let mut decorated = 0usize;
    let mut pages = Vec::new();
    let mut includes = includes::Includes::new(
        files_root,
        files
            .keys()
            .filter(|path| !bound_private.contains(*path))
            .cloned(),
    );
    // Expand once from staged source, before any renderer rewrites an input.
    // Only actual references claim private fragments. Include-bearing pages
    // compile on every publish; ordinary pages keep their existing adoption.
    let mut expanded = BTreeMap::new();
    let mut ordinary_html = BTreeSet::new();
    for path in files
        .keys()
        .filter(|path| includes::is_html(path) && !bound_private.contains(*path))
    {
        // The normal content lane owns oversized-source diagnostics.
        if files[path].size > PIPELINE_SOURCE_MAX_BYTES as u64 {
            continue;
        }
        if let Some(source) = pipeline_text(files_root, path, diagnostics)? {
            if source.contains(includes::PREFIX) {
                let document = includes.resolve(path, &source)?;
                if document != source {
                    expanded.insert(path.clone(), document);
                    continue;
                }
            }
            if !source.contains("<!-- wp:") {
                ordinary_html.insert(path.clone());
            }
        }
    }
    private.extend(includes.referenced);
    for (path, document) in expanded {
        if private.contains(&path) {
            continue;
        }
        write_generated(
            files_root,
            files,
            &path,
            document.as_bytes(),
            Some("text/html; charset=utf-8"),
        )?;
        generated.insert(path);
    }
    let site_title = config
        .get("meta")
        .and_then(Value::as_object)
        .and_then(|meta| meta.get("title"))
        .and_then(Value::as_str)
        .or_else(|| metadata.get("title").and_then(Value::as_str))
        .unwrap_or("");
    if files_mode_gutenberg {
        let targets: Vec<String> = files
            .keys()
            .filter(|path| {
                let lower = path.to_ascii_lowercase();
                !path.starts_with("__spacefast_generated/")
                    && !private.contains(*path)
                    && (lower.ends_with(".html") || lower.ends_with(".htm"))
            })
            .cloned()
            .collect();
        for path in targets {
            if files
                .get(&path)
                .is_some_and(|meta| meta.size > PIPELINE_SOURCE_MAX_BYTES as u64)
            {
                return invalid(
                    "gutenberg_source_too_large",
                    format!("Files-mode Gutenberg document {path} exceeds 2 MiB."),
                );
            }
            let Some(source) = pipeline_text(files_root, &path, diagnostics)? else {
                return invalid(
                    "gutenberg_source_missing",
                    format!("Files-mode Gutenberg document {path} could not be read."),
                );
            };
            let body = render_files_mode_gutenberg(&path, &source)?;
            let title = viewer
                .get("title")
                .and_then(Value::as_str)
                .or_else(|| metadata.get("title").and_then(Value::as_str))
                .map(str::trim)
                .filter(|title| !title.is_empty())
                .map(str::to_string)
                .or_else(|| first_heading(&body))
                .unwrap_or_else(|| title_from_path(&path));
            let document = gutenberg_document_shell(&title, &body);
            write_generated(
                files_root,
                files,
                &path,
                document.as_bytes(),
                Some("text/html; charset=utf-8"),
            )?;
            generated.insert(path);
        }
    }
    // Which files are content is decided per file: a `.md`/`.markdown`
    // source is a page when this Space keeps Markdown pages, an `.html` file
    // carrying `<!-- wp:` is a block page, and a leading `_` or `.` marks a
    // partial that is authored but never served.
    let paths: Vec<String> = files.keys().cloned().collect();
    let mut markdown_pages = Vec::new();
    let mut unrendered_markdown = Vec::new();
    let mut published_markdown = Vec::new();
    for path in &paths {
        if private.contains(path) {
            continue;
        }
        let lower = path.to_ascii_lowercase();
        let basename = path.rsplit('/').next().unwrap_or(path);
        // A leading `_` or `.` marks a partial, but only on a file this
        // pipeline reads. Markdown is always a participant, so the marker
        // always binds there. Anything else is content the pipeline never
        // touches — `_HEADERS` is an ordinary upload, and the exact convention
        // names (`_headers`, `_redirects`, `_layout.html`, `_pages/…`) are
        // held back by serving policy, which owns those spellings.
        let partial_name = basename.starts_with('_') || basename.starts_with('.');
        if is_markdown_path(path) && !legacy_content.markdown {
            // Retired: the file serves as itself. Partials, drafts and sources
            // we could not read stay private: fail closed.
            let public = !partial_name
                && pipeline_text(files_root, path, diagnostics)?
                    .is_some_and(|source| !markdown_is_draft(path, &source, diagnostics));
            if public {
                published_markdown.push(path.clone());
            } else {
                private.insert(path.clone());
            }
            unrendered_markdown.push(path.clone());
            continue;
        }
        if is_markdown_path(path) {
            // Markdown privacy waits for the frontmatter, because `raw: true`
            // is the file asking to be published as itself rather than
            // rendered — and only the file can say so. A source we could not
            // read or that blew the size bound has said nothing, so it stays
            // private and produces nothing: fail closed.
            let page = match pipeline_text(files_root, path, diagnostics)? {
                Some(source) => match markdown_page(
                    path,
                    &source,
                    config.get("meta").and_then(Value::as_object),
                    diagnostics,
                ) {
                    Ok(page) => Some(page),
                    Err(message) => {
                        diagnostics.push(json!({"code":"markdown_render_failed","severity":"warning","message":message,"path":path}));
                        None
                    }
                },
                None => None,
            };
            if partial_name || !page.as_ref().is_some_and(|page| page.raw) {
                private.insert(path.clone());
            }
            match page {
                // A raw file has no generated page, so there is none for
                // `draft` to suppress either.
                Some(page) if page.raw => {}
                Some(page) if page.draft => diagnostics.push(json!({"code":"page_draft_skipped","severity":"info","message":"A draft page was skipped.","path":path})),
                Some(page) => {
                    markdown_pages.push(path.clone());
                    pages.push(page);
                }
                None => {}
            }
            continue;
        }
        // A compile input for the generated stylesheet, never content.
        if path == "theme.json" {
            private.insert(path.clone());
            continue;
        }
        if !(lower.ends_with(".html") || lower.ends_with(".htm")) {
            continue;
        }
        if partial_name {
            // A partial-named document is the content lane's to hide only when
            // the content lane claims its bytes: files mode makes every HTML a
            // block document, and `<!-- wp:` declares one anywhere else. A
            // source we could not read has said nothing, so it stays private:
            // fail closed. Serving policy already holds back the names it owns.
            let claimed = files_mode_gutenberg
                || crate::serving_paths::is_private_serving_path(path)
                || match pipeline_text(files_root, path, diagnostics)? {
                    Some(source) => source.contains("<!-- wp:"),
                    None => true,
                };
            if claimed {
                private.insert(path.clone());
            }
            continue;
        }
        // Include expansion and files-mode rendering can change this verdict.
        if !files_mode_gutenberg && ordinary_html.contains(path) {
            continue;
        }
        let Some(source) = pipeline_text(files_root, path, diagnostics)? else {
            continue;
        };
        if source.contains("<!-- wp:") {
            pages.push(block_page(
                path,
                &source,
                config.get("meta").and_then(Value::as_object),
                diagnostics,
            ));
        }
    }
    // Emitted for private sources too. The warning only reports; the next
    // publish keeps Markdown retired from this version's stored legacyContent.
    if let Some(first) = published_markdown
        .first()
        .or_else(|| unrendered_markdown.first())
    {
        let count = unrendered_markdown.len();
        let published = published_markdown.len();
        let files_were = if count == 1 { "file was" } else { "files were" };
        diagnostics.push(json!({
            "code": "markdown_pages_retired",
            "severity": "warning",
            "message": format!("{count} Markdown {files_were} not rendered into pages; {published} published as plain files. Markdown pages are retired for Spaces that didn't already use them; SpacePress renders them."),
            "path": first,
            "fix": MARKDOWN_PAGES_FIX,
            "details": {"count": count, "published": published},
        }));
    }
    if let Some(first) = markdown_pages.first() {
        diagnostics.push(json!({
            "code": "markdown_pages_deprecated",
            "severity": "warning",
            "message": "Markdown pages are deprecated and keep working for this Space. SpacePress renders them for new projects.",
            "path": first,
            "fix": MARKDOWN_PAGES_FIX,
            "details": {"count": markdown_pages.len()},
        }));
    }

    let mut layout_sources = BTreeMap::new();
    for page in &mut pages {
        if files.contains_key(&page.output_path) && page.output_path != page.source_path {
            diagnostics.push(json!({"code":"page_output_conflict","severity":"warning","message":"A generated page would overwrite an uploaded file and was skipped.","path":page.output_path}));
            continue;
        }
        let document = apply_layouts(
            page,
            files_root,
            files,
            &bound_private,
            site_title,
            &mut layout_sources,
            diagnostics,
        )?;
        page.layout_rendered = true;
        write_generated(
            files_root,
            files,
            &page.output_path,
            document.as_bytes(),
            Some("text/html; charset=utf-8"),
        )?;
        generated.insert(page.output_path.clone());
    }

    // Customization is a site-wide serving concern. A committed theme.json is
    // compiled when this Space keeps it; the platform theme is generated and
    // linked for ordinary HTML too.
    let had_theme_stylesheet = files.contains_key(THEME_STYLESHEET_PATH);
    let site_theme_css = serving
        .get("theme_css")
        .and_then(Value::as_str)
        .unwrap_or("")
        .trim();
    if files.contains_key("theme.json") {
        diagnostics.push(if legacy_content.theme_json {
            json!({"code":"theme_json_deprecated","severity":"warning","message":"theme.json is deprecated and keeps working for this Space. SpacePress compiles it for new projects.","path":"theme.json","fix":THEME_JSON_FIX})
        } else {
            json!({"code":"theme_json_retired","severity":"warning","message":"theme.json was not compiled into the site stylesheet. theme.json is retired for Spaces that didn't already use it; SpacePress compiles it.","path":"theme.json","fix":THEME_JSON_FIX})
        });
    }
    compile_theme(
        files_root,
        files,
        site_theme_css,
        legacy_content.theme_json,
        diagnostics,
    )?;
    if !had_theme_stylesheet && files.contains_key(THEME_STYLESHEET_PATH) {
        generated.insert(THEME_STYLESHEET_PATH.to_string());
    }

    let page_by_output: BTreeMap<String, &Page> = pages
        .iter()
        .filter(|page| page.layout_rendered)
        .map(|page| (page.output_path.clone(), page))
        .collect();
    let targets: Vec<String> = files
        .keys()
        .filter(|path| {
            let lower = path.to_ascii_lowercase();
            (lower.ends_with(".html") || lower.ends_with(".htm"))
                && !path.starts_with("__spacefast_generated/")
                && !private.contains(*path)
                && !path.rsplit('/').next().unwrap_or(path).starts_with('_')
        })
        .cloned()
        .collect();
    // Adoption trusts the caller's context digest for everything decoration
    // reads EXCEPT an asset reference whose target this very run generated:
    // the digest hashed that target's pre-pipeline sha while the cache-busted
    // URL derives from the post-pipeline one. Rare, and the safe answer is
    // cheap — keep every page on the full path for this publish.
    let decoration_meta = config.get("meta").and_then(Value::as_object);
    let adoption_enabled = !adoptable.is_empty()
        && [
            decoration_meta.and_then(|meta| meta.get("image")),
            decoration_meta.and_then(|meta| meta.get("favicon")),
            viewer.get("og_image_path"),
        ]
        .into_iter()
        .flatten()
        .filter_map(Value::as_str)
        .filter_map(|reference| reference.strip_prefix('/'))
        .all(|path| !generated.contains(path));
    let mut adopted = BTreeSet::new();
    let mut preview_images = BTreeSet::new();
    let mut preview_image_hosts = BTreeMap::new();
    let mut undecorated = BTreeSet::new();
    for path in targets {
        // A rendered page's decoration also reads frontmatter that never
        // reaches the rendered bytes (description, image), so byte equality
        // cannot prove its meta tags — pages always take the full path.
        if adoption_enabled && !generated.contains(&path) && !page_by_output.contains_key(&path) {
            if let Some(prior) = adoptable.get(&path) {
                if files
                    .get(&path)
                    .is_some_and(|meta| meta.sha256 == prior.source_sha256)
                {
                    files.insert(
                        path.clone(),
                        file_meta_from_parts(
                            &path,
                            prior.served_size,
                            prior.served_sha256.clone(),
                            &[],
                            Some(&prior.served_content_type),
                        ),
                    );
                    // The served bytes are last version's, decorated from this
                    // same source under the same context digest, so the tags
                    // the author wrote are in the source head. The platform
                    // tag is the site-level image, which the finalizer adds.
                    let head = source_head(&files_root.join(&path));
                    preview_images.extend(advertised_image_files(
                        &head,
                        &path,
                        assigned_hostnames,
                        &mut preview_image_hosts,
                    ));
                    // Same source, same context: decoration skipped its body
                    // exactly when it has none.
                    if !inject_snippets(config, "bodyEnd").is_empty()
                        && pipeline_text(files_root, &path, diagnostics)?
                            .is_some_and(|source| !html_has_body(&source))
                    {
                        undecorated.insert(path.clone());
                    }
                    adopted.insert(path);
                    continue;
                }
            }
        }
        let Some(source) = pipeline_text(files_root, &path, diagnostics)? else {
            continue;
        };
        let (document, body_decorated) = decorate_html(
            &source,
            HtmlDecorationContext {
                page: page_by_output.get(&path).copied(),
                config,
                viewer,
                files,
                meta_tags: page_by_output.contains_key(&path) || platform_meta,
                theme_available: files.contains_key(THEME_STYLESHEET_PATH),
                path: &path,
                share_image_source,
            },
            diagnostics,
        )?;
        if !body_decorated {
            undecorated.insert(path.clone());
        }
        let document = if contains_html_tag_start(&document, "<meta") {
            anchor_preview_image_urls(&document, &path)
        } else {
            document
        };
        let document = if contains_html_tag_start(&document, "<link") {
            provider_safe_icon_urls(&document, &path)
        } else {
            document
        };
        preview_images.extend(advertised_image_files(
            &document,
            &path,
            assigned_hostnames,
            &mut preview_image_hosts,
        ));
        if document != source {
            write_generated(
                files_root,
                files,
                &path,
                document.as_bytes(),
                Some("text/html; charset=utf-8"),
            )?;
            decorated += 1;
            generated.insert(path);
        }
    }
    Ok(HtmlPipelineOutcome {
        private,
        generated,
        decorated,
        adopted,
        preview_images,
        preview_image_hosts,
        undecorated,
    })
}

/// A negative result rules out a literal HTML start tag. The parser still
/// decides whether a positive match names an element in the requested context.
pub(crate) fn contains_html_tag_start(source: &str, prefix: &str) -> bool {
    source.match_indices('<').any(|(offset, _)| {
        source
            .as_bytes()
            .get(offset..offset + prefix.len())
            .is_some_and(|bytes| bytes.eq_ignore_ascii_case(prefix.as_bytes()))
    })
}

/// A parse that rewrites the document. Count it alongside the analysis passes.
fn rewrite_str(
    html: &str,
    settings: RewriteStrSettings<'_, '_>,
) -> std::result::Result<String, lol_html::errors::RewritingError> {
    #[cfg(test)]
    tests::PARSES.with(|parses| parses.set(parses.get() + 1));
    lol_html::rewrite_str(html, settings)
}

/// The meta tags a link-preview client reads its image from. Open Graph uses
/// `property`, Twitter uses `name`, and pages mix the two, so both are read.
const PREVIEW_IMAGE_META: [&str; 5] = [
    "og:image",
    "og:image:url",
    "og:image:secure_url",
    "twitter:image",
    "twitter:image:src",
];

/// How much of an adopted page is read to find its preview tags. They live in
/// `<head>`, and this keeps adoption from paying for whole documents.
const PREVIEW_SCAN_BYTES: u64 = 64 * 1024;

fn source_head(path: &Path) -> String {
    use std::io::Read as _;
    let mut bytes = Vec::new();
    if let Ok(file) = std::fs::File::open(path) {
        let _ = file.take(PREVIEW_SCAN_BYTES).read_to_end(&mut bytes);
    }
    String::from_utf8_lossy(&bytes).into_owned()
}

// lol_html preserves character references in attributes; the URL a browser requests
// has them decoded. Only an escaped href needs a tokenized copy of its start tag.
#[cfg(not(target_family = "wasm"))]
fn favicon_href(html: &str, element: &lol_html::html_content::Element<'_, '_>) -> Option<String> {
    let href = element.get_attribute("href")?;
    if !href.contains('&') {
        return Some(href);
    }
    let tag_html = html.get(element.source_location().bytes())?;
    html5gum::Tokenizer::new(tag_html)
        .flatten()
        .find_map(|token| {
            let html5gum::Token::StartTag(tag) = token else {
                return None;
            };
            let value = tag.attributes.get(b"href".as_slice())?;
            std::str::from_utf8(&value.value).ok().map(str::to_string)
        })
}

/// Read the completed live homepage, including adopted and template-substituted HTML.
#[cfg(not(target_family = "wasm"))]
pub(crate) fn published_favicon(
    homepage: Option<&Path>,
    configured: Option<&str>,
    public_files: &BTreeSet<String>,
    assigned_hostnames: &[String],
) -> Option<String> {
    let html = homepage.map(source_head).unwrap_or_default();
    let mut base_href = None;
    let mut references = Vec::new();
    let _ = scan_html(
        &html,
        RewriteStrSettings::new()
            .append_element_content_handler(element!("head > base[href]", |el| {
                if base_href.is_none() {
                    base_href = favicon_href(&html, el);
                }
                Ok(())
            }))
            .append_element_content_handler(element!("head > link[href][rel]", |el| {
                if el
                    .get_attribute("rel")
                    .is_some_and(|rel| rel.split_ascii_whitespace().any(is_icon_rel_token))
                {
                    if let Some(href) = favicon_href(&html, el) {
                        references.push(href);
                    }
                }
                Ok(())
            })),
    );
    let home = url::Url::parse("https://local.invalid/").ok()?;
    let resolve = |reference: &str, base: Option<&str>| {
        if reference.trim().is_empty() {
            return None;
        }
        let base_url = base
            .and_then(|href| home.join(href).ok())
            .unwrap_or_else(|| home.clone());
        let resolved = base_url.join(reference.trim()).ok()?;
        if resolved.scheme() != "https"
            || !resolved.username().is_empty()
            || resolved.password().is_some()
            || resolved.as_str().len() > 2000
        {
            return None;
        }
        let local_path = advertised_image_file_with_base(reference, "", assigned_hostnames, base);
        if let Some(path) = local_path {
            // A local path beginning with // would turn into a different host when returned as a URL.
            if resolved.path().starts_with("//") {
                return None;
            }
            let source_path = path
                .strip_suffix(";sf-icon")
                .filter(|p| provider_reserved_icon_path(&format!("/{p}")))
                .unwrap_or(&path);
            if !public_files.contains(source_path) {
                return None;
            }
            return Some(if resolved.origin() == home.origin() {
                resolved[url::Position::BeforePath..].to_string()
            } else {
                resolved.to_string()
            });
        }
        let host = resolved.host_str()?;
        if host == "local.invalid"
            || assigned_hostnames
                .iter()
                .any(|name| name.eq_ignore_ascii_case(host))
        {
            return None;
        }
        Some(resolved.to_string())
    };
    references
        .iter()
        .find_map(|href| resolve(href, base_href.as_deref()))
        .or_else(|| configured.and_then(|href| resolve(href, None)))
        .or_else(|| {
            [
                "favicon.ico",
                "favicon.svg",
                "favicon.png",
                "apple-touch-icon.png",
            ]
            .into_iter()
            .find(|path| public_files.contains(*path))
            .map(|path| format!("/{path}"))
        })
}

/// The files one served HTML document at `page_path` advertises as its link
/// preview image.
fn advertised_image_files(
    html: &str,
    page_path: &str,
    assigned_hostnames: &[String],
    preview_image_hosts: &mut BTreeMap<String, BTreeSet<String>>,
) -> Vec<String> {
    if !contains_html_tag_start(html, "<meta") {
        return Vec::new();
    }
    let found = Rc::new(RefCell::new(Vec::new()));
    let sink = Rc::clone(&found);
    let base_href = Rc::new(RefCell::new(None));
    let base_sink = Rc::clone(&base_href);
    let settings = RewriteStrSettings::new()
        .append_element_content_handler(element!("head base[href]", move |element| {
            if base_sink.borrow().is_none() {
                *base_sink.borrow_mut() = element.get_attribute("href");
            }
            Ok(())
        }))
        .append_element_content_handler(element!("head meta[content]", move |element| {
            let mut advertised = false;
            for attribute in ["property", "name"] {
                if let Some(key) = element.get_attribute(attribute) {
                    let key = key.trim().to_ascii_lowercase();
                    advertised |= PREVIEW_IMAGE_META.contains(&key.as_str());
                }
            }
            if advertised {
                if let Some(content) = element.get_attribute("content") {
                    sink.borrow_mut().push(content);
                }
            }
            Ok(())
        }));
    // A document lol_html cannot finish still yields the tags it reached.
    let _ = scan_html(html, settings);
    let references = found.take();
    let base_href = base_href.take();
    references
        .iter()
        .filter_map(|reference| {
            let local = advertised_image_file_with_base(
                reference,
                page_path,
                assigned_hostnames,
                base_href.as_deref(),
            );
            if local.is_none() {
                if let Some((path, host)) =
                    advertised_image_host(reference, page_path, base_href.as_deref())
                {
                    preview_image_hosts.entry(path).or_default().insert(host);
                }
            }
            local
        })
        .collect()
}

fn html_base_href(html: &str) -> Option<String> {
    if !contains_html_tag_start(html, "<base") {
        return None;
    }
    let base_href = Rc::new(RefCell::new(None));
    let sink = Rc::clone(&base_href);
    let _ = scan_html(
        html,
        RewriteStrSettings::new().append_element_content_handler(element!(
            "head base[href]",
            move |element| {
                if sink.borrow().is_none() {
                    *sink.borrow_mut() = element.get_attribute("href");
                }
                Ok(())
            }
        )),
    );
    base_href.take()
}

/// Keep preview metadata tied to the published document. A rewrite or SPA
/// fallback must not change which local image a cookieless scraper requests.
fn anchor_preview_image_urls(html: &str, page_path: &str) -> String {
    let Ok(document) = url::Url::parse(&format!("https://local.invalid/{page_path}")) else {
        return html.to_string();
    };
    let href = html_base_href(html);
    let base = href
        .as_deref()
        .and_then(|href| document.join(href).ok())
        .unwrap_or_else(|| document.clone());
    let implicit_origin = !href.as_deref().is_some_and(image_reference_has_origin);
    rewrite_str(
        html,
        RewriteStrSettings::new().append_element_content_handler(element!(
            "head meta[content]",
            move |element| {
                let advertised = ["property", "name"].iter().any(|attribute| {
                    element.get_attribute(attribute).is_some_and(|key| {
                        PREVIEW_IMAGE_META.contains(&key.trim().to_ascii_lowercase().as_str())
                    })
                });
                if advertised {
                    if let Some(reference) = element.get_attribute("content") {
                        if !reference.trim().is_empty() && !image_reference_has_origin(&reference) {
                            if let Ok(resolved) = base.join(reference.trim()) {
                                let anchored =
                                    if implicit_origin && resolved.origin() == document.origin() {
                                        resolved[url::Position::BeforePath..].to_string()
                                    } else {
                                        resolved.to_string()
                                    };
                                element.set_attribute("content", &anchored)?;
                            }
                        }
                    }
                }
                Ok(())
            }
        )),
    )
    .unwrap_or_else(|_| html.to_string())
}

/// The file path an image reference names, from the page at `page_path`.
///
/// A root-relative path and a page-relative path resolve as a browser would.
/// Absolute URLs are local only when their authority belongs to this space.
/// External image metadata must never grant access to an unrelated local file.
pub(crate) fn advertised_image_file(
    reference: &str,
    page_path: &str,
    assigned_hostnames: &[String],
) -> Option<String> {
    advertised_image_file_with_base(reference, page_path, assigned_hostnames, None)
}

// WHATWG HTTP(S) URLs treat backslashes as separators and discard embedded
// ASCII tabs/newlines. An explicit authority still needs hostname validation
// when it happens to equal the synthetic origin used for local path lookup.
fn image_reference_has_origin(reference: &str) -> bool {
    let normalized = reference
        .trim_matches(|character| character <= '\u{0020}')
        .replace(['\t', '\n', '\r'], "")
        .replace('\\', "/");
    normalized.starts_with("//") || url::Url::parse(&normalized).is_ok()
}

/// Retain an absolute reference's origin until routing can prove ownership.
/// The existing resolver owns scheme, credential, port and path validation.
pub(crate) fn advertised_image_host(
    reference: &str,
    page_path: &str,
    base_href: Option<&str>,
) -> Option<(String, String)> {
    let document = url::Url::parse(&format!("https://local.invalid/{page_path}")).ok()?;
    let base = base_href
        .and_then(|href| document.join(href).ok())
        .unwrap_or(document);
    let resolved = base.join(reference.trim()).ok()?;
    let host = resolved.host_str()?.to_string();
    let path = advertised_image_file_with_base(
        reference,
        page_path,
        std::slice::from_ref(&host),
        base_href,
    )?;
    Some((path, host))
}

fn advertised_image_file_with_base(
    reference: &str,
    page_path: &str,
    assigned_hostnames: &[String],
    base_href: Option<&str>,
) -> Option<String> {
    let reference = reference.trim();
    if reference.is_empty() {
        return None;
    }
    let document = url::Url::parse(&format!("https://local.invalid/{page_path}")).ok()?;
    let base = base_href
        .and_then(|href| document.join(href).ok())
        .unwrap_or_else(|| document.clone());
    let resolved = base.join(reference).ok()?;
    let explicit_origin =
        image_reference_has_origin(reference) || base_href.is_some_and(image_reference_has_origin);
    if (explicit_origin || resolved.origin() != document.origin())
        && !(matches!(resolved.scheme(), "http" | "https")
            && resolved.username().is_empty()
            && resolved.password().is_none()
            && resolved.port().is_none()
            && resolved.host_str().is_some_and(|host| {
                assigned_hostnames
                    .iter()
                    .any(|assigned| assigned.eq_ignore_ascii_case(host))
            }))
    {
        return None;
    }
    let path = resolved.path().trim_start_matches('/');
    let lower = path.to_ascii_lowercase();
    if lower.contains("%2f") || lower.contains("%5c") {
        return None;
    }
    let path = percent_encoding::percent_decode_str(path)
        .decode_utf8()
        .ok()?;
    (!path.is_empty()).then(|| path.into_owned())
}

fn apply_layouts(
    page: &Page,
    files_root: &Path,
    files: &BTreeMap<String, FileMeta>,
    private: &BTreeSet<String>,
    site_title: &str,
    layout_sources: &mut BTreeMap<String, String>,
    diagnostics: &mut Vec<Value>,
) -> Result<String> {
    let mut layouts = layout_cascade(path_dir(&page.source_path), files, None);
    if let Some(override_path) = &page.layout {
        let resolved = resolve_layout_override(&page.source_path, override_path);
        if files.contains_key(&resolved) {
            layouts = layout_cascade(path_dir(path_dir(&resolved)), files, Some(&resolved));
            layouts.push(resolved);
        } else {
            diagnostics.push(json!({"code":"layout_missing","severity":"warning","message":"The requested layout was not found; the normal layout cascade was used.","path":page.source_path}));
        }
    }
    let mut document = page.content.clone();
    if layouts.is_empty() {
        return Ok(format!("<!doctype html><html><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>{}</title></head><body><main>{}</main></body></html>", escape_html(&page.title), document));
    }
    for layout in layouts.into_iter().rev() {
        if private.contains(&layout) {
            return invalid(
                "layout_private",
                format!("Layout {layout} belongs to a private content resource."),
            );
        }
        let Some(template) = layout_source(layout_sources, files_root, &layout, diagnostics)?
        else {
            continue;
        };
        document = render_layout(template, page, &document, site_title, diagnostics, &layout);
    }
    Ok(document)
}

/// One layout template, read at most once per finalize. Every page walks the
/// same cascade, and a cascade is the same handful of files.
///
/// A template the reader declines is not held: `pipeline_text` reports it for
/// each page it affects, and the cache must not fold those into one.
fn layout_source<'cache>(
    cache: &'cache mut BTreeMap<String, String>,
    files_root: &Path,
    layout: &str,
    diagnostics: &mut Vec<Value>,
) -> Result<Option<&'cache str>> {
    if !cache.contains_key(layout) {
        let Some(template) = pipeline_text(files_root, layout, diagnostics)? else {
            return Ok(None);
        };
        cache.insert(layout.to_string(), template);
    }
    Ok(cache.get(layout).map(String::as_str))
}

fn layout_cascade(
    start_dir: &str,
    files: &BTreeMap<String, FileMeta>,
    exclude: Option<&str>,
) -> Vec<String> {
    let mut dirs = Vec::new();
    let mut current = start_dir.to_string();
    loop {
        dirs.push(current.clone());
        if current.is_empty() {
            break;
        }
        current = path_dir(&current).to_string();
    }
    dirs.reverse();
    dirs.into_iter()
        .map(|dir| {
            if dir.is_empty() {
                "_layout.html".into()
            } else {
                format!("{dir}/_layout.html")
            }
        })
        .filter(|path| exclude != Some(path.as_str()) && files.contains_key(path))
        .collect()
}

fn render_layout(
    template: &str,
    page: &Page,
    content: &str,
    site_title: &str,
    diagnostics: &mut Vec<Value>,
    path: &str,
) -> String {
    let slots = BTreeMap::from([
        ("content", content),
        ("page.title", page.title.as_str()),
        (
            "page.description",
            page.description.as_deref().unwrap_or_default(),
        ),
        ("page.date", page.date.as_deref().unwrap_or_default()),
        ("site.title", site_title),
    ]);
    let mut unresolved = BTreeSet::new();
    layout_slot_regex()
        .replace_all(template, |captures: &regex::Captures<'_>| {
            let raw = captures.get(1).is_some();
            let name = captures
                .get(1)
                .or_else(|| captures.get(2))
                .expect("layout slot name")
                .as_str();
            let Some(value) = slots.get(name) else {
                if unresolved.insert(name.to_string()) {
                    diagnostics.push(json!({"code":"layout_unresolved_slot","severity":"warning","message":"A layout slot could not be resolved and was left as-is.","path":path,"details":{"slot":name}}));
                }
                return captures[0].to_string();
            };
            if raw || name == "content" {
                (*value).to_string()
            } else {
                escape_html(value)
            }
        })
        .into_owned()
}

fn layout_slot_regex() -> &'static Regex {
    static CELL: OnceLock<Regex> = OnceLock::new();
    CELL.get_or_init(|| {
        Regex::new(r"\{\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}\}|\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}")
            .expect("layout slot regex compiles")
    })
}

fn pipeline_text(
    files_root: &Path,
    path: &str,
    diagnostics: &mut Vec<Value>,
) -> Result<Option<String>> {
    match read_bounded(&files_root.join(path), PIPELINE_SOURCE_MAX_BYTES) {
        Ok(bytes) => Ok(Some(String::from_utf8_lossy(&bytes).into_owned())),
        Err(FinalizeError::Invalid {
            code: "source_too_large",
            ..
        }) => {
            // Several passes read the same source; report it once.
            let reported = diagnostics.iter().any(|diagnostic| {
                diagnostic.get("code") == Some(&json!("pipeline_source_too_large"))
                    && diagnostic.get("path") == Some(&json!(path))
            });
            if !reported {
                // Only ordinary HTML is served as itself: a partial-named file
                // stays private when unread, and layouts and `_pages`
                // templates are compile inputs.
                let lower = path.to_ascii_lowercase();
                let basename = path.rsplit('/').next().unwrap_or(path);
                let served = (lower.ends_with(".html") || lower.ends_with(".htm"))
                    && !basename.starts_with('_')
                    && !basename.starts_with('.')
                    && !crate::serving_paths::is_private_serving_path(path);
                let message = if served {
                    "This HTML file exceeds the 2 MiB content-pipeline limit, so block rendering, includes and page decoration were skipped. It is still served as uploaded."
                } else {
                    "This content-pipeline source exceeds the 2 MiB limit, so it was not rendered or applied."
                };
                diagnostics.push(json!({
                    "code":"pipeline_source_too_large",
                    "severity":"warning",
                    "message":message,
                    "path":path
                }));
            }
            Ok(None)
        }
        Err(error) => Err(error),
    }
}

struct HtmlDecorationContext<'a> {
    page: Option<&'a Page>,
    config: &'a Map<String, Value>,
    viewer: &'a Map<String, Value>,
    files: &'a BTreeMap<String, FileMeta>,
    meta_tags: bool,
    theme_available: bool,
    path: &'a str,
    share_image_source: Option<ShareImageSource<'a>>,
}

fn cache_busted_local_asset(asset: &str, files: &BTreeMap<String, FileMeta>) -> String {
    if asset.contains('?') || asset.contains('#') {
        return asset.to_string();
    }
    let Some(path) = asset.strip_prefix('/') else {
        return asset.to_string();
    };
    let Some(file) = files.get(path) else {
        return asset.to_string();
    };
    let digest = file.sha256.strip_prefix("sha256:").unwrap_or(&file.sha256);
    let Some(short) = digest.get(..12) else {
        return asset.to_string();
    };
    format!("{asset}?v={short}")
}

/// Only the provider's conventional root icon locations need an alias.
pub(crate) fn provider_reserved_icon_path(path: &str) -> bool {
    path == "/favicon.ico"
        || path == "/apple-touch-icon.png"
        || path
            .strip_prefix("/apple-touch-icon-")
            .is_some_and(|variant| {
                variant.ends_with(".png") && !variant.contains('/') && !variant.contains(';')
            })
}

fn provider_safe_icon_urls(html: &str, page_path: &str) -> String {
    let Ok(document) = url::Url::parse(&format!("https://local.invalid/{page_path}")) else {
        return html.to_string();
    };
    let href = html_base_href(html);
    // An explicit base authority is external even if it happens to match our
    // synthetic origin. Do not change remote, protocol-relative or data URLs.
    if href.as_deref().is_some_and(image_reference_has_origin) {
        return html.to_string();
    }
    let base = href
        .as_deref()
        .and_then(|href| document.join(href).ok())
        .unwrap_or_else(|| document.clone());
    rewrite_str(
        html,
        RewriteStrSettings::new().append_element_content_handler(element!(
            "head link[href]",
            move |element| {
                if element
                    .get_attribute("rel")
                    .is_some_and(|rel| rel.split_ascii_whitespace().any(is_icon_rel_token))
                {
                    if let Some(reference) = element.get_attribute("href") {
                        if !reference.trim().is_empty() && !image_reference_has_origin(&reference) {
                            if let Ok(mut resolved) = base.join(reference.trim()) {
                                if resolved.origin() == document.origin()
                                    && provider_reserved_icon_path(resolved.path())
                                {
                                    resolved.set_path(&format!("{};sf-icon", resolved.path()));
                                    element.set_attribute(
                                        "href",
                                        &resolved[url::Position::BeforePath..],
                                    )?;
                                }
                            }
                        }
                    }
                }
                Ok(())
            }
        )),
    )
    .unwrap_or_else(|_| html.to_string())
}

/// Standard 32-bit FNV-1a offset keeps title-derived hues stable across Rust
/// and platform versions instead of depending on a process-randomized hasher.
const FAVICON_HASH_OFFSET: u32 = 2_166_136_261;
/// Standard 32-bit FNV-1a prime provides an even, deterministic hue spread for
/// short capsule titles without storing any favicon state.
const FAVICON_HASH_PRIME: u32 = 16_777_619;

/// Path browsers probe for a site icon when a document declares no `<link>`.
/// A version that ships this file has declared an icon just as surely as one
/// that writes the tag, so the generated placeholder must stand down.
pub(crate) const IMPLICIT_FAVICON_PATH: &str = "favicon.ico";

/// `rel` tokens that mark an author-supplied site icon. `shortcut icon` parses
/// as two tokens, so plain `icon` covers it. The Apple variants address the
/// home-screen slot rather than the tab, but a version carrying one has a real
/// brand icon, and stamping a generated letter tile over it is exactly the
/// branding we must not do.
fn is_icon_rel_token(token: &str) -> bool {
    token.eq_ignore_ascii_case("icon")
        || token.eq_ignore_ascii_case("apple-touch-icon")
        || token.eq_ignore_ascii_case("apple-touch-icon-precomposed")
}

fn generated_favicon(title: &str) -> String {
    let title = title.trim();
    let hash = title
        .as_bytes()
        .iter()
        .fold(FAVICON_HASH_OFFSET, |hash, byte| {
            (hash ^ u32::from(*byte)).wrapping_mul(FAVICON_HASH_PRIME)
        });
    let hue = hash % 360;
    let initial = title
        .chars()
        .find(|character| !character.is_whitespace())
        .map(|character| character.to_uppercase().collect::<String>())
        .filter(|initial| !initial.is_empty())
        .unwrap_or_else(|| "S".into());
    let svg = format!(
        "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 64 64\"><rect width=\"64\" height=\"64\" rx=\"14\" fill=\"hsl({hue} 65% 32%)\"/><text x=\"32\" y=\"43\" text-anchor=\"middle\" font-family=\"system-ui,sans-serif\" font-size=\"36\" font-weight=\"700\" fill=\"white\">{}</text></svg>",
        escape_html(&initial)
    );
    let mut encoded = String::with_capacity(svg.len() * 3);
    for byte in svg.bytes() {
        write!(&mut encoded, "%{byte:02X}").expect("writing to a String cannot fail");
    }
    format!("data:image/svg+xml,{encoded}")
}

/// Whether lol_html finds a `<body>` element, the anchor decoration places the
/// bodyEnd snippets against.
fn html_has_body(source: &str) -> bool {
    let found = Rc::new(Cell::new(false));
    let sink = Rc::clone(&found);
    let _ = scan_html(
        source,
        RewriteStrSettings::new().append_element_content_handler(element!("body", move |_| {
            sink.set(true);
            Ok(())
        })),
    );
    found.get()
}

/// The API's page screenshot route for one published file URL. The API
/// captures the page itself and follows the file's canonical redirect.
fn page_screenshot_image_url(share_image: &ShareImageSource<'_>, path: &str) -> String {
    let mut page_url = share_image.origin.clone();
    page_url.set_path(&format!("/{}", path.replace('%', "%25")));
    let mut image = share_image.screenshot_url.clone();
    image
        .query_pairs_mut()
        .clear()
        .append_pair("url", page_url.as_str());
    image.to_string()
}

/// Where a public page's fallback share image comes from: the live origin the
/// page is captured at, and the API route that serves the capture.
#[derive(Clone, Copy)]
pub struct ShareImageSource<'a> {
    pub origin: &'a url::Url,
    pub screenshot_url: &'a url::Url,
}

/// Elements a browser keeps in the document's head: the head ends at the
/// first element outside this list, whether or not the page wrote `<head>`
/// (HTML parsing, the "in head" and "after head" insertion modes).
const HEAD_ELEMENTS: &[&str] = &[
    "html", "head", "base", "basefont", "bgsound", "link", "meta", "noscript", "script", "style",
    "template", "title",
];

/// The decorated document, and whether it carries the bodyEnd snippets (false
/// only for a document with no `<body>` while there were some to place).
fn decorate_html(
    source: &str,
    context: HtmlDecorationContext<'_>,
    diagnostics: &mut Vec<Value>,
) -> Result<(String, bool)> {
    let HtmlDecorationContext {
        page,
        config,
        viewer,
        files,
        meta_tags,
        theme_available,
        path,
        share_image_source,
    } = context;
    let serve_time_additions =
        config.get("sdk_loader_runtime").and_then(Value::as_bool) == Some(true);
    let html = if source.contains("<!-- spacefast:") {
        strip_generated_html_blocks(source, serve_time_additions)
    } else {
        source.to_string()
    };
    // The head anchor follows one rule with the runtime's streaming filter
    // (`_stattic_html_head_anchor` in runtime/engine/shared/html-insert.php),
    // pinned by runtime/tests/fixtures/html-head-anchor.json: the first
    // `<head>` outside `<template>`, `<svg>` and `<math>`, else the first
    // `<html>` start tag. A browser never makes a head inside those, so markup
    // placed there would never run.
    //
    // What the author already declared is read from the head they wrote. An
    // explicit `<head>` runs to `</head>` or `<body>`, whatever it holds: an
    // inline svg sprite, a tracking pixel or a GTM iframe in it does not end
    // it, and document.title and crawlers still take a `<title>` or `<meta>`
    // after one. Outside an explicit `<head>`, the head is what a browser
    // builds: everything before the first body content element (a `<title>`
    // after `</head>` still lands in it). So neither page's own `<title>` and
    // `<meta>` are duplicated.
    let inert = Rc::new(Cell::new(0usize));
    let in_head = Rc::new(Cell::new(true));
    let explicit_head_open = Rc::new(Cell::new(false));
    let root_start = Rc::new(Cell::new(None::<usize>));
    let has_head = Rc::new(Cell::new(false));
    let has_body = Rc::new(Cell::new(false));
    let has_title = Rc::new(Cell::new(false));
    let has_favicon = Rc::new(Cell::new(false));
    let has_theme_stylesheet = Rc::new(Cell::new(false));
    let title_text = Rc::new(RefCell::new(String::new()));
    let meta_names = Rc::new(RefCell::new(BTreeSet::<String>::new()));
    let meta_properties = Rc::new(RefCell::new(BTreeSet::<String>::new()));
    let declares_preview_image = Rc::new(Cell::new(false));
    let head_start = Rc::new(Cell::new(None::<usize>));
    let head_end = Rc::new(Cell::new(None::<usize>));
    let body_start_offset = Rc::new(Cell::new(None::<usize>));
    let body_end_offset = Rc::new(Cell::new(None::<usize>));
    let analysis = scan_html(
        &html,
        RewriteStrSettings::new()
            // Without an explicit `<head>`, the head ends at the first element
            // a browser puts in the body. Registered first, so an `<svg>` or
            // `<math>` that starts the body ends the head before it counts as
            // inert.
            .append_element_content_handler(element!("*", {
                let inert = Rc::clone(&inert);
                let in_head = Rc::clone(&in_head);
                let explicit_head_open = Rc::clone(&explicit_head_open);
                move |element| {
                    if inert.get() == 0
                        && !explicit_head_open.get()
                        && !HEAD_ELEMENTS.contains(&element.tag_name().as_str())
                    {
                        in_head.set(false);
                    }
                    Ok(())
                }
            }))
            .append_element_content_handler(element!("template, svg, math", {
                let inert = Rc::clone(&inert);
                move |element| {
                    // `<svg/>` is empty; `<template/>` still opens.
                    if !element.can_have_content() {
                        return Ok(());
                    }
                    inert.set(inert.get() + 1);
                    let inert = Rc::clone(&inert);
                    element.on_end_tag(end_tag!(move |_| {
                        inert.set(inert.get().saturating_sub(1));
                        Ok(())
                    }))?;
                    Ok(())
                }
            }))
            .append_element_content_handler(element!("html", {
                let inert = Rc::clone(&inert);
                let root_start = Rc::clone(&root_start);
                move |element| {
                    if inert.get() == 0 && root_start.get().is_none() {
                        root_start.set(Some(element.source_location().bytes().end));
                    }
                    Ok(())
                }
            }))
            .append_element_content_handler(element!("head", {
                let inert = Rc::clone(&inert);
                let in_head = Rc::clone(&in_head);
                let explicit_head_open = Rc::clone(&explicit_head_open);
                let has_head = Rc::clone(&has_head);
                let head_start = Rc::clone(&head_start);
                let head_end = Rc::clone(&head_end);
                move |element| {
                    if inert.get() > 0 || has_head.replace(true) {
                        return Ok(());
                    }
                    head_start.set(Some(element.source_location().bytes().end));
                    // A `<head>` after body content is not the document's head.
                    explicit_head_open.set(in_head.get());
                    // After `</head>` the browser's rule applies again: a
                    // `<title>` there still lands in the head.
                    let explicit_head_open = Rc::clone(&explicit_head_open);
                    let head_end = Rc::clone(&head_end);
                    element.on_end_tag(end_tag!(move |end| {
                        head_end.set(Some(end.source_location().bytes().start));
                        explicit_head_open.set(false);
                        Ok(())
                    }))?;
                    Ok(())
                }
            }))
            .append_element_content_handler(element!("body", {
                let inert = Rc::clone(&inert);
                let in_head = Rc::clone(&in_head);
                let explicit_head_open = Rc::clone(&explicit_head_open);
                let has_body = Rc::clone(&has_body);
                let body_start_offset = Rc::clone(&body_start_offset);
                let body_end_offset = Rc::clone(&body_end_offset);
                move |element| {
                    if inert.get() == 0 {
                        explicit_head_open.set(false);
                        in_head.set(false);
                    }
                    if has_body.replace(true) {
                        return Ok(());
                    }
                    body_start_offset.set(Some(element.source_location().bytes().end));
                    let body_end_offset = Rc::clone(&body_end_offset);
                    element.on_end_tag(end_tag!(move |end| {
                        body_end_offset.set(Some(end.source_location().bytes().start));
                        Ok(())
                    }))?;
                    Ok(())
                }
            }))
            // Only the document's head counts: never a `<head>` inside
            // `<template>`, nor anything inert inside the head.
            .append_element_content_handler(element!("title", {
                let inert = Rc::clone(&inert);
                let in_head = Rc::clone(&in_head);
                let has_title = Rc::clone(&has_title);
                move |_| {
                    if in_head.get() && inert.get() == 0 {
                        has_title.set(true);
                    }
                    Ok(())
                }
            }))
            .append_element_content_handler(element!("link[href]", {
                let inert = Rc::clone(&inert);
                let in_head = Rc::clone(&in_head);
                let has_theme_stylesheet = Rc::clone(&has_theme_stylesheet);
                move |element| {
                    if in_head.get()
                        && inert.get() == 0
                        && element.get_attribute("href").is_some_and(|href| {
                            href.split(['?', '#']).next() == Some(THEME_STYLESHEET_URL)
                        })
                    {
                        has_theme_stylesheet.set(true);
                    }
                    Ok(())
                }
            }))
            .append_element_content_handler(text!("title", {
                let inert = Rc::clone(&inert);
                let in_head = Rc::clone(&in_head);
                let title_text = Rc::clone(&title_text);
                move |chunk| {
                    if in_head.get() && inert.get() == 0 {
                        title_text.borrow_mut().push_str(chunk.as_str());
                    }
                    Ok(())
                }
            }))
            .append_element_content_handler(element!("meta", {
                let inert = Rc::clone(&inert);
                let in_head = Rc::clone(&in_head);
                let meta_names = Rc::clone(&meta_names);
                let meta_properties = Rc::clone(&meta_properties);
                move |element| {
                    if !in_head.get() || inert.get() > 0 {
                        return Ok(());
                    }
                    if let Some(name) = element.get_attribute("name") {
                        meta_names
                            .borrow_mut()
                            .insert(name.trim().to_ascii_lowercase());
                    }
                    if let Some(property) = element.get_attribute("property") {
                        meta_properties
                            .borrow_mut()
                            .insert(property.trim().to_ascii_lowercase());
                    }
                    Ok(())
                }
            }))
            // Unfurlers read preview images from wherever the tag sits, so an
            // authored one anywhere in the document stands the fallback down.
            .append_element_content_handler(element!("meta", {
                let declares_preview_image = Rc::clone(&declares_preview_image);
                move |element| {
                    if ["property", "name"].iter().any(|attribute| {
                        element.get_attribute(attribute).is_some_and(|key| {
                            PREVIEW_IMAGE_META.contains(&key.trim().to_ascii_lowercase().as_str())
                        })
                    }) {
                        declares_preview_image.set(true);
                    }
                    Ok(())
                }
            }))
            .append_element_content_handler(element!("link", {
                let inert = Rc::clone(&inert);
                let in_head = Rc::clone(&in_head);
                let has_favicon = Rc::clone(&has_favicon);
                move |element| {
                    if in_head.get()
                        && inert.get() == 0
                        && element
                            .get_attribute("rel")
                            .is_some_and(|rel| rel.split_ascii_whitespace().any(is_icon_rel_token))
                    {
                        has_favicon.set(true);
                    }
                    Ok(())
                }
            })),
    );
    if analysis.is_err() {
        diagnostics.push(json!({"code":"html_parse_failed","severity":"warning","message":"An HTML file could not be parsed; decoration was skipped.","path":path}));
        // Legacy finalization passes malformed source through byte-for-byte.
        let output = if serve_time_additions {
            html
        } else {
            source.to_string()
        };
        return Ok((output, inject_snippets(config, "bodyEnd").is_empty()));
    }
    let existing_title = has_title
        .get()
        .then(|| title_text.borrow().trim().to_string())
        .filter(|value| !value.is_empty());
    let meta = config.get("meta").and_then(Value::as_object);
    let title = page
        .map(|p| p.title.clone())
        .or(existing_title.clone())
        .or_else(|| string_in_opt(meta, "title"))
        .or_else(|| string_in(viewer, "title"));
    let description = page
        .and_then(|p| p.description.clone())
        .or_else(|| string_in_opt(meta, "description"))
        .or_else(|| string_in(viewer, "description"));
    let image = page
        .and_then(|p| p.image.clone())
        .or_else(|| string_in_opt(meta, "image"))
        .or_else(|| string_in(viewer, "og_image_path"))
        .map(|image| cache_busted_local_asset(&image, files));
    let favicon =
        string_in_opt(meta, "favicon").map(|favicon| cache_busted_local_asset(&favicon, files));
    let mut head = Vec::new();
    let mut share_image = Vec::<String>::new();
    let optional_meta = if page.is_none() && serve_time_additions {
        r#" data-spacefast-generated-meta="v1""#
    } else {
        ""
    };
    // The author's icon always wins. Declare shipped root icons explicitly so
    // the provider-safe URL pass can keep them on the runtime serving ladder.
    // The generated letter tile is platform metadata like the title and share
    // tags below: a page with platform meta off (injection off) gets none.
    if !has_favicon.get() {
        let generated =
            favicon.is_none() && !files.contains_key(IMPLICIT_FAVICON_PATH) && meta_tags;
        let marker = if generated { optional_meta } else { "" };
        let href = match favicon {
            Some(favicon) => Some(favicon),
            None if files.contains_key(IMPLICIT_FAVICON_PATH) => Some(cache_busted_local_asset(
                &format!("/{IMPLICIT_FAVICON_PATH}"),
                files,
            )),
            None if !meta_tags => None,
            None => {
                let fallback_title;
                let favicon_title = if let Some(title) = title.as_deref() {
                    title
                } else {
                    fallback_title = title_from_path(path);
                    &fallback_title
                };
                Some(generated_favicon(favicon_title))
            }
        };
        if let Some(href) = href {
            head.push(format!(
                "<link rel=\"icon\" href=\"{}\"{marker}>",
                escape_attr(&href)
            ));
        }
    }
    if theme_available && !has_theme_stylesheet.get() {
        head.push(format!(
            "<link rel=\"stylesheet\" href=\"{THEME_STYLESHEET_URL}\">"
        ));
    }
    if meta_tags {
        if !has_title.get() {
            if let Some(value) = &title {
                head.push(format!("<title>{}</title>", escape_html(value)));
            }
        }
        // An authored `<title>` is already HTML text, and its character
        // references decode the same in an attribute: it is carried as written
        // with only its quotes escaped, or `A &amp; B` would read
        // `A &amp;amp; B`. Every other source is plain text.
        let title_attribute = title.as_deref().map(|value| {
            if page.is_none() && existing_title.is_some() {
                value.replace('"', "&quot;")
            } else {
                escape_attr(value)
            }
        });
        if !meta_properties.borrow().contains("og:title") {
            if let Some(value) = &title_attribute {
                head.push(format!(
                    "<meta property=\"og:title\" content=\"{value}\"{optional_meta}>"
                ));
            }
        }
        if !meta_names.borrow().contains("twitter:title") {
            if let Some(value) = &title_attribute {
                head.push(format!(
                    "<meta name=\"twitter:title\" content=\"{value}\"{optional_meta}>"
                ));
            }
        }
        if !meta_names.borrow().contains("description") {
            if let Some(value) = &description {
                head.push(format!(
                    "<meta name=\"description\" content=\"{}\"{optional_meta}>",
                    escape_attr(value)
                ));
            }
        }
        if !meta_properties.borrow().contains("og:description") {
            if let Some(value) = &description {
                head.push(format!(
                    "<meta property=\"og:description\" content=\"{}\"{optional_meta}>",
                    escape_attr(value)
                ));
            }
        }
        if !meta_properties.borrow().contains("og:image") {
            if let Some(value) = &image {
                head.push(format!(
                    "<meta property=\"og:image\" content=\"{}\"{optional_meta}>",
                    escape_attr(value)
                ));
            }
        }
        // The API captures the published file URL and follows its canonical
        // redirects. Serving filters marked fallbacks by current public access.
        let fallback =
            (image.is_none() && !declares_preview_image.get()).then(|| match share_image_source {
                Some(source) => (
                    page_screenshot_image_url(&source, path),
                    "summary_large_image",
                ),
                None => (Brand::default().share_image_url, "summary"),
            });
        if let Some((image_url, _)) = &fallback {
            share_image.push(format!(
                "<meta data-spacefast-auto-image=\"og:image\" property=\"og:image\" content=\"{}\">",
                escape_attr(image_url)
            ));
        }
        if !meta_names.borrow().contains("twitter:card")
            && (title.is_some() || image.is_some() || fallback.is_some())
        {
            if image.is_some() {
                head.push(format!(
                    "<meta name=\"twitter:card\" content=\"summary_large_image\"{optional_meta}>"
                ));
            } else if let Some((_, card)) = fallback {
                share_image.push(format!("<meta name=\"twitter:card\" content=\"{card}\" data-spacefast-auto-image=\"twitter:card\">"));
            } else {
                head.push(format!(
                    "<meta name=\"twitter:card\" content=\"summary\"{optional_meta}>"
                ));
            }
        }
    }
    head.extend(inject_snippets(config, "head"));
    // Head markup goes inside the anchor head, at its end; a page with no
    // head gets it just past `<html>`, where the runtime places it too.
    let head_anchor = head_start.get().or(root_start.get());
    let head_close = if has_head.get() {
        head_end.get()
    } else {
        root_start.get()
    };
    let head_block = if head.is_empty() {
        String::new()
    } else if head_anchor.is_some() {
        marked_block("head", &head)
    } else {
        diagnostics.push(json!({"code":"html_no_head","severity":"warning","message":"An HTML file has no head or html element; head decoration was skipped.","path":path}));
        String::new()
    };
    let mut body_start = Vec::new();
    let noscript = inject_snippets(config, "noscript");
    if !noscript.is_empty() {
        body_start.push(marked_block("noscript", &noscript));
    }
    let start = inject_snippets(config, "bodyStart");
    if !start.is_empty() {
        body_start.push(marked_block("body-start", &start));
    }
    let body_start = body_start.concat();
    let end = inject_snippets(config, "bodyEnd");
    let body_end = if end.is_empty() {
        String::new()
    } else {
        marked_block("body-end", &end)
    };
    let body_decorated = body_end.is_empty() || body_end_offset.get().is_some();
    if (!body_start.is_empty() || !body_end.is_empty()) && !has_body.get() {
        diagnostics.push(json!({"code":"html_no_body","severity":"warning","message":"An HTML file has no body element; body decoration was skipped.","path":path}));
    }
    let mut insertions = Vec::<(usize, String)>::new();
    if !head_block.is_empty() {
        if let Some(offset) = head_close {
            insertions.push((offset, head_block));
        }
    }
    // Pushed second so that at a shared offset (no head) it lands first.
    if !share_image.is_empty() {
        if let Some(offset) = head_anchor {
            insertions.push((offset, marked_block("share-image", &share_image)));
        }
    }
    if !body_start.is_empty() {
        if let Some(offset) = body_start_offset.get() {
            insertions.push((offset, body_start));
        }
    }
    if !body_end.is_empty() {
        if let Some(offset) = body_end_offset.get() {
            insertions.push((offset, body_end));
        }
    }
    insertions.sort_by_key(|(offset, _)| std::cmp::Reverse(*offset));
    let mut output = html;
    for (offset, block) in insertions {
        output.insert_str(offset, &block);
    }
    Ok((output, body_decorated))
}

fn strip_generated_html_blocks(source: &str, exact_markers: bool) -> String {
    let open = Rc::new(RefCell::new(BTreeMap::<String, usize>::new()));
    let ranges = Rc::new(RefCell::new(Vec::<std::ops::Range<usize>>::new()));
    let open_for_handler = Rc::clone(&open);
    let ranges_for_handler = Rc::clone(&ranges);
    let _ = scan_html(
        source,
        RewriteStrSettings::new().append_document_content_handler(doc_comments!(move |comment| {
            let location = comment.source_location().bytes();
            let legacy_marker;
            let marker = if exact_markers {
                let Some(marker) = source[location.clone()]
                    .strip_prefix("<!-- ")
                    .and_then(|comment| comment.strip_suffix(" -->"))
                else {
                    return Ok(());
                };
                marker
            } else {
                legacy_marker = comment.text();
                legacy_marker.trim()
            };
            if let Some(name) = marker.strip_prefix("spacefast:") {
                if matches!(
                    name,
                    "share-image" | "head" | "body-start" | "noscript" | "body-end"
                ) {
                    open_for_handler
                        .borrow_mut()
                        .entry(name.to_string())
                        .or_insert(location.start);
                }
            } else if let Some(name) = marker.strip_prefix("/spacefast:") {
                if let Some(start) = open_for_handler.borrow_mut().remove(name) {
                    let mut end = location.end;
                    if source.as_bytes().get(end) == Some(&b'\n') {
                        end += 1;
                    }
                    ranges_for_handler.borrow_mut().push(start..end);
                }
            }
            Ok(())
        })),
    );
    let mut output = source.to_string();
    let mut ranges = ranges.borrow().clone();
    ranges.sort_by_key(|range| std::cmp::Reverse(range.start));
    for range in ranges {
        output.replace_range(range, "");
    }
    output
}

// Tests adapted from the donor finalizer's `finalize_site` suite: fixtures
// call `materialize_html_pipeline` directly instead of running the (not yet
// ported) finalize orchestration, and assert against the working files root.
#[cfg(test)]
mod tests {
    use super::*;
    use crate::finalize::file_meta;
    use std::fs;
    use tempfile::{tempdir, TempDir};

    thread_local! {
        pub(super) static PARSES: Cell<usize> = const { Cell::new(0) };
    }

    struct PipelineRun {
        _temp: TempDir,
        files_root: std::path::PathBuf,
        files: BTreeMap<String, FileMeta>,
        result: Result<HtmlPipelineOutcome>,
        diagnostics: Vec<Value>,
    }

    /// A Space that already used the retired content features.
    const GRANDFATHERED: LegacyContent = LegacyContent {
        markdown: true,
        theme_json: true,
    };

    fn run_pipeline(files: &[(&str, &[u8])], metadata: Value, serving: Value) -> PipelineRun {
        run_pipeline_with(files, metadata, serving, None, GRANDFATHERED)
    }

    fn run_pipeline_with_origin(
        files: &[(&str, &[u8])],
        metadata: Value,
        serving: Value,
        origin: Option<ShareImageSource<'_>>,
    ) -> PipelineRun {
        run_pipeline_with(files, metadata, serving, origin, GRANDFATHERED)
    }

    fn run_pipeline_with(
        files: &[(&str, &[u8])],
        metadata: Value,
        serving: Value,
        origin: Option<ShareImageSource<'_>>,
        legacy_content: LegacyContent,
    ) -> PipelineRun {
        let temp = tempdir().unwrap();
        let files_root = temp.path().join("files");
        let mut map = BTreeMap::new();
        for (path, bytes) in files {
            let target = files_root.join(path);
            fs::create_dir_all(target.parent().unwrap()).unwrap();
            fs::write(&target, bytes).unwrap();
            map.insert((*path).to_string(), file_meta(path, bytes, None));
        }
        let serving = serving.as_object().cloned().unwrap_or_default();
        let metadata = metadata.as_object().cloned().unwrap_or_default();
        let viewer = Map::new();
        let mut diagnostics = Vec::new();
        let result = materialize_html_pipeline(
            &files_root,
            &mut map,
            HtmlPipelineContext {
                serving: &serving,
                metadata: &metadata,
                viewer: &viewer,
                assigned_hostnames: &["local.example.test".to_string()],
                share_image_source: origin,
                legacy_content,
            },
            &BTreeMap::new(),
            &mut diagnostics,
        );
        PipelineRun {
            _temp: temp,
            files_root,
            files: map,
            result,
            diagnostics,
        }
    }

    fn read(run: &PipelineRun, path: &str) -> String {
        fs::read_to_string(run.files_root.join(path)).unwrap()
    }

    fn diagnostic<'a>(run: &'a PipelineRun, code: &str) -> &'a Value {
        run.diagnostics
            .iter()
            .find(|diagnostic| diagnostic.get("code") == Some(&json!(code)))
            .unwrap_or_else(|| panic!("no {code} in {:?}", run.diagnostics))
    }

    fn has_diagnostic(run: &PipelineRun, code: &str) -> bool {
        run.diagnostics
            .iter()
            .any(|diagnostic| diagnostic.get("code") == Some(&json!(code)))
    }

    fn decorate_for_test(source: &str, config: Value) -> (String, Vec<Value>) {
        let config = config.as_object().cloned().unwrap_or_default();
        let viewer = Map::new();
        let files = BTreeMap::new();
        let mut diagnostics = Vec::new();
        let (html, _) = decorate_html(
            source,
            HtmlDecorationContext {
                page: None,
                config: &config,
                viewer: &viewer,
                files: &files,
                meta_tags: true,
                theme_available: true,
                path: "index.html",
                share_image_source: None,
            },
            &mut diagnostics,
        )
        .unwrap();
        (html, diagnostics)
    }

    #[test]
    fn head_anchor_matches_the_shared_fixture() {
        let fixture: Value = serde_json::from_str(include_str!(concat!(
            env!("CARGO_MANIFEST_DIR"),
            "/../../runtime/tests/fixtures/html-head-anchor.json"
        )))
        .expect("the shared head anchor fixture must be valid JSON");
        for case in fixture["cases"].as_array().unwrap() {
            let name = case["name"].as_str().unwrap();
            let (html, diagnostics) = decorate_for_test(
                &case.get("html").map_or_else(
                    || {
                        format!(
                            "{}{}",
                            case["before"].as_str().unwrap(),
                            case["after"].as_str().unwrap()
                        )
                    },
                    |html| html.as_str().unwrap().to_string(),
                ),
                json!({
                    "inject":{"head":["<meta name=\"injected\">"]},
                    "meta":{"title":"Configured","description":"Configured","favicon":"/configured.png"},
                }),
            );
            // The author's own head tags, with or without a `<head>` around
            // them, are never declared a second time.
            if case.get("authoredHead") == Some(&json!(true)) {
                // Up to the page's first body content; an `<svg><title>` in
                // the body is not a page title.
                let lower = html[..html.find("<p>").unwrap()].to_ascii_lowercase();
                for (needle, label) in [
                    ("<title", "title"),
                    ("name=\"description\"", "description"),
                    ("property=\"og:title\"", "og:title"),
                    ("property=\"og:description\"", "og:description"),
                    ("name=\"twitter:title\"", "twitter:title"),
                    ("rel=\"icon\"", "icon"),
                    (THEME_STYLESHEET_URL, "theme stylesheet"),
                ] {
                    assert_eq!(
                        lower.matches(needle).count(),
                        1,
                        "{name}: one {label}: {html}"
                    );
                }
                assert!(!html.contains("Configured"), "{name}: {html}");
            }
            match case.get("html").and_then(Value::as_str) {
                // No anchor: the page keeps every byte.
                Some(source) => {
                    assert_eq!(html, source, "{name}");
                    assert!(
                        diagnostics.iter().any(|d| d["code"] == "html_no_head"),
                        "{name}"
                    );
                }
                // The anchor is where the platform's share-image block lands,
                // and the head block goes in that same head, never inside an
                // element a browser keeps inert.
                None => {
                    let before = case["before"].as_str().unwrap();
                    let after = case["after"].as_str().unwrap();
                    assert!(
                        html.starts_with(&format!("{before}<!-- spacefast:share-image -->")),
                        "{name}: {html}"
                    );
                    let head_block = html.find("<!-- spacefast:head -->").unwrap();
                    let preceding = html[..head_block].to_ascii_lowercase();
                    for element in ["template", "svg", "math"] {
                        assert_eq!(
                            preceding.matches(&format!("<{element}>")).count(),
                            preceding.matches(&format!("</{element}>")).count(),
                            "{name}: the head block is inside <{element}>: {html}"
                        );
                    }
                    assert_eq!(
                        strip_generated_html_blocks(&html, false),
                        format!("{before}{after}"),
                        "{name}"
                    );
                }
            }
        }
    }

    #[test]
    fn html_contract_anchors_match_the_shared_fixture() {
        let fixture: Value = serde_json::from_str(include_str!(concat!(
            env!("CARGO_MANIFEST_DIR"),
            "/../../runtime/tests/fixtures/html-contract/anchors.json"
        )))
        .unwrap();
        for case in fixture["cases"].as_array().unwrap() {
            let name = case["name"].as_str().unwrap();
            let pad = case["pad"].as_u64().unwrap_or(0) as usize;
            let source = case["html"]
                .as_str()
                .unwrap()
                .replace("%PAD%", &"x".repeat(pad));
            let (mut html, _) = decorate_for_test(
                &source,
                json!({
                    "inject": {
                        "head": ["<meta name=\"test-head\">"],
                        "bodyStart": ["<i>start</i>"],
                        "bodyEnd": ["<i>end</i>"],
                    },
                }),
            );
            let mut offsets = BTreeMap::new();
            // Walk the generated blocks in output order so every offset refers
            // to the original page, even when more than one block shares an anchor.
            let blocks = [
                ("head", "share-image"),
                ("headEnd", "head"),
                ("bodyStart", "body-start"),
                ("bodyEnd", "body-end"),
            ];
            while let Some((at, key, marker)) = blocks
                .iter()
                .filter_map(|(key, marker)| {
                    html.find(&format!("<!-- spacefast:{marker} -->"))
                        .map(|at| (at, *key, *marker))
                })
                .min()
            {
                let end = format!("<!-- /spacefast:{marker} -->\n");
                let end_at = at + html[at..].find(&end).unwrap() + end.len();
                html.replace_range(at..end_at, "");
                offsets.insert(key, at);
            }
            assert_eq!(html, source, "{name}");
            for (key, _) in blocks {
                // When existing markup suppresses the share-image block and
                // both head anchors coincide, the ordinary head block pins it.
                let placed = offsets.get(key).or_else(|| {
                    if key == "head" && case["head"] == case["headEnd"] {
                        offsets.get("headEnd")
                    } else {
                        None
                    }
                });
                assert_eq!(
                    placed.copied(),
                    case[key].as_u64().map(|offset| offset as usize),
                    "{name}: {key}"
                );
            }
        }
    }

    #[test]
    fn authored_titles_are_not_escaped_twice() {
        let (html, _) = decorate_for_test(
            "<html><head><title>A &amp; B \"quoted\"</title></head><body></body></html>",
            json!({}),
        );
        assert!(
            html.contains("<meta property=\"og:title\" content=\"A &amp; B &quot;quoted&quot;\">"),
            "{html}"
        );
        assert!(
            html.contains("<meta name=\"twitter:title\" content=\"A &amp; B &quot;quoted&quot;\">"),
            "{html}"
        );
        // A configured title is plain text and is escaped once.
        let (html, _) = decorate_for_test(
            "<html><head></head><body></body></html>",
            json!({"meta":{"title":"A & B"}}),
        );
        assert!(
            html.contains("<meta property=\"og:title\" content=\"A &amp; B\">"),
            "{html}"
        );
        assert!(html.contains("<title>A &amp; B</title>"), "{html}");
    }

    #[test]
    fn html_decoration_uses_document_structure_and_preserves_user_markup() {
        let source = br#"<!DOCTYPE html><HTML><head data-x='1'><META CONTENT='kept' NAME=description><meta name='twitter:title' content='mine'></head><body class = "original"><svg><title>Not the document title</title></svg><script>const fake = '</head><title>wrong</title><!-- spacefast:head -->';</script><p>Body</p></body></HTML>"#;
        let cover = b"cover-image";
        let run = run_pipeline(
            &[("index.html", source), ("cover.png", cover)],
            json!({"mode":"website"}),
            json!({"config":{
                "platform_meta":true,
                "meta":{"title":"Real title","description":"replacement forbidden","image":"/cover.png"},
                "inject":{"head":["<meta name=\"owned\" content=\"yes\">"],"bodyStart":["<aside>start</aside>"],"bodyEnd":["<aside>end</aside>"]}
            }}),
        );
        run.result.as_ref().unwrap();
        let html = read(&run, "index.html");
        assert!(html.contains("<title>Real title</title>"));
        assert_eq!(html.matches("name=\"description\"").count(), 0);
        assert!(html.contains("<META CONTENT='kept' NAME=description>"));
        assert!(html.contains("const fake = '</head><title>wrong</title><!-- spacefast:head -->'"));
        assert!(html.contains("<body class = \"original\"><!-- spacefast:body-start -->"));
        assert!(html.contains("<!-- spacefast:body-end -->"));
        assert_eq!(html.matches("twitter:title").count(), 1);
        assert!(html.contains("name=\"twitter:card\" content=\"summary_large_image\""));
        assert_eq!(html.matches("property=\"og:image\"").count(), 1);
        assert!(html.contains(&format!(
            "property=\"og:image\" content=\"/cover.png?v={}\"",
            &crate::finalize::sha256(cover)[..12]
        )));
        assert_eq!(html.matches("rel=\"icon\"").count(), 1);
        assert!(html.contains("href=\"data:image/svg+xml,"));
        assert!(html.contains("%3E%52%3C%2F%74%65%78%74%3E"));
        assert!(!html.contains("/__spacefast_generated/theme.css"));
        // The pipeline reports the image the served page advertises as its
        // link preview, as the file it names.
        assert_eq!(
            run.result.as_ref().unwrap().preview_images,
            BTreeSet::from(["cover.png".to_string()])
        );

        // External URLs are not local declarations. Page-relative references
        // resolve from the document, including parent segments and queries.
        let hand_written = br#"<html><head><meta property="og:image" content="https://site.view.fast/assets/og.jpg?v=c778f02a"><meta name="twitter:image" content="../share%20image.png?v=1"><meta property="og:image:url" content="//cdn.example.test/remote.png"><meta property="og:image:secure_url" content="https://local.example.test/known.png"><meta property="og:title" content="/title.png"></head><body></body></html>"#;
        let run = run_pipeline(
            &[("trip/index.html", hand_written)],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        assert_eq!(
            run.result.as_ref().unwrap().preview_images,
            BTreeSet::from(["share image.png".to_string(), "known.png".to_string()])
        );

        assert_eq!(
            run.result.as_ref().unwrap().preview_image_hosts,
            BTreeMap::from([
                (
                    "assets/og.jpg".into(),
                    BTreeSet::from(["site.view.fast".into()])
                ),
                (
                    "remote.png".into(),
                    BTreeSet::from(["cdn.example.test".into()])
                ),
            ])
        );
        assert!(read(&run, "trip/index.html").contains("content=\"/share%20image.png?v=1\""));

        let external_base = run_pipeline(
            &[
                ("trip/index.html", br#"<html><head><meta property="og:image" content="cover.png"><base href="https://cdn.example.test/images/"></head><body></body></html>"#),
                ("collision.html", br#"<html><head><base href="https://local.invalid/"><meta property="og:image" content="secret.png"></head><body></body></html>"#),
                ("authority.html", br#"<html><head><meta property="og:image" content="\\local.invalid/secret.png"></head><body></body></html>"#),
            ],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        assert_eq!(
            external_base.result.unwrap().preview_images,
            BTreeSet::new()
        );

        let favicon = b"author icon";
        let run = run_pipeline(
            &[("index.html", source), ("favicon.svg", favicon)],
            json!({"mode":"website"}),
            json!({"config":{
                "platform_meta":true,
                "meta":{"title":"Real title","favicon":"/favicon.svg"}
            }}),
        );
        run.result.as_ref().unwrap();
        let html = read(&run, "index.html");
        assert_eq!(html.matches("rel=\"icon\"").count(), 1);
        assert!(html.contains(&format!(
            "href=\"/favicon.svg?v={}\"",
            &crate::finalize::sha256(favicon)[..12]
        )));
        assert!(!html.contains("data:image/svg+xml"));

        let authored = br#"<html><head><title>Mine</title><link rel="shortcut icon" href="/mine.ico"></head><body></body></html>"#;
        let run = run_pipeline(
            &[("index.html", authored)],
            json!({"mode":"website"}),
            json!({"config":{"platform_meta":true,"meta":{"favicon":"/configured.svg"}}}),
        );
        run.result.as_ref().unwrap();
        let html = read(&run, "index.html");
        assert_eq!(html.matches("rel=\"icon\"").count(), 0);
        assert!(html.contains("rel=\"shortcut icon\" href=\"/mine.ico\""));
        assert!(!html.contains("/configured.svg"));

        // An apple-touch-icon is a real brand icon; the placeholder stands down.
        let apple = br#"<html><head><title>Mine</title><link rel="apple-touch-icon" href="/touch.png"></head><body></body></html>"#;
        let run = run_pipeline(
            &[("index.html", apple)],
            json!({"mode":"website"}),
            json!({"config":{"platform_meta":true}}),
        );
        run.result.as_ref().unwrap();
        let html = read(&run, "index.html");
        assert_eq!(html.matches("rel=\"icon\"").count(), 0);
        assert!(!html.contains("data:image/svg+xml"));

        // Declare a shipped icon on a URL that reaches the runtime, rather than
        // relying on the provider-owned conventional browser probe.
        let undeclared = br#"<html><head><title>Mine</title></head><body></body></html>"#;
        let run = run_pipeline(
            &[("index.html", undeclared), ("favicon.ico", b"author icon")],
            json!({"mode":"website"}),
            json!({"config":{"platform_meta":true}}),
        );
        run.result.as_ref().unwrap();
        let html = read(&run, "index.html");
        assert!(html.contains(&format!(
            "href=\"/favicon.ico;sf-icon?v={}\"",
            &crate::finalize::sha256(b"author icon")[..12]
        )));
        assert!(!html.contains("data:image/svg+xml"));

        // Relative root-resolving references use the document/base URL. A
        // remote base or icon authority must never be treated as a local file.
        let run = run_pipeline(
            &[
                ("docs/index.html", br#"<html><head><base href="../"><link rel="ICON" href="./favicon.ico?x=1&amp;y=2#tab"><link rel="apple-touch-icon" href="apple-touch-icon-180x180.png"><link rel="icon" href="assets/favicon.ico"><link rel="icon" href="//cdn.test/favicon.ico"><link rel="icon" href="data:image/png;base64,AA=="></head><body></body></html>"#),
                ("remote.html", br#"<html><head><base href="https://local.invalid/"><link rel="icon" href="/favicon.ico"></head><body></body></html>"#),
                ("configured.html", undeclared),
            ],
            json!({"mode":"website"}),
            json!({"config":{"meta":{"favicon":"/apple-touch-icon.png?brand=1#configured"}}}),
        );
        run.result.as_ref().unwrap();
        let html = read(&run, "docs/index.html");
        assert!(html.contains("href=\"/favicon.ico;sf-icon?x=1&amp;y=2#tab\""));
        assert!(html.contains("href=\"/apple-touch-icon-180x180.png;sf-icon\""));
        assert!(html.contains("href=\"assets/favicon.ico\""));
        assert!(html.contains("href=\"//cdn.test/favicon.ico\""));
        assert!(html.contains("href=\"data:image/png;base64,AA==\""));
        assert!(read(&run, "remote.html").contains("href=\"/favicon.ico\""));
        assert!(read(&run, "configured.html")
            .contains("href=\"/apple-touch-icon.png;sf-icon?brand=1#configured\""));

        // The placeholder is platform metadata: with it off (injection off),
        // a page with no icon of its own gets none.
        let run = run_pipeline(
            &[("index.html", undeclared)],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        let plain = read(&run, "index.html");
        assert_eq!(plain.matches("rel=\"icon\"").count(), 0, "{plain}");
        assert!(!plain.contains("data:image/svg+xml"));

        // No icon anywhere earns exactly one generated placeholder, and
        // re-finalizing that output must not accumulate a second.
        let run = run_pipeline(
            &[("index.html", undeclared)],
            json!({"mode":"website"}),
            json!({"config":{"platform_meta":true}}),
        );
        run.result.as_ref().unwrap();
        let once = read(&run, "index.html");
        assert_eq!(once.matches("rel=\"icon\"").count(), 1);
        assert!(once.contains("href=\"data:image/svg+xml,"));
        let run = run_pipeline(
            &[("index.html", once.as_bytes())],
            json!({"mode":"website"}),
            json!({"config":{"platform_meta":true}}),
        );
        run.result.as_ref().unwrap();
        let twice = read(&run, "index.html");
        assert_eq!(twice.matches("rel=\"icon\"").count(), 1);
        assert_eq!(once, twice);
    }

    #[test]
    fn html_includes_preserve_bytes_variants_and_raw_text() {
        let source = br#"<!doctype html><html><head><link rel='icon' href='/icon.svg'><link href='/style.css' rel='stylesheet'></head><body class = 'kept'>
<!--#include virtual="/parts/header-a.html" -->
<main>Home &amp; only</main><!--#include virtual="/parts/footer.html" -->
<script>const sample = '<!--#include virtual="/missing.html" -->';</script><style>/* <!--#include virtual="/missing.html" --> */</style>
<!--#exec cmd="date" --><!--#ordinary comment -->
<!--#include file="footer.html" --><!--#include virtual="/includes/nav.shtml" -->
<!-- #include virtual="/parts/footer.html" --><!--#INCLUDE virtual="/parts/footer.html" -->
<!--#include virtual='/parts/footer.html' --><!--#include  virtual="/parts/footer.html" -->
<!--#include virtual ="/parts/footer.html" --><!--#include virtual="/fragments/footer.html" -->
</body></html>"#;
        let run = run_pipeline(
            &[
                ("index.html", source),
                ("other.html", br#"<body><!--#include virtual="/parts/header-b.html" --><main>Other</main></body>"#),
                ("parts/header-a.html", br#"<header data-variant='a'><!--#include virtual="/parts/Shared_Heading-1.html" --></header>"#),
                ("parts/header-b.html", b"<header data-variant='b'>Variant B</header>"),
                ("parts/Shared_Heading-1.html", b"<h1>Shared &amp; heading</h1>"),
                ("parts/footer.html", b"<footer>Shared footer</footer>"),
                ("parts/public.html", b"<main>Ordinary public page</main><!--#include file=\"footer.html\" -->"),
                ("style.css", b"body{color:red}"),
                ("app.js", b"const intact = true;"),
            ], json!({"mode":"website"}), json!({"config":{}}),
        );
        let outcome = run.result.as_ref().unwrap();
        let expected = String::from_utf8(source.to_vec())
            .unwrap()
            .replace(
                "<!--#include virtual=\"/parts/header-a.html\" -->",
                "<header data-variant='a'><h1>Shared &amp; heading</h1></header>",
            )
            .replace(
                "<!--#include virtual=\"/parts/footer.html\" -->",
                "<footer>Shared footer</footer>",
            );
        assert_eq!(read(&run, "index.html"), expected);
        assert_eq!(
            read(&run, "other.html"),
            "<body><header data-variant='b'>Variant B</header><main>Other</main></body>"
        );
        assert_eq!(read(&run, "style.css"), "body{color:red}");
        assert_eq!(read(&run, "app.js"), "const intact = true;");
        assert_eq!(
            read(&run, "parts/header-a.html"),
            "<header data-variant='a'><!--#include virtual=\"/parts/Shared_Heading-1.html\" --></header>"
        );
        assert!(outcome.private.contains("parts/header-a.html"));
        assert!(outcome.private.contains("parts/Shared_Heading-1.html"));
        assert!(outcome.private.contains("parts/footer.html"));
        assert!(!outcome.private.contains("parts/public.html"));
        assert_eq!(
            read(&run, "parts/public.html"),
            "<main>Ordinary public page</main><!--#include file=\"footer.html\" -->"
        );
        assert!(!outcome.generated.contains("parts/header-a.html"));
    }

    #[test]
    fn invalid_html_includes_fail_with_the_referring_path() {
        for (source, code) in [
            (
                "<!--#include virtual=\"/parts/nested/a.html\" -->",
                "html_include_invalid",
            ),
            (
                "<!--#include virtual=\"/parts/a.htm\" -->",
                "html_include_invalid",
            ),
            (
                "<!--#include virtual=\"/parts/.html\" -->",
                "html_include_invalid",
            ),
            (
                "<!--#include virtual=\"/parts/a.html\"-->",
                "html_include_invalid",
            ),
            (
                "<!--#include virtual=\"/parts/a.html\" extra=\"x\" -->",
                "html_include_invalid",
            ),
            (
                "<!--#include virtual=\"/parts/a.html\"",
                "html_include_invalid",
            ),
            (
                "<!--#include virtual=\"/parts/missing.html\" -->",
                "html_include_missing",
            ),
            (
                "<!--#include virtual=\"/parts/../a.html\" -->",
                "html_include_invalid",
            ),
            (
                "<!--#include virtual=\"/parts/%2e%2e/a.html\" -->",
                "html_include_invalid",
            ),
            (
                "<!--#include virtual=\"/parts/a.html\" -->",
                "html_include_cycle",
            ),
        ] {
            let run = run_pipeline(
                &[
                    ("index.html", source.as_bytes()),
                    (
                        "parts/a.html",
                        b"<!--#include virtual=\"/parts/a.html\" -->",
                    ),
                ],
                json!({}),
                json!({}),
            );
            match run.result.err().unwrap() {
                FinalizeError::Invalid {
                    code: actual,
                    message,
                    ..
                } => {
                    assert_eq!(actual, code, "{source}: {message}");
                    assert!(message.contains("index.html"), "{message}");
                }
                error => panic!("{source}: {error}"),
            }
        }
    }

    #[test]
    fn private_bound_sources_cannot_be_used_as_public_compile_inputs() {
        for (files, private, expected) in [
            (
                vec![
                    ("index.html", "<!--#include virtual=\"/parts/a.html\" -->"),
                    ("parts/a.html", "secret"),
                ],
                "parts/a.html",
                "html_include_missing",
            ),
            (
                vec![
                    ("index.md", "# Public"),
                    ("_layout.html", "secret {{ content }}"),
                ],
                "_layout.html",
                "layout_private",
            ),
        ] {
            let files: Vec<_> = files
                .iter()
                .map(|(path, bytes)| (*path, bytes.as_bytes()))
                .collect();
            let run = run_pipeline(&files, json!({}), json!({"private_sources":[private]}));
            match run.result.err().unwrap() {
                FinalizeError::Invalid { code, .. } => assert_eq!(code, expected),
                error => panic!("{error}"),
            }
        }
    }

    #[test]
    fn html_include_budgets_charge_reuse_depth_count_and_trailing_bytes() {
        let include = "<!--#include virtual=\"/parts/a.html\" -->";
        let fragment = "x".repeat(PIPELINE_SOURCE_MAX_BYTES / 2);
        // The fragment fits twice; it is the trailing original byte that must
        // reject this page. A warmed source cache must not make it free.
        let source = format!("{include}{include}z");
        let run = run_pipeline(
            &[
                ("index.html", source.as_bytes()),
                ("parts/a.html", fragment.as_bytes()),
            ],
            json!({}),
            json!({}),
        );
        assert!(matches!(
            run.result,
            Err(FinalizeError::Invalid {
                code: "html_include_too_large",
                ..
            })
        ));
        let source = include.repeat(1025);
        let run = run_pipeline(
            &[("index.html", source.as_bytes()), ("parts/a.html", b"")],
            json!({}),
            json!({}),
        );
        assert!(matches!(
            run.result,
            Err(FinalizeError::Invalid {
                code: "html_include_limit",
                ..
            })
        ));

        let mut sources = vec![(
            "index.html".to_string(),
            format!("{include}<!--#include virtual=\"/parts/0.html\" -->"),
        )];
        sources.push(("parts/a.html".into(), "<h1>warmed</h1>".into()));
        for depth in 0..32 {
            let target = if depth == 31 {
                "a".to_string()
            } else {
                (depth + 1).to_string()
            };
            sources.push((
                format!("parts/{depth}.html"),
                format!("<!--#include virtual=\"/parts/{target}.html\" -->"),
            ));
        }
        let files: Vec<_> = sources
            .iter()
            .map(|(path, source)| (path.as_str(), source.as_bytes()))
            .collect();
        let run = run_pipeline(&files, json!({}), json!({}));
        assert!(matches!(
            run.result,
            Err(FinalizeError::Invalid {
                code: "html_include_limit",
                ..
            })
        ));
    }

    #[cfg(unix)]
    #[test]
    fn html_includes_reject_unstaged_files_and_symlink_escape() {
        let temp = tempdir().unwrap();
        let root = temp.path().join("files");
        fs::create_dir_all(root.join("parts")).unwrap();
        fs::write(root.join("parts/unlisted.html"), "not staged").unwrap();
        fs::write(temp.path().join("outside.html"), "outside").unwrap();
        std::os::unix::fs::symlink(
            temp.path().join("outside.html"),
            root.join("parts/link.html"),
        )
        .unwrap();
        std::os::unix::fs::symlink(
            root.join("parts/unlisted.html"),
            root.join("parts/internal.html"),
        )
        .unwrap();
        let mut includes = includes::Includes::new(
            &root,
            [
                "parts/link.html".to_string(),
                "parts/internal.html".to_string(),
            ]
            .into_iter(),
        );
        for (target, code) in [
            ("unlisted", "html_include_missing"),
            ("link", "html_include_escape"),
            ("internal", "html_include_missing"),
        ] {
            let error = includes
                .resolve(
                    "index.html",
                    &format!("<!--#include virtual=\"/parts/{target}.html\" -->"),
                )
                .unwrap_err();
            assert!(matches!(error, FinalizeError::Invalid { code: actual, .. } if actual == code));
        }
    }

    #[test]
    fn fallback_share_image_appears_only_without_a_declared_image() {
        let bare =
            br#"<html><head><meta charset="utf-8"><title>Bare</title></head><body></body></html>"#;
        let run = run_pipeline(
            &[("index.html", bare)],
            json!({"mode":"website"}),
            json!({"config":{"platform_meta":true}}),
        );
        run.result.as_ref().unwrap();
        let once = read(&run, "index.html");
        // Finalization owns the fallback metadata and is idempotent.
        assert!(once.starts_with(concat!(
            "<html><head><!-- spacefast:share-image -->\n",
            "<meta data-spacefast-auto-image=\"og:image\" property=\"og:image\" content=\"https://my.spacefast.com/app-icon-512x512.png\">\n",
            "<meta name=\"twitter:card\" content=\"summary\" data-spacefast-auto-image=\"twitter:card\">\n",
            "<!-- /spacefast:share-image -->\n<meta charset=\"utf-8\">",
        )));
        assert_eq!(once.matches("name=\"twitter:card\"").count(), 1);
        assert_eq!(once.matches("property=\"og:image\"").count(), 1);
        // The fallback is off-site, so it is not a local preview image.
        assert!(run.result.as_ref().unwrap().preview_images.is_empty());
        let run = run_pipeline(
            &[("index.html", once.as_bytes())],
            json!({"mode":"website"}),
            json!({"config":{"platform_meta":true}}),
        );
        assert_eq!(read(&run, "index.html"), once);

        // Any authored preview image stands them down: either vocabulary, a
        // padded property name, or a tag outside the head.
        for authored in [
            &br#"<html><head><title>Mine</title><meta name="twitter:image" content="/mine.png"></head><body></body></html>"#[..],
            br#"<html><head><title>Mine</title><meta property=" og:image" content="/mine.png"></head><body></body></html>"#,
            br#"<html><head><title>Mine</title></head><body><meta property="og:image" content="/mine.png"></body></html>"#,
        ] {
            let run = run_pipeline(
                &[("index.html", authored)],
                json!({"mode":"website"}),
                json!({"config":{"platform_meta":true}}),
            );
            run.result.as_ref().unwrap();
            let html = read(&run, "index.html");
            assert!(!html.contains(&Brand::default().share_image_url), "{html}");
            assert!(html.contains("<meta name=\"twitter:card\" content=\"summary\">"));
        }

        let origin = url::Url::parse("https://live.example.test/").unwrap();
        let screenshot_url =
            url::Url::parse("https://api.example.test/v1/screenshots/page").unwrap();
        let captured = run_pipeline_with_origin(
            &[("index.html", bare), ("docs/a b.html", bare),
                ("docs/a%20b.html", bare),
                ("docs/a#b?.html", bare),
              ("authored.html", br#"<html><head><meta property="og:image" content="https://cdn.example.test/cover.png"></head><body></body></html>"#)],
            json!({"mode":"website"}),
            json!({"config":{"platform_meta":true}}),
            Some(ShareImageSource { origin: &origin, screenshot_url: &screenshot_url }),
        );
        captured.result.as_ref().unwrap();
        let home = read(&captured, "index.html");
        assert!(home.contains("content=\"https://api.example.test/v1/screenshots/page?url=https%3A%2F%2Flive.example.test%2Findex.html\""));
        assert!(home.contains("<meta name=\"twitter:card\" content=\"summary_large_image\" data-spacefast-auto-image=\"twitter:card\">"));
        let nested = read(&captured, "docs/a b.html");
        assert!(nested.contains("content=\"https://api.example.test/v1/screenshots/page?url=https%3A%2F%2Flive.example.test%2Fdocs%2Fa%2520b.html\""));
        let percent = read(&captured, "docs/a%20b.html");
        assert!(percent.contains("content=\"https://api.example.test/v1/screenshots/page?url=https%3A%2F%2Flive.example.test%2Fdocs%2Fa%252520b.html\""));
        let delimiters = read(&captured, "docs/a#b?.html");
        assert!(delimiters.contains("content=\"https://api.example.test/v1/screenshots/page?url=https%3A%2F%2Flive.example.test%2Fdocs%2Fa%2523b%253F.html\""));
        let authored = read(&captured, "authored.html");
        assert!(authored.contains("content=\"https://cdn.example.test/cover.png\""));
        assert_eq!(authored.matches("property=\"og:image\"").count(), 1);

        // Turning platform injection off adds no fallback metadata.
        let run = run_pipeline(
            &[("index.html", bare)],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        assert!(!read(&run, "index.html").contains("property=\"og:image\""));
    }

    #[test]
    fn identical_html_sources_can_materialize_differently_by_path() {
        let source = b"<html><head></head><body>Same</body></html>";
        let run = run_pipeline(
            &[("docs.html", source), ("docs/index.html", source)],
            json!({"mode":"website"}),
            json!({"config":{"platform_meta":true}}),
        );
        run.result.as_ref().unwrap();

        let flat = read(&run, "docs.html");
        let directory_index = read(&run, "docs/index.html");
        assert_ne!(flat, directory_index);
        assert!(flat.contains("href=\"data:image/svg+xml,"));
        assert!(directory_index.contains("href=\"data:image/svg+xml,"));
    }

    #[test]
    fn theme_json_preserves_global_authored_css_without_content_html() {
        let authored = "@font-face{font-family:City;src:url('/assets/city.woff2')} .site-note > a{color:rebeccapurple}";
        let theme = serde_json::to_vec(&json!({"version":3,"styles":{"css":authored}})).unwrap();
        let run = run_pipeline(
            &[("theme.json", &theme)],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        assert!(read(&run, "__spacefast_generated/theme.css").contains(authored));

        for rejected in [
            "@import url('/tracking.css');",
            "body{background:url(javascript:alert(1))}",
            "</style><script>alert(1)</script>",
            "body{color:red}}",
        ] {
            let theme =
                serde_json::to_vec(&json!({"version":3,"styles":{"css":rejected}})).unwrap();
            let run = run_pipeline(
                &[("theme.json", &theme)],
                json!({"mode":"website"}),
                json!({"config":{}}),
            );
            run.result.as_ref().unwrap();
            assert!(!read(&run, "__spacefast_generated/theme.css").contains(rejected));
        }
    }

    #[test]
    fn theme_json_emits_font_faces_with_public_asset_urls() {
        let theme = serde_json::to_vec(&json!({
            "version": 3,
            "settings": {"typography": {"fontFamilies": [{
                "slug": "body", "fontFamily": "City, sans-serif",
                "fontFace": [
                    {"fontFamily":"City","fontWeight":"100 900","fontStyle":"normal","fontDisplay":"swap","src":["file:./assets/city.woff2","/assets/city.woff","https://fonts.example/city.woff2"]},
                    {"fontFamily":"City","fontStyle":"italic","src":"assets/city-italic.woff2"},
                    {"fontFamily":"'City Wide'","fontFeatureSettings":"\"liga\" 1","src":"/assets/city-wide.woff2"},
                    {"fontFamily":"Invalid","src":["javascript:alert(1)"]},
                    {"fontFamily":"Unsafe; } body{color:red","src":["/unsafe.woff2"]},
                    {"fontFamily":"'Unclosed","src":"/invalid.woff2"},
                    {"fontFamily":"Comment /*","src":"/invalid.woff2"},
                    {"fontFamily":"City","fontWeight":"100 /*","src":"/invalid.woff2"},
                    {"fontFamily":"City","fontStyle":"normal\\","src":"/invalid.woff2"}
                ]
            }]}}
        })).unwrap();
        let run = run_pipeline(
            &[("theme.json", &theme)],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        let css = read(&run, "__spacefast_generated/theme.css");
        assert!(css.contains("@font-face{font-family:City;font-style:normal;font-weight:100 900;font-display:swap;src:url('/assets/city.woff2'),url('/assets/city.woff'),url('https://fonts.example/city.woff2')}"));
        assert!(css.contains("@font-face{font-family:City;font-style:italic;font-display:fallback;src:url('/assets/city-italic.woff2')}"));
        assert!(css.contains(
            "font-family:'City Wide';font-display:fallback;font-feature-settings:\"liga\" 1"
        ));
        assert_eq!(css.matches("@font-face").count(), 3);
        assert!(!css.contains("javascript:"));
        assert!(!css.contains("/unsafe.woff2"));
        assert!(!css.contains("/invalid.woff2"));
    }

    #[test]
    fn theme_json_requires_version_three_and_links_only_committed_css() {
        let valid_theme = br##"{"version":3,"settings":{"color":{"palette":[{"slug":"accent","color":"#f00"}]},"typography":{"fontFamilies":[{"slug":"body","fontFamily":"Inter, sans-serif"}]}},"styles":{"typography":{"fontFamily":"var(--wp--preset--font-family--body)"}}}"##;
        let run = run_pipeline(
            &[
                ("page.md", b"---\ntitle: Themed\n---\n\n# Hello"),
                (
                    "_layout.html",
                    b"<html><head></head><body>{{ content }}</body></html>",
                ),
                ("theme.json", valid_theme),
            ],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        let css = read(&run, "__spacefast_generated/theme.css");
        assert!(css.contains("--wp--preset--color--accent: #f00"));
        assert!(css.contains("--wp--preset--font-family--body: Inter, sans-serif"));
        assert!(css.contains("body{font-family:var(--wp--preset--font-family--body)}"));
        let page = read(&run, "page/index.html");
        assert!(page.contains("/__spacefast_generated/theme.css"));

        let run = run_pipeline(
            &[
                (
                    "index.html",
                    b"<html><head></head><body>plain</body></html>",
                ),
                ("theme.json", br#"{"version":2}"#),
            ],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        assert!(has_diagnostic(&run, "theme_json_invalid"));
        assert!(!run
            .files_root
            .join("__spacefast_generated/theme.css")
            .exists());
        assert!(!run.files.contains_key("__spacefast_generated/theme.css"));
        let page = read(&run, "index.html");
        assert!(!page.contains("/__spacefast_generated/theme.css"));
    }

    #[test]
    fn theme_json_compiles_presets_scoped_elements_states_and_common_styles() {
        let theme = br##"{
            "version":3,
            "settings":{
                "color":{
                    "palette":[{"slug":"accent","color":"#c00"}],
                    "gradients":[{"slug":"sunset","gradient":"linear-gradient(#c00,#fc0)"}],
                    "duotone":[{"slug":"ink","colors":["#000","#fff"]}]
                },
                "border":{"radiusSizes":[{"slug":"round","size":"8px"}]},
                "dimensions":{"aspectRatios":[{"slug":"wide","ratio":"16/9"}],"dimensionSizes":[{"slug":"content","size":"42rem"}]},
                "typography":{
                    "fluid":{"minViewportWidth":"20em","maxViewportWidth":"100em","minFontSize":"0.875em"},
                    "fontFamilies":[{"slug":"display","fontFamily":"Georgia, serif"}],
                    "fontSizes":[{"slug":"large","size":"2rem"},{"slug":"fluid","size":"3rem","fluid":{"min":"1.5rem","max":"3rem"}},{"slug":"derived-em","size":"2em"}]
                },
                "spacing":{"spacingSizes":[{"slug":"40","size":"1rem"}]},
                "shadow":{"presets":[{"slug":"raised","shadow":"0 2px 8px #0003"}]},
                "custom":{"lineHeight":{"tight":"1.1"},"hero":{"url":"/media/referenced.jpg","id":99},"referencedColor":"#0a0"}
            },
            "styles":{
                "color":{"background":"var:preset|color|accent"},
                "css":"& .site-note { opacity:.8; }",
                "spacing":{"padding":{"top":"var:preset|spacing|40","bottom":"2rem"}},
                "position":{"type":"sticky","top":"0"},
                "typography":{"fontFamily":"var:preset|font-family|display","fontVariant":"small-caps","fontVariationSettings":"'wght' 700","textShadow":"1px 1px #000"},
                "elements":{
                    "link":{
                        "color":{"text":"var:preset|color|accent"},
                        ":any-link":{"typography":{"fontWeight":"600"}},
                        ":hover":{"typography":{"textDecoration":"none"}},
                        ":focus-visible":{"outline":{"width":"2px","style":"solid"}}
                    },
                    "button":{"border":{"radius":"4px"}},
                    "cite":{"typography":{"fontStyle":"italic"}},
                    "textInput":{"color":{"text":"#123"}},
                    "select":{"border":{"width":"1px"}}
                },
                "blocks":{
                    "core/quote":{
                        "border":{"left":{"color":"var:preset|color|accent","style":"solid","width":"3px"}},
                        "spacing":{"margin":{"top":"1rem"}},
                        "elements":{"link":{":visited":{"color":{"text":"#606"}}}},
                        "variations":{"pull":{"shadow":"var:preset|shadow|raised"}}
                    },
                    "core/button":{"color":{"text":"#fff"},":hover":{"color":{"text":"#eee"}},":focus-visible":{"outline":{"style":"solid","width":"3px"}},"css":"&:focus-visible { outline:2px solid red; }","variations":{"outline":{":active":{"color":{"text":"#111"}}}}},
                    "core/group":{"background":{"backgroundImage":{"url":"/media/hero.jpg","id":42},"backgroundAttachment":"fixed"},"dimensions":{"height":"20rem","width":"100%"},"typography":{"textColumns":"2"}},
                    "core/cover":{"background":{"backgroundImage":{"url":"/media/cover.jpg","id":7},"backgroundSize":"contain"},"dimensions":{"aspectRatio":"16/9"}},
                    "core/image":{"background":{"backgroundImage":{"ref":"settings.custom.hero"}}},
                    "core/media-text":{"background":{"backgroundImage":{"url":"/media/direct.jpg","ref":"settings.custom.hero"}}},
                    "core/gallery":{"background":{"backgroundImage":{"id":9}}},
                    "core/columns":{"color":{"text":{"ref":"settings.custom.referencedColor"}},"spacing":{"blockGap":{"top":"2rem","left":"1rem"}}}
                }
            }
        }"##;
        let run = run_pipeline(
            &[
                ("page.md", b"# Theme corpus"),
                (
                    "_layout.html",
                    b"<html><head></head><body>{{ content }}</body></html>",
                ),
                ("theme.json", theme),
            ],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        let css = read(&run, "__spacefast_generated/theme.css");
        assert!(css.contains("--wp--preset--gradient--sunset: linear-gradient(#c00,#fc0)"));
        assert!(css.contains("--wp--preset--spacing--40: 1rem"));
        assert!(css.contains("--wp--preset--shadow--raised: 0 2px 8px #0003"));
        assert!(css.contains("--wp--preset--border-radius--round: 8px"));
        assert!(css.contains("--wp--preset--aspect-ratio--wide: 16/9"));
        assert!(css.contains("--wp--preset--dimension--content: 42rem"));
        assert!(!css.contains("--wp--preset--duotone"));
        assert!(!css.contains(".has-raised-box-shadow"));
        assert!(!css.contains(".has-wide-aspect-ratio"));
        assert!(css.contains(
            "--wp--preset--font-size--fluid: clamp(1.5rem, 1.5rem + ((1vw - 0.2rem) * 1.875), 3rem)"
        ));
        assert!(css.contains("--wp--preset--font-size--derived-em: clamp(1.25em, 1.25rem + ((1vw - 0.2em) * 0.938), 2em)"));
        assert!(css.contains("--wp--custom--line-height--tight: 1.1"));
        assert!(css.contains(".has-sunset-gradient-background{background:var(--wp--preset--gradient--sunset)!important}"));
        assert!(css.contains(
            ".has-large-font-size{font-size:var(--wp--preset--font-size--large)!important}"
        ));
        assert!(css.contains("body{background-color:var(--wp--preset--color--accent);padding-top:var(--wp--preset--spacing--40);padding-bottom:2rem;font-family:var(--wp--preset--font-family--display)}"));
        assert!(css
            .contains("a:where(:not(.wp-element-button)){color:var(--wp--preset--color--accent)}"));
        assert!(css.contains("a:where(:not(.wp-element-button)):hover{text-decoration:none}"));
        assert!(css.contains("a:where(:not(.wp-element-button)):any-link{font-weight:600}"));
        assert!(css.contains("a:where(:not(.wp-element-button)):focus-visible{outline-style:solid;outline-width:2px}"));
        assert!(css.contains(
            ".has-accent-border-color{border-color:var(--wp--preset--color--accent)!important}"
        ));
        assert!(css.contains(".wp-element-button,.wp-block-button__link{border-radius:4px}"));
        assert!(css.contains("cite{font-style:italic}"));
        assert!(css.contains("textarea,input:where([type=email],[type=number],[type=password],[type=search],[type=text],[type=tel],[type=url]){color:#123}"));
        assert!(css.contains("select{border-width:1px}"));
        assert!(css.contains(".wp-block-quote{border-left-color:var(--wp--preset--color--accent);border-left-style:solid;border-left-width:3px;margin-top:1rem}"));
        assert!(
            css.contains(".wp-block-quote a:where(:not(.wp-element-button)):visited{color:#606}")
        );
        assert!(css.contains(
            ".wp-block-quote.is-style-pull{box-shadow:var(--wp--preset--shadow--raised)}"
        ));
        assert!(css.contains("body .site-note { opacity:.8; }"));
        assert!(css.contains(".wp-block-button .wp-block-button__link{color:#fff}"));
        assert!(css.contains(".wp-block-button .wp-block-button__link:hover{color:#eee}"));
        assert!(css.contains(".wp-block-button .wp-block-button__link:focus-visible{outline-style:solid;outline-width:3px}"));
        assert!(css.contains(
            ".wp-block-button.is-style-outline .wp-block-button__link:active{color:#111}"
        ));
        assert!(css.contains(
            ".wp-block-button .wp-block-button__link:focus-visible { outline:2px solid red; }"
        ));
        assert!(css.contains(".wp-block-group{background-image:url('/media/hero.jpg');background-attachment:fixed;background-size:cover;height:20rem;width:100%;column-count:2}"));
        assert!(css.contains(".wp-block-cover{background-image:url('/media/cover.jpg');background-position:50% 50%;background-size:contain;min-height:unset;aspect-ratio:16/9}"));
        assert!(css.contains(".wp-block-image{background-image:url('/media/referenced.jpg')}"));
        assert!(css.contains(".wp-block-media-text{background-image:url('/media/direct.jpg')}"));
        assert!(css.contains(".wp-block-gallery{background-size:cover}"));
        assert!(css.contains(".wp-block-columns{color:#0a0;column-gap:1rem;row-gap:2rem}"));
        for unsupported in [
            "position:sticky",
            "top:0",
            "font-variant:small-caps",
            "font-variation-settings",
            "text-shadow",
        ] {
            assert!(
                !css.contains(unsupported),
                "unexpected unsupported WP7 style: {unsupported}"
            );
        }
    }

    #[test]
    fn theme_json_fluid_typography_honors_wp7_global_and_local_controls() {
        let globally_fluid = br##"{
            "version":3,
            "settings":{
                "layout":{"wideSize":"80em"},
                "typography":{
                    "fluid":{"minViewportWidth":"0em","minFontSize":"1em"},
                    "fontSizes":[
                        {"slug":"derived","size":"2em"},
                        {"slug":"disabled","size":"2em","fluid":false}
                    ]
                }
            },
            "styles":{"typography":{"fontSize":"2em"}}
        }"##;
        let run = run_pipeline(
            &[
                ("page.md", b"# Fluid"),
                (
                    "_layout.html",
                    b"<html><head></head><body>{{ content }}</body></html>",
                ),
                ("theme.json", globally_fluid),
            ],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        let css = read(&run, "__spacefast_generated/theme.css");
        let derived = "clamp(1.25em, 1.25rem + ((1vw - 0em) * 0.938), 2em)";
        assert!(css.contains(&format!("--wp--preset--font-size--derived: {derived}")));
        assert!(css.contains("--wp--preset--font-size--disabled: 2em"));
        assert!(css.contains(&format!("body{{font-size:{derived}}}")));

        let locally_fluid = br##"{
            "version":3,
            "settings":{"typography":{"fluid":false,"fontSizes":[
                {"slug":"local","size":"2em","fluid":{"min":"1em","max":"2em"}},
                {"slug":"zero-bound","size":"2rem","fluid":{"min":"0rem","max":"2rem"}},
                {"slug":"zero-size","size":"0","fluid":{"min":"0rem","max":"2rem"}},
                {"slug":"static","size":"2em"}
            ]}}
        }"##;
        let run = run_pipeline(
            &[
                ("page.md", b"# Local fluid"),
                (
                    "_layout.html",
                    b"<html><head></head><body>{{ content }}</body></html>",
                ),
                ("theme.json", locally_fluid),
            ],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        let css = read(&run, "__spacefast_generated/theme.css");
        assert!(css.contains(
            "--wp--preset--font-size--local: clamp(1em, 1rem + ((1vw - 0.2em) * 1.25), 2em)"
        ));
        assert!(css.contains(
            "--wp--preset--font-size--zero-bound: clamp(0rem, 0rem + ((1vw - 0.2rem) * 2.5), 2rem)"
        ));
        assert!(css.contains("--wp--preset--font-size--zero-size: 0"));
        assert!(css.contains("--wp--preset--font-size--static: 2em"));
    }

    #[test]
    fn theme_json_applies_wp7_root_background_and_padding_rules() {
        let theme = br##"{
            "version":3,
            "settings":{"useRootPaddingAwareAlignments":true},
            "styles":{
                "background":{"backgroundImage":{"url":"/media/root.jpg","id":12}},
                "spacing":{"padding":"3rem"}
            }
        }"##;
        let run = run_pipeline(
            &[
                ("page.md", b"# Root styles"),
                (
                    "_layout.html",
                    b"<html><head></head><body>{{ content }}</body></html>",
                ),
                ("theme.json", theme),
            ],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        let css = read(&run, "__spacefast_generated/theme.css");
        assert!(
            css.contains("html{min-height:calc(100% - var(--wp-admin--admin-bar--height, 0px))}")
        );
        assert!(css.contains("body{background-image:url('/media/root.jpg')}"));
        assert!(!css.contains("padding:3rem"));
        assert!(!css.contains("background-size:cover"));
    }

    #[test]
    fn pipeline_sources_and_drafts_are_private() {
        let run = run_pipeline(
            &[
                ("page.md", b"# Published"),
                ("draft.md", b"---\ndraft: true\n---\n# Secret draft"),
                ("_partial.md", b"shared prose"),
                (
                    "_layout.html",
                    b"<html><head></head><body>{{ content }}</body></html>",
                ),
                ("theme.json", br#"{"version":3}"#),
                ("download.txt", b"public"),
                // A `_` name is only a partial marker on a file this pipeline
                // actually reads. A plain HTML shell carries no block markup,
                // and an extensionless file is not content at all — neither is
                // the content lane's to hide.
                ("_shell.html", b"<h1>app shell</h1>\n"),
                ("_HEADERS", b"ordinary uppercase file\n"),
            ],
            json!({"mode":"website"}),
            json!({"config":{"listing":true,"viewer":false}}),
        );
        let private = &run.result.as_ref().unwrap().private;
        assert!(has_diagnostic(&run, "page_draft_skipped"));
        for private_path in [
            "page.md",
            "draft.md",
            "_partial.md",
            "_layout.html",
            "theme.json",
        ] {
            assert!(private.contains(private_path), "{private_path} not private");
        }
        for public_path in ["download.txt", "_shell.html", "_HEADERS"] {
            assert!(!private.contains(public_path), "{public_path} is private");
        }
        assert!(run.files.contains_key("page/index.html"));
        assert!(!run.files.contains_key("draft/index.html"));
        // A Space that already used them keeps both, with a warning each.
        let deprecated = diagnostic(&run, "markdown_pages_deprecated");
        assert_eq!(deprecated["path"], "_partial.md");
        assert_eq!(
            deprecated["details"]["count"], 2,
            "rendered pages, not drafts"
        );
        assert_eq!(
            diagnostic(&run, "theme_json_deprecated")["path"],
            "theme.json"
        );
        assert!(!has_diagnostic(&run, "markdown_pages_retired"));
        assert!(!has_diagnostic(&run, "theme_json_retired"));
    }

    #[test]
    fn retired_markdown_serves_as_plain_files_and_keeps_private_sources_private() {
        let docs = b"---\ntitle: Docs\n---\n# Docs\n" as &[u8];
        let oversized = vec![b'm'; PIPELINE_SOURCE_MAX_BYTES + 1];
        let files: Vec<(&str, &[u8])> = vec![
            ("docs.md", docs),
            ("notes/README.markdown", b"# Notes"),
            ("draft.md", b"---\ndraft: yes\n---\n# Secret draft"),
            ("_partial.md", b"shared prose"),
            ("huge.md", &oversized),
            (
                "_layout.html",
                b"<html><head></head><body>{{ content }}</body></html>",
            ),
        ];
        let run = run_pipeline_with(
            &files,
            json!({"mode":"website"}),
            json!({"config":{}}),
            None,
            LegacyContent::default(),
        );
        let private = &run.result.as_ref().unwrap().private;
        for public in ["docs.md", "notes/README.markdown"] {
            assert!(!private.contains(public), "{public} is private");
        }
        assert_eq!(fs::read(run.files_root.join("docs.md")).unwrap(), docs);
        for private_path in ["draft.md", "_partial.md", "huge.md"] {
            assert!(private.contains(private_path), "{private_path} not private");
        }
        assert!(!run.files.keys().any(|path| path.ends_with("/index.html")));
        let retired: Vec<_> = run
            .diagnostics
            .iter()
            .filter(|diagnostic| diagnostic["code"] == "markdown_pages_retired")
            .collect();
        assert_eq!(retired.len(), 1, "one warning for the run");
        assert_eq!(retired[0]["path"], "docs.md");
        assert_eq!(retired[0]["details"], json!({"count":5,"published":2}));
        assert!(!has_diagnostic(&run, "markdown_pages_deprecated"));
        assert!(!has_diagnostic(&run, "page_draft_skipped"));
    }

    #[test]
    fn retired_theme_json_stays_private_and_leaves_the_platform_stylesheet() {
        let platform = ":root{--sf-accent:#123456}";
        let run = run_pipeline_with(
            &[
                (
                    "index.html",
                    b"<html><head></head><body>plain</body></html>",
                ),
                (
                    "theme.json",
                    br##"{"version":3,"styles":{"color":{"text":"#ff0000"}}}"##,
                ),
            ],
            json!({"mode":"website"}),
            json!({"config":{},"theme_css":platform}),
            None,
            LegacyContent::default(),
        );
        let private = &run.result.as_ref().unwrap().private;
        assert!(private.contains("theme.json"));
        assert_eq!(read(&run, THEME_STYLESHEET_PATH), platform);
        assert!(read(&run, "index.html").contains(THEME_STYLESHEET_URL));
        let retired = diagnostic(&run, "theme_json_retired");
        assert_eq!(retired["path"], "theme.json");
        assert!(retired["message"]
            .as_str()
            .unwrap()
            .contains("not compiled into the site stylesheet"));
        assert!(!has_diagnostic(&run, "theme_json_deprecated"));
        // Nothing to say about a feature the version does not use.
        assert!(!has_diagnostic(&run, "markdown_pages_retired"));
    }

    #[test]
    fn index_markdown_renders_to_its_directory_index() {
        let run = run_pipeline(
            &[
                ("index.md", b"Hi!"),
                ("docs/index.markdown", b"# Docs"),
                ("guide/INDEX.md", b"# Guide"),
            ],
            json!({"mode":"website"}),
            json!({"config":{"listing":true,"viewer":false}}),
        );
        run.result.as_ref().unwrap();
        for output in ["index.html", "docs/index.html", "guide/index.html"] {
            assert!(run.files.contains_key(output), "{output} was not generated");
        }
        assert!(
            !run.files
                .keys()
                .any(|path| path.rsplit('/').next() == Some(".html")),
            "an index page was written as a `.html` dotfile"
        );
    }

    #[test]
    fn skipped_markdown_page_does_not_decorate_the_file_it_yielded_to() {
        let run = run_pipeline(
            &[
                (
                    "index.html",
                    b"<html><head></head><body><h1>Authored</h1></body></html>",
                ),
                ("index.md", b"---\ntitle: From Markdown\n---\nHi!"),
                ("docs.md", b"---\ntitle: Docs Flat\n---\nalpha"),
                ("docs/index.md", b"---\ntitle: Docs Nested\n---\nbeta"),
            ],
            json!({"mode":"website"}),
            json!({"config":{"listing":true,"viewer":false}}),
        );
        run.result.as_ref().unwrap();
        assert!(has_diagnostic(&run, "page_output_conflict"));
        let home = read(&run, "index.html");
        assert!(home.contains("<h1>Authored</h1>"));
        assert!(!home.contains("From Markdown"), "{home}");
        let docs = read(&run, "docs/index.html");
        let (rendered, skipped) = if docs.contains("<p>alpha</p>") {
            ("Docs Flat", "Docs Nested")
        } else {
            ("Docs Nested", "Docs Flat")
        };
        assert!(docs.contains(rendered), "{docs}");
        assert!(!docs.contains(skipped), "{docs}");
    }

    #[test]
    fn raw_markdown_is_published_as_its_own_source_and_generates_no_page() {
        let oversized = vec![b'm'; PIPELINE_SOURCE_MAX_BYTES + 1];
        let files: Vec<(&str, &[u8])> = vec![
            ("raw.md", b"---\nraw: true\n---\n# Read me"),
            ("raw-draft.md", b"---\nraw: yes\ndraft: true\n---\n# Notes"),
            ("normal.md", b"# Rendered"),
            // A name-private partial stays private whatever its frontmatter
            // claims: `_` is a structural rule, not a content one.
            ("_partial.md", b"---\nraw: true\n---\nshared"),
            // Nothing readable said `raw`, so nothing opts out of privacy.
            ("huge.md", &oversized),
            (
                "_layout.html",
                b"<html><head></head><body>{{ content }}</body></html>",
            ),
        ];
        let run = run_pipeline(&files, json!({"mode":"website"}), json!({"config":{}}));
        let private = &run.result.as_ref().unwrap().private;

        // The source itself is the published artifact.
        assert!(!private.contains("raw.md"));
        assert!(!run.files.contains_key("raw/index.html"));
        // `draft` suppresses a generated page, and a raw file has none to
        // suppress — it is still published as source.
        assert!(!private.contains("raw-draft.md"));
        assert!(!run.files.contains_key("raw-draft/index.html"));

        for still_private in ["normal.md", "_partial.md", "huge.md"] {
            assert!(
                private.contains(still_private),
                "{still_private} not private"
            );
        }
        assert!(run.files.contains_key("normal/index.html"));
        assert!(!run.files.contains_key("huge/index.html"));
    }

    #[test]
    fn oversized_pipeline_sources_warn_and_are_skipped() {
        let oversized_markdown = vec![b'm'; PIPELINE_SOURCE_MAX_BYTES + 1];
        let oversized_layout = vec![b'l'; PIPELINE_SOURCE_MAX_BYTES + 1];
        let oversized_theme = vec![b't'; PIPELINE_SOURCE_MAX_BYTES + 1];
        let files: Vec<(&str, &[u8])> = vec![
            ("oversized.md", &oversized_markdown),
            ("page.md", b"# Kept page"),
            ("_layout.html", &oversized_layout),
            ("theme.json", &oversized_theme),
        ];
        let run = run_pipeline(&files, json!({"mode":"website"}), json!({"config":{}}));
        run.result.as_ref().unwrap();
        let oversized_paths: BTreeSet<_> = run
            .diagnostics
            .iter()
            .filter(|diagnostic| {
                diagnostic.get("code") == Some(&json!("pipeline_source_too_large"))
            })
            .filter_map(|diagnostic| diagnostic.get("path").and_then(Value::as_str))
            .collect();
        assert_eq!(
            oversized_paths,
            BTreeSet::from(["oversized.md", "_layout.html", "theme.json"])
        );
        assert!(run.files.contains_key("page/index.html"));
        assert!(!run.files.contains_key("oversized/index.html"));
        assert!(!run.files.contains_key("__spacefast_generated/theme.css"));
    }

    #[test]
    fn oversized_html_warns_once_and_says_whether_it_is_still_served() {
        let mut oversized_html = b"<!doctype html><html><body>".to_vec();
        oversized_html.resize(PIPELINE_SOURCE_MAX_BYTES + 1, b'x');
        let files: Vec<(&str, &[u8])> = vec![
            ("index.html", &oversized_html),
            ("_layout.html", &oversized_html),
            ("_big.html", &oversized_html),
            ("_pages/post.html", &oversized_html),
            ("page.md", b"# Kept page"),
        ];
        let run = run_pipeline(&files, json!({"mode":"website"}), json!({"config":{}}));
        let private = &run.result.as_ref().unwrap().private;
        let mut messages = BTreeMap::new();
        for diagnostic in run.diagnostics.iter().filter(|diagnostic| {
            diagnostic.get("code") == Some(&json!("pipeline_source_too_large"))
        }) {
            let path = diagnostic["path"].as_str().unwrap();
            let message = diagnostic["message"].as_str().unwrap();
            assert!(
                messages.insert(path, message).is_none(),
                "{path} reported twice"
            );
        }
        assert!(
            messages["index.html"].contains("still served as uploaded"),
            "{messages:?}"
        );
        assert!(!private.contains("index.html"));
        // The page renders, so the layout was read and reported.
        assert!(run.files.contains_key("page/index.html"));
        for unserved in ["_layout.html", "_big.html", "_pages/post.html"] {
            assert!(
                messages[unserved].contains("not rendered or applied"),
                "{unserved}: {messages:?}"
            );
        }
        assert!(private.contains("_big.html"));
    }

    #[test]
    fn malformed_frontmatter_warns_recovers_scalars_and_renders() {
        let source =
            b"---\ntitle: Recovered title\ndate: 2026-07-13\nbroken: [unterminated\n---\n# Body";
        let run = run_pipeline(
            &[
                ("post.md", source),
                (
                    "_layout.html",
                    b"<html><head><title>{{ page.title }}</title></head><body><time>{{ page.date }}</time>{{ content }}</body></html>",
                ),
            ],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        assert!(run.diagnostics.iter().any(|diagnostic| {
            diagnostic.get("code") == Some(&json!("markdown_frontmatter_invalid"))
                && diagnostic.get("path") == Some(&json!("post.md"))
        }));
        let page = read(&run, "post/index.html");
        assert!(page.contains("<title>Recovered title</title>"));
        assert!(page.contains("<time>2026-07-13</time>"));
        assert!(page.contains("<h1 class=\"wp-block-heading\" id=\"body\">Body</h1>"));
    }

    #[test]
    fn files_mode_gutenberg_is_strict_and_generates_the_document_shell() {
        let source = b"<!-- wp:heading --><h2>Hello</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->";
        let run = run_pipeline(
            &[("page.html", source)],
            json!({"mode":"files","content":{"format":"gutenberg-blocks"}}),
            json!({"config":{"listing":true,"viewer":true}}),
        );
        run.result.as_ref().unwrap();
        let html = read(&run, "page.html");
        assert!(html.contains("stattic-block-document"));
        assert!(html.contains("<title>Hello</title>"));

        let run = run_pipeline(
            &[("page.html", b"<p>raw html</p>")],
            json!({"mode":"files","content":{"format":"gutenberg-blocks"}}),
            json!({"config":{}}),
        );
        assert!(matches!(
            run.result,
            Err(FinalizeError::Invalid {
                code: "gutenberg_blocks_required",
                ..
            })
        ));
    }

    #[test]
    fn shared_gutenberg_walker_renders_self_closing_and_reports_unknown_blocks() {
        // The core/html block is the island mount: this lane is the one that
        // actually serves an island page, because an island page is static and
        // ships an artifact. The walker has to pass its inner markup — the mount
        // div and the boot module tag — through verbatim and say nothing about it.
        let source = b"<!-- wp:group --><div><!-- wp:separator /--><!-- wp:vendor/card --><p>Fallback</p><!-- /wp:vendor/card --></div><!-- /wp:group --><!-- wp:html --><div data-zero-source=\"client/c.tsx\" data-zero-export=\"Counter\"></div><script type=\"module\" src=\"/_spacefast/islands/abc123/boot.js\"></script><!-- /wp:html -->";
        let run = run_pipeline(
            &[("page.html", source)],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        assert!(run.diagnostics.iter().any(|diagnostic| {
            diagnostic.get("code") == Some(&json!("block_unsupported"))
                && diagnostic.pointer("/details/block") == Some(&json!("vendor/card"))
        }));
        assert!(!run.diagnostics.iter().any(|diagnostic| {
            diagnostic.pointer("/details/block") == Some(&json!("core/html"))
        }));
        let html = read(&run, "page.html");
        assert!(html.contains("<hr class=\"wp-block-separator\">"));
        assert!(html.contains("<p>Fallback</p>"));
        assert!(html.contains(
            "<div data-zero-source=\"client/c.tsx\" data-zero-export=\"Counter\"></div>"
        ));
        assert!(html.contains(
            "<script type=\"module\" src=\"/_spacefast/islands/abc123/boot.js\"></script>"
        ));
        assert!(!html.contains("<!-- wp:"));
    }

    #[test]
    fn oversized_files_mode_gutenberg_fails_instead_of_publishing_raw_source() {
        let mut source = b"<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->".to_vec();
        source.resize(PIPELINE_SOURCE_MAX_BYTES + 1, b' ');
        let run = run_pipeline(
            &[("page.html", &source)],
            json!({"mode":"files","content":{"format":"gutenberg-blocks"}}),
            json!({"config":{}}),
        );
        assert!(matches!(
            run.result,
            Err(FinalizeError::Invalid {
                code: "gutenberg_source_too_large",
                ..
            })
        ));
    }

    #[test]
    fn files_mode_gutenberg_rejects_top_level_non_block_comments() {
        let source = b"<!-- arbitrary --><!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->";
        let run = run_pipeline(
            &[("page.html", source)],
            json!({"mode":"files","content":{"format":"gutenberg-blocks"}}),
            json!({"config":{}}),
        );
        assert!(matches!(
            run.result,
            Err(FinalizeError::Invalid {
                code: "gutenberg_freeform_html_unsupported",
                ..
            })
        ));
    }

    #[test]
    fn markdown_preserves_static_gutenberg_block_semantics() {
        let source = b"# Heading 0\n\n**Strong**\n\n| A | B |\n| - | - |\n| 1 | 2 |\n\n> Quote\n\n```txt\ncode\n```\n\n![Alt](/image.png)\n\nBefore ![Inline](/inline.png) after.\n\n<table id=\"raw\"><tr><td>Raw</td></tr></table>";
        let run = run_pipeline(
            &[("page.md", source)],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        let html = read(&run, "page/index.html");
        assert!(html.contains("<h1 class=\"wp-block-heading\" id=\"heading-0\">Heading 0</h1>"));
        assert!(html.contains("<p><b>Strong</b></p>"));
        assert!(html.contains("<figure class=\"wp-block-table\"><table>"));
        assert!(html.contains("<blockquote class=\"wp-block-quote\">"));
        assert!(html.contains("<pre class=\"wp-block-code\"><code"));
        assert!(html.contains("<figure class=\"wp-block-image\"><img"));
        assert_eq!(html.matches("<figure class=\"wp-block-image\">").count(), 1);
        assert!(html.contains("<p>Before <img"));
        assert!(html.contains("after.</p>"));
        assert!(html.contains("<table id=\"raw\"><tr><td>Raw</td></tr></table>"));
        assert!(!html.contains("wp-block-table\"><table id=\"raw\""));
    }

    #[test]
    fn layout_slots_accept_arbitrary_whitespace_and_diagnose_each_unknown_once() {
        let layout = b"<html><head><title>{{\t page.title  }}</title></head><body>{{{\n content \n}}}<p>{{ missing.slot }}</p><i>{{missing.slot}}</i></body></html>";
        let run = run_pipeline(
            &[
                ("page.md", b"---\ntitle: A & B\n---\nBody"),
                ("_layout.html", layout),
            ],
            json!({"mode":"website"}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        let unresolved: Vec<_> = run
            .diagnostics
            .iter()
            .filter(|diagnostic| diagnostic.get("code") == Some(&json!("layout_unresolved_slot")))
            .collect();
        assert_eq!(unresolved.len(), 1);
        assert_eq!(
            unresolved[0].pointer("/details/slot"),
            Some(&json!("missing.slot"))
        );
        let html = read(&run, "page/index.html");
        assert!(html.contains("<title>A &amp; B</title>"));
        assert!(html.contains("<p>Body</p>"));
        assert_eq!(html.matches("{{ missing.slot }}").count(), 1);
        assert_eq!(html.matches("{{missing.slot}}").count(), 1);
    }

    #[test]
    fn generated_files_preserve_the_uploaded_original() {
        let source = b"<!-- wp:heading --><h2>Kept</h2><!-- /wp:heading -->";
        let run = run_pipeline(
            &[("page.html", source)],
            json!({"mode":"files","content":{"format":"gutenberg-blocks"}}),
            json!({"config":{}}),
        );
        run.result.as_ref().unwrap();
        let original = run
            .files_root
            .parent()
            .unwrap()
            .join("files-original/page.html");
        assert_eq!(fs::read(original).unwrap(), source);
    }
    /// Documents the parse count is measured on. Each is finalized alone as
    /// the only HTML file of a website, so every parse counted is its own.
    const PARSE_COUNT_FIXTURES: &[(&str, &str)] = &[
        (
            "plain page",
            "<!doctype html><html><head><title>Plain</title></head><body><p>Hi</p></body></html>",
        ),
        (
            "page with a root icon and a preview image",
            "<html><head><title>Icons</title><link rel=\"icon\" href=\"/favicon.ico\"><meta property=\"og:image\" content=\"cover.png\"></head><body></body></html>",
        ),
        (
            "page decorated by an earlier finalize",
            "<html><head><!-- spacefast:head -->\n<meta name=\"old\">\n<!-- /spacefast:head -->\n<title>Again</title></head><body><p>Hi</p></body></html>",
        ),
        (
            "page with an external base",
            "<html><head><base href=\"https://cdn.example.test/\"><link rel=\"icon\" href=\"/favicon.ico\"></head><body></body></html>",
        ),
        ("fragment", "<main>Hello</main>"),
    ];

    #[test]
    fn each_document_is_parsed_a_counted_number_of_times() {
        let mut counts = Vec::new();
        for (name, html) in PARSE_COUNT_FIXTURES {
            PARSES.with(|parses| parses.set(0));
            let run = run_pipeline(
                &[("index.html", html.as_bytes()), ("favicon.ico", b"icon")],
                json!({"mode":"website"}),
                json!({"config":{"platform_meta":true,"inject":{"head":["<meta name=\"injected\">"],"bodyEnd":["<script>1</script>"]}}}),
            );
            run.result.as_ref().unwrap();
            counts.push((*name, PARSES.with(Cell::get)));
        }
        eprintln!("parses per document: {counts:?}");
        // Version output for a plain document uses four parses. A generated
        // block requires a separate removal pass, and an explicit base adds a
        // scan before rewriting preview URLs. A fragment stops after analysis.
        assert_eq!(
            counts,
            [
                ("plain page", 4),
                ("page with a root icon and a preview image", 4),
                ("page decorated by an earlier finalize", 5),
                ("page with an external base", 5),
                ("fragment", 1),
            ]
        );
    }

    // A page an earlier finalize decorated, which lol_html cannot finish
    // parsing even without that run's blocks (a `<style>` inside a
    // `<select>`), keeps the page as written: decoration is skipped, and the
    // earlier run's generated block is still removed.
    #[test]
    fn an_unparseable_page_loses_an_earlier_finalizes_blocks() {
        let source = "<html><head><!-- spacefast:head -->\n<script>old()</script>\n<!-- /spacefast:head -->\n<title>Again</title></head><body><select><style>x</style></select></body></html>";
        let (legacy_html, _) = decorate_for_test(source, json!({}));
        assert_eq!(legacy_html, source);
        let (html, diagnostics) = decorate_for_test(source, json!({"sdk_loader_runtime": true}));
        assert!(
            diagnostics.iter().any(|d| d["code"] == "html_parse_failed"),
            "{diagnostics:?}"
        );
        assert_eq!(
            html,
            "<html><head><title>Again</title></head><body><select><style>x</style></select></body></html>"
        );
    }

    // Only the spelling a finalize writes (`marked_block`) is a generated
    // block. An author's own comment spelled another way is page content and
    // is kept, whether or not the page also carries a generated block.
    #[test]
    fn only_the_generated_marker_spelling_is_removed() {
        let authored = "<!--spacefast:head--><script>mine()</script><!--/spacefast:head-->";
        for source in [
            format!("<html><head>{authored}<title>Mine</title></head><body><p>Hi</p></body></html>"),
            format!("<html><head><!-- spacefast:head -->\n<script>old()</script>\n<!-- /spacefast:head -->\n{authored}<title>Mine</title></head><body><p>Hi</p></body></html>"),
        ] {
            let (html, _) = decorate_for_test(&source, json!({"sdk_loader_runtime": true}));
            assert!(html.contains(authored), "{html}");
            assert!(!html.contains("old()"), "{html}");
        }
    }
}
