//! Unified SpacePress compilation in the immutable version lifecycle.
//!
//! Handles:
//! - `spacepress.config.ts` (raw project) and `.spacepress-source/` (captured bundle)
//! - Inline `app` section inside `spacefast.config.ts`
//! - Legacy `zero.config.ts` and `.zero-source/`, handed to the quarantined Zero v2 compiler (`zero_v2`)
//!
//! Built frontend output (`index.html`, `_astro/*`, `_next/*`, `assets/*`, etc.) and
//! Cloudflare Functions (`functions/*`, `__spacefast/functions/bundles/*`, `_worker.js`)
//! coexist beside SpacePress in the same finalized version: SpacePress hides only its own
//! source files and captured bundles, leaving static frontend assets and Functions intact.

use spacepress as compiler;

use crate::{
    catalog::read_version_catalog,
    finalize::{
        create_dir_all, invalid, invalid_error, remove_any, sha256, validate_id,
        validate_relative_path, write_bytes_in_place, FileMeta, Result,
    },
    model::SiteFinalizeInput,
    protocol::CONFIG_TYPESCRIPT_FILE,
    spacepress_config::extract_inline_app_config,
    storage::{blob_path, blob_root},
    zero_v2::{self, Compiled},
};
use flate2::read::GzDecoder;
use oxc_allocator::Allocator;
use oxc_ast::ast::{
    Argument, CallExpression, Expression, ImportDeclarationSpecifier, ImportOrExportKind, Statement,
};
use oxc_ast_visit::{walk, Visit};
use oxc_parser::Parser;
use oxc_span::{GetSpan, SourceType};
use serde_json::Value;
use std::{
    collections::{BTreeMap, BTreeSet},
    fs,
    io::Read,
    path::{Component, Path, PathBuf},
    sync::{
        atomic::{AtomicU64, Ordering},
        Mutex,
    },
    time::{Duration, SystemTime},
};

pub(crate) const SPACEPRESS_CONFIG_FILE: &str = "spacepress.config.ts";
pub(crate) const SPACEPRESS_SOURCE_DIR: &str = ".spacepress-source";
pub(crate) const SPACEPRESS_SOURCE_PREFIX: &str = ".spacepress-source/";
pub(crate) const SPACEPRESS_APP_BUNDLE: &str = ".spacepress-source/app.spacepress.json";
pub(crate) const SPACEPRESS_VENDOR_BUNDLE: &str = ".spacepress-source/vendor.spacepress.json";
pub(crate) const SPACEPRESS_MANIFEST: &str = ".spacepress-source/manifest.json";
const SPACEPRESS_ACTION_PREFIX: &str = "/wp-json/spacepress/v1/actions/";
const SPACEPRESS_SOURCE_FORMAT: &str = "spacepress.source-bundle.v1";
const STYLE_DIRS: [&str; 2] = ["spacepress-styles/assets", "typedpress-styles/assets"];

fn published_stylesheet(path: &str) -> bool {
    let Some((parent, file)) = path.rsplit_once('/') else {
        return false;
    };
    STYLE_DIRS.contains(&parent) && file.ends_with(".css")
}

const SPACEPRESS_HOSTED_FORMAT: &str = "spacepress.hosted.v1";

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum AppKind {
    Captured,
    Raw,
    InlineConfig,
}

pub(crate) fn is_spacepress_path(path: &str) -> bool {
    path == SPACEPRESS_CONFIG_FILE || path.starts_with(SPACEPRESS_SOURCE_PREFIX)
}

pub(crate) fn is_legacy_zero_path(path: &str) -> bool {
    path == "zero.config.ts" || path.starts_with(".zero-source/")
}

/// Whether the staged version tree declares a SpacePress app (standalone config,
/// captured `.spacepress-source/`, or inline `app` in `spacefast.config.ts`).
pub(crate) fn is_spacepress_declared(stage: &Path, files: &BTreeMap<String, FileMeta>) -> bool {
    if files.keys().any(|path| is_spacepress_path(path)) {
        return true;
    }
    if !files.keys().any(|path| is_legacy_zero_path(path))
        && files.contains_key(CONFIG_TYPESCRIPT_FILE)
    {
        let config_path = stage.join("files").join(CONFIG_TYPESCRIPT_FILE);
        if let Ok(bytes) =
            crate::finalize::read_bounded(&config_path, crate::protocol::CONFIG_FILE_MAX_BYTES)
        {
            if let Ok(source) = String::from_utf8(bytes) {
                return extract_inline_app_config(&source).is_some();
            }
        }
    }
    false
}

/// Whether the staged version tree declares a SpacePress or quarantined legacy
/// Zero v2 app.
pub(crate) fn is_declared(stage: &Path, files: &BTreeMap<String, FileMeta>) -> bool {
    files.keys().any(|path| is_legacy_zero_path(path)) || is_spacepress_declared(stage, files)
}

fn compiler_source_pin() -> Value {
    serde_json::from_str(include_str!("../../spacepress/SOURCE.json"))
        .expect("checked-in SpacePress compiler SOURCE.json")
}

const EMBEDDED_RUNTIME_ARCHIVE: &[u8] =
    include_bytes!(concat!(env!("OUT_DIR"), "/spacepress-runtime.bin.gz"));
const EMBEDDED_RUNTIME_SHA256: &str =
    include_str!(concat!(env!("OUT_DIR"), "/spacepress-runtime.sha256"));
const RUNTIME_COMPLETE_MARKER: &str = ".spacepress-runtime-ready";
const REQUIRED_RUNTIME_FILES: &[&str] = &[
    "SpacePress/bootstrap.php",
    "wp-plugin/spacepress-runtime.php",
    "identity/spacepress-identity.php",
    "admin/spacepress-admin.php",
    "spacepress-plugin/spacepress.php",
];

static RUNTIME_STAGING_SEQ: AtomicU64 = AtomicU64::new(0);

struct MaterializedRuntimeState {
    path: PathBuf,
    /// Shared kernel lock on `<parent>/.used-<EMBEDDED_RUNTIME_SHA256>` held
    /// from before readiness/materialization through the process lifetime so a
    /// concurrent pruner cannot rename or delete the active tree.
    lock: Option<fs::File>,
}

/// Serializes runtime-dir discovery/materialization and tracks the last path
/// this process auto-materialized into `SP_RUNTIME_DIR`.
///
/// In production, `stattic-runtime` executes one command per invocation
/// (`finalize` or `spacepress-recompile`) and is single-threaded. In Rust unit
/// tests, multiple threads share one process with ephemeral `TempDir`s; the
/// mutex serializes staging/env updates and tracking the auto-materialized path
/// lets a dropped `TempDir` be refreshed without overriding a caller's explicit
/// `SP_RUNTIME_DIR`.
static LAST_MATERIALIZED_RUNTIME_DIR: Mutex<Option<MaterializedRuntimeState>> = Mutex::new(None);

fn is_regular_file(path: &Path) -> bool {
    fs::symlink_metadata(path).is_ok_and(|meta| meta.file_type().is_file())
}

fn runtime_tree_ready(dir: &Path) -> bool {
    is_regular_file(&dir.join(RUNTIME_COMPLETE_MARKER))
        && REQUIRED_RUNTIME_FILES
            .iter()
            .all(|rel| is_regular_file(&dir.join(rel)))
}

fn validate_embedded_runtime_path(rel: &str) -> Result<()> {
    if rel.is_empty()
        || rel.contains('\0')
        || rel.contains('\\')
        || rel.contains(':')
        || rel.starts_with('/')
        || rel.ends_with('/')
    {
        return invalid(
            "spacepress_build_io",
            format!("invalid path in embedded SpacePress runtime archive: {rel:?}"),
        );
    }
    for seg in rel.split('/') {
        if seg.is_empty() || seg == "." || seg == ".." {
            return invalid(
                "spacepress_build_io",
                format!("unsafe path in embedded SpacePress runtime archive: {rel:?}"),
            );
        }
    }
    let mut saw_component = false;
    for component in Path::new(rel).components() {
        match component {
            Component::Normal(_) => saw_component = true,
            _ => {
                return invalid(
                    "spacepress_build_io",
                    format!("unsafe path in embedded SpacePress runtime archive: {rel:?}"),
                );
            }
        }
    }
    if !saw_component {
        return invalid(
            "spacepress_build_io",
            format!("empty path in embedded SpacePress runtime archive: {rel:?}"),
        );
    }
    validate_relative_path(rel)
}

/// Unpack the compiled-in SpacePress PHP runtime tree into `target` atomically.
/// SpacePress 1.0's compiler crate loads PHP runtime files from disk (`SP_RUNTIME_DIR`
/// or `CARGO_MANIFEST_DIR/runtime`) instead of embedding them in the MIT CLI binary;
/// the hosted `stattic-runtime` binary carries the matching runtime tree and stages
/// it once per digest under `<private>/runtime/spacepress-runtime/<sha256>/`.
fn materialize_embedded_runtime(target: &Path) -> Result<()> {
    if runtime_tree_ready(target) {
        return Ok(());
    }
    let parent = target.parent().ok_or_else(|| {
        invalid_error(
            "spacepress_build_io",
            "invalid SpacePress runtime cache path",
        )
    })?;
    fs::create_dir_all(parent).map_err(io_failure)?;
    let seq = RUNTIME_STAGING_SEQ.fetch_add(1, Ordering::Relaxed);
    let staged = parent.join(format!(
        ".staging-{}-{seq}-{}",
        std::process::id(),
        EMBEDDED_RUNTIME_SHA256
    ));
    if staged.exists() {
        let _ = fs::remove_dir_all(&staged);
    }
    fs::create_dir_all(&staged).map_err(io_failure)?;

    let unpack = (|| -> Result<()> {
        let mut decoder = GzDecoder::new(EMBEDDED_RUNTIME_ARCHIVE);
        let mut raw = Vec::new();
        decoder.read_to_end(&mut raw).map_err(io_failure)?;
        let mut cursor = raw.as_slice();
        while !cursor.is_empty() {
            if cursor.len() < 4 {
                return invalid(
                    "spacepress_build_io",
                    "corrupt embedded SpacePress runtime archive",
                );
            }
            let path_len = u32::from_le_bytes(cursor[..4].try_into().unwrap()) as usize;
            cursor = &cursor[4..];
            if cursor.len() < path_len {
                return invalid(
                    "spacepress_build_io",
                    "corrupt embedded SpacePress runtime archive",
                );
            }
            let rel = std::str::from_utf8(&cursor[..path_len]).map_err(|_| {
                invalid_error(
                    "spacepress_build_io",
                    "non-UTF-8 path in embedded SpacePress runtime archive",
                )
            })?;
            cursor = &cursor[path_len..];
            if cursor.len() < 4 {
                return invalid(
                    "spacepress_build_io",
                    "corrupt embedded SpacePress runtime archive",
                );
            }
            let body_len = u32::from_le_bytes(cursor[..4].try_into().unwrap()) as usize;
            cursor = &cursor[4..];
            if cursor.len() < body_len {
                return invalid(
                    "spacepress_build_io",
                    "corrupt embedded SpacePress runtime archive",
                );
            }
            let body = &cursor[..body_len];
            cursor = &cursor[body_len..];
            validate_embedded_runtime_path(rel)?;
            let dest = staged.join(rel);
            if let Some(dir) = dest.parent() {
                fs::create_dir_all(dir).map_err(io_failure)?;
            }
            fs::write(&dest, body).map_err(io_failure)?;
        }
        fs::write(
            staged.join(RUNTIME_COMPLETE_MARKER),
            EMBEDDED_RUNTIME_SHA256,
        )
        .map_err(io_failure)?;
        if let Err(error) = fs::rename(&staged, target) {
            if !runtime_tree_ready(target) {
                return Err(io_failure(error));
            }
        }
        Ok(())
    })();
    if unpack.is_err() || staged.exists() {
        let _ = fs::remove_dir_all(&staged);
    }
    unpack
}

