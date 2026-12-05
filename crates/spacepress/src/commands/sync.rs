//! `spacepress sync` (design §5.4).
//!
//! ```text
//! spacepress sync [dir] [--site <url>] [--only c1,c2] [--check] [--no-commit] [--json]
//! spacepress sync --pr [dir] [--site <url>] [--repo owner/name] [--base branch]
//! spacepress sync status [dir] --site …     what a sync would do; writes nothing
//! spacepress sync resolve <uid> [dir] --site …
//! ```
//!
//! Without `--site`, the project's running dev site. The credential is the one `spacepress login`
//! stored for the site, or `SP_APP_PASSWORD` / `SP_TOKEN` in the environment (`remote::sign_in`); the
//! dev site needs neither: an administrator's application password is minted for it (`dev::credential`).
//!
//! `--adopt` only records a base where a file and its record already agree (`spacepress dev` runs it
//! once the site is up, so seeded records start out agreed on); it changes no file and nothing on the site.
//!
//! `--pr` runs on a fresh worktree of the default branch and opens or updates one pull request with
//! the result (see `sync::pr`); it needs `GITHUB_TOKEN`.
//!
//! Exit status is 0 for success, 1 for sync errors, 2 for pending changes or conflicts under
//! `--check`, 3 for usage or setup errors, 4 for authentication failures, and 5 for unresolved
//! conflicts after applying a local sync (`--pr` reports them in its pull request and exits 0).

use crate::sync::apply::{self, Options};
use crate::sync::client::{Client, Credential};
use crate::sync::{Report, git, pr};
use serde_json::json;
use std::collections::BTreeMap;
use std::path::{Path, PathBuf};
use std::process::ExitCode;
use std::time::{Duration, Instant, SystemTime};

const USAGE: &str = "usage: spacepress sync [status | resolve <uid>] [dir] [--site <url>] [--only c1,c2] [--check] [--adopt] [--no-commit] [--watch] [--interval <seconds>] [--json]\n       spacepress sync --pr [dir] [--site <url>] [--repo owner/name] [--base branch] [--json]";

struct Flags {
    mode: Mode,
    project: PathBuf,
    site: Option<String>,
    only: Option<Vec<String>>,
    check: bool,
    adopt: bool,
    commit: bool,
    watch: bool,
    interval: u64,
    json: bool,
    pr: bool,
    repo: Option<String>,
    base: Option<String>,
}

enum Mode {
    Sync,
    Status,
    Resolve(String),
}

fn parse(args: &[String]) -> Result<Flags, String> {
    let mut flags = Flags {
        mode: Mode::Sync,
        project: PathBuf::from("."),
        site: None,
        only: None,
        check: false,
        adopt: false,
        commit: true,
        watch: false,
        interval: 2,
        json: false,
        pr: false,
        repo: None,
        base: None,
    };
    let mut positional = Vec::new();
    let mut it = args.iter();
    let mut interval_set = false;
    while let Some(a) = it.next() {
        let mut value = |name: &str| it.next().cloned().ok_or(format!("{name} needs a value"));
        match a.as_str() {
            "--site" => flags.site = Some(value("--site")?),
            "--only" => {
                flags.only = Some(
                    value("--only")?
                        .split(',')
                        .map(|s| s.trim().to_string())
                        .filter(|s| !s.is_empty())
                        .collect(),
                )
            }
            "--check" => flags.check = true,
            "--adopt" => flags.adopt = true,
            "--no-commit" => flags.commit = false,
            "--json" => flags.json = true,
            "--pr" => flags.pr = true,
            "--repo" => flags.repo = Some(value("--repo")?),
            "--base" => flags.base = Some(value("--base")?),
            "--watch" => flags.watch = true,
            "--interval" => {
                let raw = value("--interval")?;
                let secs: u64 = raw
                    .parse()
                    .map_err(|_| format!("--interval must be a positive number of seconds, got `{raw}`"))?;
                if secs == 0 {
                    return Err("--interval must be at least 1 second".into());
                }
                flags.interval = secs;
                interval_set = true;
            }
            other if other.starts_with("--") => return Err(format!("unknown flag {other}")),
            other => positional.push(other.to_string()),
        }
    }
    let mut positional = positional.into_iter();
    match positional.next() {
        Some(p) if p == "status" => flags.mode = Mode::Status,
        Some(p) if p == "resolve" => {
            flags.mode = Mode::Resolve(positional.next().ok_or("resolve needs the uid of the conflict")?)
        }
        Some(p) => flags.project = PathBuf::from(p),
        None => {}
    }
    if let Some(p) = positional.next() {
        flags.project = PathBuf::from(p);
    }
    if positional.next().is_some() {
        return Err("too many arguments".into());
    }
    if flags.check && matches!(flags.mode, Mode::Resolve(_)) {
        return Err("resolve writes both sides; it has no --check (spacepress sync --check shows the conflict)".into());
    }
    if flags.pr && (flags.check || !flags.commit || !matches!(flags.mode, Mode::Sync)) {
        return Err(
            "--pr runs a sync and opens a pull request; it takes no --check, --no-commit, status or resolve".into(),
        );
    }
    if flags.pr && flags.only.is_some() {
        // The pull request is rebuilt from every synced kind; with some left out, their changes would
        // drop out of it.
        return Err("--pr syncs every kind; it takes no --only".into());
    }
    if flags.adopt && (flags.check || flags.pr || !matches!(flags.mode, Mode::Sync)) {
        return Err("--adopt only records agreed bases; it takes no --check, --pr, status or resolve".into());
    }
    if flags.watch && (flags.check || flags.pr || flags.adopt || !matches!(flags.mode, Mode::Sync)) {
        return Err("--watch syncs continuously; it takes no --check, --pr, --adopt, status or resolve".into());
    }
    if interval_set && !flags.watch {
        return Err("--interval goes with --watch".into());
    }
    if !flags.pr && (flags.repo.is_some() || flags.base.is_some()) {
        return Err("--repo and --base go with --pr".into());
    }
    Ok(flags)
}

