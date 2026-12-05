//! Shared parsing for synced files in source bundles and the CLI.
use super::front_matter;
use serde_json::{Map, Value};

type Parsed = Result<(Map<String, Value>, Option<String>), (usize, String)>;

pub fn md_record(text: &str) -> Parsed {
    let doc = front_matter::parse_document(text).map_err(|e| (e.line, e.message))?;
    Ok((doc.front, (!doc.body.is_empty()).then_some(doc.body)))
}

pub fn json_record(text: &str, content: bool) -> Parsed {
    let value: Value = serde_json::from_str(text).map_err(|e| (e.line(), e.to_string()))?;
    let Value::Object(mut map) = value else {
        return Err((1, "a sync file holds one JSON object".into()));
    };
    // Without a content column, `body` is an ordinary field and stays among the fields.
    if !content {
        return Ok((map, None));
    }
    let body = match map.shift_remove("body") {
        Some(Value::String(s)) if !s.is_empty() => Some(s),
        None | Some(Value::Null) | Some(Value::String(_)) => None,
        Some(_) => return Err((1, "body must be a string or null".into())),
    };
    Ok((map, body))
}

/// How a kind's files are laid out on disk, from its `sync` description.
#[derive(Clone, Debug, PartialEq)]
pub enum Shape {
    /// `content/posts/*.md`: one file per record, named by slug or uid.
    Flat,
    /// `content/docs/**/*.md`: a folder tree on a hierarchical kind.
    Tree,
    /// `AGENTS.md`: exactly one record, kept in this one file.
    File(String),
    /// `skills/*/SKILL.md`: one folder per record, named by its slug; the entry file holds the
    /// record and every other file in the folder travels in its `files` manifest.
    Bundle(String),
}

pub fn shape(sync: &Value) -> Shape {
    if let Some(file) = sync["file"].as_str() {
        Shape::File(file.to_string())
    } else if let Some(entry) = sync["bundle"].as_str() {
        Shape::Bundle(entry.to_string())
    } else if sync["nested"] == true {
        Shape::Tree
    } else {
        Shape::Flat
    }
}

/// The field a bundle's companion files travel in.
pub const BUNDLE_FILES: &str = "files";
/// One companion file at most, and all of a bundle's companion files together.
pub const BUNDLE_FILE_MAX: usize = 1024 * 1024;
pub const BUNDLE_MAX: usize = 2 * 1024 * 1024;

/// A Markdown file that may have no front matter (`AGENTS.md`, a plain `SKILL.md`): the whole text
/// is then its body.
pub fn md_record_plain(text: &str) -> Parsed {
    if text.replace("\r\n", "\n").starts_with("---\n") {
        return md_record(text);
    }
    Ok((Map::new(), (!text.is_empty()).then(|| text.to_string())))
}

/// The front matter a file-or-bundle record is written with. The uid line is left out when the
/// file's place already gives that uid (`derived`), and a record with nothing in its front matter
/// is its body alone, so `AGENTS.md` stays a plain Markdown file.
#[cfg(any(feature = "cli", test))]
pub fn md_plain(uid: &str, derived: &str, fields: &Map<String, Value>, body: Option<&str>) -> String {
    if uid != derived {
        return crate::sync::yaml_out::markdown(uid, fields, body);
    }
    let body = body.unwrap_or("");
    if fields.is_empty() {
        // A body that starts like front matter would be read back as front matter.
        return if body.replace("\r\n", "\n").starts_with("---\n") {
            format!("---\n---\n{body}")
        } else {
            body.to_string()
        };
    }
    let text = crate::sync::yaml_out::markdown(uid, fields, Some(body));
    // Drop the uid line `markdown` writes first: the folder or file name stands for it.
    text.replacen(&format!("uid: {uid}\n"), "", 1)
}

/// A path a bundle leaves on the machine (`.env`, `.DS_Store`, `.git/`): never read, sent or written.
pub fn hidden(rel: &str) -> bool {
    rel.split('/').any(|part| part.is_empty() || part.starts_with('.'))
}

/// Why a companion path can't travel in a bundle, if it can't: hidden files and folders stay local,
/// key and credential files never leave the machine, and a path PHP would read as a list index
/// (`0`) can't be told from one.
pub fn companion_refused(rel: &str) -> Option<String> {
    let name = rel.rsplit('/').next().unwrap_or(rel);
    if rel.contains(['\\', ':', '\0']) || rel.starts_with('/') || rel.split('/').any(|p| p == "..") {
        return Some(format!("{rel}: a companion path stays inside its folder"));
    }
    if hidden(rel) {
        return Some(format!("{rel}: hidden files stay out of a bundle"));
    }
    let lower = name.to_ascii_lowercase();
    if lower.ends_with(".pem")
        || lower.ends_with(".key")
        || lower.ends_with(".p12")
        || lower.starts_with("id_rsa")
        || lower.starts_with("id_ed25519")
        || lower.starts_with("id_ecdsa")
        || lower.starts_with("id_dsa")
    {
        return Some(format!(
            "{rel}: key files never travel in a bundle; move it out of the folder"
        ));
    }
    if rel.bytes().all(|b| b.is_ascii_digit()) {
        return Some(format!("{rel}: a companion file needs a name that isn't only digits"));
    }
    None
}

