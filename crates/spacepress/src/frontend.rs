//! Run the optional site asset build on the author machine before compilation or capture.
//!
//! The build is `packages/frontend` (Vite, Rolldown and Tailwind), shipped inside this binary: a
//! project needs no `@spacepress/frontend` dependency of its own. Its third-party packages are
//! installed once per machine from the package's own lockfile into a cache directory named by the
//! hash of those files ([`toolchain`]), never into the project. The project installs only what its
//! browser code imports (React, Motion, ...).
use crate::diag::{Diag, Result, Span};
use std::fs::{File, OpenOptions};
use std::io::Write;
use std::path::{Path, PathBuf};
use std::process::{Command, Stdio};

/// `packages/frontend` as the binary carries it: the files an install of the package has,
/// plus the React adapter for `@spacepress/ui` (`ui/index.mjs`) so islands can import
/// `spacepress/ui` or `@spacepress/ui` without a separate install.
const PACKAGE: &[(&str, &str)] = &[
    ("package.json", include_str!("../packages/frontend/package.json")),
    (
        "package-lock.json",
        include_str!("../packages/frontend/package-lock.json"),
    ),
    ("src/index.mjs", include_str!("../packages/frontend/src/index.mjs")),
    ("src/index.d.ts", include_str!("../packages/frontend/src/index.d.ts")),
    ("ui/index.mjs", include_str!("../packages/ui/src/index.mjs")),
    (
        "bin/spacepress-frontend.mjs",
        include_str!("../packages/frontend/bin/spacepress-frontend.mjs"),
    ),
    ("LICENSE", include_str!("../packages/frontend/LICENSE")),
];

/// The environment variable that points the toolchain at a directory of its own: tests and CI
/// machines that keep one between runs. Unset, it lives in the user's cache directory.
const CACHE_ENV: &str = "SP_FRONTEND_CACHE";

fn error(message: String) -> Diag {
    Diag::new(Span::NONE, message).code(crate::diag::Code::Import)
}

/// The Node.js the frontend build runs on (`PATH`'s `node`), checked against the embedded
/// package's `engines.node` before anything is installed or imported, so an old Node is reported
/// as such and never as a missing dependency deep inside Rolldown.
fn check_node() -> Result<String> {
    let out = Command::new("node")
        .args(["-p", "process.version + ' ' + process.platform + ' ' + process.arch + ' ' + (process.report.getReport().header.glibcVersionRuntime ? 'glibc' : 'musl')"])
        .stdin(Stdio::null())
        .output()
        .map_err(|e| error(format!("the frontend build needs Node.js and npm on PATH: {e}")))?;
    if !out.status.success() {
        return Err(error(format!(
            "the frontend build couldn't run Node.js: {}",
            String::from_utf8_lossy(&out.stderr).trim()
        )));
    }
    let report = String::from_utf8_lossy(&out.stdout).trim().to_string();
    let version = report.split(' ').next().unwrap_or_default();
    let manifest: serde_json::Value =
        serde_json::from_str(PACKAGE[0].1).expect("packages/frontend/package.json is JSON");
    let wanted = manifest["engines"]["node"]
        .as_str()
        .expect("packages/frontend declares engines.node");
    if !node_satisfies(version, wanted) {
        return Err(error(format!(
            "the frontend build needs Node.js {wanted}, and `node` on PATH is {version}"
        ))
        .help("Install a newer Node.js (the version in this repository's .node-version works), then run the command again."));
    }
    Ok(report)
}

/// `vX.Y.Z` against the `>=A.B.C` range `packages/frontend` declares.
///
/// Prereleases (`-rc.1`, `-nightly...`) never satisfy a stable `>=A.B.C` range in `node-semver`
/// (and `22.23.4-rc.1 < 22.23.4`). Build metadata (`+build.1`) is ignored per SemVer.
fn node_satisfies(version: &str, wanted: &str) -> bool {
    let parse = |text: &str| -> Option<(u64, u64, u64)> {
        let text = text.trim();
        let (core, build) = match text.split_once('+') {
            Some((core, build)) if !build.is_empty() => (core, Some(build)),
            Some(_) => return None,
            None => (text, None),
        };
        let _ = build;
        if core.contains('-') {
            return None;
        }
        let mut parts = core.split('.');
        let major = parts.next()?.parse().ok()?;
        let minor = parts.next()?.parse().ok()?;
        let patch = parts.next()?.parse().ok()?;
        if parts.next().is_some() {
            return None;
        }
        Some((major, minor, patch))
    };
    let have = version.trim().strip_prefix('v').unwrap_or(version.trim());
    let need = wanted.trim().strip_prefix(">=").map(str::trim);
    match (parse(have), need.and_then(parse)) {
        (Some(have), Some(need)) => have >= need,
        _ => false,
    }
}

