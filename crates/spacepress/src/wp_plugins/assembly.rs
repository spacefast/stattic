use super::{Plan, Plugin, Resource, Result, acquire, archive, invalid};
use serde::{Deserialize, Serialize};
use std::collections::BTreeMap;
use std::path::{Path, PathBuf};

#[derive(Clone, Debug, Serialize, Deserialize)]
#[serde(deny_unknown_fields, rename_all = "camelCase")]
pub struct Dependency {
    pub slug: String,
    pub version: String,
    pub plugin_data: Resource,
    pub sha256: String,
    pub requires: Vec<String>,
    pub tree_sha256: String,
}

#[derive(Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
struct Lock {
    version: u32,
    plugins: Vec<Dependency>,
}

/// Lock version 2 guarantees every `treeSha256` reflects the unpatched upstream archive.
/// Version 1 locks may carry tree digests written under removed build-time archive patches,
/// so they are accepted on read and re-extracted once on upgrade.
const LOCK_VERSION: u32 = 2;

/// Owns temporary plugin trees. Keep alive until the canonical assembler finishes.
/// A3 consumes `trees()` and `dependencies()`, and persists `lock_bytes()` only on success.
pub struct Prepared {
    _stage: tempfile::TempDir,
    trees: Vec<StagedPlugin>,
    previous: BTreeMap<String, Dependency>,
}

pub struct StagedPlugin {
    /// The extracted tree. `None` while the locked tree can stay as it is in the output:
    /// `install_into` keeps an output folder whose digest is the locked one, and extracts the
    /// archive only when the folder is missing.
    pub directory: Option<PathBuf>,
    pub archive: PathBuf,
    pub dependency: Dependency,
    plugin: Plugin,
}

/// Extracts `zip` into `directory` and returns the tree's digest.
fn unpack(plugin: &Plugin, zip: &Path, directory: &Path) -> Result<String> {
    archive::extract(zip, directory, plugin)?;
    archive::tree_digest(directory)
}

impl Prepared {
    /// All resolution must finish before acquisition; all acquisition finishes before publication.
    pub fn acquire(plan: &Plan, lock_path: &Path, cache: &Path) -> Result<Self> {
        Self::acquire_using(plan, lock_path, cache, Resource::url)
    }

    // Separate resource naming from transport so local HTTP fixtures exercise the same locking path.
    fn acquire_using(
        plan: &Plan,
        lock_path: &Path,
        cache: &Path,
        resource_url: impl Fn(&Resource) -> String,
    ) -> Result<Self> {
        let (lock_version, previous) = match std::fs::read(lock_path) {
            Ok(bytes) => {
                let lock: Lock = serde_json::from_slice(&bytes)
                    .map_err(|e| invalid(format!("invalid WordPress plugin lock: {e}")))?;
                if !matches!(lock.version, 1 | LOCK_VERSION) {
                    return Err(invalid("unsupported WordPress plugin lock version"));
                }
                let mut previous = BTreeMap::new();
                for p in lock.plugins {
                    // Lockfiles are input too; validate identities, versions, hashes and dependency edges.
                    let spec = Plugin {
                        slug: p.slug.clone(),
                        version: p.version.clone(),
                        plugin_data: Some(p.plugin_data.clone()),
                        sha256: Some(p.sha256.clone()),
                        requires: p.requires.clone(),
                    };
                    spec.validate()?;
                    if p.tree_sha256.len() != 64
                        || !p.tree_sha256.bytes().all(|b| b.is_ascii_hexdigit())
                        || previous.insert(p.slug.clone(), p).is_some()
                    {
                        return Err(invalid("invalid or duplicate plugin lock entry"));
                    }
                }
                (Some(lock.version), previous)
            }
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => (None, BTreeMap::new()),
            Err(e) => return Err(e),
        };
        let stage = tempfile::tempdir()?;
        let mut trees = Vec::new();
        for plugin in &plan.plugins {
            let locked = previous
                .get(&plugin.slug)
                .filter(|p| p.version == plugin.version && p.plugin_data == plugin.resource());
            if let (Some(authored), Some(locked)) = (&plugin.sha256, locked)
                && authored != &locked.sha256
            {
                return Err(invalid(format!(
                    "plugin {}: authored sha256 conflicts with lock; explicitly remove the old lock entry to repin",
                    plugin.slug
                )));
            }
            let pin = plugin.sha256.as_deref().or_else(|| locked.map(|p| p.sha256.as_str()));
            let (zip, sha256) = acquire(plugin, pin, cache, &resource_url(&plugin.resource()))?;
            // When a current-version lock already names this archive, its tree is the locked tree,
            // so extraction waits until `install_into` finds no output folder holding it. Legacy
            // version 1 locks may hold a patched tree digest, so always extract and verify.
            let (directory, tree_sha256) = match locked {
                Some(locked) if lock_version == Some(LOCK_VERSION) && locked.sha256 == sha256 => {
                    (None, locked.tree_sha256.clone())
                }
                _ => {
                    let directory = stage.path().join(&plugin.slug);
                    let digest = unpack(plugin, &zip, &directory)?;
                    (Some(directory), digest)
                }
            };
            let mut requires = plugin.requires.clone();
            requires.sort();
            trees.push(StagedPlugin {
                plugin: plugin.clone(),
                directory,
                archive: zip,
                dependency: Dependency {
                    slug: plugin.slug.clone(),
                    version: plugin.version.clone(),
                    plugin_data: plugin.resource(),
                    sha256,
                    requires,
                    tree_sha256,
                },
            });
        }
        Ok(Self {
            _stage: stage,
            trees,
            previous,
        })
    }

