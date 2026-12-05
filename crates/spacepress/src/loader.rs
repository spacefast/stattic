//! Finds, parses, and lowers every module reachable from `spacepress.config.ts`.
//! Resolves local sources and installed source packages; never installs or executes package code.

use crate::diag::{self, Diag, Result, Span};
use crate::ir::{ArrEl, ClassFieldKey, DeclKind, Expr, ExprKind, FnBody, Func, Module, Pat, Prop, PropKey, Stmt};
use crate::lower::Lowerer;
use oxc_allocator::Allocator;
use oxc_parser::{ParseOptions, Parser};
use oxc_span::SourceType;
use std::collections::HashMap;
use std::path::{Path, PathBuf};
use std::rc::Rc;

pub const SP_MODULE: &str = "spacepress";
/// Spacefast's name for [`SP_MODULE`], rewritten to it on parse.
pub const SPACEFAST_APP_MODULE: &str = "spacefast/app";
/// Email templates (docs/design-react-email.md), beside `spacepress.config.ts`.
pub const EMAILS_DIR: &str = "emails";
/// The template that replaces Identity's built-in organization invitation.
pub const INVITATION_EMAIL: &str = "emails/identity/organization-invite.tsx";

pub(crate) fn email_module(root: &Path, path: &Path) -> bool {
    path.starts_with(root.join(EMAILS_DIR))
}

/// Server-only runtime APIs (`db`, `HttpError`).
pub const SERVER_MODULE: &str = "spacepress/server";
/// Page and layout helpers for `<dir>/app/` and components (`Link`, `Content`, `headings`, `apiReference`, ...).
pub const APP_MODULE: &str = "spacepress/app";
/// Commerce schema builders (`store`, `product`, `productCategory`, `productTag`, `order`).
pub const COMMERCE_MODULE: &str = "spacepress/commerce";
/// Admin UI builders (`adminScreen`, `adminWidget`, `adminDashboard`, `item`).
pub const ADMIN_MODULE: &str = "spacepress/admin";
/// Opt-in CLI-only destructive migration escape hatch (ADR 2026-11-21 §3).
pub const DANGER_MODULE: &str = "spacepress/danger";
/// Style starters for `defineConfig({ style })`: plain objects (`studio`, `editorial`, …) and `defineStyle`.
pub const STYLES_MODULE: &str = "spacepress/styles";
/// WordPress core from TypeScript: `wp.action`, `wp.filter`, `abilities`, and core functions.
pub const WORDPRESS_MODULE: &str = "spacepress/server/wp";
/// Standard package.json subpath import for `<dir>/_generated/api`.
pub const GENERATED_API_ALIAS: &str = "#sp/api";
/// Standard React hooks in `"use client"` components (`useState`, `useEffect`, `useRef`, plus full React 19 in islands).
pub const REACT_MODULE: &str = "react";
/// SpacePress client React hooks (`useLive`, `useMutation`, `useMount`, `useEvent`, `sharedState`, `uploadFile`).
pub const SP_REACT_MODULE: &str = "spacepress/react";
/// SpacePress explicit Interactivity API signal hooks (`useSignal`, `useWatch`, `useMount`, `useEvent`, `sharedState`, ...).
pub const SP_INTERACTIVE_MODULE: &str = "spacepress/interactive";
/// SpacePress dual-target UI primitives (`Tabs`, `Disclosure`, `Modal`, `CopyButton`, `ThemeToggle`).
pub const SP_UI_MODULE: &str = "spacepress/ui";
pub const PKG_UI_MODULE: &str = "@spacepress/ui";
/// SpacePress typed client SDK (`bind`, `createClient`, `SpacePressError`, ...).
pub const SP_CLIENT_MODULE: &str = "spacepress/client";
/// Standalone browser client package aliases (`@spacepress/client` and `@spacepress/client/react`).
pub const CLIENT_REACT_MODULE: &str = "@spacepress/client/react";
pub const CLIENT_SDK_MODULE: &str = "@spacepress/client";

/// Whether `spec` is a server-only SpacePress module (`spacepress/server` or `spacepress/server/*`).
pub fn is_server_module(spec: &str) -> bool {
    spec == SERVER_MODULE || spec.starts_with("spacepress/server/")
}

/// Whether `spec` is compiled server-only in SpacePress (refused inside `"use client"` / `"use interactive"` components).
pub fn is_server_only_module(spec: &str) -> bool {
    is_server_module(spec) || spec == APP_MODULE
}

/// Whether `spec` is SpacePress's React hooks module (`spacepress/react` or `@spacepress/client/react`).
pub fn is_client_react_module(spec: &str) -> bool {
    spec == SP_REACT_MODULE || spec == CLIENT_REACT_MODULE
}

/// Whether `spec` is SpacePress's explicit Interactivity API hooks module (`spacepress/interactive`).
pub fn is_interactive_module(spec: &str) -> bool {
    spec == SP_INTERACTIVE_MODULE
}

/// Whether `spec` is SpacePress's dual-target UI primitives module (`spacepress/ui` or `@spacepress/ui`).
pub fn is_ui_module(spec: &str) -> bool {
    spec == SP_UI_MODULE || spec == PKG_UI_MODULE
}

/// Whether `spec` is SpacePress's client SDK module (`spacepress/client` or `@spacepress/client`).
pub fn is_client_sdk_module(spec: &str) -> bool {
    spec == SP_CLIENT_MODULE || spec == CLIENT_SDK_MODULE
}

/// Whether `spec` is a browser/client module recognized in `"use client"` / `"use interactive"` components.
pub fn client_builtin_module(spec: &str) -> bool {
    spec == REACT_MODULE || is_interactive_module(spec) || is_client_react_module(spec) || is_client_sdk_module(spec)
}

/// Whether an import `spec` from `from_file` targets `#sp/api` or `<dir>/_generated/api`
/// (the zero-server-code generated client/island API bridge).
pub fn is_generated_api_import(
    project_root: &Path,
    layout: &crate::layout::Layout,
    from_file: &Path,
    spec: &str,
) -> bool {
    if matches!(
        spec,
        GENERATED_API_ALIAS | "#sp/api.js" | "#sp/api.mjs" | "#sp/api.ts" | "#sp/api.d.ts"
    ) {
        return true;
    }
    if !spec.starts_with('.') {
        return false;
    }
    let Some(parent) = from_file.parent() else {
        return false;
    };
    let joined = normalize_path(&parent.join(spec));
    let base = normalize_path(&project_root.join(layout.generated()).join("api"));
    if joined == base {
        return true;
    }
    for ext in ["js", "mjs", "ts", "d.ts"] {
        let mut with_ext = base.as_os_str().to_os_string();
        with_ext.push(".");
        with_ext.push(ext);
        if joined.as_os_str() == with_ext {
            return true;
        }
    }
    false
}

/// Whether a type-only import targets a generated per-route `./$types` declaration.
pub fn is_route_types_import(spec: &str) -> bool {
    matches!(spec, "./$types" | "./$types.ts" | "./$types.d.ts")
}

fn normalize_path(path: &Path) -> PathBuf {
    use std::path::Component;
    let mut out = PathBuf::new();
    for c in path.components() {
        match c {
            Component::CurDir => {}
            Component::ParentDir => {
                out.pop();
            }
            other => out.push(other),
        }
    }
    out
}

/// Modules the compiler provides itself on the server; nothing is loaded for them. Node built-ins
/// come from the one lookup, `builtins::module`.
pub fn builtin_module(spec: &str) -> bool {
    spec == SP_MODULE
        || spec == SERVER_MODULE
        || spec == WORDPRESS_MODULE
        || spec == APP_MODULE
        || spec == COMMERCE_MODULE
        || spec == ADMIN_MODULE
        || spec == DANGER_MODULE
        || spec == STYLES_MODULE
        || is_ui_module(spec)
        || crate::builtins::module(spec).is_some()
}

/// Where sources come from: the project directory for the CLI, memory for the browser build. Paths
/// are absolute either way, so diagnostics and module identity work the same.
pub trait Fs {
    fn read_dir(&self, _path: &Path) -> std::io::Result<Vec<PathBuf>> {
        Err(std::io::Error::other("directory listing is unavailable"))
    }
    fn is_symlink(&self, _path: &Path) -> bool {
        false
    }
    fn allow_packages(&self) -> bool {
        true
    }
    /// Whether frontend outputs were recorded with the sources.
    fn captured(&self) -> bool {
        false
    }
    fn read_to_string(&self, path: &Path) -> std::io::Result<String>;
    fn read(&self, path: &Path) -> std::io::Result<Vec<u8>> {
        self.read_to_string(path).map(String::into_bytes)
    }
    fn is_file(&self, path: &Path) -> bool;
    fn is_dir(&self, path: &Path) -> bool;
    /// Whether anything at all (a file, a directory, a dangling link) is at `path`.
    fn exists(&self, path: &Path) -> bool;
    fn canonicalize(&self, path: &Path) -> std::io::Result<PathBuf>;
}

/// A file system with one more file: a module SpacePress writes for the project and never puts on disk.
pub(crate) struct Generated {
    pub(crate) inner: Rc<dyn Fs>,
    pub(crate) path: PathBuf,
    pub(crate) source: String,
}

impl Fs for Generated {
    fn read_dir(&self, path: &Path) -> std::io::Result<Vec<PathBuf>> {
        self.inner.read_dir(path)
    }
    fn is_symlink(&self, path: &Path) -> bool {
        path != self.path && self.inner.is_symlink(path)
    }
    fn allow_packages(&self) -> bool {
        self.inner.allow_packages()
    }
    fn captured(&self) -> bool {
        self.inner.captured()
    }
    fn read_to_string(&self, path: &Path) -> std::io::Result<String> {
        if path == self.path {
            Ok(self.source.clone())
        } else {
            self.inner.read_to_string(path)
        }
    }
    fn read(&self, path: &Path) -> std::io::Result<Vec<u8>> {
        if path == self.path {
            Ok(self.source.as_bytes().to_vec())
        } else {
            self.inner.read(path)
        }
    }
    fn is_file(&self, path: &Path) -> bool {
        path == self.path || self.inner.is_file(path)
    }
    fn is_dir(&self, path: &Path) -> bool {
        path != self.path && self.inner.is_dir(path)
    }
    fn exists(&self, path: &Path) -> bool {
        path == self.path || self.inner.exists(path)
    }
    fn canonicalize(&self, path: &Path) -> std::io::Result<PathBuf> {
        if path == self.path {
            Ok(self.path.clone())
        } else {
            self.inner.canonicalize(path)
        }
    }
}

/// A file system with files laid over another one: each path in `files` reads as its source, whatever
/// the inner file system holds there, and the directories above it exist. A host passes the files it
/// adapts (an `app` extracted from another config, a generated module) and builds the project in place,
/// without copying it to a temporary directory. Paths are absolute, as every [`Fs`] path is.
pub struct Overlay {
    inner: Rc<dyn Fs>,
    files: std::collections::BTreeMap<PathBuf, String>,
}

impl Overlay {
    /// `files` by path relative to `root` (`sp/app/page.tsx`) or absolute. Each is found by its path
    /// as given and by its path through the real `root`, so a symlinked checkout reads it either way.
    pub fn new(inner: Rc<dyn Fs>, root: &Path, files: impl IntoIterator<Item = (String, String)>) -> Self {
        let root = normalize_path(root);
        let real_root = inner.canonicalize(&root).ok().filter(|real| *real != root);
        let mut out = std::collections::BTreeMap::new();
        for (path, source) in files {
            let path = Path::new(&path);
            let path = normalize_path(&if path.is_absolute() {
                path.to_path_buf()
            } else {
                root.join(path)
            });
            if let Some(real_root) = &real_root
                && let Ok(rest) = path.strip_prefix(&root)
            {
                out.insert(real_root.join(rest), source.clone());
            }
            out.insert(path, source);
        }
        Overlay { inner, files: out }
    }

    fn overlaid(&self, path: &Path) -> Option<&String> {
        self.files.get(&normalize_path(path))
    }

    fn holds_dir(&self, path: &Path) -> bool {
        let path = normalize_path(path);
        self.files.keys().any(|file| file != &path && file.starts_with(&path))
    }
}

impl Fs for Overlay {
    fn read_dir(&self, path: &Path) -> std::io::Result<Vec<PathBuf>> {
        let dir = normalize_path(path);
        let mut entries: std::collections::BTreeSet<PathBuf> = match self.inner.read_dir(path) {
            Ok(entries) => entries.into_iter().collect(),
            Err(_) if self.holds_dir(&dir) => Default::default(),
            Err(e) => return Err(e),
        };
        for file in self.files.keys() {
            if let Ok(rest) = file.strip_prefix(&dir)
                && let Some(first) = rest.components().next()
            {
                entries.insert(dir.join(first));
            }
        }
        Ok(entries.into_iter().collect())
    }
    fn is_symlink(&self, path: &Path) -> bool {
        self.overlaid(path).is_none() && self.inner.is_symlink(path)
    }
    fn allow_packages(&self) -> bool {
        self.inner.allow_packages()
    }
    fn captured(&self) -> bool {
        self.inner.captured()
    }
    fn read_to_string(&self, path: &Path) -> std::io::Result<String> {
        match self.overlaid(path) {
            Some(source) => Ok(source.clone()),
            None => self.inner.read_to_string(path),
        }
    }
    fn read(&self, path: &Path) -> std::io::Result<Vec<u8>> {
        match self.overlaid(path) {
            Some(source) => Ok(source.as_bytes().to_vec()),
            None => self.inner.read(path),
        }
    }
    fn is_file(&self, path: &Path) -> bool {
        self.overlaid(path).is_some() || self.inner.is_file(path)
    }
    fn is_dir(&self, path: &Path) -> bool {
        self.overlaid(path).is_none() && (self.holds_dir(path) || self.inner.is_dir(path))
    }
    fn exists(&self, path: &Path) -> bool {
        self.overlaid(path).is_some() || self.holds_dir(path) || self.inner.exists(path)
    }
    /// An overlaid file or folder resolves through its nearest ancestor on the inner file system, as
    /// that system resolves it (a symlinked checkout, macOS's `/var` → `/private/var`), so overlaid and
    /// on-disk modules agree on the project root.
    fn canonicalize(&self, path: &Path) -> std::io::Result<PathBuf> {
        if self.overlaid(path).is_none() {
            match self.inner.canonicalize(path) {
                result @ Ok(_) => return result,
                Err(e) if !self.holds_dir(path) => return Err(e),
                Err(_) => {}
            }
        }
        let path = normalize_path(path);
        let mut base = path.as_path();
        let mut rest = Vec::new();
        while let Some(parent) = base.parent() {
            rest.push(base.file_name().unwrap_or_default().to_owned());
            base = parent;
            // The nearest real folder above it, though overlaid files sit inside it too.
            if self.overlaid(base).is_none()
                && let Ok(real) = self.inner.canonicalize(base)
            {
                return Ok(rest.iter().rev().fold(real, |out, part| out.join(part)));
            }
        }
        Ok(path)
    }
}

/// Loads the project at `entry` with `overrides` laid over the disk ([`Overlay`]): each one's source
/// replaces or adds the file at its path, relative to the entry's directory.
pub fn load_with_overrides(
    entry: &Path,
    overrides: impl IntoIterator<Item = (String, String)>,
) -> std::result::Result<Program, Vec<Diag>> {
    // An absolute entry, as `Disk::canonicalize` gives on-disk paths, so overlaid and on-disk
    // modules compare as paths.
    let entry =
        std::path::absolute(entry).map_err(|e| vec![Diag::new(Span::NONE, format!("{}: {e}", entry.display()))])?;
    let root = entry.parent().unwrap_or(Path::new("/"));
    load_from(Rc::new(Overlay::new(Rc::new(Disk), root, overrides)), &entry)
}

/// The real file system.
pub struct Disk;

impl Fs for Disk {
    fn read_dir(&self, path: &Path) -> std::io::Result<Vec<PathBuf>> {
        std::fs::read_dir(path)?.map(|e| e.map(|e| e.path())).collect()
    }
    fn is_symlink(&self, path: &Path) -> bool {
        std::fs::symlink_metadata(path).is_ok_and(|m| m.is_symlink())
    }
    fn read_to_string(&self, path: &Path) -> std::io::Result<String> {
        std::fs::read_to_string(path)
    }
    fn read(&self, path: &Path) -> std::io::Result<Vec<u8>> {
        std::fs::read(path)
    }
    fn is_file(&self, path: &Path) -> bool {
        path.is_file()
    }
    fn is_dir(&self, path: &Path) -> bool {
        path.is_dir()
    }
    fn exists(&self, path: &Path) -> bool {
        std::fs::symlink_metadata(path).is_ok()
    }
    fn canonicalize(&self, path: &Path) -> std::io::Result<PathBuf> {
        path.canonicalize()
    }
}

pub struct Program {
    /// The directory that holds `spacepress.config.ts`.
    pub root: PathBuf,
    /// Resolved project directory layout (`defineConfig({ dir })`, default `"sp"`).
    pub layout: crate::layout::Layout,
    pub modules: Vec<Rc<Module>>,
    /// (module id, specifier) → resolved module id.
    pub resolved: HashMap<(usize, String), usize>,
    pub entry: usize,
    /// The source of these modules; later passes that look beside them (sync directories) ask it.
    pub fs: Rc<dyn Fs>,
    /// [`Program::root`] as the boundary every file the build finds by walking the project, or reads
    /// beside it, must resolve inside (imports are fenced on their own, see [`fence`]).
    pub project: crate::project_root::ProjectRoot,
    /// `sp/wp-hooks/` handler files, in registration order (see [`wp_hook_files`]).
    pub wp_hooks: Vec<WpHookFile>,
    /// Every app module under `sp/` (see [`app_files`]), in path order. Each one's exported kinds,
    /// actions and jobs register by export name, whatever imports it.
    pub app_modules: Vec<usize>,
    /// `sp/components/**/*.tsx` beside the entry: (path relative to `sp/`, module), sorted.
    pub components: Vec<(String, usize)>,
    /// `sp/app/`: the route table, and each route file's module by its path relative to `sp/`.
    pub app: crate::app::Table,
    pub app_files: Vec<(String, usize)>,
    /// `emails/` templates by their app-relative path (`emails/welcome.tsx`), outside
    /// underscore-prefixed folders, which hold shared parts.
    pub emails: Vec<(String, usize)>,
    /// Files components and pages import that are not code (`.css`, `.module.css`, images), by
    /// module id: the evaluator binds their import to a URL or a class map (`crate::assets`).
    pub assets: HashMap<usize, crate::assets::Asset>,
    frontend_styles: HashMap<String, String>,
    /// Bundled Tier 3 React 19 island manifest read from `<dir>/_generated/react-islands.json`.
    pub react_islands_manifest: HashMap<String, crate::schema::ReactIsland>,
    /// `@spacepress/frontend` builds the authored plain stylesheets (Tailwind's `@import
    /// "tailwindcss"`), so the compiler never reads them as CSS it copies.
    frontend: bool,
    discover_styles: bool,
}

/// One `sp/wp-hooks/` file: `sp/wp-hooks/<hook>.ts`, or `sp/wp-hooks/<hook>/<file>.ts`.
#[derive(Debug, Clone)]
pub struct WpHookFile {
    pub hook: String,
    pub module: usize,
    /// Position among the files of its hook, from 0 in alphabetical order.
    pub order: usize,
}

pub fn load(entry: &Path) -> Result<Program> {
    load_all(entry).map_err(|diagnostics| diagnostics.into_iter().next().expect("failed load has diagnostics"))
}

pub fn load_all(entry: &Path) -> std::result::Result<Program, Vec<Diag>> {
    load_from(Rc::new(Disk), entry)
}

pub fn load_from(fs: Rc<dyn Fs>, entry: &Path) -> std::result::Result<Program, Vec<Diag>> {
    load_with_styles(fs, entry, false)
}

#[cfg(feature = "cli")]
pub(crate) fn stylesheet_inputs(project: &Path) -> std::result::Result<Vec<String>, Vec<Diag>> {
    let entry = project.join(crate::layout::CONFIG);
    let program = load_with_styles(Rc::new(Disk), &entry, true)?;
    let layout = program.layout.clone();
    let mut styles: Vec<_> = program
        .assets
        .into_values()
        .filter(|asset| asset.kind == crate::assets::Kind::Css && authored_stylesheet(&asset.source, &layout))
        .map(|asset| asset.source)
        .collect();
    styles.sort_unstable();
    Ok(styles)
}

fn authored_stylesheet(source: &str, layout: &crate::layout::Layout) -> bool {
    layout.is_under_root(source) && !source.split('/').any(|part| part == "node_modules")
}

/// Whether the bundled frontend build (`crate::frontend`) builds this project's authored plain
/// stylesheets and browser entries: `defineConfig({ browser })` turns it on. A project from before
/// it was bundled turned it on by naming `@spacepress/frontend` in package.json; that still does.
pub(crate) fn frontend_enabled(fs: &dyn Fs, root: &Path) -> Result<bool> {
    if crate::layout::Browser::from_fs(fs, &root.join(crate::layout::CONFIG))?.on() {
        return Ok(true);
    }
    let package = match fs.read_to_string(&root.join("package.json")) {
        Ok(text) => serde_json::from_str::<serde_json::Value>(&text).map_err(std::io::Error::other),
        Err(error) if error.kind() == std::io::ErrorKind::NotFound => return Ok(false),
        Err(error) => Err(error),
    }
    .map_err(|error| Diag::new(Span::NONE, format!("can't read package.json: {error}")).code(diag::Code::Import))?;
    Ok(["dependencies", "devDependencies"]
        .iter()
        .any(|key| package[*key]["@spacepress/frontend"].is_string()))
}

