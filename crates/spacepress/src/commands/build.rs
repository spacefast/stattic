use crate::app_plugin::plugin_vars;
use crate::diag::{Diag, Span};
use crate::emit::{app_files, emit_runtime, runtime_file, runtime_tree, write};
use crate::pipeline::{self, Built};
use crate::{diag, layout, loader, platform, wp_plugins};
use std::path::{Path, PathBuf};
use std::process::ExitCode;

/// Compiles the project and writes nothing: the schema, for a command that only needs to know it.
pub(super) fn compile(project: &Path) -> Result<crate::schema::Schema, Diag> {
    build(project, false).map(|built| built.schema).map_err(first)
}

/// Runs the whole pipeline in memory.
pub(super) fn build(project: &Path, frozen: bool) -> Result<Built, Vec<Diag>> {
    build_with(project, frozen, false)
}

/// [`build`] for a command that writes the site (`build`, `export`): every stylesheet
/// `@spacepress/frontend` builds must be in `public/`. `check`, `init` and `add` compile without
/// them, so a fresh clone checks before its first frontend build.
pub(super) fn build_site(project: &Path, frozen: bool) -> Result<Built, Vec<Diag>> {
    build_with(project, frozen, true)
}

fn build_with(project: &Path, frozen: bool, site: bool) -> Result<Built, Vec<Diag>> {
    let (program, generated) = load(project)?;
    if site {
        crate::assets::require_frontend_styles(&program, |file| project.join("public").join(file).is_file())
            .map_err(|d| vec![d])?;
    }
    build_program(project, &program, &generated, frozen)
}

/// The project's program: its `spacepress.config.ts`, or the site SpacePress writes for a folder of
/// Markdown files with none (`crate::markdown_site`), with the paths it wrote.
fn load(project: &Path) -> Result<(loader::Program, std::collections::BTreeSet<PathBuf>), Vec<Diag>> {
    crate::markdown_site::load(std::rc::Rc::new(loader::Disk), project)
}

fn first(diagnostics: Vec<Diag>) -> Diag {
    diagnostics.into_iter().next().expect("failed load has diagnostics")
}

/// The in-memory pipeline over this project's last snapshot, migration numbering and plugin lock.
/// `generated` files are SpacePress's own, never on disk: no lint warning (or `--fix`) names them.
fn build_program(
    project: &Path,
    program: &loader::Program,
    generated: &std::collections::BTreeSet<PathBuf>,
    frozen: bool,
) -> Result<Built, Vec<Diag>> {
    let mut built = pipeline::build(
        project,
        program,
        || {
            let mut previous = read_previous(project, &program.layout)?;
            previous.frozen = frozen;
            Ok(previous)
        },
        crate::client::embedded_file,
    )?;
    built.lint_warnings.retain(|w| !generated.contains(&w.path));
    Ok(built)
}

/// A build that ships its synced files as the seed checks them, so a file the seed would refuse
/// on the site is a diagnostic at that file. Only `build` and `check` run it: commands that compile
/// for another reason (`add`, `pull`, `styles`, `init`) aren't blocked by a content typo.
fn check_seed(project: &Path, built: &Built) -> Result<(), Diag> {
    if built.schema.ships_seed() {
        crate::bundle::seed_records(&loader::Disk, project, &built.schema, true)?;
    }
    Ok(())
}

fn migrations_dir(project: &Path, layout: &layout::Layout) -> PathBuf {
    project.join(layout.migrations())
}

/// Reads all committed `<id>/ops.json` migration folders in `<dir>/_generated/migrations/` and folds
/// them into the baseline schema state.
fn read_previous(project: &Path, layout: &layout::Layout) -> Result<pipeline::Previous, Diag> {
    if !layout.is_root() && project.join(layout.old_ledger()).exists() {
        return Err(pipeline::moved_ledger_for(layout));
    }
    let root = crate::project_root::ProjectRoot::new(&loader::Disk, project)
        .map_err(|e| Diag::new(Span::NONE, format!("can't read the project: {e}")))?;
    read_migrations_dir_with_label(&root, &migrations_dir(project, layout), &layout.migrations())
}