const STAGING_PRUNE_GRACE: Duration = Duration::from_secs(600);
/// Keep recently used prior runtime digest trees alive across rolling release
/// switches and rollbacks (max finalize/recompile timeout is 310 s).
const OLD_DIGEST_PRUNE_GRACE: Duration = Duration::from_secs(3600);
const USED_MARKER_PREFIX: &str = ".used-";
const TRASH_DIR_PREFIX: &str = ".trash-";

fn is_sha256_hex(name: &str) -> bool {
    name.len() == 64
        && name
            .bytes()
            .all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b))
}

fn is_older_than(modified: SystemTime, grace: Duration, now: SystemTime) -> bool {
    now.duration_since(modified).is_ok_and(|age| age >= grace)
}

#[cfg(unix)]
fn file_matches_path(file: &fs::File, path: &Path) -> bool {
    use std::os::unix::fs::MetadataExt;
    match (file.metadata(), fs::symlink_metadata(path)) {
        (Ok(open_meta), Ok(path_meta)) => {
            open_meta.dev() == path_meta.dev() && open_meta.ino() == path_meta.ino()
        }
        _ => false,
    }
}

#[cfg(not(unix))]
fn file_matches_path(_file: &fs::File, path: &Path) -> bool {
    path.is_file()
}

/// Acquire a shared kernel lock on `<parent>/.used-<digest>` and refresh its
/// mtime. Loops briefly if a concurrent pruner unlinked the file right before
/// the shared lock was acquired, ensuring the returned handle locks the live
/// directory entry.
fn acquire_runtime_used_lock(parent: &Path, digest: &str) -> Option<fs::File> {
    let marker = parent.join(format!("{USED_MARKER_PREFIX}{digest}"));
    for _ in 0..4 {
        let Ok(file) = fs::OpenOptions::new()
            .create(true)
            .write(true)
            .truncate(false)
            .open(&marker)
        else {
            return None;
        };
        if file.lock_shared().is_err() {
            return None;
        }
        if file_matches_path(&file, &marker) {
            let _ = file.set_modified(SystemTime::now());
            return Some(file);
        }
    }
    None
}

fn remove_locked_marker(lock: fs::File, marker: &Path) {
    #[cfg(unix)]
    {
        let _ = fs::remove_file(marker);
        drop(lock);
    }
    #[cfg(not(unix))]
    {
        drop(lock);
        let _ = fs::remove_file(marker);
    }
}

fn prune_stale_runtime_dirs_at(
    parent: &Path,
    current_digest: &str,
    staging_grace: Duration,
    digest_grace: Duration,
    now: SystemTime,
) {
    let Ok(entries) = fs::read_dir(parent) else {
        return;
    };
    for entry in entries.flatten() {
        // DirEntry::file_type() does not follow symlinks, so symlinks are skipped.
        let Ok(file_type) = entry.file_type() else {
            continue;
        };
        let file_name = entry.file_name();
        let Some(name) = file_name.to_str() else {
            continue;
        };
        if file_type.is_dir() {
            if name == current_digest {
                continue;
            }
            if is_sha256_hex(name) {
                let marker_path = parent.join(format!("{USED_MARKER_PREFIX}{name}"));
                let (lock_file, marker_existed) =
                    match fs::OpenOptions::new().write(true).open(&marker_path) {
                        Ok(file) => (file, true),
                        Err(err) if err.kind() == std::io::ErrorKind::NotFound => {
                            match fs::OpenOptions::new()
                                .write(true)
                                .create_new(true)
                                .open(&marker_path)
                            {
                                Ok(file) => (file, false),
                                Err(_) => continue,
                            }
                        }
                        Err(_) => continue,
                    };
                if lock_file.try_lock().is_err() || !file_matches_path(&lock_file, &marker_path) {
                    continue;
                }
                let dir_mtime = fs::symlink_metadata(entry.path())
                    .and_then(|meta| meta.modified())
                    .ok();
                let marker_mtime = if marker_existed {
                    lock_file.metadata().and_then(|meta| meta.modified()).ok()
                } else {
                    None
                };
                let last_used = match (dir_mtime, marker_mtime) {
                    (Some(a), Some(b)) => Some(a.max(b)),
                    (a, b) => a.or(b),
                };
                if !last_used.is_some_and(|ts| is_older_than(ts, digest_grace, now)) {
                    if !marker_existed {
                        if let Some(ts) = dir_mtime {
                            let _ = lock_file.set_modified(ts);
                        }
                    }
                    continue;
                }
                // Atomically move the stale digest tree aside while holding the
                // exclusive lock on `.used-<digest>` so no concurrent reviver can
                // observe a half-deleted directory or race readiness against deletion.
                let seq = RUNTIME_STAGING_SEQ.fetch_add(1, Ordering::Relaxed);
                let trash = parent.join(format!(
                    "{TRASH_DIR_PREFIX}{}-{seq}-{name}",
                    std::process::id()
                ));
                if fs::rename(entry.path(), &trash).is_ok() {
                    remove_locked_marker(lock_file, &marker_path);
                    let _ = fs::remove_dir_all(&trash);
                }
                continue;
            }
            if name.starts_with(".staging-") || name.starts_with(TRASH_DIR_PREFIX) {
                let stale = entry
                    .metadata()
                    .and_then(|meta| meta.modified())
                    .ok()
                    .is_some_and(|modified| is_older_than(modified, staging_grace, now));
                if stale {
                    let _ = fs::remove_dir_all(entry.path());
                }
            }
        } else if file_type.is_file() {
            if let Some(digest) = name.strip_prefix(USED_MARKER_PREFIX) {
                if digest != current_digest
                    && is_sha256_hex(digest)
                    && !parent.join(digest).exists()
                {
                    let marker_path = entry.path();
                    if let Ok(lock_file) = fs::OpenOptions::new().write(true).open(&marker_path) {
                        if lock_file.try_lock().is_ok()
                            && file_matches_path(&lock_file, &marker_path)
                            && !parent.join(digest).exists()
                            && lock_file
                                .metadata()
                                .and_then(|meta| meta.modified())
                                .ok()
                                .is_some_and(|modified| is_older_than(modified, digest_grace, now))
                        {
                            remove_locked_marker(lock_file, &marker_path);
                        }
                    }
                }
            }
        }
    }
}

fn prune_stale_runtime_dirs(
    parent: &Path,
    current_digest: &str,
    staging_grace: Duration,
    digest_grace: Duration,
) {
    prune_stale_runtime_dirs_at(
        parent,
        current_digest,
        staging_grace,
        digest_grace,
        SystemTime::now(),
    );
}

fn ensure_spacepress_runtime_dir_inner(
    private: &Path,
    local_checkout_runtime: Option<&Path>,
    last_auto: &mut Option<MaterializedRuntimeState>,
    mut get_env: impl FnMut(&str) -> Option<std::ffi::OsString>,
    mut set_env: impl FnMut(&str, &Path),
) -> Result<()> {
    if let Some(existing) = get_env("SP_RUNTIME_DIR").filter(|value| !value.is_empty()) {
        let existing_path = PathBuf::from(&existing);
        if let Some(state) = last_auto.as_mut().filter(|s| s.path == existing_path) {
            if let Some(lock) = state.lock.as_ref() {
                let _ = lock.set_modified(SystemTime::now());
            } else if let Some(parent) = existing_path.parent() {
                state.lock = acquire_runtime_used_lock(parent, EMBEDDED_RUNTIME_SHA256);
            }
            if runtime_tree_ready(&existing_path) {
                return Ok(());
            }
        } else {
            return Ok(());
        }
    }
    let release_override = get_env("SP_RELEASE_BASE_URL").is_some_and(|value| !value.is_empty());
    if option_env!("SP_RUNTIME_SHA256").is_none()
        && !release_override
        && local_checkout_runtime.is_some_and(|dir| {
            REQUIRED_RUNTIME_FILES
                .iter()
                .all(|rel| is_regular_file(&dir.join(rel)))
        })
    {
        return Ok(());
    }
    let runtime_parent = private.join("runtime").join("spacepress-runtime");
    let target = runtime_parent.join(EMBEDDED_RUNTIME_SHA256);
    fs::create_dir_all(&runtime_parent).map_err(io_failure)?;
    // Hold a shared kernel lock on `.used-<digest>` before checking/materializing
    // its tree so a concurrent pruner cannot rename or delete it mid-use.
    let lock = acquire_runtime_used_lock(&runtime_parent, EMBEDDED_RUNTIME_SHA256);
    materialize_embedded_runtime(&target)?;
    prune_stale_runtime_dirs(
        &runtime_parent,
        EMBEDDED_RUNTIME_SHA256,
        STAGING_PRUNE_GRACE,
        OLD_DIGEST_PRUNE_GRACE,
    );
    set_env("SP_RUNTIME_DIR", &target);
    *last_auto = Some(MaterializedRuntimeState { path: target, lock });
    Ok(())
}

fn ensure_spacepress_runtime_dir(private: &Path) -> Result<()> {
    let local_checkout_runtime =
        Path::new(env!("CARGO_MANIFEST_DIR")).join("../spacepress/runtime");
    let mut last_auto = LAST_MATERIALIZED_RUNTIME_DIR
        .lock()
        .unwrap_or_else(|poisoned| poisoned.into_inner());
    ensure_spacepress_runtime_dir_inner(
        private,
        Some(&local_checkout_runtime),
        &mut last_auto,
        |key| std::env::var_os(key),
        |key, value| std::env::set_var(key, value),
    )
}

/// How [`place_tree`] puts each regular file at its target.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Placement {
    /// Fresh bytes: the target may be written later without touching the source.
    Copy,
    /// Hardlink, else copy. Only for immutable store entries, which nothing edits in place.
    Link,
}

/// Only regular files and directories cross a stage boundary. A symlink or special file is
/// refused rather than followed, so a walk can never read or place bytes outside `root`.
fn not_regular(path: &Path) -> std::io::Error {
    std::io::Error::new(
        std::io::ErrorKind::InvalidData,
        format!("{} is not a regular file or directory", path.display()),
    )
}