#[derive(Debug, Clone, PartialEq, Eq)]
struct FileStamp {
    len: u64,
    modified: Option<SystemTime>,
}

/// Captures a lightweight snapshot of local files under `dirs` so `--watch` can trigger an
/// immediate sync pass when any synced file is created, edited, or deleted.
fn snapshot_dirs(dirs: &[PathBuf]) -> BTreeMap<PathBuf, FileStamp> {
    let mut out = BTreeMap::new();
    for dir in dirs {
        collect_dir(dir, &mut out);
    }
    out
}

fn collect_dir(dir: &Path, out: &mut BTreeMap<PathBuf, FileStamp>) {
    let Ok(entries) = std::fs::read_dir(dir) else {
        return;
    };
    for entry in entries.flatten() {
        let path = entry.path();
        if let Some(name) = path.file_name().and_then(|n| n.to_str())
            && name.starts_with('.')
        {
            continue;
        }
        let Ok(meta) = entry.metadata() else {
            continue;
        };
        if meta.is_dir() {
            collect_dir(&path, out);
        } else if meta.is_file() {
            out.insert(
                path,
                FileStamp {
                    len: meta.len(),
                    modified: meta.modified().ok(),
                },
            );
        }
    }
}

fn render_output(
    flags: &Flags,
    check: bool,
    report: &Report,
    result: &Result<(), String>,
    commit: Option<&str>,
    pr_outcome: Option<&pr::Outcome>,
    code: u8,
) {
    if flags.json {
        let rel: Vec<String> = report.written.iter().map(|p| report.rel(p)).collect();
        let mut body = json!({
            "applied": report.applied, "pending": report.pending, "conflicts": report.conflicts, "refused": report.refused,
            "failed": report.failures, "notes": report.notes, "written": rel, "commit": commit,
        });
        if flags.pr {
            body["pr"] = pr_outcome.map_or(serde_json::Value::Null, |o| {
                json!({
                    "action": o.action,
                    "number": o.pull.as_ref().map(|p| p.number),
                    "url": o.pull.as_ref().map(|p| p.url.clone()),
                    "branch": o.pull.as_ref().map(|p| p.head.clone()),
                    "changes": o.changes,
                })
            });
        }
        match result {
            Ok(()) if code != 1 => println!("{}", json!({"data": body})),
            _ => println!(
                "{}",
                json!({"error": {"detail": result.as_ref().err().cloned().unwrap_or_else(|| report.failures.join("; ")), "data": body}})
            ),
        }
    } else {
        for n in &report.notes {
            println!("· {n}");
        }
        for p in &report.pending {
            println!("~ {p}");
        }
        for r in &report.refused {
            println!("! refused: {r}");
        }
        for c in &report.conflicts {
            println!("✗ conflict: {c}");
        }
        for f in &report.failures {
            eprintln!("✗ {f}");
        }
        if let Err(e) = result {
            eprintln!("✗ {e}");
        }
        let verb = if check { "pending" } else { "applied" };
        let count = if check { report.pending.len() } else { report.applied };
        println!(
            "{count} {verb}, {} conflicts{}",
            report.conflicts.len(),
            commit.map(|_| ", committed").unwrap_or_default()
        );
        if let Some(o) = pr_outcome {
            match (&o.pull, o.action) {
                (_, "none") => println!("no changes for a pull request"),
                (_, "base") => println!("only the sync base changed: pushed to the default branch"),
                (Some(p), action) => println!("pull request {action}: {}", p.url),
                (None, action) => println!("pull request {action}"),
            }
        }
    }
}