/// The ledger at `dir`, read inside `root`: a migration folder linked from elsewhere is refused.
pub(crate) fn read_migrations_dir_with_label(
    root: &crate::project_root::ProjectRoot,
    dir: &Path,
    ledger: &str,
) -> Result<pipeline::Previous, Diag> {
    let entries = match root.read_dir(&loader::Disk, dir) {
        Ok(entries) => entries,
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Ok(pipeline::Previous::none()),
        Err(e) => return Err(Diag::new(Span::NONE, format!("can't read {ledger}/: {e}"))),
    };
    let mut ops_entries = Vec::new();
    for path in entries {
        let raw_name = path.file_name().unwrap_or_default();
        let Some(name) = raw_name.to_str() else {
            return Err(Diag::new(
                Span::NONE,
                format!(
                    "{ledger}/{} is not a UTF-8 file name; rename or remove it",
                    raw_name.to_string_lossy()
                ),
            ));
        };
        if path.is_dir() && matches!(name, "wp" | "sqlite") {
            return Err(Diag::new(
                Span::NONE,
                format!(
                    "{ledger}/{name}/ is from an earlier layout; remove or migrate it to sortable migration folders"
                ),
            ));
        }
        if !path.is_dir() {
            if name == "snapshot.json" || name.ends_with(".sql") {
                return Err(Diag::new(
                    Span::NONE,
                    format!(
                        "{ledger}/{name} is from a legacy numbered-migration layout; use folder-based migrations (<id>/{{ops.json,migration.sql}})"
                    ),
                ));
            }
            continue;
        }
        if !crate::migrate::is_migration_id(name) {
            return Err(Diag::new(
                Span::NONE,
                format!(
                    "{ledger}/{name}/ is not a valid sortable migration folder (<YYYYMMDDHHMMSS>_<6char-base32>_<slug>)"
                ),
            ));
        }
        let ops_path = path.join("ops.json");
        let text = root
            .read_to_string(&loader::Disk, &ops_path)
            .map_err(|e| Diag::new(Span::NONE, format!("can't read {ledger}/{name}/ops.json: {e}")))?;
        let ops: serde_json::Value = serde_json::from_str(&text)
            .map_err(|e| Diag::new(Span::NONE, format!("{ledger}/{name}/ops.json is not valid JSON: {e}")))?;
        if let Some(doc_id) = ops.get("id").and_then(serde_json::Value::as_str)
            && doc_id != name
        {
            return Err(Diag::new(
                Span::NONE,
                format!(
                    "{ledger}/{name}/ops.json declares id \"{doc_id}\", which does not match folder name \"{name}\""
                ),
            ));
        }
        let sql_path = path.join("migration.sql");
        if !sql_path.is_file() {
            return Err(Diag::new(
                Span::NONE,
                format!("{ledger}/{name}/ is incomplete: missing migration.sql beside ops.json"),
            ));
        }
        ops_entries.push((name.to_string(), ops));
    }
    pipeline::Previous::from_entries(ops_entries)
}

/// Writes a file that must not exist yet. A migration is numbered from the files beside it, so one
/// that would land on an existing name is a numbering error and fails here rather than replacing the
/// file.
fn write_new(path: &Path, content: impl AsRef<[u8]>) -> std::io::Result<()> {
    use std::io::Write as _;
    if let Some(dir) = path.parent() {
        std::fs::create_dir_all(dir)?;
    }
    let mut file = std::fs::OpenOptions::new()
        .write(true)
        .create_new(true)
        .open(path)
        .map_err(|e| std::io::Error::new(e.kind(), format!("{}: {e}", path.display())))?;
    file.write_all(content.as_ref())
}

/// Compiles the project and writes `sp/_generated/` only: what `spacepress pull` runs after it
/// changes the runtime schema lock, so the types and the typed client follow the lock. The error
/// is the rendered diagnostic.
pub(super) fn refresh(project: &Path) -> Result<(), String> {
    let built =
        build(project, false).map_err(|ds| ds.iter().map(|d| diag::render(d, project)).collect::<Vec<_>>().join(""))?;
    emit_project(project, &built).map_err(|e| e.to_string())
}

/// Writes `sp/_generated/` (committed): immutable `<id>/{ops.json,migration.sql}` folders,
/// `db.d.ts`, locks, typed client, and `openapi.json`. No global `snapshot.json` is written.
pub(super) fn emit_project(project: &Path, built: &Built) -> std::io::Result<()> {
    let layout = &built.layout;
    let migrations = migrations_dir(project, layout);
    for entry in &built.migrations {
        let folder = migrations.join(&entry.id);
        if folder.exists() {
            return Err(std::io::Error::new(
                std::io::ErrorKind::AlreadyExists,
                format!("{}: migration folder already exists", folder.display()),
            ));
        }
        std::fs::create_dir_all(&migrations)?;
        // Stage both files in a sibling directory and atomically rename into place so an
        // interrupted write never leaves an orphaned `ops.json` without `migration.sql`.
        let tmp = migrations.join(format!(".tmp_{}_{}", entry.id, std::process::id()));
        if tmp.exists() {
            let _ = std::fs::remove_dir_all(&tmp);
        }
        let staged = (|| -> std::io::Result<()> {
            write_new(&tmp.join("ops.json"), serde_json::to_string_pretty(&entry.ops)? + "\n")?;
            write_new(&tmp.join("migration.sql"), &entry.sql)?;
            std::fs::rename(&tmp, &folder)
        })();
        if let Err(e) = staged {
            let _ = std::fs::remove_dir_all(&tmp);
            return Err(e);
        }
    }
    write(&project.join(layout.db_types()), &built.gen_ts)?;
    match &built.routes_ts {
        Some(routes) => {
            write(&project.join(layout.routes_types()), routes)?;
        }
        None => {
            let _ = std::fs::remove_file(project.join(layout.routes_types()));
        }
    }
    let route_types_root = project.join(layout.route_types_dir());
    let _ = std::fs::remove_dir_all(&route_types_root);
    for (rel, content) in &built.route_type_files {
        write(&route_types_root.join(rel), content)?;
    }
    write(&project.join(layout.api_js()), &built.api_js)?;
    write(&project.join(layout.api_types()), &built.api_d_ts)?;
    if let Some(lock) = &built.plugin_lock {
        write(
            &project.join(layout.plugins_lock()),
            serde_json::to_string_pretty(lock)? + "\n",
        )?;
    }
    write(&project.join(layout.openapi()), crate::openapi::render(&built.openapi))?;
    write(&project.join(layout.theme_tokens()), &built.theme_css)?;
    match &built.schema.style {
        Some(style) => {
            write(
                &project.join(layout.theme_host_tokens()),
                crate::theme::host_css(style, &built.light_palette()),
            )?;
        }
        None => {
            let _ = std::fs::remove_file(project.join(layout.theme_host_tokens()));
        }
    }
    let client_dir = project.join(layout.client());
    for (name, content) in &built.client_files {
        write(&client_dir.join(name), content)?;
    }
    Ok(())
}

