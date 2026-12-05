//! `spacepress check`'s type check: tsrs (a Rust port of TypeScript 7) over the project, with no
//! tsconfig.json on disk. The compiler supplies everything a tsconfig would:
//!
//! - the compiler options ([`config`]), parsed from memory as if they were `.sp/tsconfig.json`;
//! - the root files ([`root_files`]): the config, `*.client.ts`, `emails/` and the app directory,
//!   without `_generated/client` (reached through imports) or `dist`;
//! - the public declarations (`types/spacepress`, `packages/client/src`) and the Node declarations
//!   (`types/node`, `types/undici-types`), embedded in the binary and served at
//!   `.sp/types/` and `.sp/node_modules/` by a file system overlay, and the generated declarations
//!   (`<dir>/_generated/`) from the build that just ran, so a stale or missing `_generated/` on disk
//!   does not change the result.
//!
//! A tsconfig.json the author keeps is not read.

use std::collections::{BTreeMap, BTreeSet};
use std::path::Path;
use std::sync::Arc;
use std::time::SystemTime;

use serde_json::json;
use tsrs_compiler::diagnosticwriter::{diagnostic_file, diagnostic_loc, write_flattened_diagnostic_message};
use tsrs_core::P;
use tsrs_core::tspath;
use tsrs_scanner::get_ecma_line_and_utf16_character_of_position;
use tsrs_tsoptions::ParseConfigHost;
use tsrs_vfs::{Entries, FS, FileInfo, FileMode};

use crate::pipeline::Built;

include!(concat!(env!("OUT_DIR"), "/editor_types.rs"));

/// The checker's diagnostics, sorted, and how many are errors.
pub struct Report {
    pub diagnostics: Vec<TypeDiagnostic>,
    pub errors: usize,
}

/// One diagnostic: where (a path relative to the project, one-based line and UTF-16 column), its
/// `TSxxxx` code, `error` or `warning`, and the message with its elaboration lines.
#[derive(serde::Serialize)]
pub struct TypeDiagnostic {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub file: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub line: Option<usize>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub column: Option<usize>,
    pub code: String,
    pub severity: &'static str,
    pub message: String,
}

impl std::fmt::Display for TypeDiagnostic {
    /// `file(line,col): error TSxxxx: message`, as `tsc` prints it.
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        if let (Some(file), Some(line), Some(column)) = (&self.file, self.line, self.column) {
            write!(f, "{file}({line},{column}): ")?;
        }
        write!(f, "{} {}: {}", self.severity, self.code, self.message)
    }
}

/// Type-checks `project` as `built` compiled it.
pub fn check(project: &Path, built: &Built) -> Report {
    let project = normalize_project(project);
    let overlay = Overlay::new(&project, built);
    let roots = root_files(&project, &built.layout, &overlay);
    let config = config(&built.layout, &roots);
    // Type checking recurses deeply (tsrs's own command line runs on a 512 MB stack).
    std::thread::Builder::new()
        .name("typecheck".into())
        .stack_size(512 << 20)
        .spawn(move || run(project, overlay, &config))
        .expect("spawn the type checker")
        .join()
        .expect("the type checker panicked")
}

/// Normalizes `project` for tsrs, stripping the Windows verbatim prefix (`\\?\`) that
/// `std::fs::canonicalize` adds so tsrs does not mistake `\\?\C:\...` for a `//` network path
/// (`TS5116`).
fn normalize_project(project: &Path) -> String {
    let raw = project.to_string_lossy();
    let stripped = if let Some(rest) = raw.strip_prefix(r"\\?\UNC\") {
        std::borrow::Cow::Owned(format!(r"\\{rest}"))
    } else if let Some(rest) = raw.strip_prefix(r"\\?\") {
        std::borrow::Cow::Borrowed(rest)
    } else {
        raw
    };
    normalize_path_no_trailing(&stripped)
}

fn normalize_path_no_trailing(path: &str) -> String {
    let normalized = tspath::normalize_path(path);
    let root_len = tspath::get_root_length(&normalized);
    if normalized.len() > root_len {
        tspath::remove_trailing_directory_separator(&normalized).to_string()
    } else {
        normalized
    }
}