#[derive(serde::Deserialize)]
struct StylesManifest {
    styles: HashMap<String, String>,
}

#[derive(serde::Deserialize)]
struct ReactIslandsManifest {
    islands: HashMap<String, crate::schema::ReactIsland>,
}

/// Deterministic canonical digest for a React island's build-time `renderToString` SSR cache key.
/// Matches `\SpacePress\Islands::reactSsrKey($props, $hasChildren)` in PHP byte for byte.
pub fn react_ssr_key(props: &serde_json::Value, has_children: bool) -> String {
    use sha2::{Digest, Sha256};
    fn canonical(v: &serde_json::Value) -> serde_json::Value {
        match v {
            serde_json::Value::Object(map) => {
                let mut sorted: std::collections::BTreeMap<String, serde_json::Value> =
                    std::collections::BTreeMap::new();
                for (k, val) in map {
                    sorted.insert(k.clone(), canonical(val));
                }
                let mut out = serde_json::Map::new();
                for (k, val) in sorted {
                    out.insert(k, val);
                }
                serde_json::Value::Object(out)
            }
            serde_json::Value::Array(arr) => serde_json::Value::Array(arr.iter().map(canonical).collect()),
            other => other.clone(),
        }
    }
    let json = serde_json::to_string(&canonical(props)).unwrap_or_else(|_| "{}".to_string());
    let prefix = if has_children { "1:" } else { "0:" };
    let mut hasher = Sha256::new();
    hasher.update(prefix.as_bytes());
    hasher.update(json.as_bytes());
    let digest = hasher.finalize();
    crate::hex(&digest[..8])
}

/// A static-prop invocation of a Tier 3 React island eligible for build-time `renderToString` SSR.
#[cfg(feature = "cli")]
#[derive(Debug, Clone, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ReactIslandSsrCase {
    pub key: String,
    pub props: serde_json::Map<String, serde_json::Value>,
    pub has_children: bool,
}

/// One discovered Tier 3 `"use client"` React 19 island component to bundle via `@spacepress/frontend`.
#[cfg(feature = "cli")]
#[derive(Debug, Clone, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ReactIslandInput {
    pub id: String,
    pub namespace: String,
    pub source: String,
    pub export_name: String,
    pub is_default: bool,
    pub loading: Option<String>,
    pub is_block: bool,
    pub block_name: Option<String>,
    pub ssr_cases: Vec<ReactIslandSsrCase>,
}

#[cfg(feature = "cli")]
fn json_number(n: f64) -> Option<serde_json::Value> {
    if !n.is_finite() {
        return None;
    }
    if n == 0.0 {
        return Some(serde_json::Value::Number(serde_json::Number::from(0)));
    }
    if n.fract() == 0.0 {
        let i = n as i64;
        if (i as f64) == n {
            return Some(serde_json::Value::Number(serde_json::Number::from(i)));
        }
    }
    serde_json::Number::from_f64(n).map(serde_json::Value::Number)
}

#[cfg(feature = "cli")]
fn eval_static_json_expr(expr: &Expr) -> Option<serde_json::Value> {
    match &expr.kind {
        ExprKind::Str(s) => Some(serde_json::Value::String(s.clone())),
        ExprKind::Num(n) => json_number(*n),
        ExprKind::Bool(b) => Some(serde_json::Value::Bool(*b)),
        ExprKind::Null => Some(serde_json::Value::Null),
        ExprKind::Unary(crate::ir::UnOp::Neg, inner) => {
            if let ExprKind::Num(n) = &inner.kind {
                json_number(-n)
            } else {
                None
            }
        }
        ExprKind::Array(elems) => {
            let mut out = Vec::with_capacity(elems.len());
            for el in elems {
                match el {
                    ArrEl::Item(x) => out.push(eval_static_json_expr(x)?),
                    ArrEl::Spread(_) => return None,
                }
            }
            Some(serde_json::Value::Array(out))
        }
        ExprKind::Object(props) => {
            let mut map = serde_json::Map::new();
            for p in props {
                match p {
                    Prop::KV(PropKey::Static(k), v) => {
                        map.insert(k.clone(), eval_static_json_expr(v)?);
                    }
                    _ => return None,
                }
            }
            Some(serde_json::Value::Object(map))
        }
        ExprKind::As(inner, _) | ExprKind::NonNull(inner) => eval_static_json_expr(inner),
        _ => None,
    }
}

#[cfg(feature = "cli")]
fn collect_static_island_calls(
    program: &Program,
    targets: &HashMap<(usize, String), String>,
    out: &mut HashMap<String, Vec<ReactIslandSsrCase>>,
) {
    fn visit_expr(
        expr: &Expr,
        local_to_ns: &HashMap<String, String>,
        out: &mut HashMap<String, Vec<ReactIslandSsrCase>>,
    ) {
        match &expr.kind {
            ExprKind::Jsx(j) => {
                if let crate::ir::JsxKind::Component(call) = &j.kind
                    && let ExprKind::Call { callee, args, .. } = &call.kind
                    && let ExprKind::Ident(local) = &callee.kind
                    && let Some(ns) = local_to_ns.get(local)
                    && let [ArrEl::Item(props_expr)] = args.as_slice()
                    && let ExprKind::Object(fields) = &props_expr.kind
                {
                    let mut map = serde_json::Map::new();
                    let mut has_children = false;
                    let mut all_static = true;
                    for p in fields {
                        match p {
                            Prop::KV(PropKey::Static(k), v) if k == "children" => {
                                let is_scalar = matches!(
                                    &v.kind,
                                    ExprKind::Str(_) | ExprKind::Num(_) | ExprKind::Bool(_)
                                ) || matches!(
                                    &v.kind,
                                    ExprKind::Unary(crate::ir::UnOp::Neg, inner) if matches!(&inner.kind, ExprKind::Num(_))
                                );
                                if is_scalar && let Some(val) = eval_static_json_expr(v) {
                                    map.insert(k.clone(), val);
                                } else {
                                    has_children = true;
                                    visit_expr(v, local_to_ns, out);
                                }
                            }
                            Prop::KV(PropKey::Static(k), v) if k == "key" => {}
                            Prop::KV(PropKey::Static(k), v) => {
                                if let Some(val) = eval_static_json_expr(v) {
                                    map.insert(k.clone(), val);
                                } else {
                                    all_static = false;
                                }
                            }
                            _ => all_static = false,
                        }
                    }
                    if all_static {
                        let key = react_ssr_key(&serde_json::Value::Object(map.clone()), has_children);
                        let list = out.entry(ns.clone()).or_default();
                        if !list.iter().any(|c| c.key == key) {
                            list.push(ReactIslandSsrCase {
                                key,
                                props: map,
                                has_children,
                            });
                        }
                    }
                }
                for child in j.exprs() {
                    visit_expr(child, local_to_ns, out);
                }
            }
            ExprKind::Call { callee, args, .. } | ExprKind::New { callee, args, .. } => {
                visit_expr(callee, local_to_ns, out);
                for a in args {
                    match a {
                        ArrEl::Item(x) | ArrEl::Spread(x) => visit_expr(x, local_to_ns, out),
                    }
                }
            }
            ExprKind::Member { obj, .. }
            | ExprKind::Unary(_, obj)
            | ExprKind::Await(obj)
            | ExprKind::Chain(obj)
            | ExprKind::As(obj, _)
            | ExprKind::NonNull(obj) => visit_expr(obj, local_to_ns, out),
            ExprKind::Index { obj, index, .. } | ExprKind::Binary(_, obj, index) | ExprKind::Logical(_, obj, index) => {
                visit_expr(obj, local_to_ns, out);
                visit_expr(index, local_to_ns, out);
            }
            ExprKind::Cond(a, b, c) => {
                visit_expr(a, local_to_ns, out);
                visit_expr(b, local_to_ns, out);
                visit_expr(c, local_to_ns, out);
            }
            ExprKind::Array(els) => {
                for el in els {
                    match el {
                        ArrEl::Item(x) | ArrEl::Spread(x) => visit_expr(x, local_to_ns, out),
                    }
                }
            }
            ExprKind::Object(props) => {
                for p in props {
                    match p {
                        Prop::KV(PropKey::Static(_), v) | Prop::Spread(v) => visit_expr(v, local_to_ns, out),
                        Prop::KV(PropKey::Computed(k), v) => {
                            visit_expr(k, local_to_ns, out);
                            visit_expr(v, local_to_ns, out);
                        }
                        Prop::NullPrototype => {}
                    }
                }
            }
            ExprKind::Template(_, exprs) | ExprKind::Sequence(exprs) => {
                for x in exprs {
                    visit_expr(x, local_to_ns, out);
                }
            }
            ExprKind::Func(f) => visit_body(&f.body, local_to_ns, out),
            _ => {}
        }
    }

    fn visit_body(
        body: &FnBody,
        local_to_ns: &HashMap<String, String>,
        out: &mut HashMap<String, Vec<ReactIslandSsrCase>>,
    ) {
        match body {
            FnBody::Expr(e) => visit_expr(e, local_to_ns, out),
            FnBody::Block(stmts) => visit_stmts(stmts, local_to_ns, out),
        }
    }

    fn visit_stmts(
        stmts: &[Stmt],
        local_to_ns: &HashMap<String, String>,
        out: &mut HashMap<String, Vec<ReactIslandSsrCase>>,
    ) {
        for s in stmts {
            match s {
                Stmt::Exported(inner) => visit_stmts(std::slice::from_ref(inner), local_to_ns, out),
                Stmt::ExportDefault(e) | Stmt::Expr(e) | Stmt::Throw(e) => visit_expr(e, local_to_ns, out),
                Stmt::Return(Some(e), _) => visit_expr(e, local_to_ns, out),
                Stmt::Decl { init: Some(e), .. } => visit_expr(e, local_to_ns, out),
                Stmt::Func(f) => visit_body(&f.body, local_to_ns, out),
                Stmt::If(c, t, e) => {
                    visit_expr(c, local_to_ns, out);
                    visit_stmts(t, local_to_ns, out);
                    if let Some(e) = e {
                        visit_stmts(e, local_to_ns, out);
                    }
                }
                Stmt::Block(b) => visit_stmts(b, local_to_ns, out),
                Stmt::While(c, b) | Stmt::DoWhile(b, c) => {
                    visit_expr(c, local_to_ns, out);
                    visit_stmts(b, local_to_ns, out);
                }
                Stmt::For { body, .. } | Stmt::ForOf { body, .. } | Stmt::ForIn { body, .. } => {
                    visit_stmts(body, local_to_ns, out);
                }
                Stmt::Try {
                    block,
                    handler,
                    finalizer,
                    ..
                } => {
                    visit_stmts(block, local_to_ns, out);
                    if let Some(h) = handler {
                        visit_stmts(h, local_to_ns, out);
                    }
                    if let Some(f) = finalizer {
                        visit_stmts(f, local_to_ns, out);
                    }
                }
                Stmt::Switch { cases, .. } => {
                    for (_, b) in cases {
                        visit_stmts(b, local_to_ns, out);
                    }
                }
                _ => {}
            }
        }
    }

    for module in &program.modules {
        if module.react_island || !module.jsx {
            continue;
        }
        let mut local_to_ns = HashMap::new();
        for stmt in &module.body {
            if let Stmt::Import {
                source,
                specs,
                type_only: false,
                ..
            } = stmt
                && let Some(&target_id) = program.resolved.get(&(module.id, source.clone()))
            {
                for spec in specs {
                    if spec.type_only {
                        continue;
                    }
                    let export_key = match &spec.imported {
                        crate::ir::ImportName::Named(n) => n.clone(),
                        crate::ir::ImportName::Default => "default".to_string(),
                        crate::ir::ImportName::Namespace => continue,
                    };
                    if let Some(ns) = targets.get(&(target_id, export_key)) {
                        local_to_ns.insert(spec.local.clone(), ns.clone());
                    }
                }
            }
        }
        if !local_to_ns.is_empty() {
            visit_stmts(&module.body, &local_to_ns, out);
        }
    }
}

/// Discovers all Tier 3 `"use client"` React 19 islands in `project` for `@spacepress/frontend`
/// bundling and optional build-time `renderToString` SSR.
#[cfg(feature = "cli")]
pub fn react_island_inputs(project: &Path) -> std::result::Result<Vec<ReactIslandInput>, Vec<Diag>> {
    let entry = project.join(crate::layout::CONFIG);
    if !entry.is_file() {
        return Ok(Vec::new());
    }
    let program = load_with_styles(Rc::new(Disk), &entry, true)?;
    let has_react_islands = program.modules.iter().any(|m| m.react_island);
    if !has_react_islands {
        return Ok(Vec::new());
    }
    // Determine app name from spacepress.config.ts `defineConfig({ name })`, falling back
    // to the same slugified project directory name that `pipeline::build` uses.
    let default_name = program
        .root
        .file_name()
        .or_else(|| project.file_name())
        .map(|n| crate::extract::slugify_name(&n.to_string_lossy()))
        .filter(|n| !n.is_empty())
        .unwrap_or_else(|| "app".into());
    let app_name = extract_app_name(&program, &default_name);
    let mut inputs = Vec::new();
    let mut targets: HashMap<(usize, String), String> = HashMap::new();
    let mut seen_ids = std::collections::HashSet::new();

    for module in &program.modules {
        if !module.react_island {
            continue;
        }
        let Ok(rel) = module.path.strip_prefix(&program.root) else {
            continue;
        };
        let source = rel.to_string_lossy().replace('\\', "/");
        let mut block_names: std::collections::HashSet<String> = std::collections::HashSet::new();
        let mut loading: Option<String> = None;
        let mut ssr_enabled = true;
        let mut local_inits: HashMap<&str, &Expr> = HashMap::new();
        for stmt in &module.body {
            if let Stmt::Decl {
                pat: Pat::Id(var_name, _),
                init: Some(init),
                ..
            } = stmt
            {
                local_inits.insert(var_name.as_str(), init);
            }
        }
        fn resolve_local<'a>(mut expr: &'a Expr, local_inits: &HashMap<&str, &'a Expr>) -> &'a Expr {
            let mut seen = std::collections::HashSet::new();
            loop {
                match &expr.kind {
                    ExprKind::As(inner, _) | ExprKind::NonNull(inner) => expr = inner,
                    ExprKind::Ident(n) if seen.insert(n.as_str()) => {
                        if let Some(next) = local_inits.get(n.as_str()) {
                            expr = next;
                        } else {
                            break;
                        }
                    }
                    _ => break,
                }
            }
            expr
        }

        for stmt in &module.body {
            let Stmt::Exported(inner) = stmt else { continue };
            let Stmt::Decl {
                pat: Pat::Id(name, _),
                init: Some(init),
                ..
            } = inner.as_ref()
            else {
                continue;
            };
            let resolved = resolve_local(init, &local_inits);
            match name.as_str() {
                "blocks" => {
                    if let ExprKind::Array(elems) = &resolved.kind {
                        for el in elems {
                            if let ArrEl::Item(item) = el
                                && let ExprKind::Str(s) = &resolve_local(item, &local_inits).kind
                            {
                                block_names.insert(s.clone());
                            }
                        }
                    }
                }
                "islandLoading" => {
                    loading = crate::client_component::parse_island_loading(resolved).map_err(|d| vec![d])?;
                }
                "islandSsr" => {
                    if let ExprKind::Bool(b) = &resolved.kind {
                        ssr_enabled = *b;
                    }
                }
                _ => {}
            }
        }

        let mut exports: Vec<(String, String, bool)> = Vec::new();
        for stmt in &module.body {
            match stmt {
                Stmt::Exported(inner) => {
                    if let Stmt::Func(f) = inner.as_ref()
                        && let Some(name) = &f.name
                        && name.starts_with(|c: char| c.is_ascii_uppercase())
                    {
                        exports.push((name.clone(), name.clone(), false));
                    }
                }
                Stmt::ExportDefault(Expr {
                    kind: ExprKind::Func(f),
                    ..
                }) => {
                    let display = f.name.clone().unwrap_or_else(|| "Component".to_string());
                    exports.push(("default".to_string(), display, true));
                }
                _ => {}
            }
        }

        for (export_key, display_name, is_default) in exports {
            let namespace = format!("{app_name}/{display_name}");
            let base_slug = crate::extract::slugify_name(&display_name);
            let mut id = format!("island-{base_slug}");
            let mut suffix = 2;
            while !seen_ids.insert(id.clone()) {
                id = format!("island-{base_slug}-{suffix}");
                suffix += 1;
            }
            let is_block = block_names.contains(&display_name);
            let block_name = is_block.then(|| format!("{app_name}/{}", crate::content_blocks::kebab(&display_name)));
            if ssr_enabled {
                targets.insert((module.id, export_key.clone()), namespace.clone());
            }
            inputs.push(ReactIslandInput {
                id,
                namespace,
                source: source.clone(),
                export_name: export_key,
                is_default,
                loading: loading.clone(),
                is_block,
                block_name,
                ssr_cases: Vec::new(),
            });
        }
    }

    let mut static_calls: HashMap<String, Vec<ReactIslandSsrCase>> = HashMap::new();
    collect_static_island_calls(&program, &targets, &mut static_calls);
    for input in &mut inputs {
        if let Some(cases) = static_calls.remove(&input.namespace) {
            input.ssr_cases = cases;
        }
    }

    Ok(inputs)
}

#[cfg(feature = "cli")]
fn extract_app_name(program: &Program, default_name: &str) -> String {
    let entry = &program.modules[program.entry];
    fn find_name(expr: &Expr) -> Option<String> {
        match &expr.kind {
            ExprKind::Call { args, .. } => args.first().and_then(|a| match a {
                ArrEl::Item(e) => find_name(e),
                _ => None,
            }),
            ExprKind::Object(props) => props.iter().find_map(|p| match p {
                Prop::KV(
                    PropKey::Static(k),
                    Expr {
                        kind: ExprKind::Str(s), ..
                    },
                ) if k == "name" => Some(s.clone()),
                _ => None,
            }),
            ExprKind::As(inner, _) | ExprKind::NonNull(inner) => find_name(inner),
            _ => None,
        }
    }
    for stmt in &entry.body {
        if let Stmt::ExportDefault(expr) = stmt {
            if let Some(name) = find_name(expr) {
                return name;
            }
            if let ExprKind::Ident(id) = &expr.kind {
                for s in &entry.body {
                    if let Stmt::Decl {
                        pat: Pat::Id(n, _),
                        init: Some(init),
                        ..
                    } = s
                        && n == id
                        && let Some(name) = find_name(init)
                    {
                        return name;
                    }
                }
            }
        }
    }
    default_name.to_string()
}

/// `<dir>/_generated/frontend.ts` before the frontend build first writes it (a fresh checkout, which
/// keeps it out of Git): each entry `browser` names, with no scripts or links yet. Pages that load an
/// entry (`export const metadata = frontend.site`) compile for `check`; a build writes the real file
/// first.
fn unbuilt_frontend_metadata(entries: &[(String, String)]) -> String {
    let mut out = String::from("// Generated by spacepress-frontend.\nexport const frontend = {\n");
    for (name, _) in entries {
        out.push_str(&format!(
            "  {}: {{ scripts: [] as string[], links: [] as {{ rel: \"stylesheet\" | \"modulepreload\"; href: string }}[] }},\n",
            serde_json::Value::String(name.clone())
        ));
    }
    out.push_str("};\n");
    out
}