/// Visit every regular file below `root` with its path relative to `root`, refusing symlinks and
/// special files, `root` included.
fn walk_regular(
    root: &Path,
    visit: &mut dyn FnMut(&Path, &Path) -> std::io::Result<()>,
) -> std::io::Result<()> {
    fn walk(
        root: &Path,
        dir: &Path,
        visit: &mut dyn FnMut(&Path, &Path) -> std::io::Result<()>,
    ) -> std::io::Result<()> {
        for entry in fs::read_dir(dir)? {
            let entry = entry?;
            // `DirEntry::file_type` does not follow links.
            let kind = entry.file_type()?;
            let path = entry.path();
            if kind.is_dir() {
                walk(root, &path, visit)?;
            } else if kind.is_file() {
                visit(path.strip_prefix(root).expect("below root"), &path)?;
            } else {
                return Err(not_regular(&path));
            }
        }
        Ok(())
    }
    if !fs::symlink_metadata(root)?.is_dir() {
        return Err(not_regular(root));
    }
    walk(root, root, visit)
}

/// Recreate the regular-file tree `from` at `to`.
fn place_tree(from: &Path, to: &Path, placement: Placement) -> std::io::Result<()> {
    fs::create_dir_all(to)?;
    walk_regular(from, &mut |rel, source| {
        let target = to.join(rel);
        if let Some(parent) = target.parent() {
            fs::create_dir_all(parent)?;
        }
        if placement == Placement::Link && fs::hard_link(source, &target).is_ok() {
            return Ok(());
        }
        fs::copy(source, &target).map(|_| ())
    })
}

fn copy_tree(from: &Path, to: &Path) -> std::io::Result<()> {
    place_tree(from, to, Placement::Copy)
}

// A released CLI can send a SpacePress envelope containing the TypedPress layout.
// Adapt only paths and import/export specifiers. Keep arbitrary application strings intact.
fn current_source_path(path: &str) -> String {
    match path {
        "typedpress.config.ts" => SPACEPRESS_CONFIG_FILE.into(),
        "tp" => "sp".into(),
        _ => path
            .strip_prefix("tp/")
            .map_or_else(|| path.into(), |rest| format!("sp/{rest}")),
    }
}

// Rewrite only components reached at the bundle root. A nested tp/ is app-owned.
fn current_relative_import(path: &str, name: &str) -> String {
    let mut depth = path.matches('/').count() as isize;
    let mut components: Vec<_> = name.split('/').collect();
    let last = components.len() - 1;
    for (index, part) in components.iter_mut().enumerate() {
        match *part {
            "." | "" => continue,
            ".." => depth -= 1,
            _ => {
                if depth == 0 {
                    *part = match *part {
                        "tp" => "sp",
                        "typedpress.config" if index == last => "spacepress.config",
                        "typedpress.config.ts" if index == last => SPACEPRESS_CONFIG_FILE,
                        other => other,
                    };
                }
                depth += 1;
            }
        }
    }
    components.join("/")
}

const LEGACY_SERVER_EXPORTS: &[&str] = &["db", "HttpError"];
const LEGACY_REACT_CORE_HOOKS: &[&str] = &["useState", "useEffect", "useRef"];
const LEGACY_SPACEPRESS_REACT_HOOKS: &[&str] = &[
    "useMount",
    "useEvent",
    "sharedState",
    "uploadFile",
    "useLive",
    "useMutation",
];

fn is_legacy_root_spacepress_module(name: &str) -> bool {
    matches!(
        name,
        "spacepress" | "typedpress" | "@spacefast/spacepress" | "spacefast/app"
    )
}

fn is_legacy_client_spacepress_module(name: &str) -> bool {
    matches!(
        name,
        "spacepress/client" | "typedpress/client" | "@spacefast/spacepress/client"
    )
}

fn remap_legacy_module_specifier(path: &str, name: &str) -> Option<String> {
    if name == "php/wordpress" {
        Some("spacepress/server/wp".into())
    } else if matches!(name, "typedpress:db" | "@spacefast/spacepress:db") {
        Some("spacepress:db".into())
    } else if name == "@spacefast/spacepress/client" {
        Some("spacepress/client".into())
    } else if name == "typedpress" || name.starts_with("typedpress/") {
        Some(name.replacen("typedpress", "spacepress", 1))
    } else if name.starts_with("./") || name.starts_with("../") {
        let mapped = current_relative_import(path, name);
        (mapped != name).then_some(mapped)
    } else {
        None
    }
}

fn is_valid_js_ident(name: &str) -> bool {
    let mut chars = name.chars();
    let Some(first) = chars.next() else {
        return false;
    };
    (first.is_ascii_alphabetic() || first == '_' || first == '$')
        && chars.all(|c| c.is_ascii_alphanumeric() || c == '_' || c == '$')
}

fn relative_generated_api_import(path: &str, layout: &compiler::layout::Layout) -> String {
    let normalized = path.replace('\\', "/");
    let canonical = current_source_path(&normalized);
    let target = layout.rel("_generated/api");
    let from_dir: Vec<&str> = match canonical.rsplit_once('/') {
        Some((parent, _)) => parent
            .split('/')
            .filter(|part| !part.is_empty() && *part != ".")
            .collect(),
        None => Vec::new(),
    };
    let target_parts: Vec<&str> = target
        .split('/')
        .filter(|part| !part.is_empty() && *part != ".")
        .collect();
    let common = from_dir
        .iter()
        .zip(target_parts.iter())
        .take_while(|(left, right)| left == right)
        .count();
    let up = from_dir.len() - common;
    let tail = target_parts[common..].join("/");
    if up == 0 {
        format!("./{tail}")
    } else {
        format!("{}{tail}", "../".repeat(up))
    }
}

struct LegacyUseLiveFinder<'a> {
    source: &'a str,
    use_live_locals: &'a BTreeSet<String>,
    edits: Vec<(usize, usize, String)>,
}

impl<'a> Visit<'a> for LegacyUseLiveFinder<'_> {
    fn visit_call_expression(&mut self, call: &CallExpression<'a>) {
        if let Expression::Identifier(ident) = &call.callee {
            if self.use_live_locals.contains(ident.name.as_str()) {
                if let Some(Argument::StringLiteral(kind_lit)) = call.arguments.first() {
                    let kind = kind_lit.value.as_str();
                    if is_valid_js_ident(kind)
                        && (1..=3).contains(&call.arguments.len())
                        && call
                            .arguments
                            .iter()
                            .all(|arg| !matches!(arg, Argument::SpreadElement(_)))
                    {
                        let local = ident.name.as_str();
                        let replacement = match call.arguments.as_slice() {
                            [_] => format!("{local}(__sp_legacy_api.{kind}.list())"),
                            [_, query] => {
                                let q = self
                                    .source
                                    .get(query.span().start as usize..query.span().end as usize)
                                    .unwrap_or("{}");
                                format!("{local}(__sp_legacy_api.{kind}.list({q}))")
                            }
                            [_, query, opts] => {
                                let q = self
                                    .source
                                    .get(query.span().start as usize..query.span().end as usize)
                                    .unwrap_or("{}");
                                let o = self
                                    .source
                                    .get(opts.span().start as usize..opts.span().end as usize)
                                    .unwrap_or("{}");
                                format!("{local}(__sp_legacy_api.{kind}.list({q}), {o})")
                            }
                            _ => unreachable!(),
                        };
                        self.edits.push((
                            call.span.start as usize,
                            call.span.end as usize,
                            replacement,
                        ));
                        return;
                    }
                }
            }
        }
        walk::walk_call_expression(self, call);
    }
}

fn bundle_layout(bundle: &compiler::bundle::SourceBundle) -> compiler::layout::Layout {
    bundle
        .files
        .get(SPACEPRESS_CONFIG_FILE)
        .or_else(|| bundle.files.get("typedpress.config.ts"))
        .and_then(|source| {
            compiler::layout::Layout::from_config_source(Path::new(SPACEPRESS_CONFIG_FILE), source)
                .ok()
        })
        .unwrap_or_default()
}

fn current_source_text(path: &str, mut text: String, layout: &compiler::layout::Layout) -> String {
    let Ok(kind) = SourceType::from_path(path) else {
        return text;
    };
    let allocator = Allocator::default();
    let parsed = Parser::new(&allocator, &text, kind).parse();
    let mut edits: Vec<(usize, usize, String)> = Vec::new();
    let mut handled_specifier_spans: BTreeSet<(usize, usize)> = BTreeSet::new();
    let mut use_live_locals: BTreeSet<String> = BTreeSet::new();

    // Previously released CLIs and existing apps may import server runtime symbols
    // (`db`, `HttpError`) from the root `spacepress` module, or React/Interactivity
    // hooks from `spacepress/client`. Rewrite those imports (and legacy string-first-arg
    // `useLive("kind", ...)` calls) so existing apps keep compiling without forcing
    // an immediate rewrite.
    for stmt in &parsed.program.body {
        let Statement::ImportDeclaration(import) = stmt else {
            continue;
        };
        let spec = import.source.value.as_str();
        let Some(specifiers) = &import.specifiers else {
            continue;
        };
        if import.import_kind != ImportOrExportKind::Type
            && (is_legacy_client_spacepress_module(spec)
                || matches!(spec, "spacepress/react" | "@spacefast/client/react"))
        {
            for item in specifiers {
                if let ImportDeclarationSpecifier::ImportSpecifier(named) = item {
                    if named.import_kind != ImportOrExportKind::Type
                        && named.imported.name().as_str() == "useLive"
                    {
                        use_live_locals.insert(named.local.name.to_string());
                    }
                }
            }
        }
        let type_kw = if import.import_kind == ImportOrExportKind::Type {
            "type "
        } else {
            ""
        };
        if is_legacy_root_spacepress_module(spec) {
            let mut root_specs = Vec::new();
            let mut server_specs = Vec::new();
            let mut can_split = true;
            for item in specifiers {
                match item {
                    ImportDeclarationSpecifier::ImportSpecifier(named) => {
                        let slice = text
                            .get(named.span.start as usize..named.span.end as usize)
                            .unwrap_or_default()
                            .to_owned();
                        if LEGACY_SERVER_EXPORTS.contains(&named.imported.name().as_str()) {
                            server_specs.push(slice);
                        } else {
                            root_specs.push(slice);
                        }
                    }
                    _ => {
                        can_split = false;
                        break;
                    }
                }
            }
            if !can_split || server_specs.is_empty() {
                continue;
            }
            let replacement = if root_specs.is_empty() {
                format!(
                    "import {type_kw}{{ {} }} from \"spacepress/server\";",
                    server_specs.join(", ")
                )
            } else {
                format!(
                    "import {type_kw}{{ {} }} from \"spacepress\";\nimport {type_kw}{{ {} }} from \"spacepress/server\";",
                    root_specs.join(", "),
                    server_specs.join(", ")
                )
            };
            handled_specifier_spans.insert((
                import.source.span.start as usize,
                import.source.span.end as usize,
            ));
            edits.push((
                import.span.start as usize,
                import.span.end as usize,
                replacement,
            ));
        } else if is_legacy_client_spacepress_module(spec) {
            let mut react_specs = Vec::new();
            let mut sp_react_specs = Vec::new();
            let mut client_specs = Vec::new();
            let mut can_split = true;
            for item in specifiers {
                match item {
                    ImportDeclarationSpecifier::ImportSpecifier(named) => {
                        let slice = text
                            .get(named.span.start as usize..named.span.end as usize)
                            .unwrap_or_default()
                            .to_owned();
                        let name = named.imported.name().as_str();
                        if LEGACY_REACT_CORE_HOOKS.contains(&name) {
                            react_specs.push(slice);
                        } else if LEGACY_SPACEPRESS_REACT_HOOKS.contains(&name) {
                            sp_react_specs.push(slice);
                        } else {
                            client_specs.push(slice);
                        }
                    }
                    _ => {
                        can_split = false;
                        break;
                    }
                }
            }
            if !can_split || (react_specs.is_empty() && sp_react_specs.is_empty()) {
                continue;
            }
            let mut parts = Vec::new();
            if !react_specs.is_empty() {
                parts.push(format!(
                    "import {type_kw}{{ {} }} from \"react\";",
                    react_specs.join(", ")
                ));
            }
            if !sp_react_specs.is_empty() {
                parts.push(format!(
                    "import {type_kw}{{ {} }} from \"spacepress/react\";",
                    sp_react_specs.join(", ")
                ));
            }
            if !client_specs.is_empty() {
                parts.push(format!(
                    "import {type_kw}{{ {} }} from \"spacepress/client\";",
                    client_specs.join(", ")
                ));
            }
            handled_specifier_spans.insert((
                import.source.span.start as usize,
                import.source.span.end as usize,
            ));
            edits.push((
                import.span.start as usize,
                import.span.end as usize,
                parts.join("\n"),
            ));
        }
    }

    for (specifier, requests) in &parsed.module_record.requested_modules {
        let Some(replacement) = remap_legacy_module_specifier(path, specifier.as_str()) else {
            continue;
        };
        for request in requests {
            if handled_specifier_spans
                .contains(&(request.span.start as usize, request.span.end as usize))
            {
                continue;
            }
            edits.push((
                request.span.start as usize + 1,
                request.span.end as usize - 1,
                replacement.clone(),
            ));
        }
    }

    let is_use_client = parsed
        .program
        .directives
        .iter()
        .any(|d| d.expression.value.as_str() == "use client");
    if is_use_client && !use_live_locals.is_empty() {
        let mut finder = LegacyUseLiveFinder {
            source: &text,
            use_live_locals: &use_live_locals,
            edits: Vec::new(),
        };
        finder.visit_program(&parsed.program);
        if !finder.edits.is_empty() {
            let insert_at = parsed
                .program
                .directives
                .last()
                .map_or(0, |d| d.span.end as usize);
            let rel_api = relative_generated_api_import(path, layout);
            edits.push((
                insert_at,
                insert_at,
                format!("\nimport {{ api as __sp_legacy_api }} from \"{rel_api}\";"),
            ));
            edits.extend(finder.edits);
        }
    }

    edits.sort_by_key(|edit| (edit.0, edit.1));
    for (start, end, replacement) in edits.into_iter().rev() {
        text.replace_range(start..end, &replacement);
    }
    text
}