/// A bundle's companion files as the record's `files` field: path → `{ sha256, size, text }`, or
/// `base64` instead of `text` for bytes that aren't UTF-8. None when there are none.
pub fn manifest(entries: &[(String, Vec<u8>)]) -> Result<Value, String> {
    use sha2::{Digest, Sha256};
    if entries.is_empty() {
        return Ok(Value::Null);
    }
    collisions(entries.iter().map(|(rel, _)| rel.as_str()))?;
    let mut total = 0usize;
    let mut out = Map::new();
    for (rel, bytes) in entries {
        if let Some(why) = companion_refused(rel) {
            return Err(why);
        }
        within_limits(rel, bytes.len(), &mut total)?;
        let mut entry = Map::new();
        entry.insert("sha256".into(), Value::String(crate::hex(Sha256::digest(bytes))));
        entry.insert("size".into(), Value::from(bytes.len()));
        match std::str::from_utf8(bytes) {
            Ok(text) => entry.insert("text".into(), Value::String(text.into())),
            Err(_) => entry.insert("base64".into(), Value::String(crate::assets::base64_encode(bytes))),
        };
        out.insert(rel.clone(), Value::Object(entry));
    }
    Ok(Value::Object(out))
}

/// A manifest's files as bytes, each checked against its digest and size.
pub fn unpack(manifest: &Value) -> Result<Vec<(String, Vec<u8>)>, String> {
    use sha2::{Digest, Sha256};
    let Some(map) = manifest.as_object() else {
        return if manifest.is_null() {
            Ok(Vec::new())
        } else {
            Err("files must be an object of path → file".into())
        };
    };
    collisions(map.keys().map(String::as_str))?;
    let mut total = 0usize;
    let mut out = Vec::new();
    for (rel, entry) in map {
        if let Some(why) = companion_refused(rel) {
            return Err(why);
        }
        let bytes = match (entry["text"].as_str(), entry["base64"].as_str()) {
            (Some(text), None) => text.as_bytes().to_vec(),
            (None, Some(b64)) => {
                crate::assets::base64_decode(b64).ok_or(format!("{rel}: base64 that doesn't decode"))?
            }
            _ => return Err(format!("{rel}: a companion file has text or base64")),
        };
        if entry["sha256"].as_str() != Some(crate::hex(Sha256::digest(&bytes)).as_str())
            || entry["size"].as_u64() != Some(bytes.len() as u64)
        {
            return Err(format!("{rel}: its bytes don't match its sha256 and size"));
        }
        within_limits(rel, bytes.len(), &mut total)?;
        out.push((rel.clone(), bytes));
    }
    Ok(out)
}

/// One companion file's size against the per-file limit, and the running total against the folder's.
fn within_limits(rel: &str, size: usize, total: &mut usize) -> Result<(), String> {
    if size > BUNDLE_FILE_MAX {
        return Err(format!("{rel}: a companion file is at most 1 MiB"));
    }
    *total += size;
    if *total > BUNDLE_MAX {
        return Err(format!("{rel}: a bundle's companion files are at most 2 MiB together"));
    }
    Ok(())
}

/// Two companion paths that would land on the same file, or a file where another needs a folder
/// (`docs` and `docs/intro.md`). Letter case is ignored: a folder that can't be written on every
/// machine can't travel.
fn collisions<'a>(paths: impl Iterator<Item = &'a str>) -> Result<(), String> {
    let paths: Vec<(String, &str)> = paths.map(|p| (p.to_ascii_lowercase(), p)).collect();
    let mut files = std::collections::HashMap::new();
    for (lower, rel) in &paths {
        if let Some(other) = files.insert(lower.as_str(), *rel) {
            return Err(format!("{rel}: the same file as {other}"));
        }
    }
    for (lower, rel) in &paths {
        let folders = lower.match_indices('/').map(|(at, _)| &lower[..at]);
        if let Some(file) = folders.filter_map(|folder| files.get(folder)).next() {
            return Err(format!("{rel}: {file} is a file, so it can't also be a folder"));
        }
    }
    Ok(())
}

pub fn valid_slug(s: &str) -> bool {
    !s.is_empty()
        && s.len() <= 200
        && !s.starts_with('-')
        && !s.ends_with('-')
        && !s.contains("--")
        && s.bytes()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'-')
}