fn overlay_key(path: &str, case_sensitive: bool) -> String {
    let normalized = normalize_path_no_trailing(path);
    tspath::get_canonical_file_name(&normalized, case_sensitive)
}

/// The compiler options, with paths relative to `.sp/`:
/// strict ES2022 modules, bundler resolution, Node's host globals and `node:` modules, SpacePress JSX,
/// the public modules (and `react-email`
/// for `emails/`) mapped to the declarations under `.sp/types/`, local JavaScript modules resolved
/// but not checked, and `./$types` beside each route through `rootDirs`.
fn config(layout: &crate::layout::Layout, files: &[String]) -> serde_json::Value {
    let mut paths = serde_json::Map::new();
    for brand in ["spacepress", "spacefast"] {
        for (subpath, target) in [
            ("", "spacepress/index"),
            ("/*", "spacepress/*"),
            ("/server/wp", "spacepress/server-wp"),
            ("/react", "client/react"),
            ("/client", "client/index"),
        ] {
            paths.insert(format!("{brand}{subpath}"), json!([format!("./types/{target}.d.ts")]));
        }
    }
    paths.insert("react".into(), json!(["./types/spacepress/react-shim.d.ts"]));
    paths.insert("react-email".into(), json!(["./types/spacepress/react-email.d.ts"]));
    let api_types = layout.api_types();
    let client_types = format!("{}/client.d.ts", layout.client());
    for prefix in ["#sp", "#spacefast"] {
        paths.insert(format!("{prefix}/api"), json!([format!("../{api_types}")]));
        paths.insert(format!("{prefix}/client"), json!([format!("../{client_types}")]));
    }
    json!({
        "compilerOptions": {
            "target": "ES2022", "module": "ESNext", "moduleResolution": "bundler",
            "strict": true, "noEmit": true, "allowJs": true, "allowImportingTsExtensions": true, "types": ["node"],
            "jsx": "react-jsx", "jsxImportSource": "spacepress",
            "rootDirs": ["..", format!("../{}", layout.route_types_dir())], "paths": paths
        },
        "files": files.iter().map(|f| format!("../{f}")).collect::<Vec<_>>(),
    })
}

/// The project's TypeScript, relative to the project: `spacepress.config.ts` (or
/// `spacefast.config.ts`), root `*.client.ts`, everything under `emails/` and the app directory
/// except `_generated/client` and `dist`, the generated declarations, and the asset module types.
fn root_files(project: &str, layout: &crate::layout::Layout, overlay: &Overlay) -> Vec<String> {
    let root = Path::new(project);
    let mut files = BTreeSet::new();
    if let Ok(entries) = std::fs::read_dir(root) {
        for entry in entries.filter_map(Result::ok) {
            let name = entry.file_name().to_string_lossy().into_owned();
            if matches!(name.as_str(), "spacepress.config.ts" | "spacefast.config.ts") || name.ends_with(".client.ts") {
                files.insert(name);
            }
        }
    }
    let generated = layout.generated();
    let client = layout.client();
    let mut skip_dirs = vec![client.clone(), layout.dist()];
    let mut skip_files = Vec::new();
    if layout.is_root() {
        for dir in ["public", "target", "browser", "migrations"] {
            skip_dirs.push(dir.to_string());
        }
        skip_files.push(crate::astro_content::CONFIG.to_string());
        let disk = crate::loader::Disk;
        if let Ok(project_root) = crate::project_root::ProjectRoot::new(&disk, root)
            && let Ok(browser) =
                crate::layout::Browser::from_fs(&project_root.scoped(&disk), &root.join(crate::layout::CONFIG))
        {
            skip_files.extend(browser.excluded_root_files());
        }
        walk(
            root,
            Path::new(""),
            &skip_dirs,
            &skip_files,
            &generated,
            true,
            &mut files,
        );
    } else {
        for dir in [layout.root(), "emails"] {
            walk(
                root,
                Path::new(dir),
                &skip_dirs,
                &skip_files,
                &generated,
                false,
                &mut files,
            );
        }
    }
    for rel in &overlay.generated_files {
        if rel.starts_with(&generated) && !rel.starts_with(&client) {
            files.insert(rel.clone());
        }
    }
    files.insert(".sp/types/spacepress/assets.d.ts".into());
    files.into_iter().collect()
}