fn bundle_needs_adaptation(bundle: &compiler::bundle::SourceBundle) -> bool {
    let layout = bundle_layout(bundle);
    bundle.files.iter().any(|(path, text)| {
        path == "typedpress.config.ts"
            || path.starts_with("tp/")
            || current_source_text(path, text.clone(), &layout) != *text
    })
}

fn prepare_captured_spacepress_sources(source_dir: &Path, compat_dir: &Path) -> Result<PathBuf> {
    let failure = |e: std::io::Error| invalid_error("spacepress_build_io", e.to_string());
    let manifest_bytes = fs::read(source_dir.join("manifest.json")).map_err(failure)?;
    let mut manifest: Value = serde_json::from_slice(&manifest_bytes)
        .map_err(|e| invalid_error("spacepress_source_layout", e.to_string()))?;
    if !matches!(
        manifest.get("format").and_then(Value::as_str),
        Some(SPACEPRESS_SOURCE_FORMAT | "typedpress.source-bundle.v1")
    ) {
        return invalid(
            "spacepress_source_layout",
            "SpacePress source bundle must declare format spacepress.source-bundle.v1.",
        );
    }

    let app_raw = fs::read(source_dir.join("app.spacepress.json")).map_err(failure)?;
    let parse = |bytes: &[u8]| {
        serde_json::from_slice::<compiler::bundle::SourceBundle>(bytes)
            .map_err(|e| invalid_error("spacepress_source_layout", e.to_string()))
    };
    let app = parse(&app_raw)?;
    if manifest["format"] == SPACEPRESS_SOURCE_FORMAT && !bundle_needs_adaptation(&app) {
        return Ok(source_dir.to_owned());
    }
    let vendor_raw = fs::read(source_dir.join("vendor.spacepress.json")).map_err(failure)?;
    if manifest.get("app_sha256").and_then(Value::as_str) != Some(sha256(&app_raw).as_str())
        || manifest.get("vendor_sha256").and_then(Value::as_str)
            != Some(sha256(&vendor_raw).as_str())
    {
        return invalid("spacepress_compile_failed", "source bundle hash mismatch");
    }

    fn rename_map<T>(
        entries: BTreeMap<String, T>,
        adapt: impl Fn(&str, T) -> T,
    ) -> Result<BTreeMap<String, T>> {
        let mut renamed = BTreeMap::new();
        for (path, value) in entries {
            if renamed
                .insert(current_source_path(&path), adapt(&path, value))
                .is_some()
            {
                return invalid(
                    "spacepress_source_layout",
                    "Source bundle mixes old and new names.",
                );
            }
        }
        Ok(renamed)
    }
    let app_layout = bundle_layout(&app);
    let adapt_bundle = |mut bundle: compiler::bundle::SourceBundle| -> Result<Vec<u8>> {
        // CSS @import and url() are resolved by the compiler. Preserve the old lookup names
        // while keeping one copy of each file at its new canonical path.
        let aliases: BTreeMap<_, _> = bundle
            .files
            .keys()
            .chain(bundle.binary.keys())
            .chain(bundle.canonical.keys())
            .filter(|path| path.starts_with("tp/"))
            .map(|path| {
                let target = bundle.canonical.get(path).unwrap_or(path);
                (path.clone(), current_source_path(target))
            })
            .collect();
        if let Some(text) = bundle.files.get_mut("tp/_generated/frontend-styles.json") {
            let invalid_styles = |e: serde_json::Error| {
                invalid_error(
                    "spacepress_source_layout",
                    format!("Invalid frontend styles manifest: {e}"),
                )
            };
            let mut manifest: Value = serde_json::from_str(text).map_err(invalid_styles)?;
            if let Some(styles) = manifest.get_mut("styles") {
                let entries: BTreeMap<String, String> =
                    serde_json::from_value(styles.take()).map_err(invalid_styles)?;
                *styles = serde_json::to_value(rename_map(entries, |_, url| url)?)
                    .map_err(invalid_styles)?;
            }
            *text = serde_json::to_string(&manifest).map_err(invalid_styles)?;
        }
        bundle.files = rename_map(bundle.files, |path, text| {
            current_source_text(path, text, &app_layout)
        })?;
        bundle.binary = rename_map(bundle.binary, |_, bytes| bytes)?;
        bundle.canonical = rename_map(bundle.canonical, |_, path| current_source_path(&path))?;
        if !aliases.is_empty() {
            bundle.canonical.extend(aliases);
            // The compiler resolves evaluated sync globs against their original source root.
            bundle.canonical.insert("tp".into(), "sp".into());
        }
        serde_json::to_vec(&bundle)
            .map_err(|e| invalid_error("spacepress_source_layout", e.to_string()))
    };
    let app_adapted = adapt_bundle(app)?;
    let vendor_adapted = adapt_bundle(parse(&vendor_raw)?)?;
    fs::create_dir_all(compat_dir).map_err(failure)?;
    manifest["format"] = Value::String(SPACEPRESS_SOURCE_FORMAT.into());
    manifest["app_sha256"] = Value::String(sha256(&app_adapted));
    manifest["vendor_sha256"] = Value::String(sha256(&vendor_adapted));

    fs::write(compat_dir.join(compiler::bundle::APP_FILE), app_adapted).map_err(failure)?;
    fs::write(
        compat_dir.join(compiler::bundle::VENDOR_FILE),
        vendor_adapted,
    )
    .map_err(failure)?;
    fs::write(
        compat_dir.join("manifest.json"),
        serde_json::to_vec(&manifest).unwrap(),
    )
    .map_err(failure)?;
    Ok(compat_dir.to_path_buf())
}

/// Reads the exact set of project paths captured in `app` and `vendor` bundles so
/// raw SpacePress compiles keep only SpacePress source inputs private and leave
/// built frontend assets (`index.html`, `_astro/*`, `assets/*`, etc.) public.
fn captured_source_paths(sources_dir: &Path) -> BTreeSet<String> {
    let mut paths = BTreeSet::new();
    for file in [compiler::bundle::APP_FILE, compiler::bundle::VENDOR_FILE] {
        let Ok(bytes) = fs::read(sources_dir.join(file)) else {
            continue;
        };
        let Ok(bundle) = serde_json::from_slice::<compiler::bundle::SourceBundle>(&bytes) else {
            continue;
        };
        for path in bundle
            .files
            .keys()
            .chain(bundle.binary.keys())
            .chain(bundle.canonical.keys())
            .chain(bundle.canonical.values())
        {
            paths.insert(path.clone());
        }
    }
    paths
}

