//! A static export knows the text WordPress actually rendered, including imported content.
//! Keep each original face as the fallback, then register a smaller face for the exported text.
use html5gum::{DefaultEmitter, StartTag, Token, Tokenizer};
use oxc_css_parser::{Allocator, Parser, Syntax, ast};
use sha2::{Digest, Sha256};
use skrifa::{
    FontRef, MetadataProvider,
    raw::{TableProvider, collections::IntSet},
};
use std::collections::{BTreeMap, BTreeSet};
use std::ops::Range;
use std::path::{Path, PathBuf};
use url::Url;

use super::{asset_file, write};

type Edit = (usize, usize, String);

struct Link {
    url: Url,
    range: Range<usize>,
}

#[derive(Default)]
struct Document {
    inline: Vec<Range<usize>>,
    sheets: BTreeMap<Url, Vec<Range<usize>>>,
    sheet_preloads: BTreeMap<Url, Vec<Range<usize>>>,
    font_preloads: Vec<Link>,
    integrity: BTreeSet<Url>,
}

fn attr<'a>(tag: &'a StartTag<usize>, name: &[u8]) -> Option<&'a str> {
    std::str::from_utf8(tag.attributes.get(name)?).ok()
}

fn inspect(html: &str, page: &Url, characters: &mut IntSet<u32>) -> Option<Document> {
    let mut doc = Document::default();
    let mut emitter = DefaultEmitter::<usize>::new_with_span();
    emitter.naively_switch_states(true);
    let mut style = None;
    let mut script = false;
    for token in Tokenizer::new_with_emitter(html, emitter).flatten() {
        match token {
            Token::StartTag(tag) => match tag.name.as_slice() {
                b"base" if attr(&tag, b"href").is_some() => return None,
                b"meta"
                    if attr(&tag, b"http-equiv").is_some_and(|v| v.eq_ignore_ascii_case("content-security-policy")) =>
                {
                    return None;
                }
                b"style" => {
                    let css = attr(&tag, b"type").is_none_or(|v| v.is_empty() || v.eq_ignore_ascii_case("text/css"));
                    style = Some((tag.span.end, css));
                }
                b"script" => script = true,
                b"link" => {
                    let Some(href) = tag.attributes.get(b"href".as_slice()) else {
                        continue;
                    };
                    let Some(url) = attr(&tag, b"href").and_then(|s| page.join(s).ok()) else {
                        continue;
                    };
                    if href.is_empty() || url.origin() != page.origin() {
                        continue;
                    }
                    if attr(&tag, b"integrity").is_some() {
                        doc.integrity.insert(url);
                        continue;
                    }
                    let rel = attr(&tag, b"rel").unwrap_or("");
                    let preload = rel.eq_ignore_ascii_case("preload");
                    let kind = attr(&tag, b"as").unwrap_or("");
                    if rel.eq_ignore_ascii_case("stylesheet") || (preload && kind.eq_ignore_ascii_case("style")) {
                        // html5gum includes the byte after an unquoted value in the attribute span.
                        let raw = html.get(href.span.start..href.span.end)?;
                        let end = if raw.ends_with('>') || raw.ends_with(char::is_whitespace) {
                            href.span.end - 1
                        } else {
                            href.span.end
                        };
                        let links = if preload {
                            &mut doc.sheet_preloads
                        } else {
                            &mut doc.sheets
                        };
                        links.entry(url).or_default().push(href.span.start..end);
                    } else if preload && kind.eq_ignore_ascii_case("font") {
                        doc.font_preloads.push(Link {
                            url,
                            range: tag.span.start..tag.span.end,
                        });
                    }
                }
                _ => {
                    for key in [b"alt".as_slice(), b"title", b"placeholder", b"value"] {
                        if let Some(s) = attr(&tag, key) {
                            collect_text(s, characters);
                        }
                    }
                }
            },
            Token::EndTag(tag) if &*tag.name == b"style" => {
                if let Some((start, true)) = style.take() {
                    doc.inline.push(start..tag.span.start);
                }
            }
            Token::EndTag(tag) if &*tag.name == b"script" => script = false,
            Token::String(s) if style.is_none() && !script => collect_text(&String::from_utf8_lossy(&s), characters),
            _ => {}
        }
    }
    Some(doc)
}

