//! Resolves the GPL-2.0-or-later WordPress PHP runtime plugins (`runtime/SpacePress/`,
//! `runtime/identity/`, `runtime/admin/`, `runtime/spacepress-plugin/`, `runtime/wp-plugin/`)
//! without embedding them in the MIT-licensed Rust CLI binary.
//!
//! Resolution order:
//! 1. `SP_RUNTIME_DIR` environment variable (explicit unpacked runtime directory).
//! 2. Local source checkout (`CARGO_MANIFEST_DIR/runtime`) when this binary is an unpinned dev/test
//!    build and `SP_RELEASE_BASE_URL` is not set — so `cargo test` and local builds stay 100% offline.
//! 3. Verified cache under `~/.cache/sp/runtime/<version>-<sha256>/` (owner-only permissions),
//!    downloading `spacepress-runtime-v<version>.tar.gz` on demand and verifying its SHA-256 against
//!    the compile-time `SP_RUNTIME_SHA256` pin (or the release `.sha256` receipt for unpinned builds).

use std::collections::HashMap;
use std::ffi::{OsStr, OsString};
use std::io;
use std::path::{Component, Path, PathBuf};
use std::sync::{Mutex, OnceLock};

/// The SpacePress release version whose runtime archive matches this compiler.
pub const VERSION: &str = env!("CARGO_PKG_VERSION");

/// Compile-time SHA-256 pin for `spacepress-runtime-v<version>.tar.gz` (set in release builds).
pub const PINNED_SHA256: Option<&str> = option_env!("SP_RUNTIME_SHA256");

/// Archive filename on the release mirror.
pub fn archive_name() -> String {
    format!("spacepress-runtime-v{VERSION}.tar.gz")
}

/// Validates a single path component so it cannot contain separators, NUL bytes, traversal
/// segments, or Windows drive/platform prefixes (e.g. `C:foo`) that `PathBuf::push` would
/// reinterpret as a root or prefix escaping the destination directory.
fn validate_normal_component(part: &OsStr, context: &Path) -> io::Result<()> {
    let bytes = part.as_encoded_bytes();
    if bytes.is_empty()
        || bytes.contains(&b'\0')
        || bytes.contains(&b'\\')
        || bytes.contains(&b'/')
        || bytes.contains(&b':')
        || bytes == b"."
        || bytes == b".."
    {
        return Err(io::Error::new(
            io::ErrorKind::InvalidInput,
            format!("unsafe runtime path component in {}", context.display()),
        ));
    }
    let mut single = Path::new(part).components();
    match (single.next(), single.next()) {
        (Some(Component::Normal(p)), None) if p == part => Ok(()),
        _ => Err(io::Error::new(
            io::ErrorKind::InvalidInput,
            format!("unsafe runtime path component in {}", context.display()),
        )),
    }
}

/// Validates that `rel` is a clean relative POSIX path with no traversal, backslash separator,
/// drive prefix (`:`), or NUL bytes.
fn validate_rel_path(rel: &str) -> io::Result<&Path> {
    if rel.is_empty() || rel.contains('\0') || rel.contains('\\') || rel.contains(':') {
        return Err(io::Error::new(
            io::ErrorKind::InvalidInput,
            format!("invalid runtime path: {rel:?}"),
        ));
    }
    let path = Path::new(rel);
    let mut saw_component = false;
    for component in path.components() {
        match component {
            Component::Normal(part) => {
                validate_normal_component(part, path)?;
                saw_component = true;
            }
            _ => {
                return Err(io::Error::new(
                    io::ErrorKind::InvalidInput,
                    format!("unsafe runtime path: {rel:?}"),
                ));
            }
        }
    }
    if !saw_component {
        return Err(io::Error::new(
            io::ErrorKind::InvalidInput,
            format!("invalid runtime path: {rel:?}"),
        ));
    }
    Ok(path)
}

#[cfg(feature = "cli")]
fn is_valid_sha256(s: &str) -> bool {
    s.len() == 64 && s.bytes().all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b))
}

const REQUIRED_RUNTIME_MARKERS: &[&str] = &[
    "SpacePress/bootstrap.php",
    "wp-plugin/spacepress-runtime.php",
    "identity/spacepress-identity.php",
    "admin/spacepress-admin.php",
    "spacepress-plugin/spacepress.php",
];

/// Walks every component of `rel` below `root` without following symlinks, and verifies canonical
/// containment under `root`.
fn resolve_below_no_symlink(root: &Path, rel: &Path) -> io::Result<Option<(PathBuf, std::fs::Metadata)>> {
    let mut cur = root.to_path_buf();
    let mut last_meta = None;
    let mut comps = rel.components().peekable();
    while let Some(comp) = comps.next() {
        let Component::Normal(part) = comp else {
            return Err(io::Error::new(
                io::ErrorKind::InvalidInput,
                format!("unsafe runtime path: {}", rel.display()),
            ));
        };
        validate_normal_component(part, rel)?;
        cur.push(part);
        match std::fs::symlink_metadata(&cur) {
            Ok(meta) => {
                if meta.file_type().is_symlink() {
                    return Err(io::Error::new(
                        io::ErrorKind::PermissionDenied,
                        format!("refusing symlink in runtime directory: {}", cur.display()),
                    ));
                }
                if comps.peek().is_some() && !meta.is_dir() {
                    return Ok(None);
                }
                last_meta = Some(meta);
            }
            Err(e) if e.kind() == io::ErrorKind::NotFound => return Ok(None),
            Err(e) => return Err(e),
        }
    }
    let Some(meta) = last_meta else {
        return Ok(None);
    };
    let canonical_root = std::fs::canonicalize(root)?;
    let canonical_target = std::fs::canonicalize(&cur)?;
    if !canonical_target.starts_with(&canonical_root) {
        return Err(io::Error::new(
            io::ErrorKind::PermissionDenied,
            format!("runtime path {} escapes root {}", cur.display(), root.display()),
        ));
    }
    Ok(Some((cur, meta)))
}

fn is_runtime_root(dir: &Path) -> bool {
    REQUIRED_RUNTIME_MARKERS.iter().all(|rel| {
        matches!(
            resolve_below_no_symlink(dir, Path::new(rel)),
            Ok(Some((_, meta))) if meta.is_file()
        )
    })
}

#[derive(Debug, Clone, PartialEq, Eq, Hash)]
struct ResolutionKey {
    runtime_dir: Option<OsString>,
    release_base_url: Option<OsString>,
    cache_dir: Option<OsString>,
    xdg_cache_home: Option<OsString>,
    local_app_data: Option<OsString>,
    home: Option<OsString>,
    sp_offline: Option<OsString>,
    npm_offline: Option<OsString>,
}