fn walk(
    root: &Path,
    rel: &Path,
    skip_dirs: &[String],
    skip_files: &[String],
    generated: &str,
    is_root_layout: bool,
    out: &mut BTreeSet<String>,
) {
    let Ok(entries) = std::fs::read_dir(root.join(rel)) else {
        return;
    };
    let at_project_root = is_root_layout && rel.as_os_str().is_empty();
    for entry in entries.filter_map(Result::ok) {
        let name = entry.file_name().to_string_lossy().into_owned();
        let path = rel.join(&name);
        let key = path.to_string_lossy().replace('\\', "/");
        if name.starts_with('.') || name == "node_modules" || skip_dirs.contains(&key) || key == generated {
            continue;
        }
        let Ok(kind) = entry.file_type() else { continue };
        if kind.is_dir() {
            walk(root, &path, skip_dirs, skip_files, generated, is_root_layout, out);
        } else if [".ts", ".tsx", ".mts", ".cts"].iter().any(|ext| name.ends_with(ext)) {
            if skip_files.contains(&key) {
                continue;
            }
            if at_project_root
                && !matches!(name.as_str(), "spacepress.config.ts" | "spacefast.config.ts")
                && [".config.ts", ".config.mts", ".config.cts"]
                    .iter()
                    .any(|suffix| name.ends_with(suffix))
            {
                continue;
            }
            out.insert(key);
        }
    }
}

fn run(project: String, overlay: Overlay, config: &serde_json::Value) -> Report {
    tsrs_compiler::worker_pool();
    let fs: Arc<dyn FS> = Arc::new(tsrs_vfs::bundled::wrap_fs(overlay));
    let host = Host {
        fs: Arc::clone(&fs),
        cwd: project.clone(),
    };
    let config_dir = tspath::combine_paths(&project, &[".sp"]);
    let config_file = tspath::combine_paths(&config_dir, &["tsconfig.json"]);
    let path = tspath::to_path(&config_file, &project, fs.use_case_sensitive_file_names());
    let (json, mut errors) = tsrs_tsoptions::parse_config_file_text_to_json(&config_file, path, &config.to_string());
    let parsed =
        tsrs_tsoptions::parse_json_config_file_content(json, &host, &config_dir, None, &config_file, &[], None);
    let compiler_host = tsrs_compiler::new_cached_fs_compiler_host(
        &project,
        Arc::clone(&fs),
        &tsrs_vfs::bundled::lib_path(),
        None,
        None,
        None,
    );
    let program = tsrs_compiler::new_program(tsrs_compiler::ProgramOptions::new(P::new(parsed), compiler_host));
    let ctx = tsrs_compiler::Context::default();
    errors.extend(tsrs_compiler::get_diagnostics_of_any_program(
        &ctx,
        program,
        None,
        false,
        &mut |ctx, file| program.get_bind_diagnostics(ctx, file),
        &mut |ctx, file| program.get_semantic_diagnostics(ctx, file),
    ));
    let diagnostics = tsrs_compiler::sort_and_deduplicate_diagnostics(&errors);
    let case_sensitive = fs.use_case_sensitive_file_names();
    let mut report = Report {
        diagnostics: Vec::new(),
        errors: 0,
    };
    for d in diagnostics {
        let (mut file, mut line, mut column) = (None, None, None);
        if let Some(source) = diagnostic_file(d) {
            let (l, c) = get_ecma_line_and_utf16_character_of_position(
                &source,
                diagnostic_loc(d)
                    .pos()
                    .expect_source("located diagnostics have source positions"),
            );
            let name = source.file_name();
            file = Some(
                tspath::relative_path_from_path(&project, name, case_sensitive).unwrap_or_else(|| name.to_string()),
            );
            (line, column) = (Some(l + 1), Some(c as usize + 1));
        }
        let mut message = Vec::new();
        write_flattened_diagnostic_message(&mut message, d, "\n");
        let severity = if d.category().name() == "error" {
            "error"
        } else {
            "warning"
        };
        if severity == "error" {
            report.errors += 1;
        }
        report.diagnostics.push(TypeDiagnostic {
            file,
            line,
            column,
            code: format!("{}{}", if d.source().is_empty() { "TS" } else { d.source() }, d.code()),
            severity,
            message: String::from_utf8_lossy(&message).trim_end().to_string(),
        });
    }
    report
}