/// Where a file of a folder-tree sync (`content/docs/**/*.md`) sits in its kind's tree, from its
/// path below the sync directory (`guides/install.md`): its slug, and the file that holds its parent.
///
/// - `install.md` at the top is a top-level item, slug `install`;
/// - `guides/index.md` is the item for the folder: slug `guides`, parent the folder above's index;
/// - `guides/install.md` is a child of `guides/index.md`.
///
/// - `guides/zr_….md`, a file named by its uid, is a draft with no slug yet (slug `""`).
///
/// The top folder has no index file: it is the kind itself, whose landing page is an app page.
pub fn tree_place(rel: &str, format: &str) -> Result<(String, Option<String>), String> {
    let parts: Vec<&str> = rel.split('/').collect();
    let (file, folders) = parts.split_last().expect("a path has a file name");
    let stem = file.strip_suffix(&format!(".{format}")).unwrap_or(file);
    let index = stem == "index";
    if index && folders.is_empty() {
        return Err(format!(
            "index.{format} at the top of the sync folder has no folder to stand for; the landing page of the kind is an app page (sp/app/<path>/page.tsx)"
        ));
    }
    let slug = if index { folders[folders.len() - 1] } else { stem };
    // A draft started on the site has no slug yet, so its file is named by its uid: no slug.
    if !index && crate::sync::uid::valid(stem) {
        let above = (!folders.is_empty()).then(|| format!("{}/index.{format}", folders.join("/")));
        return Ok((String::new(), above));
    }
    for name in folders.iter().chain(std::iter::once(&slug)) {
        if !valid_slug(name) {
            return Err(format!(
                "`{name}` isn't a slug: name files and folders with lowercase letters, digits and single hyphens"
            ));
        }
    }
    let above = if index { &folders[..folders.len() - 1] } else { folders };
    let parent = (!above.is_empty()).then(|| format!("{}/index.{format}", above.join("/")));
    Ok((slug.to_string(), parent))
}

/// The path below the sync directory a record of a folder-tree sync belongs at, from its slug and
/// its ancestors' slugs (nearest last), and whether other records sit below it: an item with
/// children is its folder's index file.
pub fn tree_path(ancestors: &[&str], slug: &str, has_children: bool, format: &str) -> String {
    let mut out: Vec<&str> = ancestors.to_vec();
    if has_children {
        out.push(slug);
        format!("{}/index.{format}", out.join("/"))
    } else {
        out.push(slug);
        let (last, dirs) = out.split_last().expect("one slug at least");
        if dirs.is_empty() {
            format!("{last}.{format}")
        } else {
            format!("{}/{last}.{format}", dirs.join("/"))
        }
    }
}

#[cfg(test)]
mod bundle_tests {
    use super::*;

    #[test]
    fn a_manifest_round_trips_text_and_bytes_and_refuses_secrets() {
        let files = vec![
            ("scripts/run.sh".to_string(), b"echo hi\n".to_vec()),
            ("logo.png".to_string(), vec![0x89, b'P', b'N', b'G', 0xff]),
        ];
        let manifest = manifest(&files).unwrap();
        assert_eq!(manifest["scripts/run.sh"]["text"], "echo hi\n");
        assert!(manifest["logo.png"]["base64"].is_string());
        assert_eq!(unpack(&manifest).unwrap(), files);
        for refused in [".env", "keys/id_rsa", "server.pem", "a/.git/config", "123"] {
            assert!(manifest_err(refused), "{refused} must be refused");
        }
        let mut tampered = manifest.clone();
        tampered["scripts/run.sh"]["text"] = "rm -rf /\n".into();
        assert!(unpack(&tampered).unwrap_err().contains("don't match"));
        for path in [
            "../outside",
            "C:/file.txt",
            "C:file.txt",
            "/file.txt",
            r"\\server\share",
        ] {
            let entry = serde_json::json!({path: manifest["scripts/run.sh"]});
            assert!(unpack(&entry).is_err(), "{path}");
        }
        assert!(super::manifest(&[("big".into(), vec![0; BUNDLE_FILE_MAX + 1])]).is_err());
    }