/// The cache directory: `SP_FRONTEND_CACHE` (made absolute), else `sp/frontend` in the user's cache.
fn cache_root() -> Result<PathBuf> {
    let dir = match std::env::var_os(CACHE_ENV).filter(|s| !s.is_empty()) {
        Some(dir) => PathBuf::from(dir),
        None => std::env::var_os("XDG_CACHE_HOME")
            .filter(|s| !s.is_empty())
            .map(PathBuf::from)
            .or_else(|| {
                std::env::var_os("LOCALAPPDATA")
                    .filter(|s| !s.is_empty())
                    .map(PathBuf::from)
            })
            .or_else(|| {
                std::env::var_os("HOME")
                    .filter(|s| !s.is_empty())
                    .map(|p| PathBuf::from(p).join(".cache"))
            })
            .ok_or_else(|| error("set XDG_CACHE_HOME to a writable cache directory for the frontend build".into()))?
            .join("sp/frontend"),
    };
    std::path::absolute(&dir).map_err(|e| error(format!("can't use {} for the frontend build: {e}", dir.display())))
}

/// Creates `dir` (and its parents) readable and writable by this user alone.
fn private_dir(dir: &Path) -> std::io::Result<()> {
    let mut builder = std::fs::DirBuilder::new();
    builder.recursive(true);
    #[cfg(unix)]
    std::os::unix::fs::DirBuilderExt::mode(&mut builder, 0o700);
    builder.create(dir)
}

/// Takes group and other write permission off `path` and everything below it (never following a
/// symbolic link).
#[cfg(unix)]
fn owner_only(path: &Path) -> std::io::Result<()> {
    use std::os::unix::fs::PermissionsExt;
    let meta = std::fs::symlink_metadata(path)?;
    if meta.file_type().is_symlink() {
        return Ok(());
    }
    let mode = meta.permissions().mode();
    if mode & 0o022 != 0 {
        std::fs::set_permissions(path, std::fs::Permissions::from_mode(mode & !0o022))?;
    }
    if meta.is_dir() {
        for entry in std::fs::read_dir(path)? {
            owner_only(&entry?.path())?;
        }
    }
    Ok(())
}

/// This process's user and primary group: the owner of a file it creates.
#[cfg(unix)]
fn current_user() -> std::result::Result<(u32, u32), String> {
    use std::os::unix::fs::MetadataExt;
    tempfile::tempfile()
        .and_then(|f| f.metadata())
        .map(|m| (m.uid(), m.gid()))
        .map_err(|e| format!("can't tell which user this is: {e}"))
}

/// Whether `gid` is a local User Private Group whose sole member is `uid` (standard on Linux
/// with umask 002, where user directories are created `0775 user:user`). Fails closed when local
/// account files don't prove it (shared groups like `staff`/`users`, LDAP, OpenDirectory).
#[cfg(unix)]
fn is_private_group(uid: u32, gid: u32) -> bool {
    let Ok(passwd) = std::fs::read_to_string("/etc/passwd") else {
        return false;
    };
    let Ok(group) = std::fs::read_to_string("/etc/group") else {
        return false;
    };
    is_private_group_in(&passwd, &group, uid, gid)
}

#[cfg(unix)]
fn is_private_group_in(passwd: &str, group: &str, uid: u32, gid: u32) -> bool {
    let mut user_name: Option<&str> = None;
    for line in passwd.lines() {
        let line = line.trim();
        if line.is_empty() || line.starts_with('#') {
            continue;
        }
        let mut fields = line.split(':');
        let (Some(name), Some(_), Some(u), Some(g)) = (fields.next(), fields.next(), fields.next(), fields.next())
        else {
            continue;
        };
        let (Ok(entry_uid), Ok(entry_gid)) = (u.parse::<u32>(), g.parse::<u32>()) else {
            continue;
        };
        if entry_uid == uid {
            if entry_gid != gid {
                return false;
            }
            user_name = Some(name);
        } else if entry_gid == gid {
            return false;
        }
    }
    let Some(user_name) = user_name else {
        return false;
    };
    let mut found_group = false;
    for line in group.lines() {
        let line = line.trim();
        if line.is_empty() || line.starts_with('#') {
            continue;
        }
        let mut fields = line.split(':');
        let (Some(_), Some(_), Some(g), Some(members)) = (fields.next(), fields.next(), fields.next(), fields.next())
        else {
            continue;
        };
        if g.parse::<u32>().ok() != Some(gid) {
            continue;
        }
        found_group = true;
        if members
            .split(',')
            .map(str::trim)
            .any(|m| !m.is_empty() && m != user_name)
        {
            return false;
        }
    }
    found_group
}