fn collect_text(s: &str, characters: &mut IntSet<u32>) {
    for c in s.chars().filter(|c| !c.is_control()) {
        characters.insert(u32::from(c));
    }
}

struct Subset {
    url: String,
    ranges: String,
}

#[derive(Default)]
struct Sheet {
    css: String,
    originals: BTreeSet<String>,
}

struct Export<'a> {
    root: &'a Path,
    base: &'a str,
    assets: &'a BTreeSet<PathBuf>,
    characters: IntSet<u32>,
    fonts: BTreeMap<PathBuf, Option<Subset>>,
    sheets: BTreeMap<Url, (Option<String>, BTreeSet<String>)>,
    emitted: BTreeSet<PathBuf>,
    integrity: BTreeSet<Url>,
}

pub(super) fn optimize(
    root: &Path,
    base: &str,
    assets: &BTreeSet<PathBuf>,
    documents: &[(String, PathBuf)],
) -> Result<usize, String> {
    let mut export = Export {
        root,
        base,
        assets,
        characters: IntSet::empty(),
        fonts: BTreeMap::new(),
        sheets: BTreeMap::new(),
        emitted: BTreeSet::new(),
        integrity: BTreeSet::new(),
    };
    let mut pages = Vec::new();
    for (url, path) in documents {
        let path = root.join(path);
        let html = std::fs::read_to_string(&path).map_err(|e| format!("{}: {e}", path.display()))?;
        let page = Url::parse(&format!("https://export.invalid{base}{url}")).map_err(|e| e.to_string())?;
        let Some(mut doc) = inspect(&html, &page, &mut export.characters) else {
            continue;
        };
        export.integrity.append(&mut doc.integrity);
        if !doc.inline.is_empty() || !doc.sheets.is_empty() {
            pages.push((path, page, doc));
        }
    }
    // Retain only offsets in the first pass so an export never holds a second full copy of the site.
    for (path, page, mut doc) in pages {
        let html = std::fs::read_to_string(&path).map_err(|e| format!("{}: {e}", path.display()))?;
        let mut edits = Vec::new();
        let mut originals = BTreeSet::new();
        for range in doc.inline {
            let sheet = export.optimize_css(&html[range.clone()], &page)?;
            if !sheet.originals.is_empty() {
                originals.extend(sheet.originals);
                edits.push((range.start, range.end, sheet.css));
            }
        }
        for (sheet, mut links) in doc.sheets {
            let (replacement, fonts) = export.linked_sheet(&sheet)?;
            if let Some(url) = replacement {
                // Every other attribute, including media and nonce, stays on the original tag.
                let escaped = url.replace('&', "&amp;").replace('"', "&quot;").replace('<', "&lt;");
                if let Some(preloads) = doc.sheet_preloads.remove(&sheet) {
                    links.extend(preloads);
                }
                for range in links {
                    edits.push((range.start, range.end, format!("href=\"{escaped}\"")));
                }
                originals.extend(fonts);
            }
        }
        for preload in doc.font_preloads {
            if originals.contains(preload.url.path()) {
                edits.push((preload.range.start, preload.range.end, String::new()));
            }
        }
        if !edits.is_empty() {
            edits.sort_by_key(|e| e.0);
            write(&path, crate::css::rewrite_ranges(&html, &edits).as_bytes())?;
        }
    }
    Ok(export.emitted.len())
}