    pub fn trees(&self) -> &[StagedPlugin] {
        &self.trees
    }

    pub fn dependencies(&self) -> impl Iterator<Item = &Dependency> {
        self.trees().iter().map(|p| &p.dependency)
    }

    pub fn lock_bytes(&self) -> Result<Vec<u8>> {
        let mut bytes = serde_json::to_vec_pretty(&Lock {
            version: LOCK_VERSION,
            plugins: self.dependencies().cloned().collect(),
        })?;
        bytes.push(b'\n');
        Ok(bytes)
    }

    /// Call only on the assembler's private staging tree. Existing unmanaged/local changes fail.
    /// Unrelated plugin directories survive, including formerly declared plugins (no implicit uninstall).
    /// An existing folder of the locked tree, checked by one digest pass against the lock, stays
    /// as it is when the lock entry still names this archive.
    pub fn install_into(&mut self, staged_plugins: &Path) -> Result<()> {
        std::fs::create_dir_all(staged_plugins)?;
        for tree in &mut self.trees {
            if !tree.archive.is_file() {
                return Err(invalid("staged plugin archive is missing"));
            }
            let dest = staged_plugins.join(&tree.dependency.slug);
            // Include case collisions even on a case-sensitive build host.
            for entry in std::fs::read_dir(staged_plugins)? {
                let entry = entry?;
                let name = entry.file_name();
                if name.to_string_lossy().eq_ignore_ascii_case(&tree.dependency.slug)
                    && name != tree.dependency.slug.as_str()
                {
                    return Err(invalid(format!(
                        "plugin {}: case-colliding output path",
                        tree.dependency.slug
                    )));
                }
            }
            if std::fs::symlink_metadata(&dest).is_ok() {
                let previous = self.previous.get(&tree.dependency.slug);
                let meta = std::fs::symlink_metadata(&dest)?;
                if !meta.is_dir()
                    || previous
                        .is_none_or(|p| archive::tree_digest(&dest).ok().as_deref() != Some(p.tree_sha256.as_str()))
                {
                    return Err(invalid(format!(
                        "plugin {}: output collision with unmanaged or locally modified plugin",
                        tree.dependency.slug
                    )));
                }
                // The folder holds the locked tree, and the new tree is that same tree.
                if previous
                    .is_some_and(|p| p.sha256 == tree.dependency.sha256 && p.tree_sha256 == tree.dependency.tree_sha256)
                {
                    continue;
                }
                std::fs::remove_dir_all(&dest)?;
            }
            let directory = match &tree.directory {
                Some(directory) => directory.clone(),
                None => {
                    let directory = self._stage.path().join(&tree.dependency.slug);
                    tree.dependency.tree_sha256 = unpack(&tree.plugin, &tree.archive, &directory)?;
                    tree.directory = Some(directory.clone());
                    directory
                }
            };
            archive::copy_tree(&directory, &dest)?;
        }
        Ok(())
    }
}