struct Host {
    fs: Arc<dyn FS>,
    cwd: String,
}

impl ParseConfigHost for Host {
    fn fs(&self) -> &dyn FS {
        &*self.fs
    }

    fn get_current_directory(&self) -> &str {
        &self.cwd
    }
}

/// The OS file system with files laid over it from memory: the embedded declarations under
/// `<project>/.sp/` and the build's generated declarations under `<dir>/_generated/`. An
/// overlaid file wins over one on disk at the same path. Writes are refused: the check emits nothing.
struct Overlay {
    os: &'static dyn FS,
    case_sensitive: bool,
    /// Relative paths of generated files (under `<dir>/_generated/`) to include as root files.
    generated_files: Vec<String>,
    /// Overlaid file contents, keyed by canonical path (`overlay_key`).
    files: BTreeMap<String, String>,
    /// Each directory above an overlaid file: (files, directories) directly in it, keyed by
    /// canonical directory path (`overlay_key`).
    dirs: BTreeMap<String, (BTreeSet<String>, BTreeSet<String>)>,
}

impl Overlay {
    fn new(project: &str, built: &Built) -> Self {
        let os = tsrs_vfs::osvfs::fs();
        let layout = &built.layout;
        let mut generated = vec![
            (layout.db_types(), built.gen_ts.clone()),
            (layout.api_types(), built.api_d_ts.clone()),
        ];
        if let Some(routes) = &built.routes_ts {
            generated.push((layout.routes_types(), routes.clone()));
        }
        for (name, text) in &built.route_type_files {
            generated.push((format!("{}/{name}", layout.route_types_dir()), text.clone()));
        }
        for (name, content) in &built.client_files {
            if name.ends_with(".ts") {
                generated.push((
                    format!("{}/{name}", layout.client()),
                    String::from_utf8_lossy(content).into_owned(),
                ));
            }
        }
        Self::from_parts(os, os.use_case_sensitive_file_names(), project, generated)
    }

    fn from_parts(os: &'static dyn FS, case_sensitive: bool, project: &str, generated: Vec<(String, String)>) -> Self {
        let mut files = BTreeMap::new();
        let mut original_paths = Vec::with_capacity(EDITOR_TYPES.len() + generated.len());
        let mut generated_files = Vec::with_capacity(generated.len());
        for (name, text) in EDITOR_TYPES {
            let full = normalize_path_no_trailing(&tspath::combine_paths(project, &[".sp", name]));
            files.insert(overlay_key(&full, case_sensitive), (*text).to_string());
            original_paths.push(full);
        }
        for (rel, text) in generated {
            let rel_norm = tspath::normalize_slashes(&rel);
            let full = normalize_path_no_trailing(&tspath::combine_paths(project, &[&rel_norm]));
            files.insert(overlay_key(&full, case_sensitive), text);
            original_paths.push(full);
            generated_files.push(rel_norm);
        }
        let project_key = overlay_key(project, case_sensitive);
        let mut dirs: BTreeMap<String, (BTreeSet<String>, BTreeSet<String>)> = BTreeMap::new();
        for path in &original_paths {
            let mut current = path.clone();
            let mut is_file = true;
            loop {
                let parent = tspath::get_directory_path(&current);
                let name = tspath::get_base_file_name(&current);
                if name.is_empty() || parent == current {
                    break;
                }
                let parent_key = overlay_key(&parent, case_sensitive);
                let entry = dirs.entry(parent_key.clone()).or_default();
                if is_file {
                    entry.0.insert(name);
                } else {
                    entry.1.insert(name);
                }
                if parent_key == project_key || parent.len() <= project.len() {
                    break;
                }
                current = parent;
                is_file = false;
            }
        }
        Overlay {
            os,
            case_sensitive,
            generated_files,
            files,
            dirs,
        }
    }

    fn key(&self, path: &str) -> String {
        overlay_key(path, self.case_sensitive)
    }
}

impl FS for Overlay {
    fn use_case_sensitive_file_names(&self) -> bool {
        self.case_sensitive
    }

