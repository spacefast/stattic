//! Hardlink-based materialization of finalized Space outputs into the box's
//! canonical `/wp-content/uploads/` layout:
//!
//! - `<uploads_root>/a/<path>` — global immutable content-hashed assets shared
//!   across all versions and aliases (hardlinked once from finalized CAS blobs,
//!   skipped when already present).
//! - `<uploads_root>/v/<tag>/<path>` — version-scoped static and prerendered
//!   outputs (hardlinked from finalized `files/`, atomically renamed into place).
//! - `<uploads_root>/c` — relative symlink `v/<tag>` flipped in one `rename()`
//!   syscall on live promotion or rollback.
//!
//! One Atomic box backs one Space, so paths never include a Space ID.

use std::collections::{BTreeMap, BTreeSet};
use std::fs;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicU64, Ordering};

use crate::finalize::{
    create_dir_all, invalid, invalid_error, remove_any, validate_relative_path, FileMeta,
    FinalizeError, Result,
};
use crate::serving_paths::{carries_hex_digest, is_private_serving_path};
use crate::storage::blob_path;

static TMP_LINK_SEQ: AtomicU64 = AtomicU64::new(0);

const SHORT_DIGEST_BYTES: usize = 12;
const BASE64URL_ALPHABET: &[u8; 64] =
    b"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_";
const IMMUTABLE_DIR_PREFIXES: &[&str] = &[
    "_next/static/",
    "_astro/",
    "spacepress-styles/assets/",
    "typedpress-styles/assets/",
];
const UPLOADS_ASSETS_STRIP_PREFIX: &str = "wp-content/uploads/a/";
const SPACEPRESS_PUBLIC_ASSET_EXTENSIONS: &[&str] = &[
    "js",
    "mjs",
    "css",
    "svg",
    "png",
    "jpg",
    "jpeg",
    "webp",
    "avif",
    "gif",
    "ico",
    "woff",
    "woff2",
    "ttf",
    "otf",
    "eot",
    "wasm",
    "webmanifest",
];

#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct UploadsMirrorStats {
    pub linked_assets: usize,
    pub reused_assets: usize,
    pub version_files: usize,
}

#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct UploadsPruneStats {
    pub removed_versions: usize,
    pub cleaned_leftovers: usize,
    pub kept_versions: usize,
}

#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct UploadsAssetPruneStats {
    pub removed_assets: usize,
    pub kept_assets: usize,
}

fn is_spacepress_public_asset_path(rel_path: &str) -> bool {
    if is_private_serving_path(rel_path) || validate_relative_path(rel_path).is_err() {
        return false;
    }
    let Some(ext) = Path::new(rel_path).extension().and_then(|e| e.to_str()) else {
        return false;
    };
    let lower = ext.to_ascii_lowercase();
    SPACEPRESS_PUBLIC_ASSET_EXTENSIONS.contains(&lower.as_str())
}

fn validate_version_tag(tag: &str) -> Result<()> {
    let bytes = tag.as_bytes();
    let valid = !bytes.is_empty()
        && bytes.len() <= 128
        && bytes[0].is_ascii_alphanumeric()
        && bytes
            .iter()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'.' | b'_' | b'-'))
        && !tag.contains("..");
    if !valid {
        return invalid(
            "uploads_version_tag_invalid",
            format!("Invalid uploads version tag: {tag}"),
        );
    }
    Ok(())
}

fn encode_base64url_12(bytes: &[u8; SHORT_DIGEST_BYTES]) -> String {
    let mut out = String::with_capacity(16);
    for chunk in bytes.as_chunks::<3>().0 {
        let triple = ((chunk[0] as u32) << 16) | ((chunk[1] as u32) << 8) | (chunk[2] as u32);
        out.push(BASE64URL_ALPHABET[((triple >> 18) & 0x3f) as usize] as char);
        out.push(BASE64URL_ALPHABET[((triple >> 12) & 0x3f) as usize] as char);
        out.push(BASE64URL_ALPHABET[((triple >> 6) & 0x3f) as usize] as char);
        out.push(BASE64URL_ALPHABET[(triple & 0x3f) as usize] as char);
    }
    out
}

/// Short, URL-safe content-addressed filename matching TypeScript's
/// `shortImmutableAssetName` in `@spacefast/common/utils/uploads-layout`.
pub fn short_immutable_asset_name(sha256_hex: &str, extension: &str) -> Result<String> {
    if sha256_hex.len() != 64 || !sha256_hex.bytes().all(|byte| byte.is_ascii_hexdigit()) {
        return invalid(
            "uploads_asset_digest_invalid",
            "Expected a 64-character hex SHA-256 digest.",
        );
    }
    let mut prefix = [0u8; SHORT_DIGEST_BYTES];
    for (index, slot) in prefix.iter_mut().enumerate() {
        let pair = &sha256_hex[index * 2..index * 2 + 2];
        *slot = u8::from_str_radix(pair, 16).map_err(|_| {
            invalid_error(
                "uploads_asset_digest_invalid",
                "Expected a 64-character hex SHA-256 digest.",
            )
        })?;
    }
    let token = encode_base64url_12(&prefix);
    if extension.is_empty() {
        return Ok(token);
    }
    let trimmed = extension.strip_prefix('.').unwrap_or(extension);
    if trimmed.is_empty()
        || trimmed.len() > 12
        || !trimmed.bytes().all(|byte| byte.is_ascii_alphanumeric())
    {
        return invalid(
            "uploads_asset_extension_invalid",
            format!("Invalid immutable asset extension: {extension}"),
        );
    }
    Ok(format!("{token}.{}", trimmed.to_ascii_lowercase()))
}