fn zip_plugin(directory: &Path) -> std::io::Result<()> {
    let name = directory.file_name().unwrap().to_string_lossy();
    let mut files = Vec::new();
    listing(directory, directory, &mut files)?;
    // Each directory's entries by name, a directory's contents where its name sorts: `a/b` before
    // `a.txt`, as the archive has always listed them.
    files.sort_by(|a, b| a.0.split('/').cmp(b.0.split('/')));
    // A new file, never one truncated in place: the stage's old ZIP may be a link to the published one.
    let archive = directory.with_extension("zip");
    if std::fs::symlink_metadata(&archive).is_ok() {
        std::fs::remove_file(&archive)?;
    }
    let mut writer = zip::ZipWriter::new(std::fs::File::create(archive)?);
    for (rel, _) in files {
        writer
            .start_file(
                format!("{name}/{rel}"),
                zip::write::SimpleFileOptions::default().compression_method(zip::CompressionMethod::Deflated),
            )
            .map_err(std::io::Error::other)?;
        std::io::copy(&mut std::fs::File::open(directory.join(&rel))?, &mut writer)?;
    }
    writer.finish().map_err(std::io::Error::other)?;
    Ok(())
}

/// Stage the complete artifact, publish it, then persist the sole dependency lock.
pub(super) fn emit_wp_content(project: &Path, root: &Path, built: &Built) -> std::io::Result<PathBuf> {
    let empty = wp_plugins::Config { plugins: Vec::new() };
    let config = built.plugins.as_ref().unwrap_or(&empty);
    let plan = wp_plugins::resolve(
        config,
        &platform::app_plugins(built.schema.locales.is_some(), built.schema.store.is_some()),
    )?;
    let parent = root
        .parent()
        .ok_or_else(|| std::io::Error::other("output needs a parent directory"))?;
    let parent = if parent.as_os_str().is_empty() {
        Path::new(".")
    } else {
        parent
    };
    std::fs::create_dir_all(parent)?;
    let parent = parent.canonicalize()?;
    let root = parent.join(
        root.file_name()
            .ok_or_else(|| std::io::Error::other("output needs a directory name"))?,
    );
    if project.starts_with(&root) || built.layout.root_path(project).starts_with(&root) {
        return Err(std::io::Error::other(
            "wp-content output cannot contain the project or its dependency lock",
        ));
    }
    struct Guard(PathBuf, std::fs::File);
    impl Drop for Guard {
        fn drop(&mut self) {
            let _ = self.1.sync_all();
            let _ = std::fs::remove_file(&self.0);
        }
    }
    fn guard(path: PathBuf) -> std::io::Result<Guard> {
        let file = std::fs::OpenOptions::new()
            .write(true)
            .create_new(true)
            .open(&path)
            .map_err(|e| std::io::Error::other(format!("cannot acquire build lock {}: {e}", path.display())))?;
        Ok(Guard(path, file))
    }
    let lock = project.join(built.layout.wp_plugins_lock());
    std::fs::create_dir_all(lock.parent().unwrap())?;
    // Serialize the project lockfile and publication to a shared output root. The guard lives in
    // the SpacePress root, which no output may contain (checked above), so publication never renames it
    // away while a build holds it.
    let _project_guard = guard(built.layout.root_path(project).join(".wp-plugins.build.lock"))?;
    let _output_guard = guard(parent.join(format!(
        ".{}.spacepress-build.lock",
        root.file_name().unwrap().to_string_lossy()
    )))?;
    let mut prepared = wp_plugins::Prepared::acquire(&plan, &lock, &platform::cache(project))?;
    let temp = tempfile::tempdir_in(&parent)?;
    let stage = temp.path().join("wp-content");
    // The stage starts as the published output, its files hard links to the published ones (copies
    // where links aren't possible). Every write below replaces a file rather than writing into it,
    // so the published output is unchanged until the stage takes its place.
    if std::fs::symlink_metadata(&root).is_ok() {
        if !std::fs::symlink_metadata(&root)?.is_dir() {
            return Err(std::io::Error::other("output root must be a real directory"));
        }
        wp_plugins::copy_output(&root, &stage)?;
    } else {
        std::fs::create_dir(&stage)?;
    }
    prepared.install_into(&stage.join("plugins"))?;
    let commerce_bootstrap = stage.join("mu-plugins/spacepress-commerce.php");
    if built.schema.store.is_some() {
        let commerce = runtime_file("wp-plugin/spacepress-commerce.php")?.ok_or_else(|| {
            std::io::Error::new(
                std::io::ErrorKind::NotFound,
                "missing runtime asset: wp-plugin/spacepress-commerce.php",
            )
        })?;
        write(&commerce_bootstrap, commerce)?;
    } else if commerce_bootstrap.is_file() {
        std::fs::remove_file(commerce_bootstrap)?;
    }
    let plugins = stage.join("plugins");
    let generated = crate::app_plugin::sp_plugins(&built.schema);
    let revision = crate::store::try_runtime_revision()?;
    let previous_revision = std::fs::read(stage.join("spacepress-manifest.json"))
        .ok()
        .and_then(|bytes| serde_json::from_slice::<serde_json::Value>(&bytes).ok())
        .and_then(|manifest| manifest["runtimeRevision"].as_str().map(str::to_string));
    // Admin is also owned here when its opt-in is removed.
    if !built.schema.admin {
        remove_plugin(&plugins.join("spacepress-admin"))?;
    }
    let (schema_php, app) = app_files(project, &migrations_dir(project, &built.layout), built)?;
    let mut versions = serde_json::Map::new();
    for slug in generated {
        let directory = plugins.join(&slug);
        if slug.starts_with("spacepress-app-") {
            let changed = write_app_plugin(&plugins, &directory, &app)?;
            // The app plugin is generated from the project: its changed PHP files are linted. SpacePress's
            // own plugins are the same bytes for every app (embedded from runtime/);
            // tests/php/runtime_lint.php lints those once, so a build doesn't run `php -l` on
            // hundreds of unchanged files.
            php_lint(&changed).map_err(std::io::Error::other)?;
            if !changed.is_empty() || !directory.with_extension("zip").is_file() {
                zip_plugin(&directory)?;
            }
            let hash = plugin_vars(&built.schema, &schema_php)
                .into_iter()
                .find(|(key, _)| *key == "schemaHash")
                .unwrap()
                .1;
            versions.insert(slug, format!("{}+{hash}", env!("CARGO_PKG_VERSION")).into());
        } else {
            // A runtime plugin is the same for every build of this compiler: the previous one is kept
            // when it was written by a compiler with the same runtime revision and still holds the
            // files it wrote (docs/runtime-contract.md, "Build output reuse").
            if previous_revision.as_deref() != Some(revision.as_str()) || !runtime_plugin_intact(&directory, &slug)? {
                remove_plugin(&directory)?;
                emit_runtime(&plugins, &[&slug])?;
                zip_plugin(&directory)?;
            }
            versions.insert(slug, env!("CARGO_PKG_VERSION").into());
        }
    }
    for dependency in prepared.dependencies() {
        versions.insert(dependency.slug.clone(), dependency.version.clone().into());
    }
    let requires: serde_json::Map<String, serde_json::Value> =
        platform::app_plugins(built.schema.locales.is_some(), built.schema.store.is_some())
            .into_iter()
            .map(|plugin| (plugin.slug, format!(">={}", plugin.version).into()))
            .collect();
    let mut manifest = serde_json::json!({"spacepress":env!("CARGO_PKG_VERSION"),"runtime":platform::SERIES,"runtimeRevision":revision,"app":built.schema.name,"plugins":versions,"requires":requires,"dependencies":prepared.dependencies().collect::<Vec<_>>(),"locales":built.schema.locales});
    if built.schema.store.is_some() {
        manifest["maxTablePrefix"] = serde_json::json!(20);
    }
    // The Space's look and public identity for a host's own UI and sign-in screen: no key without one.
    if let Some(style) = &built.schema.style {
        let sheet = format!("spacepress-app-{}/{}", built.schema.name, crate::theme::HOST_SHIPPED);
        manifest["style"] = crate::theme::summary(style, &built.light_palette(), &sheet);
    }
    if let Some(meta) = &built.schema.meta {
        manifest["meta"] = meta.json();
    }
    // Sealed mode (docs/sealed.md): the plugin slugs this site runs, for a host to enforce. No key
    // when the app isn't sealed.
    if let Some(sealed) = crate::bundle::sealed_plugins(&built.schema, crate::app_plugin::sp_plugins(&built.schema)) {
        manifest["sealed"] = sealed.into();
    }
    write(
        &stage.join("spacepress-manifest.json"),
        serde_json::to_string_pretty(&manifest)? + "\n",
    )?;

    super::deploy::write_metadata(&stage, built)?;
    let lock_bytes = prepared.lock_bytes()?;
    std::fs::create_dir_all(lock.parent().unwrap())?;
    let mut lock_file = tempfile::NamedTempFile::new_in(lock.parent().unwrap())?;
    std::io::Write::write_all(&mut lock_file, &lock_bytes)?;
    let backup = temp.path().join("previous");
    let existed = root.exists();
    if existed {
        std::fs::rename(&root, &backup)?;
    }
    if let Err(e) = std::fs::rename(&stage, &root) {
        if existed {
            std::fs::rename(&backup, &root)?;
        }
        return Err(e);
    }
    if let Err(e) = lock_file.persist(&lock) {
        std::fs::remove_dir_all(&root)?;
        if existed {
            std::fs::rename(&backup, &root)?;
        }
        return Err(e.error);
    }
    Ok(root)
}

