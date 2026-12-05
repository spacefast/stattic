//! Source-only publishing for hosts that own their compiler and WordPress platform.
//! No package installation, plugin downloads, user PHP, or subprocesses.

#[cfg(feature = "host")]
use crate::schema::{ColType, Column};
use crate::{
    diag::{Diag, Span},
    loader::{self, Fs},
    pipeline,
};
use serde::{Deserialize, Serialize};
use std::{
    cell::RefCell,
    collections::{BTreeMap, BTreeSet},
    path::{Path, PathBuf},
    rc::Rc,
};

pub const VERSION: &str = env!("CARGO_PKG_VERSION");
pub const FORMAT: &str = "spacepress.source-bundle.v1";
pub const APP_FILE: &str = "app.spacepress.json";
pub const VENDOR_FILE: &str = "vendor.spacepress.json";
pub const MANIFEST_FILE: &str = "manifest.json";

/// Original compiler inputs, not JavaScript bundler output. Paths retain module identity.
#[derive(Default, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct SourceBundle {
    pub files: BTreeMap<String, String>,
    #[serde(default, skip_serializing_if = "BTreeMap::is_empty")]
    pub binary: BTreeMap<String, String>,
    pub canonical: BTreeMap<String, String>,
}

fn base64_encode(bytes: &[u8]) -> String {
    const TABLE: &[u8; 64] = b"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
    let mut out = String::with_capacity(bytes.len().div_ceil(3) * 4);
    for chunk in bytes.chunks(3) {
        let a = chunk[0];
        let b = chunk.get(1).copied().unwrap_or(0);
        let c = chunk.get(2).copied().unwrap_or(0);
        let n = (u32::from(a) << 16) | (u32::from(b) << 8) | u32::from(c);
        out.push(TABLE[((n >> 18) & 63) as usize] as char);
        out.push(TABLE[((n >> 12) & 63) as usize] as char);
        out.push(if chunk.len() > 1 {
            TABLE[((n >> 6) & 63) as usize] as char
        } else {
            '='
        });
        out.push(if chunk.len() > 2 {
            TABLE[(n & 63) as usize] as char
        } else {
            '='
        });
    }
    out
}

#[cfg(feature = "host")]
fn base64_decode(text: &str) -> Option<Vec<u8>> {
    let val = |b: u8| match b {
        b'A'..=b'Z' => Some(b - b'A'),
        b'a'..=b'z' => Some(b - b'a' + 26),
        b'0'..=b'9' => Some(b - b'0' + 52),
        b'+' => Some(62),
        b'/' => Some(63),
        _ => None,
    };
    let bytes = text.as_bytes();
    if !bytes.len().is_multiple_of(4) {
        return None;
    }
    let mut out = Vec::with_capacity(bytes.len() / 4 * 3);
    for chunk in bytes.as_chunks::<4>().0 {
        let a = val(chunk[0])?;
        let b = val(chunk[1])?;
        out.push((a << 2) | (b >> 4));
        if chunk[2] != b'=' {
            let c = val(chunk[2])?;
            out.push((b << 4) | (c >> 2));
            if chunk[3] != b'=' {
                let d = val(chunk[3])?;
                out.push((c << 6) | d);
            }
        } else if chunk[3] != b'=' {
            return None;
        }
    }
    Some(out)
}

#[derive(Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct Manifest {
    pub format: String,
    pub name: String,
    pub app_sha256: String,
    pub vendor_sha256: String,
}

fn hash(bytes: &[u8]) -> String {
    use sha2::{Digest, Sha256};
    crate::hex(Sha256::digest(bytes))
}

fn failure(message: impl Into<String>) -> Diag {
    Diag::new(Span::NONE, message)
}
fn io(error: std::io::Error) -> Diag {
    failure(error.to_string())
}

pub(crate) fn relative(root: &Path, path: &Path) -> std::io::Result<String> {
    let mut normalized = PathBuf::new();
    for component in path.components() {
        match component {
            std::path::Component::CurDir => {}
            std::path::Component::ParentDir => {
                normalized.pop();
            }
            other => normalized.push(other.as_os_str()),
        }
    }
    let path = normalized
        .strip_prefix(root)
        .map_err(|_| std::io::Error::other("compiler input escapes project"))?;
    Ok(path.to_string_lossy().replace('\\', "/"))
}

struct Recording {
    /// The canonical project: every listing and read stays inside it.
    project: crate::project_root::ProjectRoot,
    files: RefCell<BTreeSet<String>>,
    canonical: RefCell<BTreeMap<String, String>>,
    fs: Rc<dyn Fs>,
    packages: bool,
}

impl Fs for Recording {
    fn allow_packages(&self) -> bool {
        self.packages
    }
    fn read_dir(&self, path: &Path) -> std::io::Result<Vec<PathBuf>> {
        self.project.read_dir(&*self.fs, path)
    }
    fn read_to_string(&self, path: &Path) -> std::io::Result<String> {
        let real = self.canonicalize(path)?;
        let text = self.fs.read_to_string(&real)?;
        self.files.borrow_mut().insert(relative(self.project.real(), path)?);
        self.files.borrow_mut().insert(relative(self.project.real(), &real)?);
        Ok(text)
    }
    fn read(&self, path: &Path) -> std::io::Result<Vec<u8>> {
        let real = self.canonicalize(path)?;
        let bytes = self.fs.read(&real)?;
        self.files.borrow_mut().insert(relative(self.project.real(), path)?);
        self.files.borrow_mut().insert(relative(self.project.real(), &real)?);
        Ok(bytes)
    }
    fn canonicalize(&self, path: &Path) -> std::io::Result<PathBuf> {
        let rel = relative(self.project.real(), path)?;
        let real = self.project.contain(&*self.fs, path)?;
        // The project itself is the bundle's root, not an input.
        if !rel.is_empty() {
            self.canonical
                .borrow_mut()
                .insert(rel, relative(self.project.real(), &real)?);
        }
        Ok(real)
    }
    // A path that resolves out of the project is reported as it is on disk, as the loader sees it
    // natively: a symlinked folder the loader skips stays skipped, and reading or listing one fails.
    fn is_symlink(&self, path: &Path) -> bool {
        self.fs.is_symlink(path)
    }
    fn is_file(&self, path: &Path) -> bool {
        self.probe(path, |fs, p| fs.is_file(p))
    }
    fn is_dir(&self, path: &Path) -> bool {
        self.probe(path, |fs, p| fs.is_dir(p))
    }
    fn exists(&self, path: &Path) -> bool {
        self.probe(path, |fs, p| fs.exists(p))
    }
}

impl Recording {
    fn probe(&self, path: &Path, test: impl Fn(&dyn Fs, &Path) -> bool) -> bool {
        match self.project.contain(&*self.fs, path) {
            Ok(real) => test(&*self.fs, &real),
            Err(e) if e.kind() == std::io::ErrorKind::PermissionDenied => test(&*self.fs, path),
            Err(_) => false,
        }
    }
}

/// The deterministic bundle bytes and relative public files to copy separately.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Capture {
    pub app: String,
    pub vendor: String,
    pub manifest: String,
    pub public_files: Vec<String>,
}

/// Capture exactly the files read by loading and compiling, through the caller's filesystem.
pub fn capture(fs: Rc<dyn Fs>, project: &Path, packages: bool) -> Result<Capture, Vec<Diag>> {
    let root = crate::project_root::ProjectRoot::new(&*fs, project).map_err(|e| vec![io(e)])?;
    let project = root.real().to_path_buf();
    let recording = Rc::new(Recording {
        project: root,
        files: RefCell::new(BTreeSet::new()),
        canonical: RefCell::new(BTreeMap::new()),
        fs: fs.clone(),
        packages,
    });
    let entry = project.join(crate::layout::CONFIG);
    let program = loader::load_from(recording.clone(), &entry)?;
    let built = pipeline::build(&project, &program, || Ok(pipeline::Previous::none()), |_| None)?;
    capture_after_build(fs, &project, recording, &program, &built).map_err(|d| vec![d])
}