    #[test]
    fn a_manifest_holds_files_and_folders_up_to_their_limits_exactly() {
        use sha2::{Digest, Sha256};
        let entry = |size: usize| {
            let bytes = vec![b'a'; size];
            serde_json::json!({"sha256": crate::hex(Sha256::digest(&bytes)), "size": size, "text": String::from_utf8(bytes).unwrap()})
        };
        let at_file_limit = serde_json::json!({"a.txt": entry(BUNDLE_FILE_MAX)});
        assert_eq!(unpack(&at_file_limit).unwrap()[0].1.len(), BUNDLE_FILE_MAX);
        let over_file_limit = serde_json::json!({"a.txt": entry(BUNDLE_FILE_MAX + 1)});
        assert!(unpack(&over_file_limit).unwrap_err().contains("at most 1 MiB"));
        let at_folder_limit =
            serde_json::json!({"a.txt": entry(BUNDLE_FILE_MAX), "b.txt": entry(BUNDLE_MAX - BUNDLE_FILE_MAX)});
        assert_eq!(unpack(&at_folder_limit).unwrap().len(), 2);
        let over_folder_limit = serde_json::json!({
            "a.txt": entry(BUNDLE_FILE_MAX), "b.txt": entry(BUNDLE_MAX - BUNDLE_FILE_MAX), "c.txt": entry(1)
        });
        assert!(
            unpack(&over_folder_limit)
                .unwrap_err()
                .contains("at most 2 MiB together")
        );
    }

    #[test]
    fn a_manifest_path_cannot_be_both_a_file_and_a_folder() {
        let file = |rel: &str| (rel.to_string(), b"x".to_vec());
        for paths in [
            ["docs", "docs/intro.md"],
            ["docs/intro.md", "Docs"],
            ["guide/a/b.md", "guide/a"],
            ["README.md", "readme.md"],
        ] {
            let entries = paths.map(file);
            assert!(manifest(&entries).is_err(), "{paths:?}");
            let json = serde_json::json!({paths[0]: manifest(&entries[..1]).unwrap()[paths[0]], paths[1]: manifest(&entries[1..]).unwrap()[paths[1]]});
            assert!(unpack(&json).is_err(), "{paths:?}");
        }
        // Names that only share a prefix are distinct files.
        assert!(manifest(&["docs", "docs-old/a.md", "docsx"].map(file)).is_ok());
    }

    fn manifest_err(path: &str) -> bool {
        manifest(&[(path.to_string(), b"x".to_vec())]).is_err()
    }

    #[test]
    fn a_plain_markdown_file_is_its_body_and_writes_back_unchanged() {
        assert_eq!(
            md_record_plain("# Agents\n").unwrap(),
            (Map::new(), Some("# Agents\n".into()))
        );
        let uid = crate::sync::uid::for_file("agents", "AGENTS.md");
        assert_eq!(md_plain(&uid, &uid, &Map::new(), Some("# Agents\n")), "# Agents\n");
        // A body that looks like front matter keeps an empty one in front of it.
        let tricky = "---\nnot: front matter\n---\n";
        let written = md_plain(&uid, &uid, &Map::new(), Some(tricky));
        assert_eq!(md_record_plain(&written).unwrap().1.as_deref(), Some(tricky));
        // A uid the place doesn't give is kept in the file.
        assert!(
            md_plain("zr_00000000000000000001", &uid, &Map::new(), Some("x")).contains("uid: zr_00000000000000000001")
        );
    }
}

#[cfg(test)]
mod tree_tests {
    use super::*;

    #[test]
    fn a_files_folder_is_its_parent_and_an_index_file_is_its_folder() {
        assert_eq!(tree_place("install.md", "md").unwrap(), ("install".into(), None));
        assert_eq!(tree_place("guides/index.md", "md").unwrap(), ("guides".into(), None));
        assert_eq!(
            tree_place("guides/install.md", "md").unwrap(),
            ("install".into(), Some("guides/index.md".into()))
        );
        assert_eq!(
            tree_place("guides/deploy/index.md", "md").unwrap(),
            ("deploy".into(), Some("guides/index.md".into()))
        );
        assert!(tree_place("index.md", "md").is_err());
        assert!(tree_place("Guides/install.md", "md").unwrap_err().contains("`Guides`"));
        assert!(tree_place("guides/My Page.md", "md").is_err());
        assert_eq!(
            tree_place("guides/zr_0123456789abcdef0123.md", "md").unwrap(),
            (String::new(), Some("guides/index.md".into()))
        );
    }

    #[test]
    fn a_records_path_is_its_ancestors_and_an_index_file_when_it_has_children() {
        assert_eq!(tree_path(&[], "install", false, "md"), "install.md");
        assert_eq!(tree_path(&[], "guides", true, "md"), "guides/index.md");
        assert_eq!(tree_path(&["guides"], "install", false, "md"), "guides/install.md");
        assert_eq!(tree_path(&["guides"], "deploy", true, "md"), "guides/deploy/index.md");
        for rel in [
            "install.md",
            "guides/index.md",
            "guides/install.md",
            "guides/deploy/index.md",
        ] {
            let (slug, parent) = tree_place(rel, "md").unwrap();
            let ancestors: Vec<&str> = parent
                .as_deref()
                .map(|p| p.trim_end_matches("/index.md").split('/').collect())
                .unwrap_or_default();
            assert_eq!(tree_path(&ancestors, &slug, rel.ends_with("index.md"), "md"), rel);
        }
    }
}