fn load_with_styles(fs: Rc<dyn Fs>, entry: &Path, discover_styles: bool) -> std::result::Result<Program, Vec<Diag>> {
    let import_error = |e: std::io::Error| vec![Diag::new(Span::NONE, e.to_string()).code(diag::Code::Import)];
    let parent = entry
        .parent()
        .filter(|path| !path.as_os_str().is_empty())
        .unwrap_or(Path::new("."));
    let project = crate::project_root::ProjectRoot::new(&*fs, parent).map_err(import_error)?;
    let root = project.real().to_path_buf();
    let entry = project.contain(&*fs, entry).map_err(import_error)?;
    let (layout, browser) = {
        let scoped = project.scoped(&*fs);
        (
            crate::layout::Layout::from_fs(&scoped, &entry).map_err(|diag| vec![diag])?,
            crate::layout::Browser::from_fs(&scoped, &entry).map_err(|diag| vec![diag])?,
        )
    };
    let metadata = layout.root_path(&root).join("_generated/frontend.ts");
    let fs: Rc<dyn Fs> = match &browser {
        crate::layout::Browser::Entries(entries) if !fs.captured() && !fs.exists(&metadata) => Rc::new(Overlay::new(
            fs.clone(),
            &root,
            [(
                metadata.to_string_lossy().into_owned(),
                unbuilt_frontend_metadata(entries),
            )],
        )),
        _ => fs,
    };
    let scoped = project.scoped(&*fs);
    let frontend_styles_rel = layout.frontend_styles();
    let manifest = root.join(&frontend_styles_rel);
    // A live project that names the package builds its plain stylesheets with it, and has no
    // manifest before its first build (a fresh clone). A stored capture took its manifest along.
    let frontend = !fs.captured() && frontend_enabled(&scoped, &root).map_err(|diag| vec![diag])?;
    let frontend_styles = if !discover_styles && fs.is_file(&manifest) && (fs.captured() || frontend) {
        scoped
            .read_to_string(&manifest)
            .and_then(|text| {
                serde_json::from_str::<StylesManifest>(&text)
                    .map(|manifest| manifest.styles)
                    .map_err(std::io::Error::other)
            })
            .map_err(|error| {
                vec![
                    Diag::new(Span::NONE, format!("can't read {frontend_styles_rel}: {error}"))
                        .code(diag::Code::Import),
                ]
            })?
    } else {
        HashMap::new()
    };
    let react_islands_rel = layout.react_islands();
    let react_islands_manifest_path = root.join(&react_islands_rel);
    let react_islands_manifest = if !discover_styles && fs.is_file(&react_islands_manifest_path) {
        scoped
            .read_to_string(&react_islands_manifest_path)
            .and_then(|text| {
                serde_json::from_str::<ReactIslandsManifest>(&text)
                    .map(|manifest| manifest.islands)
                    .map_err(std::io::Error::other)
            })
            .map_err(|error| {
                vec![Diag::new(Span::NONE, format!("can't read {react_islands_rel}: {error}")).code(diag::Code::Import)]
            })?
    } else {
        HashMap::new()
    };
    let mut program = Program {
        project: project.clone(),
        root,
        layout,
        frontend_styles,
        react_islands_manifest,
        frontend,
        discover_styles,
        modules: Vec::new(),
        resolved: HashMap::new(),
        entry: 0,
        fs: fs.clone(),
        wp_hooks: Vec::new(),
        app_modules: Vec::new(),
        components: Vec::new(),
        app: crate::app::Table::default(),
        app_files: Vec::new(),
        emails: Vec::new(),
        assets: HashMap::new(),
    };
    let mut by_path: HashMap<PathBuf, usize> = HashMap::new();
    let mut diagnostics = Vec::new();
    match load_module(&*fs, &entry, &mut program, &mut by_path, &mut diagnostics) {
        Ok(id) => program.entry = id,
        Err(d) => diagnostics.push(d.phase(diag::Code::Import)),
    }
    // A checkout from before `<dir>/_generated/` (a leftover `sp/client/`, an old lock) is refused
    // before any module under `<dir>/` loads, so its message is the move, not whatever the stale
    // files fail on.
    if let Some((message, help)) = crate::layout::old_in_checkout_for(|p| fs.exists(p), &program.root, &program.layout)
    {
        return Err(vec![Diag::new(Span::NONE, message).help(help).code(diag::Code::Import)]);
    }
    let sp_dir = program.layout.root_path(&program.root);
    match app_files_for(&scoped, &sp_dir, &program.layout, &browser) {
        Ok(files) => {
            for path in files {
                match discovered(&scoped, &path)
                    .and_then(|path| load_module(&*fs, &path, &mut program, &mut by_path, &mut diagnostics))
                {
                    Ok(module) => program.app_modules.push(module),
                    Err(d) => diagnostics.push(d.phase(diag::Code::Import)),
                }
            }
        }
        Err(d) => diagnostics.push(d.phase(diag::Code::Import)),
    }
    // An Astro project's `src/content.config.ts`: its glob collections are kinds (crate::astro_content).
    match crate::astro_content::module(&scoped, &program.root, &program.layout) {
        Ok(Some((path, source))) => {
            let generated = Generated {
                inner: fs.clone(),
                path,
                source,
            };
            match load_module(
                &generated,
                &generated.path,
                &mut program,
                &mut by_path,
                &mut diagnostics,
            ) {
                Ok(module) => program.app_modules.push(module),
                Err(d) => diagnostics.push(d.phase(diag::Code::Schema)),
            }
        }
        Ok(None) => {}
        Err(d) => diagnostics.push(d),
    }
    // Pages beside spacepress.config.ts are from before `<dir>/app/`: refuse them rather than build a
    // site without them.
    if program.layout.is_default() && fs.is_dir(&program.root.join("pages")) {
        let pages = program.root.join("pages");
        let file = diag::register_file(&pages, "");
        diagnostics.push(
            Diag::new(
                Span { file, start: 0, end: 0 },
                "pages/ beside spacepress.config.ts is from the old pages renderer; nothing serves it",
            )
            .help("TSX pages live in sp/app/ now (docs/pages.md): move each pages/<path>/page.tsx to sp/app/<path>/page.tsx, and replace load() with `await db.query…` in the page")
            .code(diag::Code::Import),
        );
    }
    // Handlers beside spacepress.config.ts are from before `<dir>/wp-hooks/`: refuse them rather than
    // build without them, which would drop every filter they register.
    let old = program.root.join("wp-hooks");
    if program.layout.is_default() && fs.exists(&old) {
        let file = diag::register_file(&old, "");
        diagnostics.push(
            Diag::new(
                Span { file, start: 0, end: 0 },
                "wp-hooks/ is gone: declare WordPress hooks with wp.action() and wp.filter()",
            )
            .help("import `{ wp }` from \"spacepress/server/wp\" and export `wp.filter(...)` or `wp.action(...)` from sp/server.ts")
            .code(diag::Code::Import),
        );
    }
    let wp_hooks_dir = program.root.join(program.layout.wp_hooks());
    if fs.is_dir(&wp_hooks_dir) {
        let file = diag::register_file(&wp_hooks_dir, "");
        diagnostics.push(
            Diag::new(
                Span { file, start: 0, end: 0 },
                format!(
                    "{}/ is gone: declare WordPress hooks with wp.action() and wp.filter()",
                    program.layout.wp_hooks()
                ),
            )
            .help(format!(
                "import `{{ wp }}` from \"spacepress/server/wp\" and export `wp.filter(\"the_content\", (ctx, content) => ...)` from {}, then remove the wp-hooks/ folder",
                program.layout.rel("server.ts")
            ))
            .code(diag::Code::Import),
        );
    }
    match component_files(&scoped, &sp_dir.join(COMPONENTS_DIR)) {
        Ok(files) => {
            for path in files {
                match discovered(&scoped, &path)
                    .and_then(|path| load_module(&*fs, &path, &mut program, &mut by_path, &mut diagnostics))
                {
                    Ok(module) => {
                        let relative = path.strip_prefix(&sp_dir).unwrap_or(&path);
                        let relative = relative.to_string_lossy().replace('\\', "/");
                        program.components.push((relative, module));
                    }
                    Err(d) => diagnostics.push(d.phase(diag::Code::Import)),
                }
            }
        }
        Err(d) => diagnostics.push(d.phase(diag::Code::Import)),
    }
    match crate::app::discover(&scoped, &sp_dir) {
        Ok(table) => {
            for (relative, path) in crate::app::route_paths(&sp_dir, &table) {
                match discovered(&scoped, &path)
                    .and_then(|path| load_module(&*fs, &path, &mut program, &mut by_path, &mut diagnostics))
                {
                    Ok(module) => program.app_files.push((relative, module)),
                    Err(d) => diagnostics.push(d.phase(diag::Code::Import)),
                }
            }
            program.app = table;
        }
        Err(d) => diagnostics.extend(d.into_iter().map(|d| d.phase(diag::Code::Import))),
    }
    match component_files(&scoped, &program.root.join(EMAILS_DIR)) {
        Ok(files) => {
            for path in files {
                let relative = path.strip_prefix(&program.root).unwrap_or(&path);
                if relative
                    .components()
                    .any(|c| c.as_os_str().to_string_lossy().starts_with('_'))
                {
                    continue;
                }
                let relative = relative.to_string_lossy().replace('\\', "/");
                let module = discovered(&scoped, &path).and_then(|path| {
                    if !email_module(&program.root, &path) {
                        return Err(Diag::new(Span::NONE, format!("{relative} must resolve inside emails/")));
                    }
                    load_module(&*fs, &path, &mut program, &mut by_path, &mut diagnostics)
                });
                match module {
                    Ok(module) => program.emails.push((relative, module)),
                    Err(d) => diagnostics.push(d.phase(diag::Code::Import)),
                }
            }
        }
        Err(d) => diagnostics.push(d.phase(diag::Code::Import)),
    }
    if diagnostics.is_empty() {
        diagnostics.extend(jsx_reachability(&program));
    }
    // Two CSS modules may name a class alike; the later one takes a numbered name before any
    // import of it is bound.
    crate::assets::dedupe(&mut program.assets.values_mut().collect::<Vec<_>>());
    if diagnostics.is_empty() {
        Ok(program)
    } else {
        Err(diagnostics)
    }
}

/// Folders under `sp/` whose names SpacePress reads, or that it writes: no app module is loaded from
/// them (docs/spec/spec.md §1.1).
pub const RESERVED_DIRS: &[&str] = &[
    "app",
    "components",
    "wp-hooks",
    "content",
    "public",
    "_generated",
    "dist",
    "node_modules",
];

/// Additional top-level folders skipped when `defineConfig({ dir: "." })` places SpacePress at the
/// project root: these belong to other SpacePress roles (`emails/`, `browser/`, legacy `migrations/`)
/// or build tooling (`target/`), never server app modules.
pub const ROOT_RESERVED_DIRS: &[&str] = &["emails", "target", "browser", "migrations"];

/// JSX belongs to components: a `.tsx` module that `spacepress.config.ts`, an app module or a
/// `sp/wp-hooks/` handler reaches through its imports is refused, even if its JSX never runs at
/// build time, and a `"use client"` file is refused until generator B compiles it.
fn jsx_reachability(program: &Program) -> Vec<Diag> {
    let mut out = Vec::new();
    let mut seen = std::collections::HashSet::new();
    let mut stack: Vec<usize> = std::iter::once(program.entry)
        .chain(program.app_modules.iter().copied())
        .chain(program.wp_hooks.iter().map(|h| h.module))
        .collect();
    while let Some(id) = stack.pop() {
        if !seen.insert(id) {
            continue;
        }
        let module = &program.modules[id];
        // Handlers reference email templates for `mail.render()`; their imports stay inside emails/.
        if email_module(&program.root, &module.path) {
            continue;
        }
        if module.jsx {
            out.push(
                Diag::new(
                    Span {
                        file: module.file,
                        start: 0,
                        end: 0,
                    },
                    "JSX files can't be part of a SpacePress config",
                )
                .help("JSX compiles in components (`sp/components/`), which the config doesn't import")
                .code(diag::Code::Import),
            );
            continue;
        }
        stack.extend(
            program
                .resolved
                .iter()
                .filter(|((from, _), _)| *from == id)
                .map(|(_, to)| *to),
        );
    }
    for module in &program.modules {
        if !module.is_browser_component() {
            continue;
        }
        let at = Span {
            file: module.file,
            start: 0,
            end: 0,
        };
        if module.path.extension().is_none_or(|e| e != "tsx") {
            let directive = if module.use_interactive {
                "\"use interactive\""
            } else {
                "\"use client\""
            };
            out.push(
                Diag::new(at, format!("a {directive} file is a .tsx component"))
                    .help("rename it to .tsx under sp/components/, or remove the directive")
                    .code(diag::Code::Import),
            );
        }
    }
    out
}

/// A module of an installed package: below a `node_modules` directory under the project root, or
/// outside the root altogether (a package a workspace hoisted into a parent's `node_modules`).
fn installed_source(root: &Path, path: &Path) -> bool {
    let in_node_modules = |p: &Path| p.components().any(|c| c.as_os_str() == "node_modules");
    path.strip_prefix(root)
        .map_or_else(|_| in_node_modules(path), in_node_modules)
}

/// Server components compiled to PHP, under the SpacePress root (`sp/components/`).
pub const COMPONENTS_DIR: &str = "components";

/// Every `.tsx` file under `dir`, recursively, sorted. Other files (CSS, images, `.ts`
/// helpers the components import) are left to the imports that name them.
fn component_files(fs: &dyn Fs, dir: &Path) -> Result<Vec<PathBuf>> {
    if !fs.is_dir(dir) {
        return Ok(Vec::new());
    }
    let mut out = Vec::new();
    let mut stack = vec![dir.to_path_buf()];
    while let Some(d) = stack.pop() {
        let entries = fs
            .read_dir(&d)
            .map_err(|e| Diag::new(Span::NONE, format!("can't read {}: {e}", d.display())))?;
        for path in entries {
            if fs.is_symlink(&path) {
                continue;
            }
            if fs.is_dir(&path) {
                stack.push(path);
            } else if path.extension().is_some_and(|e| e == "tsx") && fs.is_file(&path) {
                out.push(path);
            }
        }
    }
    out.sort();
    Ok(out)
}

/// Every `.ts` file under `sp/` outside [`RESERVED_DIRS`], in path order: app modules load whatever
/// their names are. Declaration files are types only, test files (`*.test.ts`, `*.spec.ts`) belong
/// to the test runner, and dot-entries and symlinked directories are skipped, so editor and VCS
/// state never become code. A test file that an app module imports still loads, as an import.
pub fn app_files(fs: &dyn Fs, root: &Path) -> Result<Vec<PathBuf>> {
    app_files_filtered(fs, root, false, &[])
}

fn app_files_for(
    fs: &dyn Fs,
    root: &Path,
    layout: &crate::layout::Layout,
    browser: &crate::layout::Browser,
) -> Result<Vec<PathBuf>> {
    if !layout.is_root() {
        return app_files_filtered(fs, root, false, &[]);
    }
    let mut skip_files: Vec<PathBuf> = browser
        .excluded_root_files()
        .into_iter()
        .map(|file| normalize_path(&root.join(file)))
        .collect();
    skip_files.push(normalize_path(&root.join(crate::astro_content::CONFIG)));
    app_files_filtered(fs, root, true, &skip_files)
}

fn app_files_filtered(fs: &dyn Fs, root: &Path, is_project_root: bool, skip_files: &[PathBuf]) -> Result<Vec<PathBuf>> {
    let mut out = Vec::new();
    if !fs.is_dir(root) {
        return Ok(out);
    }
    let mut stack = vec![root.to_path_buf()];
    while let Some(dir) = stack.pop() {
        let entries = fs
            .read_dir(&dir)
            .map_err(|e| Diag::new(Span::NONE, format!("can't read {}: {e}", dir.display())))?;
        for path in entries {
            let name = path.file_name().unwrap_or_default().to_string_lossy();
            if name.starts_with('.') || name == "node_modules" {
                continue;
            }
            let top_reserved = dir == root
                && (RESERVED_DIRS.contains(&name.as_ref())
                    || (is_project_root && ROOT_RESERVED_DIRS.contains(&name.as_ref())));
            if top_reserved {
                continue;
            }
            if fs.is_dir(&path) {
                if !fs.is_symlink(&path) {
                    stack.push(path);
                }
            } else if name.ends_with(".ts")
                && ![".d.ts", ".test.ts", ".spec.ts"]
                    .iter()
                    .any(|suffix| name.ends_with(suffix))
            {
                let root_non_app =
                    is_project_root && dir == root && (name.ends_with(".config.ts") || name.ends_with(".client.ts"));
                let skipped_file =
                    is_project_root && !skip_files.is_empty() && skip_files.contains(&normalize_path(&path));
                if !root_non_app && !skipped_file && fs.is_file(&path) {
                    out.push(path);
                }
            }
        }
    }
    out.sort();
    Ok(out)
}

/// The WordPress hooks directory: one file or directory per hook name (docs/spec/spec.md §1).
pub const WP_HOOKS_DIR: &str = "sp/wp-hooks";

/// `sp/wp-hooks/<hook>.ts` and `sp/wp-hooks/<hook>/*.ts` (tests aside), as `(hook, order, path)`
/// sorted by hook, then by
/// file name. Anything else in the directory is an error that names it: a non-`.ts` file would
/// otherwise be silently skipped, and the author would wonder why their handler never runs.
pub fn wp_hook_files(fs: &dyn Fs, dir: &Path) -> Result<Vec<(String, usize, PathBuf)>> {
    if !fs.exists(dir) {
        return Ok(Vec::new());
    }
    let listing = |d: &Path| -> Result<Vec<PathBuf>> {
        let mut entries = fs
            .read_dir(d)
            .map_err(|e| Diag::new(Span::NONE, format!("can't read {}: {e}", d.display())))?;
        entries.sort();
        Ok(entries)
    };
    // Located at the offending path (registered with no source), so `check --json` names the file.
    let refuse = |path: &Path, why: &str| {
        let file = diag::register_file(path, "");
        Diag::new(Span { file, start: 0, end: 0 }, why.to_string()).help(
            "sp/wp-hooks/ holds <hook_name>.ts files, or <hook_name>/ directories of .ts files, each default-exporting its handler",
        )
    };
    let ts =
        |p: &Path| p.extension().is_some_and(|e| e == "ts") && !p.to_string_lossy().ends_with(".d.ts") && fs.is_file(p);
    // Colocated tests belong to the test runner, as under the rest of `sp/` (see [`app_files`]).
    let test = |p: &Path| {
        let name = p.file_name().unwrap_or_default().to_string_lossy();
        name.ends_with(".test.ts") || name.ends_with(".spec.ts")
    };
    let mut out = Vec::new();
    for path in listing(dir)? {
        let name = path.file_name().unwrap_or_default().to_string_lossy().to_string();
        if test(&path) {
            continue;
        }
        if fs.is_dir(&path) {
            let files: Vec<PathBuf> = listing(&path)?.into_iter().filter(|f| !test(f)).collect();
            for (order, file) in files.into_iter().enumerate() {
                if !ts(&file) {
                    return Err(refuse(&file, "not a .ts handler file"));
                }
                out.push((name.clone(), order, file));
            }
        } else if ts(&path) {
            out.push((name.trim_end_matches(".ts").to_string(), 0, path));
        } else {
            return Err(refuse(&path, "not a .ts handler file"));
        }
    }
    // A hook both as a file and as a directory would have two independent orders.
    let mut seen: HashMap<&str, &Path> = HashMap::new();
    for (hook, _, path) in &out {
        let parent = path.parent().expect("listed under wp-hooks/");
        if seen.insert(hook, parent).is_some_and(|p| p != parent) {
            return Err(refuse(
                path,
                &format!("`{hook}` is both a file and a directory; keep one"),
            ));
        }
    }
    Ok(out)
}

/// A module the loader found by walking the project (not through an import) must resolve inside it:
/// a symlinked folder or file that leads out of the project is refused by name.
fn discovered(scoped: &dyn Fs, path: &Path) -> Result<PathBuf> {
    scoped
        .canonicalize(path)
        .map_err(|e| Diag::new(Span::NONE, e.to_string()).code(diag::Code::Import))
}