fn capture_after_build(
    fs: Rc<dyn Fs>,
    project: &Path,
    recording: Rc<Recording>,
    program: &loader::Program,
    built: &pipeline::Built,
) -> Result<Capture, Diag> {
    if built.plugins.as_ref().is_some_and(|p| !p.plugins.is_empty()) {
        return Err(failure(
            "hosted apps cannot install WordPress plugins; the host provides the platform",
        ));
    }
    let mut app = SourceBundle::default();
    let mut vendor = SourceBundle::default();
    if !program.layout.is_root() && fs.exists(&project.join(program.layout.old_ledger())) {
        return Err(crate::pipeline::moved_ledger_for(&program.layout));
    }
    let migration_dir = project.join(program.layout.migrations());
    if fs.is_dir(&migration_dir) {
        for path in recording.read_dir(&migration_dir).map_err(io)? {
            let name = path.file_name().unwrap_or_default().to_string_lossy().into_owned();
            if fs.is_dir(&path) {
                for child in recording.read_dir(&path).map_err(io)? {
                    let file = child.file_name().unwrap_or_default().to_string_lossy().into_owned();
                    let rel = format!("{name}/{file}");
                    safe_migration_name(&rel)?;
                    recording.read_to_string(&child).map_err(io)?;
                }
            } else {
                safe_migration_name(&name)?;
                recording.read_to_string(&path).map_err(io)?;
            }
        }
    }
    let scoped = recording.project.scoped(&*fs);
    let mut sync_bytes = 0usize;
    for collection in built.schema.collections.values() {
        let Some(sync) = &collection.sync else { continue };
        for path in sync_files(&scoped, project, sync)? {
            let bytes = recording.read(&path).map_err(io)?;
            sync_bytes += bytes.len();
            if sync_bytes > 8 * 1024 * 1024 {
                return Err(failure("synced files exceed the 8 MiB source bundle limit")
                    .code(crate::diag::Code::SyncFilesTooLarge));
            }
        }
    }
    for path in recording.files.borrow().iter() {
        safe_input(path)?;
        let bundle = if is_vendor(path) { &mut vendor } else { &mut app };
        let bytes = scoped.read(&project.join(path)).map_err(io)?;
        match String::from_utf8(bytes) {
            Ok(text) => {
                bundle.files.insert(path.clone(), text);
            }
            Err(err) => {
                bundle.binary.insert(path.clone(), base64_encode(&err.into_bytes()));
            }
        }
    }
    for (path, canonical) in recording.canonical.borrow().iter() {
        safe_input(path)?;
        safe_input(canonical)?;
        let bundle = if is_vendor(path) { &mut vendor } else { &mut app };
        bundle.canonical.insert(path.clone(), canonical.clone());
    }
    let app = serde_json::to_string(&app).map_err(|e| failure(e.to_string()))?;
    let vendor = serde_json::to_string(&vendor).map_err(|e| failure(e.to_string()))?;
    let manifest = manifest_for(&built.schema.name, &app, &vendor);
    let mut public_files = Vec::new();
    capture_assets(&scoped, &project.join("public"), project, &mut public_files)?;
    public_files.sort();
    crate::assets::require_frontend_styles(program, |file| {
        public_files.binary_search(&format!("public/{file}")).is_ok()
    })?;
    Ok(Capture {
        app,
        vendor,
        manifest,
        public_files,
    })
}

/// Sync globs are a single project-relative directory and extension, validated by extraction.
fn sync_files(fs: &dyn Fs, root: &Path, sync: &serde_json::Value) -> Result<Vec<PathBuf>, Diag> {
    let directory = root.join(sync["dir"].as_str().unwrap());
    if !fs.exists(&directory) {
        return Ok(Vec::new());
    }
    let mut paths = Vec::new();
    match crate::sync::files::shape(sync) {
        // `AGENTS.md`: the one file, when it is there.
        crate::sync::files::Shape::File(name) => {
            let path = directory.join(name);
            if fs.is_symlink(&path) {
                return Err(failure(format!("{}: sync entry is a symbolic link", path.display())));
            }
            if fs.exists(&path) {
                paths.push(path);
            }
        }
        // `skills/*/SKILL.md`: every folder with the entry file, and every file in it but hidden ones.
        crate::sync::files::Shape::Bundle(entry) => {
            for folder in fs.read_dir(&directory).map_err(io)? {
                if fs.is_symlink(&folder) || !fs.is_dir(&folder) || !fs.exists(&folder.join(&entry)) {
                    continue;
                }
                if fs.is_symlink(&folder.join(&entry)) {
                    return Err(failure(format!(
                        "{}: sync entry is a symbolic link",
                        folder.join(&entry).display()
                    )));
                }
                let mut pending = vec![folder.clone()];
                while let Some(dir) = pending.pop() {
                    for path in fs.read_dir(&dir).map_err(io)? {
                        let rel = relative(&folder, &path).map_err(io)?;
                        if crate::sync::files::hidden(&rel) || fs.is_symlink(&path) {
                            continue;
                        }
                        if fs.is_dir(&path) {
                            pending.push(path);
                        } else {
                            paths.push(path);
                        }
                    }
                }
            }
        }
        // `content/docs/**/*.md` walks the folders below too (`crate::sync::tree`), never a symlink.
        crate::sync::files::Shape::Flat | crate::sync::files::Shape::Tree => {
            let mut pending = vec![directory];
            while let Some(dir) = pending.pop() {
                for path in fs.read_dir(&dir).map_err(io)? {
                    if sync["nested"] == true && !fs.is_symlink(&path) && fs.is_dir(&path) {
                        pending.push(path);
                    } else if path.extension().and_then(|e| e.to_str()) == sync["format"].as_str() {
                        paths.push(path);
                    }
                }
            }
        }
    }
    paths.sort();
    for path in &paths {
        safe_input(&relative(root, path).map_err(io)?)?;
        safe_input(&relative(root, &fs.canonicalize(path).map_err(io)?).map_err(io)?)?;
        if !fs.is_file(path) {
            return Err(failure(format!("sync input must be a file: {}", path.display())));
        }
    }
    Ok(paths)
}

fn capture_assets(fs: &dyn Fs, from: &Path, root: &Path, files: &mut Vec<String>) -> Result<(), Diag> {
    if fs.is_symlink(from) {
        return Err(failure("public assets cannot contain symlinks or special files"));
    }
    if !fs.exists(from) {
        return Ok(());
    }
    if !fs.is_dir(from) {
        return Err(failure("public assets root must be a real directory"));
    }
    for path in fs.read_dir(from).map_err(io)? {
        safe_input(&path.file_name().unwrap_or_default().to_string_lossy())?;
        if fs.is_symlink(&path) {
            return Err(failure("public assets cannot contain symlinks or special files"));
        }
        if fs.is_dir(&path) {
            capture_assets(fs, &path, root, files)?;
        } else if fs.is_file(&path) {
            files.push(relative(root, &path).map_err(io)?);
        } else {
            return Err(failure("public assets cannot contain symlinks or special files"));
        }
    }
    Ok(())
}

/// Capture installed sources for the native CLI. The destination must be new.
#[cfg(feature = "host")]
pub fn sources(project: &Path, destination: &Path) -> Result<Manifest, Diag> {
    #[cfg(feature = "cli")]
    let _frontend = crate::frontend::prepare_styles(project).map_err(|mut d| d.remove(0))?;
    write_sources(project, destination, true)
}

#[cfg(feature = "host")]
pub(crate) fn write_sources(project: &Path, destination: &Path, packages: bool) -> Result<Manifest, Diag> {
    let captured = capture(Rc::new(loader::Disk), project, packages).map_err(|mut d| d.remove(0))?;
    write_capture(
        project,
        destination,
        [(APP_FILE, &captured.app), (VENDOR_FILE, &captured.vendor)],
        &captured.manifest,
    )
}