impl Export<'_> {
    // Read only a file the exporter already copied for this site.
    fn source(&self, url: &Url) -> Option<PathBuf> {
        if self.integrity.contains(url) {
            return None;
        }
        let rel = url.path().strip_prefix(self.base)?.strip_prefix('/')?;
        let path = self.root.join(asset_file(rel).ok()?);
        self.assets.contains(&path).then_some(path)
    }

    fn emit(&mut self, path: PathBuf, bytes: &[u8]) -> Result<(), String> {
        if self.emitted.contains(&path) {
            return Ok(());
        }
        if path.exists() {
            if std::fs::read(&path).map_err(|e| e.to_string())? != bytes {
                return Err(format!("generated font asset conflicts with {}", path.display()));
            }
        } else {
            write(&path, bytes)?;
            self.emitted.insert(path);
        }
        Ok(())
    }

    fn linked_sheet(&mut self, url: &Url) -> Result<(Option<String>, BTreeSet<String>), String> {
        if let Some(result) = self.sheets.get(url) {
            return Ok(result.clone());
        }
        let Some(path) = self.source(url) else {
            return Ok(Default::default());
        };
        let Ok(css) = std::fs::read_to_string(&path) else {
            return Ok(Default::default());
        };
        let sheet = self.optimize_css(&css, url)?;
        let href = if sheet.originals.is_empty() {
            None
        } else {
            // Keep the stylesheet in its original directory for relative URLs and imports.
            let filename = name("css", sheet.css.as_bytes());
            self.emit(path.with_file_name(&filename), sheet.css.as_bytes())?;
            Some(url.join(&filename).map_err(|e| e.to_string())?.path().to_owned())
        };
        let result = (href, sheet.originals);
        self.sheets.insert(url.clone(), result.clone());
        Ok(result)
    }

    fn optimize_css(&mut self, css: &str, base: &Url) -> Result<Sheet, String> {
        // The parser drops a leading BOM, so its spans index the text after it.
        let (bom, css) = match css.strip_prefix('\u{feff}') {
            Some(rest) => ("\u{feff}", rest),
            None => ("", css),
        };
        if !css.to_ascii_lowercase().contains("@font-face") {
            return Ok(Sheet::default());
        }
        let arena = Allocator::default();
        let Ok(sheet) = Parser::new(&arena, css, Syntax::Css).parse::<ast::Stylesheet>() else {
            return Ok(Sheet::default());
        };
        let mut edits = Vec::new();
        let mut originals = BTreeSet::new();
        self.visit(&sheet.statements, css, base, &mut edits, &mut originals)?;
        Ok(Sheet {
            css: format!("{bom}{}", crate::css::rewrite_ranges(css, &edits)),
            originals,
        })
    }

    fn visit(
        &mut self,
        rules: &[ast::Statement<'_>],
        css: &str,
        base: &Url,
        edits: &mut Vec<Edit>,
        originals: &mut BTreeSet<String>,
    ) -> Result<(), String> {
        for rule in rules {
            let ast::Statement::AtRule(at) = rule else { continue };
            let Some(block) = &at.block else { continue };
            if !at.name.name.eq_ignore_ascii_case("font-face") {
                self.visit(&block.statements, css, base, edits, originals)?;
                continue;
            }
            let Some((src, raw)) = font_source(block) else { continue };
            let Ok(url) = base.join(raw) else { continue };
            if url.origin() != base.origin() || url.fragment().is_some() {
                continue;
            }
            let Some(path) = self.source(&url) else { continue };
            if !self.fonts.contains_key(&path) {
                if std::fs::metadata(&path)
                    .map_err(|e| format!("{}: {e}", path.display()))?
                    .len()
                    > 16 * 1024 * 1024
                {
                    self.fonts.insert(path, None);
                    continue;
                }
                let bytes = std::fs::read(&path).map_err(|e| format!("{}: {e}", path.display()))?;
                let subset = match subset_font(&bytes, &self.characters) {
                    Some((bytes, ranges)) => {
                        let filename = name("woff2", &bytes);
                        self.emit(self.root.join(&filename), &bytes)?;
                        Some(Subset {
                            url: format!("{}/{filename}", self.base),
                            ranges,
                        })
                    }
                    None => None,
                };
                self.fonts.insert(path.clone(), subset);
            }
            let Some(subset) = &self.fonts[&path] else { continue };
            let start = at.span.start as usize;
            let end = at.span.end as usize;
            let prefix = &css[start..src.span.start as usize];
            let Some(rest) = css[src.span.end as usize..end].strip_suffix('}') else {
                continue;
            };
            let rest = rest.trim_end().trim_end_matches(';');
            let face = format!(
                "{prefix}src:url(\"{}\") format(\"woff2\"){rest};unicode-range:{}}}",
                subset.url, subset.ranges
            );
            edits.push((end, end, face));
            originals.insert(url.path().to_owned());
        }
        Ok(())
    }
}

fn name(ext: &str, bytes: &[u8]) -> String {
    format!("sp-font-{}.{ext}", crate::hex(&Sha256::digest(bytes)[..10]))
}