pub(crate) fn compile(
    input: &SiteFinalizeInput,
    private: &Path,
    stage: &Path,
    files: &mut BTreeMap<String, FileMeta>,
) -> Result<Option<Compiled>> {
    for path in files.keys() {
        let lower = path.to_ascii_lowercase();
        if lower == ".zero-compiled" || lower.starts_with(".zero-compiled/") {
            return invalid(
                "zero_v2_output_uploaded",
                "The compiled SpacePress/Zero directory is reserved for the engine.",
            );
        }
        if lower == ".spacepress-compiled" || lower.starts_with(".spacepress-compiled/") {
            return invalid(
                "spacepress_reserved_output",
                "The compiled SpacePress directory is reserved for the engine.",
            );
        }
    }

    let has_spacepress_captured = files
        .keys()
        .any(|p| p.starts_with(SPACEPRESS_SOURCE_PREFIX));
    let has_spacepress_raw = files.contains_key(SPACEPRESS_CONFIG_FILE);
    let has_legacy_zero = files.keys().any(|p| is_legacy_zero_path(p));

    let inline_app_source = if !has_spacepress_captured
        && !has_spacepress_raw
        && !has_legacy_zero
        && files.contains_key(CONFIG_TYPESCRIPT_FILE)
    {
        crate::finalize::read_bounded(
            &stage.join("files").join(CONFIG_TYPESCRIPT_FILE),
            crate::protocol::CONFIG_FILE_MAX_BYTES,
        )
        .ok()
        .and_then(|bytes| String::from_utf8(bytes).ok())
        .and_then(|source| extract_inline_app_config(&source))
    } else {
        None
    };

    if (has_spacepress_captured || has_spacepress_raw) && has_legacy_zero {
        return invalid(
            "spacepress_mixed_sources",
            "Publish one framework's source at a time. Remove legacy zero.config.ts/.zero-source/ when publishing SpacePress.",
        );
    }

    if has_spacepress_captured && has_spacepress_raw {
        return invalid(
            "spacepress_mixed_sources",
            "Publish either the SpacePress project (spacepress.config.ts) or its captured bundle (.spacepress-source/). If retention carried forward spacepress.config.ts, use retention none or a list that excludes it.",
        );
    }

    let kind = if has_spacepress_captured {
        AppKind::Captured
    } else if has_spacepress_raw {
        AppKind::Raw
    } else if inline_app_source.is_some() {
        AppKind::InlineConfig
    } else if has_legacy_zero {
        return zero_v2::compile(input, private, stage, files);
    } else {
        return Ok(None);
    };

    for path in files.keys() {
        let lower = path.to_ascii_lowercase();
        if lower.ends_with(".php") {
            return invalid(
                "spacepress_reserved_output",
                "SpacePress accepts source only; uploaded PHP is reserved for the host.",
            );
        }
        if path.starts_with(SPACEPRESS_SOURCE_PREFIX)
            && !matches!(
                path.as_str(),
                SPACEPRESS_APP_BUNDLE | SPACEPRESS_VENDOR_BUNDLE | SPACEPRESS_MANIFEST
            )
        {
            return invalid(
                "spacepress_source_layout",
                "SpacePress requires an app bundle, a vendor bundle and a manifest.",
            );
        }
    }

    let failure = |e: std::io::Error| invalid_error("spacepress_build_io", e.to_string());
    let output = stage.join(".zero-compiled");
    let store = output.join("store");
    fs::create_dir_all(&store).map_err(failure)?;

    let previous_build = input
        .body
        .get("spacepress_previous")
        .or_else(|| input.body.get("zero_v2_previous"))
        .and_then(Value::as_str)
        .map(|previous| seed_baseline(private, &input.space_id, previous, &store))
        .transpose()?;

    ensure_spacepress_runtime_dir(private)?;
    let work = SourceWork::new(stage);
    let compile_result = compiler_sources(kind, &work, &stage.join("files"), inline_app_source)
        .and_then(|sources_dir| {
            let assets = work.compiler_assets(kind, &stage.join("files"))?;
            let build = compiler::host::compile_to_store(
                &sources_dir,
                &store,
                &assets,
                previous_build.as_deref(),
            )
            .map_err(|e| invalid_error("spacepress_compile_failed", format_compile_diag(&e)))?;
            let captured_paths = matches!(kind, AppKind::Raw | AppKind::InlineConfig)
                .then(|| captured_source_paths(&sources_dir));
            Ok((build, captured_paths))
        });
    // Clean up temporary capture/compat directories so nothing extraneous lands in stage.
    work.remove();
    let (build, captured_paths) = compile_result?;

    let manifest = hosted_manifest(&store, build)?;
    fs::write(
        output.join("manifest.json"),
        serde_json::to_vec(&manifest).unwrap(),
    )
    .map_err(failure)?;
    let app = store
        .join("app")
        .join(manifest["appHash"].as_str().unwrap_or_default());
    if app.join("client").is_dir() {
        place_tree(&app.join("client"), &output.join("client"), Placement::Link)
            .map_err(failure)?;
    }

    let private_paths = match kind {
        AppKind::Captured => {
            // Only the captured `.spacepress-source/` bundle is private; built
            // frontend output (`index.html`, `_astro/*`, `assets/*`, etc.) and
            // Cloudflare Functions stay public/finalized normally side-by-side.
            files
                .keys()
                .filter(|p| p.starts_with(SPACEPRESS_SOURCE_PREFIX))
                .cloned()
                .collect()
        }
        AppKind::Raw | AppKind::InlineConfig => {
            // Promote any `public/*` assets to the root without hiding built
            // frontend output already sitting beside the SpacePress config.
            promote_public_assets(stage, files)?;
            let captured = captured_paths.unwrap_or_default();
            let mut private_paths = BTreeSet::new();
            for path in files.keys() {
                if path == SPACEPRESS_CONFIG_FILE
                    || path == CONFIG_TYPESCRIPT_FILE
                    || path.starts_with(SPACEPRESS_SOURCE_PREFIX)
                    || path.starts_with("public/")
                    || path.starts_with("sp/")
                    || path.starts_with("tp/")
                    || captured.contains(path)
                {
                    private_paths.insert(path.clone());
                }
            }
            private_paths
        }
    };

    Ok(Some(Compiled {
        manifest,
        private_paths,
    }))
}

/// Scratch directories the compiler's source capture and pre-rename shims write under a stage.
struct SourceWork {
    capture: PathBuf,
    compat_project: PathBuf,
    compat_sources: PathBuf,
}

impl SourceWork {
    fn new(stage: &Path) -> Self {
        Self {
            capture: stage.join(".spacepress-capture"),
            compat_project: stage.join(".spacepress-compat-project"),
            compat_sources: stage.join(".spacepress-compat-sources"),
        }
    }

    // A captured CLI upload serves public files from the version root. Present its built
    // styles at the project-relative paths the compiler expects, without editing the catalog.
    fn compiler_assets(&self, kind: AppKind, files: &Path) -> Result<PathBuf> {
        if kind != AppKind::Captured || !STYLE_DIRS.iter().any(|dir| files.join(dir).is_dir()) {
            return Ok(files.to_owned());
        }
        let public = self.compat_project.join("public");
        if files.join("public").is_dir() {
            copy_tree(&files.join("public"), &public).map_err(io_failure)?;
        }
        for dir in STYLE_DIRS {
            let source = files.join(dir);
            if !source.is_dir() {
                continue;
            }
            let target = public.join(dir);
            fs::create_dir_all(&target).map_err(io_failure)?;
            for entry in fs::read_dir(source).map_err(io_failure)? {
                let entry = entry.map_err(io_failure)?;
                if entry.file_type().map_err(io_failure)?.is_file()
                    && entry.path().extension().is_some_and(|ext| ext == "css")
                {
                    fs::copy(entry.path(), target.join(entry.file_name())).map_err(io_failure)?;
                }
            }
        }
        Ok(self.compat_project.clone())
    }

    fn remove(&self) {
        for dir in [&self.capture, &self.compat_project, &self.compat_sources] {
            if dir.exists() {
                let _ = fs::remove_dir_all(dir);
            }
        }
    }
}

/// The source bundle directory the compiler reads for an app of `kind` whose files sit in
/// `files_root`: the captured bundle, or one captured now from the raw or inline project.
fn compiler_sources(
    kind: AppKind,
    work: &SourceWork,
    files_root: &Path,
    inline_app_source: Option<String>,
) -> Result<PathBuf> {
    let failure = |e: std::io::Error| invalid_error("spacepress_build_io", e.to_string());
    if !matches!(kind, AppKind::Captured) && files_root.join("tp").is_dir() {
        return invalid(
            "spacepress_source_layout",
            "Upgrade the project's tp/ directory to sp/ before publishing raw source.",
        );
    }
    match kind {
        AppKind::Captured => prepare_captured_spacepress_sources(
            &files_root.join(SPACEPRESS_SOURCE_DIR),
            &work.compat_sources,
        ),
        AppKind::Raw => {
            compiler::host::sources(files_root, &work.capture).map_err(map_capture_error)?;
            prepare_captured_spacepress_sources(&work.capture, &work.compat_sources)
        }
        AppKind::InlineConfig => {
            let synthesized = inline_app_source.ok_or_else(|| {
                invalid_error(
                    "spacepress_source_layout",
                    "spacefast.config.ts declares no SpacePress app.",
                )
            })?;
            copy_tree(files_root, &work.compat_project).map_err(failure)?;
            fs::write(
                work.compat_project.join(SPACEPRESS_CONFIG_FILE),
                synthesized,
            )
            .map_err(failure)?;
            compiler::host::sources(&work.compat_project, &work.capture)
                .map_err(map_capture_error)?;
            prepare_captured_spacepress_sources(&work.capture, &work.compat_sources)
        }
    }
}

fn io_failure(e: std::io::Error) -> crate::finalize::FinalizeError {
    invalid_error("spacepress_build_io", e.to_string())
}

/// Place the baseline version's build manifest and app tree into `store`, and return its build ID.
/// Only trusted host-produced snapshot and migration metadata form the baseline.
fn seed_baseline(private: &Path, space_id: &str, previous: &str, store: &Path) -> Result<String> {
    validate_id(previous, "zero_v2_previous")?;
    let old = private
        .join("spaces")
        .join(space_id)
        .join("versions")
        .join(previous)
        .join(".zero-compiled");
    let manifest: Value =
        serde_json::from_slice(&fs::read(old.join("manifest.json")).map_err(io_failure)?)
            .map_err(|e| invalid_error("spacepress_baseline_invalid", e.to_string()))?;
    let build = manifest
        .get("build")
        .and_then(Value::as_str)
        .filter(|s| compiler::store::valid_id(s))
        .ok_or_else(|| {
            invalid_error(
                "spacepress_migration_required",
                "Use a fresh Space; this baseline is not a SpacePress build.",
            )
        })?;
    let old_store = old.join("store");
    let build_file = format!("build/{build}.json");
    let bytes = fs::read(old_store.join(&build_file)).map_err(io_failure)?;
    let baseline: compiler::host::BuildManifest = serde_json::from_slice(&bytes)
        .map_err(|e| invalid_error("spacepress_baseline_invalid", e.to_string()))?;
    if !compiler::store::valid_id(&baseline.app) {
        return invalid("spacepress_baseline_invalid", "Invalid baseline app hash.");
    }
    // Store entries are content-addressed and never edited, so one already in
    // place is these bytes. Each is staged under `.tmp/` and renamed in whole,
    // so an interrupted copy never leaves a partial entry under its real name.
    let staging = store.join(".tmp");
    fs::create_dir_all(&staging).map_err(io_failure)?;
    fs::create_dir_all(store.join("build")).map_err(io_failure)?;
    fs::create_dir_all(store.join("app")).map_err(io_failure)?;
    let unique = format!("{}-{}", std::process::id(), build);
    if !store.join(&build_file).is_file() {
        let staged = staging.join(format!("build-{unique}.json"));
        fs::write(&staged, bytes).map_err(io_failure)?;
        fs::rename(&staged, store.join(&build_file)).map_err(io_failure)?;
    }
    let app = store.join("app").join(&baseline.app);
    if !app.is_dir() {
        let staged = staging.join(format!("app-{unique}"));
        if staged.exists() {
            fs::remove_dir_all(&staged).map_err(io_failure)?;
        }
        // The previous version's entry is immutable, so its bytes are linked, not copied.
        place_tree(
            &old_store.join("app").join(&baseline.app),
            &staged,
            Placement::Link,
        )
        .map_err(io_failure)?;
        if let Err(error) = fs::rename(&staged, &app) {
            // Another promote placed the same entry first: those are these bytes.
            let _ = fs::remove_dir_all(&staged);
            if !app.is_dir() {
                return Err(io_failure(error));
            }
        }
    }
    Ok(build.to_owned())
}