fn load_module(
    fs: &dyn Fs,
    path: &Path,
    program: &mut Program,
    by_path: &mut HashMap<PathBuf, usize>,
    diagnostics: &mut Vec<Diag>,
) -> Result<usize> {
    if let Some(&id) = by_path.get(path) {
        return Ok(id);
    }
    let source = fs
        .read_to_string(path)
        .map_err(|e| Diag::new(Span::NONE, format!("can't read {}: {e}", path.display())))?;
    let file = diag::register_file(path, &source);
    let id = program.modules.len();
    by_path.insert(path.to_path_buf(), id);
    let Parsed {
        mut body,
        mut commonjs,
        type_names,
        use_client,
        use_interactive,
        react_island,
    } = parse(fs, &source, path, &program.root, &program.layout, file, id, diagnostics)?;
    if email_module(&program.root, path) {
        if use_client || use_interactive {
            return Err(Diag::new(
                Span { file, start: 0, end: 0 },
                "email templates run on the server",
            ));
        }
        // React Email reads this assignment in its preview. The WordPress sender supplies props.
        body.retain(|stmt| {
            let Stmt::Expr(Expr {
                kind: ExprKind::Assign { op: None, target, .. },
                ..
            }) = stmt
            else {
                return true;
            };
            !matches!(&target.kind, ExprKind::Member { obj, prop, optional: false, .. }
                if prop == "PreviewProps" && matches!(obj.kind, ExprKind::Ident(_)))
        });
    }
    normalize_spacefast_modules(&mut body, commonjs.as_mut());
    let is_email = email_module(&program.root, path);
    let mut imports: Vec<(String, Span, bool)> = body.iter().filter_map(import_source_with_kind).collect();
    let first_require = imports.len();
    let commonjs = commonjs.map(|CommonJs { names, requires }| {
        imports.extend(requires.into_iter().map(|(s, sp)| (s, sp, false)));
        names
    });
    program.modules.push(Rc::new(Module {
        id,
        file,
        path: path.to_path_buf(),
        body,
        commonjs,
        dynamic: crate::ir::dynamic_source(path),
        type_names,
        jsx: path.extension().is_some_and(|e| e == "tsx"),
        use_client,
        use_interactive,
        react_island,
    }));
    let is_browser = program.modules[id].is_browser_component();
    let is_interactive = program.modules[id].use_interactive;
    let is_react_island = program.modules[id].react_island;
    let in_node_modules = path.components().any(|c| c.as_os_str() == "node_modules");
    for (index, (spec, span, type_only)) in imports.into_iter().enumerate() {
        if is_email {
            if spec == "react-email" {
                continue;
            }
            if !spec.starts_with('.') {
                diagnostics.push(
                    Diag::new(span, "email templates can import react-email and local email modules")
                        .code(diag::Code::Import),
                );
                continue;
            }
        }
        // Clean cutover diagnostics for pre-split import specifiers.
        if let Some((msg, help)) = legacy_specifier_diag(&spec) {
            diagnostics.push(Diag::new(span, msg).help(help).code(diag::Code::Import));
            continue;
        }
        // Client boundary: "use client" and "use interactive" components run in the browser and
        // may never import server-only modules (`spacepress/server` or `spacepress/server/*`).
        if is_browser {
            let directive = if is_interactive {
                "\"use interactive\""
            } else {
                "\"use client\""
            };
            if !type_only && is_server_only_module(&spec) {
                diagnostics.push(
                    Diag::new(
                        span,
                        format!("a {directive} component can't import \"{spec}\": server APIs run only on the server"),
                    )
                    .help(
                        "move server work into a query() or mutation() action and call it via _generated/api (or spacepress/client / @spacepress/client)",
                    )
                    .code(diag::Code::Import),
                );
                continue;
            }
            if !type_only
                && (spec == SP_MODULE || spec == COMMERCE_MODULE || spec == ADMIN_MODULE || spec == DANGER_MODULE)
            {
                diagnostics.push(
                    Diag::new(
                        span,
                        format!("a {directive} component can't import runtime values from \"{spec}\""),
                    )
                    .help("use `import type { ... } from \"spacepress\"` for shared types, or move server code into a query() or mutation()")
                    .code(diag::Code::Import),
                );
                continue;
            }
            if is_interactive && !type_only && spec == REACT_MODULE {
                diagnostics.push(
                    Diag::new(
                        span,
                        "a \"use interactive\" component can't import \"react\": it compiles directly to the WordPress Interactivity API with zero React",
                    )
                    .help("import signal hooks (`useSignal`, `useWatch`, `useMount`, `useEvent`, `sharedState`) from \"spacepress/interactive\", or switch the directive to \"use client\" to bundle a React 19 island")
                    .code(diag::Code::Import),
                );
                continue;
            }
            if is_react_island {
                // Tier 3 React islands are bundled directly by Vite/Rolldown; only resolve
                // relative `import type` declarations so prop types stay statically checked.
                if !type_only {
                    continue;
                }
            }
            if client_builtin_module(&spec) {
                continue;
            }
            if is_generated_api_import(&program.root, &program.layout, path, &spec) {
                continue;
            }
            if !spec.starts_with('.') {
                diagnostics.push(
                    Diag::new(span, format!("a {directive} component can't import \"{spec}\""))
                        .help(if is_interactive {
                            "\"use interactive\" components compile to zero-React WordPress Interactivity API modules: import hooks from \"spacepress/interactive\", generated `api` from \"#sp/api\", and relative modules — or switch to \"use client\" to bundle npm packages as a React 19 island"
                        } else {
                            "\"use client\" components without npm packages compile to the WordPress Interactivity API: import React hooks from \"react\", SpacePress hooks from \"spacepress/react\", generated `api` from \"#sp/api\", and relative modules"
                        })
                        .code(diag::Code::Import),
                );
                continue;
            }
        } else {
            if is_interactive_module(&spec) {
                diagnostics.push(
                    Diag::new(span, format!("\"{spec}\" runs in the browser, not on the server"))
                        .help("add \"use interactive\" at the top of this component")
                        .code(diag::Code::Import),
                );
                continue;
            }
            if is_client_react_module(&spec) || is_client_sdk_module(&spec) {
                diagnostics.push(
                    Diag::new(span, format!("\"{spec}\" runs in the browser, not on the server"))
                        .help(
                            "add \"use client\" at the top of a client component, or use `ctx.db` / \"spacepress/server\" on the server",
                        )
                        .code(diag::Code::Import),
                );
                continue;
            }
            if spec == REACT_MODULE && !is_email && !in_node_modules && program.modules[id].jsx {
                diagnostics.push(
                    Diag::new(
                        span,
                        "React hooks from \"react\" run in the browser, not in server components",
                    )
                    .help(
                        "add \"use client\" at the top of this component, or remove the \"react\" import on the server",
                    )
                    .code(diag::Code::Import),
                );
                continue;
            }
            if is_generated_api_import(&program.root, &program.layout, path, &spec) {
                continue;
            }
        }
        if builtin_module(&spec) {
            continue;
        }
        if is_server_module(&spec) {
            diagnostics.push(
                Diag::new(span, format!("\"{spec}\" isn't available"))
                    .help(
                        "available server modules: \"spacepress/server\" and \"spacepress/server/wp\" (page helpers are \"spacepress/app\")",
                    )
                    .code(diag::Code::Import),
            );
            continue;
        }
        if spec == "php" || spec.starts_with("php/") {
            diagnostics.push(
                Diag::new(span, format!("\"{spec}\" isn't available"))
                    .help("WordPress core is \"spacepress/server/wp\"; plugin modules and PHP built-ins (future \"spacepress/server/php/*\") are not available yet")
                    .code(diag::Code::Import),
            );
            continue;
        }
        let required = index >= first_require;
        let query = if !required && spec.starts_with('.') {
            match crate::assets::Query::split(&spec) {
                Ok((_, q)) => q,
                Err(bad) => {
                    diagnostics.push(
                        Diag::new(span, format!("unsupported import query \"?{bad}\" in \"{spec}\""))
                            .help("supported asset import queries are ?url, ?raw, ?inline, and ?meta")
                            .code(diag::Code::Import),
                    );
                    continue;
                }
            }
        } else {
            crate::assets::Query::Default
        };
        let target = if query != crate::assets::Query::Default {
            let (bare, _) = crate::assets::Query::split(&spec).expect("validated query");
            resolve_query_asset(fs, path, bare, span)
                .and_then(|target| fence(&program.root, &program.layout, path, bare, target, span))
                .and_then(|target| load_query_asset(fs, &target, query, program, by_path, span))
        } else {
            let resolved = if required {
                resolve_require(fs, path, &spec, span)
            } else {
                resolve(fs, path, &spec, span)
            }
            .and_then(|target| fence(&program.root, &program.layout, path, &spec, target, span));
            resolved.and_then(|target| match crate::assets::kind(&target) {
                Some(kind) => load_asset(fs, &target, kind, program, by_path, span),
                None => load_module(fs, &target, program, by_path, diagnostics),
            })
        };
        match target {
            Ok(target_id) => {
                program.resolved.insert((id, spec), target_id);
            }
            Err(d) => diagnostics.push(d.phase(diag::Code::Import)),
        }
    }
    Ok(id)
}

fn resolve_query_asset(fs: &dyn Fs, from: &Path, bare: &str, span: Span) -> Result<PathBuf> {
    let candidate = from.parent().expect("file has a directory").join(bare);
    if !fs.is_file(&candidate) {
        return Err(Diag::new(span, format!("can't find \"{bare}\"")).code(diag::Code::Import));
    }
    let canonical = fs
        .canonicalize(&candidate)
        .map_err(|e| Diag::new(span, e.to_string()).code(diag::Code::Import))?;
    let name = canonical
        .file_name()
        .and_then(|n| n.to_str())
        .unwrap_or("")
        .to_ascii_lowercase();
    let ext = name.rsplit_once('.').map_or("", |(_, e)| e);
    if name.starts_with('.')
        || matches!(
            ext,
            "php"
                | "phtml"
                | "phar"
                | "php3"
                | "php4"
                | "php5"
                | "php7"
                | "php8"
                | "phps"
                | "htaccess"
                | "htpasswd"
                | "ini"
        )
    {
        return Err(Diag::new(span, format!("can't import \"{bare}\" as an asset")).code(diag::Code::Import));
    }
    Ok(canonical)
}

/// Loads an asset import with a Vite query modifier (`?url`, `?raw`, `?inline`, `?meta`).
///
/// For `?url`, static assets and stylesheets emit hashed files under `sp/app/assets/` (stylesheets
/// are bundled and minified first). `.js?url` and `.mjs?url` copy raw entry bytes as-is for
/// self-contained scripts without bundling relative imports.
fn load_query_asset(
    fs: &dyn Fs,
    path: &Path,
    query: crate::assets::Query,
    program: &mut Program,
    by_path: &mut HashMap<PathBuf, usize>,
    span: Span,
) -> Result<usize> {
    let relative = path
        .strip_prefix(&program.root)
        .unwrap_or(path)
        .to_string_lossy()
        .replace('\\', "/");
    let kind = match query {
        crate::assets::Query::Default => unreachable!(),
        crate::assets::Query::Raw => crate::assets::Kind::Raw,
        crate::assets::Query::Inline => {
            if crate::assets::kind(path).is_none() {
                return Err(Diag::new(span, format!("can't inline \"{relative}\" as a data URI"))
                    .help("`?inline` supports static assets (images, fonts, CSS, media, etc.)")
                    .code(diag::Code::Import));
            }
            crate::assets::Kind::Inline
        }
        crate::assets::Query::Url => match crate::assets::kind(path) {
            Some(crate::assets::Kind::File) => {
                return load_asset(fs, path, crate::assets::Kind::File, program, by_path, span);
            }
            Some(crate::assets::Kind::Css | crate::assets::Kind::CssModule) => {
                // Bundle & minify the stylesheet, then expose its hashed URL without auto-enqueuing it.
                let mut stack = Vec::new();
                let (file, rewritten, preloads, _) = bundle_css(fs, path, false, program, by_path, &mut stack, span)?;
                let minified = crate::css::minify(&rewritten).into_bytes();
                let mut asset = crate::assets::Asset::with_preloads(
                    &relative,
                    crate::assets::Kind::File,
                    minified,
                    file,
                    preloads,
                )?;
                // Preserve `.css` extension (stem/hash already uses `.css` from `relative`).
                asset.kind = crate::assets::Kind::File;
                let id = program.modules.len();
                program.modules.push(Rc::new(Module {
                    id,
                    file,
                    path: path.to_path_buf(),
                    body: Vec::new(),
                    commonjs: None,
                    dynamic: false,
                    type_names: Default::default(),
                    jsx: false,
                    use_client: false,
                    use_interactive: false,
                    react_island: false,
                }));
                program.assets.insert(id, asset);
                return Ok(id);
            }
            // Copies raw entry bytes for self-contained `.js`/`.mjs` scripts without bundling
            // relative imports.
            _ if crate::assets::is_javascript(&relative) => crate::assets::Kind::File,
            _ => {
                return Err(Diag::new(span, format!("can't import \"{relative}?url\""))
                    .help("`?url` supports static assets, CSS, and self-contained .js/.mjs scripts")
                    .code(diag::Code::Import));
            }
        },
        crate::assets::Query::Meta => {
            if crate::assets::kind(path) != Some(crate::assets::Kind::File) {
                return Err(
                    Diag::new(span, format!("can't read image metadata for \"{relative}?meta\""))
                        .help("`?meta` supports image files (.png, .jpg, .webp, .avif, .gif, .svg, etc.)")
                        .code(diag::Code::Import),
                );
            }
            crate::assets::Kind::Meta
        }
    };
    let bytes = fs
        .read(path)
        .map_err(|e| Diag::new(span, format!("can't import {relative}: {e}")).code(diag::Code::Import))?;
    let file = diag::register_file(path, "");
    let asset = crate::assets::Asset::new(&relative, kind, bytes, file)?;
    if kind == crate::assets::Kind::Meta && asset.meta.is_none() {
        return Err(Diag::new(
            span,
            format!("couldn't read image dimensions for \"{relative}?meta\""),
        )
        .help("ensure the file is a valid image (PNG, JPEG, WebP, AVIF, GIF, ICO, BMP, TIFF, or SVG with viewBox/width/height)")
        .code(diag::Code::Import));
    }
    let id = program.modules.len();
    program.modules.push(Rc::new(Module {
        id,
        file,
        path: path.to_path_buf(),
        body: Vec::new(),
        commonjs: None,
        dynamic: false,
        type_names: Default::default(),
        jsx: false,
        use_client: false,
        use_interactive: false,
        react_island: false,
    }));
    program.assets.insert(id, asset);
    Ok(id)
}

/// A host that moved an earlier capture's source files keeps the old root as a canonical alias.
pub(crate) fn legacy_capture(fs: &dyn Fs, root: &Path) -> bool {
    fs.captured() && fs.canonicalize(&root.join("tp")).ok().as_deref() == Some(&root.join(crate::layout::ROOT))
}

/// A stylesheet or static asset import: no code, so its module has an empty body, and the file
/// itself is read into `program.assets` (copied to `sp/app/assets/<stem>-<hash>.<ext>`). For
/// stylesheets, local relative `@import` rules and relative `url(...)` references are bundled and
/// rewritten to `./<hashed-file>` so every asset serves from `wp-content/` with an immutable URL.
fn load_asset(
    fs: &dyn Fs,
    path: &Path,
    kind: crate::assets::Kind,
    program: &mut Program,
    by_path: &mut HashMap<PathBuf, usize>,
    span: Span,
) -> Result<usize> {
    if let Some(&id) = by_path.get(path) {
        return Ok(id);
    }
    let relative = path
        .strip_prefix(&program.root)
        .unwrap_or(path)
        .to_string_lossy()
        .replace('\\', "/");
    let authored_css = kind == crate::assets::Kind::Css && authored_stylesheet(&relative, &program.layout);
    let bundled_url = authored_css
        .then(|| program.frontend_styles.get(&relative).cloned())
        .flatten();
    // `@spacepress/frontend` builds this stylesheet (Tailwind's `@import "tailwindcss"`): it is
    // never read as CSS the compiler copies.
    let built = authored_css && (program.frontend || program.discover_styles || bundled_url.is_some());
    let (file, bytes, preloads) = match kind {
        crate::assets::Kind::File => {
            let bytes = fs
                .read(path)
                .map_err(|e| Diag::new(span, format!("can't import {relative}: {e}")).code(diag::Code::Import))?;
            (diag::register_file(path, ""), bytes, Vec::new())
        }
        crate::assets::Kind::Css if built => {
            let text = fs
                .read_to_string(path)
                .map_err(|e| Diag::new(span, format!("can't import {relative}: {e}")).code(diag::Code::Import))?;
            (diag::register_file(path, &text), Vec::new(), Vec::new())
        }
        crate::assets::Kind::Css | crate::assets::Kind::CssModule => {
            let mut stack = Vec::new();
            let (file, rewritten, preloads, _) = bundle_css(
                fs,
                path,
                kind == crate::assets::Kind::CssModule,
                program,
                by_path,
                &mut stack,
                span,
            )?;
            (file, rewritten.into_bytes(), preloads)
        }
        crate::assets::Kind::Raw | crate::assets::Kind::Inline | crate::assets::Kind::Meta => unreachable!(),
    };
    let mut asset = crate::assets::Asset::with_preloads(&relative, kind, bytes, file, preloads)?;
    if built && bundled_url.is_none() && !program.discover_styles {
        // Not built yet (a fresh clone, or a stylesheet added since the last build). The program
        // still compiles for `check`; a command that writes the site refuses the missing file.
        asset.file = format!("{}{relative}", crate::assets::UNBUILT_STYLE);
    }
    if let Some(url) = bundled_url {
        let file = url.strip_prefix("/spacepress-styles/assets/").or_else(|| {
            url.strip_prefix("/typedpress-styles/assets/")
                .filter(|_| legacy_capture(fs, &program.root))
        });
        if !file.is_some_and(|file| {
            file.ends_with(".css")
                && file
                    .bytes()
                    .all(|byte| byte.is_ascii_alphanumeric() || b"-_.".contains(&byte))
        }) {
            return Err(
                Diag::new(span, format!("invalid bundled stylesheet URL for {relative}")).code(diag::Code::Import),
            );
        }
        asset.file = url;
    }
    let id = program.modules.len();
    by_path.insert(path.to_path_buf(), id);
    program.modules.push(Rc::new(Module {
        id,
        file,
        path: path.to_path_buf(),
        body: Vec::new(),
        commonjs: None,
        dynamic: false,
        type_names: Default::default(),
        jsx: false,
        use_client: false,
        use_interactive: false,
        react_island: false,
    }));
    program.assets.insert(id, asset);
    Ok(id)
}

/// Recursively bundles local relative `@import` rules and relative `url(...)` references inside a
/// stylesheet, returning `(diag_file_id, rewritten_css, font_preloads, has_external_import)`.
fn bundle_css(
    fs: &dyn Fs,
    path: &Path,
    is_module: bool,
    program: &mut Program,
    by_path: &mut HashMap<PathBuf, usize>,
    css_stack: &mut Vec<PathBuf>,
    span: Span,
) -> Result<(u32, String, Vec<crate::assets::FontPreload>, bool)> {
    let relative = path
        .strip_prefix(&program.root)
        .unwrap_or(path)
        .to_string_lossy()
        .replace('\\', "/");
    if css_stack.iter().any(|p| p == path) {
        return Err(Diag::new(span, format!("circular CSS `@import` involving {relative}"))
            .help("remove the cycle between the imported stylesheets")
            .code(diag::Code::Import));
    }
    css_stack.push(path.to_path_buf());
    let text = fs
        .read_to_string(path)
        .map_err(|e| Diag::new(span, format!("can't import {relative}: {e}")).code(diag::Code::Import))?;
    let file = diag::register_file(path, &text);
    let scanned = crate::css::scan(&text, is_module).map_err(|r| {
        Diag::new(
            Span {
                file,
                start: r.at as u32,
                end: r.at as u32 + 1,
            },
            r.message,
        )
        .help(r.help)
        .code(diag::Code::Import)
    })?;

    let mut edits: Vec<(usize, usize, String)> = Vec::new();
    let mut preloads: Vec<crate::assets::FontPreload> = Vec::new();
    let mut seen_preloads: std::collections::HashSet<String> = std::collections::HashSet::new();

    // First resolve all local `@import` targets so we know whether any nested stylesheet contains
    // an external (`http(s)://`/`//`) `@import`. Per CSS Cascade, `@import` rules must precede all
    // style rules; if any local `@import` precedes an external `@import` (direct or nested), emit
    // the local sheet as a sibling hashed `.css` asset kept as `@import "./<hashed>.css"` so later
    // external `@import` rules remain valid while preserving exact cascade order.
    enum ResolvedImport<'a> {
        External,
        Local {
            imp: &'a crate::css::CssImport,
            target: PathBuf,
            inner_file: u32,
            inner: String,
            has_external: bool,
        },
    }
    let mut resolved_imports: Vec<ResolvedImport<'_>> = Vec::with_capacity(scanned.imports.len());
    let mut last_external_idx: Option<usize> = None;
    for (idx, imp) in scanned.imports.iter().enumerate() {
        let lower_href = imp.href.to_ascii_lowercase();
        if lower_href.starts_with("http://") || lower_href.starts_with("https://") || imp.href.starts_with("//") {
            last_external_idx = Some(idx);
            resolved_imports.push(ResolvedImport::External);
            continue;
        }
        let imp_span = Span {
            file,
            start: imp.at as u32,
            end: (imp.at + "@import".len()) as u32,
        };
        if !imp.href.starts_with("./") && !imp.href.starts_with("../") {
            css_stack.pop();
            return Err(Diag::new(
                imp_span,
                format!("`@import \"{}\"` isn't a local relative stylesheet", imp.href),
            )
            .help("use a relative path (`@import \"./theme.css\";`) or import the stylesheet from TSX")
            .code(diag::Code::Import));
        }
        let candidate = path.parent().expect("stylesheet has a directory").join(&imp.href);
        if !fs.is_file(&candidate) {
            css_stack.pop();
            return Err(Diag::new(
                imp_span,
                format!("can't find \"{}\" imported from {relative}", imp.href),
            )
            .help("check the path relative to this stylesheet")
            .code(diag::Code::Import));
        }
        let canonical = fs
            .canonicalize(&candidate)
            .map_err(|e| Diag::new(imp_span, e.to_string()).code(diag::Code::Import))?;
        let target = fence(&program.root, &program.layout, path, &imp.href, canonical, imp_span)?;
        if !matches!(
            crate::assets::kind(&target),
            Some(crate::assets::Kind::Css | crate::assets::Kind::CssModule)
        ) {
            css_stack.pop();
            return Err(
                Diag::new(imp_span, format!("`@import \"{}\"` must name a .css file", imp.href))
                    .code(diag::Code::Import),
            );
        }
        let (inner_file, inner, inner_preloads, child_has_external) =
            bundle_css(fs, &target, false, program, by_path, css_stack, imp_span)?;
        for p in inner_preloads {
            if seen_preloads.insert(p.file.clone()) {
                preloads.push(p);
            }
        }
        if child_has_external {
            last_external_idx = Some(idx);
        }
        resolved_imports.push(ResolvedImport::Local {
            imp,
            target,
            inner_file,
            inner,
            has_external: child_has_external,
        });
    }

    let mut has_external_import = last_external_idx.is_some();
    for (idx, item) in resolved_imports.into_iter().enumerate() {
        let ResolvedImport::Local {
            imp,
            target,
            inner_file,
            mut inner,
            has_external: child_has_external,
        } = item
        else {
            continue;
        };
        let keep_as_import = last_external_idx.is_some_and(|last| idx < last || (child_has_external && idx > 0));
        if keep_as_import {
            has_external_import = true;
            let target_rel = target
                .strip_prefix(&program.root)
                .unwrap_or(&target)
                .to_string_lossy()
                .replace('\\', "/");
            let child = crate::assets::Asset::with_preloads(
                &target_rel,
                crate::assets::Kind::File,
                inner.into_bytes(),
                inner_file,
                Vec::new(),
            )?;
            let child_file = child.file.clone();
            let child_id = program.modules.len();
            program.modules.push(Rc::new(Module {
                id: child_id,
                file: inner_file,
                path: target,
                body: Vec::new(),
                commonjs: None,
                dynamic: false,
                type_names: Default::default(),
                jsx: false,
                use_client: false,
                use_interactive: false,
                react_island: false,
            }));
            program.assets.insert(child_id, child);
            let mut rule = format!("@import \"./{child_file}\"");
            if let Some(layer) = &imp.layer {
                if layer.is_empty() {
                    rule.push_str(" layer");
                } else {
                    rule.push_str(&format!(" layer({layer})"));
                }
            }
            if let Some(supports) = &imp.supports {
                rule.push_str(&format!(" supports({supports})"));
            }
            if let Some(media) = &imp.media {
                rule.push(' ');
                rule.push_str(media);
            }
            rule.push(';');
            edits.push((imp.start, imp.end, rule));
            continue;
        }
        if let Some(media) = &imp.media {
            inner = format!("@media {media} {{\n{inner}\n}}");
        }
        if let Some(supports) = &imp.supports {
            let cond = if supports.starts_with('(') || supports.to_ascii_lowercase().starts_with("not ") {
                supports.clone()
            } else {
                format!("({supports})")
            };
            inner = format!("@supports {cond} {{\n{inner}\n}}");
        }
        if let Some(layer) = &imp.layer {
            inner = if layer.is_empty() {
                format!("@layer {{\n{inner}\n}}")
            } else {
                format!("@layer {layer} {{\n{inner}\n}}")
            };
        }
        edits.push((imp.start, imp.end, inner));
    }

    // Bundle relative `url(...)` assets and track `@font-face` preloads (preferring woff2 per block).
    let mut font_face_candidates: std::collections::BTreeMap<usize, Vec<crate::assets::FontPreload>> =
        std::collections::BTreeMap::new();
    for rel in &scanned.urls {
        let url_span = Span {
            file,
            start: rel.at as u32,
            end: (rel.at + 4) as u32,
        };
        let split = rel.target.find(['?', '#']).unwrap_or(rel.target.len());
        let (raw_path, suffix) = (&rel.target[..split], &rel.target[split..]);
        let decoded = percent_decode_url(raw_path).ok_or_else(|| {
            Diag::new(url_span, format!("invalid percent-encoding in `url({})`", rel.target)).code(diag::Code::Import)
        })?;
        let candidate = path.parent().expect("stylesheet has a directory").join(&decoded);
        if !fs.is_file(&candidate) {
            css_stack.pop();
            return Err(Diag::new(
                url_span,
                format!("can't find \"{raw_path}\" referenced by `url({})`", rel.target),
            )
            .help("check the path relative to this stylesheet, or put the file in public/ and write `url(/name)`")
            .code(diag::Code::Import));
        }
        let canonical = fs
            .canonicalize(&candidate)
            .map_err(|e| Diag::new(url_span, e.to_string()).code(diag::Code::Import))?;
        let spec = if decoded.starts_with('.') {
            decoded.clone()
        } else {
            format!("./{decoded}")
        };
        let target = fence(&program.root, &program.layout, path, &spec, canonical, url_span)?;
        if crate::assets::kind(&target) != Some(crate::assets::Kind::File) {
            css_stack.pop();
            return Err(Diag::new(
                url_span,
                format!("can't bundle \"{raw_path}\" from `url({})`", rel.target),
            )
            .help("relative CSS `url(...)` supports static assets (images, fonts, media, etc.)")
            .code(diag::Code::Import));
        }
        let target_id = load_asset(fs, &target, crate::assets::Kind::File, program, by_path, url_span)?;
        let target_file = program.assets[&target_id].file.clone();
        if let Some(ff) = rel.font_face
            && let Some(mime) = crate::assets::font_mime(&target_file)
        {
            font_face_candidates
                .entry(ff)
                .or_default()
                .push(crate::assets::FontPreload {
                    file: target_file.clone(),
                    mime,
                });
        }
        edits.push((rel.start, rel.end, format!("./{target_file}{suffix}")));
    }

    for (_, candidates) in font_face_candidates {
        let best = candidates
            .iter()
            .find(|c| c.mime == "font/woff2")
            .or_else(|| candidates.first());
        if let Some(chosen) = best
            && seen_preloads.insert(chosen.file.clone())
        {
            preloads.push(chosen.clone());
        }
    }

    edits.sort_by_key(|(s, _, _)| *s);
    let rewritten = crate::css::rewrite_ranges(&text, &edits);
    css_stack.pop();
    Ok((file, rewritten, preloads, has_external_import))
}