/// A capture's two bundles and manifest, and the project's `public/`, into a new directory.
#[cfg(feature = "host")]
pub(crate) fn write_capture(
    project: &Path,
    destination: &Path,
    bundles: [(&str, &String); 2],
    manifest: &str,
) -> Result<Manifest, Diag> {
    std::fs::create_dir(destination).map_err(io)?;
    for (name, text) in bundles {
        std::fs::write(destination.join(name), text).map_err(io)?;
    }
    std::fs::write(destination.join(MANIFEST_FILE), manifest).map_err(io)?;
    public_assets(&project.join("public"), Some(&destination.join("public")))?;
    serde_json::from_str(manifest).map_err(|e| failure(e.to_string()))
}

/// The manifest of a capture whose bundles are `app` and `vendor`.
pub(crate) fn manifest_for(name: &str, app: &str, vendor: &str) -> String {
    serde_json::to_string(&Manifest {
        format: FORMAT.into(),
        name: name.into(),
        app_sha256: hash(app.as_bytes()),
        vendor_sha256: hash(vendor.as_bytes()),
    })
    .unwrap()
}

fn is_vendor(path: &str) -> bool {
    path.split('/').any(|part| part == "node_modules")
}

fn safe_input(path: &str) -> Result<(), Diag> {
    if path.is_empty()
        || path.contains('\\')
        || path.split('/').any(|s| s.is_empty() || s == "." || s == "..")
        || path.to_ascii_lowercase().ends_with(".php")
        || Path::new(path).has_root()
    {
        return Err(failure(format!("invalid hosted input: {path}")));
    }
    Ok(())
}

fn safe_migration_name(name: &str) -> Result<(), Diag> {
    safe_input(name)?;
    if let Some((id, file)) = name.split_once('/')
        && !file.contains('/')
        && crate::migrate::is_migration_id(id)
        && matches!(file, "ops.json" | "migration.sql")
    {
        return Ok(());
    }
    if name == "snapshot.json"
        || (name.len() > 9
            && name.as_bytes()[..4].iter().all(u8::is_ascii_digit)
            && name.as_bytes()[4] == b'_'
            && name.ends_with(".sql")
            && !name.contains('/'))
    {
        return Ok(());
    }
    Err(failure(format!("invalid hosted migration metadata: {name}")))
}

#[cfg(feature = "host")]
fn public_assets(from: &Path, to: Option<&Path>) -> Result<(), Diag> {
    match std::fs::symlink_metadata(from) {
        Err(error) if error.kind() == std::io::ErrorKind::NotFound => return Ok(()),
        Err(error) => return Err(io(error)),
        Ok(metadata) if !metadata.is_dir() => return Err(failure("public assets root must be a real directory")),
        Ok(_) => {}
    }
    if let Some(to) = to {
        std::fs::create_dir_all(to).map_err(io)?;
    }
    for entry in std::fs::read_dir(from).map_err(io)? {
        let entry = entry.map_err(io)?;
        let name = entry.file_name();
        safe_input(&name.to_string_lossy())?;
        let kind = entry.file_type().map_err(io)?;
        if kind.is_dir() {
            public_assets(&entry.path(), to.map(|to| to.join(&name)).as_deref())?;
        } else if kind.is_file() {
            if let Some(to) = to {
                std::fs::copy(entry.path(), to.join(name)).map_err(io)?;
            }
        } else {
            return Err(failure("public assets cannot contain symlinks or special files"));
        }
    }
    Ok(())
}

#[cfg(feature = "host")]
struct CapturedFs {
    root: PathBuf,
    sources: SourceBundle,
}
#[cfg(feature = "host")]
impl CapturedFs {
    fn key(&self, path: &Path) -> Option<String> {
        relative(&self.root, path).ok()
    }
}
#[cfg(feature = "host")]
impl Fs for CapturedFs {
    fn captured(&self) -> bool {
        true
    }

    fn read_dir(&self, path: &Path) -> std::io::Result<Vec<PathBuf>> {
        let prefix = self
            .key(path)
            .ok_or_else(|| std::io::Error::other("input escapes source bundle"))?;
        let prefix = if prefix.is_empty() { prefix } else { prefix + "/" };
        let children: BTreeSet<_> = self
            .sources
            .files
            .keys()
            .chain(self.sources.binary.keys())
            .chain(self.sources.canonical.keys())
            .filter_map(|p| p.strip_prefix(&prefix))
            .filter_map(|p| p.split('/').next())
            .map(|p| path.join(p))
            .collect();
        Ok(children.into_iter().collect())
    }

    fn read_to_string(&self, path: &Path) -> std::io::Result<String> {
        let real = self.canonicalize(path)?;
        self.sources
            .files
            .get(&self.key(&real).unwrap())
            .cloned()
            .ok_or_else(|| std::io::Error::new(std::io::ErrorKind::NotFound, "module not captured"))
    }
    fn read(&self, path: &Path) -> std::io::Result<Vec<u8>> {
        let real = self.canonicalize(path)?;
        let key = self.key(&real).unwrap();
        if let Some(text) = self.sources.files.get(&key) {
            return Ok(text.as_bytes().to_vec());
        }
        if let Some(encoded) = self.sources.binary.get(&key) {
            return base64_decode(encoded).ok_or_else(|| {
                std::io::Error::new(std::io::ErrorKind::InvalidData, "invalid base64 in source bundle")
            });
        }
        Err(std::io::Error::new(std::io::ErrorKind::NotFound, "module not captured"))
    }
    fn canonicalize(&self, path: &Path) -> std::io::Result<PathBuf> {
        let key = self
            .key(path)
            .ok_or_else(|| std::io::Error::other("input escapes source bundle"))?;
        let canonical = self.sources.canonical.get(&key).unwrap_or(&key);
        if !self.sources.files.contains_key(canonical)
            && !self.sources.binary.contains_key(canonical)
            && !self.is_dir(&self.root.join(canonical))
        {
            return Err(std::io::Error::new(std::io::ErrorKind::NotFound, key));
        }
        Ok(self.root.join(canonical))
    }
    fn is_file(&self, path: &Path) -> bool {
        self.key(path).is_some_and(|p| {
            let target = self.sources.canonical.get(&p).unwrap_or(&p);
            self.sources.files.contains_key(target) || self.sources.binary.contains_key(target)
        })
    }
    fn is_dir(&self, path: &Path) -> bool {
        self.key(path).is_some_and(|p| {
            if p.is_empty() {
                return true;
            }
            let prefix = p + "/";
            self.sources
                .files
                .keys()
                .chain(self.sources.binary.keys())
                .any(|f| f.starts_with(&prefix))
        })
    }
    fn exists(&self, path: &Path) -> bool {
        self.is_file(path) || self.is_dir(path)
    }
}

/// Compile a captured source tree with a host-owned previous compiled tree as the migration baseline.
/// Executable output is compiler-generated. Uploaded migration metadata is archived separately.
/// The output directory must not exist yet.
#[cfg(feature = "host")]
pub fn compile(
    source: &Path,
    output: &Path,
    assets: &Path,
    previous: Option<&Path>,
) -> Result<serde_json::Value, Diag> {
    compile_tree(source, output, assets, previous, true).map(|compiled| compiled.manifest)
}

/// The app and vendor bundles of a captured source tree, each checked against its manifest hash on
/// the bytes as captured, with every path validated and module ownership (app or vendor) checked.
#[cfg(feature = "host")]
pub(crate) fn read_bundles(source: &Path, files: [(&str, &String); 2]) -> Result<SourceBundle, Diag> {
    let [(app, app_hash), (vendor, vendor_hash)] = files;
    check_bundles([
        (app, std::fs::read(source.join(app)).map_err(io)?, app_hash),
        (vendor, std::fs::read(source.join(vendor)).map_err(io)?, vendor_hash),
    ])
}