fn sync_pass(
    project: &Path,
    client: &Client,
    flags: &Flags,
    options: &Options,
) -> (Report, Result<(), String>, Option<String>, u8) {
    let mut report = Report::new(project);
    let result = match &flags.mode {
        Mode::Resolve(uid) => apply::resolve(project, client, uid, &mut report),
        _ => apply::run(project, client, options, &mut report),
    };
    let mut commit = None;
    if result.is_ok() && !options.check && !flags.adopt && flags.commit && !flags.pr && !report.written.is_empty() {
        let paths = report.written.clone();
        let message = format!(
            "spacepress sync: {} applied, {} conflicts",
            report.applied,
            report.conflicts.len()
        );
        match git::commit(project, &paths, &message) {
            Ok(done) => commit = done.then_some(message),
            Err(e) => report.fail(e),
        }
    }
    let code = match (&result, options.check) {
        _ if report.denied => 4,
        (Err(_), _) => 1,
        _ if !report.failures.is_empty() => 1,
        (_, true)
            if matches!(flags.mode, Mode::Sync) && (!report.pending.is_empty() || !report.conflicts.is_empty()) =>
        {
            2
        }
        (_, false) if !flags.pr && !report.conflicts.is_empty() => 5,
        _ => 0,
    };
    (report, result, commit, code)
}

fn run_watch(project: &Path, site: &str, client: &Client, flags: &Flags, options: &Options) -> ExitCode {
    let (report, result, commit, code) = sync_pass(project, client, flags, options);
    render_output(flags, false, &report, &result, commit.as_deref(), None, code);
    if code == 4 {
        return ExitCode::from(4);
    }
    let mut dirs = apply::watch_dirs(project, client, &flags.only).unwrap_or_else(|_| vec![project.join("content")]);
    let mut snapshot = snapshot_dirs(&dirs);
    let poll_every = Duration::from_secs(flags.interval);
    let tick = Duration::from_millis(250);
    let mut last_sync = Instant::now();
    if !flags.json {
        println!(
            "watching {} against {site} every {}s (Ctrl-C to stop)",
            dirs.iter()
                .map(|d| d.strip_prefix(project).unwrap_or(d).display().to_string())
                .collect::<Vec<_>>()
                .join(", "),
            flags.interval
        );
    }
    loop {
        std::thread::sleep(tick);
        let current = snapshot_dirs(&dirs);
        let local_changed = current != snapshot;
        let remote_due = last_sync.elapsed() >= poll_every;
        if !local_changed && !remote_due {
            continue;
        }
        // Small debounce after a local filesystem edit so multi-file saves settle before syncing.
        if local_changed {
            std::thread::sleep(Duration::from_millis(150));
        }
        let (report, result, commit, code) = sync_pass(project, client, flags, options);
        last_sync = Instant::now();
        if let Ok(updated_dirs) = apply::watch_dirs(project, client, &flags.only) {
            dirs = updated_dirs;
        }
        snapshot = snapshot_dirs(&dirs);
        let noteworthy = result.is_err()
            || report.applied > 0
            || !report.conflicts.is_empty()
            || !report.failures.is_empty()
            || !report.refused.is_empty()
            || !report.written.is_empty();
        if noteworthy {
            render_output(flags, false, &report, &result, commit.as_deref(), None, code);
        }
        if code == 4 {
            return ExitCode::from(4);
        }
    }
}