/// Checks one ancestor directory of the cache root: another account that can write a non-sticky
/// directory above the cache can rename the cache directory and substitute its own tree before
/// Node imports `src/index.mjs`. Sticky directories owned by root or this user (e.g. `/tmp`) are
/// exempt because other accounts cannot rename this user's entries there.
#[cfg(unix)]
fn trusted_ancestor_dir(
    path: &Path,
    meta: &std::fs::Metadata,
    uid: u32,
    gid: u32,
    private_group: bool,
) -> std::result::Result<(), String> {
    use std::os::unix::fs::MetadataExt;
    let owner = meta.uid();
    if owner != uid && owner != 0 {
        return Err(format!("{} belongs to another user", path.display()));
    }
    let mode = meta.mode();
    if mode & 0o1000 != 0 {
        return Ok(());
    }
    if mode & 0o002 != 0 {
        return Err(format!("{} is writable by other users", path.display()));
    }
    if mode & 0o020 != 0 && (owner != uid || meta.gid() != gid || !private_group) {
        return Err(format!("{} is writable by other users", path.display()));
    }
    Ok(())
}

/// Verifies every ancestor directory of `cache` up to the filesystem root (both lexical and
/// canonical paths, so symlinks such as macOS `/var -> private/var` or a link into an untrusted
/// parent are checked too). When `allow_missing` is true, nonexistent intermediate directories
/// that `private_dir` is about to create are skipped.
fn trusted_ancestors(cache: &Path, allow_missing: bool) -> std::result::Result<(), String> {
    #[cfg(unix)]
    {
        use std::os::unix::fs::MetadataExt;
        let (uid, gid) = current_user()?;
        let private_group = is_private_group(uid, gid);
        let mut closest_existing: Option<&Path> = None;
        for ancestor in cache.ancestors().skip(1) {
            if ancestor.as_os_str().is_empty() {
                continue;
            }
            let meta = match std::fs::symlink_metadata(ancestor) {
                Ok(meta) => meta,
                Err(e) if allow_missing && e.kind() == std::io::ErrorKind::NotFound => continue,
                Err(e) => return Err(format!("{}: {e}", ancestor.display())),
            };
            if closest_existing.is_none() {
                closest_existing = Some(ancestor);
            }
            if meta.file_type().is_symlink() {
                let owner = meta.uid();
                if owner != uid && owner != 0 {
                    return Err(format!("{} belongs to another user", ancestor.display()));
                }
                continue;
            }
            if !meta.is_dir() {
                return Err(format!("{} is not a directory", ancestor.display()));
            }
            trusted_ancestor_dir(ancestor, &meta, uid, gid, private_group)?;
        }
        if let Some(existing) = closest_existing {
            let canonical = std::fs::canonicalize(existing).map_err(|e| format!("{}: {e}", existing.display()))?;
            for ancestor in canonical.ancestors() {
                if ancestor.as_os_str().is_empty() {
                    continue;
                }
                let meta = std::fs::symlink_metadata(ancestor).map_err(|e| format!("{}: {e}", ancestor.display()))?;
                if !meta.is_dir() {
                    return Err(format!("{} is not a directory", ancestor.display()));
                }
                trusted_ancestor_dir(ancestor, &meta, uid, gid, private_group)?;
            }
        }
    }
    #[cfg(not(unix))]
    let _ = (cache, allow_missing);
    Ok(())
}

/// What runs as code from the cache must be this user's and writable by nobody else: another
/// account that could write there could put code in every later build. Checked on the cache, the
/// entry, and the files that load first.
fn trusted(path: &Path) -> std::result::Result<(), String> {
    #[cfg(unix)]
    {
        use std::os::unix::fs::MetadataExt;
        let meta = std::fs::symlink_metadata(path).map_err(|e| format!("{}: {e}", path.display()))?;
        let (uid, _) = current_user()?;
        if meta.file_type().is_symlink() {
            return Err(format!("{} is a symbolic link", path.display()));
        }
        if meta.uid() != uid {
            return Err(format!("{} belongs to another user", path.display()));
        }
        if meta.mode() & 0o022 != 0 {
            return Err(format!("{} is writable by other users", path.display()));
        }
    }
    #[cfg(not(unix))]
    let _ = path;
    Ok(())
}

