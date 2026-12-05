//! The compiler core for a browser: sources in memory, every generated text out, as JSON.
//!
//! The site's config builder calls [`compile`] through the exported C ABI (`sp_alloc`,
//! `sp_compile`, `sp_free`) from a `wasm32-unknown-unknown` build of this library with the
//! `cli` feature off: no file system, no network, no embedded runtime. The envelope is the one
//! `spacepress check --json` prints, so a config that checks here checks on the command line.
//!
//! Request:
//! ```json
//! { "name": "pantry",
//!   "files": { "spacepress.config.ts": "…", "sp/lib/fields.ts": "…", "sp/_generated/abilities.json": "…",
//!              "sp/_generated/plugins.lock.json": "…" },,
//!   "frozen": false }
//! ```
//! Pass committed migration folders under `sp/_generated/migrations/` in `files` so the compiler
//! can fold the same history as `spacepress build`.
//! `files` carries every compiler input, including the committed `sp/_generated/abilities.json` lock that
//! types `abilities.call` from "php/wordpress".
//! `sp/_generated/plugins.lock.json` grants plugin packages, and `frozen` refuses grants beyond it, as
//! `spacepress check --frozen` (or `CI`) does.
//! Directories exist as the parents of files: a project in memory has no empty directory, and git
//! cannot hold one either, so that is the one shape of project the disk can have and this cannot.
//!
//! Response: `{ "check": <spacepress-diagnostics envelope>, "output": null }` on a diagnostic, otherwise
//! `output` carries `schemaPhp`, `functionsPhp`, `migrations` (`[relativePath, text]` pairs), `snapshot`,
//! `client` (`types.ts` and `schema.ts`), `genTs`, `warnings`, `unsupportedPlugins`, `hints`,
//! `appPlugin` (every file of the `spacepress-app-<name>` plugin `spacepress build` writes, by path below the
//! plugins directory: the migration folders under `sp/_generated/migrations/` in `files` and this
//! compile's new ones; its `sp/app/openapi.json` is what `spacepress build` also writes to
//! `sp/_generated/openapi.json`), `spPlugins` (SpacePress's plugins in activation
//! order) and `wordpressPlugins` (`{slug, version}`, dependencies first).

use crate::loader::{self, Fs};
use crate::{diag, pipeline};
use serde::{Deserialize, Serialize};
use std::collections::BTreeMap;
use std::path::{Component, Path, PathBuf};
use std::rc::Rc;

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct Request {
    name: String,
    files: BTreeMap<String, String>,
    /// Optional binary files (e.g. imported PNG/WebP/WOFF2), base64-encoded.
    #[serde(default)]
    binary: BTreeMap<String, String>,
    #[serde(default)]
    frozen: bool,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Output {
    schema_php: String,
    functions_php: String,
    migrations: Vec<(String, String)>,
    snapshot: serde_json::Value,
    client: BTreeMap<String, String>,
    gen_ts: String,
    warnings: Vec<String>,
    lint_warnings: Vec<crate::lint::Warning>,
    unsupported_plugins: Vec<String>,
    hints: Vec<String>,
    /// The app plugin `spacepress build` writes, file by file, by path below the plugins directory.
    app_plugin: BTreeMap<String, String>,
    /// Non-UTF-8 binary files of the app plugin (e.g. PNG/WebP/WOFF2), base64-encoded.
    #[serde(default, skip_serializing_if = "BTreeMap::is_empty")]
    app_plugin_binary: BTreeMap<String, String>,
    /// SpacePress's plugins for this app, in activation order.
    sp_plugins: Vec<String>,
    /// The WordPress.org plugins the app needs, dependencies first.
    wordpress_plugins: Vec<WordPressPlugin>,
}

#[derive(Serialize)]
struct WordPressPlugin {
    slug: String,
    version: String,
}

#[derive(Serialize)]
struct Response<'a> {
    check: diag::Envelope<'a>,
    output: Option<Output>,
}

/// Sources by absolute path under one project directory.
pub struct Memory {
    files: BTreeMap<PathBuf, String>,
    binary: BTreeMap<PathBuf, Vec<u8>>,
}

/// Reads like Linux's ENOENT, so the envelope for a missing file is the command line's.
fn not_found() -> std::io::Error {
    std::io::Error::new(std::io::ErrorKind::NotFound, "No such file or directory (os error 2)")
}

impl Memory {
    pub fn new(files: BTreeMap<PathBuf, String>) -> Self {
        Memory {
            files,
            binary: BTreeMap::new(),
        }
    }

    pub(crate) fn with_binary(files: BTreeMap<PathBuf, String>, binary: BTreeMap<PathBuf, Vec<u8>>) -> Self {
        Memory { files, binary }
    }

    /// Plain keys: absolute, no `.` or `..`, as the request's paths are joined.
    pub(crate) fn key(path: &Path) -> PathBuf {
        let mut out = PathBuf::from("/");
        for part in path.components() {
            match part {
                Component::RootDir | Component::Prefix(_) | Component::CurDir => {}
                Component::ParentDir => {
                    out.pop();
                }
                Component::Normal(name) => out.push(name),
            }
        }
        out
    }

    fn file_at(&self, key: &Path) -> bool {
        self.files.contains_key(key) || self.binary.contains_key(key)
    }

    fn dir_at(&self, key: &Path) -> bool {
        self.files
            .keys()
            .chain(self.binary.keys())
            .any(|file| file.starts_with(key) && file != key)
    }

