//! The project's compile-time file boundary: one canonical root, and reads that stay below it.
//!
//! Import resolution fences each import on its canonical target (`loader::fence`), and an installed
//! package may legitimately live above the project (a workspace's hoisted `node_modules`). Everything
//! else the build finds or reads by walking the project (route and module discovery, `page.md`
//! bodies, `public/`, the migration ledger, the locks) goes through a [`ProjectRoot`]: the target's
//! canonical path must be the root or below it, so a symlink that leads out of the project is refused
//! by name instead of shipping or compiling a file from elsewhere on the machine. A symlink that stays
//! inside the project is followed.

use crate::loader::Fs;
use std::{
    collections::HashSet,
    io,
    path::{Path, PathBuf},
};

/// A project directory, canonicalized once.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ProjectRoot {
    real: PathBuf,
}

impl ProjectRoot {
    /// The project at `root`, canonicalized through `fs`.
    pub fn new(fs: &dyn Fs, root: &Path) -> io::Result<Self> {
        let real = fs
            .canonicalize(root)
            .map_err(|e| io::Error::new(e.kind(), format!("{}: {e}", root.display())))?;
        Ok(Self { real })
    }

    /// The canonical project directory.
    pub fn real(&self) -> &Path {
        &self.real
    }

    /// `path` resolved through every symlink on the way, or an error naming it when that leaves the
    /// project.
    pub fn contain(&self, fs: &dyn Fs, path: &Path) -> io::Result<PathBuf> {
        let real = fs
            .canonicalize(path)
            .map_err(|e| io::Error::new(e.kind(), format!("{}: {e}", path.display())))?;
        if real.starts_with(&self.real) {
            Ok(real)
        } else {
            Err(io::Error::new(
                io::ErrorKind::PermissionDenied,
                format!(
                    "{} resolves to {}, outside the project {}",
                    path.display(),
                    real.display(),
                    self.real.display()
                ),
            ))
        }
    }

    pub fn read(&self, fs: &dyn Fs, path: &Path) -> io::Result<Vec<u8>> {
        fs.read(&self.contain(fs, path)?)
    }

    pub fn read_to_string(&self, fs: &dyn Fs, path: &Path) -> io::Result<String> {
        fs.read_to_string(&self.contain(fs, path)?)
    }

    /// The entries of the directory at `dir`, named below `dir` as given (not its canonical path).
    pub fn read_dir(&self, fs: &dyn Fs, dir: &Path) -> io::Result<Vec<PathBuf>> {
        Self::list(fs, dir, &self.contain(fs, dir)?)
    }

    fn list(fs: &dyn Fs, dir: &Path, real: &Path) -> io::Result<Vec<PathBuf>> {
        let entries = fs.read_dir(real)?;
        Ok(entries
            .into_iter()
            .map(|path| dir.join(path.file_name().unwrap_or_default()))
            .collect())
    }

    pub(crate) fn scoped<'a>(&'a self, fs: &'a dyn Fs) -> impl Fs + 'a {
        Scoped { project: self, fs }
    }

    /// Every file below `dir`, as (`/`-separated path below `dir`, path), sorted by that name.
    /// Symlinks inside the project are followed. A directory cannot recur along the same branch.
    pub fn files(&self, fs: &dyn Fs, dir: &Path) -> io::Result<Vec<(String, PathBuf)>> {
        let mut out = Vec::new();
        self.walk(fs, dir, dir, &mut HashSet::new(), &mut out)?;
        out.sort();
        Ok(out)
    }

    fn walk(
        &self,
        fs: &dyn Fs,
        base: &Path,
        dir: &Path,
        ancestors: &mut HashSet<PathBuf>,
        out: &mut Vec<(String, PathBuf)>,
    ) -> io::Result<()> {
        let real = self.contain(fs, dir)?;
        if !ancestors.insert(real.clone()) {
            return Ok(());
        }
        for path in Self::list(fs, dir, &real)? {
            let target = self.contain(fs, &path)?;
            if fs.is_dir(&target) {
                self.walk(fs, base, &path, ancestors, out)?;
            } else {
                let rel = path
                    .strip_prefix(base)
                    .expect("below dir")
                    .to_string_lossy()
                    .replace('\\', "/");
                out.push((rel, path));
            }
        }
        ancestors.remove(&real);
        Ok(())
    }
}

struct Scoped<'a> {
    project: &'a ProjectRoot,
    fs: &'a dyn Fs,
}