/// `php -l` on each PHP file, a few processes at a time. PHP before 8.3 lints only the first file
/// it is given, so each file gets its own process.
fn php_lint(files: &[PathBuf]) -> Result<(), String> {
    let php: Vec<&PathBuf> = files
        .iter()
        .filter(|path| path.extension().is_some_and(|e| e == "php"))
        .collect();
    let width = std::thread::available_parallelism().map_or(4, |n| n.get().min(8));
    for batch in php.chunks(width) {
        let mut children = Vec::new();
        for path in batch {
            let child = std::process::Command::new("php")
                .arg("-l")
                .arg(path)
                .stdin(std::process::Stdio::null())
                .stdout(std::process::Stdio::piped())
                .stderr(std::process::Stdio::piped())
                .spawn();
            match child {
                Ok(child) => children.push(child),
                Err(_) => return Ok(()), // no PHP on this machine: skip the lint
            }
        }
        let mut failure = None;
        for child in children {
            let o = child.wait_with_output().map_err(|e| e.to_string())?;
            if !o.status.success() && failure.is_none() {
                failure = Some(format!(
                    "{}{}",
                    String::from_utf8_lossy(&o.stdout),
                    String::from_utf8_lossy(&o.stderr)
                ));
            }
        }
        if let Some(failure) = failure {
            return Err(failure);
        }
    }
    Ok(())
}