    /// Walks `path` the way the operating system does: every component but the last must be a
    /// directory that exists, so `./absent/../lib` and `./lib.ts/../lib` are not found even though
    /// they name an existing file once `..` is folded, and a trailing `/` names a directory, so
    /// `data.json/` is nothing. The result may or may not exist.
    fn resolve(&self, path: &Path) -> Option<PathBuf> {
        let text = path.to_str()?;
        let wants_dir = text.ends_with('/') || text.ends_with("/.");
        let mut out = PathBuf::from("/");
        for part in path.components() {
            let step = match part {
                Component::RootDir | Component::Prefix(_) | Component::CurDir => continue,
                Component::ParentDir => None,
                Component::Normal(name) => Some(name),
            };
            if out != Path::new("/") && !self.dir_at(&out) {
                return None;
            }
            match step {
                None => {
                    out.pop();
                }
                Some(name) => out.push(name),
            }
        }
        if wants_dir && !self.dir_at(&out) {
            return None;
        }
        Some(out)
    }
}

impl Fs for Memory {
    fn read_dir(&self, path: &Path) -> std::io::Result<Vec<PathBuf>> {
        let key = self.canonicalize(path)?;
        if !self.is_dir(&key) {
            return Err(std::io::Error::other("not a directory"));
        }
        let mut entries = std::collections::BTreeSet::new();
        for file in self.files.keys().chain(self.binary.keys()) {
            if let Ok(relative) = file.strip_prefix(&key)
                && let Some(component) = relative.components().next()
            {
                entries.insert(key.join(component));
            }
        }
        Ok(entries.into_iter().collect())
    }

    fn read_to_string(&self, path: &Path) -> std::io::Result<String> {
        let key = self.resolve(path).ok_or_else(not_found)?;
        if let Some(source) = self.files.get(&key) {
            return Ok(source.clone());
        }
        if let Some(bytes) = self.binary.get(&key) {
            return String::from_utf8(bytes.clone())
                .map_err(|e| std::io::Error::new(std::io::ErrorKind::InvalidData, e));
        }
        if self.dir_at(&key) {
            return Err(std::io::Error::new(
                std::io::ErrorKind::IsADirectory,
                "Is a directory (os error 21)",
            ));
        }
        Err(not_found())
    }

    fn read(&self, path: &Path) -> std::io::Result<Vec<u8>> {
        let key = self.resolve(path).ok_or_else(not_found)?;
        if let Some(bytes) = self.binary.get(&key) {
            return Ok(bytes.clone());
        }
        if let Some(source) = self.files.get(&key) {
            return Ok(source.as_bytes().to_vec());
        }
        if self.dir_at(&key) {
            return Err(std::io::Error::new(
                std::io::ErrorKind::IsADirectory,
                "Is a directory (os error 21)",
            ));
        }
        Err(not_found())
    }
    fn is_file(&self, path: &Path) -> bool {
        self.resolve(path).is_some_and(|key| self.file_at(&key))
    }
    fn is_dir(&self, path: &Path) -> bool {
        self.resolve(path).is_some_and(|key| self.dir_at(&key))
    }
    fn exists(&self, path: &Path) -> bool {
        self.resolve(path)
            .is_some_and(|key| self.file_at(&key) || self.dir_at(&key))
    }
    fn canonicalize(&self, path: &Path) -> std::io::Result<PathBuf> {
        let key = self.resolve(path).ok_or_else(not_found)?;
        if self.file_at(&key) || self.dir_at(&key) {
            Ok(key)
        } else {
            Err(not_found())
        }
    }
}

/// One compile of a request (see the module documentation); always answers with JSON.
pub fn compile(request: &str) -> String {
    let request: Request = match serde_json::from_str(request) {
        Ok(request) => request,
        Err(e) => return serde_json::json!({ "error": format!("invalid request: {e}") }).to_string(),
    };
    diag::isolated(|| compile_request(request))
}

