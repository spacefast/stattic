//! Embeds the MIT-licensed documentation `spacepress mcp` searches and reads (`docs_files.rs`:
//! the pages under `www/content/docs/`, so an answer matches the binary that gave it) and the
//! agent skills under `skills/` (`skills_files.rs`), which `spacepress init` writes into a project.
//!
//! GPL-2.0-or-later PHP runtime plugins under `runtime/` are intentionally NOT embedded in the
//! compiled binary. They are packaged as a separate versioned, SHA-256-pinned archive
//! (`spacepress-runtime-v<version>.tar.gz`) and loaded on demand by `src/runtime_assets.rs`.

use std::fmt::Write as _;
use std::path::Path;

fn collect_skills(dir: &Path, root: &Path, out: &mut Vec<String>) {
    let Ok(entries) = std::fs::read_dir(dir) else { return };
    let mut entries: Vec<_> = entries.filter_map(Result::ok).collect();
    entries.sort_by_key(|e| e.file_name());
    for e in entries {
        let path = e.path();
        let name = e.file_name();
        let name = name.to_string_lossy();
        if name.starts_with('.') {
            continue;
        }
        if path.is_dir() {
            collect_skills(&path, root, out);
        } else {
            let rel = path.strip_prefix(root).expect("under skills/");
            out.push(rel.to_string_lossy().replace('\\', "/"));
        }
    }
}

/// The pages under `dir` with one of `extensions`, as paths relative to the repository root.
fn docs(dir: &Path, repo: &Path, recurse: bool, extensions: &[&str], out: &mut Vec<String>) {
    let Ok(entries) = std::fs::read_dir(dir) else { return };
    let mut entries: Vec<_> = entries.filter_map(Result::ok).collect();
    entries.sort_by_key(|e| e.file_name());
    for e in entries {
        let path = e.path();
        if path.is_dir() {
            if recurse {
                docs(&path, repo, recurse, extensions, out);
            }
        } else if path
            .extension()
            .is_some_and(|x| extensions.iter().any(|want| x == *want))
        {
            let rel = path.strip_prefix(repo).expect("under the repository");
            out.push(rel.to_string_lossy().replace('\\', "/"));
        }
    }
}

fn embed_docs(manifest: &Path, out_dir: &Path) {
    println!("cargo:rerun-if-changed=www/content/docs");
    let mut files = Vec::new();
    docs(
        &manifest.join("www/content/docs"),
        manifest,
        true,
        &["md", "mdx"],
        &mut files,
    );
    let mut src =
        String::from("/// (path relative to the repository root, contents)\npub const DOCS: &[(&str, &str)] = &[\n");
    for f in &files {
        let abs = manifest.join(f);
        println!("cargo:rerun-if-changed={}", abs.display());
        let _ = writeln!(src, "    ({f:?}, include_str!({:?})),", abs.display().to_string());
    }
    src.push_str("];\n");
    std::fs::write(out_dir.join("docs_files.rs"), src).expect("write docs_files.rs");

    // `skills/<name>/…`: every file of every skill, as paths relative to `skills/`.
    println!("cargo:rerun-if-changed=skills");
    let root = manifest.join("skills");
    let mut files = Vec::new();
    collect_skills(&root, &root, &mut files);
    let mut src = String::from("/// (path relative to skills/, contents)\npub const SKILLS: &[(&str, &str)] = &[\n");
    for f in &files {
        let abs = root.join(f);
        println!("cargo:rerun-if-changed={}", abs.display());
        let _ = writeln!(src, "    ({f:?}, include_str!({:?})),", abs.display().to_string());
    }
    src.push_str("];\n");
    std::fs::write(out_dir.join("skills_files.rs"), src).expect("write skills_files.rs");
}

/// Public TypeScript declarations for projects that use the native binary without npm: the type
/// checker (`spacepress check`, src/typecheck.rs) serves them from memory.
fn embed_editor_types(manifest: &Path, out_dir: &Path) {
    let mut src = String::from("const EDITOR_TYPES: &[(&str, &str)] = &[\n");
    // The Node declarations type the host globals and `node:` modules handlers use (docs/reference/
    // language-support.md, "Host globals"); `@types/node` reaches `undici-types` as a package.
    for (source, target, recurse) in [
        ("types/spacepress", "types/spacepress", false),
        ("packages/client/src", "types/client", false),
        ("types/node", "node_modules/@types/node", true),
        ("types/undici-types", "node_modules/undici-types", true),
    ] {
        let dir = manifest.join(source);
        println!("cargo:rerun-if-changed={}", dir.display());
        let mut files = Vec::new();
        docs(&dir, &dir, recurse, &["ts", "json"], &mut files);
        for name in files
            .iter()
            .filter(|name| name.ends_with(".d.ts") || (recurse && name.as_str() == "package.json"))
        {
            let path = dir.join(name);
            let _ = writeln!(src, "    ({:?}, include_str!({:?})),", format!("{target}/{name}"), path);
        }
    }
    src.push_str("];\n");
    std::fs::write(out_dir.join("editor_types.rs"), src).expect("write editor_types.rs");
}

fn main() {
    println!("cargo:rerun-if-env-changed=SP_RUNTIME_SHA256");
    if let Ok(sha) = std::env::var("SP_RUNTIME_SHA256") {
        assert!(
            sha.len() == 64 && sha.bytes().all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b)),
            "SP_RUNTIME_SHA256 must be a 64-character lowercase hexadecimal SHA-256 digest, got {sha:?}"
        );
    }
    let manifest = std::env::var("CARGO_MANIFEST_DIR").expect("manifest dir");
    let out_dir = std::env::var("OUT_DIR").expect("out dir");
    let out_dir = Path::new(&out_dir);
    embed_docs(Path::new(&manifest), out_dir);
    embed_editor_types(Path::new(&manifest), out_dir);
}