/// Removes a generated plugin's folder and ZIP, if there.
fn remove_plugin(directory: &Path) -> std::io::Result<()> {
    if directory.exists() {
        std::fs::remove_dir_all(directory)?;
    }
    let archive = directory.with_extension("zip");
    if archive.exists() {
        std::fs::remove_file(archive)?;
    }
    Ok(())
}

/// Whether a runtime plugin's folder holds exactly the paths, and the sizes, this compiler writes,
/// and its ZIP is there. A cheap check: an edit that keeps a file's size is not seen.
fn runtime_plugin_intact(directory: &Path, slug: &str) -> std::io::Result<bool> {
    if !directory.is_dir() || !directory.with_extension("zip").is_file() {
        return Ok(false);
    }
    let prefix = format!("{slug}/");
    let tree = runtime_tree()?;
    let mut expected: Vec<(String, u64)> = tree
        .iter()
        .filter_map(|(rel, bytes)| {
            rel.strip_prefix(&prefix)
                .map(|rest| (rest.to_string(), bytes.len() as u64))
        })
        .collect();
    expected.sort();
    let mut found = Vec::new();
    if listing(directory, directory, &mut found).is_err() {
        return Ok(false);
    }
    found.sort();
    Ok(found == expected)
}

/// Every regular file below `dir` as (`/`-separated path below `root`, size). A symlink or special
/// file is an error.
fn listing(root: &Path, dir: &Path, out: &mut Vec<(String, u64)>) -> std::io::Result<()> {
    for entry in std::fs::read_dir(dir)? {
        let entry = entry?;
        let kind = entry.file_type()?;
        let path = entry.path();
        if kind.is_dir() {
            listing(root, &path, out)?;
        } else if kind.is_file() {
            let rel = path
                .strip_prefix(root)
                .expect("under root")
                .to_string_lossy()
                .replace('\\', "/");
            out.push((rel, entry.metadata()?.len()));
        } else {
            return Err(std::io::Error::other(format!(
                "{} is not a regular file",
                path.display()
            )));
        }
    }
    Ok(())
}

/// Brings the app plugin's folder to exactly `files` (paths below the plugins directory): a file
/// with the same bytes stays, a changed one is written, one no longer generated is removed. Returns
/// the files written; any removal also counts as a change (an empty entry), so the ZIP is redone.
fn write_app_plugin(plugins: &Path, directory: &Path, files: &[(String, Vec<u8>)]) -> std::io::Result<Vec<PathBuf>> {
    let wanted: std::collections::BTreeSet<PathBuf> = files.iter().map(|(rel, _)| plugins.join(rel)).collect();
    let mut changed = Vec::new();
    if directory.exists() {
        let mut existing = Vec::new();
        if listing(directory, directory, &mut existing).is_err() {
            // Not a tree SpacePress wrote: start it again.
            std::fs::remove_dir_all(directory)?;
        } else {
            for (rel, _) in existing {
                let path = directory.join(&rel);
                if !wanted.contains(&path) {
                    std::fs::remove_file(&path)?;
                    changed.push(PathBuf::new());
                }
            }
            remove_empty_dirs(directory)?;
        }
    }
    // The migrations directory exists even when the ledger has no SQL yet, as it always has.
    std::fs::create_dir_all(directory.join("sp/app/migrations"))?;
    for (rel, bytes) in files {
        let path = plugins.join(rel);
        if write(&path, bytes)? {
            changed.push(path);
        }
    }
    Ok(changed)
}