/// The directory holding this binary's frontend build, ready to import: `src/index.mjs` with its
/// pinned dependencies in `node_modules/`. Installed on first use with `npm ci` from the embedded
/// lockfile (no install scripts), checked by importing it once, then reused by every project and
/// every later run on the same Node platform.
pub(crate) fn toolchain() -> Result<PathBuf> {
    use sha2::{Digest, Sha256};
    let platform = check_node()?;
    let cache = cache_root()?;
    let mut hash = Sha256::new();
    for (name, source) in PACKAGE {
        hash.update(name.as_bytes());
        hash.update([0]);
        hash.update(source.as_bytes());
        hash.update([0]);
    }
    // Native packages differ by platform (Lightning CSS, Rolldown, Tailwind's oxide): a cache shared
    // between machines or Node builds keeps one entry each. The Node version is left out.
    hash.update(platform.split_once(' ').map_or("", |(_, rest)| rest).as_bytes());
    let digest: String = hash.finalize().iter().map(|byte| format!("{byte:02x}")).collect();
    let key = &digest[..16];
    let dir = cache.join(key);
    let ready = dir.join(".installed");
    let refuse = |why: String| {
        error(format!("refusing the frontend build cache: {why}")).help(format!(
            "Remove {} (or set {CACHE_ENV} to a directory only you can write), then run the command again.",
            dir.display()
        ))
    };
    let accept = || -> Result<PathBuf> {
        trusted_ancestors(&cache, false).map_err(refuse)?;
        for path in [
            cache.as_path(),
            dir.as_path(),
            &ready,
            &dir.join("src/index.mjs"),
            &dir.join("node_modules"),
        ] {
            trusted(path).map_err(refuse)?;
        }
        Ok(dir.clone())
    };
    if ready.is_file() {
        return accept();
    }
    trusted_ancestors(&cache, true).map_err(refuse)?;
    private_dir(&cache).map_err(|e| error(format!("can't create {}: {e}", cache.display())))?;
    trusted_ancestors(&cache, false).map_err(refuse)?;
    trusted(&cache).map_err(refuse)?;
    // One install at a time per cache; a second process waits for it, then finds it done.
    let mut options = OpenOptions::new();
    options.read(true).write(true).create(true).truncate(false);
    #[cfg(unix)]
    std::os::unix::fs::OpenOptionsExt::mode(&mut options, 0o600);
    let lock = options
        .open(cache.join(format!("{key}.lock")))
        .and_then(|lock| lock.lock().map(|()| lock))
        .map_err(|e| error(format!("can't lock the frontend build cache: {e}")))?;
    if ready.is_file() {
        return accept();
    }
    // A fresh directory each time: an install that was stopped never counts as done. tempfile
    // creates it owner-only.
    let staging = tempfile::Builder::new()
        .prefix(&format!(".{key}-"))
        .tempdir_in(&cache)
        .map_err(|e| error(format!("can't stage the frontend build: {e}")))?;
    for (name, source) in PACKAGE {
        let path = staging.path().join(name);
        private_dir(path.parent().expect("package files are in a directory"))
            .and_then(|()| std::fs::write(&path, source))
            .map_err(|e| error(format!("can't write the frontend build: {e}")))?;
    }
    // npm reads only this install's own settings: no user or global .npmrc, no enclosing workspace
    // or project, and every optional package (native bindings are optional dependencies) whatever
    // the environment says. The registry and proxy still come from the environment.
    let npmrc = staging.path().join(".npmrc");
    let global = staging.path().join(".npmrc-global");
    for file in [&npmrc, &global] {
        std::fs::write(file, "").map_err(|e| error(format!("can't write the frontend build: {e}")))?;
    }
    eprintln!("Installing the frontend build's pinned packages (once per SpacePress version) ...");
    let mut npm = Command::new(if cfg!(windows) { "npm.cmd" } else { "npm" });
    for (name, _) in std::env::vars_os() {
        let lower = name.to_string_lossy().to_ascii_lowercase();
        if lower.starts_with("npm_config_")
            && !matches!(
                lower.as_str(),
                "npm_config_registry"
                    | "npm_config_proxy"
                    | "npm_config_https_proxy"
                    | "npm_config_noproxy"
                    | "npm_config_cafile"
                    | "npm_config_cache"
            )
        {
            npm.env_remove(&name);
        }
    }
    let status = npm
        .current_dir(staging.path())
        .env("npm_config_userconfig", &npmrc)
        .env("npm_config_globalconfig", &global)
        .args(["ci", "--prefix"])
        .arg(staging.path())
        .args([
            "--workspaces=false",
            "--include-workspace-root=false",
            "--install-links=false",
            "--omit=dev",
            "--include=optional",
            "--ignore-scripts",
            "--no-audit",
            "--no-fund",
            "--loglevel=error",
        ])
        .stdin(Stdio::null())
        .stdout(std::io::stderr())
        .stderr(Stdio::inherit())
        .status()
        .map_err(|e| error(format!("the frontend build needs npm on PATH: {e}")))?;
    if !status.success() {
        return Err(
            error(format!("couldn't install the frontend build's packages ({status})"))
                .help("Check that npm can reach its registry (HTTPS_PROXY for a proxy), then run the command again."),
        );
    }
    // npm can finish with a tree that doesn't load (a native binding it skipped). Load what the
    // build loads before the entry counts as installed.
    let probe = Command::new("node")
        .current_dir(staging.path())
        .args([
            "--input-type=module",
            "--eval",
            "const m = await import(process.argv[1]); await import('lightningcss'); await import('@tailwindcss/oxide'); await import('rolldown'); if (typeof m.buildFrontend !== 'function') process.exit(1);",
        ])
        .arg(file_url(&staging.path().join("src/index.mjs"))?)
        .stdin(Stdio::null())
        .stdout(std::io::stderr())
        .stderr(Stdio::inherit())
        .status()
        .map_err(|e| error(format!("can't start Node.js to check the frontend build: {e}")))?;
    if !probe.success() {
        return Err(error(format!(
            "the frontend build's packages installed but don't load ({probe})"
        ))
        .help("A native package for this platform is missing; check npm's output above and run the command again."));
    }
    // npm writes with the process's umask: take write access from everyone but this user, on every
    // file and directory of the entry, before it counts as installed.
    std::fs::write(staging.path().join(".installed"), b"")
        .map_err(|e| error(format!("can't finish the frontend build install: {e}")))?;
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        owner_only(staging.path())
            .and_then(|()| std::fs::set_permissions(staging.path(), std::fs::Permissions::from_mode(0o700)))
            .map_err(|e| error(format!("can't protect the frontend build: {e}")))?;
    }
    let staged = staging.keep();
    if let Err(e) = std::fs::rename(&staged, &dir) {
        let _ = std::fs::remove_dir_all(&staged);
        if !ready.is_file() {
            return Err(error(format!(
                "can't place the frontend build at {}: {e}",
                dir.display()
            )));
        }
    }
    drop(lock);
    accept()
}