/// [`read_bundles`] on bytes already read: (file name, bytes, expected hash) for app, then vendor.
#[cfg(feature = "host")]
pub(crate) fn check_bundles(files: [(&str, Vec<u8>, &String); 2]) -> Result<SourceBundle, Diag> {
    let mut sources = SourceBundle::default();
    for ((file, bytes, expected), vendor) in files.into_iter().zip([false, true]) {
        if hash(&bytes) != *expected {
            return Err(failure(format!("source bundle hash mismatch: {file}")));
        }
        let bundle: SourceBundle = serde_json::from_slice(&bytes).map_err(|e| failure(e.to_string()))?;
        for path in bundle
            .files
            .keys()
            .chain(bundle.binary.keys())
            .chain(bundle.canonical.keys())
            .chain(bundle.canonical.values())
        {
            safe_input(path)?;
        }
        if bundle
            .files
            .keys()
            .chain(bundle.binary.keys())
            .chain(bundle.canonical.keys())
            .any(|p| is_vendor(p) != vendor)
        {
            return Err(failure("app and vendor module ownership mismatch"));
        }
        sources.files.extend(bundle.files);
        sources.binary.extend(bundle.binary);
        sources.canonical.extend(bundle.canonical);
    }
    Ok(sources)
}

/// What a build store records beside the compiled tree.
#[cfg(feature = "host")]
pub(crate) struct Compiled {
    pub manifest: serde_json::Value,
    pub name: String,
    /// The app has an auth collection, so it mounts `spacepress-identity`.
    pub identity: bool,
    pub admin: bool,
    /// `sealed: true`: the plugin slugs a host lets load, SpacePress's own and the platform's.
    pub sealed: Option<Vec<String>>,
    /// The names of the jobs the app declares, sorted.
    pub jobs: Vec<String>,
}

/// The line of a sync file that sets `key`: `key:` in front matter, `"key"` in JSON. Line 1 when
/// the file doesn't name it (a missing field).
#[cfg(feature = "host")]
fn field_line(text: &str, key: &str) -> usize {
    let quoted = format!("\"{key}\"");
    text.lines()
        .position(|line| {
            let line = line.trim_start();
            line.strip_prefix(key).is_some_and(|rest| rest.starts_with(':')) || line.starts_with(&quoted)
        })
        .map_or(1, |index| index + 1)
}

/// What the seed would refuse in one record's fields, as (field, message, help), in the runtime's
/// own words (`Sync\Wire::decode`, `Schema::normalize`, `Schema::checkRules`, `Db::insert`).
///
/// Only what a file alone decides: an unknown field, a missing or null required field, a value
/// outside an `enum`, text where a column takes text, and `min`/`max`. References, patterns,
/// validators and nested values are checked when the record is written, and so is every value of
/// a kind with a `beforeCreate` or `beforeUpdate` hook, which may change it first.
#[cfg(feature = "host")]
fn seed_field_problem(
    collection: &crate::schema::Collection,
    fields: &serde_json::Map<String, serde_json::Value>,
    runtime_fields: bool,
) -> Option<(String, String, Option<String>)> {
    use crate::schema::HookKind;
    use serde_json::Value;
    let primary_key = collection.primary_key().map(|c| c.name.as_str());
    let content = collection.content.as_deref();
    let translations = |c: &Column| c.name == "translations" && collection.localized && c.system;
    // `Sync\Wire::fieldNames`: the fields a record may carry.
    let writable = |c: &Column| {
        Some(c.name.as_str()) != primary_key
            && Some(c.name.as_str()) != content
            && c.name != "uid"
            && !c.read_only
            && c.on_update.is_none()
            && !c.hidden
            && (!c.derived || translations(c))
    };
    let hooked = [HookKind::BeforeCreate, HookKind::BeforeUpdate]
        .iter()
        .any(|hook| collection.hooks.contains_key(hook));
    let count = |n: f64, unit: &str| {
        let shown = if n.fract() == 0.0 {
            format!("{}", n as i64)
        } else {
            n.to_string()
        };
        match unit {
            "" => shown,
            unit => format!("{shown} {unit}{}", if n == 1.0 { "" } else { "s" }),
        }
    };
    for (name, value) in fields {
        let Some(column) = collection.columns.get(name).filter(|c| writable(c)) else {
            // With `runtimeSchema` the site may have fields this build doesn't declare.
            if runtime_fields {
                continue;
            }
            let names = collection
                .columns
                .values()
                .filter(|c| writable(c))
                .map(|c| c.name.as_str());
            return Some((
                name.clone(),
                format!("Unknown or generated field '{name}'"),
                crate::diag::suggest(name, names).map(|near| format!("did you mean `{near}`?")),
            ));
        };
        // Drafts' own fields and references follow rules the write applies, and a hook runs
        // before the checks below and may change the value they see.
        if column.system || column.references.is_some() || hooked {
            continue;
        }
        let stringy = column.ty.is_stringy() || column.ty == ColType::RichText;
        if value.is_null() {
            if column.not_null && column.default.is_none() && column.ty != ColType::Slug {
                return Some((name.clone(), format!("{name} is required"), None));
            }
            continue;
        }
        if matches!(column.ty, ColType::Text | ColType::RichText) && !value.is_string() {
            return Some((
                name.clone(),
                format!("{name} must be a string"),
                (value.is_number() || value.is_boolean()).then(|| format!("quote it: `{name}: \"{value}\"`")),
            ));
        }
        if column.ty != ColType::Select
            && let (Some(allowed), Some(given)) = (&column.enum_values, value.as_str())
            && !allowed.iter().any(|v| v == given)
        {
            return Some((
                name.clone(),
                format!("{name} must be one of: {}", allowed.join(", ")),
                None,
            ));
        }
        let (size, unit) = match value {
            Value::String(text) if stringy => (text.chars().count() as f64, "character"),
            Value::Array(items)
                if matches!(
                    column.ty,
                    ColType::MediaList | ColType::Select | ColType::Repeater | ColType::Blocks
                ) =>
            {
                (items.len() as f64, "item")
            }
            Value::Number(n) if matches!(column.ty, ColType::Integer | ColType::Real) => {
                (n.as_f64().unwrap_or_default(), "")
            }
            _ => continue,
        };
        let verb = if unit == "item" { "have" } else { "be" };
        if let Some(min) = column.rules.min.filter(|min| size < *min) {
            return Some((
                name.clone(),
                format!("{name} must {verb} at least {}", count(min, unit)),
                None,
            ));
        }
        if let Some(max) = column.rules.max.filter(|max| size > *max) {
            let has = match unit {
                "" => String::new(),
                unit => format!("it has {}", count(size, unit)),
            };
            return Some((
                name.clone(),
                format!("{name} must {verb} at most {}", count(max, unit)),
                (!has.is_empty()).then_some(has),
            ));
        }
    }
    // A new record needs every required field (`Db::insert`); WooCommerce fills its own.
    if collection.commerce.is_none() {
        for column in collection.columns.values() {
            if writable(column)
                && !column.system
                && !column.optional_on_insert()
                && Some(column.name.as_str()) != collection.slug.as_deref()
                && !collection.before_create_fills.contains(&column.name)
                && !fields.contains_key(&column.name)
            {
                return Some((column.name.clone(), format!("{} is required", column.name), None));
            }
        }
    }
    None
}