fn compile_request(request: Request) -> String {
    let project = PathBuf::from("/").join(&request.name);
    // The project's `public/` and the ledger's SQL go into the app plugin, as `spacepress build` copies them.
    let under = |prefix: &str| -> Vec<(String, Vec<u8>)> {
        request
            .files
            .iter()
            .filter_map(|(rel, text)| Some((rel.strip_prefix(prefix)?.to_string(), text.clone().into_bytes())))
            .collect()
    };
    let layout = request
        .files
        .get(crate::layout::CONFIG)
        .and_then(|src| crate::layout::Layout::from_config_source(&project.join(crate::layout::CONFIG), src).ok())
        .unwrap_or_default();
    let ledger_rel = layout.migrations();
    let mut public = under("public/");
    let ledger = under(&format!("{ledger_rel}/"));
    let mut prev_entries = Vec::new();
    for (rel, bytes) in &ledger {
        if let Some((id, file)) = rel.split_once('/')
            && file == "ops.json"
            && !id.is_empty()
            && !file.contains('/')
        {
            prev_entries.push((id.to_string(), bytes.clone()));
        }
    }
    let mut binary: BTreeMap<PathBuf, Vec<u8>> = BTreeMap::new();
    for (rel, b64) in request.binary {
        let Some(bytes) = crate::assets::base64_decode(&b64) else {
            return serde_json::json!({ "error": format!("invalid base64 for {rel}") }).to_string();
        };
        if let Some(pub_rel) = rel.strip_prefix("public/") {
            public.push((pub_rel.to_string(), bytes.clone()));
        }
        binary.insert(Memory::key(&project.join(rel)), bytes);
    }
    let files = request
        .files
        .into_iter()
        .map(|(rel, source)| (Memory::key(&project.join(rel)), source))
        .collect();
    let frozen = request.frozen;
    let previous = || {
        let mut parsed = Vec::with_capacity(prev_entries.len());
        for (id, bytes) in prev_entries {
            let ops: serde_json::Value = serde_json::from_slice(&bytes).map_err(|e| {
                diag::Diag::new(
                    diag::Span::NONE,
                    format!("{ledger_rel}/{id}/ops.json is not valid JSON: {e}"),
                )
            })?;
            parsed.push((id, ops));
        }
        let mut previous = pipeline::Previous::from_entries(parsed)?;
        previous.frozen = frozen;
        Ok(previous)
    };
    let entry = project.join("spacepress.config.ts");
    let built = match loader::load_from(Rc::new(Memory::with_binary(files, binary)), &entry) {
        Err(diagnostics) => Err(diagnostics),
        // This writes the app plugin: a stylesheet the frontend build has not built yet is refused.
        Ok(program) => crate::assets::require_frontend_styles(&program, |_| true)
            .map_err(|d| vec![d])
            .and_then(|()| pipeline::build(&project, &program, previous, |_| None)),
    };
    let mut snapshot = None;
    let (diagnostics, output) = match built {
        Err(diagnostics) => (diagnostics, None),
        Ok(built) => {
            snapshot = Some(built.snapshot.clone());
            // The ledger's migration folders from the request, then this compile's new folders,
            // as `spacepress build` writes the new ones into the ledger and packs all of it.
            let mut new_migration_files: Vec<(String, String)> = Vec::new();
            for entry in &built.migrations {
                new_migration_files.push((
                    format!("{}/ops.json", entry.id),
                    serde_json::to_string_pretty(&entry.ops).expect("ops serialize") + "\n",
                ));
                new_migration_files.push((format!("{}/migration.sql", entry.id), entry.sql.clone()));
            }
            let migrations = ledger.into_iter().chain(
                new_migration_files
                    .iter()
                    .map(|(rel, text)| (rel.clone(), text.clone().into_bytes())),
            );
            // Browser builds return `app_plugin::package` directly: unlike CLI `emit::app_files`,
            // they do not attach the external GPL-2.0 `LICENSE` text from runtime assets because
            // the MIT WASM binary neither reads runtime archives nor embeds GPL text.
            let (schema_php, packaged) = crate::app_plugin::package(&built, migrations, public);
            let mut app_plugin = BTreeMap::new();
            let mut app_plugin_binary = BTreeMap::new();
            for (path, bytes) in packaged {
                match String::from_utf8(bytes) {
                    Ok(text) => {
                        app_plugin.insert(path, text);
                    }
                    Err(err) => {
                        app_plugin_binary.insert(path, crate::assets::base64_encode(err.as_bytes()));
                    }
                }
            }
            let empty = crate::wp_plugins::Config { plugins: Vec::new() };
            // The config's plugins resolved when it was extracted; this repeats that plan for its order.
            let wordpress_plugins = crate::wp_plugins::resolve(
                built.plugins.as_ref().unwrap_or(&empty),
                &crate::platform::plugins(built.schema.locales.is_some()),
            )
            .map(|plan| plan.plugins)
            .unwrap_or_default()
            .into_iter()
            .map(|p| WordPressPlugin {
                slug: p.slug,
                version: p.version,
            })
            .collect();
            let client = built
                .client_files
                .into_iter()
                .map(|(name, bytes)| (name, String::from_utf8_lossy(&bytes).into_owned()))
                .collect();
            let output = Output {
                sp_plugins: crate::app_plugin::sp_plugins(&built.schema),
                app_plugin,
                app_plugin_binary,
                wordpress_plugins,
                schema_php,
                functions_php: built.functions_php,
                migrations: new_migration_files,
                snapshot: built.snapshot,
                client,
                gen_ts: built.gen_ts,
                warnings: built.warnings,
                lint_warnings: built.lint_warnings,
                unsupported_plugins: built.unsupported_plugins,
                hints: built.hints,
            };
            (Vec::new(), Some(output))
        }
    };
    let mut check = diag::envelope(&diagnostics, &project);
    if let Some(snapshot) = &snapshot {
        check = check.with_indexes(snapshot);
    }
    let response = Response { check, output };
    serde_json::to_string(&response).expect("response serializes")
}

/// Filesystem operations accept either an absolute `project` on the host or a `files`
/// map relative to it. A host project may supply its generated config as `configSource`.
pub fn operation(operation: &str, request: &str) -> String {
    diag::isolated(|| {
        let result = (|| -> Result<serde_json::Value, String> {
            let request: serde_json::Value = serde_json::from_str(request).map_err(|e| e.to_string())?;
            let project = PathBuf::from(request["project"].as_str().unwrap_or("/project"));
            if !project.has_root() {
                return Err("project must be absolute".into());
            }
            let config_source = request
                .get("configSource")
                .map(|value| value.as_str().ok_or("configSource must be a string"))
                .transpose()?;
            let fs: Rc<dyn Fs> = if let Some(files) = request.get("files") {
                if config_source.is_some() {
                    return Err("configSource requires a host project".into());
                }
                let files: BTreeMap<String, String> =
                    serde_json::from_value(files.clone()).map_err(|e| e.to_string())?;
                let mut absolute = BTreeMap::new();
                for (path, text) in files {
                    if Path::new(&path).has_root()
                        || path.split('/').any(|p| p == ".." || p.is_empty())
                        || path.contains('\\')
                    {
                        return Err("invalid relative source path".into());
                    }
                    absolute.insert(project.join(path), text);
                }
                Rc::new(Memory::new(absolute))
            } else {
                #[cfg(target_arch = "wasm32")]
                {
                    Rc::new(crate::wasm_host_fs::Host)
                }
                #[cfg(not(target_arch = "wasm32"))]
                {
                    Rc::new(loader::Disk)
                }
            };
            let fs: Rc<dyn Fs> = if let Some(source) = config_source {
                let root = fs.canonicalize(&project).map_err(|e| e.to_string())?;
                Rc::new(loader::Generated {
                    inner: fs,
                    path: root.join(crate::layout::CONFIG),
                    source: source.to_owned(),
                })
            } else {
                fs
            };
            match operation {
                "sources" => {
                    match crate::bundle::capture(fs, &project, request["packages"].as_bool().unwrap_or(true)) {
                        Ok(output) => Ok(serde_json::to_value(output).unwrap()),
                        Err(diagnostics) => {
                            Ok(serde_json::json!({"check":diag::envelope(&diagnostics, &project), "output":null}))
                        }
                    }
                }
                "check" => {
                    let root = fs.canonicalize(&project).map_err(|e| e.to_string())?;
                    let built = loader::load_from(fs.clone(), &root.join("spacepress.config.ts")).and_then(|program| {
                        let scoped = program.project.scoped(&*fs);
                        pipeline::build(
                            &root,
                            &program,
                            || {
                                if !program.layout.is_root() && fs.exists(&root.join(program.layout.old_ledger())) {
                                    return Err(pipeline::moved_ledger_for(&program.layout));
                                }
                                let dir = root.join(program.layout.migrations());
                                let mut entries = Vec::new();
                                if fs.is_dir(&dir) {
                                    for path in scoped
                                        .read_dir(&dir)
                                        .map_err(|e| diag::Diag::new(diag::Span::NONE, e.to_string()))?
                                    {
                                        if fs.is_dir(&path) {
                                            let id =
                                                path.file_name().unwrap_or_default().to_string_lossy().into_owned();
                                            let text = scoped
                                                .read_to_string(&path.join("ops.json"))
                                                .map_err(|e| diag::Diag::new(diag::Span::NONE, e.to_string()))?;
                                            let ops: serde_json::Value = serde_json::from_str(&text)
                                                .map_err(|e| diag::Diag::new(diag::Span::NONE, e.to_string()))?;
                                            entries.push((id, ops));
                                        }
                                    }
                                }
                                let mut previous = pipeline::Previous::from_entries(entries)?;
                                previous.frozen = request["frozen"].as_bool().unwrap_or(false);
                                Ok(previous)
                            },
                            |_| None,
                        )
                    });
                    let check = match built {
                        Ok(built) => diag::envelope(&[], &root).with_indexes(&built.snapshot),
                        Err(diagnostics) => {
                            return Ok(serde_json::json!({"check":diag::envelope(&diagnostics, &root)}));
                        }
                    };
                    Ok(serde_json::json!({ "check": check }))
                }
                _ => Err("unknown operation".into()),
            }
        })();
        match result {
            Ok(value) => value.to_string(),
            Err(error) => serde_json::json!({"error":error}).to_string(),
        }
    })
}