/// A path as the `file:` URL Node's `import()` takes: absolute, percent-encoded (`#`, `?`, spaces).
fn file_url(path: &Path) -> Result<String> {
    let absolute = std::path::absolute(path).map_err(|e| error(format!("{}: {e}", path.display())))?;
    url::Url::from_file_path(&absolute)
        .map(String::from)
        .map_err(|()| error(format!("{} can't be a file URL", absolute.display())))
}

/// `import(...)` of the bundled build, for the scripts below.
pub(crate) fn module_url() -> Result<String> {
    file_url(&toolchain()?.join("src/index.mjs"))
}

/// Builds the project's frontend assets and answers the lock that keeps another build from
/// rewriting them: keep it alive until the caller has read `public/`.
pub(crate) fn prepare_styles(project: &Path) -> std::result::Result<Option<File>, Vec<Diag>> {
    let one = |d: Diag| vec![d];
    if !project.join(crate::layout::CONFIG).is_file() {
        return Ok(None);
    }
    let disk = crate::loader::Disk;
    let root = crate::project_root::ProjectRoot::new(&disk, project).map_err(|e| vec![error(e.to_string())])?;
    let enabled = crate::loader::frontend_enabled(&root.scoped(&disk), project).map_err(one)?;
    let react_islands = crate::loader::react_island_inputs(project)?;
    let layout = crate::layout::Layout::from_project(project).map_err(one)?;
    let stale_islands = project.join(layout.react_islands()).is_file();
    if !enabled && react_islands.is_empty() && !stale_islands {
        return Ok(None);
    }
    let guard = (|| -> std::io::Result<File> {
        let state = project.join(".sp");
        std::fs::create_dir_all(&state)?;
        let lock = OpenOptions::new()
            .read(true)
            .write(true)
            .create(true)
            .truncate(false)
            .open(state.join("frontend.lock"))?;
        lock.try_lock().map_err(std::io::Error::other)?;
        Ok(lock)
    })()
    .map_err(|e| vec![error(format!("can't lock frontend assets for this build: {e}"))])?;
    if !react_islands.is_empty() || stale_islands {
        build_react_islands(project, layout.root(), &react_islands).map_err(one)?;
    }
    if !enabled {
        return Ok(Some(guard));
    }
    // The app directory as the compiler resolved and checked it: every build below writes its
    // metadata under `<dir>/_generated/`.
    let browser =
        crate::layout::Browser::from_fs(&root.scoped(&disk), &project.join(crate::layout::CONFIG)).map_err(one)?;
    match &browser {
        crate::layout::Browser::Entries(entries) if std::env::var_os(DEV_SERVES_ENTRIES).is_none() => {
            build_entries(project, layout.root(), entries).map_err(one)?
        }
        crate::layout::Browser::Entries(_) => {}
        crate::layout::Browser::Off => rebuild_entries(project, layout.root()).map_err(one)?,
    }
    let styles = crate::loader::stylesheet_inputs(project)?;
    if styles.is_empty() && !project.join(layout.frontend_styles()).is_file() {
        // The browser entries were just rebuilt into public/: the lock still covers reading them.
        return Ok(Some(guard));
    }

    let input = serde_json::to_vec(
        &serde_json::json!({ "styles": styles, "dir": layout.root(), "module": module_url().map_err(one)? }),
    )
    .expect("paths are strings");
    let mut child = Command::new("node")
        .current_dir(project)
        .args([
            "--input-type=module",
            "--eval",
            r#"
import { readFileSync } from 'node:fs';
const payload = JSON.parse(readFileSync(0, 'utf8'));
const { buildStyles } = await import(payload.module);
await buildStyles({ root: process.cwd(), styles: payload.styles, dir: payload.dir });
"#,
        ])
        .stdin(Stdio::piped())
        .stdout(Stdio::inherit())
        .stderr(Stdio::inherit())
        .spawn()
        .map_err(|e| vec![error(format!("can't start the frontend build with Node.js: {e}"))])?;
    let write = child.stdin.take().expect("stdin is piped").write_all(&input);
    let status = child
        .wait()
        .map_err(|e| vec![error(format!("can't wait for the frontend build: {e}"))])?;
    if !status.success() {
        return Err(vec![error(format!("frontend build failed ({status})"))
            .help("Install the project's own dependencies (what its stylesheets and browser code import), and check the output above.")]);
    }
    write.map_err(|e| {
        vec![error(format!(
            "can't send stylesheet imports to the frontend build: {e}"
        ))]
    })?;
    Ok(Some(guard))
}