// The simple single-source form permits adding a composite face without bypassing local(), tech(),
// author-supplied Unicode ranges, or a browser-dependent fallback list.
fn font_source<'a>(block: &'a ast::SimpleBlock<'a>) -> Option<(&'a ast::Declaration<'a>, &'a str)> {
    let mut src = None;
    for rule in &block.statements {
        let ast::Statement::Declaration(decl) = rule else {
            return None;
        };
        let ast::InterpolableIdent::Literal(name) = &decl.name else {
            return None;
        };
        if name.name.eq_ignore_ascii_case("unicode-range") {
            return None;
        }
        if name.name.eq_ignore_ascii_case("src") {
            if src.is_some() || decl.important.is_some() {
                return None;
            }
            let mut values = decl.value.iter();
            let ast::ComponentValue::Url(url) = values.next()? else {
                return None;
            };
            if !url.modifiers.is_empty() {
                return None;
            }
            if let Some(value) = values.next() {
                let ast::ComponentValue::Function(f) = value else {
                    return None;
                };
                let ast::FunctionName::Ident(ast::InterpolableIdent::Literal(id)) = &f.name else {
                    return None;
                };
                if !id.name.eq_ignore_ascii_case("format") || values.next().is_some() {
                    return None;
                }
                let [arg] = f.args.as_slice() else {
                    return None;
                };
                let format = match arg {
                    ast::ComponentValue::InterpolableStr(ast::InterpolableStr::Literal(s)) => s.value,
                    ast::ComponentValue::InterpolableIdent(ast::InterpolableIdent::Literal(id)) => id.name,
                    _ => return None,
                };
                if !["woff2", "woff", "truetype", "opentype"]
                    .iter()
                    .any(|v| format.eq_ignore_ascii_case(v))
                {
                    return None;
                }
            }
            let target = match url.value.as_ref()? {
                ast::UrlValue::Raw(raw) => raw.value,
                ast::UrlValue::Str(ast::InterpolableStr::Literal(s)) => s.value,
                _ => return None,
            };
            src = Some((decl, target));
        }
    }
    src
}

// The WOFF decoder allocates and copies each table according to its directory entry.
// Check both the stored ranges and the padded SFNT output size before decoding.
fn validate_woff1_tables(bytes: &[u8], count: usize, declared_size: usize) -> Option<()> {
    let directory_end = 44 + 20 * count;
    let mut output_size = 12 + 16 * count;
    let mut ranges = Vec::with_capacity(count);
    for entry in bytes.get(44..directory_end)?.as_chunks::<20>().0 {
        let offset = word(&entry[4..8]);
        let stored = word(&entry[8..12]);
        let original = word(&entry[12..16]);
        let end = offset.checked_add(stored)?;
        if stored > original || offset < directory_end || !offset.is_multiple_of(4) || end > bytes.len() {
            return None;
        }
        output_size = output_size.checked_add(original.checked_next_multiple_of(4)?)?;
        if output_size > declared_size {
            return None;
        }
        ranges.push((offset, end));
    }
    ranges.sort_unstable();
    (output_size == declared_size && ranges.windows(2).all(|pair| pair[0].1 <= pair[1].0)).then_some(())
}

fn word(field: &[u8]) -> usize {
    u32::from_be_bytes(field.try_into().expect("four-byte WOFF field")) as usize
}