/// The C ABI the browser glue uses: a request buffer in, a length-prefixed response buffer out.
#[cfg(target_arch = "wasm32")]
mod abi {
    /// A buffer of `len` bytes for the caller to write the request into.
    #[unsafe(no_mangle)]
    pub extern "C" fn sp_alloc(len: usize) -> *mut u8 {
        let mut buffer = Vec::<u8>::with_capacity(len);
        let ptr = buffer.as_mut_ptr();
        std::mem::forget(buffer);
        ptr
    }

    /// Frees a buffer from `sp_alloc` or `sp_compile` (`len` is the length it was handed out with).
    ///
    /// # Safety
    /// `ptr` and `len` must come from one of those two functions and not have been freed already.
    #[unsafe(no_mangle)]
    pub unsafe extern "C" fn sp_free(ptr: *mut u8, len: usize) {
        drop(unsafe { Vec::from_raw_parts(ptr, 0, len) });
    }

    /// Compiles the UTF-8 request at `ptr..ptr+len`, taking ownership of that buffer. Returns a buffer
    /// whose first four bytes are the little-endian length of the JSON response that follows; free it
    /// with `sp_free(ptr, 4 + len)`.
    ///
    /// # Safety
    /// `ptr..ptr+len` must be a `sp_alloc(len)` buffer the caller has filled.
    #[unsafe(no_mangle)]
    pub unsafe extern "C" fn sp_compile(ptr: *mut u8, len: usize) -> *mut u8 {
        unsafe { respond(ptr, len, super::compile) }
    }

    unsafe fn respond(ptr: *mut u8, len: usize, run: impl FnOnce(&str) -> String) -> *mut u8 {
        let request = unsafe { Vec::from_raw_parts(ptr, len, len) };
        let response = match std::str::from_utf8(&request) {
            Ok(request) => run(request),
            Err(_) => serde_json::json!({"error":"request is not UTF-8"}).to_string(),
        };
        let mut out = Vec::with_capacity(4 + response.len());
        out.extend_from_slice(&(response.len() as u32).to_le_bytes());
        out.extend_from_slice(response.as_bytes());
        let ptr = out.as_mut_ptr();
        std::mem::forget(out);
        ptr
    }
    macro_rules! operation {
        ($name:ident, $operation:literal) => {
            /// # Safety
            /// The input must be an owned `sp_alloc(len)` buffer.
            #[unsafe(no_mangle)]
            pub unsafe extern "C" fn $name(ptr: *mut u8, len: usize) -> *mut u8 {
                unsafe { respond(ptr, len, |request| super::operation($operation, request)) }
            }
        };
    }
    operation!(sp_sources, "sources");
    operation!(sp_check, "check");
}

#[cfg(test)]
mod tests {
    use super::*;

    fn memory() -> Memory {
        Memory::new(
            [
                ("/p/spacepress.config.ts", ""),
                ("/p/lib.ts", ""),
                ("/p/dir/util.ts", ""),
            ]
            .into_iter()
            .map(|(path, source)| (PathBuf::from(path), source.to_string()))
            .collect(),
        )
    }

    #[test]
    fn a_path_through_a_missing_or_file_component_is_not_found_like_on_disk() {
        let fs = memory();
        assert!(!fs.is_file(Path::new("/p/absent/../lib.ts")));
        assert!(!fs.is_file(Path::new("/p/lib.ts/../lib.ts")));
        assert!(fs.canonicalize(Path::new("/p/dir/../lib.ts")).is_ok());
        assert!(fs.is_file(Path::new("/p/./lib.ts")));
    }

