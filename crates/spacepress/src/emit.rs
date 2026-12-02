use crate::app_plugin::{readme, substitute};
use crate::{loader::Disk, pipeline::Built, platform, project_root::ProjectRoot, runtime_files};
use std::path::Path;

/// Writes `content` to `path` unless the file already holds exactly those bytes, so an unchanged
/// file keeps its modification time; returns whether it wrote. A changed file is removed and
/// written again rather than overwritten in place: `spacepress build` stages its output with hard links
/// to the published files, and writing through a link would change the published copy before the
/// stage is published.
pub(crate) fn write(path: &Path, content: impl AsRef<[u8]>) -> std::io::Result<bool> {
    let content = content.as_ref();
    match std::fs::symlink_metadata(path) {
        Ok(meta) if meta.is_file() => {
            if meta.len() == content.len() as u64 && std::fs::read(path)? == content {
                return Ok(false);
            }
            std::fs::remove_file(path)?;
        }
        Ok(_) => {}
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => {
            if let Some(dir) = path.parent() {
                std::fs::create_dir_all(dir)?;
            }
        }
        Err(e) => return Err(e),
    }
    std::fs::write(path, content)?;
    Ok(true)
}

/// Every file under `dir`, by `/`-separated path below it, sorted, read inside `project`.
fn read_tree(project: &ProjectRoot, dir: &Path) -> std::io::Result<Files> {
    project
        .files(&Disk, dir)?
        .into_iter()
        .map(|(rel, path)| Ok((rel, project.read(&Disk, &path)?)))
        .collect()
}

/// The ledger's migration folders (`<id>/migration.sql` and `<id>/ops.json`), by relative path,
/// read inside `bound`.
fn read_migrations(bound: &Path, dir: &Path) -> std::io::Result<Files> {
    let mut out = Vec::new();
    if dir.is_dir() {
        let project = ProjectRoot::new(&Disk, bound)?;
        let mut entries = project.read_dir(&Disk, dir)?;
        entries.sort();
        for path in entries {
            if path.is_dir() {
                let id = path.file_name().unwrap_or_default().to_string_lossy().into_owned();
                if !crate::migrate::is_migration_id(&id) {
                    return Err(std::io::Error::new(
                        std::io::ErrorKind::InvalidData,
                        format!("{}: invalid migration folder name", path.display()),
                    ));
                }
                for file in ["migration.sql", "ops.json"] {
                    let f = path.join(file);
                    if !f.is_file() {
                        return Err(std::io::Error::new(
                            std::io::ErrorKind::NotFound,
                            format!("{}: incomplete migration folder (missing {file})", path.display()),
                        ));
                    }
                    out.push((format!("{id}/{file}"), project.read(&Disk, &f)?));
                }
            }
        }
    }
    Ok(out)
}

pub(crate) fn runtime_file(rel: &str) -> Option<&'static [u8]> {
    runtime_files::FILES.iter().find(|(p, _)| *p == rel).map(|(_, b)| *b)
}

/// The embedded files below `prefix` (a directory of `runtime/`), as (path below it, bytes).
#[cfg(feature = "cli")]
pub(crate) fn embedded(prefix: &'static str) -> impl Iterator<Item = (&'static str, &'static [u8])> {
    runtime_files::FILES
        .iter()
        .filter_map(move |(rel, bytes)| rel.strip_prefix(prefix).map(|rest| (rest, *bytes)))
}