fn subset_font(bytes: &[u8], characters: &IntSet<u32>) -> Option<(Vec<u8>, String)> {
    let decoded;
    let data = match bytes.get(..4)? {
        magic @ (b"wOF2" | b"wOFF") => {
            // Private or extended metadata can carry license terms outside the OpenType name table.
            let offset = if magic == b"wOF2" { 28 } else { 24 };
            if bytes.get(offset..offset + 20)?.iter().any(|b| *b != 0) {
                return None;
            }
            let count = usize::from(u16::from_be_bytes(bytes.get(12..14)?.try_into().ok()?));
            let declared_size = word(bytes.get(16..20)?);
            if !(1..=4095).contains(&count) || declared_size > 32 * 1024 * 1024 {
                return None;
            }
            if magic == b"wOFF" {
                validate_woff1_tables(bytes, count, declared_size)?;
            }
            decoded = if magic == b"wOF2" {
                wuff::decompress_woff2(bytes).ok()?
            } else {
                wuff::decompress_woff1(bytes).ok()?
            };
            &decoded[..]
        }
        b"OTTO" | b"\0\x01\0\0" => bytes,
        _ => return None,
    };
    let font = FontRef::new(data).ok()?;
    if font.os2().ok()?.fs_type() != 0 {
        return None;
    }
    let cmap = font.charmap();
    // A variation selector chooses a different glyph for the preceding code point. A simple
    // unicode-range cannot express that choice for text added after the export.
    if cmap.has_variant_map() {
        return None;
    }
    let used: IntSet<u32> = characters
        .iter()
        .filter(|&c| cmap.map(c).is_some_and(|g| g.to_u32() != 0))
        .collect();
    if used.is_empty() {
        return None;
    }
    let flags = skera::SubsetFlags::SUBSET_FLAGS_NAME_LEGACY | skera::SubsetFlags::SUBSET_FLAGS_NOTDEF_OUTLINE;
    let plan = skera::Plan::new(
        &IntSet::empty(),
        &used,
        &font,
        flags,
        &IntSet::empty(),
        &IntSet::all(),
        &IntSet::all(),
        &IntSet::all(),
        &IntSet::all(),
    );
    let subset = skera::subset_font(&font, &plan).ok()?;
    let result = FontRef::new(&subset).ok()?;
    // Unsupported layout or color tables (e.g. AAT or SVG glyphs) must keep using the full font.
    for table in font.table_directory().table_records() {
        if result.table_data(table.tag()).is_none() && table.tag() != skrifa::Tag::new(b"FFTM") {
            return None;
        }
    }
    let bytes_out = ttf2woff2::encode(&subset, 5.into()).ok()?;
    let ranges = used
        .iter_ranges()
        .map(|r| {
            if r.start() == r.end() {
                format!("U+{:X}", r.start())
            } else {
                format!("U+{:X}-{:X}", r.start(), r.end())
            }
        })
        .collect::<Vec<_>>()
        .join(",");
    (bytes_out.len() + ranges.len() < bytes.len()).then_some((bytes_out, ranges))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn exported_faces_keep_css_context_and_the_full_font_for_later_text() {
        let out = tempfile::tempdir().unwrap();
        let root = out.path();
        let css = r#"@media screen{@font-face{font-family:Example;src:url(font.ttf) format("truetype");font-weight:400}}.x{background:url(pic.png)}"#;
        let html = r#"<link rel=preload as=style crossorigin href="/docs/assets/styles.css?ver=1"><link rel=stylesheet href="/docs/assets/styles.css?ver=1" media="screen"><link rel="preload" as="font" href="/docs/assets/font.ttf"><style>@font-face{font-family:Inline;src:url('/docs/assets/font.ttf')}</style><p>A&#66;</p><script>let word='水'</script>"#;
        let font = root.join("assets/font.ttf");
        let sheet = root.join("assets/styles.css");
        write(&font, font_test_data::AHEM).unwrap();
        write(&sheet, css.as_bytes()).unwrap();
        write(&root.join("index.html"), html.as_bytes()).unwrap();
        let count = optimize(
            root,
            "/docs",
            &BTreeSet::from([font.clone(), sheet.clone()]),
            &[("/".into(), "index.html".into())],
        )
        .unwrap();
        assert_eq!(count, 2);
        let html = std::fs::read_to_string(root.join("index.html")).unwrap();
        assert!(!html.contains(r#"as="font""#), "{html}");
        assert!(html.contains(r#" media="screen">"#), "{html}");
        let parsed = inspect(
            &html,
            &Url::parse("https://export.invalid/docs/").unwrap(),
            &mut IntSet::empty(),
        )
        .unwrap();
        let stylesheet = parsed.sheets.keys().next().unwrap();
        assert!(parsed.sheet_preloads.contains_key(stylesheet), "{html}");
        let href = stylesheet.path().strip_prefix("/docs/").unwrap();
        let optimized = std::fs::read_to_string(root.join(href)).unwrap();
        assert!(optimized.starts_with(&css[..css.find("}}").unwrap() + 1]));
        assert!(
            optimized.contains("unicode-range:U+41-42}}.x{background:url(pic.png)}"),
            "{optimized}"
        );
        assert!(html.contains("unicode-range:U+41-42}"), "{html}");
        assert_eq!(std::fs::read_to_string(sheet).unwrap(), css);
        assert_eq!(std::fs::read(font).unwrap(), font_test_data::AHEM);
        let file = std::fs::read_dir(root)
            .unwrap()
            .flatten()
            .map(|x| x.path())
            .find(|p| p.extension().is_some_and(|x| x == "woff2"))
            .unwrap();
        let bytes = std::fs::read(file).unwrap();
        assert!(bytes.len() < font_test_data::AHEM.len());
        let decoded = wuff::decompress_woff2(&bytes).unwrap();
        let face = FontRef::new(&decoded).unwrap();
        let cmap = face.charmap();
        assert!(cmap.map('A').is_some() && cmap.map('B').is_some());
        assert!(cmap.map('水').is_none());
        assert!(
            FontRef::new(font_test_data::AHEM)
                .unwrap()
                .charmap()
                .map('水')
                .is_some()
        );
    }

    #[test]
    fn a_stylesheet_with_a_byte_order_mark_is_rewritten_at_the_parsed_offsets() {
        let out = tempfile::tempdir().unwrap();
        let root = out.path();
        let html = r#"<link rel="stylesheet" href="/style.css"><p>A</p>"#;
        let css = "\u{feff}@font-face{font-family:\"é\";src:url(font.ttf)}";
        write(&root.join("font.ttf"), font_test_data::AHEM).unwrap();
        write(&root.join("style.css"), css.as_bytes()).unwrap();
        write(&root.join("index.html"), html.as_bytes()).unwrap();
        let count = optimize(
            root,
            "",
            &BTreeSet::from([root.join("style.css"), root.join("font.ttf")]),
            &[("/".into(), "index.html".into())],
        )
        .unwrap();
        assert_eq!(count, 2);
        let html = std::fs::read_to_string(root.join("index.html")).unwrap();
        let href = html.split("href=\"/").nth(1).unwrap().split('"').next().unwrap();
        let optimized = std::fs::read_to_string(root.join(href)).unwrap();
        assert!(
            optimized.starts_with("\u{feff}@font-face{font-family:\"é\";"),
            "{optimized}"
        );
        assert!(optimized.contains("unicode-range:"), "{optimized}");
    }

    #[test]
    fn shared_stylesheet_with_integrity_keeps_its_original_bytes_and_links() {
        let out = tempfile::tempdir().unwrap();
        let root = out.path();
        let sheet = root.join("style.css");
        let font = root.join("font.ttf");
        let first = r#"<link rel="stylesheet" href="/style.css"><p>A</p>"#;
        let second = r#"<link rel="stylesheet" href="/style.css" integrity="sha384-fixture"><p>B</p>"#;
        write(&font, font_test_data::AHEM).unwrap();
        write(&sheet, b"@font-face{font-family:App;src:url(font.ttf)}").unwrap();
        write(&root.join("index.html"), first.as_bytes()).unwrap();
        write(&root.join("about.html"), second.as_bytes()).unwrap();
        let count = optimize(
            root,
            "",
            &BTreeSet::from([sheet, font]),
            &[
                ("/".into(), "index.html".into()),
                ("/about".into(), "about.html".into()),
            ],
        )
        .unwrap();
        assert_eq!(count, 0);
        assert_eq!(std::fs::read_to_string(root.join("index.html")).unwrap(), first);
        assert_eq!(std::fs::read_to_string(root.join("about.html")).unwrap(), second);
    }

    #[test]
    fn respects_font_permissions_and_author_selected_sources() {
        let mut restricted = font_test_data::AHEM.to_vec();
        let table = FontRef::new(&restricted)
            .unwrap()
            .table_directory()
            .table_records()
            .iter()
            .find(|r| r.tag() == skrifa::Tag::new(b"OS/2"))
            .unwrap()
            .offset() as usize;
        restricted[table + 8..table + 10].copy_from_slice(&0x0100u16.to_be_bytes());
        assert!(subset_font(&restricted, &IntSet::from_iter([65])).is_none());
        for src in [
            "local(App),url(font.ttf)",
            "url(font.ttf) tech(variations)",
            "url(font.ttf);unicode-range:U+20-FF",
        ] {
            let css = format!("@font-face{{font-family:App;src:{src}}}");
            let arena = Allocator::default();
            let sheet = Parser::new(&arena, &css, Syntax::Css)
                .parse::<ast::Stylesheet>()
                .unwrap();
            let ast::Statement::AtRule(at) = &sheet.statements[0] else {
                panic!()
            };
            assert!(font_source(at.block.as_ref().unwrap()).is_none(), "{src}");
        }
    }
}