    #[test]
    fn reading_a_directory_fails_the_way_the_operating_system_says_it() {
        let fs = memory();
        assert_eq!(
            fs.read_to_string(Path::new("/p/dir")).unwrap_err().to_string(),
            "Is a directory (os error 21)"
        );
        assert_eq!(
            fs.read_to_string(Path::new("/p/none.ts")).unwrap_err().to_string(),
            "No such file or directory (os error 2)"
        );
    }

    #[test]
    fn a_trailing_slash_names_a_directory_so_a_file_with_one_is_nothing() {
        let fs = memory();
        assert!(!fs.is_file(Path::new("/p/lib.ts/")));
        assert!(!fs.exists(Path::new("/p/lib.ts/")));
        assert!(fs.canonicalize(Path::new("/p/lib.ts/")).is_err());
        assert!(fs.is_dir(Path::new("/p/dir/")));
        assert_eq!(fs.canonicalize(Path::new("/p/dir/.")).unwrap(), PathBuf::from("/p/dir"));
    }

    #[test]
    fn directories_are_implied_by_the_files_under_them() {
        let fs = memory();
        assert!(fs.is_dir(Path::new("/p/dir")));
        assert!(fs.exists(Path::new("/p/dir")));
        assert!(!fs.is_file(Path::new("/p/dir")));
        assert!(!fs.is_dir(Path::new("/p/di")));
        assert_eq!(fs.canonicalize(Path::new("/p/dir")).unwrap(), PathBuf::from("/p/dir"));
        assert_eq!(
            fs.canonicalize(Path::new("/p/nothing")).unwrap_err().kind(),
            std::io::ErrorKind::NotFound
        );
    }