    fn file_exists(&self, path: &str) -> bool {
        self.files.contains_key(&self.key(path)) || self.os.file_exists(path)
    }

    fn read_file(&self, path: &str) -> Option<String> {
        match self.files.get(&self.key(path)) {
            Some(text) => Some(text.clone()),
            None => self.os.read_file(path),
        }
    }

    fn write_file(&self, path: &str, _: &str) -> Result<(), String> {
        Err(format!("spacepress check writes nothing: {path}"))
    }

    fn append_file(&self, path: &str, _: &str) -> Result<(), String> {
        Err(format!("spacepress check writes nothing: {path}"))
    }

    fn remove(&self, path: &str) -> Result<(), String> {
        Err(format!("spacepress check writes nothing: {path}"))
    }

    fn chtimes(&self, path: &str, _: SystemTime, _: SystemTime) -> Result<(), String> {
        Err(format!("spacepress check writes nothing: {path}"))
    }

    fn directory_exists(&self, path: &str) -> bool {
        self.dirs.contains_key(&self.key(path)) || self.os.directory_exists(path)
    }

    fn get_accessible_entries(&self, path: &str) -> Entries {
        let mut entries = if self.os.directory_exists(path) {
            self.os.get_accessible_entries(path)
        } else {
            Entries::default()
        };
        if let Some((files, dirs)) = self.dirs.get(&self.key(path)) {
            for name in files {
                if !entries.files.contains(name) {
                    entries.files.push(name.clone());
                }
            }
            for name in dirs {
                if !entries.directories.contains(name) {
                    entries.directories.push(name.clone());
                }
            }
        }
        entries
    }

    fn stat(&self, path: &str) -> Option<FileInfo> {
        let key = self.key(path);
        let name = tspath::get_base_file_name(path);
        if let Some(text) = self.files.get(&key) {
            return Some(FileInfo {
                name,
                size: text.len() as i64,
                mode: FileMode::from_bits_retain(0o644),
                mod_time: None,
            });
        }
        if self.dirs.contains_key(&key) && !self.os.directory_exists(path) {
            return Some(FileInfo {
                name,
                size: 0,
                mode: FileMode::Dir | FileMode::from_bits_retain(0o755),
                mod_time: None,
            });
        }
        self.os.stat(path)
    }