pub fn run(args: &[String]) -> ExitCode {
    let flags = match parse(args) {
        Ok(f) => f,
        Err(e) => {
            eprintln!("{e}\n{USAGE}");
            return ExitCode::from(3);
        }
    };
    let site = match flags.site.clone() {
        Some(site) => site,
        None => match super::dev::url(&flags.project) {
            Ok(url) => url,
            Err(e) => {
                eprintln!("{e}");
                return ExitCode::from(3);
            }
        },
    };
    let project = flags.project.canonicalize().unwrap_or(flags.project.clone());
    // The project's own dev site needs no `spacepress login`: one is minted for it on first use.
    let dev_site = flags.site.is_none();
    if dev_site && let Err(e) = super::dev::secure(&site) {
        eprintln!("{e}");
        return ExitCode::from(3);
    }
    // Only a missing credential falls back to minting; a misconfigured one (both env vars set) is reported.
    let stored = match super::remote::sign_in(&site) {
        Ok(Some(signed)) => Some(signed.credential),
        Ok(None) if dev_site => None,
        Ok(None) => {
            let e = super::remote::require(&site).err().unwrap_or_default();
            eprintln!("{e}\n{USAGE}\n{}", super::remote::SIGN_IN);
            return ExitCode::from(3);
        }
        Err(e) => {
            eprintln!("{e}\n{USAGE}\n{}", super::remote::SIGN_IN);
            return ExitCode::from(3);
        }
    };
    let minted = stored.is_none();
    let connect = |fresh: bool| -> Result<Client, String> {
        let credential = match &stored {
            Some(credential) => credential.clone(),
            None => Credential::AppPassword(super::dev::credential(&project, &site, fresh)?),
        };
        Client::new(&site, credential)
    };
    let mut client = match connect(false) {
        Ok(c) => c,
        Err(e) => {
            eprintln!("{e}");
            return ExitCode::from(3);
        }
    };
    // A minted password outlives a dev site that was deleted and created again: mint a new one once.
    // An anonymous answer is a refused credential too.
    if minted
        && match client.get("/me") {
            Err(p) => matches!(p.status, 401 | 403),
            Ok(me) => me.is_null(),
        }
    {
        client = match connect(true) {
            Ok(c) => c,
            Err(e) => {
                eprintln!("{e}");
                return ExitCode::from(3);
            }
        };
    }
    // Fail on credentials before touching any file; an anonymous answer from /me is a wrong credential.
    match client.get("/me") {
        Err(p) if matches!(p.status, 401 | 403) => {
            eprintln!("{site}: {}", p.message());
            return ExitCode::from(4);
        }
        Ok(me) if me.is_null() => {
            eprintln!("{site}: the credential signs in as nobody");
            return ExitCode::from(4);
        }
        _ => {}
    }
    let check = flags.check || matches!(flags.mode, Mode::Status);
    let options = Options {
        only: flags.only.clone(),
        check,
        adopt: flags.adopt,
    };
    if flags.watch {
        return run_watch(&project, &site, &client, &flags, &options);
    }
    if flags.pr {
        let settings = pr::Settings {
            repo: flags.repo.clone(),
            base: flags.base.clone(),
            site: site.clone(),
        };
        let (report, result, pr_outcome) = match pr::run(&project, &settings, &mut |dir, report| {
            apply::run(dir, &client, &options, report)
        }) {
            Ok(done) => done,
            Err(e) => {
                if flags.json {
                    println!("{}", json!({"error": {"detail": e}}));
                } else {
                    eprintln!("✗ {e}");
                }
                return ExitCode::from(1);
            }
        };
        let code = match &result {
            _ if report.denied => 4,
            Err(_) => 1,
            _ if !report.failures.is_empty() => 1,
            // `--pr` delivers conflicts as drafts in its pull request, so a scheduled run stays green.
            _ => 0,
        };
        render_output(&flags, check, &report, &result, None, pr_outcome.as_ref(), code);
        return ExitCode::from(code);
    }
    let (report, result, commit, code) = sync_pass(&project, &client, &flags, &options);
    render_output(&flags, check, &report, &result, commit.as_deref(), None, code);
    ExitCode::from(code)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn args(list: &[&str]) -> Vec<String> {
        list.iter().map(|s| (*s).to_string()).collect()
    }

    #[test]
    fn parse_watch_flags_and_reject_invalid_combinations() {
        let f = parse(&args(&["--watch"])).unwrap();
        assert!(f.watch);
        assert_eq!(f.interval, 2);

        let f = parse(&args(&["--watch", "--interval", "5", "--no-commit"])).unwrap();
        assert!(f.watch);
        assert_eq!(f.interval, 5);
        assert!(!f.commit);

        assert!(parse(&args(&["--watch", "--interval", "0"])).is_err());
        assert!(parse(&args(&["--interval", "5"])).is_err());
        assert!(parse(&args(&["--watch", "--check"])).is_err());
        assert!(parse(&args(&["--watch", "--pr"])).is_err());
        assert!(parse(&args(&["--watch", "--adopt"])).is_err());
        assert!(parse(&args(&["status", "--watch"])).is_err());
    }

    #[test]
    fn snapshot_dirs_tracks_changes_and_skips_hidden_entries() {
        let dir = tempfile::tempdir().unwrap();
        let posts = dir.path().join("content/posts");
        std::fs::create_dir_all(&posts).unwrap();
        std::fs::create_dir_all(posts.join(".hidden")).unwrap();
        std::fs::write(posts.join(".hidden/ignored.md"), "ignore").unwrap();

        let s0 = snapshot_dirs(std::slice::from_ref(&posts));
        assert!(s0.is_empty());

        let file = posts.join("hello.md");
        std::fs::write(&file, "first").unwrap();
        let s1 = snapshot_dirs(std::slice::from_ref(&posts));
        assert_eq!(s1.len(), 1);
        assert_ne!(s0, s1);

        std::fs::write(&file, "updated body").unwrap();
        let s2 = snapshot_dirs(std::slice::from_ref(&posts));
        assert_ne!(s1, s2);

        std::fs::remove_file(&file).unwrap();
        let s3 = snapshot_dirs(&[posts]);
        assert!(s3.is_empty());
    }
}