/// The schema-independent plugins: `spacepress-runtime`, `spacepress-identity` and `spacepress-admin`, as
/// (path below the plugins directory, bytes). Identical for every app built by this compiler, so a
/// build store writes the tree once per revision.
pub(crate) fn runtime_tree() -> Vec<(String, std::borrow::Cow<'static, [u8]>)> {
    use std::borrow::Cow;
    // Built once per process: hashing and substituting it is the same work on every call.
    static TREE: std::sync::OnceLock<Vec<(String, Cow<'static, [u8]>)>> = std::sync::OnceLock::new();
    TREE.get_or_init(build_runtime_tree).clone()
}

/// Pack the browser entry modules with the same minifier used for app client modules.
fn embedded_runtime() -> impl Iterator<Item = (&'static str, std::borrow::Cow<'static, [u8]>)> {
    use std::borrow::Cow;

    runtime_files::FILES
        .iter()
        .filter(|(rel, _)| rel.starts_with("SpacePress/"))
        .map(|(rel, bytes)| {
            let bytes = if rel.starts_with("SpacePress/Render/client/") && rel.ends_with(".js") {
                let source = std::str::from_utf8(bytes).expect("runtime browser module is UTF-8");
                Cow::Owned(crate::minify::module(source).into_bytes())
            } else {
                Cow::Borrowed(*bytes)
            };
            (*rel, bytes)
        })
}

fn build_runtime_tree() -> Vec<(String, std::borrow::Cow<'static, [u8]>)> {
    use std::borrow::Cow;
    let runtime: Vec<_> = embedded_runtime().collect();
    let runtime_hash = {
        use sha2::Digest;
        let mut hash = sha2::Sha256::new();
        for (rel, bytes) in &runtime {
            hash.update(rel.as_bytes());
            hash.update([0]);
            hash.update(bytes.as_ref());
        }
        crate::hex(&hash.finalize()[..8])
    };
    let vars = [
        ("runtimeHash", runtime_hash),
        ("wpVersion", platform::WORDPRESS.to_string()),
        ("phpVersion", platform::PHP.to_string()),
        ("spVersion", env!("CARGO_PKG_VERSION").to_string()),
        // Every platform plugin Runtime::activate() requires; Polylang only with an app's `locales`.
        (
            "runtimeRequires",
            platform::plugins(false)
                .into_iter()
                .map(|p| p.slug)
                .collect::<Vec<_>>()
                .join(", "),
        ),
    ];
    let template = runtime_file("wp-plugin/spacepress-runtime.php").expect("embedded plugin template");
    let uninstall = runtime_file("wp-plugin/spacepress-runtime-uninstall.php").expect("embedded uninstall template");
    let mut files: Vec<(String, Cow<'static, [u8]>)> = vec![
        (
            "spacepress-runtime/spacepress-runtime.php".into(),
            Cow::Owned(substitute(&String::from_utf8_lossy(template), &vars).into_bytes()),
        ),
        // Deleting the plugin in wp-admin runs uninstall.php: options and capabilities go, content stays.
        ("spacepress-runtime/uninstall.php".into(), Cow::Borrowed(uninstall)),
        (
            "spacepress-runtime/readme.txt".into(),
            Cow::Owned(readme("spacepress-runtime").into_bytes()),
        ),
        // The build store's loader, which the host requires to mount one build.
        (
            "spacepress-loader.php".into(),
            Cow::Borrowed(runtime_file("wp-plugin/spacepress-loader.php").expect("embedded loader")),
        ),
        (
            "spacepress-commerce.php".into(),
            Cow::Borrowed(runtime_file("wp-plugin/spacepress-commerce.php").expect("embedded commerce bootstrap")),
        ),
    ];
    files.extend(runtime.into_iter().map(|(rel, bytes)| {
        let rest = rel.strip_prefix("SpacePress/").expect("SpacePress runtime tree");
        (format!("spacepress-runtime/sp/{rest}"), bytes)
    }));
    for (rel, bytes) in runtime_files::FILES {
        if let Some(rest) = rel.strip_prefix("identity/") {
            files.push((format!("spacepress-identity/{rest}"), Cow::Borrowed(*bytes)));
        } else if let Some(rest) = rel.strip_prefix("admin/") {
            // The committed admin plugin (PHP, routes.js, notices, the built modules); its header
            // carries the same version placeholders as the generated plugins.
            let bytes = if rest == "spacepress-admin.php" {
                Cow::Owned(substitute(&String::from_utf8_lossy(bytes), &vars).into_bytes())
            } else {
                Cow::Borrowed(*bytes)
            };
            files.push((format!("spacepress-admin/{rest}"), bytes));
        }
    }
    files
}

/// Generated plugins are prepared in the same private tree as acquired dependencies. Without
/// `runtime`, only the app plugin is written (the build store holds the runtime tree separately).
pub(crate) fn emit_generated(
    project: &Path,
    migrations: &Path,
    plugins: &Path,
    built: &Built,
    runtime: bool,
) -> std::io::Result<()> {
    if runtime {
        let slugs = ["spacepress-runtime", "spacepress-identity", "spacepress-admin"];
        emit_runtime(plugins, &slugs[..if built.schema.admin { 3 } else { 2 }])?;
    }
    let (_, files) = app_files(project, migrations, built)?;
    // The migrations directory exists even when the ledger has no SQL yet, as it always has.
    std::fs::create_dir_all(plugins.join(format!("spacepress-app-{}/sp/app/migrations", built.schema.name)))?;
    for (rel, bytes) in files {
        write(&plugins.join(rel), bytes)?;
    }
    Ok(())
}

/// Writes the runtime plugins named in `slugs` (`spacepress-runtime`, `spacepress-identity`, `spacepress-admin`).
pub(crate) fn emit_runtime(plugins: &Path, slugs: &[&str]) -> std::io::Result<()> {
    for (rel, bytes) in runtime_tree() {
        if rel.split_once('/').is_some_and(|(slug, _)| slugs.contains(&slug)) {
            write(&plugins.join(rel), bytes)?;
        }
    }
    Ok(())
}

/// Files as (path, bytes).
pub(crate) type Files = Vec<(String, Vec<u8>)>;

/// The app plugin's files (path below the plugins directory, bytes), and the `schema.php` they
/// were made with.
pub(crate) fn app_files(project: &Path, migrations: &Path, built: &Built) -> std::io::Result<(String, Files)> {
    // A host compiles into a ledger it wrote itself, outside the source tree: that folder is its bound.
    let bound = if migrations.starts_with(project) {
        project
    } else {
        migrations
    };
    let (schema_php, mut files) =
        crate::app_plugin::package(built, read_migrations(bound, migrations)?, public_files(project)?);
    if built.schema.ships_seed() {
        let seeds = crate::bundle::seed_records(&crate::loader::Disk, project, &built.schema, true)
            .map_err(|e| std::io::Error::other(e.message))?;
        use sha2::{Digest, Sha256};
        let mut hashes = serde_json::Map::new();
        // Written as PHP. The web server serves the plugin directory, so a `.json` seed here could
        // be downloaded, and a product's seed holds its paid download's file URL.
        for (name, records) in seeds {
            let php = format!("<?php\nreturn {};\n", crate::compile::php_json(&records));
            hashes.insert(format!("{name}.php"), crate::hex(Sha256::digest(php.as_bytes())).into());
            files.push((
                format!("spacepress-app-{}/sp/app/seed/{name}.php", built.schema.name),
                php.into_bytes(),
            ));
        }
        let manifest = crate::compile::php_json(&serde_json::Value::Object(hashes));
        files.push((
            format!("spacepress-app-{}/sp/app/seed-version.php", built.schema.name),
            format!("<?php return {manifest};\n").into_bytes(),
        ));
    }
    Ok((schema_php, files))
}

/// The public files carried in the app plugin, with paths relative to `public/`: the project's
/// `public/`, and for a folder of Markdown files the static files its pages link to.
pub(crate) fn public_files(project: &Path) -> std::io::Result<Files> {
    let public = project.join("public");
    let mut files = if public.is_dir() {
        read_tree(&ProjectRoot::new(&Disk, project)?, &public)?
    } else {
        Vec::new()
    };
    for (rel, bytes) in crate::markdown_site::public_files(project)? {
        if !files.iter().any(|(have, _)| *have == rel) {
            files.push((rel, bytes));
        }
    }
    Ok(files)
}

#[cfg(test)]
mod tests {
    #[test]
    fn bundled_rowbot_excludes_upstream_development_files() {
        let files: Vec<_> = super::embedded_runtime()
            .filter_map(|(path, _)| path.strip_prefix("SpacePress/vendor-prefixed/rowbot/"))
            .collect();
        assert!(files.contains(&"url/src/URL.php"));
        assert!(
            files
                .iter()
                .all(|path| { !matches!(path.split('/').nth(1), Some("bin" | "tests" | ".github" | "PHPStan")) }),
            "{files:?}"
        );
    }

    use super::write;

    #[test]
    fn write_leaves_a_file_with_the_same_bytes_alone() {
        let dir = tempfile::tempdir().unwrap();
        let path = dir.path().join("a/b.txt");
        assert!(write(&path, "one").unwrap(), "a new file is written");
        let old = std::time::SystemTime::UNIX_EPOCH + std::time::Duration::from_secs(1_000_000);
        std::fs::File::options()
            .write(true)
            .open(&path)
            .unwrap()
            .set_modified(old)
            .unwrap();
        assert!(!write(&path, "one").unwrap(), "the same bytes are not written again");
        assert_eq!(std::fs::metadata(&path).unwrap().modified().unwrap(), old);
        assert!(write(&path, "two").unwrap());
        assert_eq!(std::fs::read_to_string(&path).unwrap(), "two");
        assert_ne!(std::fs::metadata(&path).unwrap().modified().unwrap(), old);
    }

    /// A staged build links unchanged files from the published output; a changed file gets a new
    /// file, so the published copy keeps its bytes until the stage replaces the output.
    #[test]
    fn write_replaces_a_linked_file_instead_of_writing_through_the_link() {
        let dir = tempfile::tempdir().unwrap();
        let published = dir.path().join("published.txt");
        let staged = dir.path().join("staged.txt");
        std::fs::write(&published, "old").unwrap();
        std::fs::hard_link(&published, &staged).unwrap();
        assert!(write(&staged, "new").unwrap());
        assert_eq!(std::fs::read_to_string(&staged).unwrap(), "new");
        assert_eq!(std::fs::read_to_string(&published).unwrap(), "old");
    }

    /// `public/` ships what is inside the project: a file or folder linked from elsewhere fails the
    /// build by name, and a link to another place in the project ships that file.
    #[cfg(unix)]
    #[test]
    fn public_files_refuse_links_out_of_the_project_and_follow_links_inside_it() {
        use std::os::unix::fs::symlink;
        let work = tempfile::tempdir().unwrap();
        let project = work.path().join("app");
        let outside = work.path().join("outside");
        std::fs::create_dir_all(project.join("public")).unwrap();
        std::fs::create_dir_all(project.join("assets")).unwrap();
        std::fs::create_dir_all(&outside).unwrap();
        std::fs::write(outside.join("secret.txt"), "private").unwrap();
        std::fs::write(project.join("assets/logo.svg"), "<svg/>").unwrap();
        std::fs::write(project.join("public/robots.txt"), "ok").unwrap();
        symlink(project.join("assets"), project.join("public/brand")).unwrap();
        let files = super::public_files(&project).unwrap();
        let names: Vec<&str> = files.iter().map(|(rel, _)| rel.as_str()).collect();
        assert_eq!(names, ["brand/logo.svg", "robots.txt"]);

        symlink(outside.join("secret.txt"), project.join("public/linked.txt")).unwrap();
        let error = super::public_files(&project).unwrap_err().to_string();
        assert!(
            error.contains("linked.txt") && error.contains("outside the project"),
            "{error}"
        );
        std::fs::remove_file(project.join("public/linked.txt")).unwrap();

        symlink(&outside, project.join("public/shared")).unwrap();
        let error = super::public_files(&project).unwrap_err().to_string();
        assert!(
            error.contains("shared") && error.contains("outside the project"),
            "{error}"
        );
    }

    /// A migration folder linked in from elsewhere is not the project's ledger.
    #[cfg(unix)]
    #[test]
    fn read_migrations_refuses_a_ledger_linked_from_outside_the_project() {
        let work = tempfile::tempdir().unwrap();
        let project = work.path().join("app");
        let elsewhere = work.path().join("ledger");
        std::fs::create_dir_all(project.join("sp/_generated")).unwrap();
        std::fs::create_dir_all(elsewhere.join("20260101000000_aaaaaa_init")).unwrap();
        std::os::unix::fs::symlink(&elsewhere, project.join("sp/_generated/migrations")).unwrap();
        let error = super::read_migrations(&project, &project.join("sp/_generated/migrations"))
            .unwrap_err()
            .to_string();
        assert!(error.contains("outside the project"), "{error}");
    }
}
