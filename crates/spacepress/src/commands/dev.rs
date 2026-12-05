//! The local WordPress lifecycle. Studio supplies native PHP, WordPress, SQLite and WP-CLI.
use std::path::{Path, PathBuf};
use std::process::{Command, ExitCode};

const STUDIO: &str = "wp-studio@2.5.0";
const NO_SITE: &str = "No dev site is running for this project.";
const TOOLS: &[(&str, &str)] = &[
    ("frontend.mjs", include_str!("../../scripts/dev/frontend.mjs")),
    ("studio.mjs", include_str!("../../scripts/dev/studio.mjs")),
    (
        "studio-download.mjs",
        include_str!("../../scripts/dev/studio-download.mjs"),
    ),
    ("setup.php", include_str!("../../scripts/dev/setup.php")),
    ("live.mjs", include_str!("../../scripts/dev/live.mjs")),
    ("live-client.js", include_str!("../../scripts/dev/live-client.js")),
];

fn runner() -> Result<PathBuf, String> {
    use sha2::{Digest, Sha256};
    let cache = std::env::var_os("XDG_CACHE_HOME")
        .filter(|s| !s.is_empty())
        .map(PathBuf::from)
        .or_else(|| std::env::var_os("LOCALAPPDATA").map(PathBuf::from))
        .or_else(|| std::env::var_os("HOME").map(|p| PathBuf::from(p).join(".cache")))
        .ok_or("set XDG_CACHE_HOME to a writable cache directory")?;
    let mut hash = Sha256::new();
    for (name, source) in TOOLS {
        hash.update(name.as_bytes());
        hash.update(source.as_bytes());
    }
    let digest: String = hash.finalize().iter().map(|byte| format!("{byte:02x}")).collect();
    let dir = cache.join("sp/dev").join(&digest[..16]);
    std::fs::create_dir_all(&dir).map_err(|e| e.to_string())?;
    for (name, source) in TOOLS {
        let path = dir.join(name);
        if std::fs::read(&path).is_ok_and(|bytes| bytes == source.as_bytes()) {
            continue;
        }
        let mut tmp = tempfile::NamedTempFile::new_in(&dir).map_err(|e| e.to_string())?;
        std::io::Write::write_all(&mut tmp, source.as_bytes()).map_err(|e| e.to_string())?;
        tmp.persist(path).map_err(|e| e.to_string())?;
    }
    Ok(dir.join("studio.mjs"))
}

#[cfg(target_os = "linux")]
fn require_glibc() -> Result<(), String> {
    // The distributed compiler itself is linked with musl. The Node runtime on PATH
    // tells us whether Studio will run on this system.
    let status = Command::new("node")
        .args([
            "-e",
            "if (!process.report.getReport().header.glibcVersionRuntime) process.exitCode = 42;",
        ])
        .status()
        .map_err(|e| format!("spacepress dev needs Node.js 22+ and npm (npx): {e}"))?;
    match status.code() {
        Some(0) => Ok(()),
        Some(42) => Err(
            "WordPress Studio's PHP needs glibc. spacepress dev is unsupported on Alpine/musl. Use a Debian/Ubuntu-based image or macOS."
                .into(),
        ),
        _ => Err("spacepress dev could not check the Linux runtime with Node.js. Check that Node.js 22+ is working.".into()),
    }
}

fn command(project: &Path, mode: &str) -> Result<Command, String> {
    let mut command = Command::new(if cfg!(windows) { "npx.cmd" } else { "npx" });
    command.args(["--yes", "--package", STUDIO, "--", "node"]);
    command.arg(runner()?).arg(mode).arg(project);
    Ok(command)
}

/// `spacepress export`'s throwaway WordPress (scripts/dev/studio.mjs `export`): its arguments follow.
pub(super) fn export_command() -> Result<Command, String> {
    let mut command = Command::new(if cfg!(windows) { "npx.cmd" } else { "npx" });
    command.args(["--yes", "--package", STUDIO, "--", "node"]);
    command.arg(runner()?).arg("export");
    Ok(command)
}

/// WP-CLI on the project's dev site (`spacepress wp`, and the site commands without `--site`).
pub(super) fn wp_command(project: &Path) -> Result<Command, String> {
    command(project, "wp")
}