/// The version's `.zero-compiled/manifest.json` for a build in its store.
fn hosted_manifest(store: &Path, build: compiler::host::StoredBuild) -> Result<Value> {
    let app = store.join("app").join(&build.app_hash);
    let mut manifest: Value =
        serde_json::from_slice(&fs::read(app.join("manifest.json")).map_err(io_failure)?)
            .map_err(|e| invalid_error("spacepress_manifest_invalid", e.to_string()))?;
    if manifest["hostContract"] != compiler::host_contract::HOST_CONTRACT {
        return invalid(
            "spacepress_host_contract",
            "Unsupported SpacePress host contract.",
        );
    }
    let pin = compiler_source_pin();
    manifest["format"] = SPACEPRESS_HOSTED_FORMAT.into();
    manifest["compilerRevision"] = pin["revision"].clone();
    manifest["summary"]["clientPath"] = "/__zero/client.js".into();
    manifest["summary"]["actionPathPrefix"] = SPACEPRESS_ACTION_PREFIX.into();
    manifest["build"] = build.build_id.into();
    manifest["runtimeRevision"] = build.runtime_revision.into();
    manifest["appHash"] = build.app_hash.into();
    Ok(manifest)
}

/// A recompile may change only which build a version names. A different runtime or compiler
/// revision, page, route or generated client would put code its preview never ran on production.
fn without_build_identity(manifest: &Value) -> Value {
    let mut manifest = manifest.clone();
    if let Some(object) = manifest.as_object_mut() {
        for key in ["build", "appHash"] {
            object.remove(key);
        }
    }
    manifest
}

fn tree(root: &Path) -> std::io::Result<BTreeMap<String, Vec<u8>>> {
    let mut out = BTreeMap::new();
    if root.is_dir() {
        walk_regular(root, &mut |rel, path| {
            out.insert(rel.to_string_lossy().into_owned(), fs::read(path)?);
            Ok(())
        })?;
    }
    Ok(out)
}

fn not_spacepress<T>() -> Result<T> {
    invalid(
        "spacepress_recompile_not_spacepress",
        "This version is not a SpacePress build.",
    )
}

/// Compile a finalized SpacePress version's migrations again, against `baseline` (the version
/// currently initialized on the Space's WordPress; `None` when none is).
///
/// The compile reads the version's own committed sources from the Space's CAS: the captured
/// `.spacepress-source/` bundle, or the raw or inline project it captures again, and `public/`.
/// It writes the new build, app tree and baseline entries into the version's store beside the old
/// ones, and points the version's manifest at the new build. Nothing it writes replaces a store
/// entry, so a preview that seeded the old build keeps loading it. A recompile that would change
/// anything the version serves besides its build (pages, routes, generated client, compiler or
/// runtime revision) is refused: the version has to be published again.
///
/// The caller holds the Space's Zero v2 lock.
pub fn recompile(
    private: &Path,
    space_id: &str,
    version_id: &str,
    baseline: Option<&str>,
) -> Result<Value> {
    validate_id(space_id, "space_id")?;
    validate_id(version_id, "version_id")?;
    let versions = private.join("spaces").join(space_id).join("versions");
    let version = versions.join(version_id);
    let compiled = version.join(".zero-compiled");
    let manifest_path = compiled.join("manifest.json");
    let current: Value = match fs::read(&manifest_path) {
        Ok(bytes) => serde_json::from_slice(&bytes)
            .map_err(|e| invalid_error("spacepress_manifest_invalid", e.to_string()))?,
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => return not_spacepress(),
        Err(e) => return Err(io_failure(e)),
    };
    if current["format"] != SPACEPRESS_HOSTED_FORMAT {
        return not_spacepress();
    }
    let catalog = read_version_catalog(&version)?.ok_or_else(|| {
        invalid_error(
            "spacepress_recompile_no_catalog",
            "This version has no file catalog.",
        )
    })?;
    let stage = versions.join(format!(".{version_id}.spacepress-recompile"));
    remove_any(&stage)?;
    let result = (|| {
        let files = stage.join("files");
        create_dir_all(&files)?;
        // Compile inputs only: private sources, and the public/ tree the compile reads assets from.
        let blobs = blob_root(private, space_id);
        for (path, entry) in &catalog.paths {
            if entry.public && !path.starts_with("public/") && !published_stylesheet(path) {
                continue;
            }
            validate_relative_path(path)?;
            let target = files.join(path);
            create_dir_all(target.parent().unwrap())?;
            fs::copy(blob_path(&blobs, &entry.source.sha256), &target).map_err(io_failure)?;
        }
        let inline_app_source = fs::read_to_string(files.join(CONFIG_TYPESCRIPT_FILE))
            .ok()
            .and_then(|source| extract_inline_app_config(&source));
        let kind = if catalog
            .paths
            .keys()
            .any(|path| path.starts_with(SPACEPRESS_SOURCE_PREFIX))
        {
            AppKind::Captured
        } else if catalog.paths.contains_key(SPACEPRESS_CONFIG_FILE) {
            AppKind::Raw
        } else if inline_app_source.is_some() {
            AppKind::InlineConfig
        } else {
            return not_spacepress();
        };
        ensure_spacepress_runtime_dir(private)?;
        let work = SourceWork::new(&stage);
        let sources = compiler_sources(kind, &work, &files, inline_app_source)?;
        let assets = work.compiler_assets(kind, &files)?;
        let store = compiled.join("store");
        let previous = baseline
            .map(|previous| seed_baseline(private, space_id, previous, &store))
            .transpose()?;
        let build =
            compiler::host::compile_to_store(&sources, &store, &assets, previous.as_deref())
                .map_err(|e| invalid_error("spacepress_compile_failed", format_compile_diag(&e)))?;
        let client =
            tree(&store.join("app").join(&build.app_hash).join("client")).map_err(io_failure)?;
        let manifest = hosted_manifest(&store, build)?;
        if without_build_identity(&manifest) != without_build_identity(&current)
            || client != tree(&compiled.join("client")).map_err(io_failure)?
        {
            return invalid(
                "spacepress_recompile_changed",
                "Compiling this version again would change what it serves. Publish it again to promote it.",
            );
        }
        if manifest != current {
            write_bytes_in_place(&manifest_path, &serde_json::to_vec(&manifest).unwrap())?;
        }
        Ok(manifest)
    })();
    remove_any(&stage)?;
    result
}

fn format_compile_diag(error: &compiler::diag::Diag) -> String {
    let location = compiler::diag::site(error.span);
    if location.is_empty() || error.message.starts_with(&location) {
        error.message.clone()
    } else {
        format!("{location}: {}", error.message)
    }
}

fn map_capture_error(error: compiler::diag::Diag) -> crate::finalize::FinalizeError {
    let code = if error.code == compiler::diag::Code::SourceNeedsLocalCapture {
        "spacepress_source_needs_local_capture"
    } else {
        "spacepress_capture_failed"
    };
    invalid_error(code, error.message)
}