fn remove_empty_dirs(dir: &Path) -> std::io::Result<bool> {
    let mut empty = true;
    for entry in std::fs::read_dir(dir)? {
        let entry = entry?;
        if entry.file_type()?.is_dir() && remove_empty_dirs(&entry.path())? {
            std::fs::remove_dir(entry.path())?;
        } else {
            empty = false;
        }
    }
    Ok(empty)
}

/// What `spacepress check --json` answers: the `spacepress-diagnostics` envelope, and the build when it has
/// no diagnostics. Compiles in memory and writes nothing. With `types`, a project that compiles is also
/// type-checked: its type errors are `typeDiagnostics` and make `ok` false.
pub(crate) fn check(project: &Path, frozen: bool, types: bool) -> (serde_json::Value, Option<Built>) {
    let built = match load(project) {
        Err(diagnostics) => Err(diagnostics),
        Ok((program, generated)) => build_program(project, &program, &generated, frozen)
            .and_then(|built| check_seed(project, &built).map(|()| built).map_err(|d| vec![d])),
    };
    let mut envelope = diag::envelope(built.as_ref().err().map_or(&[], Vec::as_slice), project);
    if let Ok(built) = &built {
        envelope = envelope.with_indexes(&built.snapshot);
    }
    let mut envelope = serde_json::to_value(envelope).expect("diagnostic envelope serializes");
    // Each plugin's package, source integrity, locked and inferred grant, and read→send flows.
    if let Ok(built) = &built
        && built.plugin_report.as_array().is_some_and(|p| !p.is_empty())
    {
        envelope["plugins"] = built.plugin_report.clone();
    }
    if types && let Ok(built) = &built {
        let types = crate::typecheck::check(project, built);
        if !types.diagnostics.is_empty() {
            envelope["typeDiagnostics"] = serde_json::to_value(&types.diagnostics).expect("type diagnostics serialize");
        }
        if types.errors > 0 {
            envelope["ok"] = false.into();
        }
    }
    if let Ok(built) = &built
        && !built.lint_warnings.is_empty()
    {
        envelope["warnings"] = serde_json::to_value(&built.lint_warnings).expect("lint warnings serialize");
    }
    if let Ok(built) = &built
        && let Some(app) = &built.schema.app
    {
        envelope["routePlan"] = serde_json::Value::Array(
            app.routes
                .iter()
                .chain(app.not_found.iter())
                .chain(app.login.iter())
                .filter_map(|route| {
                    route.plan.as_ref().map(|plan| {
                        serde_json::json!({
                            "id": route.id, "pattern": route.pattern, "prerender": route.prerender, "plan": plan,
                        })
                    })
                })
                .collect(),
        );
    }
    (envelope, built.ok())
}

fn emit_lint_warnings(warnings: &[crate::lint::Warning]) {
    for w in warnings {
        eprintln!("warning[{}]: {}:{}:{}: {}", w.rule, w.file, w.line, w.column, w.message);
    }
    if !warnings.is_empty() {
        eprintln!("  = help: run `spacepress check --fix` to auto-fix");
    }
}

/// CI never approves a plugin grant: the committed lock is the only one.
pub(crate) fn frozen(flag: bool) -> bool {
    flag || std::env::var_os("CI").is_some_and(|v| !v.is_empty() && v != "false")
}