/// Credentials go out as Basic auth: to a dev site, plain http only on this machine.
pub(crate) fn secure(url: &str) -> Result<(), String> {
    let parsed = url::Url::parse(url).map_err(|e| format!("dev site URL {url}: {e}"))?;
    let local = matches!(parsed.host_str(), Some("127.0.0.1" | "localhost" | "[::1]"));
    if parsed.scheme() == "https" || parsed.scheme() == "http" && local {
        return Ok(());
    }
    Err(format!(
        "{url} is plain http on another host, so signing in would send an administrator password unencrypted. Serve the dev site over https, or sign in with spacepress login."
    ))
}

/// `user:application-password` of the dev site's first administrator, for the commands that speak
/// HTTP to it (`sync`). Minted with WP-CLI on first use and kept in `.sp/dev/credential.json`, next to
/// the site, for this URL; `fresh` mints a new one (the kept one was refused).
pub(crate) fn credential(project: &Path, url: &str, fresh: bool) -> Result<String, String> {
    secure(url)?;
    let path = project.join(".sp/dev/credential.json");
    if !fresh
        && let Some(kept) = std::fs::read(&path)
            .ok()
            .and_then(|bytes| serde_json::from_slice::<serde_json::Value>(&bytes).ok())
            .filter(|kept| kept["url"] == url)
            .and_then(|kept| {
                kept["credential"]
                    .as_str()
                    .filter(|c| c.contains(':'))
                    .map(String::from)
            })
    {
        return Ok(kept);
    }
    const MARK: &str = "spacepress-credential:";
    let php = format!(
        "$u = get_users(['role' => 'administrator', 'orderby' => 'ID', 'number' => 1])[0] ?? null; \
         if (!$u) {{ fwrite(STDERR, 'no administrator'); exit(1); }} \
         $p = WP_Application_Passwords::create_new_application_password($u->ID, ['name' => 'spacepress cli']); \
         if (is_wp_error($p)) {{ fwrite(STDERR, $p->get_error_message()); exit(1); }} \
         echo PHP_EOL . '{MARK}' . $u->user_login . ':' . $p[0] . PHP_EOL;"
    );
    let output = wp_command(project)?
        .args(["eval", &php])
        .output()
        .map_err(|e| format!("couldn't run WP-CLI on the dev site: {e}"))?;
    let stdout = String::from_utf8_lossy(&output.stdout);
    let credential = stdout
        .lines()
        .find_map(|line| line.trim().strip_prefix(MARK))
        .filter(|_| output.status.success())
        .ok_or_else(|| {
            format!(
                "couldn't create an application password on the dev site: {}",
                String::from_utf8_lossy(&output.stderr).trim()
            )
        })?
        .to_string();
    let text = serde_json::json!({ "url": url, "credential": credential }).to_string() + "\n";
    let mut tmp = tempfile::NamedTempFile::new_in(path.parent().ok_or("no .sp/dev")?).map_err(|e| e.to_string())?;
    std::io::Write::write_all(&mut tmp, text.as_bytes()).map_err(|e| e.to_string())?;
    #[cfg(unix)]
    std::fs::set_permissions(tmp.path(), std::os::unix::fs::PermissionsExt::from_mode(0o600))
        .map_err(|e| e.to_string())?;
    tmp.persist(&path).map_err(|e| e.to_string())?;
    Ok(credential)
}

/// `spacepress dev` has created this project's site: its marker (scripts/dev/studio.mjs) says Studio
/// finished creating it.
pub(crate) fn created(project: &Path) -> bool {
    owner(project).is_some_and(|owner| owner["created"] == true)
}

fn owner(project: &Path) -> Option<serde_json::Value> {
    std::fs::read(project.join(".sp/dev/owner.json"))
        .ok()
        .and_then(|bytes| serde_json::from_slice::<serde_json::Value>(&bytes).ok())
}

fn untouched(project: &Path) -> bool {
    use std::io::ErrorKind;
    let sp = project.join(".sp");
    match std::fs::symlink_metadata(&sp) {
        Err(error) => error.kind() == ErrorKind::NotFound,
        Ok(metadata) if metadata.is_dir() => {
            std::fs::symlink_metadata(sp.join("dev")).is_err_and(|error| error.kind() == ErrorKind::NotFound)
        }
        // Let the runner validate symlinks and other unexpected entries.
        Ok(_) => false,
    }
}

/// Something accepts connections on the site's port. Studio serves the site on localhost.
fn accepts(port: u16) -> bool {
    use std::net::{TcpStream, ToSocketAddrs};
    ("localhost", port).to_socket_addrs().is_ok_and(|mut addresses| {
        addresses.any(|address| TcpStream::connect_timeout(&address, std::time::Duration::from_millis(750)).is_ok())
    })
}