    #[test]
    fn a_compile_leaves_the_callers_registered_sources_alone() {
        let before = diag::register_file(Path::new("/outer.ts"), "let x = 1;\n");
        let rendered = || {
            diag::render(
                &diag::Diag::new(
                    diag::Span {
                        file: before,
                        start: 4,
                        end: 5,
                    },
                    "here",
                ),
                Path::new("/"),
            )
        };
        let expected = rendered();
        compile(r#"{"name":"p","files":{"spacepress.config.ts":"export default 1;"}}"#);
        assert_eq!(rendered(), expected);
    }

    #[test]
    fn the_browser_packages_public_script_versions() {
        let source = "export const message = 'hello';\n";
        let request = serde_json::json!({
            "name": "packaged",
            "files": {
                "spacepress.config.ts": "import { defineConfig } from 'spacepress'; export default defineConfig({ name: 'packaged' });",
                "public/modules/example.mjs": source,
                "public/image.svg": "<svg/>",
            },
        });
        let response: serde_json::Value = serde_json::from_str(&compile(&request.to_string())).unwrap();
        let output = &response["output"];
        let functions = output["functionsPhp"].as_str().unwrap_or_else(|| panic!("{response}"));
        let plugin = &output["appPlugin"];
        assert_eq!(plugin["spacepress-app-packaged/sp/app/functions.php"], functions);
        assert_eq!(plugin["spacepress-app-packaged/public/modules/example.mjs"], source);
        let map = plugin["spacepress-app-packaged/sp/app/public-files.json"]
            .as_str()
            .unwrap();
        use sha2::Digest;
        let version = crate::hex(&sha2::Sha256::digest(source)[..6]);
        let svg_version = crate::hex(&sha2::Sha256::digest("<svg/>")[..6]);
        assert_eq!(
            serde_json::from_str::<serde_json::Value>(map).unwrap(),
            serde_json::json!({
                "image.svg": svg_version,
                "modules/example.mjs": version,
            })
        );
        assert!(!functions.contains(&version));
    }

    /// The browser types `abilities.call` from the lock it is sent, exactly as the command line does.
    #[test]
    fn a_locked_ability_in_the_request_types_its_call() {
        let config = r#"import { query, defineConfig } from "spacepress";
import { abilities } from "spacepress/server/wp";
const __a = query({ access: "anyone" }, () => abilities.call("acme/info", { field: "title" })); export { __a as a }; export default defineConfig({});"#;
        let lock = serde_json::json!({"version": 1, "abilities": [{"name": "acme/info",
            "input_schema": {"type": "object", "properties": {"field": {"enum": ["name"]}}, "required": ["field"]}, "output_schema": {}}]});
        let message = |files: serde_json::Value| {
            let response: serde_json::Value =
                serde_json::from_str(&compile(&serde_json::json!({"name": "p", "files": files}).to_string())).unwrap();
            response["check"]["diagnostics"][0]["message"]
                .as_str()
                .unwrap()
                .to_string()
        };
        assert_eq!(
            message(serde_json::Value::Object(serde_json::Map::from_iter([
                ("spacepress.config.ts".to_string(), config.into()),
                (crate::wordpress::abilities::LOCK.to_string(), lock.to_string().into()),
            ]))),
            "`acme/info` takes { field: \"name\" }, not { field: \"title\" }"
        );
        assert_eq!(
            message(serde_json::json!({"spacepress.config.ts": config})),
            "unknown ability `acme/info`"
        );
    }

    /// Upgrading a SpacePress 0.3 app reports every breaking-change diagnostic in one pass across
    /// `sources`, `check`, and `compile`, with explicit 1.0 replacements and `(ctx, input)` guidance.
    #[test]
    fn migration_diagnostics_are_all_reported_in_one_pass_with_replacements() {
        let files = serde_json::json!({
            "spacepress.config.ts": r#"import { collection, defineConfig, text } from "spacepress";

export const notes = collection(
  {
    title: text().min(1).max(120),
    body: text().optional(),
  },
  {
    label: "Notes",
    title: "title",
    access: { read: "anyone", create: "editor", update: "editor", delete: "editor" },
  },
);

export default defineConfig({ name: "repro" });
"#,
            "sp/actions.ts": r#"import { mutation } from "spacepress";
import { HttpError } from "spacepress/server";

export const greet = mutation({ access: "anyone" }, async ({ name }: { name: string }) => {
  if (name.trim() === "") {
    throw new HttpError(422, "invalid_input", "Enter a name", "/name");
  }
  return { message: `Hello, ${name}!` };
});
"#,
            "sp/app/page.tsx": r#"import { useFormState } from "spacepress/app";
import { db } from "spacepress/server";
import { greet } from "../actions";

export default async function Home() {
  const notes = await db.query.notes.findMany({ columns: { title: true }, limit: 5 });
  const state = useFormState(greet);
  return <main>{notes.length}{state.result && <p>{state.result.message}</p>}</main>;
}
"#,
        });

        for op in ["sources", "check"] {
            let raw = operation(
                op,
                &serde_json::json!({ "project": "/repro", "files": files }).to_string(),
            );
            let response: serde_json::Value = serde_json::from_str(&raw).unwrap();
            assert_eq!(response["check"]["ok"], false, "{op}: {response}");
            let diags = response["check"]["diagnostics"].as_array().unwrap();
            assert_eq!(
                diags.len(),
                3,
                "{op} should report all 3 diagnostics in one pass: {diags:#?}"
            );

            assert_eq!(diags[0]["code"], "F2001");
            assert_eq!(diags[0]["location"]["file"], "spacepress.config.ts");
            assert_eq!(diags[0]["location"]["line"], 1);
            assert!(diags[0]["message"].as_str().unwrap().contains("f.text(...)"));
            assert!(diags[0]["help"].as_str().unwrap().contains("f.text(...)"));

            assert_eq!(diags[1]["code"], "F4001");
            assert_eq!(diags[1]["location"]["file"], "sp/actions.ts");
            assert_eq!(diags[1]["location"]["line"], 4);
            let handler_msg = diags[1]["message"].as_str().unwrap();
            assert!(handler_msg.contains("(ctx, input)"), "{handler_msg}");
            assert!(handler_msg.contains("second parameter"), "{handler_msg}");
            assert!(
                diags[1]["help"]
                    .as_str()
                    .unwrap()
                    .contains("(ctx, input: { name: string })")
            );

            assert_eq!(diags[2]["code"], "F4001");
            assert_eq!(diags[2]["location"]["file"], "sp/app/page.tsx");
            assert_eq!(diags[2]["location"]["line"], 6);
            let db_msg = diags[2]["message"].as_str().unwrap();
            assert!(db_msg.contains("`db.query` was removed"), "{db_msg}");
            assert!(db_msg.contains("db.<kind>.list(...)"), "{db_msg}");
            let db_help = diags[2]["help"].as_str().unwrap();
            assert!(db_help.contains("db.<kind>.list({ where, orderBy })"), "{db_help}");
            assert!(db_help.contains("list({ where, orderBy, limit: 1 }))[0]"), "{db_help}");
        }

        let compiled: serde_json::Value = serde_json::from_str(&compile(
            &serde_json::json!({ "name": "repro", "files": files }).to_string(),
        ))
        .unwrap();
        assert_eq!(compiled["check"]["diagnostics"].as_array().unwrap().len(), 3);
    }

    #[test]
    fn removed_db_apis_and_legacy_handler_signatures_all_report_in_one_pass() {
        let files = serde_json::json!({
            "spacepress.config.ts": r#"import { collection, defineConfig, f, global } from "spacepress";
export const notes = collection({ title: f.text() });
export const settings = global({ siteName: f.text().default("Acme") });
export default defineConfig({ name: "db-apis" });
"#,
            "sp/actions.ts": r#"import { job, mutation, query } from "spacepress";
import { db } from "spacepress/server";

export const legacyTwoParam = mutation({ access: "anyone" }, async ({ name }: { name: string }, ctx) => {
  return { name };
});
export const legacyJob = job({}, async ({ id }: { id: number }) => {
  return { id };
});
export const badInsert = mutation({ access: "anyone" }, async () => {
  return await db.insert(notes).values({ title: "x" });
});
export const badUpdate = mutation({ access: "anyone" }, async () => {
  return await db.update(notes).set({ title: "x" });
});
export const badDelete = mutation({ access: "anyone" }, async () => {
  return await db.delete(notes);
});
export const badGlobals = query({ access: "anyone" }, async () => {
  return await db.globals.settings.get();
});
"#,
        });

        let raw = operation(
            "sources",
            &serde_json::json!({ "project": "/db-apis", "files": files }).to_string(),
        );
        let response: serde_json::Value = serde_json::from_str(&raw).unwrap();
        let diags = response["check"]["diagnostics"].as_array().unwrap();
        let messages: Vec<&str> = diags.iter().map(|d| d["message"].as_str().unwrap()).collect();

        assert!(
            messages
                .iter()
                .any(|m| m.contains("(ctx, input)") && m.contains("move `ctx`")),
            "expected two-param legacy handler diagnostic in {messages:#?}"
        );
        assert!(
            messages
                .iter()
                .any(|m| m.contains("(ctx, input)") && m.contains("{ id: number }")),
            "expected job legacy handler diagnostic in {messages:#?}"
        );
        assert!(
            messages
                .iter()
                .any(|m| m.contains("`db.insert`") && m.contains("db.<kind>.create(data)")),
            "expected db.insert replacement in {messages:#?}"
        );
        assert!(
            messages
                .iter()
                .any(|m| m.contains("`db.update`") && m.contains("db.<kind>.update(id, patch)")),
            "expected db.update replacement in {messages:#?}"
        );
        assert!(
            messages
                .iter()
                .any(|m| m.contains("`db.delete`") && m.contains("db.<kind>.delete(id)")),
            "expected db.delete replacement in {messages:#?}"
        );
        assert!(
            messages
                .iter()
                .any(|m| m.contains("`db.globals`") && m.contains("db.<global>.get()")),
            "expected db.globals replacement in {messages:#?}"
        );
    }

    #[test]
    fn sources_preserves_multiple_loader_diagnostics() {
        let files = serde_json::json!({
            "spacepress.config.ts": "import { defineConfig } from \"spacepress\";\nexport default defineConfig({ name: \"loader-diags\" });\n",
            "sp/a.ts": "import { notes } from \"spacepress/server/db\";\nexport const x = notes;\n",
            "sp/b.ts": "import { nav } from \"spacepress/content\";\nexport const y = nav;\n",
        });
        let raw = operation(
            "sources",
            &serde_json::json!({ "project": "/loader-diags", "files": files }).to_string(),
        );
        let response: serde_json::Value = serde_json::from_str(&raw).unwrap();
        let diags = response["check"]["diagnostics"].as_array().unwrap();
        assert_eq!(
            diags.len(),
            2,
            "loader diagnostics should not be truncated to 1: {diags:#?}"
        );
        assert!(diags[0]["message"].as_str().unwrap().contains("spacepress/server/db"));
        assert!(diags[1]["message"].as_str().unwrap().contains("spacepress/content"));
    }

    /// `sources` diagnostics as (file, line, message, help).
    fn source_diagnostics(files: serde_json::Value) -> Vec<(String, u64, String, String)> {
        let raw = operation(
            "sources",
            &serde_json::json!({ "project": "/one-pass", "files": files }).to_string(),
        );
        let response: serde_json::Value = serde_json::from_str(&raw).unwrap();
        response["check"]["diagnostics"]
            .as_array()
            .unwrap()
            .iter()
            .map(|d| {
                (
                    d["location"]["file"].as_str().unwrap_or_default().to_string(),
                    d["location"]["line"].as_u64().unwrap_or_default(),
                    d["message"].as_str().unwrap_or_default().to_string(),
                    d["help"].as_str().unwrap_or_default().to_string(),
                )
            })
            .collect()
    }

    const NOTES_CONFIG: &str = r#"import { collection, defineConfig, f } from "spacepress";
export const notes = collection({ title: f.text() }, { title: "title", access: { read: "anyone", create: "editor", update: "editor", delete: "editor" } });
export default defineConfig({ name: "one-pass" });
"#;

    fn messages(diags: &[(String, u64, String, String)]) -> Vec<&str> {
        diags.iter().map(|(_, _, m, _)| m.as_str()).collect()
    }

    #[test]
    fn a_discarded_helper_leaves_no_write_for_a_query_that_reuses_its_name() {
        let diags = source_diagnostics(serde_json::json!({
            "spacepress.config.ts": NOTES_CONFIG,
            "sp/pure.ts": "export function inner() { return 1; }\n",
            "sp/actions.ts": r#"import { mutation, query } from "spacepress";
import { db } from "spacepress/server";
import { inner as pure } from "./pure";
async function inner() { await db.notes.create({ title: "x" }); return 1; }
async function outer() { await inner(); return missingName; }
export const save = mutation({ access: "anyone" }, async () => outer());
export const read = query({ access: "anyone" }, async () => pure());
"#,
        }));
        assert_eq!(messages(&diags), ["`missingName` isn't defined"], "{diags:#?}");
    }

    #[test]
    fn rendering_a_template_that_failed_reports_only_the_template() {
        let diags = source_diagnostics(serde_json::json!({
            "spacepress.config.ts": NOTES_CONFIG,
            "emails/welcome.tsx": "export default function Welcome({ name }: { name: string }) { return name; }\n",
            "sp/actions.ts": r#"import { mutation } from "spacepress";
import Welcome from "../emails/welcome";
export const send = mutation({ access: "anyone" }, async ({ mail }) => mail.render(Welcome, { name: "a" }).html);
"#,
        }));
        assert_eq!(messages(&diags), ["an email template must return JSX"], "{diags:#?}");
        assert_eq!(diags[0].0, "emails/welcome.tsx");
    }

    #[test]
    fn an_input_that_fails_to_infer_is_the_actions_only_diagnostic() {
        let diags = source_diagnostics(serde_json::json!({
            "spacepress.config.ts": NOTES_CONFIG,
            "sp/actions.ts": r#"import { mutation } from "spacepress";
export const save = mutation({ access: "anyone" }, async (ctx, { when }: { when: Date }) => 1);
"#,
            "sp/app/page.tsx": r#"import { save } from "../actions";
export default function Home() { return <form action={save}><input name="when" /></form>; }
"#,
        }));
        assert_eq!(
            messages(&diags),
            ["input field `when` is Date, which JSON can't carry"],
            "{diags:#?}"
        );
    }

    #[test]
    fn handler_parameter_order_hints_only_name_a_reversed_signature() {
        let diags = source_diagnostics(serde_json::json!({
            "spacepress.config.ts": NOTES_CONFIG,
            "sp/actions.ts": r#"import { mutation, query } from "spacepress";
export const optionalCtx = query({ access: "anyone" }, async (ctx?: { db: number }) => 1);
export const typedCtx = mutation({ access: "anyone" }, async (ctx: unknown, input) => 1);
export const reversed = mutation({ access: "anyone" }, async ({ name }: { name: string }, ctx) => name);
"#,
        }));
        let at = |line: u64| {
            diags
                .iter()
                .find(|(_, l, _, _)| *l == line)
                .map(|(_, _, m, _)| m.as_str())
                .unwrap_or_else(|| panic!("no diagnostic on line {line}: {diags:#?}"))
        };
        // A `ctx` of the wrong shape, in the right position, is a type error.
        assert!(
            at(2).starts_with("this parameter is declared as { db: number } | undefined"),
            "{diags:#?}"
        );
        // An annotated `ctx` with an untyped input needs only the input's type.
        assert!(
            at(3).starts_with("the input of a query or mutation is its parameter's type"),
            "{diags:#?}"
        );
        // The 0.3 `(input, ctx)` order is named as such.
        assert!(at(4).contains("move `ctx` to the first parameter"), "{diags:#?}");
        assert_eq!(diags.len(), 3, "{diags:#?}");
    }

    #[test]
    fn every_failing_import_statement_reports_in_source_order() {
        let diags = source_diagnostics(serde_json::json!({
            "spacepress.config.ts": NOTES_CONFIG,
            "sp/a.ts": "import { a, b } from \"./b\";\nimport { c, d } from \"./b\";\nexport const x = a + b + c + d;\n",
            "sp/b.ts": "export const y = 1;\n",
        }));
        assert_eq!(
            messages(&diags),
            [
                "\"./b\" has no export named `a`",
                "\"./b\" has no export named `b`",
                "\"./b\" has no export named `c`",
                "\"./b\" has no export named `d`"
            ],
            "{diags:#?}"
        );
    }

    #[test]
    fn a_module_whose_import_failed_reports_that_failure_to_every_importer() {
        let diags = source_diagnostics(serde_json::json!({
            "spacepress.config.ts": NOTES_CONFIG,
            "sp/lib.ts": "import { nope } from \"./b\";\nexport const v = 1;\n",
            "sp/b.ts": "export const y = 1;\n",
            "sp/app/page.tsx": "import { v } from \"../lib\";\nexport default function Home() { return <main>{v}</main>; }\n",
            "sp/app/about/page.tsx": "import { v } from \"../../lib\";\nexport default function About() { return <main>{v}</main>; }\n",
        }));
        assert_eq!(messages(&diags), ["\"./b\" has no export named `nope`"], "{diags:#?}");
    }

    #[test]
    fn a_module_that_threw_reports_the_throw_to_every_importer() {
        let diags = source_diagnostics(serde_json::json!({
            "spacepress.config.ts": NOTES_CONFIG,
            "sp/lib.ts": "export const v = 1;\nthrow new Error(\"boom\");\n",
            "sp/app/page.tsx": "import { v } from \"../lib\";\nexport default function Home() { return <main>{v}</main>; }\n",
            "sp/app/about/page.tsx": "import { v } from \"../../lib\";\nexport default function About() { return <main>{v}</main>; }\n",
        }));
        assert_eq!(
            messages(&diags),
            ["the config threw while being evaluated: Error: boom"],
            "{diags:#?}"
        );
    }

    #[test]
    fn an_import_error_keeps_its_place_before_a_later_specifiers_migration_hint() {
        let diags = source_diagnostics(serde_json::json!({
            "spacepress.config.ts": "import { missing, text, defineConfig } from \"spacepress\";\nexport default defineConfig({ name: \"one-pass\" });\n",
        }));
        assert_eq!(
            messages(&diags),
            [
                "\"spacepress\" has no export named `missing`",
                "`text()` moved onto the `f` field namespace: use `f.text(...)`"
            ],
            "{diags:#?}"
        );
    }

    #[test]
    fn a_not_null_column_is_reported_and_evaluation_continues() {
        let diags = source_diagnostics(serde_json::json!({
            "spacepress.config.ts": r#"import { collection, defineConfig, f } from "spacepress";
export const notes = collection({ title: f.text().notNull().max(80), owner: f.text().references() });
export default defineConfig({ name: "one-pass" });
"#,
        }));
        let messages = messages(&diags);
        assert_eq!(messages.len(), 2, "{diags:#?}");
        assert!(messages[0].starts_with("`.notNull()` is gone"), "{diags:#?}");
        assert!(messages[1].starts_with("`.references()` is gone"), "{diags:#?}");
    }

    #[test]
    fn a_component_file_that_fails_registration_keeps_the_other_components() {
        let diags = source_diagnostics(serde_json::json!({
            "spacepress.config.ts": NOTES_CONFIG,
            "sp/components/a.tsx": r#"import { db } from "spacepress/server";
export async function A() { const rows = await db.query.notes.findMany({}); return <p>{rows.length}</p>; }
"#,
            "sp/components/z.tsx": "export const blocks = 42;\nexport function Z() { return <p>z</p>; }\n",
        }));
        let files: Vec<&str> = diags.iter().map(|(f, _, _, _)| f.as_str()).collect();
        assert_eq!(files, ["sp/components/z.tsx", "sp/components/a.tsx"], "{diags:#?}");
        assert!(diags[1].2.starts_with("`db.query` was removed"), "{diags:#?}");
    }

    #[test]
    fn a_failed_canonical_binding_keeps_only_the_independent_prebuilt_checks() {
        let diags = source_diagnostics(serde_json::json!({
            "spacepress.config.ts": r#"import { collection, defineConfig, f } from "spacepress";
export const notes = collection({ title: f.text(), slug: f.slug({ source: "title" }) }, { title: "title", access: { read: "anyone", create: "editor", update: "editor", delete: "editor" } });
export default defineConfig({ name: "one-pass", output: "static" });
"#,
            "sp/app/page.tsx": "export default function Home() { return <main>hi</main>; }\n",
            "sp/app/live/page.tsx": "export const prerender = false;\nexport default function Live() { return <main>live</main>; }\n",
            "sp/app/notes/[slug]/page.tsx": r#"import { db } from "spacepress/server";
import type { PageProps } from "spacepress/app";
export const canonical = "notes";
export default async function Note({ params }: PageProps<"notes/[slug]">) {
  const item = await db.notes.get({ slug: params.slug });
  return <article>{item?.title}</article>;
}
"#,
            "sp/app/zz/[id]/page.tsx": r#"import type { PageProps } from "spacepress/app";
export const canonical = "nope";
export default function Z({ params }: PageProps<"zz/[id]">) { return <p>{params.id}</p>; }
"#,
        }));
        // The URL-listing check needs every kind's `url`; the static/prerender conflict doesn't.
        assert_eq!(
            messages(&diags),
            [
                "`canonical = \"nope\"` names no collection, taxonomy, or built-in kind",
                "app/live/page.tsx says `prerender = false`, and `output: \"static\"` prebuilds every page"
            ],
            "{diags:#?}"
        );
    }
}