fn promote_public_assets(stage: &Path, files: &mut BTreeMap<String, FileMeta>) -> Result<()> {
    let layout_code = "spacepress_public_collision";
    let io_code = "spacepress_build_io";
    let assets: Vec<_> = files
        .iter()
        .filter_map(|(path, meta)| {
            path.strip_prefix("public/")
                .map(|name| (name.to_owned(), meta.clone()))
        })
        .collect();
    for (name, meta) in assets {
        if name.starts_with('.')
            || name.starts_with("public/")
            || name.starts_with(".zero-source/")
            || name.starts_with(".zero-compiled/")
            || name.starts_with(SPACEPRESS_SOURCE_PREFIX)
            || name.starts_with(".spacepress-compiled/")
        {
            return invalid(
                layout_code,
                format!("public/{name} collides with a project or reserved path."),
            );
        }
        let target = stage.join("files").join(&name);
        if files.contains_key(&name) || target.exists() {
            // The staged file may be a hardlink into the CAS that earlier
            // versions still serve; unlink before copying so we never mutate CAS bytes.
            if target.exists() {
                fs::remove_file(&target)
                    .map_err(|error| invalid_error(io_code, error.to_string()))?;
            }
            files.remove(&name);
        }
        if let Some(parent) = target.parent() {
            fs::create_dir_all(parent)
                .map_err(|error| invalid_error(io_code, error.to_string()))?;
        }
        fs::copy(stage.join("files/public").join(&name), &target)
            .map_err(|error| invalid_error(io_code, error.to_string()))?;
        files.insert(name, meta);
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::{
        acquire_runtime_used_lock, compiler, current_source_text,
        ensure_spacepress_runtime_dir_inner, extract_inline_app_config,
        materialize_embedded_runtime, prune_stale_runtime_dirs_at, relative_generated_api_import,
        runtime_tree_ready, validate_embedded_runtime_path, MaterializedRuntimeState,
        EMBEDDED_RUNTIME_SHA256, OLD_DIGEST_PRUNE_GRACE, STAGING_PRUNE_GRACE, USED_MARKER_PREFIX,
    };
    use std::collections::HashMap;
    use std::ffi::OsString;
    use std::path::PathBuf;
    use std::time::{Duration, SystemTime};

    #[cfg(unix)]
    use super::{place_tree, tree, Placement};
    #[cfg(unix)]
    use std::{fs, os::unix::fs::MetadataExt};

    #[cfg(unix)]
    #[test]
    fn place_tree_links_immutable_entries_and_copies_scratch() {
        let temp = tempfile::tempdir().unwrap();
        let from = temp.path().join("from");
        fs::create_dir_all(from.join("migrations/0001")).unwrap();
        fs::write(from.join("snapshot.json"), b"{}").unwrap();
        fs::write(from.join("migrations/0001/up.sql"), b"select 1;").unwrap();
        let ino = |path: &std::path::Path| fs::metadata(path).unwrap().ino();

        let linked = temp.path().join("linked");
        place_tree(&from, &linked, Placement::Link).unwrap();
        assert_eq!(
            ino(&linked.join("snapshot.json")),
            ino(&from.join("snapshot.json"))
        );
        assert_eq!(
            ino(&linked.join("migrations/0001/up.sql")),
            ino(&from.join("migrations/0001/up.sql"))
        );

        let copied = temp.path().join("copied");
        place_tree(&from, &copied, Placement::Copy).unwrap();
        assert_ne!(
            ino(&copied.join("snapshot.json")),
            ino(&from.join("snapshot.json"))
        );
        fs::write(copied.join("snapshot.json"), b"edited").unwrap();
        assert_eq!(fs::read(from.join("snapshot.json")).unwrap(), b"{}");
        assert_eq!(tree(&linked).unwrap(), tree(&from).unwrap());
    }

    #[cfg(unix)]
    #[test]
    fn walks_refuse_symlinks_instead_of_following_them() {
        let temp = tempfile::tempdir().unwrap();
        let outside = temp.path().join("outside");
        fs::create_dir_all(&outside).unwrap();
        fs::write(outside.join("secret"), b"host bytes").unwrap();
        for (name, target) in [
            ("file-link", outside.join("secret")),
            ("dir-link", outside.clone()),
        ] {
            let from = temp.path().join(format!("from-{name}"));
            fs::create_dir_all(&from).unwrap();
            fs::write(from.join("ok.txt"), b"ok").unwrap();
            std::os::unix::fs::symlink(&target, from.join(name)).unwrap();
            for placement in [Placement::Copy, Placement::Link] {
                let to = temp
                    .path()
                    .join(format!("to-{name}-{}", placement == Placement::Link));
                let error = place_tree(&from, &to, placement).unwrap_err();
                assert_eq!(error.kind(), std::io::ErrorKind::InvalidData, "{name}");
                assert!(!to.join(name).exists(), "{name} was placed");
                assert!(
                    !to.join(name).join("secret").exists(),
                    "{name} was followed"
                );
            }
            assert_eq!(
                tree(&from).unwrap_err().kind(),
                std::io::ErrorKind::InvalidData
            );
        }
        // A symlinked root is refused too, not walked.
        let root_link = temp.path().join("root-link");
        std::os::unix::fs::symlink(&outside, &root_link).unwrap();
        let error =
            place_tree(&root_link, &temp.path().join("to-root"), Placement::Link).unwrap_err();
        assert_eq!(error.kind(), std::io::ErrorKind::InvalidData);
    }

    #[test]
    fn current_source_text_adapts_legacy_spacepress_imports() {
        let default_layout = compiler::layout::Layout::default();
        let mixed = r#"import { db, f, HttpError, mutation, table } from "spacepress";"#;
        assert_eq!(
            current_source_text("sp/contact.ts", mixed.into(), &default_layout),
            "import { f, mutation, table } from \"spacepress\";\nimport { db, HttpError } from \"spacepress/server\";"
        );

        let server_only = r#"import { db } from "spacepress";"#;
        assert_eq!(
            current_source_text("sp/app/page.tsx", server_only.into(), &default_layout),
            "import { db } from \"spacepress/server\";"
        );

        let wp_import = "import { is_user_logged_in } from \"php/wordpress\";\n";
        assert_eq!(
            current_source_text("sp/app/account/page.tsx", wp_import.into(), &default_layout),
            "import { is_user_logged_in } from \"spacepress/server/wp\";\n"
        );

        let desktop_client = "\"use client\";\nimport { useEvent, useMount, useState } from \"spacepress/client\";\n";
        assert_eq!(
            current_source_text(
                "sp/components/desktop/SignIn.tsx",
                desktop_client.into(),
                &default_layout,
            ),
            "\"use client\";\nimport { useState } from \"react\";\nimport { useEvent, useMount } from \"spacepress/react\";\n"
        );

        let scoped_client = "import { createClient } from \"@spacefast/spacepress/client\";\n";
        assert_eq!(
            current_source_text("sp/lib.ts", scoped_client.into(), &default_layout),
            "import { createClient } from \"spacepress/client\";\n"
        );

        for legacy_db in [
            "import { posts } from \"typedpress:db\";\n",
            "import { posts } from \"@spacefast/spacepress:db\";\n",
        ] {
            assert_eq!(
                current_source_text("sp/app/page.tsx", legacy_db.into(), &default_layout),
                "import { posts } from \"spacepress:db\";\n"
            );
        }

        let legacy_use_live = "\"use client\";\nimport { useLive, useState } from \"spacepress/client\";\nexport function Todos() {\n  const [ready] = useState(true);\n  const a = useLive(\"todos\");\n  const b = useLive<{ id: number }>(\"todos\", { limit: 20 });\n  const c = useLive(\"todos\", { limit: 5 }, { enabled: ready });\n  return <div>{a.data}{b.data}{c.data}</div>;\n}\n";
        assert_eq!(
            current_source_text(
                "sp/components/desktop/Todos.tsx",
                legacy_use_live.into(),
                &default_layout,
            ),
            "\"use client\";\nimport { api as __sp_legacy_api } from \"../../_generated/api\";\nimport { useState } from \"react\";\nimport { useLive } from \"spacepress/react\";\nexport function Todos() {\n  const [ready] = useState(true);\n  const a = useLive(__sp_legacy_api.todos.list());\n  const b = useLive(__sp_legacy_api.todos.list({ limit: 20 }));\n  const c = useLive(__sp_legacy_api.todos.list({ limit: 5 }), { enabled: ready });\n  return <div>{a.data}{b.data}{c.data}</div>;\n}\n"
        );

        let root_layout = compiler::layout::Layout::new(".").unwrap();
        assert_eq!(
            current_source_text(
                "components/desktop/Todos.tsx",
                legacy_use_live.into(),
                &root_layout,
            ),
            "\"use client\";\nimport { api as __sp_legacy_api } from \"../../_generated/api\";\nimport { useState } from \"react\";\nimport { useLive } from \"spacepress/react\";\nexport function Todos() {\n  const [ready] = useState(true);\n  const a = useLive(__sp_legacy_api.todos.list());\n  const b = useLive(__sp_legacy_api.todos.list({ limit: 20 }));\n  const c = useLive(__sp_legacy_api.todos.list({ limit: 5 }), { enabled: ready });\n  return <div>{a.data}{b.data}{c.data}</div>;\n}\n"
        );

        let modern = "import { mutation } from \"spacepress\";\nimport { db } from \"spacepress/server\";\nimport { Link } from \"spacepress/app\";\n";
        assert_eq!(
            current_source_text("sp/app/page.tsx", modern.into(), &default_layout),
            modern
        );
    }

    #[test]
    fn relative_generated_api_import_handles_root_default_and_nested_layouts() {
        let root = compiler::layout::Layout::new(".").unwrap();
        assert_eq!(
            relative_generated_api_import("Todos.tsx", &root),
            "./_generated/api"
        );
        assert_eq!(
            relative_generated_api_import("components/Todos.tsx", &root),
            "../_generated/api"
        );
        assert_eq!(
            relative_generated_api_import("components/desktop/Todos.tsx", &root),
            "../../_generated/api"
        );
        assert_eq!(
            relative_generated_api_import("./components/Todos.tsx", &root),
            "../_generated/api"
        );
        assert_eq!(
            relative_generated_api_import(r"components\desktop\Todos.tsx", &root),
            "../../_generated/api"
        );

        let default = compiler::layout::Layout::default();
        assert_eq!(
            relative_generated_api_import("sp/Todos.tsx", &default),
            "./_generated/api"
        );
        assert_eq!(
            relative_generated_api_import("sp/components/Todos.tsx", &default),
            "../_generated/api"
        );
        assert_eq!(
            relative_generated_api_import("sp/components/desktop/Todos.tsx", &default),
            "../../_generated/api"
        );

        let nested = compiler::layout::Layout::new("src/sp").unwrap();
        assert_eq!(
            relative_generated_api_import("src/sp/Todos.tsx", &nested),
            "./_generated/api"
        );
        assert_eq!(
            relative_generated_api_import("src/sp/components/Todos.tsx", &nested),
            "../_generated/api"
        );
    }

    #[test]
    fn embedded_spacepress_runtime_materializes_complete_runtime_tree() {
        let temp = tempfile::tempdir().unwrap();
        let target = temp.path().join("spacepress-runtime");
        // Concurrent threads targeting the same cache directory stage independently
        // without clobbering each other's temporary directories.
        std::thread::scope(|scope| {
            let handles: Vec<_> = (0..4)
                .map(|_| scope.spawn(|| materialize_embedded_runtime(&target)))
                .collect();
            for handle in handles {
                handle.join().unwrap().expect("concurrent materialize");
            }
        });
        assert!(runtime_tree_ready(&target));
        // Second call is an idempotent cache hit.
        materialize_embedded_runtime(&target).expect("reuse materialized runtime");
        assert!(runtime_tree_ready(&target));

        for invalid in [
            "",
            ".",
            "./SpacePress/bootstrap.php",
            "SpacePress/./bootstrap.php",
            "../outside.php",
            "C:foo.php",
            "SpacePress/a:b.php",
            r"SpacePress\bootstrap.php",
            "/abs.php",
            "SpacePress/",
        ] {
            assert!(
                validate_embedded_runtime_path(invalid).is_err(),
                "expected validate_embedded_runtime_path({invalid:?}) to fail"
            );
        }
        assert!(validate_embedded_runtime_path("SpacePress/bootstrap.php").is_ok());
    }

    #[test]
    fn ensure_spacepress_runtime_dir_refreshes_dropped_tempdir_and_respects_explicit_env() {
        let env: std::cell::RefCell<HashMap<String, OsString>> =
            std::cell::RefCell::new(HashMap::new());
        let mut last_auto: Option<MaterializedRuntimeState> = None;

        let first_temp = tempfile::tempdir().unwrap();
        ensure_spacepress_runtime_dir_inner(
            first_temp.path(),
            None,
            &mut last_auto,
            |k| env.borrow().get(k).cloned(),
            |k, v| {
                env.borrow_mut()
                    .insert(k.to_string(), v.as_os_str().to_os_string());
            },
        )
        .expect("auto-materialize into first tempdir");
        let first_dir = PathBuf::from(env.borrow().get("SP_RUNTIME_DIR").unwrap());
        assert!(first_dir.starts_with(first_temp.path()));
        assert!(runtime_tree_ready(&first_dir));

        // Dropping the first TempDir invalidates the auto-materialized directory;
        // a subsequent call refreshes SP_RUNTIME_DIR under the new private root.
        drop(first_temp);
        assert!(!runtime_tree_ready(&first_dir));

        let second_temp = tempfile::tempdir().unwrap();
        ensure_spacepress_runtime_dir_inner(
            second_temp.path(),
            None,
            &mut last_auto,
            |k| env.borrow().get(k).cloned(),
            |k, v| {
                env.borrow_mut()
                    .insert(k.to_string(), v.as_os_str().to_os_string());
            },
        )
        .expect("refresh after dropped tempdir");
        let second_dir = PathBuf::from(env.borrow().get("SP_RUNTIME_DIR").unwrap());
        assert!(second_dir.starts_with(second_temp.path()));
        assert!(runtime_tree_ready(&second_dir));

        // When SP_RELEASE_BASE_URL is set, local checkout runtime does not short-circuit.
        env.borrow_mut().remove("SP_RUNTIME_DIR");
        env.borrow_mut().insert(
            "SP_RELEASE_BASE_URL".to_string(),
            OsString::from("https://releases.example.test"),
        );
        let third_temp = tempfile::tempdir().unwrap();
        ensure_spacepress_runtime_dir_inner(
            third_temp.path(),
            Some(&second_dir),
            &mut last_auto,
            |k| env.borrow().get(k).cloned(),
            |k, v| {
                env.borrow_mut()
                    .insert(k.to_string(), v.as_os_str().to_os_string());
            },
        )
        .expect("materialize when SP_RELEASE_BASE_URL is set");
        let third_dir = PathBuf::from(env.borrow().get("SP_RUNTIME_DIR").unwrap());
        assert!(third_dir.starts_with(third_temp.path()));
        assert!(runtime_tree_ready(&third_dir));

        // An explicit caller-supplied SP_RUNTIME_DIR is never overwritten.
        let explicit = second_temp.path().join("caller-explicit-runtime");
        env.borrow_mut().insert(
            "SP_RUNTIME_DIR".to_string(),
            explicit.as_os_str().to_os_string(),
        );
        ensure_spacepress_runtime_dir_inner(
            second_temp.path(),
            None,
            &mut last_auto,
            |k| env.borrow().get(k).cloned(),
            |k, v| {
                env.borrow_mut()
                    .insert(k.to_string(), v.as_os_str().to_os_string());
            },
        )
        .expect("preserve explicit SP_RUNTIME_DIR");
        assert_eq!(
            PathBuf::from(env.borrow().get("SP_RUNTIME_DIR").unwrap()),
            explicit
        );
    }

    #[test]
    fn prune_stale_runtime_dirs_removes_old_digests_and_stale_staging_only() {
        let temp = tempfile::tempdir().unwrap();
        let parent = temp.path().join("spacepress-runtime");
        let current_digest = "a".repeat(64);
        let old_digest = "b".repeat(64);
        let recently_used_digest = "d".repeat(64);
        let orphan_marker_digest = "e".repeat(64);

        let current_dir = parent.join(&current_digest);
        let old_dir = parent.join(&old_digest);
        let old_marker = parent.join(format!("{USED_MARKER_PREFIX}{old_digest}"));
        let recently_used_dir = parent.join(&recently_used_digest);
        let recently_used_marker =
            parent.join(format!("{USED_MARKER_PREFIX}{recently_used_digest}"));
        let orphan_marker = parent.join(format!("{USED_MARKER_PREFIX}{orphan_marker_digest}"));
        let staging_dir = parent.join(format!(".staging-1234-0-{old_digest}"));
        let trash_dir = parent.join(format!(".trash-1234-0-{old_digest}"));
        let unrelated_dir = parent.join("keep-me");
        let unrelated_file = parent.join("notes.txt");
        let external_target = temp.path().join("external-target");

        std::fs::create_dir_all(&current_dir).unwrap();
        std::fs::create_dir_all(&old_dir).unwrap();
        std::fs::write(&old_marker, b"").unwrap();
        std::fs::create_dir_all(&recently_used_dir).unwrap();
        std::fs::write(&recently_used_marker, b"").unwrap();
        std::fs::write(&orphan_marker, b"").unwrap();
        std::fs::create_dir_all(&staging_dir).unwrap();
        std::fs::create_dir_all(&trash_dir).unwrap();
        std::fs::create_dir_all(&unrelated_dir).unwrap();
        std::fs::create_dir_all(&external_target).unwrap();
        std::fs::write(&unrelated_file, b"ok").unwrap();
        #[cfg(unix)]
        {
            let symlink_digest = "c".repeat(64);
            std::os::unix::fs::symlink(&external_target, parent.join(&symlink_digest)).unwrap();
        }

        // Advance the recently-used marker's mtime past the directory's own mtime
        // to simulate an older extracted tree still actively used by an in-flight binary.
        let t0 = SystemTime::now();
        let recent_touch = t0 + Duration::from_secs(3000);
        std::fs::OpenOptions::new()
            .write(true)
            .open(&recently_used_marker)
            .unwrap()
            .set_modified(recent_touch)
            .unwrap();

        // 1) Within both grace windows: everything (including old_dir and fresh .staging-*) stays.
        prune_stale_runtime_dirs_at(
            &parent,
            &current_digest,
            STAGING_PRUNE_GRACE,
            OLD_DIGEST_PRUNE_GRACE,
            t0,
        );
        assert!(current_dir.is_dir(), "current digest must be preserved");
        assert!(
            old_dir.is_dir(),
            "non-current digest within digest_grace must be preserved"
        );
        assert!(
            recently_used_dir.is_dir(),
            "recently-used digest must be preserved"
        );
        assert!(
            staging_dir.is_dir(),
            "fresh .staging-* dir must be preserved during staging_grace"
        );
        assert!(
            trash_dir.is_dir(),
            "fresh .trash-* dir must be preserved during staging_grace"
        );
        assert!(
            orphan_marker.is_file(),
            "fresh orphan .used-* marker must be preserved during digest_grace"
        );
        assert!(unrelated_dir.is_dir(), "unrelated dir must be preserved");
        assert!(unrelated_file.is_file(), "unrelated file must be preserved");
        #[cfg(unix)]
        assert!(
            external_target.is_dir(),
            "symlinked digest dir target must never be removed"
        );

        // 2) Past staging_grace (605s) but still within digest_grace (3600s):
        //    stale .staging-* and .trash-* are removed; non-current digest dirs stay alive for rolling releases.
        prune_stale_runtime_dirs_at(
            &parent,
            &current_digest,
            STAGING_PRUNE_GRACE,
            OLD_DIGEST_PRUNE_GRACE,
            t0 + STAGING_PRUNE_GRACE + Duration::from_secs(5),
        );
        assert!(!staging_dir.exists(), "stale .staging-* dir must be pruned");
        assert!(!trash_dir.exists(), "stale .trash-* dir must be pruned");
        assert!(
            old_dir.is_dir(),
            "non-current digest still within digest_grace must stay"
        );
        assert!(recently_used_dir.is_dir());

        // 3) Past digest_grace relative to t0 (3605s):
        //    - old_dir + .used-<old> are pruned (no fresh marker)
        //    - orphan .used-* marker is pruned
        //    - recently_used_dir stays because its .used-* marker was touched at t0 + 3000s (605s ago)
        prune_stale_runtime_dirs_at(
            &parent,
            &current_digest,
            STAGING_PRUNE_GRACE,
            OLD_DIGEST_PRUNE_GRACE,
            t0 + OLD_DIGEST_PRUNE_GRACE + Duration::from_secs(5),
        );
        assert!(!old_dir.exists(), "old 64-hex digest must be pruned");
        assert!(
            !old_marker.exists(),
            "pruned digest's .used-* marker must be removed too"
        );
        assert!(
            !orphan_marker.exists(),
            "stale orphan .used-* marker must be pruned"
        );
        assert!(
            recently_used_dir.is_dir(),
            "old dir with fresh .used-* marker must be preserved"
        );
        assert!(current_dir.is_dir(), "current digest must remain intact");
        assert!(unrelated_dir.is_dir(), "unrelated dir must remain intact");

        // 4) Past digest_grace relative to recent_touch too: recently_used_dir + marker are pruned.
        prune_stale_runtime_dirs_at(
            &parent,
            &current_digest,
            STAGING_PRUNE_GRACE,
            OLD_DIGEST_PRUNE_GRACE,
            recent_touch + OLD_DIGEST_PRUNE_GRACE + Duration::from_secs(5),
        );
        assert!(
            !recently_used_dir.exists(),
            "recently_used_dir must be pruned once its .used-* marker ages out"
        );
        assert!(!recently_used_marker.exists());
        assert!(current_dir.is_dir());
        assert!(unrelated_dir.is_dir());
        assert!(
            std::fs::read_dir(&parent)
                .unwrap()
                .flatten()
                .all(|e| !e.file_name().to_string_lossy().starts_with(".trash-")),
            "rename-then-delete must leave no .trash-* directories behind"
        );

        // Verify ensure_spacepress_runtime_dir_inner touches sibling .used-<digest> outside target.
        let env: std::cell::RefCell<HashMap<String, OsString>> =
            std::cell::RefCell::new(HashMap::new());
        let mut last_auto: Option<MaterializedRuntimeState> = None;
        let private = temp.path().join("private");
        ensure_spacepress_runtime_dir_inner(
            &private,
            None,
            &mut last_auto,
            |k| env.borrow().get(k).cloned(),
            |k, v| {
                env.borrow_mut()
                    .insert(k.to_string(), v.as_os_str().to_os_string());
            },
        )
        .expect("materialize and touch used marker");
        let runtime_parent = private.join("runtime").join("spacepress-runtime");
        let target = runtime_parent.join(EMBEDDED_RUNTIME_SHA256);
        assert!(runtime_parent
            .join(format!("{USED_MARKER_PREFIX}{EMBEDDED_RUNTIME_SHA256}"))
            .is_file());
        assert!(!target
            .join(format!("{USED_MARKER_PREFIX}{EMBEDDED_RUNTIME_SHA256}"))
            .exists());
    }

    #[test]
    fn prune_stale_runtime_dirs_skips_digest_while_shared_lock_is_held() {
        let temp = tempfile::tempdir().unwrap();
        let parent = temp.path().join("spacepress-runtime");
        let current_digest = "a".repeat(64);
        let old_digest = "f".repeat(64);
        let old_dir = parent.join(&old_digest);
        let old_marker = parent.join(format!("{USED_MARKER_PREFIX}{old_digest}"));
        std::fs::create_dir_all(&old_dir).unwrap();

        let shared_lock = acquire_runtime_used_lock(&parent, &old_digest)
            .expect("acquire shared lock on .used-<old_digest>");
        assert!(old_marker.is_file());

        // Even with digest_grace = Duration::ZERO and future `now`, an active
        // shared lock blocks pruning completely.
        let future = SystemTime::now() + Duration::from_secs(10_000);
        prune_stale_runtime_dirs_at(
            &parent,
            &current_digest,
            Duration::ZERO,
            Duration::ZERO,
            future,
        );
        assert!(
            old_dir.is_dir(),
            "active shared lock must prevent pruning old digest dir"
        );
        assert!(
            old_marker.is_file(),
            "active shared lock must prevent unlinking .used-* marker"
        );

        // Once the shared lock is dropped, pruning atomically renames and removes it.
        drop(shared_lock);
        prune_stale_runtime_dirs_at(
            &parent,
            &current_digest,
            Duration::ZERO,
            Duration::ZERO,
            future,
        );
        assert!(
            !old_dir.exists(),
            "digest dir must be pruned once shared lock is released"
        );
        assert!(
            !old_marker.exists(),
            "marker must be removed once shared lock is released and digest is pruned"
        );
        assert!(
            std::fs::read_dir(&parent)
                .unwrap()
                .flatten()
                .all(|e| !e.file_name().to_string_lossy().starts_with(".trash-")),
            "rename-then-delete must leave no .trash-* directories behind"
        );
    }

    #[test]
    fn inline_app_extraction_detects_app_section_and_ignores_plain_configs() {
        let plain = r#"
            export default {
                cleanUrls: true,
                connectors: { crm: { connector: "hubspot", tools: ["list"] } }
            };
        "#;
        assert!(extract_inline_app_config(plain).is_none());

        let with_app = r#"
            import { defineSpaceConfig } from "spacefast";
            import { posts } from "./app/collections";
            export default defineSpaceConfig({
                cleanUrls: true,
                app: {
                    name: "blog",
                    admin: false,
                    collections: { posts }
                }
            });
        "#;
        let extracted = extract_inline_app_config(with_app).expect("inline app extracted");
        assert!(extracted.contains("import { posts } from \"./app/collections\""));
        assert!(!extracted.contains("defineSpaceConfig"));
        assert!(extracted.contains("name: \"blog\""));
    }
}