    fn realpath(&self, path: &str) -> String {
        let key = self.key(path);
        if self.files.contains_key(&key) || (self.dirs.contains_key(&key) && !self.os.directory_exists(path)) {
            return path.to_string();
        }
        self.os.realpath(path)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn normalize_project_strips_windows_verbatim_prefix() {
        let drive = normalize_project(Path::new(r"\\?\D:\a\spacepress\spacepress\examples\pantry"));
        assert_eq!(drive, "D:/a/spacepress/spacepress/examples/pantry");
        assert!(!tspath::is_network_path(&drive));

        let unc = normalize_project(Path::new(r"\\?\UNC\server\share\app"));
        assert_eq!(unc, "//server/share/app");

        assert_eq!(normalize_project(Path::new("/tmp/my-app/")), "/tmp/my-app");
        assert_eq!(normalize_project(Path::new("/")), "/");
        assert_eq!(normalize_project(Path::new(r"\\?\D:\")), "D:/");
    }

    #[test]
    fn overlay_matches_case_insensitively_when_host_is_case_insensitive() {
        let project = "D:/a/spacepress/examples/pantry";
        let overlay = Overlay::from_parts(
            tsrs_vfs::osvfs::fs(),
            false,
            project,
            vec![("sp/_generated/db.d.ts".into(), "export type DB = {};".into())],
        );
        assert!(overlay.file_exists("d:/a/spacepress/examples/pantry/.sp/types/spacepress/index.d.ts"));
        assert!(overlay.file_exists("D:/A/SPACEPRESS/EXAMPLES/PANTRY/SP/_GENERATED/DB.D.TS"));
        assert_eq!(
            overlay
                .read_file("d:/a/spacepress/examples/pantry/sp/_generated/db.d.ts")
                .as_deref(),
            Some("export type DB = {};")
        );
        assert!(overlay.directory_exists("d:/a/spacepress/examples/pantry/.sp/types"));
        let entries = overlay.get_accessible_entries("d:/a/spacepress/examples/pantry/.sp");
        assert!(entries.directories.contains(&"types".to_string()));
        assert!(entries.directories.contains(&"node_modules".to_string()));
        assert_eq!(overlay.generated_files, vec!["sp/_generated/db.d.ts"]);
    }

    #[test]
    fn root_dir_layout_config_and_root_files_avoid_dot_slash_and_exclude_non_app_dirs() {
        let tmp = tempfile::tempdir().unwrap();
        let project = tmp.path();
        for (rel, body) in [
            (
                "spacepress.config.ts",
                "export default defineConfig({ name: \"t\", dir: \".\", browser: { site: \"src/browser.ts\" } });",
            ),
            ("schema.ts", "export const x = 1;"),
            ("app/page.tsx", "export default function Home() { return null; }"),
            (
                "emails/welcome.tsx",
                "export default function Welcome() { return null; }",
            ),
            (
                "vite.config.ts",
                "import { defineConfig } from 'vite'; export default defineConfig({});",
            ),
            ("vitest.config.mts", "export default {};"),
            (
                "src/content.config.ts",
                "import { defineCollection } from 'astro:content'; export const collections = {};",
            ),
            ("src/browser.ts", "window.alert(1);"),
            ("src/helper.ts", "export const serverHelper = 1;"),
            ("public/ignored.ts", "this is not valid ts ???"),
            ("target/ignored.ts", "this is not valid ts ???"),
            ("browser/index.ts", "window.alert(1);"),
            ("migrations/001.ts", "this is not valid ts ???"),
            ("node_modules/pkg/index.ts", "export const bad = ???;"),
            (".git/hook.ts", "not ts"),
            ("_generated/stale.ts", "not ts"),
            ("dist/out.ts", "not ts"),
        ] {
            let path = project.join(rel);
            std::fs::create_dir_all(path.parent().unwrap()).unwrap();
            std::fs::write(path, body).unwrap();
        }
        let layout = crate::layout::Layout::new(".").unwrap();
        let project_str = normalize_project(project);
        let overlay = Overlay::from_parts(
            tsrs_vfs::osvfs::fs(),
            true,
            &project_str,
            vec![
                ("_generated/db.d.ts".into(), "export type DB = {};".into()),
                ("_generated/api.d.ts".into(), "export const api = {};".into()),
                ("_generated/client/index.ts".into(), "export const c = 1;".into()),
            ],
        );
        let roots = root_files(&project_str, &layout, &overlay);
        assert!(roots.contains(&"spacepress.config.ts".to_string()), "{roots:?}");
        assert!(roots.contains(&"schema.ts".to_string()), "{roots:?}");
        assert!(roots.contains(&"src/helper.ts".to_string()), "{roots:?}");
        assert!(roots.contains(&"app/page.tsx".to_string()), "{roots:?}");
        assert!(roots.contains(&"emails/welcome.tsx".to_string()), "{roots:?}");
        assert!(roots.contains(&"_generated/db.d.ts".to_string()), "{roots:?}");
        assert!(roots.contains(&"_generated/api.d.ts".to_string()), "{roots:?}");
        for forbidden in [
            "vite.config.ts",
            "vitest.config.mts",
            "src/content.config.ts",
            "src/browser.ts",
            "public/ignored.ts",
            "target/ignored.ts",
            "browser/index.ts",
            "migrations/001.ts",
            "node_modules/pkg/index.ts",
            ".git/hook.ts",
            "_generated/stale.ts",
            "_generated/client/index.ts",
            "dist/out.ts",
        ] {
            assert!(
                !roots.contains(&forbidden.to_string()),
                "unexpected {forbidden} in {roots:?}"
            );
        }
        for file in &roots {
            assert!(!file.starts_with("./"), "messy './' prefix in root_files: {file}");
        }
        let cfg = config(&layout, &roots);
        assert_eq!(cfg["compilerOptions"]["paths"]["#sp/api"][0], "../_generated/api.d.ts");
        assert_eq!(
            cfg["compilerOptions"]["paths"]["#sp/client"][0],
            "../_generated/client/client.d.ts"
        );
        assert_eq!(cfg["compilerOptions"]["rootDirs"], json!(["..", "../_generated/types"]));
    }
}