impl ResolutionKey {
    fn current() -> Self {
        let env = |k: &str| std::env::var_os(k).filter(|s| !s.is_empty());
        Self {
            runtime_dir: env("SP_RUNTIME_DIR"),
            release_base_url: env("SP_RELEASE_BASE_URL"),
            cache_dir: env("SP_RUNTIME_CACHE_DIR"),
            xdg_cache_home: env("XDG_CACHE_HOME"),
            local_app_data: env("LOCALAPPDATA"),
            home: env("HOME"),
            sp_offline: env("SP_OFFLINE"),
            npm_offline: env("npm_config_offline"),
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
enum CachedResolution {
    Local(PathBuf),
    #[cfg(feature = "cli")]
    Downloaded {
        cache_root: PathBuf,
        dir: PathBuf,
        sha256: String,
    },
}

impl CachedResolution {
    fn path(&self) -> &Path {
        match self {
            Self::Local(dir) => dir,
            #[cfg(feature = "cli")]
            Self::Downloaded { dir, .. } => dir,
        }
    }

    fn is_still_valid(&self) -> bool {
        match self {
            Self::Local(dir) => is_runtime_root(dir),
            #[cfg(feature = "cli")]
            Self::Downloaded {
                cache_root,
                dir,
                sha256,
            } => download::revalidate_cached(cache_root, dir, VERSION, sha256),
        }
    }
}

fn resolved_cache() -> &'static Mutex<HashMap<ResolutionKey, CachedResolution>> {
    static CACHE: OnceLock<Mutex<HashMap<ResolutionKey, CachedResolution>>> = OnceLock::new();
    CACHE.get_or_init(|| Mutex::new(HashMap::new()))
}

/// Resolves the directory containing the unpacked PHP runtime tree (`SpacePress/`, `identity/`,
/// `admin/`, `spacepress-plugin/`, `wp-plugin/`), downloading and verifying it into the cache on
/// demand when needed. Successful resolutions are reused within the process so a single command
/// never makes repeated receipt/network requests.
pub(crate) fn resolve_runtime_dir() -> io::Result<PathBuf> {
    resolve_runtime_dir_for_key(ResolutionKey::current(), PINNED_SHA256)
}

fn resolve_runtime_dir_for_key(key: ResolutionKey, pinned_sha256: Option<&str>) -> io::Result<PathBuf> {
    let cached = resolved_cache().lock().unwrap().get(&key).cloned();
    if let Some(entry) = cached {
        if entry.is_still_valid() {
            return Ok(entry.path().to_path_buf());
        }
        let mut cache = resolved_cache().lock().unwrap();
        if cache.get(&key) == Some(&entry) {
            cache.remove(&key);
        }
    }

    if let Some(explicit) = key.runtime_dir.as_ref() {
        let dir = PathBuf::from(explicit);
        if !is_runtime_root(&dir) {
            return Err(io::Error::new(
                io::ErrorKind::NotFound,
                format!(
                    "SP_RUNTIME_DIR={} does not contain a complete SpacePress PHP runtime (requires SpacePress/, wp-plugin/, identity/, admin/, spacepress-plugin/)",
                    dir.display()
                ),
            ));
        }
        resolved_cache()
            .lock()
            .unwrap()
            .insert(key, CachedResolution::Local(dir.clone()));
        return Ok(dir);
    }

    // Local source checkouts and `cargo test` resolve directly from `CARGO_MANIFEST_DIR/runtime`
    // completely offline unless this is a SHA-256-pinned release binary or `SP_RELEASE_BASE_URL` is
    // explicitly set to exercise archive downloads.
    let release_override = key.release_base_url.is_some();
    if pinned_sha256.is_none() && !release_override {
        let local = Path::new(env!("CARGO_MANIFEST_DIR")).join("runtime");
        if is_runtime_root(&local) {
            resolved_cache()
                .lock()
                .unwrap()
                .insert(key, CachedResolution::Local(local.clone()));
            return Ok(local);
        }
    }

    #[cfg(feature = "cli")]
    {
        let (cache_root, dir, sha256) = download::ensure_cached_runtime(&key, pinned_sha256)?;
        resolved_cache().lock().unwrap().insert(
            key,
            CachedResolution::Downloaded {
                cache_root,
                dir: dir.clone(),
                sha256,
            },
        );
        Ok(dir)
    }

    #[cfg(not(feature = "cli"))]
    {
        Err(io::Error::new(
            io::ErrorKind::NotFound,
            "SpacePress PHP runtime directory not found. Set SP_RUNTIME_DIR to the unpacked spacepress-runtime directory.",
        ))
    }
}

/// Reads a single file from the resolved PHP runtime directory.
pub(crate) fn read_file(rel: &str) -> io::Result<Option<Vec<u8>>> {
    let root = resolve_runtime_dir()?;
    read_file_from(&root, rel)
}

/// Reads a single file from an already-resolved runtime directory without following symlinks.
pub(crate) fn read_file_from(root: &Path, rel: &str) -> io::Result<Option<Vec<u8>>> {
    let rel_path = validate_rel_path(rel)?;
    match resolve_below_no_symlink(root, rel_path)? {
        Some((target, meta)) if meta.is_file() => Ok(Some(std::fs::read(&target)?)),
        Some(_) | None => Ok(None),
    }
}

/// Collects every shipped file under `prefix` (e.g. `"SpacePress"`, `"identity"`, `"admin"`,
/// `"spacepress-plugin"`, or `""` for the whole runtime root), in deterministic path order.
/// Paths returned are relative to the runtime root (with `/` separators).
#[cfg(feature = "cli")]
pub(crate) fn collect_tree(prefix: &str) -> io::Result<Vec<(String, Vec<u8>)>> {
    let root = resolve_runtime_dir()?;
    collect_tree_from(&root, prefix)
}

/// Collects every shipped file under `prefix` from an already-resolved runtime directory without
/// following any symlinks below `root`.
pub(crate) fn collect_tree_from(root: &Path, prefix: &str) -> io::Result<Vec<(String, Vec<u8>)>> {
    let mut out = Vec::new();
    let start = if prefix.is_empty() {
        if !root.is_dir() {
            return Ok(out);
        }
        root.to_path_buf()
    } else {
        let rel = validate_rel_path(prefix)?;
        match resolve_below_no_symlink(root, rel)? {
            Some((dir, meta)) if meta.is_dir() => dir,
            Some(_) | None => return Ok(out),
        }
    };
    walk_runtime(&start, root, &mut out)?;
    Ok(out)
}

/// Matches upstream license/notice filenames (`LICENSE`, `LICENCE`, `COPYING`, `NOTICE`,
/// `COPYRIGHT`, `AUTHORS`, optionally followed by `.` or `-` suffixes), case-insensitively.
fn is_notice_file(name: &str) -> bool {
    let lower = name.to_ascii_lowercase();
    ["license", "licence", "copying", "notice", "copyright", "authors"]
        .iter()
        .any(|prefix| {
            lower == *prefix
                || lower
                    .strip_prefix(prefix)
                    .is_some_and(|rest| rest.starts_with('.') || rest.starts_with('-'))
        })
}

/// Exclusion rules matching the runtime archive packager (`scripts/release/runtime-archive.mjs`):
/// skips dotfiles (except `.manifest.json`), Composer/Node dev artifacts, and upstream vendor
/// docs/tests (while retaining vendor license/notice `.md` files).
pub(crate) fn should_skip(rel: &Path, name: &str) -> bool {
    let vendor = rel.components().any(|part| part.as_os_str() == "vendor-prefixed");
    (name.starts_with('.') && name != ".manifest.json")
        || matches!(
            name,
            "vendor"
                | "node_modules"
                | "apps"
                | "upstream-metadata"
                | "upstream-inventory.json"
                | "composer.json"
                | "composer.lock"
                | "vendor.sh"
                | "vendor-metadata.php"
        )
        || (vendor
            && (name.eq_ignore_ascii_case("tests")
                || name.eq_ignore_ascii_case("docs")
                || (name.to_ascii_lowercase().ends_with(".md") && !is_notice_file(name))))
}

fn format_clean_rel_path(rel: &Path) -> io::Result<String> {
    let mut parts = Vec::new();
    for comp in rel.components() {
        let Component::Normal(part) = comp else {
            return Err(io::Error::new(
                io::ErrorKind::InvalidInput,
                format!("unsafe runtime path: {}", rel.display()),
            ));
        };
        validate_normal_component(part, rel)?;
        let s = part.to_str().ok_or_else(|| {
            io::Error::new(
                io::ErrorKind::InvalidInput,
                format!("non-UTF-8 runtime path: {}", rel.display()),
            )
        })?;
        parts.push(s);
    }
    if parts.is_empty() {
        return Err(io::Error::new(
            io::ErrorKind::InvalidInput,
            format!("empty runtime path: {}", rel.display()),
        ));
    }
    Ok(parts.join("/"))
}

fn walk_runtime(dir: &Path, root: &Path, out: &mut Vec<(String, Vec<u8>)>) -> io::Result<()> {
    let mut entries: Vec<_> = std::fs::read_dir(dir)?.collect::<io::Result<Vec<_>>>()?;
    entries.sort_by_key(|e| e.file_name());
    for entry in entries {
        let path = entry.path();
        let kind = entry.file_type()?;
        let name = entry.file_name();
        let name_str = name.to_string_lossy();
        let rel = path.strip_prefix(root).expect("under runtime root");
        if should_skip(rel, &name_str) {
            continue;
        }
        if kind.is_symlink() {
            return Err(io::Error::new(
                io::ErrorKind::PermissionDenied,
                format!("refusing symlink in runtime tree: {}", path.display()),
            ));
        }
        validate_normal_component(&name, &path)?;
        if kind.is_dir() {
            walk_runtime(&path, root, out)?;
        } else if kind.is_file() {
            out.push((format_clean_rel_path(rel)?, std::fs::read(&path)?));
        }
    }
    Ok(())
}

#[cfg(feature = "cli")]
mod download {
    use super::{
        ResolutionKey, VERSION, archive_name, is_runtime_root, is_valid_sha256, validate_normal_component,
        validate_rel_path,
    };
    use flate2::read::MultiGzDecoder;
    use sha2::{Digest, Sha256};
    use std::fs::{self, File, OpenOptions};
    use std::io::{self, Read, Write};
    use std::path::{Path, PathBuf};
    use std::sync::atomic::{AtomicU64, Ordering};
    use std::time::{Duration, SystemTime, UNIX_EPOCH};
    use url::Url;

    const MAX_RECEIPT_BYTES: u64 = 4096;
    const MAX_ARCHIVE_BYTES: u64 = 128 * 1024 * 1024;
    const MAX_EXTRACTED_BYTES: u64 = 256 * 1024 * 1024;
    const MAX_EXTRACTED_FILES: usize = 10_000;
    const MAX_REDIRECTS: usize = 5;

    pub(super) fn ensure_cached_runtime(
        key: &ResolutionKey,
        pinned_sha256: Option<&str>,
    ) -> io::Result<(PathBuf, PathBuf, String)> {
        let cache_root = runtime_cache_root(key)?;
        ensure_private_cache_root(&cache_root)?;
        let offline = is_offline(key);
        let name = archive_name();

        // Fast path for compile-time pinned builds: check cache before touching the network.
        if let Some(pin) = pinned_sha256 {
            let target = cache_root.join(format!("{VERSION}-{pin}"));
            if let Some(dir) = check_cached(&target, VERSION, pin)? {
                return Ok((cache_root, dir, pin.to_string()));
            }
            if offline {
                return Err(io::Error::new(
                    io::ErrorKind::NotFound,
                    format!(
                        "SpacePress PHP runtime {VERSION} is not cached at {} and downloads are disabled (SP_OFFLINE=1). Run once while online or set SP_RUNTIME_DIR.",
                        target.display()
                    ),
                ));
            }
            let base = release_base_url(key)?;
            let dir = fetch_and_install(&cache_root, &base, &name, pin)?;
            return Ok((cache_root, dir, pin.to_string()));
        }

        // Unpinned build (e.g. local source build moved outside checkout or acceptance test).
        if offline {
            if let Some((dir, sha)) = find_any_cached(&cache_root, VERSION)? {
                return Ok((cache_root, dir, sha));
            }
            return Err(io::Error::new(
                io::ErrorKind::NotFound,
                format!(
                    "SpacePress PHP runtime {VERSION} is not cached in {} and downloads are disabled (SP_OFFLINE=1). Run once while online or set SP_RUNTIME_DIR.",
                    cache_root.display()
                ),
            ));
        }

        let base = release_base_url(key)?;
        let receipt_url = base
            .join(&format!("{name}.sha256"))
            .map_err(|e| io::Error::new(io::ErrorKind::InvalidInput, e.to_string()))?;
        let receipt_bytes = fetch_bytes(&receipt_url, MAX_RECEIPT_BYTES)?;
        let expected_sha256 = parse_sha256_receipt(&receipt_bytes, &name)?;
        let target = cache_root.join(format!("{VERSION}-{expected_sha256}"));
        if let Some(dir) = check_cached(&target, VERSION, &expected_sha256)? {
            return Ok((cache_root, dir, expected_sha256));
        }
        let dir = fetch_and_install(&cache_root, &base, &name, &expected_sha256)?;
        Ok((cache_root, dir, expected_sha256))
    }

    pub(super) fn revalidate_cached(cache_root: &Path, dir: &Path, version: &str, sha256: &str) -> bool {
        ensure_private_cache_root(cache_root).is_ok() && matches!(check_cached(dir, version, sha256), Ok(Some(_)))
    }

    fn is_offline(key: &ResolutionKey) -> bool {
        key.sp_offline.as_deref().is_some_and(|v| v == "1") || key.npm_offline.as_deref().is_some_and(|v| v == "true")
    }

    pub(super) fn runtime_cache_root(key: &ResolutionKey) -> io::Result<PathBuf> {
        if let Some(dir) = key.cache_dir.as_ref() {
            let path = PathBuf::from(dir);
            if !path.is_absolute() {
                return Err(io::Error::new(
                    io::ErrorKind::InvalidInput,
                    "SP_RUNTIME_CACHE_DIR must be an absolute path",
                ));
            }
            return Ok(path);
        }
        if let Some(xdg) = key.xdg_cache_home.as_ref() {
            let path = PathBuf::from(xdg);
            if !path.is_absolute() {
                return Err(io::Error::new(
                    io::ErrorKind::InvalidInput,
                    "XDG_CACHE_HOME must be an absolute path",
                ));
            }
            return Ok(path.join("sp/runtime"));
        }
        if let Some(local) = key.local_app_data.as_ref() {
            return Ok(PathBuf::from(local).join("sp/runtime"));
        }
        if let Some(home) = key.home.as_ref() {
            return Ok(PathBuf::from(home).join(".cache/sp/runtime"));
        }
        Err(io::Error::new(
            io::ErrorKind::NotFound,
            "cannot determine cache directory; set XDG_CACHE_HOME or SP_RUNTIME_CACHE_DIR",
        ))
    }

    fn release_base_url(key: &ResolutionKey) -> io::Result<Url> {
        let raw = match key.release_base_url.as_ref() {
            Some(v) => v
                .to_str()
                .ok_or_else(|| io::Error::new(io::ErrorKind::InvalidInput, "SP_RELEASE_BASE_URL is not valid UTF-8"))?
                .to_string(),
            None => format!("https://github.com/spacefast/spacepress/releases/download/v{VERSION}/"),
        };
        let mut url = Url::parse(&raw).map_err(|e| {
            io::Error::new(
                io::ErrorKind::InvalidInput,
                format!("invalid SP_RELEASE_BASE_URL {raw:?}: {e}"),
            )
        })?;
        if !url.path().ends_with('/') {
            let path = format!("{}/", url.path());
            url.set_path(&path);
        }
        validate_release_url(&url, true)?;
        if url.query().is_some() || url.fragment().is_some() {
            return Err(io::Error::new(
                io::ErrorKind::InvalidInput,
                "release base URLs cannot contain queries or fragments",
            ));
        }
        Ok(url)
    }

    fn is_loopback(url: &Url) -> bool {
        matches!(url.host_str(), Some("127.0.0.1" | "localhost" | "[::1]"))
    }

    fn validate_release_url(url: &Url, allow_file: bool) -> io::Result<()> {
        if !url.username().is_empty() || url.password().is_some() {
            return Err(io::Error::new(
                io::ErrorKind::InvalidInput,
                "refusing release URL with embedded credentials",
            ));
        }
        match url.scheme() {
            "https" => Ok(()),
            "file" if allow_file => Ok(()),
            "http" if is_loopback(url) => Ok(()),
            _ => Err(io::Error::new(
                io::ErrorKind::InvalidInput,
                format!("refusing insecure release URL: {url}"),
            )),
        }
    }

    fn parse_sha256_receipt(bytes: &[u8], expected_name: &str) -> io::Result<String> {
        let text = std::str::from_utf8(bytes)
            .map_err(|_| io::Error::new(io::ErrorKind::InvalidData, "SHA-256 receipt is not UTF-8"))?;
        let parts: Vec<&str> = text.split_whitespace().collect();
        if parts.len() != 2 || !is_valid_sha256(parts[0]) || parts[1] != expected_name {
            return Err(io::Error::new(
                io::ErrorKind::InvalidData,
                format!("invalid SHA-256 receipt for {expected_name}"),
            ));
        }
        Ok(parts[0].to_string())
    }

    #[cfg(unix)]
    fn current_euid() -> u32 {
        unsafe extern "C" {
            fn geteuid() -> u32;
        }
        // SAFETY: POSIX `geteuid` takes no arguments, has no preconditions, and always succeeds.
        unsafe { geteuid() }
    }

    /// Returns true on Linux when `gid` is strictly a User Private Group for `euid` (same name as
    /// the user, no other account in `/etc/passwd` has `gid` as primary group, and `/etc/group`
    /// lists no other members). This preserves standard Linux `umask 0002` directories owned by the
    /// user while still rejecting shared groups (e.g. `docker`, `staff`, `users`).
    #[cfg(target_os = "linux")]
    fn is_user_private_group(euid: u32, gid: u32) -> bool {
        let Ok(passwd) = fs::read_to_string("/etc/passwd") else {
            return false;
        };
        let Ok(group) = fs::read_to_string("/etc/group") else {
            return false;
        };
        let mut username: Option<&str> = None;
        for line in passwd.lines() {
            let mut fields = line.split(':');
            let (Some(name), Some(_), Some(uid_s), Some(gid_s)) =
                (fields.next(), fields.next(), fields.next(), fields.next())
            else {
                continue;
            };
            let (Ok(u), Ok(g)) = (uid_s.parse::<u32>(), gid_s.parse::<u32>()) else {
                continue;
            };
            if u == euid {
                if g != gid {
                    return false;
                }
                username = Some(name);
            } else if g == gid {
                return false;
            }
        }
        let Some(username) = username else {
            return false;
        };
        for line in group.lines() {
            let mut fields = line.split(':');
            let (Some(gname), Some(_), Some(gid_s), Some(members)) =
                (fields.next(), fields.next(), fields.next(), fields.next())
            else {
                continue;
            };
            if gid_s.parse::<u32>().ok() == Some(gid) {
                if gname != username {
                    return false;
                }
                return members.split(',').filter(|m| !m.is_empty()).all(|m| m == username);
            }
        }
        false
    }

    #[cfg(all(unix, not(target_os = "linux")))]
    fn is_user_private_group(_euid: u32, _gid: u32) -> bool {
        false
    }

    #[cfg(unix)]
    fn validate_ancestor_dir(path: &Path, meta: &fs::Metadata, euid: u32) -> io::Result<()> {
        use std::os::unix::fs::MetadataExt;
        if !meta.is_dir() {
            return Err(io::Error::new(
                io::ErrorKind::InvalidInput,
                format!("runtime cache ancestor is not a directory: {}", path.display()),
            ));
        }
        let uid = meta.uid();
        if uid != 0 && uid != euid {
            return Err(io::Error::new(
                io::ErrorKind::PermissionDenied,
                format!(
                    "refusing runtime cache under ancestor owned by another account (uid {uid}): {}",
                    path.display()
                ),
            ));
        }
        let mode = meta.mode();
        let sticky = mode & 0o1000 != 0;
        if !sticky {
            let world_writable = mode & 0o002 != 0;
            let group_writable = mode & 0o020 != 0;
            if world_writable || (group_writable && !(uid == euid && is_user_private_group(euid, meta.gid()))) {
                return Err(io::Error::new(
                    io::ErrorKind::PermissionDenied,
                    format!(
                        "refusing runtime cache under group- or world-writable ancestor (mode {:04o}): {}",
                        mode & 0o7777,
                        path.display()
                    ),
                ));
            }
        }
        Ok(())
    }

    fn check_cached(dir: &Path, version: &str, sha256: &str) -> io::Result<Option<PathBuf>> {
        match fs::symlink_metadata(dir) {
            Ok(meta) if meta.is_dir() => {
                #[cfg(unix)]
                {
                    use std::os::unix::fs::MetadataExt;
                    let euid = current_euid();
                    if meta.uid() != euid || (meta.mode() & 0o077 != 0) {
                        return Err(io::Error::new(
                            io::ErrorKind::PermissionDenied,
                            format!(
                                "runtime cache entry at {} is not owner-only; remove it and retry",
                                dir.display()
                            ),
                        ));
                    }
                }
            }
            Ok(_) => {
                return Err(io::Error::new(
                    io::ErrorKind::InvalidData,
                    format!("runtime cache entry is not a real directory: {}", dir.display()),
                ));
            }
            Err(e) if e.kind() == io::ErrorKind::NotFound => return Ok(None),
            Err(e) => return Err(e),
        }
        let receipt_path = dir.join("receipt.json");
        let receipt_meta = fs::symlink_metadata(&receipt_path).map_err(|e| {
            io::Error::new(
                io::ErrorKind::InvalidData,
                format!(
                    "cached runtime at {} is missing receipt.json ({e}); remove it and retry",
                    dir.display()
                ),
            )
        })?;
        if !receipt_meta.is_file() {
            return Err(io::Error::new(
                io::ErrorKind::InvalidData,
                format!(
                    "cached runtime receipt at {} is not a regular file; remove it and retry",
                    receipt_path.display()
                ),
            ));
        }
        #[cfg(unix)]
        {
            use std::os::unix::fs::MetadataExt;
            if receipt_meta.uid() != current_euid() {
                return Err(io::Error::new(
                    io::ErrorKind::PermissionDenied,
                    format!(
                        "cached runtime receipt at {} is owned by another account; remove it and retry",
                        receipt_path.display()
                    ),
                ));
            }
        }
        let receipt_bytes = fs::read(&receipt_path).map_err(|e| {
            io::Error::new(
                io::ErrorKind::InvalidData,
                format!(
                    "cached runtime at {} is missing receipt.json ({e}); remove it and retry",
                    dir.display()
                ),
            )
        })?;
        let receipt: serde_json::Value = serde_json::from_slice(&receipt_bytes).map_err(|e| {
            io::Error::new(
                io::ErrorKind::InvalidData,
                format!(
                    "cached runtime at {} has corrupt receipt.json ({e}); remove it and retry",
                    dir.display()
                ),
            )
        })?;
        if receipt["version"].as_str() != Some(version)
            || receipt["archiveSha256"].as_str() != Some(sha256)
            || !is_runtime_root(dir)
        {
            return Err(io::Error::new(
                io::ErrorKind::InvalidData,
                format!(
                    "cached runtime at {} failed verification; remove it and retry",
                    dir.display()
                ),
            ));
        }
        Ok(Some(dir.to_path_buf()))
    }

    fn find_any_cached(cache_root: &Path, version: &str) -> io::Result<Option<(PathBuf, String)>> {
        let prefix = format!("{version}-");
        let mut entries: Vec<_> = fs::read_dir(cache_root)?.collect::<io::Result<Vec<_>>>()?;
        entries.sort_by_key(|e| e.file_name());
        for entry in entries {
            let name = entry.file_name().to_string_lossy().into_owned();
            if let Some(sha) = name.strip_prefix(&prefix)
                && is_valid_sha256(sha)
                && let Ok(Some(dir)) = check_cached(&entry.path(), version, sha)
            {
                return Ok(Some((dir, sha.to_string())));
            }
        }
        Ok(None)
    }

    fn create_private_dir_single(path: &Path) -> io::Result<()> {
        let mut builder = fs::DirBuilder::new();
        #[cfg(unix)]
        {
            use std::os::unix::fs::DirBuilderExt;
            builder.mode(0o700);
        }
        match builder.create(path) {
            Ok(()) => Ok(()),
            Err(e) if e.kind() == io::ErrorKind::AlreadyExists => {
                let meta = fs::symlink_metadata(path)?;
                if meta.file_type().is_symlink() || !meta.is_dir() {
                    return Err(io::Error::new(
                        io::ErrorKind::PermissionDenied,
                        format!("refusing non-directory or symlink at {}", path.display()),
                    ));
                }
                Ok(())
            }
            Err(e) => Err(e),
        }
    }

    /// Creates and validates the runtime cache root without ever following a symlink at `cache_root`
    /// or altering a shared directory's permissions. On Unix, rejects any ancestor directory that
    /// another local account could use to swap/rename the cache root.
    pub(super) fn ensure_private_cache_root(cache_root: &Path) -> io::Result<()> {
        // Reject a symlink at the cache root before touching any permissions or creating children.
        match fs::symlink_metadata(cache_root) {
            Ok(meta) if meta.file_type().is_symlink() => {
                return Err(io::Error::new(
                    io::ErrorKind::PermissionDenied,
                    format!("refusing symlink as runtime cache directory: {}", cache_root.display()),
                ));
            }
            Ok(meta) if !meta.is_dir() => {
                return Err(io::Error::new(
                    io::ErrorKind::InvalidInput,
                    format!("runtime cache path is not a directory: {}", cache_root.display()),
                ));
            }
            Ok(_) => {}
            Err(e) if e.kind() == io::ErrorKind::NotFound => {}
            Err(e) => return Err(e),
        }

        let mut cur = PathBuf::new();
        let mut comps = cache_root.components().peekable();
        while let Some(comp) = comps.next() {
            cur.push(comp);
            let is_leaf = comps.peek().is_none();
            match fs::symlink_metadata(&cur) {
                Ok(meta) => {
                    if is_leaf {
                        if meta.file_type().is_symlink() {
                            return Err(io::Error::new(
                                io::ErrorKind::PermissionDenied,
                                format!("refusing symlink as runtime cache directory: {}", cur.display()),
                            ));
                        }
                        if !meta.is_dir() {
                            return Err(io::Error::new(
                                io::ErrorKind::InvalidInput,
                                format!("runtime cache path is not a directory: {}", cur.display()),
                            ));
                        }
                    } else if meta.file_type().is_symlink() {
                        #[cfg(unix)]
                        {
                            use std::os::unix::fs::MetadataExt;
                            let euid = current_euid();
                            let uid = meta.uid();
                            if uid != 0 && uid != euid {
                                return Err(io::Error::new(
                                    io::ErrorKind::PermissionDenied,
                                    format!(
                                        "refusing runtime cache ancestor symlink owned by another account (uid {uid}): {}",
                                        cur.display()
                                    ),
                                ));
                            }
                            let target_meta = fs::metadata(&cur)?;
                            validate_ancestor_dir(&cur, &target_meta, euid)?;
                        }
                    } else {
                        #[cfg(unix)]
                        validate_ancestor_dir(&cur, &meta, current_euid())?;
                    }
                }
                Err(e) if e.kind() == io::ErrorKind::NotFound => {
                    create_private_dir_single(&cur)?;
                }
                Err(e) => return Err(e),
            }
        }

        let meta = fs::symlink_metadata(cache_root)?;
        if meta.file_type().is_symlink() {
            return Err(io::Error::new(
                io::ErrorKind::PermissionDenied,
                format!("refusing symlink as runtime cache directory: {}", cache_root.display()),
            ));
        }
        if !meta.is_dir() {
            return Err(io::Error::new(
                io::ErrorKind::InvalidInput,
                format!("runtime cache path is not a directory: {}", cache_root.display()),
            ));
        }
        #[cfg(unix)]
        {
            use std::os::unix::fs::{MetadataExt, PermissionsExt};
            let euid = current_euid();
            if meta.uid() != euid {
                return Err(io::Error::new(
                    io::ErrorKind::PermissionDenied,
                    format!(
                        "refusing runtime cache directory not owned by current user (uid {}): {}",
                        meta.uid(),
                        cache_root.display()
                    ),
                ));
            }
            let canonical = fs::canonicalize(cache_root)?;
            let mut anc = canonical.parent();
            while let Some(dir) = anc {
                let anc_meta = fs::metadata(dir)?;
                validate_ancestor_dir(dir, &anc_meta, euid)?;
                anc = dir.parent();
            }
            if meta.mode() & 0o077 != 0 {
                fs::set_permissions(cache_root, fs::Permissions::from_mode(0o700))?;
            }
        }
        Ok(())
    }

    pub(super) fn ensure_private_dir_below(base: &Path, rel: &Path) -> io::Result<()> {
        let mut parts = Vec::new();
        for comp in rel.components() {
            let std::path::Component::Normal(part) = comp else {
                return Err(io::Error::new(
                    io::ErrorKind::InvalidInput,
                    format!("unsafe directory path: {}", rel.display()),
                ));
            };
            validate_normal_component(part, rel)?;
            parts.push(part);
        }
        let mut cur = base.to_path_buf();
        for part in parts {
            cur.push(part);
            match fs::symlink_metadata(&cur) {
                Ok(meta) if meta.file_type().is_symlink() => {
                    return Err(io::Error::new(
                        io::ErrorKind::PermissionDenied,
                        format!("refusing symlink in staging directory: {}", cur.display()),
                    ));
                }
                Ok(meta) if !meta.is_dir() => {
                    return Err(io::Error::new(
                        io::ErrorKind::InvalidData,
                        format!("expected directory in staging tree: {}", cur.display()),
                    ));
                }
                Ok(_) => {}
                Err(e) if e.kind() == io::ErrorKind::NotFound => {
                    create_private_dir_single(&cur)?;
                }
                Err(e) => return Err(e),
            }
        }
        Ok(())
    }

    fn create_private_file(path: &Path) -> io::Result<File> {
        let mut opts = OpenOptions::new();
        opts.write(true).create_new(true);
        #[cfg(unix)]
        {
            use std::os::unix::fs::OpenOptionsExt;
            opts.mode(0o600);
        }
        opts.open(path)
    }

    fn fetch_bytes(url: &Url, max_bytes: u64) -> io::Result<Vec<u8>> {
        let mut out = Vec::new();
        fetch_into(url, max_bytes, &mut out)?;
        Ok(out)
    }

    fn fetch_into(url: &Url, max_bytes: u64, dest: &mut impl Write) -> io::Result<String> {
        validate_release_url(url, true)?;
        if url.scheme() == "file" {
            let path = url.to_file_path().map_err(|()| {
                io::Error::new(
                    io::ErrorKind::InvalidInput,
                    format!("invalid file:// release URL: {url}"),
                )
            })?;
            let mut file = File::open(&path)?;
            return copy_hashed(&mut file, dest, max_bytes);
        }

        let agent = ureq::Agent::config_builder()
            .timeout_global(Some(Duration::from_secs(120)))
            .max_redirects(0)
            .http_status_as_error(false)
            .build()
            .new_agent();

        let mut current = url.clone();
        for hop in 0..=MAX_REDIRECTS {
            validate_release_url(&current, false)?;
            let response = agent
                .get(current.as_str())
                .call()
                .map_err(|e| io::Error::other(format!("downloading {current}: {e}")))?;
            let status = response.status().as_u16();
            if matches!(status, 301 | 302 | 303 | 307 | 308) {
                if hop == MAX_REDIRECTS {
                    return Err(io::Error::other(format!("excessive redirects downloading {url}")));
                }
                let next = response
                    .headers()
                    .get("location")
                    .and_then(|v| v.to_str().ok())
                    .ok_or_else(|| io::Error::other(format!("redirect without Location header from {current}")))?;
                current = current
                    .join(next)
                    .map_err(|e| io::Error::other(format!("invalid redirect {next:?}: {e}")))?;
                continue;
            }
            if !(200..300).contains(&status) {
                return Err(io::Error::other(format!(
                    "runtime archive unavailable (HTTP {status}): {url}"
                )));
            }
            let mut reader = response.into_body().into_reader();
            return copy_hashed(&mut reader, dest, max_bytes);
        }
        Err(io::Error::other(format!("excessive redirects downloading {url}")))
    }

    fn copy_hashed(reader: &mut impl Read, dest: &mut impl Write, max_bytes: u64) -> io::Result<String> {
        let mut buf = [0u8; 64 * 1024];
        let mut hasher = Sha256::new();
        let mut total: u64 = 0;
        loop {
            let n = reader.read(&mut buf)?;
            if n == 0 {
                break;
            }
            total = total
                .checked_add(n as u64)
                .ok_or_else(|| io::Error::new(io::ErrorKind::InvalidData, "download size overflow"))?;
            if total > max_bytes {
                return Err(io::Error::new(
                    io::ErrorKind::InvalidData,
                    format!("download exceeds maximum size of {max_bytes} bytes"),
                ));
            }
            hasher.update(&buf[..n]);
            dest.write_all(&buf[..n])?;
        }
        Ok(crate::hex(hasher.finalize()))
    }

    fn unique_name(prefix: &str) -> String {
        static COUNTER: AtomicU64 = AtomicU64::new(0);
        let nanos = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .map(|d| d.as_nanos())
            .unwrap_or_default();
        format!(
            ".{prefix}-{}-{nanos}-{}",
            std::process::id(),
            COUNTER.fetch_add(1, Ordering::Relaxed)
        )
    }

    pub(super) fn fetch_and_install(
        cache_root: &Path,
        base: &Url,
        name: &str,
        expected_sha256: &str,
    ) -> io::Result<PathBuf> {
        let target = cache_root.join(format!("{VERSION}-{expected_sha256}"));
        let archive_url = base
            .join(name)
            .map_err(|e| io::Error::new(io::ErrorKind::InvalidInput, e.to_string()))?;
        let tmp_archive = cache_root.join(unique_name("download"));
        let stage = cache_root.join(unique_name("stage"));

        let install_result = (|| -> io::Result<()> {
            {
                let mut file = create_private_file(&tmp_archive)?;
                let actual_sha256 = fetch_into(&archive_url, MAX_ARCHIVE_BYTES, &mut file)?;
                file.flush()?;
                if actual_sha256 != expected_sha256 {
                    return Err(io::Error::new(
                        io::ErrorKind::InvalidData,
                        format!(
                            "SHA-256 checksum mismatch for {name}: expected {expected_sha256}, got {actual_sha256}"
                        ),
                    ));
                }
            }
            create_private_dir_single(&stage)?;
            let archive_file = File::open(&tmp_archive)?;
            extract_tar_gz(archive_file, &stage)?;
            if !is_runtime_root(&stage) {
                return Err(io::Error::new(
                    io::ErrorKind::InvalidData,
                    format!(
                        "{name} does not contain a complete SpacePress PHP runtime (requires SpacePress/, wp-plugin/, identity/, admin/, spacepress-plugin/)"
                    ),
                ));
            }
            let receipt = serde_json::json!({
                "version": VERSION,
                "archiveSha256": expected_sha256,
            });
            let mut receipt_file = create_private_file(&stage.join("receipt.json"))?;
            receipt_file.write_all((serde_json::to_string_pretty(&receipt).expect("json") + "\n").as_bytes())?;
            receipt_file.flush()?;

            match fs::rename(&stage, &target) {
                Ok(()) => Ok(()),
                Err(_) if target.is_dir() => {
                    // Another process finished installing this exact verified version first.
                    let _ = fs::remove_dir_all(&stage);
                    Ok(())
                }
                Err(e) => Err(e),
            }
        })();

        let _ = fs::remove_file(&tmp_archive);
        if install_result.is_err() {
            let _ = fs::remove_dir_all(&stage);
            install_result?;
        }

        check_cached(&target, VERSION, expected_sha256)?.ok_or_else(|| {
            io::Error::other(format!(
                "runtime cache disappeared during installation at {}",
                target.display()
            ))
        })
    }

    fn checked_padded_size(size: u64) -> io::Result<u64> {
        if size > MAX_EXTRACTED_BYTES {
            return Err(io::Error::new(
                io::ErrorKind::InvalidData,
                "runtime archive entry exceeds maximum size",
            ));
        }
        let pad = (512 - (size % 512)) % 512;
        size.checked_add(pad)
            .ok_or_else(|| io::Error::new(io::ErrorKind::InvalidData, "archive entry size overflow"))
    }

    /// Strict POSIX ustar / PAX / GNU-longname `.tar.gz` extractor.
    /// Allows only regular files and directories with validated relative paths; rejects symlinks,
    /// hardlinks, device nodes, path traversal, truncated streams, and oversized archives.
    pub(super) fn extract_tar_gz(reader: impl Read, dest: &Path) -> io::Result<()> {
        let mut gz = MultiGzDecoder::new(reader);
        let mut header = [0u8; 512];
        let mut total_bytes: u64 = 0;
        let mut consumed_bytes: u64 = 0;
        let mut file_count: usize = 0;
        let mut pax_path: Option<String> = None;
        let mut gnu_long_name: Option<String> = None;

        let mut charge_stream = |bytes: u64| -> io::Result<()> {
            consumed_bytes = consumed_bytes
                .checked_add(bytes)
                .ok_or_else(|| io::Error::new(io::ErrorKind::InvalidData, "archive stream size overflow"))?;
            if consumed_bytes > MAX_EXTRACTED_BYTES {
                return Err(io::Error::new(
                    io::ErrorKind::InvalidData,
                    "runtime archive exceeds maximum payload size",
                ));
            }
            Ok(())
        };

        loop {
            if !read_block(&mut gz, &mut header)? {
                return Err(io::Error::new(
                    io::ErrorKind::UnexpectedEof,
                    "truncated tar archive: missing end-of-archive zero blocks",
                ));
            }
            charge_stream(512)?;
            if header.iter().all(|&b| b == 0) {
                if pax_path.is_some() || gnu_long_name.is_some() {
                    return Err(io::Error::new(
                        io::ErrorKind::InvalidData,
                        "dangling PAX/GNU extended header at end of tar archive",
                    ));
                }
                // Standard tar end-of-archive marker requires two consecutive 512-byte zero blocks.
                if !read_block(&mut gz, &mut header)? {
                    return Err(io::Error::new(
                        io::ErrorKind::UnexpectedEof,
                        "truncated tar end-of-archive marker: expected two zero blocks",
                    ));
                }
                charge_stream(512)?;
                if !header.iter().all(|&b| b == 0) {
                    return Err(io::Error::new(
                        io::ErrorKind::InvalidData,
                        "corrupt tar end-of-archive marker: second block is not zero",
                    ));
                }
                // Drain remaining decompressed bytes under the budget so MultiGzDecoder verifies
                // every gzip member's CRC32/ISIZE trailer and rejects malformed trailing bytes
                // while permitting standard trailing tar zero padding.
                let mut tail = [0u8; 4096];
                loop {
                    let n = gz.read(&mut tail)?;
                    if n == 0 {
                        break;
                    }
                    charge_stream(n as u64)?;
                    if tail[..n].iter().any(|&b| b != 0) {
                        return Err(io::Error::new(
                            io::ErrorKind::InvalidData,
                            "unexpected non-zero trailing data after tar end-of-archive marker",
                        ));
                    }
                }
                return Ok(());
            }
            verify_tar_checksum(&header)?;

            let size = parse_tar_size(&header[124..136])?;
            let padded_size = checked_padded_size(size)?;
            let pad = padded_size - size;
            charge_stream(padded_size)?;
            let typeflag = header[156];

            match typeflag {
                // PAX extended header for next entry (`x`) or global (`g`)
                b'x' | b'g' => {
                    if size > 1024 * 1024 {
                        return Err(io::Error::new(io::ErrorKind::InvalidData, "PAX header too large"));
                    }
                    let mut payload = vec![0u8; size as usize];
                    gz.read_exact(&mut payload)?;
                    skip_exact(&mut gz, pad)?;
                    if typeflag == b'x' {
                        pax_path = parse_pax_path(&payload)?;
                    }
                }
                // GNU LongName (`L`)
                b'L' => {
                    if size > 64 * 1024 {
                        return Err(io::Error::new(io::ErrorKind::InvalidData, "GNU long name too large"));
                    }
                    let mut payload = vec![0u8; size as usize];
                    gz.read_exact(&mut payload)?;
                    skip_exact(&mut gz, pad)?;
                    while payload.last() == Some(&0) {
                        payload.pop();
                    }
                    gnu_long_name = Some(String::from_utf8(payload).map_err(|_| {
                        io::Error::new(io::ErrorKind::InvalidData, "non-UTF-8 GNU long name in tar archive")
                    })?);
                }
                // Directory (`5`)
                b'5' => {
                    let raw = entry_path(&header, pax_path.take(), gnu_long_name.take())?;
                    skip_exact(&mut gz, padded_size)?;
                    let trimmed = raw.trim_start_matches("./").trim_end_matches('/');
                    if trimmed.is_empty() || trimmed == "." {
                        continue;
                    }
                    let rel = validate_rel_path(trimmed)?;
                    ensure_private_dir_below(dest, rel)?;
                }
                // Regular file (`0` or `\0`)
                b'0' | 0 => {
                    let raw = entry_path(&header, pax_path.take(), gnu_long_name.take())?;
                    let trimmed = raw.trim_start_matches("./");
                    let rel = validate_rel_path(trimmed)?;
                    file_count += 1;
                    if file_count > MAX_EXTRACTED_FILES {
                        return Err(io::Error::new(
                            io::ErrorKind::InvalidData,
                            "runtime archive exceeds maximum file count",
                        ));
                    }
                    total_bytes = total_bytes
                        .checked_add(size)
                        .ok_or_else(|| io::Error::new(io::ErrorKind::InvalidData, "extracted size overflow"))?;
                    if total_bytes > MAX_EXTRACTED_BYTES {
                        return Err(io::Error::new(
                            io::ErrorKind::InvalidData,
                            "runtime archive exceeds maximum extracted size",
                        ));
                    }
                    if let Some(parent) = rel.parent()
                        && !parent.as_os_str().is_empty()
                    {
                        ensure_private_dir_below(dest, parent)?;
                    }
                    let target = dest.join(rel);
                    let mut out = create_private_file(&target)?;
                    let mut limited = (&mut gz).take(size);
                    let written = io::copy(&mut limited, &mut out)?;
                    if written != size {
                        return Err(io::Error::new(
                            io::ErrorKind::UnexpectedEof,
                            "truncated entry in runtime archive",
                        ));
                    }
                    out.flush()?;
                    skip_exact(&mut gz, pad)?;
                }
                other => {
                    return Err(io::Error::new(
                        io::ErrorKind::InvalidData,
                        format!(
                            "refusing unsupported tar entry type {:?} in runtime archive",
                            other as char
                        ),
                    ));
                }
            }
        }
    }

    fn read_block(reader: &mut impl Read, buf: &mut [u8; 512]) -> io::Result<bool> {
        let mut offset = 0;
        while offset < buf.len() {
            let n = reader.read(&mut buf[offset..])?;
            if n == 0 {
                if offset == 0 {
                    return Ok(false);
                }
                return Err(io::Error::new(
                    io::ErrorKind::UnexpectedEof,
                    "truncated tar header in runtime archive",
                ));
            }
            offset += n;
        }
        Ok(true)
    }

    fn skip_exact(reader: &mut impl Read, mut remaining: u64) -> io::Result<()> {
        let mut sink = [0u8; 4096];
        while remaining > 0 {
            let chunk = remaining.min(sink.len() as u64) as usize;
            reader.read_exact(&mut sink[..chunk])?;
            remaining -= chunk as u64;
        }
        Ok(())
    }

    fn verify_tar_checksum(header: &[u8; 512]) -> io::Result<()> {
        let stored = parse_tar_octal(&header[148..156])?;
        let mut unsigned_sum: u64 = 0;
        let mut signed_sum: i64 = 0;
        for (i, &b) in header.iter().enumerate() {
            let val = if (148..156).contains(&i) { b' ' } else { b };
            unsigned_sum += u64::from(val);
            signed_sum += i64::from(val as i8);
        }
        if stored == unsigned_sum || (signed_sum >= 0 && stored == signed_sum as u64) {
            Ok(())
        } else {
            Err(io::Error::new(
                io::ErrorKind::InvalidData,
                "corrupt tar header checksum in runtime archive",
            ))
        }
    }

    fn parse_tar_octal(field: &[u8]) -> io::Result<u64> {
        let trimmed = field.split(|&b| b == 0).next().unwrap_or(field);
        let text = std::str::from_utf8(trimmed)
            .map_err(|_| io::Error::new(io::ErrorKind::InvalidData, "invalid tar octal field"))?
            .trim();
        if text.is_empty() {
            return Ok(0);
        }
        u64::from_str_radix(text, 8)
            .map_err(|_| io::Error::new(io::ErrorKind::InvalidData, format!("invalid tar octal {text:?}")))
    }

    pub(super) fn parse_tar_size(field: &[u8]) -> io::Result<u64> {
        // GNU base-256 extension (high bit set; bit 6 is the two's-complement sign bit).
        if let Some(&first) = field.first()
            && first & 0x80 != 0
        {
            if first & 0x40 != 0 {
                return Err(io::Error::new(
                    io::ErrorKind::InvalidData,
                    "negative GNU tar size in runtime archive",
                ));
            }
            let mut val = u64::from(first & 0x3f);
            for &b in &field[1..] {
                val = val
                    .checked_mul(256)
                    .and_then(|v| v.checked_add(u64::from(b)))
                    .ok_or_else(|| io::Error::new(io::ErrorKind::InvalidData, "tar size overflow"))?;
            }
            return Ok(val);
        }
        parse_tar_octal(field)
    }

    fn cstr(field: &[u8]) -> io::Result<&str> {
        let end = field.iter().position(|&b| b == 0).unwrap_or(field.len());
        std::str::from_utf8(&field[..end])
            .map_err(|_| io::Error::new(io::ErrorKind::InvalidData, "non-UTF-8 path in tar archive"))
    }

    fn entry_path(header: &[u8; 512], pax: Option<String>, gnu: Option<String>) -> io::Result<String> {
        if let Some(p) = pax {
            return Ok(p);
        }
        if let Some(g) = gnu {
            return Ok(g);
        }
        let name = cstr(&header[0..100])?;
        let prefix = cstr(&header[345..500])?;
        if prefix.is_empty() {
            Ok(name.to_string())
        } else {
            Ok(format!("{prefix}/{name}"))
        }
    }

    fn parse_pax_path(payload: &[u8]) -> io::Result<Option<String>> {
        let mut cursor = payload;
        let mut found = None;
        while !cursor.is_empty() {
            let Some(space) = cursor.iter().position(|&b| b == b' ') else {
                return Err(io::Error::new(io::ErrorKind::InvalidData, "malformed PAX record"));
            };
            let len: usize = std::str::from_utf8(&cursor[..space])
                .ok()
                .and_then(|s| s.parse().ok())
                .ok_or_else(|| io::Error::new(io::ErrorKind::InvalidData, "invalid PAX record length"))?;
            if len <= space + 1 || len > cursor.len() {
                return Err(io::Error::new(io::ErrorKind::InvalidData, "truncated PAX record"));
            }
            let record = &cursor[space + 1..len];
            let record = record.strip_suffix(b"\n").unwrap_or(record);
            if let Some(value) = record.strip_prefix(b"path=") {
                found = Some(
                    String::from_utf8(value.to_vec())
                        .map_err(|_| io::Error::new(io::ErrorKind::InvalidData, "non-UTF-8 PAX path"))?,
                );
            }
            cursor = &cursor[len..];
        }
        Ok(found)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn resolves_local_checkout_runtime_offline() {
        let dir = resolve_runtime_dir().expect("local checkout runtime");
        assert!(dir.join("SpacePress/bootstrap.php").is_file());
        assert!(dir.join("wp-plugin/spacepress-runtime.php").is_file());
        let bytes = read_file("wp-plugin/spacepress-runtime.php")
            .unwrap()
            .expect("runtime plugin template");
        assert!(String::from_utf8_lossy(&bytes).contains("SpacePress Runtime"));
    }

    #[test]
    fn rejects_path_traversal_in_read_file() {
        assert!(read_file("../Cargo.toml").is_err());
        assert!(read_file("/etc/passwd").is_err());
        assert!(read_file("SpacePress/../../Cargo.toml").is_err());
    }

    #[test]
    fn should_skip_retains_vendor_license_markdown_and_drops_docs() {
        assert!(!should_skip(
            Path::new("SpacePress/vendor-prefixed/wp-php-toolkit/markdown/LICENSE.md"),
            "LICENSE.md"
        ));
        assert!(!should_skip(
            Path::new("SpacePress/vendor-prefixed/nette/utils/license.md"),
            "license.md"
        ));
        assert!(!should_skip(
            Path::new("SpacePress/vendor-prefixed/pkg/COPYING.md"),
            "COPYING.md"
        ));
        assert!(!should_skip(
            Path::new("SpacePress/vendor-prefixed/pkg/NOTICE.md"),
            "NOTICE.md"
        ));
        assert!(should_skip(
            Path::new("SpacePress/vendor-prefixed/wp-php-toolkit/markdown/README.md"),
            "README.md"
        ));
        assert!(should_skip(
            Path::new("SpacePress/vendor-prefixed/pkg/CHANGELOG.md"),
            "CHANGELOG.md"
        ));
        assert!(should_skip(
            Path::new("admin/upstream-inventory.json"),
            "upstream-inventory.json"
        ));
    }

    #[test]
    fn invalidated_cached_resolution_evicts_without_deadlock_and_recovers() {
        let work = tempfile::tempdir().unwrap();
        let root = work.path().join("runtime");
        for marker in REQUIRED_RUNTIME_MARKERS {
            let full = root.join(marker);
            std::fs::create_dir_all(full.parent().unwrap()).unwrap();
            std::fs::write(&full, "<?php\n").unwrap();
        }

        let key = ResolutionKey {
            runtime_dir: Some(root.as_os_str().to_os_string()),
            release_base_url: None,
            cache_dir: None,
            xdg_cache_home: None,
            local_app_data: None,
            home: None,
            sp_offline: None,
            npm_offline: None,
        };

        assert_eq!(resolve_runtime_dir_for_key(key.clone(), None).unwrap(), root);

        // Removing a required marker invalidates the cached entry; the next lookup must evict it
        // without deadlocking on the resolver mutex and return NotFound.
        let marker = root.join("identity/spacepress-identity.php");
        std::fs::remove_file(&marker).unwrap();
        let err = resolve_runtime_dir_for_key(key.clone(), None).unwrap_err();
        assert_eq!(err.kind(), io::ErrorKind::NotFound, "{err}");

        // Restoring the marker allows the subsequent lookup to succeed again.
        std::fs::write(&marker, "<?php\n").unwrap();
        assert_eq!(resolve_runtime_dir_for_key(key, None).unwrap(), root);
    }

    #[cfg(unix)]
    #[test]
    fn rejects_symlinked_directory_below_runtime_root() {
        use std::os::unix::fs::symlink;

        let work = tempfile::tempdir().unwrap();
        let root = work.path().join("runtime");
        let outside = work.path().join("outside");
        std::fs::create_dir_all(root.join("SpacePress")).unwrap();
        std::fs::create_dir_all(root.join("wp-plugin")).unwrap();
        std::fs::create_dir_all(root.join("admin")).unwrap();
        std::fs::create_dir_all(root.join("spacepress-plugin")).unwrap();
        std::fs::create_dir_all(&outside).unwrap();
        std::fs::write(root.join("SpacePress/bootstrap.php"), "<?php\n").unwrap();
        std::fs::write(root.join("wp-plugin/spacepress-runtime.php"), "<?php\n").unwrap();
        std::fs::write(root.join("admin/spacepress-admin.php"), "<?php\n").unwrap();
        std::fs::write(root.join("spacepress-plugin/spacepress.php"), "<?php\n").unwrap();
        std::fs::write(outside.join("spacepress-identity.php"), "<?php // outside\n").unwrap();
        symlink(&outside, root.join("identity")).unwrap();

        assert!(!is_runtime_root(&root));
        assert_eq!(
            read_file_from(&root, "identity/spacepress-identity.php")
                .unwrap_err()
                .kind(),
            io::ErrorKind::PermissionDenied
        );
        assert_eq!(
            collect_tree_from(&root, "identity").unwrap_err().kind(),
            io::ErrorKind::PermissionDenied
        );
    }

    #[cfg(unix)]
    #[test]
    fn collect_tree_from_rejects_backslash_and_drive_prefix_filenames() {
        for bad_name in ["a\\b.php", "a\\..\\..\\escape.php", "C:escape.php"] {
            let work = tempfile::tempdir().unwrap();
            let root = work.path().join("runtime");
            std::fs::create_dir_all(root.join("SpacePress")).unwrap();
            std::fs::write(root.join("SpacePress/bootstrap.php"), "<?php\n").unwrap();
            std::fs::write(root.join("SpacePress").join(bad_name), "<?php\n").unwrap();

            let err = collect_tree_from(&root, "SpacePress").unwrap_err();
            assert_eq!(
                err.kind(),
                io::ErrorKind::InvalidInput,
                "expected InvalidInput for {bad_name:?}, got {err}"
            );
        }

        // Control: ordinary nested relative files are collected with `/` separators.
        let work = tempfile::tempdir().unwrap();
        let root = work.path().join("runtime");
        std::fs::create_dir_all(root.join("SpacePress/sub")).unwrap();
        std::fs::write(root.join("SpacePress/sub/ok.php"), "<?php\n").unwrap();
        let files = collect_tree_from(&root, "SpacePress").unwrap();
        assert_eq!(files, vec![("SpacePress/sub/ok.php".to_string(), b"<?php\n".to_vec())]);
    }

    #[cfg(feature = "cli")]
    mod archive_tests {
        use super::super::download::{
            ensure_private_cache_root, ensure_private_dir_below, extract_tar_gz, fetch_and_install, parse_tar_size,
        };
        use super::super::{ResolutionKey, resolve_runtime_dir_for_key};
        use flate2::Compression;
        use flate2::write::GzEncoder;
        use sha2::{Digest, Sha256};
        use std::io::Write;
        use url::Url;

        fn write_tar_entry_raw_size(tar: &mut Vec<u8>, path: &str, typeflag: u8, size_field: [u8; 12], data: &[u8]) {
            let mut header = [0u8; 512];
            let short = &path.as_bytes()[..path.len().min(99)];
            header[..short.len()].copy_from_slice(short);
            header[100..108].copy_from_slice(b"0000644\0");
            header[108..116].copy_from_slice(b"0000000\0");
            header[116..124].copy_from_slice(b"0000000\0");
            header[124..136].copy_from_slice(&size_field);
            header[136..148].copy_from_slice(b"00000000000\0");
            header[148..156].copy_from_slice(b"        ");
            header[156] = typeflag;
            header[257..263].copy_from_slice(b"ustar\0");
            header[263..265].copy_from_slice(b"00");
            let sum: u32 = header.iter().map(|&b| u32::from(b)).sum();
            let cksum = format!("{sum:06o}\0 ");
            header[148..156].copy_from_slice(cksum.as_bytes());
            tar.extend_from_slice(&header);
            tar.extend_from_slice(data);
            let pad = (512 - (data.len() % 512)) % 512;
            tar.extend(std::iter::repeat_n(0u8, pad));
        }

        fn write_tar_entry(tar: &mut Vec<u8>, path: &str, typeflag: u8, data: &[u8]) {
            if path.len() > 100 {
                // Emit PAX extended header with `path=<path>\n`
                let body_no_len = format!(" path={path}\n");
                let mut total = body_no_len.len() + 1;
                loop {
                    let record = format!("{total}{body_no_len}");
                    if record.len() == total {
                        write_tar_entry(tar, "PaxHeader", b'x', record.as_bytes());
                        break;
                    }
                    total = record.len();
                }
            }
            let size_oct = format!("{:011o}\0", data.len());
            let mut field = [0u8; 12];
            field.copy_from_slice(size_oct.as_bytes());
            write_tar_entry_raw_size(tar, path, typeflag, field, data);
        }

        fn gzip_bytes(tar: &[u8]) -> Vec<u8> {
            let mut enc = GzEncoder::new(Vec::new(), Compression::default());
            enc.write_all(tar).unwrap();
            enc.finish().unwrap()
        }

        fn make_tar_gz(entries: &[(&str, u8, &[u8])]) -> Vec<u8> {
            let mut tar = Vec::new();
            for &(path, typeflag, data) in entries {
                write_tar_entry(&mut tar, path, typeflag, data);
            }
            tar.extend(std::iter::repeat_n(0u8, 1024));
            gzip_bytes(&tar)
        }

        #[test]
        fn downloads_verifies_extracts_and_caches_with_owner_only_permissions() {
            let work = tempfile::tempdir().unwrap();
            let mirror = work.path().join("mirror");
            let cache = work.path().join("cache");
            std::fs::create_dir_all(&mirror).unwrap();
            ensure_private_cache_root(&cache).unwrap();

            let long_path = format!("SpacePress/vendor-prefixed/{}/deep-module-file.php", "a".repeat(90));
            let archive_bytes = make_tar_gz(&[
                ("SpacePress/bootstrap.php", b'0', b"<?php // bootstrap\n"),
                ("wp-plugin/spacepress-runtime.php", b'0', b"<?php // runtime\n"),
                ("identity/spacepress-identity.php", b'0', b"<?php // identity\n"),
                ("admin/spacepress-admin.php", b'0', b"<?php // admin\n"),
                ("spacepress-plugin/spacepress.php", b'0', b"<?php // plugin\n"),
                (&long_path, b'0', b"<?php // long path\n"),
            ]);
            let sha = crate::hex(Sha256::digest(&archive_bytes));
            let name = super::super::archive_name();
            std::fs::write(mirror.join(&name), &archive_bytes).unwrap();

            let base = Url::from_directory_path(&mirror).unwrap();
            let installed = fetch_and_install(&cache, &base, &name, &sha).unwrap();
            assert_eq!(installed, cache.join(format!("{}-{sha}", super::super::VERSION)));
            assert!(installed.join("SpacePress/bootstrap.php").is_file());
            assert!(installed.join(&long_path).is_file());
            assert!(installed.join("receipt.json").is_file());

            #[cfg(unix)]
            {
                use std::os::unix::fs::PermissionsExt;
                let dir_mode = std::fs::metadata(&installed).unwrap().permissions().mode() & 0o777;
                assert_eq!(dir_mode, 0o700, "cached runtime directory must be owner-only");
                let file_mode = std::fs::metadata(installed.join("SpacePress/bootstrap.php"))
                    .unwrap()
                    .permissions()
                    .mode()
                    & 0o777;
                assert_eq!(file_mode, 0o600, "cached runtime files must be owner-only");
            }

            // Wrong SHA-256 is refused and leaves nothing installed.
            let bad_sha = "0".repeat(64);
            let err = fetch_and_install(&cache, &base, &name, &bad_sha).unwrap_err();
            assert!(err.to_string().contains("checksum mismatch"), "{err}");
            assert!(!cache.join(format!("{}-{bad_sha}", super::super::VERSION)).exists());

            // Archive missing required identity/ or admin/ plugins is refused.
            let incomplete = make_tar_gz(&[
                ("SpacePress/bootstrap.php", b'0', b"<?php\n"),
                ("wp-plugin/spacepress-runtime.php", b'0', b"<?php\n"),
            ]);
            let incomplete_sha = crate::hex(Sha256::digest(&incomplete));
            let incomplete_name = "incomplete.tar.gz";
            std::fs::write(mirror.join(incomplete_name), &incomplete).unwrap();
            let err = fetch_and_install(&cache, &base, incomplete_name, &incomplete_sha).unwrap_err();
            assert!(err.to_string().contains("complete SpacePress PHP runtime"), "{err}");
        }

        #[test]
        fn unpinned_resolution_reuses_in_process_cache_without_refetching_receipt() {
            let work = tempfile::tempdir().unwrap();
            let mirror = work.path().join("mirror");
            let cache = work.path().join("cache");
            std::fs::create_dir_all(&mirror).unwrap();

            let archive_bytes = make_tar_gz(&[
                ("SpacePress/bootstrap.php", b'0', b"<?php\n"),
                ("wp-plugin/spacepress-runtime.php", b'0', b"<?php\n"),
                ("identity/spacepress-identity.php", b'0', b"<?php\n"),
                ("admin/spacepress-admin.php", b'0', b"<?php\n"),
                ("spacepress-plugin/spacepress.php", b'0', b"<?php\n"),
            ]);
            let sha = crate::hex(Sha256::digest(&archive_bytes));
            let name = super::super::archive_name();
            std::fs::write(mirror.join(&name), &archive_bytes).unwrap();
            std::fs::write(mirror.join(format!("{name}.sha256")), format!("{sha}  {name}\n")).unwrap();

            let base = Url::from_directory_path(&mirror).unwrap();
            let key = ResolutionKey {
                runtime_dir: None,
                release_base_url: Some(base.as_str().into()),
                cache_dir: Some(cache.as_os_str().to_os_string()),
                xdg_cache_home: None,
                local_app_data: None,
                home: None,
                sp_offline: None,
                npm_offline: None,
            };

            let first = resolve_runtime_dir_for_key(key.clone(), None).unwrap();
            // Remove the receipt from the mirror; a second lookup in the same process must not
            // re-request it.
            std::fs::remove_file(mirror.join(format!("{name}.sha256"))).unwrap();
            let second = resolve_runtime_dir_for_key(key, None).unwrap();
            assert_eq!(first, second);
        }

        #[cfg(unix)]
        #[test]
        fn rejects_cache_root_symlink_without_changing_target_permissions() {
            use std::os::unix::fs::{PermissionsExt, symlink};

            let work = tempfile::tempdir().unwrap();
            let shared = work.path().join("shared");
            std::fs::create_dir(&shared).unwrap();
            std::fs::set_permissions(&shared, std::fs::Permissions::from_mode(0o755)).unwrap();

            let link = work.path().join("cache-link");
            symlink(&shared, &link).unwrap();

            let err = ensure_private_cache_root(&link).unwrap_err();
            assert_eq!(err.kind(), std::io::ErrorKind::PermissionDenied);
            let mode = std::fs::metadata(&shared).unwrap().permissions().mode() & 0o777;
            assert_eq!(mode, 0o755, "symlink target permissions must remain unchanged");
        }

        #[cfg(unix)]
        #[test]
        fn rejects_cache_root_under_writable_non_sticky_ancestor() {
            use std::os::unix::fs::PermissionsExt;

            let work = tempfile::tempdir().unwrap();
            let shared_parent = work.path().join("shared-parent");
            std::fs::create_dir(&shared_parent).unwrap();
            std::fs::set_permissions(&shared_parent, std::fs::Permissions::from_mode(0o777)).unwrap();

            let cache = shared_parent.join("runtime-cache");
            let err = ensure_private_cache_root(&cache).unwrap_err();
            assert_eq!(err.kind(), std::io::ErrorKind::PermissionDenied);
            assert!(!cache.exists(), "unsafe cache directory must not be created");
        }

        #[test]
        fn refuses_path_traversal_and_symlinks_in_tar_gz() {
            let dest = tempfile::tempdir().unwrap();
            let traversal = make_tar_gz(&[("../escape.php", b'0', b"<?php")]);
            assert!(extract_tar_gz(traversal.as_slice(), dest.path()).is_err());

            let symlink = make_tar_gz(&[("SpacePress/link.php", b'2', b"")]);
            let err = extract_tar_gz(symlink.as_slice(), dest.path()).unwrap_err();
            assert!(err.to_string().contains("unsupported tar entry"), "{err}");
        }

        #[test]
        fn refuses_windows_drive_prefixes_and_backslashes_in_tar_gz() {
            for bad in ["C:escape", "sub/C:escape", r"a\b"] {
                let dest = tempfile::tempdir().unwrap();
                let file_archive = make_tar_gz(&[(bad, b'0', b"<?php\n")]);
                let err = extract_tar_gz(file_archive.as_slice(), dest.path()).unwrap_err();
                assert_eq!(
                    err.kind(),
                    std::io::ErrorKind::InvalidInput,
                    "regular file {bad:?} must fail with InvalidInput, got {err}"
                );
                assert!(
                    std::fs::read_dir(dest.path()).unwrap().next().is_none(),
                    "regular file {bad:?} must not create any staging entries"
                );

                let dir_entry = format!("{bad}/");
                let dir_archive = make_tar_gz(&[(&dir_entry, b'5', b"")]);
                let err = extract_tar_gz(dir_archive.as_slice(), dest.path()).unwrap_err();
                assert_eq!(
                    err.kind(),
                    std::io::ErrorKind::InvalidInput,
                    "directory {dir_entry:?} must fail with InvalidInput, got {err}"
                );
                assert!(
                    std::fs::read_dir(dest.path()).unwrap().next().is_none(),
                    "directory {dir_entry:?} must not create any staging entries"
                );

                let err = ensure_private_dir_below(dest.path(), std::path::Path::new(bad)).unwrap_err();
                assert_eq!(
                    err.kind(),
                    std::io::ErrorKind::InvalidInput,
                    "ensure_private_dir_below({bad:?}) must fail with InvalidInput, got {err}"
                );
                assert!(
                    std::fs::read_dir(dest.path()).unwrap().next().is_none(),
                    "ensure_private_dir_below({bad:?}) must not create parent directories before rejecting"
                );
            }

            // Control: ordinary nested relative directory + file still extract cleanly.
            let dest = tempfile::tempdir().unwrap();
            let valid = make_tar_gz(&[("sub/nested/", b'5', b""), ("sub/nested/ok.php", b'0', b"<?php\n")]);
            extract_tar_gz(valid.as_slice(), dest.path()).unwrap();
            assert!(dest.path().join("sub/nested/ok.php").is_file());
        }

        #[test]
        fn validates_tar_end_blocks_and_gzip_trailer() {
            let mut single_file = Vec::new();
            write_tar_entry(&mut single_file, "SpacePress/bootstrap.php", b'0', b"<?php\n");

            // 0 zero blocks (EOF at header boundary) -> rejected.
            let no_end = gzip_bytes(&single_file);
            let dest = tempfile::tempdir().unwrap();
            assert!(extract_tar_gz(no_end.as_slice(), dest.path()).is_err());

            // Only 1 zero block -> rejected.
            let mut one_zero = single_file.clone();
            one_zero.extend(std::iter::repeat_n(0u8, 512));
            let dest = tempfile::tempdir().unwrap();
            assert!(extract_tar_gz(gzip_bytes(&one_zero).as_slice(), dest.path()).is_err());

            // Non-zero second block -> rejected.
            let mut bad_second = one_zero.clone();
            let mut nonzero = [0u8; 512];
            nonzero[0] = 1;
            bad_second.extend_from_slice(&nonzero);
            let dest = tempfile::tempdir().unwrap();
            assert!(extract_tar_gz(gzip_bytes(&bad_second).as_slice(), dest.path()).is_err());

            // Valid 2 zero blocks + trailing zero padding (10 KiB record padding) -> accepted.
            let mut padded = single_file.clone();
            padded.extend(std::iter::repeat_n(0u8, 1024 + 4096));
            let valid_gz = gzip_bytes(&padded);
            let dest = tempfile::tempdir().unwrap();
            extract_tar_gz(valid_gz.as_slice(), dest.path()).unwrap();
            assert!(dest.path().join("SpacePress/bootstrap.php").is_file());

            // Corrupted gzip CRC32 trailer -> rejected.
            let mut bad_crc = valid_gz.clone();
            let len = bad_crc.len();
            bad_crc[len - 5] ^= 0xff;
            let dest = tempfile::tempdir().unwrap();
            assert!(extract_tar_gz(bad_crc.as_slice(), dest.path()).is_err());

            // Valid first gzip member followed by raw trailing garbage -> rejected.
            let mut trailing_garbage = valid_gz.clone();
            trailing_garbage.extend_from_slice(b"not-a-gzip-member");
            let dest = tempfile::tempdir().unwrap();
            assert!(extract_tar_gz(trailing_garbage.as_slice(), dest.path()).is_err());

            // Valid first gzip member followed by truncated second gzip header -> rejected.
            let mut truncated_second = valid_gz.clone();
            truncated_second.extend_from_slice(&[0x1f, 0x8b, 0x08]);
            let dest = tempfile::tempdir().unwrap();
            assert!(extract_tar_gz(truncated_second.as_slice(), dest.path()).is_err());

            // Valid first gzip member followed by a corrupted second gzip member -> rejected.
            let mut bad_second_member = gzip_bytes(&[0u8; 512]);
            let second_len = bad_second_member.len();
            bad_second_member[second_len - 5] ^= 0xff;
            let mut concatenated_bad = valid_gz.clone();
            concatenated_bad.extend_from_slice(&bad_second_member);
            let dest = tempfile::tempdir().unwrap();
            assert!(extract_tar_gz(concatenated_bad.as_slice(), dest.path()).is_err());

            // Valid first gzip member followed by a second gzip member with non-zero bytes -> rejected.
            let mut concatenated_nonzero = valid_gz;
            concatenated_nonzero.extend_from_slice(&gzip_bytes(b"extra-payload"));
            let dest = tempfile::tempdir().unwrap();
            assert!(extract_tar_gz(concatenated_nonzero.as_slice(), dest.path()).is_err());

            // Valid multi-member gzip (file in member 1, tar end blocks + zero padding in member 2) -> accepted.
            let mut multi_member = gzip_bytes(&single_file);
            multi_member.extend_from_slice(&gzip_bytes(&vec![0u8; 1024 + 512]));
            let dest = tempfile::tempdir().unwrap();
            extract_tar_gz(multi_member.as_slice(), dest.path()).unwrap();
            assert!(dest.path().join("SpacePress/bootstrap.php").is_file());
        }

        #[test]
        fn rejects_gnu_tar_size_overflow_negative_and_oversized_directory_payload() {
            // Valid positive GNU base-256 size (256).
            assert_eq!(
                parse_tar_size(&[0x80, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0x01, 0x00]).unwrap(),
                256
            );
            // Overflow: 2^64 must not wrap to 0.
            assert!(parse_tar_size(&[0x80, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0]).is_err());
            // Overflow in first byte low 6 bits.
            assert!(parse_tar_size(&[0x81, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]).is_err());
            // Negative GNU base-256 size (-1).
            assert!(parse_tar_size(&[0xff; 12]).is_err());

            // GNU base-256 u64::MAX in archive header must return an error without panicking.
            let mut tar = Vec::new();
            let u64_max = [0x80, 0, 0, 0, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff];
            write_tar_entry_raw_size(&mut tar, "SpacePress/big.php", b'0', u64_max, b"");
            tar.extend(std::iter::repeat_n(0u8, 1024));
            let dest = tempfile::tempdir().unwrap();
            assert!(extract_tar_gz(gzip_bytes(&tar).as_slice(), dest.path()).is_err());

            // Oversized directory payload must be rejected before reading/skipping.
            let mut dir_tar = Vec::new();
            let dir_huge = [0x80, 0, 0, 0, 0, 0, 0, 0, 0x20, 0, 0, 0]; // 512 MiB
            write_tar_entry_raw_size(&mut dir_tar, "SpacePress/", b'5', dir_huge, b"");
            dir_tar.extend(std::iter::repeat_n(0u8, 1024));
            let dest = tempfile::tempdir().unwrap();
            assert!(extract_tar_gz(gzip_bytes(&dir_tar).as_slice(), dest.path()).is_err());
        }
    }
}
