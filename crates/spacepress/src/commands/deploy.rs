//! Local lifecycle adapter. The PHP tool is also runnable without CLI registration.
use std::io::Write;
use std::process::{Command, ExitCode};

/// Build calls this in its private stage before publishing the artifact directory.
pub(crate) fn write_metadata(stage: &std::path::Path, built: &crate::pipeline::Built) -> std::io::Result<()> {
    let value = serde_json::json!({
        "version": 1,
        "snapshot": built.snapshot,
        "destructiveChanges": built.warnings,
    });
    crate::emit::write(
        &stage.join("spacepress-deployment.json"),
        serde_json::to_vec_pretty(&value)?,
    )?;
    Ok(())
}

/// `spacepress deploy <mode> …`: the offline adapter (runtime/SpacePress/Deployment/Local.php) on its own PHP.
pub(crate) fn adapter(args: &[String]) -> ExitCode {
    let result = (|| -> std::io::Result<ExitCode> {
        let directory = tempfile::tempdir()?;
        {
            let mut entry = std::fs::File::create(directory.path().join("entry.php"))?;
            entry.write_all(include_bytes!("../../scripts/deploy/local.php"))?;
        }
        for (name, rel) in [
            ("Json.php", "SpacePress/Json.php"),
            ("Env.php", "SpacePress/Env.php"),
            ("Artifact.php", "SpacePress/Deployment/Artifact.php"),
            ("Local.php", "SpacePress/Deployment/Local.php"),
        ] {
            let bytes = crate::emit::runtime_file(rel)?.ok_or_else(|| {
                std::io::Error::new(std::io::ErrorKind::NotFound, format!("missing runtime asset: {rel}"))
            })?;
            let mut file = std::fs::File::create(directory.path().join(name))?;
            file.write_all(&bytes)?;
        }
        let status = Command::new(std::env::var_os("SP_DEPLOY_PHP").unwrap_or_else(|| "php".into()))
            .arg(directory.path().join("entry.php"))
            .args(args)
            .status()?;
        Ok(ExitCode::from(status.code().unwrap_or(1).clamp(0, 255) as u8))
    })();
    result.unwrap_or_else(|e| {
        println!(
            "{}",
            serde_json::json!({"error": {
                "code": "deployment_adapter_unavailable",
                "message": format!(
                    "Could not start the local adapter ({e}); verify PHP 8.2+, SQLite3, ZipArchive, a writable temporary directory, and that the SpacePress PHP runtime is available."
                )
            }})
        );
        ExitCode::from(1)
    })
}