/// `spacepress dev` sets this for the builds it runs: it serves the browser entries' sources through
/// Vite, so rebuilding their bundle on every save would be wasted work.
pub(crate) const DEV_SERVES_ENTRIES: &str = "SP_DEV_SERVES_FRONTEND";

/// Bundles discovered Tier 3 `"use client"` React 19 islands into `public/spacepress-islands/`
/// (plus optional build-time `renderToString` SSR and Gutenberg editor bundles) and writes
/// `<dir>/_generated/react-islands.json`.
fn build_react_islands(project: &Path, dir: &str, islands: &[crate::loader::ReactIslandInput]) -> Result<()> {
    let input = serde_json::to_vec(&serde_json::json!({
        "dir": dir,
        "islands": islands,
        "module": module_url()?,
    }))
    .expect("react island inputs are JSON");
    let mut child = Command::new("node")
        .current_dir(project)
        .args([
            "--input-type=module",
            "--eval",
            r#"
import { readFileSync } from 'node:fs';
const payload = JSON.parse(readFileSync(0, 'utf8'));
const { buildReactIslands } = await import(payload.module);
await buildReactIslands({ root: process.cwd(), dir: payload.dir, islands: payload.islands, logLevel: 'warn' });
"#,
        ])
        .stdin(Stdio::piped())
        .stdout(std::io::stderr())
        .stderr(Stdio::inherit())
        .spawn()
        .map_err(|e| error(format!("can't start the React islands build with Node.js: {e}")))?;
    let write = child.stdin.take().expect("stdin is piped").write_all(&input);
    let status = child
        .wait()
        .map_err(|e| error(format!("can't wait for the React islands build: {e}")))?;
    if !status.success() {
        return Err(error(format!("React islands build failed ({status})")).help(
            "Install the project's React and UI dependencies (`react`, `react-dom`, and any npm packages your \"use client\" islands import), then run the command again.",
        ));
    }
    write.map_err(|e| error(format!("can't send React island inputs to the frontend build: {e}")))?;
    Ok(())
}