/// The first HTML block of a Markdown body, as (line in the body, its opening text). The runtime
/// reads one as a Custom HTML block (`core/html`), which `Sync\Markdown::fromBlocks` refuses to
/// write back, so the record would be refused when it is seeded. HTML inside a line of text is
/// kept, and code is text.
///
/// A body that holds serialized blocks (`<!-- wp:`) is read by WordPress's own parser, and one
/// that writes a component's tag (`<Callout>`, when the app has components content may use) is
/// split around its tags and judged by what it reads back as: the runtime decides both.
#[cfg(feature = "host")]
fn markdown_html_block(body: &str, components: bool) -> Option<(usize, String)> {
    use pulldown_cmark::{Event, Parser, Tag};
    if body.contains("<!-- wp:")
        || components
            && body.lines().any(|line| {
                line.strip_prefix('<')
                    .is_some_and(|rest| rest.starts_with(|c: char| c.is_ascii_uppercase()))
            })
    {
        return None;
    }
    for (event, range) in Parser::new(body).into_offset_iter() {
        if !matches!(event, Event::Start(Tag::HtmlBlock)) {
            continue;
        }
        let html = body[range.clone()].trim();
        // pulldown-cmark's CommonMark adds `search` to the block tags; the runtime's
        // league/commonmark doesn't, and reads `<search>` as inline HTML in a paragraph.
        if html.get(..7).is_some_and(|tag| tag.eq_ignore_ascii_case("<search"))
            && html[7..].starts_with(|c: char| c == '>' || c == '/' || c.is_ascii_whitespace())
        {
            continue;
        }
        let line = body[..range.start].matches('\n').count() + 1;
        let shown = html.lines().next().unwrap_or_default();
        let shown = match shown.char_indices().nth(60) {
            Some((end, _)) => format!("{}…", &shown[..end]),
            None => shown.to_string(),
        };
        return Some((line, shown));
    }
    None
}

#[cfg(feature = "host")]
fn seed_diagnostic(path: &Path, text: &str, line: usize, message: String) -> Diag {
    let file = crate::diag::register_file(path, text);
    let start = text
        .split_inclusive('\n')
        .take(line.saturating_sub(1))
        .map(str::len)
        .sum::<usize>() as u32;
    Diag::new(
        Span {
            file,
            start,
            end: start,
        },
        message,
    )
}

/// Each synced kind's files as seed records (`wp spacepress seed --records`), as a publish seeds a Space:
/// one `{collection, format, records}` document per kind, by kind name, parents before children.
///
/// With `check`, a file the seed would refuse on the site is an error here, at the file and the
/// field ([`seed_field_problem`], [`markdown_html_block`]): what a project built from disk gets,
/// where the author can fix the file. A captured source bundle is compiled without it, as before:
/// the site answers for each record there, and one it already has is kept whatever its file says.
#[cfg(feature = "host")]
pub(crate) fn seed_records(
    fs: &dyn Fs,
    root: &Path,
    schema: &crate::schema::Schema,
    check: bool,
) -> Result<Vec<(String, serde_json::Value)>, Diag> {
    let project = crate::project_root::ProjectRoot::new(fs, root).map_err(io)?;
    let scoped = project.scoped(fs);
    let root = project.real();
    let mut seeds = Vec::new();
    for (name, collection) in &schema.collections {
        let Some(sync) = &collection.sync else { continue };
        let mut records = Vec::new();
        // uid → the file that has it, so a copied file's error names both.
        let mut uids: BTreeMap<String, String> = BTreeMap::new();
        let mut validate = |path: &Path,
                            text: &str,
                            uid: &str,
                            fields: &serde_json::Map<String, serde_json::Value>,
                            body: Option<&str>| {
            let diagnostic = |line, message| seed_diagnostic(path, text, line, message);
            let shown = relative(root, path).map_err(io)?;
            if let Some(other) = uids.insert(uid.to_owned(), shown.clone()) {
                return Err(diagnostic(
                    field_line(text, "uid"),
                    format!("{shown} and {other} have the same uid {uid}"),
                )
                .help("a copied file keeps its `uid` line: delete that line from the copy"));
            }
            // What the seed would refuse, found here so the build names the file and the field.
            if check
                && let Some((field, message, help)) =
                    seed_field_problem(collection, fields, schema.runtime_schema.is_some())
            {
                let problem = diagnostic(field_line(text, &field), message);
                return Err(match help {
                    Some(help) => problem.help(help),
                    None => problem,
                });
            }
            if check
                && sync["format"] == "md"
                && collection
                    .content
                    .as_ref()
                    .is_some_and(|c| collection.columns.get(c).is_some_and(|c| c.ty == ColType::RichText))
                && let Some(body) = body
                && let Some((line, html)) = markdown_html_block(body, !schema.blocks.is_empty())
            {
                // The body is the end of the file, so its lines count from where the front matter stops.
                let first = text.lines().count().saturating_sub(body.lines().count());
                return Err(diagnostic(
                    first + line,
                    format!("`{html}` is an HTML block, which a Markdown file can't hold: WordPress stores it as a Custom HTML block that can't be written back as Markdown"),
                )
                .help("write it in Markdown, or put the markup in a component the content may use (`export const blocks` in sp/components/) and write its tag"));
            }
            Ok(shown)
        };
        let nested = sync["nested"] == true;
        let sync_dir = root.join(sync["dir"].as_str().unwrap_or("."));
        if let shape @ (crate::sync::files::Shape::File(_) | crate::sync::files::Shape::Bundle(_)) =
            crate::sync::files::shape(sync)
        {
            let records = placed_seed_records(&scoped, root, name, collection, &shape, &mut validate)?;
            seeds.push((
                name.clone(),
                serde_json::json!({"collection":name,"format":sync["format"],"records":records}),
            ));
            continue;
        }
        // A folder tree: (record index, the file holding its parent), resolved once every file is read.
        let mut parents: Vec<(usize, Option<String>)> = Vec::new();
        let mut by_path: BTreeMap<String, String> = BTreeMap::new();
        for path in sync_files(&scoped, root, sync)? {
            let text = scoped.read_to_string(&path).map_err(io)?;
            let parsed = if sync["format"] == "md" {
                crate::sync::files::md_record(&text)
            } else {
                crate::sync::files::json_record(&text, collection.content.is_some())
            };
            let diagnostic = |line, message| seed_diagnostic(&path, &text, line, message);
            let (mut fields, body) = parsed.map_err(|(line, message)| diagnostic(line, message))?;
            if collection.commerce.as_deref() == Some("product")
                && fields.get("price").is_some_and(|v| !v.is_string() && !v.is_null())
            {
                return Err(diagnostic(
                    1,
                    "price must be an exact decimal string (quote it in front matter)".into(),
                ));
            }
            // Below the sync folder: what a folder-tree file is named by, and its stable identity.
            let below = relative(&sync_dir, &path).map_err(io)?;
            let place = if nested {
                let (slug, parent) = crate::sync::files::tree_place(&below, sync["format"].as_str().unwrap_or("md"))
                    .map_err(|message| diagnostic(1, message))?;
                let slug_col = collection.slug.clone().expect("a folder-tree sync has a slug");
                for (key, what) in [(slug_col.as_str(), "slug"), ("parent", "parent")] {
                    if fields.contains_key(key) {
                        return Err(diagnostic(
                            1,
                            format!("`{key}` comes from where the file is: its {what} is set by its path ({below})"),
                        ));
                    }
                }
                fields.insert(slug_col, serde_json::Value::String(slug));
                Some(parent)
            } else {
                None
            };
            if place.is_some() {
                // Slugs are unique in a kind, and a file without a uid is identified by its slug.
                let slug = fields[collection.slug.as_deref().unwrap_or("slug")]
                    .as_str()
                    .unwrap_or_default()
                    .to_string();
                if let Some((other, _)) = by_path.iter().find(|(p, _)| {
                    crate::sync::files::tree_place(p, sync["format"].as_str().unwrap_or("md"))
                        .is_ok_and(|(s, _)| s == slug)
                }) {
                    return Err(diagnostic(
                        1,
                        format!(
                            "{below} and {other} both have the slug `{slug}`; a kind's slugs are unique, so rename one"
                        ),
                    ));
                }
            }
            let uid = match fields.shift_remove("uid") {
                None if nested => crate::sync::uid::for_tree_file(
                    name,
                    fields[collection.slug.as_deref().unwrap_or("slug")]
                        .as_str()
                        .unwrap_or_default(),
                ),
                None => crate::sync::uid::for_file(name, &path.file_name().unwrap_or_default().to_string_lossy()),
                Some(serde_json::Value::String(uid)) if crate::sync::uid::valid(&uid) => uid,
                Some(_) => {
                    return Err(diagnostic(
                        1,
                        "uid must be zr_ followed by 20 lowercase hex characters".into(),
                    ));
                }
            };
            let shown = validate(&path, &text, &uid, &fields, body.as_deref())?;
            if let Some(parent) = place {
                parents.push((records.len(), parent));
                by_path.insert(below, uid.clone());
            }
            records.push(serde_json::json!({"uid":uid,"fields":fields,"body":body,"path":shown}));
        }
        if nested {
            // Each record's parent is its folder's index file, by uid; parents are seeded before
            // their children, so every reference names a row that already exists.
            let mut depth = vec![0usize; records.len()];
            for (index, parent) in &parents {
                if let Some(parent) = parent {
                    let Some(uid) = by_path.get(parent) else {
                        return Err(failure(format!(
                            "{}: its folder has no {}, the page the folder stands for",
                            records[*index]["path"].as_str().unwrap_or_default(),
                            parent
                        )));
                    };
                    records[*index]["fields"]["parent"] = serde_json::Value::String(uid.clone());
                    depth[*index] = parent.matches('/').count();
                }
            }
            let mut ordered: Vec<(usize, serde_json::Value)> = depth.into_iter().zip(records).collect();
            ordered.sort_by(|a, b| {
                a.0.cmp(&b.0)
                    .then_with(|| a.1["path"].as_str().cmp(&b.1["path"].as_str()))
            });
            records = ordered.into_iter().map(|(_, r)| r).collect();
        }
        seeds.push((
            name.clone(),
            serde_json::json!({"collection":name,"format":sync["format"],"records":records}),
        ));
    }
    Ok(seeds)
}