fn percent_decode_url(s: &str) -> Option<String> {
    let bytes = s.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i] == b'%' {
            let hex = |b: u8| match b {
                b'0'..=b'9' => Some(b - b'0'),
                b'a'..=b'f' => Some(b - b'a' + 10),
                b'A'..=b'F' => Some(b - b'A' + 10),
                _ => None,
            };
            let hi = hex(*bytes.get(i + 1)?)?;
            let lo = hex(*bytes.get(i + 2)?)?;
            out.push((hi << 4) | lo);
            i += 3;
        } else {
            out.push(bytes[i]);
            i += 1;
        }
    }
    String::from_utf8(out).ok()
}

/// App source loads code only from `sp/` (docs/spec/spec.md §1, `F1210`): a relative import from
/// `spacepress.config.ts` or from a module under `sp/` must resolve inside `sp/`. Installed packages
/// keep their own relative imports, and `"first"`, `"php/wordpress"` and npm packages are always
/// allowed.
fn fence(
    root: &Path,
    layout: &crate::layout::Layout,
    from: &Path,
    spec: &str,
    target: PathBuf,
    span: Span,
) -> Result<PathBuf> {
    // Installed code is a module under a node_modules directory: below the project root, or above
    // it for a package a workspace hoisted into a parent directory. A project that itself sits under
    // some node_modules is still fenced, since only the path below the root counts there. A module
    // outside the root that is not in a node_modules (a linked package's real directory) is fenced.
    let in_node_modules = |p: &Path| p.components().any(|c| c.as_os_str() == "node_modules");
    let installed = |p: &Path| {
        p.strip_prefix(root)
            .map_or_else(|_| in_node_modules(p), in_node_modules)
    };
    let has_dot_component = target.strip_prefix(root).ok().is_some_and(|rel| {
        rel.components()
            .any(|c| matches!(c, std::path::Component::Normal(p) if p.to_string_lossy().starts_with('.')))
    });
    if email_module(root, from) {
        return if email_module(root, &target) && !has_dot_component {
            Ok(target)
        } else {
            Err(
                Diag::new(span, "an email template's local imports must stay inside emails/")
                    .code(diag::Code::ImportFence),
            )
        };
    }
    let in_dist = target.starts_with(root.join(layout.dist()));
    let in_root_public = layout.is_root() && target.starts_with(root.join("public"));
    // App code imports email templates to render them with `mail.render()`.
    let template = email_module(root, &target) && target.extension().is_some_and(|e| e == "tsx") && !has_dot_component;
    let in_app_root = target.starts_with(layout.root_path(root))
        && !email_module(root, &target)
        && !has_dot_component
        && !in_dist
        && !in_root_public;
    if !spec.starts_with('.') || installed(from) || template || in_app_root {
        return Ok(target);
    }
    let importer = from.strip_prefix(root).unwrap_or(from).display().to_string();
    let shown_rel = target
        .strip_prefix(root)
        .map(|rel| rel.display().to_string())
        .unwrap_or_else(|_| target.display().to_string());
    if has_dot_component {
        return Err(Diag::new(
            span,
            format!("{importer} imports \"{spec}\" ({shown_rel}), which is inside a hidden dot-prefixed path"),
        )
        .code(diag::Code::ImportFence)
        .help(
            "hidden files and dot-directories (.sp, .git, .env, ...) cannot be imported into SpacePress app builds",
        ));
    }
    if in_dist {
        return Err(Diag::new(
            span,
            format!(
                "{importer} imports \"{spec}\" ({shown_rel}), which is inside build output {}/",
                layout.dist()
            ),
        )
        .code(diag::Code::ImportFence)
        .help("import source files instead of compiled build output"));
    }
    if in_root_public {
        return Err(Diag::new(
            span,
            format!("{importer} imports \"{spec}\" ({shown_rel}), which is inside public/"),
        )
        .code(diag::Code::ImportFence)
        .help("files in public/ are served as static assets at `/<path>`, not imported as app modules"));
    }
    if layout.is_root() {
        if email_module(root, &target) {
            return Err(Diag::new(
                span,
                format!("{importer} imports \"{spec}\" ({shown_rel}), which is inside emails/"),
            )
            .code(diag::Code::ImportFence)
            .help(
                "app code may only import .tsx email templates from emails/; move shared helpers into the project root",
            ));
        }
        return Err(Diag::new(
            span,
            format!("{importer} imports \"{spec}\" ({shown_rel}), which is outside the project root"),
        )
        .code(diag::Code::ImportFence)
        .help(format!(
            "SpacePress loads app code only from the project root: move {shown_rel} inside the project root and import it from there, or install it as an npm package"
        )));
    }
    let dir = layout.root();
    let (shown, destination) = match target.strip_prefix(root) {
        Ok(rel) => (rel.display().to_string(), format!("{dir}/{}", rel.display())),
        Err(_) => (target.display().to_string(), format!("{dir}/")),
    };
    Err(Diag::new(
        span,
        format!("{importer} imports \"{spec}\" ({shown}), which is outside {dir}/"),
    )
    .code(diag::Code::ImportFence)
    .help(format!(
        "SpacePress loads app code only from {dir}/: move {shown} to {destination} and import it from there, or install it as an npm package"
    )))
}

/// Crisp migration diagnostics for removed/moved SpacePress import specifiers.
fn legacy_specifier_diag(spec: &str) -> Option<(String, String)> {
    match spec {
        "spacepress:db" | "spacepress/server/db" | "@spacefast/spacepress/server/db" => Some((
            format!("\"{spec}\" is gone: use `ctx.db` in handlers/pages or `import {{ db }} from \"spacepress/server\"` in server components"),
            "call `db.<kind>.list(...)` / `db.system.<kind>.list(...)` instead of importing kinds from a virtual module".into(),
        )),
        "spacepress/content" | "@spacefast/spacepress/content" => Some((
            format!("\"{spec}\" is gone: `nav`/`pager` live on hierarchical kinds (`db.<kind>.nav(doc)`) and `headings`/`apiReference` moved to \"spacepress/app\""),
            "use `db.docs.nav(doc)` / `db.docs.pager(doc)` and `import { headings, apiReference } from \"spacepress/app\"`".into(),
        )),
        "php/wordpress" => Some((
            "\"php/wordpress\" moved to \"spacepress/server/wp\"".into(),
            "replace `from \"php/wordpress\"` with `from \"spacepress/server/wp\"`".into(),
        )),
        _ => None,
    }
}

/// Resolves compatibility spellings for compiler-provided imports, exports and requires.
fn normalize_spacefast_modules(body: &mut [Stmt], commonjs: Option<&mut CommonJs>) {
    let sources = body.iter_mut().filter_map(|stmt| match stmt {
        Stmt::Import { source, .. }
        | Stmt::ExportNames { from: Some(source), .. }
        | Stmt::ExportAll { from: source, .. } => Some(source),
        _ => None,
    });
    let requires = commonjs
        .into_iter()
        .flat_map(|c| c.requires.iter_mut().map(|(spec, _)| spec));
    for spec in sources.chain(requires) {
        let canonical = match spec.as_str() {
            SPACEFAST_APP_MODULE | "@spacefast/spacepress" => SP_MODULE,
            "@spacefast/spacepress/server" => SERVER_MODULE,
            "@spacefast/spacepress/app" => APP_MODULE,
            "@spacefast/spacepress/commerce" => COMMERCE_MODULE,
            "@spacefast/spacepress/admin" => ADMIN_MODULE,
            "@spacefast/spacepress/server/wp" => WORDPRESS_MODULE,
            "@spacefast/spacepress/danger" => DANGER_MODULE,
            "@spacefast/spacepress/styles" => STYLES_MODULE,
            _ => continue,
        };
        *spec = canonical.to_owned();
    }
}
fn import_source_with_kind(s: &Stmt) -> Option<(String, Span, bool)> {
    match s {
        Stmt::Import {
            source,
            specs,
            type_only,
            span,
        } => {
            // Type-only imports are erased; they never load code. Generated `./$types` files may
            // not exist yet on a fresh clone before `spacepress build`, so skip resolving them.
            let is_type_only = *type_only || (!specs.is_empty() && specs.iter().all(|s| s.type_only));
            if is_type_only {
                if source.starts_with('.') && !is_route_types_import(source) {
                    Some((source.clone(), *span, true))
                } else {
                    None
                }
            } else {
                Some((source.clone(), *span, false))
            }
        }
        Stmt::ExportNames {
            from: Some(from), span, ..
        }
        | Stmt::ExportAll { from, span, .. } => Some((from.clone(), *span, false)),
        _ => None,
    }
}

/// Detects whether a `"use client"` module requires the Tier 3 bundled React 19 island runtime
/// rather than the zero-React WordPress Interactivity API compiler (Generator B).
fn is_react_island_program(
    program: &oxc_ast::ast::Program<'_>,
    path: &Path,
    root: &Path,
    layout: &crate::layout::Layout,
) -> bool {
    use oxc_ast::ast::{
        BindingPattern, Declaration, ExportDefaultDeclarationKind, Expression, ImportDeclarationSpecifier,
        ImportOrExportKind, ModuleExportName, Statement,
    };

    for stmt in &program.body {
        match stmt {
            Statement::ImportDeclaration(imp) => {
                if imp.import_kind == ImportOrExportKind::Type {
                    continue;
                }
                let Some(spec) = imp.source.value.as_str() else {
                    continue;
                };
                if is_server_only_module(spec)
                    || matches!(
                        spec,
                        SP_MODULE | COMMERCE_MODULE | ADMIN_MODULE | DANGER_MODULE | STYLES_MODULE
                    )
                    || legacy_specifier_diag(spec).is_some()
                {
                    continue;
                }
                if spec == REACT_MODULE {
                    let Some(specs) = &imp.specifiers else { continue };
                    for s in specs {
                        match s {
                            ImportDeclarationSpecifier::ImportSpecifier(named) => {
                                if named.import_kind == ImportOrExportKind::Type {
                                    continue;
                                }
                                let imported = match &named.imported {
                                    ModuleExportName::IdentifierName(id) => id.name.as_str(),
                                    ModuleExportName::IdentifierReference(id) => id.name.as_str(),
                                    ModuleExportName::StringLiteral(l) => l.value.as_str().unwrap_or(""),
                                };
                                if !crate::client_component::REACT_HOOKS.contains(&imported) {
                                    return true;
                                }
                            }
                            ImportDeclarationSpecifier::ImportDefaultSpecifier(_)
                            | ImportDeclarationSpecifier::ImportNamespaceSpecifier(_) => {
                                return true;
                            }
                        }
                    }
                    continue;
                }
                if spec == "react-dom" || spec.starts_with("react-dom/") || is_ui_module(spec) {
                    return true;
                }
                if client_builtin_module(spec) || is_generated_api_import(root, layout, path, spec) {
                    continue;
                }
                if !spec.starts_with('.') {
                    // Third-party npm package import (Radix, shadcn, Motion, TanStack, Lucide, etc.)
                    // unless every named specifier is explicitly `type`.
                    let all_type = imp.specifiers.as_ref().is_some_and(|specs| {
                        !specs.is_empty()
                            && specs.iter().all(|s| {
                                matches!(
                                    s,
                                    ImportDeclarationSpecifier::ImportSpecifier(named)
                                        if named.import_kind == ImportOrExportKind::Type
                                )
                            })
                    });
                    if !all_type {
                        return true;
                    }
                }
            }
            Statement::ClassDeclaration(_) => return true,
            Statement::ExportDefaultDeclaration(e)
                if matches!(e.declaration, ExportDefaultDeclarationKind::ClassDeclaration(_)) =>
            {
                return true;
            }
            Statement::ExportDeclaration(e) => match &e.declaration {
                Declaration::ClassDeclaration(_) => return true,
                Declaration::VariableDeclaration(v) => {
                    for d in &v.declarations {
                        if let BindingPattern::BindingIdentifier(id) = &d.id
                            && id.name == "islandRuntime"
                            && let Some(mut expr) = d.init.as_ref()
                        {
                            loop {
                                expr = match expr {
                                    Expression::ParenthesizedExpression(p) => &p.expression,
                                    Expression::TSAsExpression(e) => &e.expression,
                                    Expression::TSSatisfiesExpression(e) => &e.expression,
                                    _ => break,
                                };
                            }
                            if let Expression::StringLiteral(lit) = expr
                                && lit.value.as_str() == Some("react")
                            {
                                return true;
                            }
                        }
                    }
                }
                _ => {}
            },
            _ => {}
        }
    }
    false
}

#[allow(clippy::too_many_arguments)]
fn parse(
    fs: &dyn Fs,
    source: &str,
    path: &Path,
    root: &Path,
    layout: &crate::layout::Layout,
    file: u32,
    module: usize,
    diagnostics: &mut Vec<Diag>,
) -> Result<Parsed> {
    let allocator = Allocator::default();
    let source_type = SourceType::from_path(path).unwrap_or_else(|_| SourceType::ts());
    let ret = Parser::new(&allocator, source, source_type)
        .with_options(ParseOptions {
            parse_regular_expression: true,
            ..ParseOptions::default()
        })
        .parse();
    // The directive prologue, as the parser read it: comments and other directives
    // (`"use strict"`) may come before `"use client"` or `"use interactive"`.
    let use_client = ret
        .program
        .directives
        .iter()
        .any(|d| d.directive.as_str() == "use client");
    let use_interactive = ret
        .program
        .directives
        .iter()
        .any(|d| d.directive.as_str() == "use interactive");
    if use_client && use_interactive {
        diagnostics.push(
            Diag::new(
                Span { file, start: 0, end: 0 },
                "a component uses either \"use interactive\" or \"use client\", not both",
            )
            .help(
                "use \"use interactive\" for zero-React Interactivity API widgets, or \"use client\" for React islands",
            )
            .code(diag::Code::Import),
        );
    }
    if source_type.is_jsx()
        && !jsx_admitted(
            path.strip_prefix(root).unwrap_or(path),
            use_client || use_interactive,
            installed_source(root, path),
        )
    {
        return Err(Diag::new(
            Span { file, start: 0, end: 0 },
            "JSX files can't be part of a SpacePress config",
        )
        .help("JSX compiles in components (`sp/components/`), pages, and files that start with \"use client\" or \"use interactive\""));
    }
    let mut syntax_failed = false;
    for err in ret.diagnostics.errors() {
        syntax_failed = true;
        let span = err
            .labels
            .first()
            .map(|l| Span {
                file,
                start: l.offset(),
                end: l.offset() + l.len(),
            })
            .unwrap_or(Span { file, start: 0, end: 0 });
        diagnostics.push(Diag::new(span, format!("syntax error: {}", err.message)).code(diag::Code::Syntax));
    }
    if syntax_failed {
        return Ok(Parsed::default());
    }
    let react_island = use_client && !use_interactive && is_react_island_program(&ret.program, path, root, layout);
    let lowerer = Lowerer {
        file,
        module,
        class_context: std::cell::Cell::new(false),
        function_this: std::cell::Cell::new(false),
        reads_this: std::cell::Cell::new(false),
        this_reads: std::cell::RefCell::new(Vec::new()),
        uses_arguments: std::cell::Cell::new(false),
        before_super: std::cell::Cell::new(false),
        // Only a source the module-syntax scan sees as a script can be CommonJS; the CommonJS
        // check after lowering decides, and an ESM module never reaches the evaluator binding.
        commonjs_this: if react_island {
            false
        } else {
            commonjs_candidate(fs, path, ret.module_record.has_module_syntax)?
        },
        super_call: std::cell::Cell::new(false),
        erase_types: source_type.is_typescript() && crate::ir::dynamic_source(path),
        erased_types: Default::default(),
    };
    let (body, errors) = if react_island {
        lowerer.react_island_diagnostics(&ret.program)
    } else {
        lowerer.program_diagnostics(&ret.program)
    };
    let mut commonjs = None;
    if errors.is_empty() && !react_island {
        commonjs = commonjs_module(fs, path, &body)?;
    }
    diagnostics.extend(errors);
    Ok(Parsed {
        body,
        commonjs,
        type_names: lowerer.erased_types.into_inner(),
        use_client,
        use_interactive,
        react_island,
    })
}