/// The recorded `spacepress dev` process still exists.
fn alive(pid: u64) -> bool {
    if pid == 0 || pid > i32::MAX as u64 {
        return false;
    }
    if cfg!(windows) {
        let pid = pid.to_string();
        Command::new("tasklist.exe")
            .args(["/FI", &format!("PID eq {pid}"), "/FO", "CSV", "/NH"])
            .output()
            .is_ok_and(|output| {
                output.status.success()
                    && String::from_utf8_lossy(&output.stdout)
                        .lines()
                        .filter_map(|line| line.strip_prefix('"')?.split('"').nth(2))
                        .any(|value| value == pid)
            })
    } else {
        // The shell's own `kill`: no program has to be on PATH for it.
        Command::new("/bin/sh")
            .args(["-c", "kill -0 \"$1\"", "sh", &pid.to_string()])
            .stdin(std::process::Stdio::null())
            .stderr(std::process::Stdio::null())
            .status()
            .is_ok_and(|status| status.success())
    }
}

/// The project's dev site as data, for `spacepress dev status --json` and `spacepress mcp`'s `dev_status`.
/// `state` is `none` (unregistered), `starting`, `stopped` or `running`. `starting` is a `spacepress dev`
/// process that holds the site but has not reported it ready (SpacePress answering) yet, even when
/// Studio already serves the port. `failed` marks a start that ended before
/// registration. `watching` says whether a `spacepress dev`
/// process is rebuilding it on save, and `pid` is that process. `error` is that process's last build
/// when it failed (`message`, and the compiler's `diagnostics`), so a running site that does not
/// serve the current source says so; it is null after a build that succeeded. `project` is canonical.
///
/// It reads `.sp/dev/state.json`, which `spacepress dev` writes when the site is up, and checks the
/// port and the process itself, so it does not start Studio. A site started by a compiler from
/// before that file is asked of Studio.
pub(super) fn status(project: &Path) -> Result<serde_json::Value, String> {
    status_with(project, |mut studio| {
        studio
            .stdin(std::process::Stdio::null())
            .output()
            .map_err(|e| format!("spacepress needs Node.js 22+ and npm (npx) for the dev site: {e}"))
    })
}

/// [`status`], with `run` running Studio's own status when the project has no state file (a site
/// started by a compiler from before it). `spacepress mcp` passes a runner bounded by its timeout and
/// cancellation.
pub(super) fn status_with(
    project: &Path,
    run: impl FnOnce(Command) -> Result<std::process::Output, String>,
) -> Result<serde_json::Value, String> {
    use serde_json::{Value, json};
    let dir = project.join(".sp/dev");
    let read = |name: &str| {
        std::fs::read(dir.join(name))
            .ok()
            .and_then(|bytes| serde_json::from_slice::<Value>(&bytes).ok())
    };
    let owner = owner(project).unwrap_or_default();
    let mut no_site = json!({ "state": "none", "start": "spacepress dev" });
    if owner["created"] != true {
        if owner["created"] == false
            && !read("session.json")
                .and_then(|session| session["pid"].as_u64())
                .is_some_and(alive)
        {
            no_site["failed"] = json!(true);
        }
        return Ok(no_site);
    }
    // The process starting the site now, if any: it holds the session until it exits.
    let session = read("session.json")
        .and_then(|session| session["pid"].as_u64())
        .filter(|pid| alive(*pid));
    let report =
        |url: &str, port: u16, running: bool, pid: Option<u64>, [log, error]: [Value; 2], versions: [&Value; 2]| {
            json!({
                "state": if running { "running" } else { "stopped" },
                "url": url,
                "port": port,
                "admin": format!("{url}/wp-admin/"),
                "site": dir.join("wordpress"),
                "watching": running && pid.is_some(),
                "pid": pid,
                "log": log,
                "error": error,
                "wordpress": versions[0],
                "php": versions[1],
            })
        };
    let state = read("state.json").filter(|state| state["version"] == 1);
    // A live session that did not write the state file is a start in progress: Studio may already
    // answer on the port while SpacePress is still being installed and configured.
    // (A watcher from before `session` was recorded names itself as `pid`.)
    let ready = |pid: u64| {
        state
            .as_ref()
            .is_some_and(|s| s["session"].as_u64().or(s["pid"].as_u64()) == Some(pid))
    };
    if let Some(starting) = session.filter(|pid| !ready(*pid)) {
        let url = state.as_ref().and_then(|s| s["url"].as_str());
        return Ok(json!({
            "state": "starting",
            "url": url,
            "port": state.as_ref().map_or(Value::Null, |s| s["port"].clone()),
            "admin": url.map(|url| format!("{url}/wp-admin/")),
            "site": dir.join("wordpress"),
            "watching": false,
            "pid": starting,
            "log": Value::Null,
            "error": Value::Null,
            "wordpress": state.as_ref().map_or(Value::Null, |s| s["wordpress"].clone()),
            "php": state.as_ref().map_or(Value::Null, |s| s["php"].clone()),
        }));
    }
    if let Some(state) = state
        && let (Some(url), Some(port)) = (state["url"].as_str(), state["port"].as_u64())
        && let Ok(port) = u16::try_from(port)
    {
        let pid = state["pid"].as_u64().filter(|pid| alive(*pid));
        // The log and the build error are the recorded process's: nothing is said of one that is gone.
        let of_process = if pid.is_some() {
            [state["log"].clone(), state["error"].clone()]
        } else {
            [Value::Null, Value::Null]
        };
        return Ok(report(
            url,
            port,
            accepts(port),
            pid,
            of_process,
            [&state["wordpress"], &state["php"]],
        ));
    }
    let mut command = command(project, "status")?;
    command.arg("--json");
    let out = run(command)?;
    let studio: Value = serde_json::from_slice(&out.stdout).unwrap_or_default();
    if out.status.success() && studio["state"] == "none" {
        return Ok(no_site);
    }
    let Some(url) = studio["siteUrl"].as_str().filter(|_| out.status.success()) else {
        let said = String::from_utf8_lossy(&out.stderr);
        return Err(format!(
            "cannot read the dev site's status: {}",
            said.lines().rev().find(|l| !l.trim().is_empty()).unwrap_or("no output")
        ));
    };
    let url = url.trim_end_matches('/');
    let port = url::Url::parse(url)
        .ok()
        .and_then(|url| url.port_or_known_default())
        .unwrap_or(80);
    Ok(report(
        url,
        port,
        studio["isOnline"] == true,
        None,
        [Value::Null, Value::Null],
        [&studio["wpVersion"], &studio["phpVersion"]],
    ))
}