/// Seed records of a single-file (`AGENTS.md`) or folder-per-record (`skills/*/SKILL.md`) sync,
/// each with the uid `spacepress sync` gives it: from its front matter, else from its place.
#[cfg(feature = "host")]
fn placed_seed_records(
    fs: &dyn Fs,
    root: &Path,
    name: &str,
    collection: &crate::schema::Collection,
    shape: &crate::sync::files::Shape,
    validate: &mut impl FnMut(
        &Path,
        &str,
        &str,
        &serde_json::Map<String, serde_json::Value>,
        Option<&str>,
    ) -> Result<String, Diag>,
) -> Result<Vec<serde_json::Value>, Diag> {
    use crate::sync::files::{self as layout, Shape};
    let sync = collection.sync.as_ref().expect("a placed sync");
    let sync_dir = root.join(sync["dir"].as_str().unwrap_or("."));
    let mut grouped: BTreeMap<PathBuf, Vec<PathBuf>> = BTreeMap::new();
    for path in sync_files(fs, root, sync)? {
        let key = match shape {
            Shape::Bundle(_) => {
                let below = relative(&sync_dir, &path).map_err(io)?;
                sync_dir.join(below.split('/').next().unwrap_or_default())
            }
            _ => path.clone(),
        };
        grouped.entry(key).or_default().push(path);
    }
    let slug_col = collection.slug.clone().unwrap_or_else(|| "slug".into());
    let mut out = Vec::new();
    for (key, paths) in grouped {
        let (entry_path, slug) = match shape {
            Shape::File(file) => (sync_dir.join(file), None),
            Shape::Bundle(entry) => (
                key.join(entry),
                Some(key.file_name().unwrap_or_default().to_string_lossy().into_owned()),
            ),
            _ => unreachable!("only placed shapes"),
        };
        let shown = relative(root, &entry_path).map_err(io)?;
        let text = fs.read_to_string(&entry_path).map_err(io)?;
        let parsed = if sync["format"] == "json" {
            layout::json_record(&text, collection.content.is_some())
        } else {
            layout::md_record_plain(&text)
        };
        let (mut fields, body) = parsed.map_err(|(line, message)| failure(format!("{shown}:{line}: {message}")))?;
        let derived = match (&slug, shape) {
            (Some(slug), _) => {
                if !layout::valid_slug(slug) {
                    return Err(failure(format!(
                        "{shown}: `{slug}` isn't a slug: name folders with lowercase letters, digits and single hyphens"
                    )));
                }
                for key in [slug_col.as_str(), layout::BUNDLE_FILES] {
                    if fields.contains_key(key) {
                        return Err(failure(format!(
                            "{shown}: `{key}` comes from the folder; remove it from the front matter"
                        )));
                    }
                }
                let mut companions = Vec::new();
                for path in paths.iter().filter(|p| **p != entry_path) {
                    companions.push((relative(&key, path).map_err(io)?, fs.read(path).map_err(io)?));
                }
                fields.insert(slug_col.clone(), serde_json::Value::String(slug.clone()));
                fields.insert(
                    layout::BUNDLE_FILES.into(),
                    layout::manifest(&companions)
                        .map_err(|why| failure(format!("{}/{why}", relative(root, &key).unwrap_or_default())))?,
                );
                crate::sync::uid::for_tree_file(name, slug)
            }
            (None, Shape::File(file)) => crate::sync::uid::for_file(name, file),
            _ => unreachable!("only placed shapes"),
        };
        let uid = match fields.shift_remove("uid") {
            None => derived,
            Some(serde_json::Value::String(uid)) if crate::sync::uid::valid(&uid) => uid,
            Some(_) => {
                return Err(failure(format!(
                    "{shown}: uid must be zr_ followed by 20 lowercase hex characters"
                )));
            }
        };
        validate(&entry_path, &text, &uid, &fields, body.as_deref())?;
        out.push(serde_json::json!({"uid": uid, "fields": fields, "body": body, "path": shown}));
    }
    Ok(out)
}