/// JSX compiles only in `.tsx` components, pages and `"use client"` files
/// (docs/decisions/2026-11-08-tsx-to-php.md); the config graph itself never renders. `path` is
/// relative to the project root, so a project that itself sits under an `app/` folder gets no
/// exemption. An installed package's `.tsx` is a component library: it parses wherever it sits, and
/// [`jsx_reachability`] still refuses it when the config, an app module or a hook reaches it.
fn jsx_admitted(path: &Path, use_client: bool, installed: bool) -> bool {
    if path.extension().and_then(|e| e.to_str()) != Some("tsx") {
        return false;
    }
    if installed {
        return true;
    }
    let in_folder = path
        .components()
        .any(|part| matches!(part.as_os_str().to_str(), Some("components" | "pages" | "app")));
    in_folder || path.starts_with("emails") || use_client
}

/// Whether a source can be CommonJS before it's lowered: `.cjs`, or `.js` with no import/export
/// syntax outside an ESM package. The same rule `commonjs_module` applies after lowering.
fn commonjs_candidate(fs: &dyn Fs, path: &Path, has_module_syntax: bool) -> Result<bool> {
    Ok(match path.extension().and_then(|extension| extension.to_str()) {
        Some("cjs") => !has_module_syntax,
        Some("js") => !has_module_syntax && !esm_package_source(fs, path, Span::NONE)?,
        _ => false,
    })
}

fn commonjs_error(span: Span, reason: &str) -> Diag {
    Diag::new(span, format!("unsupported CommonJS source: {reason}"))
        .code(diag::Code::NpmImport)
        .help("use static CommonJS: top-level `require(\"<literal>\")`, and `module.exports = …` or `exports.name = …` outside functions; Node wrapper globals and dynamic require() are unavailable")
}

#[derive(Default)]
struct Parsed {
    body: Vec<Stmt>,
    commonjs: Option<CommonJs>,
    type_names: std::collections::HashSet<String>,
    /// The directive prologue holds `"use client"`.
    use_client: bool,
    /// The directive prologue holds `"use interactive"`.
    use_interactive: bool,
    /// Routed to the Tier 3 bundled React 19 island runtime.
    react_island: bool,
}

/// What the loader learned about a CommonJS source.
struct CommonJs {
    /// Named exports for ESM importers, like Node's cjs-module-lexer finds them.
    names: Vec<String>,
    /// Every `require("<literal>")`, resolved and loaded like an import.
    requires: Vec<(String, Span)>,
}

fn is_ident(expression: &Expr, name: &str) -> bool {
    matches!(&expression.kind, ExprKind::Ident(found) if found == name)
}

/// `module.exports`, without optional chaining.
fn is_module_exports(expression: &Expr) -> bool {
    matches!(&expression.kind, ExprKind::Member { obj, prop, optional: false, .. }
        if prop == "exports" && is_ident(obj, "module"))
}

/// The object a write lands on when its root is `module` or `exports`.
fn wrapper_root(expression: &Expr) -> Option<&'static str> {
    match &expression.kind {
        ExprKind::Ident(name) if name == "module" => Some("module"),
        ExprKind::Ident(name) if name == "exports" => Some("exports"),
        // Module-level `this` is the same object as `exports`.
        ExprKind::Ident(name) if name == crate::lower::COMMONJS_THIS => Some("this"),
        ExprKind::Member { obj, .. } | ExprKind::Index { obj, .. } => wrapper_root(obj),
        _ => None,
    }
}

/// Top-level `exports.name = …`, `module.exports.name = …` and the keys of
/// `module.exports = { … }`. Names are kept only while `module.exports` stays that object:
/// after `module.exports = f`, a function, Node's named exports are its own properties.
fn commonjs_names(body: &[Stmt]) -> Vec<String> {
    let mut names = Vec::new();
    let mut replaced = false;
    for statement in body {
        let Stmt::Expr(Expr {
            kind:
                ExprKind::Assign {
                    op: None,
                    target,
                    value,
                },
            ..
        }) = statement
        else {
            continue;
        };
        if is_module_exports(target) {
            match &value.kind {
                ExprKind::Object(properties) => {
                    names.clear();
                    for property in properties {
                        match property {
                            Prop::KV(PropKey::Static(key), _) => names.push(key.clone()),
                            _ => replaced = true,
                        }
                    }
                }
                _ => replaced = true,
            }
        } else if let ExprKind::Member { obj, prop, .. } = &target.kind
            && (is_ident(obj, "exports") || is_module_exports(obj))
        {
            names.push(prop.clone());
        }
    }
    if replaced {
        return Vec::new();
    }
    let mut seen = std::collections::HashSet::new();
    names.retain(|name| name != "default" && name != "__esModule" && seen.insert(name.clone()));
    names
}

fn esm_package_source(fs: &dyn Fs, path: &Path, span: Span) -> Result<bool> {
    for directory in path.parent().into_iter().flat_map(Path::ancestors) {
        let manifest_path = directory.join("package.json");
        if !fs.is_file(&manifest_path) {
            continue;
        }
        let source = fs
            .read_to_string(&manifest_path)
            .map_err(|error| commonjs_error(span, &format!("can't read {}: {error}", manifest_path.display())))?;
        let manifest: serde_json::Value = serde_json::from_str(&source)
            .map_err(|error| commonjs_error(span, &format!("invalid {}: {error}", manifest_path.display())))?;
        let module_target = manifest
            .get("module")
            .and_then(|value| value.as_str())
            .and_then(|target| fs.canonicalize(&directory.join(target)).ok());
        return Ok(manifest.get("type").and_then(|value| value.as_str()) == Some("module")
            || module_target.as_deref() == Some(path));
    }
    Ok(false)
}

/// A `.cjs` source, or a `.js` source with no ESM syntax outside an ESM package, is CommonJS.
/// Its body is kept as written: the evaluator supplies the module wrapper bindings and runs each
/// static `require` at its call, as Node does. This checks that nothing needs the wrapper at
/// request time and collects the `require` specifiers to load.
fn commonjs_module(fs: &dyn Fs, path: &Path, body: &[Stmt]) -> Result<Option<CommonJs>> {
    let has_esm = body.iter().any(|statement| {
        matches!(
            statement,
            Stmt::Import { .. }
                | Stmt::ExportNames { .. }
                | Stmt::ExportAll { .. }
                | Stmt::Exported(_)
                | Stmt::ExportDefault(_)
        )
    });
    let first_export = body.iter().find_map(|statement| match statement {
        Stmt::Expr(Expr {
            kind: ExprKind::Assign { target, .. },
            span,
        }) if is_module_exports(target) => Some(*span),
        _ => None,
    });
    let extension = path.extension().and_then(|extension| extension.to_str());
    let esm_package = extension == Some("js")
        && (first_export.is_some() || !has_esm)
        && esm_package_source(fs, path, first_export.unwrap_or(Span::NONE))?;
    if let Some(span) = first_export {
        if !matches!(extension, Some("js" | "cjs")) {
            return Err(commonjs_error(
                span,
                "module.exports is only supported in .js or .cjs sources",
            ));
        }
        if esm_package {
            return Err(commonjs_error(
                span,
                "module.exports is unavailable in an ESM package source",
            ));
        }
        if has_esm {
            return Err(commonjs_error(span, "CommonJS and ESM declarations cannot be mixed"));
        }
    }
    if has_esm || esm_package || !matches!(extension, Some("js" | "cjs")) {
        return Ok(None);
    }
    let requires = std::cell::RefCell::new(Vec::new());
    CommonJsScope {
        arguments_bound: false,
        in_function: false,
        shadowed: WrapperNames::default(),
        requires: &requires,
    }
    .block(body)?;
    Ok(Some(CommonJs {
        names: commonjs_names(body),
        requires: requires.into_inner(),
    }))
}

/// The CommonJS wrapper parameters a nested function can rebind.
#[derive(Clone, Copy, Default)]
struct WrapperNames {
    module: bool,
    exports: bool,
    require: bool,
}

impl WrapperNames {
    fn contains(self, name: &str) -> bool {
        match name {
            "module" => self.module,
            "exports" => self.exports,
            "require" => self.require,
            _ => false,
        }
    }

    fn with_parameters(mut self, function: &Func) -> Self {
        for parameter in &function.params {
            let mut names = Vec::new();
            parameter.pat.bindings(&mut names);
            for (name, _) in names {
                match name {
                    "module" => self.module = true,
                    "exports" => self.exports = true,
                    "require" => self.require = true,
                    _ => {}
                }
            }
        }
        self
    }
}

fn validate_commonjs_name(name: &str, span: Span) -> Result<()> {
    if matches!(name, "module" | "exports" | "require" | "__filename" | "__dirname") {
        return Err(commonjs_error(
            span,
            &format!("Node wrapper name `{name}` can't be declared"),
        ));
    }
    Ok(())
}

fn binds_arguments(pattern: &Pat) -> bool {
    let mut names = Vec::new();
    pattern.bindings(&mut names);
    names.iter().any(|(name, _)| *name == "arguments")
}

fn declares_lexical_arguments(statement: &Stmt) -> bool {
    match statement {
        Stmt::Decl { kind, pat, .. } => *kind != DeclKind::Var && binds_arguments(pat),
        Stmt::Func(function) => function.name.as_deref() == Some("arguments"),
        _ => false,
    }
}

/// Sloppy CommonJS `arguments` can alias parameters. Until strictness is represented in IR, only
/// explicit lexical/parameter bindings named `arguments` are accepted in static CommonJS sources.
#[derive(Clone, Copy)]
struct CommonJsScope<'a> {
    arguments_bound: bool,
    /// Inside a function body, which runs in PHP at request time.
    in_function: bool,
    /// Node wrapper names a function parameter rebinds, such as TypeScript's
    /// `__exportStar = function (m, exports) { … }`. Inside that function the name is an
    /// ordinary local, so the wrapper rules don't apply to it.
    shadowed: WrapperNames,
    requires: &'a std::cell::RefCell<Vec<(String, Span)>>,
}

impl CommonJsScope<'_> {
    fn block(self, body: &[Stmt]) -> Result<()> {
        let scope = Self {
            arguments_bound: self.arguments_bound || body.iter().any(declares_lexical_arguments),
            ..self
        };
        for statement in body {
            scope.statement(statement)?;
        }
        Ok(())
    }

    fn pattern(self, pattern: &Pat, parameter: bool) -> Result<()> {
        // Any binding in a parameter can shadow these wrapper names, including a rest binding.
        let validate = |name: &str, span| {
            if parameter && matches!(name, "module" | "exports" | "require") {
                Ok(())
            } else {
                validate_commonjs_name(name, span)
            }
        };
        match pattern {
            Pat::Id(name, span) => validate(name, *span),
            Pat::Obj { props, rest, .. } => {
                for (_, pattern) in props {
                    self.pattern(pattern, parameter)?;
                }
                if let Some((name, span)) = rest {
                    validate(name, *span)?;
                }
                Ok(())
            }
            Pat::Arr { elems, rest, .. } => {
                for pattern in elems.iter().flatten() {
                    self.pattern(pattern, parameter)?;
                }
                if let Some((name, span)) = rest {
                    validate(name, *span)?;
                }
                Ok(())
            }
            Pat::Default(pattern, value) => {
                self.pattern(pattern, parameter)?;
                self.expression(value)
            }
        }
    }

    fn function(self, function: &Func) -> Result<()> {
        if let Some(name) = &function.name {
            validate_commonjs_name(name, function.span)?;
        }
        let scope = Self {
            arguments_bound: (function.is_arrow && self.arguments_bound)
                || function.params.iter().any(|parameter| binds_arguments(&parameter.pat)),
            in_function: true,
            shadowed: self.shadowed.with_parameters(function),
            ..self
        };
        for parameter in &function.params {
            scope.pattern(&parameter.pat, true)?;
            if let Some(value) = &parameter.default {
                scope.expression(value)?;
            }
        }
        match &function.body {
            FnBody::Expr(expression) => scope.expression(expression),
            FnBody::Block(body) => scope.block(body),
        }
    }

    fn statement(self, statement: &Stmt) -> Result<()> {
        match statement {
            Stmt::Decl { pat, init, .. } => {
                self.pattern(pat, false)?;
                if let Some(value) = init {
                    self.expression(value)?;
                }
            }
            Stmt::Func(function) => self.function(function)?,
            Stmt::Expr(expression) | Stmt::Throw(expression) | Stmt::ExportDefault(expression) => {
                self.expression(expression)?
            }
            Stmt::Return(expression, _) => {
                if let Some(expression) = expression {
                    self.expression(expression)?;
                }
            }
            Stmt::If(test, yes, no) => {
                self.expression(test)?;
                self.block(yes)?;
                if let Some(no) = no {
                    self.block(no)?;
                }
            }
            Stmt::For {
                init,
                test,
                update,
                body,
                ..
            } => {
                let scope = Self {
                    arguments_bound: self.arguments_bound || init.as_deref().is_some_and(declares_lexical_arguments),
                    ..self
                };
                if let Some(init) = init {
                    scope.statement(init)?;
                }
                for expression in test.iter().chain(update) {
                    scope.expression(expression)?;
                }
                scope.block(body)?;
            }
            Stmt::ForOf {
                kind, pat, iter, body, ..
            } => {
                let scope = Self {
                    arguments_bound: self.arguments_bound || (*kind != DeclKind::Var && binds_arguments(pat)),
                    ..self
                };
                scope.pattern(pat, false)?;
                scope.expression(iter)?;
                scope.block(body)?;
            }
            Stmt::ForIn {
                kind,
                target,
                iter,
                body,
                ..
            } => {
                let scope = Self {
                    arguments_bound: self.arguments_bound
                        || (matches!(kind, Some(DeclKind::Let | DeclKind::Const))
                            && matches!(&target.kind, ExprKind::Ident(name) if name == "arguments")),
                    ..self
                };
                scope.expression(target)?;
                scope.expression(iter)?;
                scope.block(body)?;
            }
            Stmt::While(test, body) | Stmt::DoWhile(body, test) => {
                self.expression(test)?;
                self.block(body)?;
            }
            Stmt::Labeled(_, body, _) => self.block(std::slice::from_ref(body))?,
            Stmt::Try {
                block,
                param,
                handler,
                finalizer,
            } => {
                self.block(block)?;
                if let Some((name, span)) = param {
                    validate_commonjs_name(name, *span)?;
                }
                if let Some(handler) = handler {
                    Self {
                        arguments_bound: self.arguments_bound
                            || param.as_ref().is_some_and(|(name, _)| name == "arguments"),
                        ..self
                    }
                    .block(handler)?;
                }
                if let Some(finalizer) = finalizer {
                    self.block(finalizer)?;
                }
            }
            Stmt::Switch { disc, cases, .. } => {
                self.expression(disc)?;
                let scope = Self {
                    arguments_bound: self.arguments_bound
                        || cases
                            .iter()
                            .any(|(_, body)| body.iter().any(declares_lexical_arguments)),
                    ..self
                };
                for (test, body) in cases {
                    if let Some(test) = test {
                        scope.expression(test)?;
                    }
                    scope.block(body)?;
                }
            }
            Stmt::Block(body) => self.block(body)?,
            Stmt::Exported(statement) => self.statement(statement)?,
            Stmt::Import { .. }
            | Stmt::ExportNames { .. }
            | Stmt::ExportAll { .. }
            | Stmt::TypeAlias { .. }
            | Stmt::Break(..)
            | Stmt::Continue(..) => {}
        }
        Ok(())
    }

    fn expression(self, expression: &Expr) -> Result<()> {
        match &expression.kind {
            ExprKind::Ident(name) if self.shadowed.contains(name) => {}
            ExprKind::Ident(name) => {
                match name.as_str() {
                    // `module.exports` is matched by its member expression below.
                    "module" => {
                        return Err(commonjs_error(
                            expression.span,
                            "`module` is only available as `module.exports`",
                        ));
                    }
                    "exports" => {}
                    "require" => {
                        return Err(commonjs_error(
                            expression.span,
                            "`require` must be called with one string literal",
                        ));
                    }
                    "__filename" | "__dirname" => {
                        return Err(commonjs_error(
                            expression.span,
                            &format!("Node wrapper name `{name}` is unavailable"),
                        ));
                    }
                    _ => {}
                }
                if name == "arguments" && !self.arguments_bound {
                    return Err(commonjs_error(
                        expression.span,
                        "implicit arguments can alias parameters in CommonJS; only explicit bindings named arguments are supported",
                    ));
                }
            }
            ExprKind::Member { obj, .. } if is_ident(obj, "module") && !self.shadowed.module => {
                if !is_module_exports(expression) {
                    return Err(commonjs_error(
                        expression.span,
                        "`module` is only available as `module.exports`",
                    ));
                }
            }
            ExprKind::Call { callee, args, .. } if is_ident(callee, "require") && !self.shadowed.require => {
                let [
                    ArrEl::Item(Expr {
                        kind: ExprKind::Str(spec),
                        ..
                    }),
                ] = args.as_slice()
                else {
                    return Err(commonjs_error(
                        expression.span,
                        "dynamic require() is unavailable; require one string literal",
                    ));
                };
                if self.in_function {
                    return Err(commonjs_error(
                        expression.span,
                        "require() inside a function would load at request time; move it to the top level",
                    ));
                }
                self.requires.borrow_mut().push((spec.clone(), expression.span));
            }
            ExprKind::Assign { target, .. } | ExprKind::Update { target, .. }
                if wrapper_root(target).is_some_and(|root| !self.shadowed.contains(root)) =>
            {
                let root = wrapper_root(target).expect("matched above");
                if self.in_function {
                    return Err(commonjs_error(
                        expression.span,
                        &format!(
                            "writing to `{root}` inside a function would change a build-time value at request time"
                        ),
                    ));
                }
                if is_ident(target, root) {
                    return Err(commonjs_error(
                        expression.span,
                        &format!("`{root}` can't be reassigned; assign `module.exports` instead"),
                    ));
                }
                self.expression(target)?;
                if let ExprKind::Assign { value, .. } = &expression.kind {
                    self.expression(value)?;
                }
            }
            ExprKind::Func(function) => self.function(function)?,
            ExprKind::Class(class) => {
                validate_commonjs_name(&class.name, class.span)?;
                if let Some(base) = &class.base {
                    validate_commonjs_name(base, class.span)?;
                }
                for field in &class.fields {
                    if let ClassFieldKey::Symbol(key) = &field.key {
                        self.expression(key)?;
                    }
                    if let Some(value) = &field.init {
                        self.expression(value)?;
                    }
                }
                for (_, _, method) in &class.methods {
                    self.function(method)?;
                }
                if let Some(constructor) = &class.constructor {
                    self.function(constructor)?;
                }
                for accessor in &class.accessors {
                    self.function(&accessor.func)?;
                }
                for method in &class.symbol_methods {
                    self.expression(&method.key)?;
                    self.function(&method.func)?;
                }
            }
            ExprKind::Array(items) => {
                for ArrEl::Item(value) | ArrEl::Spread(value) in items {
                    self.expression(value)?;
                }
            }
            ExprKind::Object(properties) => {
                for property in properties {
                    match property {
                        Prop::KV(key, value) => {
                            if let PropKey::Computed(key) = key {
                                self.expression(key)?;
                            }
                            self.expression(value)?;
                        }
                        Prop::Spread(value) => self.expression(value)?,
                        Prop::NullPrototype => {}
                    }
                }
            }
            ExprKind::Template(_, expressions) | ExprKind::Sequence(expressions) => {
                for expression in expressions {
                    self.expression(expression)?;
                }
            }
            ExprKind::Unary(_, value)
            | ExprKind::Delete(value)
            | ExprKind::IsNullish(value, _)
            | ExprKind::Update { target: value, .. }
            | ExprKind::Member { obj: value, .. }
            | ExprKind::Chain(value)
            | ExprKind::Await(value)
            | ExprKind::Yield { arg: Some(value), .. }
            | ExprKind::As(value, _)
            | ExprKind::NonNull(value) => self.expression(value)?,
            ExprKind::Yield { arg: None, .. } => {}
            ExprKind::Jsx(jsx) => {
                for value in jsx.exprs() {
                    self.expression(value)?;
                }
            }
            ExprKind::Instanceof(left, right)
            | ExprKind::In(left, right)
            | ExprKind::Binary(_, left, right)
            | ExprKind::Logical(_, left, right)
            | ExprKind::Assign {
                target: left,
                value: right,
                ..
            }
            | ExprKind::Index {
                obj: left,
                index: right,
                ..
            } => {
                self.expression(left)?;
                self.expression(right)?;
            }
            ExprKind::Cond(test, yes, no) => {
                for expression in [test, yes, no] {
                    self.expression(expression)?;
                }
            }
            ExprKind::AssignPattern(pattern, value) => {
                for expression in pattern.exprs() {
                    self.expression(expression)?;
                }
                self.expression(value)?;
            }
            ExprKind::Call { callee, args, .. } | ExprKind::New { callee, args, .. } => {
                self.expression(callee)?;
                for ArrEl::Item(value) | ArrEl::Spread(value) in args {
                    self.expression(value)?;
                }
            }
            ExprKind::Num(_)
            | ExprKind::Str(_)
            | ExprKind::Bool(_)
            | ExprKind::Null
            | ExprKind::Undefined
            | ExprKind::Regex { .. }
            | ExprKind::BigInt(_)
            | ExprKind::TemplateStrings { .. } => {}
        }
        Ok(())
    }
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum Conditions {
    /// `import`, then `default`; a `module` entry is used before `main`.
    Import,
    /// `require`, then `default`; `module` entries are ignored, as Node does.
    Require,
}

