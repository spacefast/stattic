use flate2::{write::GzEncoder, Compression};
use sha2::{Digest, Sha256};
use std::{
    fs,
    io::Write,
    path::{Path, PathBuf},
};

fn is_notice_file(name: &str) -> bool {
    let lower = name.to_ascii_lowercase();
    [
        "license",
        "licence",
        "copying",
        "notice",
        "copyright",
        "authors",
    ]
    .iter()
    .any(|prefix| {
        lower == *prefix
            || lower
                .strip_prefix(prefix)
                .is_some_and(|rest| rest.starts_with('.') || rest.starts_with('-'))
    })
}

/// Mirrors `spacepress::runtime_assets::should_skip` so the embedded runtime tree
/// shipped inside `stattic-runtime` matches the SpacePress compiler's own runtime tree.
fn should_skip(rel: &Path, name: &str) -> bool {
    let vendor = rel
        .components()
        .any(|part| part.as_os_str() == "vendor-prefixed");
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

fn collect(dir: &Path, root: &Path, out: &mut Vec<(String, PathBuf)>) {
    let mut entries: Vec<_> = fs::read_dir(dir)
        .unwrap_or_else(|e| panic!("read {}: {e}", dir.display()))
        .map(|entry| entry.expect("dir entry"))
        .collect();
    entries.sort_by_key(|entry| entry.file_name());
    for entry in entries {
        let path = entry.path();
        let kind = entry.file_type().expect("file type");
        let name = entry.file_name();
        let name_str = name.to_string_lossy();
        let rel = path.strip_prefix(root).expect("under runtime root");
        if should_skip(rel, &name_str) {
            continue;
        }
        assert!(
            !kind.is_symlink(),
            "refusing symlink in SpacePress runtime tree: {}",
            path.display()
        );
        if kind.is_dir() {
            println!("cargo:rerun-if-changed={}", path.display());
            collect(&path, root, out);
        } else if kind.is_file() {
            println!("cargo:rerun-if-changed={}", path.display());
            let rel_str = rel.to_string_lossy().replace('\\', "/");
            out.push((rel_str, path));
        }
    }
}

fn main() {
    println!("cargo:rerun-if-changed=build.rs");
    if std::env::var("CARGO_CFG_TARGET_FAMILY").as_deref() == Ok("wasm") {
        return;
    }

    let manifest_dir = PathBuf::from(std::env::var("CARGO_MANIFEST_DIR").expect("manifest dir"));
    let spacepress_dir = manifest_dir.join("../spacepress");
    let runtime_root = spacepress_dir.join("runtime");
    let source_json = spacepress_dir.join("SOURCE.json");
    println!("cargo:rerun-if-changed={}", source_json.display());
    println!("cargo:rerun-if-changed={}", runtime_root.display());

    let mut files = Vec::new();
    collect(&runtime_root, &runtime_root, &mut files);
    files.sort_by(|left, right| left.0.cmp(&right.0));

    let out_dir = PathBuf::from(std::env::var("OUT_DIR").expect("out dir"));
    let archive_path = out_dir.join("spacepress-runtime.bin.gz");
    let sha_path = out_dir.join("spacepress-runtime.sha256");

    let mut hash = Sha256::new();
    let mut encoder = GzEncoder::new(Vec::new(), Compression::default());
    for (rel, abs) in &files {
        let bytes = fs::read(abs).unwrap_or_else(|e| panic!("read {}: {e}", abs.display()));
        let rel_bytes = rel.as_bytes();
        let rel_len = u32::try_from(rel_bytes.len())
            .expect("runtime path fits in u32")
            .to_le_bytes();
        let body_len = u32::try_from(bytes.len())
            .expect("runtime file fits in u32")
            .to_le_bytes();
        for slice in [&rel_len[..], rel_bytes, &body_len[..], &bytes[..]] {
            hash.update(slice);
            encoder.write_all(slice).expect("encode runtime entry");
        }
    }
    let compressed = encoder.finish().expect("finish gzip stream");
    let digest = format!("{:x}", hash.finalize());

    fs::write(&archive_path, compressed).expect("write spacepress-runtime.bin.gz");
    fs::write(&sha_path, digest).expect("write spacepress-runtime.sha256");
}