/// `compile`, optionally without the schema-independent runtime plugins (a build store keeps
/// those once per revision).
#[cfg(feature = "host")]
pub(crate) fn compile_tree(
    source: &Path,
    output: &Path,
    assets: &Path,
    previous: Option<&Path>,
    runtime: bool,
) -> Result<Compiled, Diag> {
    let bytes = std::fs::read(source.join(MANIFEST_FILE)).map_err(io)?;
    let manifest: Manifest = serde_json::from_slice(&bytes).map_err(|e| failure(e.to_string()))?;
    if manifest.format != FORMAT
        || manifest.name.is_empty()
        || !manifest
            .name
            .bytes()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'-')
    {
        return Err(failure("invalid source bundle format or app name"));
    }
    let sources = read_bundles(
        source,
        [(APP_FILE, &manifest.app_sha256), (VENDOR_FILE, &manifest.vendor_sha256)],
    )?;
    let layout = sources
        .files
        .get(crate::layout::CONFIG)
        .map(|src| crate::layout::Layout::from_config_source(Path::new(crate::layout::CONFIG), src))
        .transpose()?
        .unwrap_or_default();
    let old_ledger = layout.old_ledger();
    if !layout.is_root()
        && sources.files.keys().any(|path| {
            path.strip_prefix(&old_ledger)
                .is_some_and(|suffix| suffix.starts_with('/'))
        })
    {
        return Err(crate::pipeline::moved_ledger_for(&layout));
    }
    // A capture from before `sp/app/` may hold TSX pages for the old renderer (`pages/`, with
    // their `sp/pages.json` artifact). There is no renderer for them any more, and compiling the
    // rest would publish the site without its pages.
    if layout.is_default()
        && let Some(path) = sources
            .files
            .keys()
            .find(|p| *p == "sp/pages.json" || p.starts_with("pages/"))
    {
        return Err(failure(format!(
            "this bundle has TSX pages from the old pages renderer ({path}), which SpacePress no longer has"
        ))
        .help(
            "move the pages to sp/app/ (/docs/core/pages-and-islands), then publish again with `spacepress sources`",
        ));
    }
    let name = manifest.name;
    let root = source.join("modules");
    let ledger_prefix = layout.migrations();
    let source_migrations = sources
        .files
        .iter()
        .filter_map(|(path, text)| {
            path.strip_prefix(&ledger_prefix)?
                .strip_prefix('/')
                .map(|name| (name, text))
        })
        .map(|(name, text)| {
            safe_migration_name(name)?;
            Ok((name.to_owned(), text.clone()))
        })
        .collect::<Result<Vec<_>, Diag>>()?;
    let fs = Rc::new(CapturedFs {
        root: root.clone(),
        sources,
    });
    let entry = root.join(crate::layout::CONFIG);
    let program = loader::load_from(fs.clone(), &entry).map_err(|mut d| d.remove(0))?;
    let previous_migrations = previous.map(|p| p.join("migrations"));
    let mut prev_entries: Vec<(String, serde_json::Value)> = Vec::new();
    let mut prev_folders: Vec<String> = Vec::new();
    if let Some(p) = &previous_migrations
        && p.is_dir()
    {
        for entry in std::fs::read_dir(p).map_err(io)? {
            let entry = entry.map_err(io)?;
            let path = entry.path();
            if path.is_dir() {
                let id = entry.file_name().to_string_lossy().into_owned();
                let ops_bytes = std::fs::read(path.join("ops.json")).map_err(io)?;
                let ops: serde_json::Value = serde_json::from_slice(&ops_bytes).map_err(|e| failure(e.to_string()))?;
                prev_entries.push((id.clone(), ops));
                prev_folders.push(id);
            }
        }
    }
    let built = pipeline::build(
        Path::new(&name),
        &program,
        || pipeline::Previous::from_entries(prev_entries),
        crate::client::embedded_file,
    )
    .map_err(|mut d| d.remove(0))?;
    if built.plugins.as_ref().is_some_and(|p| !p.plugins.is_empty()) {
        return Err(failure("hosted apps cannot install WordPress plugins"));
    }
    let seeds = seed_records(&*fs, &root, &built.schema, false)?;
    let public = assets.join("public");
    public_assets(&public, None)?;
    crate::assets::require_frontend_styles(&program, |file| public.join(file).is_file())?;
    std::fs::create_dir(output).map_err(io)?;
    if !source_migrations.is_empty() {
        let archive = output.join("source-migrations");
        std::fs::create_dir(&archive).map_err(io)?;
        for (name, text) in source_migrations {
            let dest = archive.join(&name);
            if let Some(parent) = dest.parent() {
                std::fs::create_dir_all(parent).map_err(io)?;
            }
            std::fs::write(dest, text).map_err(io)?;
        }
    }
    if !seeds.is_empty() {
        std::fs::create_dir(output.join("seed")).map_err(io)?;
        for (name, records) in seeds {
            std::fs::write(
                output.join("seed").join(format!("{name}.json")),
                serde_json::to_vec(&records).unwrap(),
            )
            .map_err(io)?;
        }
    }
    let migrations = output.join("migrations");
    std::fs::create_dir(&migrations).map_err(io)?;
    if let Some(previous) = previous_migrations {
        for id in &prev_folders {
            let dst = migrations.join(id);
            std::fs::create_dir_all(&dst).map_err(io)?;
            for file in ["ops.json", "migration.sql"] {
                let src_f = previous.join(id).join(file);
                if src_f.is_file() {
                    std::fs::copy(src_f, dst.join(file)).map_err(io)?;
                }
            }
        }
    }
    for entry in &built.migrations {
        let dst = migrations.join(&entry.id);
        std::fs::create_dir_all(&dst).map_err(io)?;
        std::fs::write(
            dst.join("ops.json"),
            serde_json::to_string_pretty(&entry.ops).map_err(|e| failure(e.to_string()))? + "\n",
        )
        .map_err(io)?;
        std::fs::write(dst.join("migration.sql"), &entry.sql).map_err(io)?;
    }
    std::fs::write(
        output.join("snapshot.json"),
        serde_json::to_vec(&built.snapshot).map_err(|e| failure(e.to_string()))?,
    )
    .map_err(io)?;
    std::fs::write(output.join(crate::storage::FILE), crate::storage::bytes(&built.schema)).map_err(io)?;
    crate::emit::emit_generated(assets, &migrations, &output.join("plugins"), &built, runtime).map_err(io)?;
    let client = output.join("client");
    for (name, bytes) in &built.client_files {
        std::fs::create_dir_all(&client).map_err(io)?;
        std::fs::write(client.join(name), bytes).map_err(io)?;
    }
    let requirements: BTreeMap<_, _> =
        crate::platform::app_plugins(built.schema.locales.is_some(), built.schema.store.is_some())
            .into_iter()
            .map(|p| (p.slug, p.version))
            .collect();
    // The app's `sp/app/` routes and pages, so the host can tell which of its URLs outside
    // /wp-json to hand to WordPress without booting it to ask. Identity's /identity and the app
    // plugin's own files are not listed. Both lists use the route path grammar: a
    // leading `/`, no trailing slash except `/`, literal segments, `:name` for one segment and a
    // final `*name` for one or more. A host matching against them should:
    // - trim one trailing `/` from the request path first (pages canonicalize `/about/` to `/about`);
    // - treat HEAD as GET, as SpacePress\App::routeFor does;
    // - hand over any request whose path matches an entry, whatever its method, so a known path with
    //   the wrong method gets the runtime's 405 rather than the host's 404.
    // `pagePaths` are GET and HEAD only. The runtime still picks the most specific route.
    let mut app_routes: Vec<(String, String)> = Vec::new();
    let mut page_paths: Vec<String> = Vec::new();
    // `sp/app/` pages are GET paths; `route.ts` handlers and pages with handlers take any
    // method. A zero-or-more catch-all (`**rest`) is its folder plus `*rest`, in the host grammar.
    if let Some(app) = &built.schema.app {
        for route in &app.routes {
            let paths = match route.pattern.rsplit_once("/**") {
                Some((base, name)) => vec![
                    if base.is_empty() {
                        "/".to_string()
                    } else {
                        base.to_string()
                    },
                    format!("{base}/*{name}"),
                ],
                None => vec![route.pattern.clone()],
            };
            let file = route
                .handler
                .as_ref()
                .or(route.page.as_ref())
                .and_then(|f| app.files.get(f));
            for path in paths {
                if route.page.is_some() {
                    page_paths.push(path.clone());
                }
                for method in file
                    .map(|f| f.methods.keys().cloned().collect::<Vec<_>>())
                    .unwrap_or_default()
                {
                    app_routes.push((path.clone(), method));
                }
            }
        }
    }
    let mut routes: Vec<(&str, &str)> = app_routes.iter().map(|(p, m)| (p.as_str(), m.as_str())).collect();
    routes.sort();
    routes.dedup();
    let routes: Vec<_> = routes
        .iter()
        .map(|(path, method)| serde_json::json!({"method": method, "path": path}))
        .collect();
    page_paths.sort();
    page_paths.dedup();
    // What a host shows and routes without reading SpacePress's generated files (docs/host-contract.md).
    let schema = &built.schema;
    // Names as the REST API spells them (`/wp-json/sp/v1/<name>`).
    let mut tables: Vec<&str> = schema
        .collections
        .values()
        .filter(|c| !c.editor && !c.auth && c.taxonomy.is_none() && c.commerce.is_none())
        .map(|c| c.table.as_str())
        .collect();
    tables.sort();
    let mut collections: Vec<&str> = schema.collections.keys().map(String::as_str).collect();
    collections.sort();
    let mut actions: Vec<&str> = schema.actions.keys().map(String::as_str).collect();
    actions.sort();
    let summary = serde_json::json!({"name": schema.name, "collections": collections, "tables": tables, "actions": actions,
        "identity": schema.collections.values().any(|c| c.auth), "admin": schema.admin});
    let mut manifest = serde_json::json!({"format":"spacepress.hosted.v1", "hostContract":crate::host_contract::HOST_CONTRACT, "compiler":VERSION, "app":built.schema.name,
        "wordpress":crate::platform::WORDPRESS, "php":crate::platform::PHP, "requires":requirements, "routes":routes, "pagePaths":page_paths,
        "summary":summary, "host":crate::host_contract::manifest_host(), "appSourceSha256":manifest.app_sha256, "vendorSourceSha256":manifest.vendor_sha256});
    if built.schema.store.is_some() {
        manifest["maxTablePrefix"] = serde_json::json!(20);
        manifest["host"]["maxTablePrefix"] = serde_json::json!(20);
    }
    let sealed = sealed_plugins(&built.schema, hosted_first(&built.schema));
    // No key when the app isn't sealed, so an unsealed app's tree hashes as it did before.
    if let Some(sealed) = &sealed {
        manifest["sealed"] = sealed.clone().into();
    }
    std::fs::write(
        output.join("manifest.json"),
        serde_json::to_vec_pretty(&manifest).unwrap(),
    )
    .map_err(io)?;
    Ok(Compiled {
        manifest,
        identity: built.schema.collections.values().any(|c| c.auth),
        admin: built.schema.admin,
        sealed,
        jobs: {
            let mut jobs: Vec<String> = built.schema.jobs.keys().cloned().collect();
            jobs.sort();
            jobs
        },
        name: built.schema.name,
    })
}