pub(super) fn run(args: &crate::cli::Args) -> ExitCode {
    let project = args.project.canonicalize().unwrap_or(args.project.clone());
    if !matches!(args.command.as_str(), "build" | "check") {
        eprintln!("no command {}\n{}", args.command, crate::cli::help());
        return ExitCode::from(2);
    }
    let frozen = frozen(args.frozen);
    if args.command == "check" && args.json {
        let (envelope, built) = check(&project, frozen, true);
        println!("{envelope}");
        return if built.is_some() && envelope["ok"] == true {
            ExitCode::SUCCESS
        } else {
            ExitCode::from(1)
        };
    }
    let started = std::time::Instant::now();
    // `--diagnostics-file` (spacepress dev's): the compile's envelope, written whether it compiled or
    // not. A failure after the compile (a refused migration, a file that can't be written) is no
    // compiler diagnostic and stays on stderr alone.
    let report = |diagnostics: &[diag::Diag]| {
        if let Some(path) = &args.diagnostics_file {
            let bytes =
                serde_json::to_vec(&diag::envelope(diagnostics, &project)).expect("diagnostic envelope serializes");
            if let Err(error) = write(path, bytes) {
                eprintln!("error: couldn't write diagnostics: {error}");
            }
        }
    };
    let _frontend = if args.command == "build" {
        match crate::frontend::prepare_styles(&project) {
            Ok(guard) => guard,
            Err(diagnostics) => {
                report(&diagnostics);
                for d in &diagnostics {
                    eprint!("{}", diag::render_with_code(d, &project));
                }
                return ExitCode::from(1);
            }
        }
    } else {
        None
    };
    let compile = if args.command == "build" { build_site } else { build };
    let mut built = match compile(&project, frozen)
        .and_then(|built| check_seed(&project, &built).map(|()| built).map_err(|d| vec![d]))
    {
        Ok(b) => b,
        Err(diagnostics) => {
            report(&diagnostics);
            // `build` names the code in the heading; `check` keeps the plain `error:` others match on.
            let render = if args.command == "build" {
                diag::render_with_code
            } else {
                diag::render
            };
            for d in &diagnostics {
                eprint!("{}", render(d, &project));
            }
            return ExitCode::from(1);
        }
    };
    if args.command == "check" && args.fix && !built.lint_warnings.is_empty() {
        match crate::lint::apply_fixes(&built.lint_warnings) {
            Ok((fixes, files)) if fixes > 0 => {
                eprintln!(
                    "fixed {fixes} lint warning{} in {files} file{}",
                    if fixes == 1 { "" } else { "s" },
                    if files == 1 { "" } else { "s" }
                );
                built = match diag::isolated(|| {
                    build(&project, frozen)
                        .and_then(|built| check_seed(&project, &built).map(|()| built).map_err(|d| vec![d]))
                }) {
                    Ok(b) => b,
                    Err(diagnostics) => {
                        report(&diagnostics);
                        for d in &diagnostics {
                            eprint!("{}", diag::render(d, &project));
                        }
                        return ExitCode::from(1);
                    }
                };
            }
            Ok(_) => {}
            Err(e) => {
                eprintln!("error: couldn't apply lint fixes: {e}");
                return ExitCode::from(1);
            }
        }
    }
    report(&[]);
    for line in &built.plugin_changes {
        eprintln!("{line}");
    }
    for w in &built.unsupported_plugins {
        eprintln!("warning: {w}");
    }
    emit_lint_warnings(&built.lint_warnings);
    if built.schema.seed && built.schema.collections.values().all(|c| c.sync.is_none()) {
        eprintln!(
            "warning: `seed: true` imports the files of synced kinds, and no kind has `sync`: nothing is seeded. Add `sync: \"content/<kind>/*.md\"` to a kind, or remove `seed`."
        );
    }
    // A project that ran `spacepress init`: its agent files follow the config and the compiler.
    let agent_files = (!args.quiet)
        .then(|| super::init::stale_hint(&project, &built.schema))
        .flatten();
    if args.command == "check" {
        if !args.quiet {
            for h in built.hints.iter().chain(&agent_files) {
                eprintln!("hint: {h}");
            }
        }
        let types = crate::typecheck::check(&project, &built);
        for d in &types.diagnostics {
            eprintln!("{d}");
        }
        if types.errors > 0 {
            eprintln!(
                "error: {} type error{}",
                types.errors,
                if types.errors == 1 { "" } else { "s" }
            );
            return ExitCode::from(1);
        }
        println!("ok: {} ({:.0?})", built.summary(), started.elapsed());
        return ExitCode::SUCCESS;
    }

    // Dev supplies its last successfully applied snapshot. Check the exact candidate before
    // emitting either a migration or a snapshot, so a rejected save cannot poison the next build.
    if let Some(path) = &args.preserve_data {
        let previous =
            match std::fs::read(path).and_then(|bytes| serde_json::from_slice(&bytes).map_err(std::io::Error::other)) {
                Ok(previous) => previous,
                Err(error) => {
                    eprintln!("error: can't read preservation snapshot {}: {error}", path.display());
                    return ExitCode::from(1);
                }
            };
        let problems = crate::migrate::preservation_problems(&previous, &built.snapshot);
        if !problems.is_empty() {
            eprintln!(
                "error: {}. Local data was preserved. Review migrations, then restart once with --allow-destructive to apply deliberately.",
                problems.join("; ")
            );
            return ExitCode::from(1);
        }
    }

    if let Err(e) = emit_project(&project, &built) {
        eprintln!("error: couldn't write migrations or the client: {e}");
        return ExitCode::from(1);
    }
    // A project that syncs commits its sync bases, and nothing else under .sp (design §5.4).
    if built.schema.collections.values().any(|c| c.sync.is_some())
        && let Err(e) = crate::sync::git::ignore_build_output(&project)
    {
        eprintln!("error: {e}");
        return ExitCode::from(1);
    }
    let root = args
        .out
        .clone()
        .unwrap_or_else(|| project.join(built.layout.wp_content()));
    let out = match emit_wp_content(&project, &root, &built) {
        Ok(directory) => directory,
        Err(error) => {
            // Some I/O errors display as an empty string; their debug form still names the cause.
            let message = error.to_string();
            if message.is_empty() {
                eprintln!("error: couldn't write wp-content: {error:?}");
            } else {
                eprintln!("error: couldn't write wp-content: {message}");
            }
            return ExitCode::from(1);
        }
    };
    for w in &built.warnings {
        eprintln!("warning: this migration {w}");
    }
    if !args.quiet {
        for h in built.hints.iter().chain(&agent_files) {
            eprintln!("hint: {h}");
        }
    }
    let shown = out.strip_prefix(&project).unwrap_or(&out).display().to_string();
    let ledger = built.layout.migrations();
    let new: Vec<String> = built.migrations.iter().map(|m| format!("{ledger}/{}", m.id)).collect();
    let suffix = if new.is_empty() {
        String::new()
    } else {
        format!(" (new migrations {})", new.join(", "))
    };
    println!(
        "built {} -> {shown}{suffix} in {:.0?}",
        built.summary(),
        started.elapsed()
    );
    ExitCode::SUCCESS
}