/// `defineConfig({ browser })`'s entries, built into `public/spacepress-assets/` with their
/// metadata in `<dir>/_generated/frontend.ts`, before anything reads them.
fn build_entries(project: &Path, dir: &str, entries: &[(String, String)]) -> Result<()> {
    let entries: serde_json::Map<String, serde_json::Value> = entries
        .iter()
        .map(|(name, file)| (name.clone(), file.clone().into()))
        .collect();
    let status = Command::new("node")
        .current_dir(project)
        .args([
            "--input-type=module",
            "--eval",
            r#"
const { buildFrontend } = await import(process.env.SP_FRONTEND_MODULE);
await buildFrontend({ root: process.cwd(), dir: process.env.SP_FRONTEND_DIR, entries: JSON.parse(process.env.SP_FRONTEND_ENTRIES), logLevel: 'warn' });
"#,
        ])
        .env("SP_FRONTEND_MODULE", module_url()?)
        .env("SP_FRONTEND_DIR", dir)
        .env("SP_FRONTEND_ENTRIES", serde_json::Value::Object(entries).to_string())
        .stdin(Stdio::null())
        .stdout(std::io::stderr())
        .stderr(Stdio::inherit())
        .status()
        .map_err(|e| error(format!("can't start the frontend build with Node.js: {e}")))?;
    if !status.success() {
        return Err(error(format!("the browser entries could not be built ({status})"))
            .help("Fix the error above. The entries' own imports (React, Motion, ...) come from the project's node_modules: install them."));
    }
    Ok(())
}

/// The browser entries `@spacepress/frontend` built in this project before (`.sp/frontend-dev.json`
/// records them), built again before anything reads `public/spacepress-assets`: `spacepress dev` never
/// rewrites that bundle, so a `build`, `push` or `export` after a dev session would otherwise ship
/// the one from before the session's edits. A project with no record (a fresh checkout) is left to
/// its own build script, as before. A project whose config names its entries builds them instead
/// ([`build_entries`]).
fn rebuild_entries(project: &Path, dir: &str) -> Result<()> {
    if std::env::var_os(DEV_SERVES_ENTRIES).is_some() || !project.join(".sp/frontend-dev.json").is_file() {
        return Ok(());
    }
    let status = Command::new("node")
        .current_dir(project)
        .args([
            "--input-type=module",
            "--eval",
            r#"
const { rebuildFrontend } = await import(process.env.SP_FRONTEND_MODULE);
await rebuildFrontend({ root: process.cwd(), dir: process.env.SP_FRONTEND_DIR });
"#,
        ])
        .env("SP_FRONTEND_MODULE", module_url()?)
        .env("SP_FRONTEND_DIR", dir)
        .stdin(Stdio::null())
        // The command's own standard output is its report (`built … -> …`); Vite's goes to stderr.
        .stdout(std::io::stderr())
        .stderr(Stdio::inherit())
        .status()
        .map_err(|e| error(format!("can't start the frontend build with Node.js: {e}")))?;
    if !status.success() {
        return Err(error(format!("the browser entries in public/spacepress-assets could not be rebuilt ({status})"))
            .help("Fix the error above, or run the project's own frontend build. The existing bundle may be older than the sources."));
    }
    Ok(())
}