/// Copy existing output into the canonical assembler's private staging tree.
pub fn copy_output(from: &Path, to: &Path) -> Result<()> {
    archive::copy_tree(from, to)
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::io::{Read, Write};

    #[test]
    fn wordpress_org_first_acquisition_records_a_pin_and_reuses_it_offline() {
        let temp = tempfile::tempdir().unwrap();
        let mut writer = zip::ZipWriter::new(std::io::Cursor::new(Vec::new()));
        writer
            .start_file("example/example.php", zip::write::SimpleFileOptions::default())
            .unwrap();
        writer
            .write_all(b"<?php\n/*\nPlugin Name: Example\nVersion: 1.0\n*/\n")
            .unwrap();
        let bytes = writer.finish().unwrap().into_inner();
        let expected_sha = crate::wp_plugins::digest(&bytes);
        let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        let url = format!("http://{}/example.1.0.zip", listener.local_addr().unwrap());
        let server = std::thread::spawn(move || {
            let (mut conn, _) = listener.accept().unwrap();
            conn.set_read_timeout(Some(std::time::Duration::from_secs(10))).unwrap();
            let mut request = Vec::new();
            let mut byte = [0];
            while conn.read(&mut byte).unwrap() != 0 {
                request.push(byte[0]);
                if request.ends_with(b"\r\n\r\n") {
                    break;
                }
            }
            write!(
                conn,
                "HTTP/1.1 200 OK\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
                bytes.len()
            )
            .unwrap();
            conn.write_all(&bytes).unwrap();
        });
        let config = crate::wp_plugins::parse(serde_json::json!({"example":"1.0"})).unwrap();
        let plan = crate::wp_plugins::resolve(&config, &[]).unwrap();
        let lock = temp.path().join("plugins.lock.json");
        let cache = temp.path().join("cache");
        let first = Prepared::acquire_using(&plan, &lock, &cache, |_| url.clone()).unwrap();
        server.join().unwrap();
        assert_eq!(first.trees()[0].dependency.sha256, expected_sha);
        assert_eq!(
            first.trees()[0].dependency.plugin_data,
            Resource::WordPress {
                slug: "example.1.0.zip".into()
            }
        );
        let extracted = first.trees()[0].directory.clone().unwrap();
        assert!(extracted.join("example.php").is_file());
        let bytes = first.lock_bytes().unwrap();
        std::fs::write(&lock, &bytes).unwrap();
        // Locked: nothing is extracted until an output folder is missing.
        let mut second = Prepared::acquire_using(&plan, &lock, &cache, |_| url.clone()).unwrap();
        assert!(second.trees()[0].directory.is_none());
        assert_eq!(second.lock_bytes().unwrap(), bytes);
        let output = temp.path().join("plugins");
        second.install_into(&output).unwrap();
        assert_eq!(
            std::fs::read(extracted.join("example.php")).unwrap(),
            std::fs::read(output.join("example/example.php")).unwrap()
        );
        assert_eq!(second.lock_bytes().unwrap(), bytes);
        // An output folder holding the locked tree is kept; one with a local change is refused.
        let mut third = Prepared::acquire_using(&plan, &lock, &cache, |_| url.clone()).unwrap();
        third.install_into(&output).unwrap();
        assert!(
            third.trees()[0].directory.is_none(),
            "the kept folder is not extracted again"
        );
        std::fs::write(output.join("example/local.txt"), "local change").unwrap();
        let mut fourth = Prepared::acquire_using(&plan, &lock, &cache, |_| url.clone()).unwrap();
        let refused = fourth.install_into(&output).unwrap_err();
        assert!(refused.to_string().contains("locally modified"), "{refused}");
        std::fs::write(cache.join(format!("{expected_sha}.zip")), b"changed bytes").unwrap();
        let failure = Prepared::acquire_using(&plan, &lock, &cache, |_| url.clone());
        assert!(failure.err().unwrap().to_string().contains("corrupt or unsafe cache"));
    }

    #[test]
    fn legacy_v1_patched_lock_replaces_patched_output_with_unpatched_archive() {
        let temp = tempfile::tempdir().unwrap();
        let unpatched_php = b"<?php\n/*\nPlugin Name: MCP Adapter\nVersion: 0.7.1\n*/\n// unpatched\n";
        let mut writer = zip::ZipWriter::new(std::io::Cursor::new(Vec::new()));
        writer
            .start_file("mcp-adapter/mcp-adapter.php", zip::write::SimpleFileOptions::default())
            .unwrap();
        writer.write_all(unpatched_php).unwrap();
        let zip_bytes = writer.finish().unwrap().into_inner();
        let archive_sha = crate::wp_plugins::digest(&zip_bytes);

        let cache = temp.path().join("cache");
        std::fs::create_dir_all(&cache).unwrap();
        std::fs::write(cache.join(format!("{archive_sha}.zip")), &zip_bytes).unwrap();

        // Simulate an existing output directory holding a previously patched mcp-adapter tree
        // alongside a legacy version 1 lock recording that patched tree digest.
        let output = temp.path().join("plugins");
        let existing = output.join("mcp-adapter");
        std::fs::create_dir_all(&existing).unwrap();
        std::fs::write(
            existing.join("mcp-adapter.php"),
            b"<?php\n/*\nPlugin Name: MCP Adapter\nVersion: 0.7.1\n*/\n// legacy patched\n",
        )
        .unwrap();
        let patched_tree_sha = archive::tree_digest(&existing).unwrap();

        let lock = temp.path().join("wp-plugins.lock.json");
        let v1_lock = serde_json::to_vec_pretty(&Lock {
            version: 1,
            plugins: vec![Dependency {
                slug: "mcp-adapter".into(),
                version: "0.7.1".into(),
                plugin_data: Resource::WordPress {
                    slug: "mcp-adapter.0.7.1.zip".into(),
                },
                sha256: archive_sha.clone(),
                requires: vec![],
                tree_sha256: patched_tree_sha.clone(),
            }],
        })
        .unwrap();
        std::fs::write(&lock, &v1_lock).unwrap();

        let config = crate::wp_plugins::parse(serde_json::json!({"mcp-adapter": "0.7.1"})).unwrap();
        let plan = crate::wp_plugins::resolve(&config, &[]).unwrap();

        let unreachable_url = |_: &Resource| "http://127.0.0.1:1/unreachable.zip".to_string();
        let mut upgraded = Prepared::acquire_using(&plan, &lock, &cache, unreachable_url).unwrap();
        assert!(
            upgraded.trees()[0].directory.is_some(),
            "v1 lock must re-extract rather than trusting legacy treeSha256"
        );
        let unpatched_tree_sha = upgraded.trees()[0].dependency.tree_sha256.clone();
        assert_ne!(unpatched_tree_sha, patched_tree_sha);

        // Local edits on top of the legacy patched output must still be refused.
        let local_edit = existing.join("local.txt");
        std::fs::write(&local_edit, "user change").unwrap();
        let refused = upgraded.install_into(&output).unwrap_err();
        assert!(refused.to_string().contains("locally modified"), "{refused}");
        std::fs::remove_file(&local_edit).unwrap();

        upgraded.install_into(&output).unwrap();
        assert_eq!(
            std::fs::read(existing.join("mcp-adapter.php")).unwrap(),
            unpatched_php,
            "existing patched output directory must be replaced with the unpatched archive"
        );
        assert_eq!(archive::tree_digest(&existing).unwrap(), unpatched_tree_sha);

        let v2_bytes = upgraded.lock_bytes().unwrap();
        let v2_lock: Lock = serde_json::from_slice(&v2_bytes).unwrap();
        assert_eq!(v2_lock.version, LOCK_VERSION);
        assert_eq!(v2_lock.plugins[0].tree_sha256, unpatched_tree_sha);
        std::fs::write(&lock, &v2_bytes).unwrap();

        // Once upgraded to version 2, subsequent builds keep the unpatched tree without extracting.
        let mut next = Prepared::acquire_using(&plan, &lock, &cache, unreachable_url).unwrap();
        assert!(next.trees()[0].directory.is_none());
        next.install_into(&output).unwrap();
        assert_eq!(next.lock_bytes().unwrap(), v2_bytes);
    }
}