#[cfg(test)]
mod tests {
    use super::read_previous;

    #[test]
    fn an_unreadable_ops_json_is_an_error_not_a_first_build() {
        let project = tempfile::tempdir().unwrap();
        let folder = project
            .path()
            .join(crate::pipeline::LEDGER)
            .join("20261121180000_7k9m2x_init");
        std::fs::create_dir_all(&folder).unwrap();
        // Missing ops.json inside a migration folder is an error.
        let error = read_previous(project.path(), &crate::layout::Layout::default()).unwrap_err();
        assert!(
            error
                .message
                .starts_with("can't read sp/_generated/migrations/20261121180000_7k9m2x_init/ops.json: "),
            "{}",
            error.message
        );
    }

    #[test]
    // APFS rejects this fixture at creation; Linux permits the filename the reader must refuse.
    #[cfg(target_os = "linux")]
    fn a_migration_file_name_that_is_not_utf8_is_an_error_not_skipped() {
        use std::os::unix::ffi::OsStrExt as _;
        let project = tempfile::tempdir().unwrap();
        let dir = project.path().join(crate::pipeline::LEDGER);
        std::fs::create_dir_all(&dir).unwrap();
        std::fs::create_dir_all(dir.join(std::ffi::OsStr::from_bytes(b"20261121180000_\xff_init"))).unwrap();
        let error = read_previous(project.path(), &crate::layout::Layout::default()).unwrap_err();
        assert!(error.message.contains("is not a UTF-8 file name"), "{}", error.message);
    }

    #[test]
    fn a_new_migration_never_replaces_a_file_that_is_already_there() {
        let dir = tempfile::tempdir().unwrap();
        let path = dir
            .path()
            .join(crate::pipeline::LEDGER)
            .join("20261121180000_7k9m2x_init/migration.sql");
        super::write_new(&path, "first").unwrap();
        let error = super::write_new(&path, "second").unwrap_err();
        assert_eq!(error.kind(), std::io::ErrorKind::AlreadyExists);
        assert_eq!(std::fs::read_to_string(&path).unwrap(), "first");
    }

    #[test]
    fn a_ledger_still_at_the_old_path_is_refused_not_built_as_a_first_build() {
        let project = tempfile::tempdir().unwrap();
        std::fs::create_dir_all(project.path().join("sp/migrations")).unwrap();
        let error = read_previous(project.path(), &crate::layout::Layout::default()).unwrap_err();
        assert_eq!(error.message, "sp/migrations/ moved to sp/_generated/migrations/");

        // Custom subdirectories still refuse a legacy `<dir>/migrations/` ledger.
        std::fs::create_dir_all(project.path().join("cms/migrations")).unwrap();
        let cms_err = read_previous(project.path(), &crate::layout::Layout::new("cms").unwrap()).unwrap_err();
        assert_eq!(cms_err.message, "cms/migrations/ moved to cms/_generated/migrations/");

        // Root-dir layout (`dir: "."`) never had a legacy SpacePress ledger, so a root `migrations/` dir is ignored.
        std::fs::create_dir_all(project.path().join("migrations")).unwrap();
        let root_prev = read_previous(project.path(), &crate::layout::Layout::new(".").unwrap()).unwrap();
        assert!(root_prev.ids.is_empty());
    }

    /// Every changed file is linted, not only the first: a syntax error anywhere fails the build.
    #[test]
    fn php_lint_reports_a_syntax_error_in_any_file() {
        if std::process::Command::new("php").arg("-v").output().is_err() {
            return;
        }
        let dir = tempfile::tempdir().unwrap();
        let mut files = Vec::new();
        for i in 0..20 {
            let path = dir.path().join(format!("f{i}.php"));
            std::fs::write(&path, if i == 13 { "<?php echo ;\n" } else { "<?php echo 1;\n" }).unwrap();
            files.push(path);
        }
        files.push(dir.path().join("readme.txt"));
        let error = super::php_lint(&files).unwrap_err();
        assert!(error.contains("f13.php"), "{error}");
        files.remove(13);
        super::php_lint(&files).unwrap();
    }

    #[test]
    fn a_missing_migrations_dir_is_a_first_build() {
        let project = tempfile::tempdir().unwrap();
        let previous = read_previous(project.path(), &crate::layout::Layout::default()).unwrap();
        assert!(previous.ids.is_empty());
        assert_eq!(previous.snapshot["tables"], serde_json::json!({}));
    }
}