fn resolve(fs: &dyn Fs, from: &Path, spec: &str, span: Span) -> Result<PathBuf> {
    resolve_with(fs, from, spec, span, Conditions::Import)
}

/// `require("<spec>")` from a CommonJS source. The target must be CommonJS too: `require(esm)`
/// returns a namespace object, which SpacePress doesn't model.
fn resolve_require(fs: &dyn Fs, from: &Path, spec: &str, span: Span) -> Result<PathBuf> {
    let target = resolve_with(fs, from, spec, span, Conditions::Require)?;
    let extension = target.extension().and_then(|extension| extension.to_str());
    let esm = match extension {
        Some("cjs") => false,
        Some("js") => esm_package_source(fs, &target, span)?,
        _ => true,
    };
    if esm {
        return Err(commonjs_error(
            span,
            &format!("require(\"{spec}\") resolves to an ES module; import it from an ES module instead"),
        ));
    }
    Ok(target)
}

fn resolve_with(fs: &dyn Fs, from: &Path, spec: &str, span: Span, conditions: Conditions) -> Result<PathBuf> {
    if !spec.starts_with('.') && !fs.allow_packages() {
        return Err(
            Diag::new(span, format!("npm import {spec:?} needs local source capture"))
                .code(diag::Code::SourceNeedsLocalCapture)
                .help("publish this project from the Spacefast CLI to capture installed npm sources"),
        );
    }
    if !spec.starts_with("./") && !spec.starts_with("../") {
        return resolve_package(fs, from, spec, span, conditions);
    }
    let base = from.parent().expect("file has a directory").join(spec);
    resolve_source(fs, &base, spec, span)
}

fn resolve_source(fs: &dyn Fs, base: &Path, spec: &str, span: Span) -> Result<PathBuf> {
    // An explicit asset never names same-stem TypeScript (shop.css beside shop.ts).
    if crate::assets::kind(base).is_some() {
        if !fs.is_file(base) {
            return Err(Diag::new(span, format!("can't find \"{spec}\"")));
        }
        return fs.canonicalize(base).map_err(|e| Diag::new(span, e.to_string()));
    }
    // `./util.js` conventionally names `./util.ts` in TypeScript ESM.
    let mut candidates = Vec::new();
    if matches!(base.extension().and_then(|e| e.to_str()), Some("js" | "mjs")) {
        candidates.push(base.with_extension("ts"));
        candidates.push(base.with_extension("mts"));
    }
    // `./Button.js` (or a name with no extension) is `Button.ts`, `Button.tsx`, ...: the last
    // extension is replaced, as before. A dotted name whose last part is no script extension
    // (`./Counter.view`) is also tried with one added, as TypeScript and bundlers resolve it:
    // `Counter.view.tsx`, never `Counter.tsx` unless that is all there is.
    let appended = |extension: &str| {
        let mut path = base.as_os_str().to_owned();
        path.push(".");
        path.push(extension);
        PathBuf::from(path)
    };
    let dotted = base
        .extension()
        .and_then(|e| e.to_str())
        .is_some_and(|e| !matches!(e, "ts" | "tsx" | "mts" | "mjs" | "js" | "jsx" | "cjs"));
    candidates.push(base.to_path_buf());
    if dotted {
        candidates.extend(["ts", "tsx", "mts", "mjs", "js", "cjs"].map(appended));
    }
    candidates.extend([
        base.with_extension("ts"),
        base.with_extension("tsx"),
        base.with_extension("mts"),
        base.with_extension("mjs"),
        base.with_extension("js"),
        base.with_extension("cjs"),
        base.join("index.ts"),
        base.join("index.tsx"),
        base.join("index.mts"),
        base.join("index.mjs"),
        base.join("index.js"),
        base.join("index.cjs"),
    ]);
    for c in candidates {
        if fs.is_file(&c)
            && !c.to_string_lossy().ends_with(".d.ts")
            && matches!(
                c.extension().and_then(|e| e.to_str()),
                Some("ts" | "tsx" | "mts" | "js" | "mjs" | "cjs")
            )
        {
            return fs.canonicalize(&c).map_err(|e| Diag::new(span, e.to_string()));
        }
    }
    if fs.is_file(base) {
        return Err(Diag::new(
            span,
            format!("can't import \"{spec}\": expected TypeScript or JavaScript source"),
        )
        .help(format!(
            "components and pages import {}; other files belong in public/ at their root URL",
            crate::assets::EXTENSIONS.join(", ")
        )));
    }
    Err(Diag::new(span, format!("can't find \"{spec}\"")))
}

fn package_error(spec: &str, span: Span, reason: &str) -> Diag {
    Diag::new(span, format!("can't import \"{spec}\": {reason}"))
        .code(diag::Code::NpmImport)
        .help(if spec.starts_with("node:") {
            "handlers run in PHP: use a supported Node built-in or an installed JavaScript package"
        } else {
            "install a source package locally; its TypeScript, ESM, or static CommonJS source must fit SpacePress's PHP compiler subset"
        })
}

fn resolve_package(fs: &dyn Fs, from: &Path, spec: &str, span: Span, conditions: Conditions) -> Result<PathBuf> {
    let parts: Vec<_> = spec.split('/').collect();
    let count = if spec.starts_with('@') { 2 } else { 1 };
    if parts.len() < count
        || parts.iter().any(|p| p.is_empty() || *p == "." || *p == "..")
        || spec.contains([':', '\\', '%', '#', '?', '*'])
        || (spec.starts_with('@') && parts[0].len() == 1)
    {
        return Err(package_error(
            spec,
            span,
            if spec.starts_with("node:") {
                "this Node built-in is unavailable in SpacePress"
            } else {
                "unsupported package specifier (package aliases are unavailable)"
            },
        ));
    }
    let name = parts[..count].join("/");
    let subpath = if parts.len() == count {
        ".".to_string()
    } else {
        format!("./{}", parts[count..].join("/"))
    };
    let package = from
        .parent()
        .into_iter()
        .flat_map(Path::ancestors)
        .filter(|dir| dir.file_name().is_none_or(|name| name != "node_modules"))
        .map(|dir| dir.join("node_modules").join(&name))
        .find(|dir| fs.is_file(&dir.join("package.json")))
        .ok_or_else(|| package_error(spec, span, "package is not installed in node_modules"))?;
    let source = fs
        .read_to_string(&package.join("package.json"))
        .map_err(|e| package_error(spec, span, &format!("can't read package.json: {e}")))?;
    let manifest: serde_json::Value =
        serde_json::from_str(&source).map_err(|e| package_error(spec, span, &format!("invalid package.json: {e}")))?;
    let module_entry = manifest
        .get("module")
        .and_then(|value| value.as_str())
        .filter(|_| conditions == Conditions::Import);
    // Without an export map, `require("pkg/sub")` probes like Node's CommonJS resolver.
    let legacy_main = manifest.get("exports").is_none()
        && ((subpath == "." && module_entry.is_none()) || conditions == Conditions::Require);
    let target =
        if let Some(exports) = manifest.get("exports") {
            let entry = if exports
                .as_object()
                .is_some_and(|map| map.keys().any(|key| key.starts_with('.')))
            {
                exports.get(&subpath)
            } else if subpath == "." {
                Some(exports)
            } else {
                None
            };
            let target = entry.and_then(|entry| package_export(entry, conditions)).ok_or_else(|| {
            package_error(
                spec,
                span,
                match conditions {
                    Conditions::Import => {
                        "no exact import/default source export (patterns and require-only exports are unsupported)"
                    }
                    Conditions::Require => "no exact require/default source export (patterns are unsupported)",
                },
            )
        })?;
            if !target.starts_with("./") {
                return Err(package_error(spec, span, "package export targets must start with ./"));
            }
            target.to_string()
        } else if subpath != "." {
            subpath
        } else if let Some(module) = module_entry {
            module.to_string()
        } else {
            manifest
                .get("main")
                .and_then(|v| v.as_str())
                .unwrap_or("./index.js")
                .to_string()
        };
    if target.starts_with('/')
        || target.contains(['\\', '%', '#', '?', '*'])
        || target.split('/').any(|part| part == ".." || part == "node_modules")
    {
        return Err(package_error(
            spec,
            span,
            "package source target must stay inside its package",
        ));
    }
    let path = package.join(&target);
    // Node's legacy `main` field, and CommonJS subpaths of a package without an export map, can
    // omit .js or name a directory. Explicit exports and source `module` targets stay exact; no
    // probing may bypass an export map's selected target.
    let path = if legacy_main && !fs.is_file(&path) {
        let mut with_js = path.clone().into_os_string();
        with_js.push(".js");
        [PathBuf::from(with_js), path.join("index.js")]
            .into_iter()
            .find(|candidate| fs.is_file(candidate))
            .unwrap_or(path)
    } else {
        path
    };
    // A stylesheet or file a package exports (`import "@acme/ui/styles.css"`) loads as an asset.
    if crate::assets::kind(&path).is_some() && fs.is_file(&path) && conditions == Conditions::Import {
        let resolved = fs
            .canonicalize(&path)
            .map_err(|e| package_error(spec, span, &e.to_string()))?;
        let package = fs
            .canonicalize(&package)
            .map_err(|e| package_error(spec, span, &e.to_string()))?;
        if !resolved.starts_with(package) {
            return Err(package_error(spec, span, "package source target escapes its package"));
        }
        return Ok(resolved);
    }
    if !fs.is_file(&path)
        || target.ends_with(".d.ts")
        || target.ends_with(".d.mts")
        || !matches!(
            path.extension().and_then(|extension| extension.to_str()),
            Some("ts" | "tsx" | "mts" | "js" | "mjs" | "cjs")
        )
    {
        return Err(package_error(
            spec,
            span,
            "expected TypeScript or JavaScript source at the exact package target",
        ));
    }
    let resolved = fs
        .canonicalize(&path)
        .map_err(|e| package_error(spec, span, &e.to_string()))?;
    let package = fs
        .canonicalize(&package)
        .map_err(|e| package_error(spec, span, &e.to_string()))?;
    if !resolved.starts_with(package) {
        return Err(package_error(spec, span, "package source target escapes its package"));
    }
    Ok(resolved)
}