/// `spacepress frontend [dir]`: the step `build`, `push` and `export` run first, on its own. It
/// writes `public/spacepress-assets/`, `public/spacepress-styles/` and their metadata in
/// `<dir>/_generated/`, so an editor resolves the generated `frontend` import before a build.
pub(crate) fn cli(args: &[String]) -> std::process::ExitCode {
    let project = match args {
        [] => PathBuf::from("."),
        [dir] if !dir.starts_with('-') => PathBuf::from(dir),
        _ => {
            eprintln!("usage: spacepress frontend [dir]");
            return std::process::ExitCode::from(2);
        }
    };
    let project = match project.canonicalize() {
        Ok(project) => project,
        Err(e) => {
            eprintln!("{}: {e}", project.display());
            return std::process::ExitCode::from(2);
        }
    };
    match prepare_styles(&project) {
        Ok(Some(_)) => std::process::ExitCode::SUCCESS,
        Ok(None) => {
            eprintln!(
                "spacepress frontend: nothing to build. Set `browser: true` in {} to build browser/index.ts and the plain stylesheets pages import.",
                crate::layout::CONFIG
            );
            std::process::ExitCode::FAILURE
        }
        Err(diagnostics) => {
            for d in &diagnostics {
                eprint!("{}", crate::diag::render(d, &project));
            }
            std::process::ExitCode::FAILURE
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The engines check compares numbers, not strings: 22.9 is older than 22.23.4. Prereleases
    /// are rejected against a stable range; build metadata is accepted.
    #[test]
    fn node_versions_compare_against_the_package_range() {
        for (version, ok) in [
            ("v22.23.4", true),
            ("v22.23.4+build.1", true),
            ("v22.23.5", true),
            ("v24.1.0", true),
            ("v22.23.4-rc.1", false),
            ("v26.0.0-nightly2026", false),
            ("v22.23.1", false),
            ("v22.9.0", false),
            ("v18.19.0", false),
            ("v22.23.4+", false),
            ("v22.23.4.1", false),
            ("garbage", false),
        ] {
            assert_eq!(node_satisfies(version, ">=22.23.4"), ok, "{version}");
        }
        assert!(
            !node_satisfies("v22.23.4", "^22"),
            "an unsupported range shape is refused"
        );
    }

    #[cfg(unix)]
    #[test]
    fn private_group_detection_allows_upg_and_rejects_shared_groups() {
        let upg_passwd = "alice:x:1001:1001::/home/alice:/bin/sh\nbob:x:1002:1002::/home/bob:/bin/sh\n";
        let upg_group = "alice:x:1001:\nbob:x:1002:\n";
        assert!(is_private_group_in(upg_passwd, upg_group, 1001, 1001));

        let shared_member_group = "alice:x:1001:bob\n";
        assert!(!is_private_group_in(upg_passwd, shared_member_group, 1001, 1001));

        let shared_primary_passwd = "alice:x:1001:100::/home/alice:/bin/sh\nbob:x:1002:100::/home/bob:/bin/sh\n";
        let shared_primary_group = "users:x:100:\n";
        assert!(!is_private_group_in(
            shared_primary_passwd,
            shared_primary_group,
            1001,
            100
        ));

        // Missing entries (e.g. non-local directory service) fail closed.
        assert!(!is_private_group_in("", upg_group, 1001, 1001));
        assert!(!is_private_group_in(upg_passwd, "", 1001, 1001));
    }

    #[cfg(unix)]
    #[test]
    fn cache_ancestors_reject_world_writable_dirs_unless_sticky() {
        use std::os::unix::fs::PermissionsExt;
        let tmp = tempfile::tempdir().unwrap();
        let parent = tmp.path().join("shared");
        let cache = parent.join("cache");
        std::fs::create_dir_all(&cache).unwrap();
        std::fs::set_permissions(&cache, std::fs::Permissions::from_mode(0o700)).unwrap();

        std::fs::set_permissions(&parent, std::fs::Permissions::from_mode(0o777)).unwrap();
        let err = trusted_ancestors(&cache, false).unwrap_err();
        assert!(err.contains("is writable by other users"), "{err}");

        // A symlink ancestor whose canonical target lives under a world-writable dir is also refused.
        let link = tmp.path().join("link");
        std::os::unix::fs::symlink(&parent, &link).unwrap();
        let err = trusted_ancestors(&link.join("cache"), false).unwrap_err();
        assert!(err.contains("is writable by other users"), "{err}");

        // Setting the sticky bit exempts the ancestor directory.
        std::fs::set_permissions(&parent, std::fs::Permissions::from_mode(0o1777)).unwrap();
        trusted_ancestors(&cache, false).unwrap();
        trusted_ancestors(&link.join("cache"), false).unwrap();
    }

    /// A cache path with `#`, `?` or spaces, relative or absolute, is a file URL Node imports.
    #[test]
    fn module_paths_become_absolute_percent_encoded_file_urls() {
        let url = file_url(Path::new("cache#1/a b?/src/index.mjs")).unwrap();
        let parsed = url::Url::parse(&url).unwrap();
        assert_eq!(parsed.scheme(), "file");
        assert_eq!(parsed.fragment(), None);
        assert_eq!(parsed.query(), None);
        assert_eq!(
            parsed.to_file_path().unwrap(),
            std::env::current_dir().unwrap().join("cache#1/a b?/src/index.mjs")
        );
    }
}