/// Whether a filename inside a framework build-asset directory (`assets/` for
/// Vite/TanStack Start or any leading-underscore dir such as `_custom/` for
/// custom Astro `build.assets`) carries a base64url/alphanumeric content hash
/// (e.g. `assets/index-BOTm1z7I.js`, `_custom/hero.D4xKq9_z.css`).
fn carries_framework_asset_hash(rel_path: &str) -> bool {
    let Some((first_dir, rest)) = rel_path.split_once('/') else {
        return false;
    };
    if first_dir != "assets" && !first_dir.starts_with('_') {
        return false;
    }
    let name = rest.rsplit('/').next().unwrap_or(rest);
    let Some((stem, ext)) = name.rsplit_once('.') else {
        return false;
    };
    let lower_ext = ext.to_ascii_lowercase();
    if !SPACEPRESS_PUBLIC_ASSET_EXTENSIONS.contains(&lower_ext.as_str()) {
        return false;
    }
    let Some((_, token)) = stem.rsplit_once(['-', '.']) else {
        return false;
    };
    if token.len() < 8
        || token.len() > 32
        || !token
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || b == b'_' || b == b'-')
    {
        return false;
    }
    let has_digit = token.bytes().any(|b| b.is_ascii_digit());
    let has_upper = token.bytes().any(|b| b.is_ascii_uppercase());
    let has_lower = token.bytes().any(|b| b.is_ascii_lowercase());
    let is_hex = token.bytes().all(|b| b.is_ascii_hexdigit());
    // Require either pure hex digest (e.g. `a1b2c3d4`) or mixed-case base64url
    // with digits (Vite/Rollup `[hash]`, e.g. `BOTm1z7I`, `D4xKq9_z`), rejecting
    // human suffixes like `bg-1920x1080` or `hero-summer2024`.
    (is_hex && has_digit && (has_lower || has_upper)) || (has_digit && has_upper && has_lower)
}

/// Whether `rel_path` (project-relative, POSIX slashes) is safe to place in the
/// global `/wp-content/uploads/a/` pool shared across versions and aliases.
pub fn is_immutable_asset_path(rel_path: &str, explicit_immutable: &BTreeSet<String>) -> bool {
    let stripped = rel_path
        .strip_prefix(UPLOADS_ASSETS_STRIP_PREFIX)
        .unwrap_or(rel_path);
    if explicit_immutable.contains(rel_path) || explicit_immutable.contains(stripped) {
        return true;
    }
    if IMMUTABLE_DIR_PREFIXES
        .iter()
        .any(|prefix| stripped.starts_with(prefix))
    {
        return true;
    }
    if carries_framework_asset_hash(stripped) {
        return true;
    }
    let name = stripped.rsplit('/').next().unwrap_or(stripped);
    carries_hex_digest(name)
}

fn hardlink_or_copy(source: &Path, target: &Path) -> Result<()> {
    if let Some(parent) = target.parent() {
        create_dir_all(parent)?;
    }
    match fs::hard_link(source, target) {
        Ok(()) => Ok(()),
        Err(link_err) if link_err.kind() == std::io::ErrorKind::AlreadyExists => {
            Err(FinalizeError::Io {
                path: target.to_path_buf(),
                source: link_err,
            })
        }
        Err(_) => {
            // Never open or truncate an existing inode on copy fallback: create
            // a brand-new inode with `O_CREAT | O_EXCL` (`create_new(true)`).
            let mut src = fs::File::open(source).map_err(|source_err| FinalizeError::Io {
                path: source.to_path_buf(),
                source: source_err,
            })?;
            let mut dst = fs::OpenOptions::new()
                .write(true)
                .create_new(true)
                .open(target)
                .map_err(|source_err| FinalizeError::Io {
                    path: target.to_path_buf(),
                    source: source_err,
                })?;
            std::io::copy(&mut src, &mut dst).map_err(|source_err| FinalizeError::Io {
                path: target.to_path_buf(),
                source: source_err,
            })?;
            Ok(())
        }
    }
}

fn should_relink_orphan_target(source: &Path, target: &Path) -> bool {
    #[cfg(unix)]
    {
        use std::os::unix::fs::MetadataExt;
        if let (Ok(src_meta), Ok(dst_meta)) = (fs::metadata(source), fs::symlink_metadata(target)) {
            return dst_meta.is_file()
                && dst_meta.nlink() <= 1
                && src_meta.dev() == dst_meta.dev()
                && src_meta.ino() != dst_meta.ino();
        }
    }
    #[cfg(not(unix))]
    {
        let _ = (source, target);
    }
    false
}