/// The SpacePress plugins a host mounts for this build (the build store loader's order).
#[cfg(feature = "host")]
fn hosted_first(schema: &crate::schema::Schema) -> Vec<String> {
    [
        "spacepress-runtime".to_string(),
        format!("spacepress-app-{}", schema.name),
    ]
    .into_iter()
    .chain(
        schema
            .collections
            .values()
            .any(|c| c.auth)
            .then(|| "spacepress-identity".to_string()),
    )
    .chain(schema.admin.then(|| "spacepress-admin".to_string()))
    .collect()
}

/// Plugins a sealed site never runs, declared or not: each serves stored content around SpacePress's
/// read rules. The Block Data API answers a post's raw `post_content` after an item-level check
/// only, which shows a rich text field that a field rule hides; the decoupled bundle ships that
/// API and WPGraphQL. Kept in step with `Sealed::DENIED` in the runtime.
pub(crate) const SEALED_DENIED: [&str; 2] = ["vip-block-data-api", "vip-decoupled-bundle"];

/// A sealed app's plugin allow-list (docs/sealed.md), by directory slug: `spacepress` (the SpacePress plugins
/// of this target, which its caller names), SpacePress's admin, the platform pins this app needs, and
/// the WordPress plugins the config declares. `None` when the app isn't sealed. Plugin packages (`use`) are compiled into the app
/// plugin, so they need no entry.
pub(crate) fn sealed_plugins(
    schema: &crate::schema::Schema,
    first: impl IntoIterator<Item = String>,
) -> Option<Vec<String>> {
    let declared = schema.sealed.as_ref()?;
    let mut slugs: Vec<String> = first
        .into_iter()
        // SpacePress's admin is SpacePress's own plugin: listed whether or not this build ships it
        // (`admin: true`), so a sealed site never refuses it however it is installed. So is the
        // SpacePress plugin (`spacepress`, runtime/spacepress-plugin), which a site deployed to with `spacepress push`
        // runs its builds through.
        .chain(["spacepress".to_string(), "spacepress-admin".to_string()])
        .chain(
            crate::platform::app_plugins(schema.locales.is_some(), schema.store.is_some())
                .into_iter()
                .map(|p| p.slug),
        )
        .chain(declared.iter().cloned())
        .collect();
    slugs.sort();
    slugs.dedup();
    Some(slugs)
}

#[cfg(feature = "cli")]
pub(crate) fn sources_cli(args: &[String]) -> std::process::ExitCode {
    let result = match args {
        [project, flag, output] if flag == "--out" => sources(Path::new(project), Path::new(output)).map(|_| ()),
        _ => Err(failure("usage: spacepress sources <project> --out <new-directory>")),
    };
    match result {
        Ok(()) => std::process::ExitCode::SUCCESS,
        Err(e) => {
            eprintln!("{}", crate::diag::render(&e, Path::new(".")));
            std::process::ExitCode::FAILURE
        }
    }
}

/// `spacepress compile-to-store <sources> <store> <assets> [previous-build]`: prints the build receipt.
#[cfg(feature = "cli")]
pub(crate) fn compile_to_store_cli(args: &[String]) -> std::process::ExitCode {
    let result = match args {
        [source, root, assets] => {
            crate::store::compile_to_store(Path::new(source), Path::new(root), Path::new(assets), None)
        }
        [source, root, assets, previous] => {
            crate::store::compile_to_store(Path::new(source), Path::new(root), Path::new(assets), Some(previous))
        }
        _ => Err(failure(
            "usage: spacepress compile-to-store <sources> <store> <assets> [previous-build]",
        )),
    };
    match result {
        Ok(build) => {
            println!(
                "{}",
                serde_json::json!({"build": build.build_id, "runtime": build.runtime_revision, "app": build.app_hash})
            );
            std::process::ExitCode::SUCCESS
        }
        Err(e) => {
            eprintln!("{}", crate::diag::render(&e, Path::new(".")));
            std::process::ExitCode::FAILURE
        }
    }
}

/// Native hosts pass private input/output directories, never author PHP.
#[cfg(feature = "cli")]
pub(crate) fn compile_cli(args: &[String]) -> std::process::ExitCode {
    let result = match args {
        [source, output, assets] => compile(Path::new(source), Path::new(output), Path::new(assets), None),
        [source, output, assets, previous] => compile(
            Path::new(source),
            Path::new(output),
            Path::new(assets),
            Some(Path::new(previous)),
        ),
        _ => Err(failure(
            "usage: spacepress compile-sources <sources> <new-output> <assets> [previous-output]",
        )),
    };
    match result {
        Ok(_) => std::process::ExitCode::SUCCESS,
        Err(e) => {
            eprintln!("{}", crate::diag::render(&e, Path::new(".")));
            std::process::ExitCode::FAILURE
        }
    }
}

#[cfg(all(test, feature = "host"))]
mod seed_check_tests {
    use super::markdown_html_block;

    #[test]
    fn an_html_block_is_found_with_its_line_and_inline_html_and_code_are_not() {
        assert_eq!(
            markdown_html_block("Hello\n\n<iframe src=\"https://example.com\"></iframe>\n\nBye\n", false),
            Some((3, "<iframe src=\"https://example.com\"></iframe>".into()))
        );
        assert_eq!(
            markdown_html_block("- one\n- <div>two</div>\n", false),
            Some((2, "<div>two</div>".into()))
        );
        assert_eq!(
            markdown_html_block("a\n\n<!-- a note -->\n", false),
            Some((3, "<!-- a note -->".into()))
        );
        for kept in [
            "press <kbd>Ctrl</kbd> and <iframe src=\"x\"></iframe> inline\n",
            "```html\n<iframe></iframe>\n```\n",
            "para\n\n    <iframe></iframe>\n",
            "use `<iframe>` here\n",
            "see <https://example.com>\n",
            "<em>emphasis</em> first on its line\n",
            // A block tag only in pulldown-cmark's CommonMark version; the runtime keeps it inline.
            "text\n\n<search>x</search> more\n",
            "text\n<search>x</search>\n",
            "<SEARCH role=\"search\">x</SEARCH>\n",
        ] {
            assert_eq!(markdown_html_block(kept, false), None, "{kept}");
        }
    }

    #[test]
    fn serialized_blocks_and_component_tags_are_left_to_the_runtime() {
        assert_eq!(
            markdown_html_block("<!-- wp:paragraph -->\n<p>hi</p>\n<!-- /wp:paragraph -->\n", false),
            None
        );
        let callout = "<Callout type=\"note\">\nhi\n</Callout>\n\n<div>x</div>\n";
        assert_eq!(markdown_html_block(callout, true), None);
        // Without components content may use, the tag is plain HTML to WordPress.
        assert_eq!(
            markdown_html_block(callout, false),
            Some((1, "<Callout type=\"note\">".into()))
        );
    }
}