/// Whether a coding agent, not a person at a terminal, started this command: the output is not a
/// terminal and one of the variables agents set for the commands they run is present. `CI` wins:
/// a pipeline that runs `spacepress dev` as a step waits on it. Answers with the variable that decided.
fn agent_drives(terminal: bool, env: impl Fn(&str) -> Option<String>) -> Option<&'static str> {
    let set = |name: &str| env(name).is_some_and(|value| !matches!(value.as_str(), "" | "0" | "false"));
    if terminal || set("CI") {
        return None;
    }
    ["CLAUDECODE", "CODEX_SANDBOX", "AI_AGENT", "AGENT"]
        .into_iter()
        .find(|name| set(name))
}

/// The dev site's URL, for the commands that speak HTTP (`sync`) when `--site` is absent.
pub(super) fn url(project: &Path) -> Result<String, String> {
    let project = project
        .canonicalize()
        .map_err(|e| format!("{}: {e}", project.display()))?;
    let status = status(&project)?;
    match status["url"].as_str() {
        Some(url) if status["state"] == "running" => Ok(url.to_string()),
        _ if status["state"] == "starting" => Err(
            "the dev site is still starting; wait for spacepress dev to print its address, then run this again".into(),
        ),
        _ => Err("the dev site is not running; start it with spacepress dev, or pass --site <url>".into()),
    }
}