fn package_export(value: &serde_json::Value, conditions: Conditions) -> Option<&str> {
    if let Some(target) = value.as_str() {
        return Some(target);
    }
    let wanted = match conditions {
        Conditions::Import => "import",
        Conditions::Require => "require",
    };
    let (_, target) = value
        .as_object()?
        .iter()
        .find(|(condition, _)| *condition == wanted || *condition == "default")?;
    package_export(target, conditions)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn memory(files: &[(&str, &str)]) -> crate::wasm::Memory {
        crate::wasm::Memory::new(
            files
                .iter()
                .map(|(path, source)| (PathBuf::from(path), source.to_string()))
                .collect(),
        )
    }

    /// A specifier's last extension names the source TypeScript compiles (`./Button.js` is
    /// `Button.tsx`, `./Button.view.js` is `Button.view.ts`), and a dotted name with no script
    /// extension gets one added (`./Counter.view` is `Counter.view.tsx`).
    #[test]
    fn specifiers_resolve_by_replacing_or_adding_the_extension() {
        let fs = memory(&[
            ("/p/sp/app/page.tsx", ""),
            ("/p/sp/components/Button.tsx", ""),
            ("/p/sp/components/Card.view.ts", ""),
            ("/p/sp/components/Counter.view.tsx", ""),
            ("/p/sp/components/Counter.ts", ""),
            ("/p/sp/components/Counter.tsx", ""),
            ("/p/sp/lib/util.ts", ""),
            ("/p/sp/lib/data.mts", ""),
            ("/p/sp/lib/plain.js", ""),
        ]);
        let from = Path::new("/p/sp/app/page.tsx");
        let resolved = |spec: &str| {
            resolve(&fs, from, spec, Span::NONE)
                .map(|p| p.to_string_lossy().into_owned())
                .map_err(|d| d.message)
        };
        for (spec, want) in [
            ("../components/Button.js", "/p/sp/components/Button.tsx"),
            ("../components/Button.jsx", "/p/sp/components/Button.tsx"),
            ("../components/Button", "/p/sp/components/Button.tsx"),
            ("../components/Card.view.js", "/p/sp/components/Card.view.ts"),
            ("../components/Card.view", "/p/sp/components/Card.view.ts"),
            ("../components/Counter.view", "/p/sp/components/Counter.view.tsx"),
            ("../components/Counter.view.js", "/p/sp/components/Counter.view.tsx"),
            ("../lib/util.js", "/p/sp/lib/util.ts"),
            ("../lib/data.mjs", "/p/sp/lib/data.mts"),
            ("../lib/plain.js", "/p/sp/lib/plain.js"),
        ] {
            assert_eq!(resolved(spec).as_deref(), Ok(want), "{spec}");
        }
        assert!(resolved("../components/Missing.view").is_err());
    }

    /// `app_files` loads every module under `sp/` but the reserved folders, declaration files and
    /// colocated tests, which the test runner owns (they import `vitest` and the like).
    #[test]
    fn app_modules_are_every_ts_file_under_sp_but_reserved_ones() {
        let fs = memory(&[
            ("/p/spacepress.config.ts", ""),
            ("/p/sp/index.ts", ""),
            ("/p/sp/server/likes.ts", ""),
            ("/p/sp/lib/fields.ts", ""),
            ("/p/sp/lib/fields.test.ts", "import { test } from 'vitest';"),
            ("/p/sp/lib/fields.spec.ts", "import { test } from 'vitest';"),
            ("/p/sp/types.d.ts", ""),
            ("/p/sp/notes.md", ""),
            ("/p/sp/app/page.ts", ""),
            ("/p/sp/components/card.ts", ""),
            ("/p/sp/wp-hooks/init.ts", ""),
            ("/p/sp/content/post.ts", ""),
            ("/p/sp/public/app.ts", ""),
            ("/p/sp/_generated/db.ts", ""),
            ("/p/sp/dist/x.ts", ""),
            ("/p/sp/node_modules/pkg/index.ts", ""),
            // Only top-level folder names are reserved: a nested `app/` is ordinary.
            ("/p/sp/server/app/route.ts", ""),
        ]);
        let found: Vec<String> = app_files(&fs, Path::new("/p/sp"))
            .unwrap()
            .into_iter()
            .map(|p| p.to_string_lossy().into_owned())
            .collect();
        assert_eq!(
            found,
            [
                "/p/sp/index.ts",
                "/p/sp/lib/fields.ts",
                "/p/sp/server/app/route.ts",
                "/p/sp/server/likes.ts"
            ]
        );
        // A project with a colocated test still loads.
        let ok = load_from(
            Rc::new(memory(&[
                ("/p/spacepress.config.ts", "export default {};"),
                ("/p/sp/lib/fields.ts", "export const a = 1;"),
                (
                    "/p/sp/lib/fields.test.ts",
                    "import { test } from 'vitest'; test('a', () => {});",
                ),
            ])),
            Path::new("/p/spacepress.config.ts"),
        );
        assert!(ok.is_ok(), "{:?}", ok.err());
    }

    /// App code loads only from `sp/` (`F1210`); installed packages keep their own relative imports.
    #[test]
    fn app_imports_stay_inside_the_sp_root() {
        let load = |files: &[(&str, &str)]| load_from(Rc::new(memory(files)), Path::new("/p/spacepress.config.ts"));
        let refused = |files: &[(&str, &str)]| {
            let diagnostics = load(files).err().expect("refused");
            assert!(
                diagnostics.iter().all(|d| d.code == diag::Code::ImportFence),
                "{diagnostics:?}"
            );
            diagnostics.iter().map(|d| d.message.clone()).collect::<Vec<_>>()
        };
        // Inside sp/, from the config and between app modules, including type-only imports.
        let ok = load(&[
            (
                "/p/spacepress.config.ts",
                "import { a } from './sp/a'; import type { T } from './sp/types'; export default a;",
            ),
            ("/p/sp/a.ts", "import { b } from './server/b'; export const a = b;"),
            ("/p/sp/server/b.ts", "import { c } from '../c.ts'; export const b = c;"),
            ("/p/sp/c.ts", "export const c = 1;"),
            ("/p/sp/types.ts", "export type T = number;"),
            (
                "/p/node_modules/pkg/package.json",
                r#"{"type":"module","exports":"./src/index.js"}"#,
            ),
            ("/p/node_modules/pkg/src/index.js", "export { x } from '../lib/x.js';"),
            ("/p/node_modules/pkg/lib/x.js", "export const x = 2;"),
        ]);
        assert!(ok.is_ok(), "{:?}", ok.err());
        // An installed package's own relative imports leave sp/ freely.
        let ok = load(&[
            ("/p/spacepress.config.ts", "import { x } from 'pkg'; export default x;"),
            (
                "/p/node_modules/pkg/package.json",
                r#"{"type":"module","exports":"./src/index.js"}"#,
            ),
            ("/p/node_modules/pkg/src/index.js", "export { x } from '../lib/x.js';"),
            ("/p/node_modules/pkg/lib/x.js", "export const x = 2;"),
        ]);
        assert!(ok.is_ok(), "{:?}", ok.err());
        // A package hoisted above the project (a workspace's node_modules in a parent directory)
        // keeps its own relative imports too.
        let hoisted = load_from(
            Rc::new(memory(&[
                (
                    "/w/app/spacepress.config.ts",
                    "import { x } from 'pkg'; export default x;",
                ),
                (
                    "/w/node_modules/pkg/package.json",
                    r#"{"type":"module","exports":"./src/index.js"}"#,
                ),
                ("/w/node_modules/pkg/src/index.js", "export { x } from '../lib/x.js';"),
                ("/w/node_modules/pkg/lib/x.js", "export const x = 2;"),
            ])),
            Path::new("/w/app/spacepress.config.ts"),
        );
        assert!(hoisted.is_ok(), "{:?}", hoisted.err());
        // Outside the root, only node_modules marks a package: a module the hoisted package reached
        // in a plain directory (a linked package's real files) is fenced like app code.
        let linked = load_from(
            Rc::new(memory(&[
                (
                    "/w/app/spacepress.config.ts",
                    "import { x } from 'pkg'; export default x;",
                ),
                (
                    "/w/node_modules/pkg/package.json",
                    r#"{"type":"module","exports":"./src/index.js"}"#,
                ),
                (
                    "/w/node_modules/pkg/src/index.js",
                    "export { x } from '../../../shared/s.js';",
                ),
                ("/w/shared/s.js", "export { x } from './t.js';"),
                ("/w/shared/t.js", "export const x = 2;"),
            ])),
            Path::new("/w/app/spacepress.config.ts"),
        )
        .err()
        .expect("refused");
        assert_eq!(
            linked
                .iter()
                .map(|d| (d.code, d.message.as_str(), d.help.as_deref()))
                .collect::<Vec<_>>(),
            [(
                diag::Code::ImportFence,
                "/w/shared/s.js imports \"./t.js\" (/w/shared/t.js), which is outside sp/",
                Some(
                    "SpacePress loads app code only from sp/: move /w/shared/t.js to sp/ and import it from there, or install it as an npm package"
                ),
            )]
        );
        // App code that imports past the project root is still refused: only the importer's
        // location decides, and app code sits under the root.
        let escaped = load_from(
            Rc::new(memory(&[
                (
                    "/w/app/spacepress.config.ts",
                    "import { a } from './sp/a'; export default a;",
                ),
                (
                    "/w/app/sp/a.ts",
                    "import { o } from '../../outside'; export const a = o;",
                ),
                ("/w/outside.ts", "export const o = 1;"),
            ])),
            Path::new("/w/app/spacepress.config.ts"),
        )
        .err()
        .expect("refused");
        assert!(escaped.iter().any(|d| d.code == diag::Code::ImportFence), "{escaped:?}");
        // A project that itself lives under a node_modules directory is still fenced: only
        // node_modules below the project root marks a package.
        let nested = |files: &[(&str, &str)]| {
            load_from(
                Rc::new(memory(files)),
                Path::new("/w/node_modules/app/spacepress.config.ts"),
            )
        };
        let diagnostics = nested(&[
            (
                "/w/node_modules/app/spacepress.config.ts",
                "import { a } from './lib/a'; export default a;",
            ),
            ("/w/node_modules/app/lib/a.ts", "export const a = 1;"),
        ])
        .err()
        .expect("refused");
        assert_eq!(
            diagnostics
                .iter()
                .map(|d| (d.code, d.message.as_str()))
                .collect::<Vec<_>>(),
            [(
                diag::Code::ImportFence,
                "spacepress.config.ts imports \"./lib/a\" (lib/a.ts), which is outside sp/"
            )]
        );
        assert!(
            nested(&[
                (
                    "/w/node_modules/app/spacepress.config.ts",
                    "import { x } from 'pkg'; export default x;"
                ),
                (
                    "/w/node_modules/app/node_modules/pkg/package.json",
                    r#"{"type":"module","exports":"./src/index.js"}"#
                ),
                (
                    "/w/node_modules/app/node_modules/pkg/src/index.js",
                    "export { x } from '../lib/x.js';"
                ),
                ("/w/node_modules/app/node_modules/pkg/lib/x.js", "export const x = 2;"),
            ])
            .is_ok()
        );
        // Out of the config, out of a first/ module, and into a sibling named like the root.
        assert_eq!(
            refused(&[
                (
                    "/p/spacepress.config.ts",
                    "import { a } from './lib/a'; import type { T } from './types'; export default a;"
                ),
                ("/p/lib/a.ts", "export const a = 1;"),
                ("/p/types.ts", "export type T = number;"),
            ]),
            [
                "spacepress.config.ts imports \"./lib/a\" (lib/a.ts), which is outside sp/",
                "spacepress.config.ts imports \"./types\" (types.ts), which is outside sp/",
            ]
        );
        assert_eq!(
            refused(&[
                (
                    "/p/spacepress.config.ts",
                    "import { a } from './sp/a'; export default a;"
                ),
                (
                    "/p/sp/a.ts",
                    "import { b } from '../spacepress-lib/b'; export const a = b;"
                ),
                ("/p/spacepress-lib/b.ts", "export const b = 1;"),
            ]),
            ["sp/a.ts imports \"../spacepress-lib/b\" (spacepress-lib/b.ts), which is outside sp/"]
        );
    }

    #[test]
    fn installed_sources_follow_nearest_packages_exact_exports_and_relative_ts_imports() {
        let fs = memory(&[
            (
                "/p/spacepress.config.ts",
                "import { value } from '@demo/helpers'; import { other } from '@demo/helpers/extra';",
            ),
            (
                "/p/node_modules/@demo/helpers/package.json",
                r#"{"exports":{".":{"types":"./absent.d.ts","import":{"import":"./src/index.ts","default":"./absent.ts"}},"./extra":"./src/extra.mjs"}}"#,
            ),
            (
                "/p/node_modules/@demo/helpers/src/index.ts",
                "export { value } from './value.js'; import { value as dependency } from 'shared';",
            ),
            ("/p/node_modules/@demo/helpers/src/value.ts", "export const value = 3;"),
            ("/p/node_modules/@demo/helpers/src/extra.mjs", "export const other = 4;"),
            (
                "/p/node_modules/@demo/helpers/node_modules/shared/package.json",
                r#"{"type":"module","main":"./lib"}"#,
            ),
            (
                "/p/node_modules/@demo/helpers/node_modules/shared/lib/index.js",
                "import './helper.js'; const module = 5; export const value = module;",
            ),
            (
                "/p/node_modules/@demo/helpers/node_modules/shared/lib/helper.js",
                "function count() { return arguments.length; }",
            ),
            ("/p/node_modules/shared/package.json", r#"{"module":"./index.mjs"}"#),
            ("/p/node_modules/shared/index.mjs", "export const value = 9;"),
        ]);
        let program =
            load_from(Rc::new(fs), Path::new("/p/spacepress.config.ts")).unwrap_or_else(|ds| panic!("{ds:?}"));
        let paths: Vec<_> = program
            .modules
            .iter()
            .map(|module| module.path.to_string_lossy().into_owned())
            .collect();
        assert_eq!(paths.len(), 6, "{paths:?}");
        assert!(paths.contains(&"/p/node_modules/@demo/helpers/src/value.ts".to_string()));
        assert!(paths.contains(&"/p/node_modules/@demo/helpers/node_modules/shared/lib/index.js".to_string()));
        assert_eq!(
            resolve(&*program.fs, Path::new("/p/spacepress.config.ts"), "shared", Span::NONE).unwrap(),
            PathBuf::from("/p/node_modules/shared/index.mjs")
        );
        for (main, file) in [
            ("./build/index.es5", "/p/node_modules/pkg/build/index.es5.js"),
            ("./dist/lib.umd", "/p/node_modules/pkg/dist/lib.umd/index.js"),
        ] {
            let fs = memory(&[
                ("/p/spacepress.config.ts", ""),
                ("/p/node_modules/pkg/package.json", &format!(r#"{{"main":"{main}"}}"#)),
                (file, "export const value = 1;"),
            ]);
            assert_eq!(
                resolve(&fs, Path::new("/p/spacepress.config.ts"), "pkg", Span::NONE).unwrap(),
                PathBuf::from(file)
            );
        }
    }

    #[test]
    fn package_exports_refuse_unavailable_formats_and_escaping_targets_without_fallback() {
        for (manifest, spec, reason) in [
            (
                r#"{"exports":{"import":null,"default":"./source.ts"}}"#,
                "pkg",
                "no exact import/default",
            ),
            (
                r#"{"exports":{"require":"./source.ts"}}"#,
                "pkg",
                "no exact import/default",
            ),
            (r#"{"exports":"./../outside.ts"}"#, "pkg", "must stay inside"),
            (r#"{"exports":"./source"}"#, "pkg", "exact package target"),
            (
                r#"{"exports":{"./*":"./source.ts"}}"#,
                "pkg/private",
                "no exact import/default",
            ),
            (
                r#"{"exports":"./source.d.ts"}"#,
                "pkg",
                "expected TypeScript or JavaScript",
            ),
            (
                r#"{"exports":"./source.ts"}"#,
                "node:fs",
                "this Node built-in is unavailable in SpacePress",
            ),
        ] {
            let fs = memory(&[
                ("/p/spacepress.config.ts", ""),
                ("/p/node_modules/pkg/package.json", manifest),
                ("/p/node_modules/pkg/source.ts", "export const value = 1;"),
                ("/p/node_modules/pkg/source.js", "module.exports = 1;"),
                ("/p/node_modules/pkg/source.d.ts", "export declare const value: number;"),
            ]);
            let error = resolve(&fs, Path::new("/p/spacepress.config.ts"), spec, Span::NONE).unwrap_err();
            assert!(error.message.contains(reason), "{manifest}: {error:?}");
        }
    }

    #[test]
    fn static_commonjs_function_exports_evaluate_with_their_lexical_environment() {
        let fs = memory(&[
            (
                "/p/spacepress.config.ts",
                "import add from 'anonymous'; import multiply from './sp/local.cjs'; import subtract from 'local'; export default [add(4), multiply(5), subtract(6)];",
            ),
            ("/p/node_modules/anonymous/package.json", "{}"),
            (
                "/p/node_modules/anonymous/index.js",
                "'use strict'; const offset = 3; module.exports = function(value) { return value + offset; };",
            ),
            (
                "/p/sp/local.cjs",
                "module.exports = multiply; function multiply(value) { const arguments = [value]; const read = () => arguments[0]; return read() * factor; } const factor = 2;",
            ),
            ("/p/node_modules/local/package.json", r#"{"main":"./source"}"#),
            (
                "/p/node_modules/local/source.js",
                "const subtract = function(arguments) { return arguments - 1; }; module.exports = subtract;",
            ),
        ]);
        let program =
            load_from(Rc::new(fs), Path::new("/p/spacepress.config.ts")).unwrap_or_else(|ds| panic!("{ds:?}"));
        let result = crate::eval::Evaluator::new(&program).run().unwrap();
        let crate::value::Value::Array(values) = result else {
            panic!("{result:?}");
        };
        let actual: Vec<_> = values
            .borrow()
            .iter()
            .map(|value| {
                let crate::value::Value::Num(value) = value else {
                    panic!("{value:?}");
                };
                *value
            })
            .collect();
        assert_eq!(actual, [7.0, 10.0, 5.0]);
    }

    fn evaluate(files: &[(&str, &str)]) -> crate::value::Value {
        let program = load_from(Rc::new(memory(files)), Path::new("/p/spacepress.config.ts"))
            .unwrap_or_else(|ds| panic!("{ds:?}"));
        crate::eval::Evaluator::new(&program)
            .run()
            .unwrap_or_else(|d| panic!("{d:?}"))
    }

    fn json(value: &crate::value::Value) -> String {
        use crate::value::Value;
        match value {
            Value::Num(n) => n.to_string(),
            Value::Str(s) => format!("{s:?}"),
            Value::Bool(b) => b.to_string(),
            Value::Undef => "undefined".into(),
            Value::Null => "null".into(),
            Value::Array(items) => format!("[{}]", items.borrow().iter().map(json).collect::<Vec<_>>().join(",")),
            Value::Object(fields) => format!(
                "{{{}}}",
                fields
                    .borrow()
                    .iter()
                    .map(|(k, v)| format!("{k}:{}", json(v)))
                    .collect::<Vec<_>>()
                    .join(",")
            ),
            other => other.describe(),
        }
    }

    #[test]
    fn static_commonjs_requires_run_in_node_order_and_share_one_module_exports() {
        // Mirrors picomatch: relative require, destructured require, `exports.x =` that reads
        // `exports` later, `module.exports = { … }`, and a module required twice.
        let result = evaluate(&[
            (
                "/p/spacepress.config.ts",
                "import esm from 'pm'; import pm from './sp/entry.cjs'; import { log } from 'pm/log'; export default [esm, pm.answer, pm.isMatch, log.join(','), pm.same];",
            ),
            (
                "/p/node_modules/pm/package.json",
                r#"{"exports":{".":{"import":"./esm.mjs","require":"./index.js"},"./log":"./log.js"}}"#,
            ),
            ("/p/node_modules/pm/esm.mjs", "export default 'esm entry';"),
            ("/p/sp/entry.cjs", "module.exports = require('pm');"),
            ("/p/node_modules/pm/log.js", "exports.log = [];"),
            (
                "/p/node_modules/pm/index.js",
                "'use strict'; const { log } = require('./log'); log.push('index'); const utils = require('./lib/utils'); const again = require('./lib/utils'); log.push('after'); module.exports = { answer: utils.double(21), isMatch: utils.isMatch, same: utils === again };",
            ),
            (
                "/p/node_modules/pm/lib/utils.js",
                "const { log } = require('../log'); log.push('utils'); const { TWO } = require('./constants'); exports.double = n => n * TWO; exports.isMatch = exports.double(1) === TWO; module.exports.extra = 1;",
            ),
            (
                "/p/node_modules/pm/lib/constants.js",
                "module.exports = { TWO: 2, __proto_safe: true };",
            ),
        ]);
        assert_eq!(json(&result), r#"["esm entry",42,true,"index,utils,after",true]"#);
    }

    #[test]
    fn commonjs_named_exports_follow_static_assignments_like_node() {
        let result = evaluate(&[
            (
                "/p/spacepress.config.ts",
                "import a, { x } from './sp/a.cjs'; import b, { y } from './sp/b.cjs'; import * as c from './sp/c.cjs'; export default [a, x, b, y, c.default.z];",
            ),
            (
                "/p/sp/a.cjs",
                "exports.x = 1; exports.default = 'ignored'; exports.x = 2;",
            ),
            ("/p/sp/b.cjs", "module.exports = { y: 3 }; module.exports.y = 4;"),
            ("/p/sp/c.cjs", "if (true) { module.exports.z = 5; }"),
        ]);
        assert_eq!(json(&result), r#"[{x:2,default:"ignored"},2,{y:4},4,5]"#);
    }

    #[test]
    fn installed_typescript_erases_types_and_elides_type_only_imports_and_re_exports() {
        let fs = memory(&[
            (
                "/p/spacepress.config.ts",
                "import { scale, Factor } from 'typed'; import { typeOnly } from './sp/local'; export default [scale(2), typeOnly];",
            ),
            (
                "/p/sp/local.ts",
                "export type Local = { n: number }; export const typeOnly = 1;",
            ),
            (
                "/p/node_modules/typed/package.json",
                r#"{"exports":{".":"./src/index.ts"}}"#,
            ),
            (
                "/p/node_modules/typed/src/index.ts",
                "export { scale } from './scale.js'; export type { Factor } from './types.js'; export { Shape } from './types.js'; export * from './types.js';",
            ),
            (
                "/p/node_modules/typed/src/types.ts",
                "export interface Shape { (n: number): number; new (n: number): object } export type Factor = <T>(value: T, ...rest: unknown[]) => T;",
            ),
            (
                "/p/node_modules/typed/src/scale.ts",
                "import { Shape } from './types.js'; declare const brand: unique symbol; export function scale<T extends number>(this: void, value: T, by?: number): number { assert(value); return (value as number) * (by ?? 3)!; } function assert(value: unknown): asserts value is number {}",
            ),
        ]);
        let program =
            load_from(Rc::new(fs), Path::new("/p/spacepress.config.ts")).unwrap_or_else(|ds| panic!("{ds:?}"));
        let package: Vec<_> = program.modules.iter().filter(|m| m.dynamic).collect();
        assert_eq!(package.len(), 3);
        assert!(package.iter().any(|m| m.type_names.contains("Factor")));
        assert!(!program.modules[program.entry].dynamic);
        // Authored modules keep their static type layer; only the app's lookup of a package type fails.
        let error = crate::eval::Evaluator::new(&program).run().unwrap_err();
        assert!(
            error.message.contains("`Factor` comes from an installed package"),
            "{error:?}"
        );
        let fs = memory(&[
            (
                "/p/spacepress.config.ts",
                "import { scale } from 'typed'; export default scale(2);",
            ),
            (
                "/p/node_modules/typed/package.json",
                r#"{"exports":{".":"./index.ts"}}"#,
            ),
            (
                "/p/node_modules/typed/index.ts",
                "export function scale<T>(value: T & number, by?: number): number { return value * (by ?? 3); }",
            ),
        ]);
        let program =
            load_from(Rc::new(fs), Path::new("/p/spacepress.config.ts")).unwrap_or_else(|ds| panic!("{ds:?}"));
        let result = crate::eval::Evaluator::new(&program).run().unwrap();
        assert!(matches!(result, crate::value::Value::Num(n) if n == 6.0), "{result:?}");
    }

    #[test]
    fn commonjs_module_this_is_the_initial_module_exports_like_node() {
        // ret's TypeScript helpers: `var __createBinding = (this && this.__createBinding) || …`.
        // Node binds a CommonJS module's `this` to its initial `module.exports`, including in
        // module-level arrows; replacing `module.exports` later doesn't change it.
        let result = evaluate(&[
            (
                "/p/spacepress.config.ts",
                "import helpers from './sp/helpers.cjs'; import replaced from './sp/replaced.cjs'; export default [helpers.picked, helpers.same, helpers.fromArrow, replaced.thisKeys, replaced.isOriginal];",
            ),
            (
                "/p/sp/helpers.cjs",
                "'use strict'; var pick = (this && this.__pick) || function (v) { return v + 1; }; exports.picked = pick(1); exports.same = this === module.exports; const arrow = () => this; exports.fromArrow = arrow() === exports;",
            ),
            (
                "/p/sp/replaced.cjs",
                "this.marker = 'kept'; const original = this; module.exports = { thisKeys: Object.keys(original).join(','), isOriginal: this === original };",
            ),
        ]);
        assert_eq!(json(&result), r#"[2,true,true,"marker",true]"#);
    }

    #[test]
    fn commonjs_function_parameters_can_shadow_wrapper_names_like_node() {
        // ret's `__exportStar = function (m, exports) { … }`: inside the function `exports` is
        // the argument, not the module's exports. Writes through it are ordinary local writes.
        let result = evaluate(&[
            (
                "/p/spacepress.config.ts",
                "import star from './sp/star.cjs'; export default [star.copied, star.own, star.target.a, star.target.b, star.req];",
            ),
            (
                "/p/sp/star.cjs",
                "var __exportStar = (this && this.__exportStar) || function (m, exports) { for (var p in m) if (p !== 'default' && !Object.hasOwn(exports, p)) exports[p] = m[p]; return exports; };\nconst target = { b: 2 };\n__exportStar({ a: 1, b: 9, default: 0 }, target);\nfunction pick(module, require) { return module.name + require; }\nexports.target = target;\nexports.copied = Object.keys(target).join(',');\nexports.own = Object.keys(module.exports).join(',');\nexports.req = pick({ name: 'm' }, '!');",
            ),
        ]);
        assert_eq!(json(&result), r#"["b,a","target,copied",1,2,"m!"]"#);
    }

    #[test]
    fn commonjs_destructured_parameters_can_shadow_wrapper_names() {
        let result = evaluate(&[
            (
                "/p/spacepress.config.ts",
                "import api from './sp/api.cjs'; export default [api.f({ exports: 3 }), api.g([{}, 4, 5]), api.g([{}])];",
            ),
            (
                "/p/sp/api.cjs",
                "exports.f = ({ exports }) => exports; exports.g = ([{ named: module = 6 }, require = 7, ...exports]) => module + require + exports.length;",
            ),
        ]);
        assert_eq!(json(&result), "[3,11,13]");
    }

    #[test]
    fn module_level_this_stays_refused_outside_commonjs() {
        for (path, source, manifest) in [
            (
                "/p/node_modules/pkg/index.mjs",
                "export const t = this;",
                r#"{"exports":"./index.mjs"}"#,
            ),
            (
                "/p/node_modules/pkg/index.js",
                "export const t = this;",
                r#"{"exports":"./index.js"}"#,
            ),
            (
                "/p/node_modules/pkg/index.js",
                "module.exports = this;",
                r#"{"type":"module","exports":"./index.js"}"#,
            ),
        ] {
            let fs = memory(&[
                ("/p/spacepress.config.ts", "import * as m from 'pkg'; export default m;"),
                ("/p/node_modules/pkg/package.json", manifest),
                (path, source),
            ]);
            let diagnostics = load_from(Rc::new(fs), Path::new("/p/spacepress.config.ts"))
                .err()
                .unwrap_or_else(|| panic!("accepted {path}: {source}"));
            assert!(
                diagnostics
                    .iter()
                    .any(|d| d.message.contains("`this` at module level") || d.message.contains("ESM package")),
                "{source}: {diagnostics:?}"
            );
        }
    }

    #[test]
    fn commonjs_refuses_dynamic_exports_wrapper_access_and_esm_mixing() {
        for (source, target, manifest, reason) in [
            (
                "module['exports'] = function() {};",
                "source.cjs",
                r#"{"main":"./source.cjs"}"#,
                "`module`",
            ),
            (
                "module.exports = function() { if (false) { return require('fs'); } };",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "inside a function",
            ),
            (
                "const name = './x'; module.exports = require(name);",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "dynamic require()",
            ),
            (
                "module.exports = require.resolve('./x');",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "`require` must be called",
            ),
            (
                "module.exports = require('esm-only');",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "resolves to an ES module",
            ),
            (
                "module.exports = function() {}; function mutate() { module.exports = function() {}; }",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "inside a function",
            ),
            (
                "module.exports = function() { exports.count = 1; };",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "inside a function",
            ),
            (
                "const bump = () => { this.count = 1; }; module.exports = bump;",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "writing to `this` inside a function",
            ),
            (
                "exports = { value: 1 };",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "can't be reassigned",
            ),
            (
                "module.exports = module.id;",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "only available as `module.exports`",
            ),
            (
                "const module = {}; module.exports = function() {};",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "`module`",
            ),
            (
                "module.exports = function() {}; export const value = 1;",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "cannot be mixed",
            ),
            (
                "module.exports = function() {};",
                "source.js",
                r#"{"type":"module","main":"./source.js"}"#,
                "ESM package",
            ),
            (
                "module.exports = function() {};",
                "source.js",
                r#"{"module":"./source.js"}"#,
                "ESM package",
            ),
            (
                "module.exports = function() {};",
                "source.mjs",
                r#"{"exports":"./source.mjs"}"#,
                ".js or .cjs",
            ),
            (
                "module.exports = function() { return __dirname; };",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "`__dirname`",
            ),
            (
                "module.exports = function(value) { value = 2; return arguments[0]; };",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "implicit arguments",
            ),
            (
                "module.exports = function(arguments) { return function() { return arguments[0]; }; };",
                "source.js",
                r#"{"main":"./source.js"}"#,
                "implicit arguments",
            ),
        ] {
            let target_path = format!("/p/node_modules/pkg/{target}");
            let fs = memory(&[
                ("/p/spacepress.config.ts", "import fn from 'pkg'; export default fn;"),
                ("/p/node_modules/pkg/package.json", manifest),
                (&target_path, source),
                ("/p/node_modules/pkg/x.js", "module.exports = 1;"),
                (
                    "/p/node_modules/esm-only/package.json",
                    r#"{"type":"module","exports":"./index.js"}"#,
                ),
                ("/p/node_modules/esm-only/index.js", "export default 1;"),
            ]);
            let diagnostics = load_from(Rc::new(fs), Path::new("/p/spacepress.config.ts"))
                .err()
                .unwrap_or_else(|| panic!("accepted {source}"));
            assert!(
                diagnostics
                    .iter()
                    .any(|diagnostic| diagnostic.code == diag::Code::NpmImport && diagnostic.message.contains(reason)),
                "{source}: {diagnostics:?}"
            );
        }
    }

    #[cfg(all(unix, feature = "cli"))]
    #[test]
    fn package_exports_cannot_follow_a_symlink_outside_the_package() {
        let temp = tempfile::tempdir().unwrap();
        let package = temp.path().join("node_modules/pkg");
        std::fs::create_dir_all(&package).unwrap();
        std::fs::write(temp.path().join("outside.ts"), "export const value = 1;").unwrap();
        std::fs::write(package.join("package.json"), r#"{"exports":"./source.ts"}"#).unwrap();
        std::os::unix::fs::symlink(temp.path().join("outside.ts"), package.join("source.ts")).unwrap();
        let error = resolve(&Disk, &temp.path().join("spacepress.config.ts"), "pkg", Span::NONE).unwrap_err();
        assert!(error.message.contains("escapes its package"), "{error:?}");
    }
}