fn files_have_same_bytes(left: &Path, right: &Path) -> bool {
    use std::io::Read;

    let (Ok(left_meta), Ok(right_meta)) = (fs::metadata(left), fs::metadata(right)) else {
        return false;
    };
    #[cfg(unix)]
    {
        use std::os::unix::fs::MetadataExt;
        if left_meta.dev() == right_meta.dev() && left_meta.ino() == right_meta.ino() {
            return true;
        }
    }
    if left_meta.len() != right_meta.len() {
        return false;
    }
    let (Ok(mut left_file), Ok(mut right_file)) = (fs::File::open(left), fs::File::open(right))
    else {
        return false;
    };
    let mut left_buf = [0u8; 64 * 1024];
    let mut right_buf = [0u8; 64 * 1024];
    loop {
        let Ok(n_left) = left_file.read(&mut left_buf) else {
            return false;
        };
        if n_left == 0 {
            let Ok(n_right) = right_file.read(&mut right_buf[..1]) else {
                return false;
            };
            return n_right == 0;
        }
        if right_file.read_exact(&mut right_buf[..n_left]).is_err() {
            return false;
        }
        if left_buf[..n_left] != right_buf[..n_left] {
            return false;
        }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum PlaceAssetOutcome {
    Linked,
    Reused,
    SkippedConflict,
}

fn remove_pooled_target(target: &Path) -> Result<()> {
    if let Err(err) = fs::remove_file(target) {
        if err.kind() != std::io::ErrorKind::NotFound {
            return Err(FinalizeError::Io {
                path: target.to_path_buf(),
                source: err,
            });
        }
    }
    Ok(())
}

fn record_asset_conflict(conflict_marker: &Path, target: &Path) -> Result<()> {
    if let Some(conflict_parent) = conflict_marker.parent() {
        create_dir_all(conflict_parent)?;
    }
    fs::write(conflict_marker, b"").map_err(|source| FinalizeError::Io {
        path: conflict_marker.to_path_buf(),
        source,
    })?;
    remove_pooled_target(target)
}

/// Place an immutable blob into `<assets_root>/<asset_rel>` without overwriting
/// differing content under concurrent finalizes.
///
/// Uses non-overwriting `fs::hard_link(&tmp, &target)` for fresh placements (and
/// only uses `fs::rename` when re-linking an existing `nlink <= 1` file whose
/// bytes already matched). If an existing target has *different* bytes (a
/// non-content-addressed filename colliding across versions), we persist a
/// permanent conflict tombstone under `<assets_root>/.conflicts/<asset_rel>`
/// before unlinking `<target>`: once a path has mutated bytes under the same
/// name it is provably not content-addressed, so keeping it out of the shared
/// immutable `a/` pool (falling back to version-scoped serving) is intentional.
fn place_immutable_file(
    assets_root: &Path,
    asset_rel: &str,
    source: &Path,
) -> Result<PlaceAssetOutcome> {
    let conflict_marker = assets_root.join(".conflicts").join(asset_rel);
    let target = assets_root.join(asset_rel);
    if fs::symlink_metadata(&conflict_marker).is_ok() {
        // Ensure no target lingers if a prior attempt or concurrent finalize left it behind.
        remove_pooled_target(&target)?;
        return Ok(PlaceAssetOutcome::SkippedConflict);
    }
    let mut relinking_orphan = false;
    if fs::symlink_metadata(&target).is_ok() {
        if !files_have_same_bytes(source, &target) {
            record_asset_conflict(&conflict_marker, &target)?;
            return Ok(PlaceAssetOutcome::SkippedConflict);
        }
        if !should_relink_orphan_target(source, &target) {
            return Ok(PlaceAssetOutcome::Reused);
        }
        relinking_orphan = true;
    }
    let parent = target.parent().ok_or_else(|| {
        invalid_error(
            "uploads_target_invalid",
            "Immutable asset target has no parent directory.",
        )
    })?;
    create_dir_all(parent)?;
    let seq = TMP_LINK_SEQ.fetch_add(1, Ordering::Relaxed);
    let nanos = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map(|d| d.as_nanos())
        .unwrap_or(0);
    let tmp = parent.join(format!(".sf-a-{}-{nanos}-{seq}", std::process::id()));
    let _ = fs::remove_file(&tmp);
    if let Err(err) = hardlink_or_copy(source, &tmp) {
        let _ = fs::remove_file(&tmp);
        return Err(err);
    }
    let placed = if relinking_orphan {
        fs::rename(&tmp, &target)
    } else {
        // Non-overwriting link: fails with `AlreadyExists` if a concurrent
        // finalize placed `<target>` first, so differing bytes are never
        // silently overwritten.
        let link_res = fs::hard_link(&tmp, &target);
        let _ = fs::remove_file(&tmp);
        link_res
    };
    if let Err(err) = placed {
        let _ = fs::remove_file(&tmp);
        if err.kind() == std::io::ErrorKind::AlreadyExists || fs::symlink_metadata(&target).is_ok()
        {
            if !files_have_same_bytes(source, &target) {
                record_asset_conflict(&conflict_marker, &target)?;
                return Ok(PlaceAssetOutcome::SkippedConflict);
            }
            return Ok(PlaceAssetOutcome::Reused);
        }
        return Err(FinalizeError::Io {
            path: target,
            source: err,
        });
    }
    // Re-check after placement in case a concurrent finalize recorded a conflict
    // tombstone while we were linking.
    if fs::symlink_metadata(&conflict_marker).is_ok() {
        remove_pooled_target(&target)?;
        return Ok(PlaceAssetOutcome::SkippedConflict);
    }
    Ok(PlaceAssetOutcome::Linked)
}

fn walk_regular_files(
    root: &Path,
    dir: &Path,
    visit: &mut dyn FnMut(&str, &Path) -> Result<()>,
) -> Result<()> {
    let entries = fs::read_dir(dir).map_err(|source| FinalizeError::Io {
        path: dir.to_path_buf(),
        source,
    })?;
    for entry in entries {
        let entry = entry.map_err(|source| FinalizeError::Io {
            path: dir.to_path_buf(),
            source,
        })?;
        let file_type = entry.file_type().map_err(|source| FinalizeError::Io {
            path: entry.path(),
            source,
        })?;
        let path = entry.path();
        if file_type.is_dir() {
            walk_regular_files(root, &path, visit)?;
        } else if file_type.is_file() {
            let rel = path
                .strip_prefix(root)
                .map_err(|_| {
                    invalid_error(
                        "uploads_walk_invalid",
                        "SpacePress client file escaped client root.",
                    )
                })?
                .to_string_lossy()
                .replace('\\', "/");
            visit(&rel, &path)?;
        }
    }
    Ok(())
}

fn is_uploads_public_path(rel_path: &str, public_paths: &BTreeSet<String>) -> bool {
    public_paths.contains(rel_path)
        && !is_private_serving_path(rel_path)
        && !rel_path.starts_with("__spacefast/")
}

pub struct UploadsMirrorInput<'a> {
    pub uploads_root: &'a Path,
    pub version_tag: &'a str,
    pub blobs_root: &'a Path,
    pub files: &'a BTreeMap<String, FileMeta>,
    pub public_paths: &'a BTreeSet<String>,
    pub explicit_immutable: &'a BTreeSet<String>,
    /// Paths whose served bytes differ across channel template variants; kept
    /// out of the channel-shared `a/` pool while still mirrored into `v/<tag>/`.
    pub variant_overridden_paths: &'a BTreeSet<String>,
    pub spacepress_compiled_dir: Option<&'a Path>,
}

/// Hardlink finalized public files from the Space's CAS (`blobs_root`) into
/// `<uploads_root>/a/` (global immutable assets) and
/// `<uploads_root>/v/<version_tag>/` (version-scoped static files).
///
/// Only files in the finalizer's authoritative `public_paths` set are
/// materialized; `serving.private_sources`, Zero/SpacePress private paths, and
/// `__spacefast/` internals never touch `/wp-content/uploads/`.
pub fn materialize_uploads_tree(input: &UploadsMirrorInput<'_>) -> Result<UploadsMirrorStats> {
    let UploadsMirrorInput {
        uploads_root,
        version_tag,
        blobs_root,
        files,
        public_paths,
        explicit_immutable,
        variant_overridden_paths,
        spacepress_compiled_dir,
    } = input;
    validate_version_tag(version_tag)?;
    let assets_root = uploads_root.join("a");
    let versions_root = uploads_root.join("v");
    create_dir_all(&assets_root)?;
    create_dir_all(&versions_root)?;

    let mut stats = UploadsMirrorStats::default();

    // Pass 1: Global content-hashed immutable assets (`<uploads_root>/a/<rel>`).
    for (rel_path, meta) in *files {
        if !is_uploads_public_path(rel_path, public_paths) {
            continue;
        }
        let asset_rel = rel_path
            .strip_prefix(UPLOADS_ASSETS_STRIP_PREFIX)
            .unwrap_or(rel_path);
        if validate_relative_path(asset_rel).is_err() {
            continue;
        }
        if variant_overridden_paths.contains(rel_path) {
            // Withdraw any previously pooled copy so a path that became
            // channel-specific cannot keep serving stale bytes from `a/`.
            let target = assets_root.join(asset_rel);
            if fs::symlink_metadata(&target).is_ok() {
                let conflict_marker = assets_root.join(".conflicts").join(asset_rel);
                record_asset_conflict(&conflict_marker, &target)?;
            }
            continue;
        }
        if !is_immutable_asset_path(rel_path, explicit_immutable) {
            continue;
        }
        let source = blob_path(blobs_root, &meta.sha256);
        if !source.is_file() {
            continue;
        }
        match place_immutable_file(&assets_root, asset_rel, &source)? {
            PlaceAssetOutcome::Linked => stats.linked_assets += 1,
            PlaceAssetOutcome::Reused => stats.reused_assets += 1,
            PlaceAssetOutcome::SkippedConflict => {}
        }
    }

    // SpacePress compiled client bundles (`client/*`) and browser store assets
    // (`store/{app,runtime}/*`) from `.zero-compiled` / `.spacepress-compiled`
    // join the global immutable pool under `<uploads_root>/a/sp/`.
    if let Some(compiled_dir) = *spacepress_compiled_dir {
        let client_dir = compiled_dir.join("client");
        if client_dir.is_dir() {
            walk_regular_files(&client_dir, &client_dir, &mut |rel, source| {
                if !is_spacepress_public_asset_path(rel) {
                    return Ok(());
                }
                let sp_rel = format!("sp/{rel}");
                match place_immutable_file(&assets_root, &sp_rel, source)? {
                    PlaceAssetOutcome::Linked => stats.linked_assets += 1,
                    PlaceAssetOutcome::Reused => stats.reused_assets += 1,
                    PlaceAssetOutcome::SkippedConflict => {}
                }
                Ok(())
            })?;
        }
        let store_dir = compiled_dir.join("store");
        if store_dir.is_dir() {
            for sub in ["runtime", "app"] {
                let sub_dir = store_dir.join(sub);
                if !sub_dir.is_dir() {
                    continue;
                }
                walk_regular_files(&store_dir, &sub_dir, &mut |rel, source| {
                    if !is_spacepress_public_asset_path(rel) {
                        return Ok(());
                    }
                    let sp_rel = format!("sp/{rel}");
                    match place_immutable_file(&assets_root, &sp_rel, source)? {
                        PlaceAssetOutcome::Linked => stats.linked_assets += 1,
                        PlaceAssetOutcome::Reused => stats.reused_assets += 1,
                        PlaceAssetOutcome::SkippedConflict => {}
                    }
                    Ok(())
                })?;
            }
        }
    }

    // Pass 2: Version-scoped static outputs (`<uploads_root>/v/<version_tag>/`).
    let version_target = versions_root.join(version_tag);
    if !version_target.exists() {
        let seq = TMP_LINK_SEQ.fetch_add(1, Ordering::Relaxed);
        let stage_dir = versions_root.join(format!(
            ".{version_tag}.staging-{}-{seq}",
            std::process::id()
        ));
        remove_any(&stage_dir)?;
        create_dir_all(&stage_dir)?;

        let stage_result = (|| -> Result<usize> {
            let mut count = 0usize;
            for (rel_path, meta) in *files {
                if !is_uploads_public_path(rel_path, public_paths)
                    || rel_path.starts_with(UPLOADS_ASSETS_STRIP_PREFIX)
                {
                    continue;
                }
                if validate_relative_path(rel_path).is_err() {
                    continue;
                }
                let source = blob_path(blobs_root, &meta.sha256);
                if !source.is_file() {
                    continue;
                }
                let target = stage_dir.join(rel_path);
                hardlink_or_copy(&source, &target)?;
                count += 1;
            }
            Ok(count)
        })();

        match stage_result {
            Ok(count) => {
                if let Err(err) = fs::rename(&stage_dir, &version_target) {
                    let _ = remove_any(&stage_dir);
                    if !version_target.exists() {
                        return Err(FinalizeError::Io {
                            path: version_target,
                            source: err,
                        });
                    }
                }
                stats.version_files = count;
            }
            Err(err) => {
                let _ = remove_any(&stage_dir);
                return Err(err);
            }
        }
    }

    Ok(stats)
}

/// Atomically flip `<uploads_root>/c` to the relative symlink `v/<version_tag>`
/// in a single `rename()` syscall.
#[cfg(unix)]
pub fn activate_uploads_live_link(uploads_root: &Path, version_tag: &str) -> Result<PathBuf> {
    validate_version_tag(version_tag)?;
    let target_dir = uploads_root.join("v").join(version_tag);
    if !target_dir.is_dir() {
        return invalid(
            "uploads_version_missing",
            format!("Uploads version directory v/{version_tag} does not exist."),
        );
    }
    let relative_target = format!("v/{version_tag}");
    let seq = TMP_LINK_SEQ.fetch_add(1, Ordering::Relaxed);
    let tmp_link = uploads_root.join(format!(".c.{}-{seq}.tmp", std::process::id()));
    let _ = fs::remove_file(&tmp_link);
    std::os::unix::fs::symlink(&relative_target, &tmp_link).map_err(|source| {
        FinalizeError::Io {
            path: tmp_link.clone(),
            source,
        }
    })?;
    let live_link = uploads_root.join("c");
    if let Err(source) = fs::rename(&tmp_link, &live_link) {
        let _ = fs::remove_file(&tmp_link);
        return Err(FinalizeError::Io {
            path: live_link,
            source,
        });
    }
    Ok(live_link)
}

fn active_uploads_version_tag(uploads_root: &Path) -> Option<String> {
    let target = fs::read_link(uploads_root.join("c")).ok()?;
    let target_str = target.to_string_lossy();
    let tag = target_str.strip_prefix("v/")?;
    validate_version_tag(tag).ok()?;
    Some(tag.to_string())
}

/// Prune retired `<uploads_root>/v/<tag>` directories while preserving:
/// - Every tag in `keep_tags`
/// - The active `<uploads_root>/c -> v/<tag>` symlink target (even if omitted from `keep_tags`)
/// - Any in-flight `.staging-*` directories
///
/// Each retired directory is atomically renamed to `.pruned-<tag>-<pid>-<seq>`
/// before recursive deletion so concurrent Nginx readers never see a half-removed
/// directory, and leftover `.pruned-*` directories from interrupted runs are
/// cleaned up. Never touches `<uploads_root>/a/`.
pub fn prune_retired_uploads_versions(
    uploads_root: &Path,
    keep_tags: &BTreeSet<String>,
) -> Result<UploadsPruneStats> {
    let versions_root = uploads_root.join("v");
    if !versions_root.is_dir() {
        return Ok(UploadsPruneStats::default());
    }

    let mut protected = keep_tags.clone();
    if let Some(active) = active_uploads_version_tag(uploads_root) {
        protected.insert(active);
    }

    let mut stats = UploadsPruneStats::default();
    let entries = fs::read_dir(&versions_root).map_err(|source| FinalizeError::Io {
        path: versions_root.clone(),
        source,
    })?;
    for entry in entries {
        let entry = entry.map_err(|source| FinalizeError::Io {
            path: versions_root.clone(),
            source,
        })?;
        let name = entry.file_name();
        let name_str = name.to_string_lossy();
        let path = entry.path();
        if name_str.starts_with(".pruned-") {
            remove_any(&path)?;
            stats.cleaned_leftovers += 1;
            continue;
        }
        if name_str.starts_with('.') {
            continue;
        }
        if validate_version_tag(&name_str).is_err() || protected.contains(name_str.as_ref()) {
            stats.kept_versions += 1;
            continue;
        }
        let seq = TMP_LINK_SEQ.fetch_add(1, Ordering::Relaxed);
        let trash = versions_root.join(format!(".pruned-{name_str}-{}-{seq}", std::process::id()));
        if fs::rename(&path, &trash).is_ok() {
            remove_any(&trash)?;
            stats.removed_versions += 1;
        }
    }
    Ok(stats)
}

#[cfg(unix)]
fn prune_orphan_assets_dir(
    assets_root: &Path,
    dir: &Path,
    referenced_rel_paths: &BTreeSet<String>,
    stats: &mut UploadsAssetPruneStats,
) -> Result<()> {
    use std::os::unix::fs::MetadataExt;

    let entries = fs::read_dir(dir).map_err(|source| FinalizeError::Io {
        path: dir.to_path_buf(),
        source,
    })?;
    for entry in entries {
        let entry = entry.map_err(|source| FinalizeError::Io {
            path: dir.to_path_buf(),
            source,
        })?;
        // Mirror PHP orphan GC: never touch dot-prefixed entries (`.conflicts/`
        // tombstones or in-flight `.sf-a-*` temp files).
        if entry.file_name().to_string_lossy().starts_with('.') {
            continue;
        }
        let path = entry.path();
        let meta = fs::symlink_metadata(&path).map_err(|source| FinalizeError::Io {
            path: path.clone(),
            source,
        })?;
        if meta.is_dir() {
            prune_orphan_assets_dir(assets_root, &path, referenced_rel_paths, stats)?;
            let _ = fs::remove_dir(&path);
            continue;
        }
        if !meta.is_file() {
            continue;
        }
        let rel = path
            .strip_prefix(assets_root)
            .map(|p| p.to_string_lossy().replace('\\', "/"))
            .unwrap_or_default();
        if referenced_rel_paths.contains(&rel) || meta.nlink() > 1 {
            stats.kept_assets += 1;
            continue;
        }
        if fs::remove_file(&path).is_ok() {
            stats.removed_assets += 1;
        }
    }
    Ok(())
}

/// Reclaim orphaned files under `<uploads_root>/a/` whose CAS hardlinks have
/// already been garbage-collected (`nlink == 1`) and that are not in
/// `referenced_rel_paths`. Files still hardlinked in the CAS (`nlink > 1`) cost
/// zero extra bytes and are always preserved.
#[cfg(unix)]
pub fn prune_orphan_uploads_assets(
    uploads_root: &Path,
    referenced_rel_paths: &BTreeSet<String>,
) -> Result<UploadsAssetPruneStats> {
    let assets_root = uploads_root.join("a");
    if !assets_root.is_dir() {
        return Ok(UploadsAssetPruneStats::default());
    }
    let mut stats = UploadsAssetPruneStats::default();
    prune_orphan_assets_dir(&assets_root, &assets_root, referenced_rel_paths, &mut stats)?;
    Ok(stats)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::finalize::file_meta;
    use crate::storage::put_blob;
    #[cfg(unix)]
    use std::os::unix::fs::MetadataExt;

    fn write_blob(blobs: &Path, rel_path: &str, bytes: &[u8]) -> FileMeta {
        put_blob(blobs, bytes).unwrap();
        file_meta(rel_path, bytes, None)
    }

    #[test]
    fn short_immutable_asset_name_matches_ts_base64url_contract() {
        // 0123456789abcdef01234567 -> base64url = "ASNFZ4mrze8BI0Vn"
        let digest = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef";
        let name = short_immutable_asset_name(digest, ".CSS").unwrap();
        assert_eq!(name, "ASNFZ4mrze8BI0Vn.css");
        assert!(short_immutable_asset_name("short", ".js").is_err());
        assert!(short_immutable_asset_name(digest, "../evil").is_err());
    }

    #[cfg(unix)]
    #[test]
    fn materializes_hardlinked_immutable_assets_version_tree_and_atomic_live_symlink() {
        let temp = tempfile::tempdir().unwrap();
        let uploads = temp.path().join("wp-content/uploads");
        let blobs = temp.path().join("spaces/s/blobs");
        let sp_compiled = temp.path().join("versions/v1/.spacepress-compiled");
        let sp_client = sp_compiled.join("client");
        let sp_store_runtime = sp_compiled.join("store/runtime/rev1");
        fs::create_dir_all(&sp_client).unwrap();
        fs::create_dir_all(&sp_store_runtime).unwrap();
        fs::write(sp_client.join("island.1a2b3c4d.js"), b"export default 1").unwrap();
        fs::write(sp_store_runtime.join("bundle.9a8b7c6d.css"), b"body{}").unwrap();
        // PHP files inside SpacePress store must never land in public uploads.
        fs::write(sp_store_runtime.join("bootstrap.php"), b"<?php echo 1;").unwrap();

        let mut v1_files = BTreeMap::new();
        let index_v1 = write_blob(&blobs, "index.html", b"<h1>v1</h1>");
        let chunk = write_blob(&blobs, "_next/static/chunks/9f2a1b3c.js", b"console.log(1)");
        let astro_css = write_blob(&blobs, "_astro/hero.a1b2c3d4.css", b"body{}");
        let vite_chunk = write_blob(&blobs, "assets/index-BOTm1z7I.js", b"console.log('vite')");
        let confidential = write_blob(&blobs, "confidential.html", b"<h1>secret</h1>");
        let worker_bundle = write_blob(
            &blobs,
            "__spacefast/functions/bundles/worker/bundle.json",
            b"{}",
        );
        let secret_php = write_blob(&blobs, "secret.php", b"<?php echo 1;");
        v1_files.insert("index.html".into(), index_v1.clone());
        v1_files.insert("_next/static/chunks/9f2a1b3c.js".into(), chunk.clone());
        v1_files.insert("_astro/hero.a1b2c3d4.css".into(), astro_css);
        v1_files.insert("assets/index-BOTm1z7I.js".into(), vite_chunk.clone());
        v1_files.insert("confidential.html".into(), confidential);
        v1_files.insert(
            "__spacefast/functions/bundles/worker/bundle.json".into(),
            worker_bundle,
        );
        v1_files.insert("secret.php".into(), secret_php);

        // `confidential.html` is excluded from `public_paths` (e.g. `serving.private_sources`).
        let v1_public: BTreeSet<String> = [
            "index.html",
            "_next/static/chunks/9f2a1b3c.js",
            "_astro/hero.a1b2c3d4.css",
            "assets/index-BOTm1z7I.js",
            "__spacefast/functions/bundles/worker/bundle.json",
            "secret.php",
        ]
        .into_iter()
        .map(String::from)
        .collect();

        let empty_set = BTreeSet::new();
        let stats1 = materialize_uploads_tree(&UploadsMirrorInput {
            uploads_root: &uploads,
            version_tag: "1",
            blobs_root: &blobs,
            files: &v1_files,
            public_paths: &v1_public,
            explicit_immutable: &empty_set,
            variant_overridden_paths: &empty_set,
            spacepress_compiled_dir: Some(&sp_compiled),
        })
        .unwrap();
        assert_eq!(stats1.linked_assets, 5);
        assert_eq!(stats1.reused_assets, 0);
        assert_eq!(stats1.version_files, 4);

        // Private, withheld (`private_sources`), and PHP paths never land in public uploads.
        assert!(!uploads.join("v/1/confidential.html").exists());
        assert!(!uploads.join("v/1/secret.php").exists());
        assert!(!uploads
            .join("v/1/__spacefast/functions/bundles/worker/bundle.json")
            .exists());
        assert!(!uploads.join("a/sp/runtime/rev1/bootstrap.php").exists());
        // Vite base64url hashed assets under `assets/` join the global `a/` pool.
        assert_eq!(
            fs::metadata(blob_path(&blobs, &vite_chunk.sha256))
                .unwrap()
                .ino(),
            fs::metadata(uploads.join("a/assets/index-BOTm1z7I.js"))
                .unwrap()
                .ino()
        );
        assert_eq!(
            fs::metadata(sp_store_runtime.join("bundle.9a8b7c6d.css"))
                .unwrap()
                .ino(),
            fs::metadata(uploads.join("a/sp/runtime/rev1/bundle.9a8b7c6d.css"))
                .unwrap()
                .ino()
        );

        // Hardlinks share the exact same inode as the CAS blob (zero extra disk bytes).
        assert_eq!(
            fs::metadata(blob_path(&blobs, &chunk.sha256))
                .unwrap()
                .ino(),
            fs::metadata(uploads.join("a/_next/static/chunks/9f2a1b3c.js"))
                .unwrap()
                .ino()
        );
        assert_eq!(
            fs::metadata(blob_path(&blobs, &index_v1.sha256))
                .unwrap()
                .ino(),
            fs::metadata(uploads.join("v/1/index.html")).unwrap().ino()
        );
        assert_eq!(
            fs::metadata(sp_client.join("island.1a2b3c4d.js"))
                .unwrap()
                .ino(),
            fs::metadata(uploads.join("a/sp/island.1a2b3c4d.js"))
                .unwrap()
                .ino()
        );

        // Activate v/1 via relative symlink `c -> v/1`.
        let live = activate_uploads_live_link(&uploads, "1").unwrap();
        assert_eq!(fs::read_link(&live).unwrap(), PathBuf::from("v/1"));
        assert_eq!(
            fs::read_to_string(live.join("index.html")).unwrap(),
            "<h1>v1</h1>"
        );

        // Second version reuses unchanged immutable assets and flips `c -> v/2` atomically.
        let mut v2_files = BTreeMap::new();
        v2_files.insert(
            "index.html".into(),
            write_blob(&blobs, "index.html", b"<h1>v2</h1>"),
        );
        v2_files.insert("_next/static/chunks/9f2a1b3c.js".into(), chunk);
        let v2_public: BTreeSet<String> = v2_files.keys().cloned().collect();

        let stats2 = materialize_uploads_tree(&UploadsMirrorInput {
            uploads_root: &uploads,
            version_tag: "2",
            blobs_root: &blobs,
            files: &v2_files,
            public_paths: &v2_public,
            explicit_immutable: &empty_set,
            variant_overridden_paths: &empty_set,
            spacepress_compiled_dir: None,
        })
        .unwrap();
        assert_eq!(stats2.linked_assets, 0);
        assert_eq!(stats2.reused_assets, 1);
        assert_eq!(stats2.version_files, 2);

        activate_uploads_live_link(&uploads, "2").unwrap();
        assert_eq!(fs::read_link(&live).unwrap(), PathBuf::from("v/2"));
        assert_eq!(
            fs::read_to_string(live.join("index.html")).unwrap(),
            "<h1>v2</h1>"
        );
        // Rollback to v/1 is one atomic rename back to `v/1`.
        activate_uploads_live_link(&uploads, "1").unwrap();
        assert_eq!(
            fs::read_to_string(live.join("index.html")).unwrap(),
            "<h1>v1</h1>"
        );

        // Pruning retired versions keeps the active `c -> v/1` target even if omitted
        // from `keep_tags`, removes retired `v/2`, cleans `.pruned-*` leftovers, and
        // preserves global `/wp-content/uploads/a/` assets intact.
        fs::create_dir_all(uploads.join("v/.pruned-old-leftover")).unwrap();
        fs::write(uploads.join("v/.pruned-old-leftover/stale.html"), b"stale").unwrap();
        let prune = prune_retired_uploads_versions(&uploads, &BTreeSet::new()).unwrap();
        assert_eq!(prune.removed_versions, 1);
        assert_eq!(prune.cleaned_leftovers, 1);
        assert_eq!(prune.kept_versions, 1);
        assert!(uploads.join("v/1/index.html").is_file());
        assert!(!uploads.join("v/2").exists());
        assert!(!uploads.join("v/.pruned-old-leftover").exists());
        assert!(uploads.join("a/_next/static/chunks/9f2a1b3c.js").is_file());

        // Orphan asset pruning reclaims unreferenced `nlink == 1` files while
        // preserving assets still hardlinked in the CAS (`nlink > 1`).
        fs::create_dir_all(uploads.join("a/stale")).unwrap();
        fs::write(uploads.join("a/stale/orphan.js"), b"orphan").unwrap();
        let asset_prune = prune_orphan_uploads_assets(&uploads, &BTreeSet::new()).unwrap();
        assert_eq!(asset_prune.removed_assets, 1);
        assert!(!uploads.join("a/stale/orphan.js").exists());
        assert!(!uploads.join("a/stale").exists());
        // Non-hashed human asset names (e.g. `assets/bg-1920x1080.png`) must stay
        // version-scoped and never enter the shared `a/` pool.
        assert!(!is_immutable_asset_path(
            "assets/bg-1920x1080.png",
            &BTreeSet::new()
        ));
        assert!(!is_immutable_asset_path(
            "assets/hero-summer2024.png",
            &BTreeSet::new()
        ));
        assert!(is_immutable_asset_path(
            "assets/index-BOTm1z7I.js",
            &BTreeSet::new()
        ));

        // If persisting the conflict marker fails, the error propagates BEFORE
        // unlinking the existing pooled asset so it cannot be silently replaced.
        let mut v3_files = BTreeMap::new();
        let mutated = write_blob(
            &blobs,
            "_next/static/chunks/9f2a1b3c.js",
            b"console.log('mutated')",
        );
        v3_files.insert("_next/static/chunks/9f2a1b3c.js".into(), mutated);
        let v3_public: BTreeSet<String> = v3_files.keys().cloned().collect();
        fs::write(uploads.join("a/.conflicts"), b"block-dir-creation").unwrap();
        assert!(materialize_uploads_tree(&UploadsMirrorInput {
            uploads_root: &uploads,
            version_tag: "3-err",
            blobs_root: &blobs,
            files: &v3_files,
            public_paths: &v3_public,
            explicit_immutable: &empty_set,
            variant_overridden_paths: &empty_set,
            spacepress_compiled_dir: None,
        })
        .is_err());
        assert!(uploads.join("a/_next/static/chunks/9f2a1b3c.js").is_file());
        fs::remove_file(uploads.join("a/.conflicts")).unwrap();

        // A content collision at an already-pooled path unlinks the stale `a/` entry
        // and records a tombstone so subsequent finalizes never re-pool it either.
        materialize_uploads_tree(&UploadsMirrorInput {
            uploads_root: &uploads,
            version_tag: "3",
            blobs_root: &blobs,
            files: &v3_files,
            public_paths: &v3_public,
            explicit_immutable: &empty_set,
            variant_overridden_paths: &empty_set,
            spacepress_compiled_dir: None,
        })
        .unwrap();
        assert!(!uploads.join("a/_next/static/chunks/9f2a1b3c.js").exists());
        assert!(uploads
            .join("a/.conflicts/_next/static/chunks/9f2a1b3c.js")
            .is_file());
        // Finalizing v4 with the same colliding path must NOT re-populate `a/`.
        materialize_uploads_tree(&UploadsMirrorInput {
            uploads_root: &uploads,
            version_tag: "4",
            blobs_root: &blobs,
            files: &v3_files,
            public_paths: &v3_public,
            explicit_immutable: &empty_set,
            variant_overridden_paths: &empty_set,
            spacepress_compiled_dir: None,
        })
        .unwrap();
        assert!(!uploads.join("a/_next/static/chunks/9f2a1b3c.js").exists());
    }
}