pub(super) fn run(args: &crate::cli::Args) -> ExitCode {
    let result = (|| -> Result<ExitCode, String> {
        let project = args
            .project
            .canonicalize()
            .map_err(|e| format!("{}: {e}", args.project.display()))?;
        let mode = args.rest.first().map(String::as_str).unwrap_or("start");
        if mode == "status" && args.json {
            println!("{}", status(&project)?);
            return Ok(ExitCode::SUCCESS);
        }
        if matches!(mode, "status" | "stop") && untouched(&project) {
            if mode == "status" {
                println!("{NO_SITE} Start it with spacepress dev.");
            } else {
                println!("{NO_SITE}");
            }
            return Ok(ExitCode::SUCCESS);
        }
        #[cfg(target_os = "linux")]
        if mode == "start" {
            require_glibc()?;
        }
        let mut command = command(&project, mode)?;
        if mode == "start" {
            // The watcher is a grandchild (npx, a shell, node) that a signal to this process never
            // reaches. It checks that this process still exists, and stops WordPress when it is gone.
            command.env("SP_DEV_PARENT", std::process::id().to_string());
            // Vite serves the browser entries from the build the compiler ships (scripts/dev/frontend.mjs).
            let disk = crate::loader::Disk;
            let (enabled, serve_entries) = crate::project_root::ProjectRoot::new(&disk, &project)
                .ok()
                .map(|root| {
                    let scoped = root.scoped(&disk);
                    let browser = crate::layout::Browser::from_fs(&scoped, &project.join(crate::layout::CONFIG))
                        .ok()
                        .unwrap_or_default();
                    let enabled = browser.on() || crate::loader::frontend_enabled(&scoped, &project).unwrap_or(false);
                    let serve_entries = browser.on() || project.join(".sp/frontend-dev.json").is_file();
                    (enabled, serve_entries)
                })
                .unwrap_or((false, false));
            let layout = crate::layout::Layout::from_project(&project).unwrap_or_default();
            if enabled {
                command
                    .env("SP_FRONTEND_DIR", layout.root())
                    .env("SP_DEV_FRONTEND", "1");
                if !args.no_watch && serve_entries {
                    let module = crate::frontend::module_url().map_err(|d| d.message.clone())?;
                    command.env("SP_FRONTEND_MODULE", module);
                }
            }
            command
                .arg(std::env::current_exe().map_err(|e| e.to_string())?)
                .arg(args.out.clone().unwrap_or_else(|| project.join(layout.wp_content())))
                .arg(args.port.to_string());
            if args.no_watch {
                command.arg("--no-watch");
            } else if args.detach {
                command.arg("--detach");
            } else if !args.foreground {
                use std::io::IsTerminal as _;
                let agent = agent_drives(std::io::stdout().is_terminal(), |name| std::env::var(name).ok());
                if let Some(variable) = agent {
                    eprintln!(
                        "spacepress dev: running in the background, because {variable} is set and the output is not a terminal; --foreground keeps it attached"
                    );
                    command.arg("--detach");
                }
            }
            if args.allow_destructive {
                command.arg("--allow-destructive");
            }
            if let Some(url) = &args.dev_url {
                command.arg(format!("--url={url}"));
            }
            if let Some(host) = &args.dev_host {
                command.arg(format!("--host={host}"));
            }
        }
        let status = command
            .status()
            .map_err(|e| format!("spacepress dev needs Node.js 22+ and npm (npx): {e}"))?;
        Ok(ExitCode::from(status.code().unwrap_or(1).clamp(0, 255) as u8))
    })();
    match result {
        Ok(code) => code,
        Err(error) => {
            eprintln!("error: {error}");
            ExitCode::from(1)
        }
    }
}

#[cfg(test)]
mod tests {
    use super::agent_drives;

    #[test]
    fn dev_credentials_never_go_to_another_host_over_plain_http() {
        let project = std::env::temp_dir().join("spacepress-dev-credential-guard");
        for url in ["http://192.168.1.5:8881", "http://example.test"] {
            let error = super::credential(&project, url, false).unwrap_err();
            assert!(error.contains("plain http on another host"), "{url}: {error}");
        }
    }

    #[test]
    fn only_an_agent_without_a_terminal_and_outside_ci_puts_dev_in_the_background() {
        let env = |pairs: &'static [(&'static str, &'static str)]| {
            move |name: &str| {
                pairs
                    .iter()
                    .find(|(key, _)| *key == name)
                    .map(|(_, value)| value.to_string())
            }
        };
        assert_eq!(agent_drives(false, env(&[("CLAUDECODE", "1")])), Some("CLAUDECODE"));
        assert_eq!(
            agent_drives(false, env(&[("CODEX_SANDBOX", "seatbelt")])),
            Some("CODEX_SANDBOX")
        );
        assert_eq!(
            agent_drives(false, env(&[("AI_AGENT", "some-agent")])),
            Some("AI_AGENT")
        );
        assert_eq!(
            agent_drives(false, env(&[("AGENT", "1"), ("CI", "false")])),
            Some("AGENT")
        );
        // A person's terminal, a pipe with no agent, and a pipeline all stay attached.
        assert_eq!(agent_drives(true, env(&[("CLAUDECODE", "1")])), None);
        assert_eq!(agent_drives(false, env(&[])), None);
        assert_eq!(agent_drives(false, env(&[("CLAUDECODE", "1"), ("CI", "true")])), None);
        assert_eq!(agent_drives(false, env(&[("AGENT", "0")])), None);
        assert_eq!(agent_drives(false, env(&[("AGENT", "")])), None);
    }
}