impl Fs for Scoped<'_> {
    fn read_dir(&self, path: &Path) -> io::Result<Vec<PathBuf>> {
        self.project.read_dir(self.fs, path)
    }
    fn read_to_string(&self, path: &Path) -> io::Result<String> {
        self.project.read_to_string(self.fs, path)
    }
    fn read(&self, path: &Path) -> io::Result<Vec<u8>> {
        self.project.read(self.fs, path)
    }
    fn canonicalize(&self, path: &Path) -> io::Result<PathBuf> {
        self.project.contain(self.fs, path)
    }
    fn is_symlink(&self, path: &Path) -> bool {
        self.fs.is_symlink(path)
    }
    fn is_file(&self, path: &Path) -> bool {
        self.fs.is_file(path)
    }
    fn is_dir(&self, path: &Path) -> bool {
        self.fs.is_dir(path)
    }
    fn exists(&self, path: &Path) -> bool {
        self.fs.exists(path)
    }
}

#[cfg(all(test, unix, feature = "cli"))]
mod tests {
    use super::*;
    use crate::loader::Disk;
    use std::os::unix::fs::symlink;

    fn layout() -> (tempfile::TempDir, PathBuf, PathBuf) {
        let tmp = tempfile::tempdir().unwrap();
        let project = tmp.path().join("app");
        let outside = tmp.path().join("outside");
        std::fs::create_dir_all(project.join("public")).unwrap();
        std::fs::create_dir_all(&outside).unwrap();
        std::fs::write(outside.join("secret.txt"), "private").unwrap();
        (tmp, project, outside)
    }

    #[test]
    fn a_symlink_out_of_the_project_is_refused_by_name() {
        let (_tmp, project, outside) = layout();
        symlink(outside.join("secret.txt"), project.join("public/linked.txt")).unwrap();
        let root = ProjectRoot::new(&Disk, &project).unwrap();
        let error = root.read(&Disk, &project.join("public/linked.txt")).unwrap_err();
        assert_eq!(error.kind(), io::ErrorKind::PermissionDenied);
        assert!(error.to_string().contains("linked.txt"), "{error}");
        assert!(error.to_string().contains("outside the project"), "{error}");
    }

    #[test]
    fn a_symlinked_parent_folder_out_of_the_project_is_refused() {
        let (_tmp, project, outside) = layout();
        symlink(&outside, project.join("public/shared")).unwrap();
        let root = ProjectRoot::new(&Disk, &project).unwrap();
        assert!(root.read(&Disk, &project.join("public/shared/secret.txt")).is_err());
        assert!(root.read_dir(&Disk, &project.join("public/shared")).is_err());
        assert!(root.files(&Disk, &project.join("public")).is_err());
    }

    #[test]
    fn symlinks_inside_the_project_are_followed_and_cycles_end() {
        let (_tmp, project, _outside) = layout();
        std::fs::create_dir_all(project.join("assets/img")).unwrap();
        std::fs::write(project.join("assets/img/a.png"), "png").unwrap();
        symlink(project.join("assets/img"), project.join("public/img")).unwrap();
        symlink(project.join("assets/img"), project.join("public/pictures")).unwrap();
        symlink(project.join("public"), project.join("public/loop")).unwrap();
        let root = ProjectRoot::new(&Disk, &project).unwrap();
        let files = root.files(&Disk, &project.join("public")).unwrap();
        let names: Vec<&str> = files.iter().map(|(rel, _)| rel.as_str()).collect();
        assert_eq!(names, ["img/a.png", "pictures/a.png"]);
        assert_eq!(root.read(&Disk, &files[0].1).unwrap(), b"png");
    }

    #[test]
    fn a_project_reached_through_a_symlink_is_its_real_directory() {
        let (tmp, project, _outside) = layout();
        std::fs::write(project.join("public/a.txt"), "a").unwrap();
        let alias = tmp.path().join("alias");
        symlink(&project, &alias).unwrap();
        let root = ProjectRoot::new(&Disk, &alias).unwrap();
        assert_eq!(root.real(), project.canonicalize().unwrap());
        assert_eq!(root.read(&Disk, &alias.join("public/a.txt")).unwrap(), b"a");
    }

    #[test]
    fn a_directory_alias_preserves_the_logical_names_of_its_entries() {
        let (_tmp, project, _outside) = layout();
        let public = project.join("public");
        std::fs::write(public.join("index.txt"), "index").unwrap();
        let alias = project.join("assets");
        symlink(&public, &alias).unwrap();

        let root = ProjectRoot::new(&Disk, &project).unwrap();
        assert_eq!(root.read_dir(&Disk, &alias).unwrap(), [alias.join("index.txt")]);
    }
}
