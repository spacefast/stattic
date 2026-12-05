//! File list markup shared by SpacePress pages and static host-generated file pages.

const ROW: &str = include_str!("../runtime/SpacePress/Render/FileListRow.html");
const LIST: &str = include_str!("../runtime/SpacePress/Render/FileList.html");

/// Render a row for a root-relative file or directory path.
///
/// Enforces the same path rules as `runtime/SpacePress/Render/FileList.php` (leading `/`, no `\`,
/// no ASCII control bytes `0x00..=0x1F` or `0x7F`, and no empty, `.`, or `..` segments), returning
/// an empty string when `path` is invalid.
///
/// Unlike PHP `<FileList>`, which omits paths with a trailing slash, `row` allows at most one
/// trailing `/` so static host-generated listings can render directory rows.
pub fn row(path: &str) -> String {
    let Some(rest) = path.strip_prefix('/') else {
        return String::new();
    };
    if rest.contains('\\') || rest.bytes().any(|byte| byte.is_ascii_control()) {
        return String::new();
    }
    let (trimmed, is_dir) = match rest.strip_suffix('/') {
        Some(trimmed) => (trimmed, true),
        None => (rest, false),
    };
    let segments: Vec<&str> = trimmed.split('/').collect();
    if segments.iter().any(|segment| matches!(*segment, "" | "." | "..")) {
        return String::new();
    }

    let encoded = segments
        .iter()
        .map(|segment| crate::uri::encode_path_segment(segment))
        .collect::<Vec<_>>()
        .join("/");
    let href = if is_dir {
        format!("/{encoded}/")
    } else {
        format!("/{encoded}")
    };
    let name = segments.last().copied().unwrap_or_default();
    let label = if is_dir { format!("{name}/") } else { name.to_owned() };
    let (before_href, rest) = ROW.trim_end().split_once("{{href}}").expect("file list href slot");
    let (before_label, after_label) = rest.split_once("{{label}}").expect("file list label slot");
    format!("{before_href}{href}{before_label}{}{after_label}", escape(&label))
}

/// Wrap rendered row fragments or a host's row insertion marker.
pub fn list(rows: &str) -> String {
    LIST.trim_end().replace("{{rows}}", rows)
}

fn escape(text: &str) -> String {
    text.replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;")
        .replace('"', "&quot;")
        .replace('\'', "&#x27;")
}

#[cfg(test)]
mod tests {
    use super::{list, row};

    #[test]
    fn renders_valid_files_and_directories() {
        assert_eq!(row("/guide.pdf"), r#"<li><a href="/guide.pdf">guide.pdf</a></li>"#);
        assert_eq!(
            row("/downloads/2026/a-b_c.d~e.pdf"),
            r#"<li><a href="/downloads/2026/a-b_c.d~e.pdf">a-b_c.d~e.pdf</a></li>"#
        );
        assert_eq!(row("/downloads/"), r#"<li><a href="/downloads/">downloads/</a></li>"#);
        assert_eq!(
            row("/downloads/reports/"),
            r#"<li><a href="/downloads/reports/">reports/</a></li>"#
        );
    }

    #[test]
    fn encodes_unicode_and_reserved_characters() {
        assert_eq!(
            row("/downloads/résumé & notes.pdf"),
            r#"<li><a href="/downloads/r%C3%A9sum%C3%A9%20%26%20notes.pdf">résumé &amp; notes.pdf</a></li>"#
        );
        assert_eq!(
            row("/資料/日本語 ファイル.txt"),
            r#"<li><a href="/%E8%B3%87%E6%96%99/%E6%97%A5%E6%9C%AC%E8%AA%9E%20%E3%83%95%E3%82%A1%E3%82%A4%E3%83%AB.txt">日本語 ファイル.txt</a></li>"#
        );
        assert_eq!(
            row("/downloads/price#list?v=1!(2026) [final].csv"),
            r#"<li><a href="/downloads/price%23list%3Fv%3D1%21%282026%29%20%5Bfinal%5D.csv">price#list?v=1!(2026) [final].csv</a></li>"#
        );
        assert_eq!(
            row("/dir with space/sub?dir#1/"),
            r#"<li><a href="/dir%20with%20space/sub%3Fdir%231/">sub?dir#1/</a></li>"#
        );
    }

    #[test]
    fn escapes_html_metacharacters() {
        assert_eq!(
            row(r#"/files/<script>&"a"'b'.txt"#),
            r#"<li><a href="/files/%3Cscript%3E%26%22a%22%27b%27.txt">&lt;script&gt;&amp;&quot;a&quot;&#x27;b&#x27;.txt</a></li>"#
        );
        assert_eq!(
            row(r#"/<dir&"'>/"#),
            r#"<li><a href="/%3Cdir%26%22%27%3E/">&lt;dir&amp;&quot;&#x27;&gt;/</a></li>"#
        );
    }

    #[test]
    fn preserves_template_markers_literally() {
        let marker_row = row("/files/{{href}}-{{label}}-{{rows}}.txt");
        assert_eq!(
            marker_row,
            r#"<li><a href="/files/%7B%7Bhref%7D%7D-%7B%7Blabel%7D%7D-%7B%7Brows%7D%7D.txt">{{href}}-{{label}}-{{rows}}.txt</a></li>"#
        );
        assert_eq!(list(&marker_row), format!("<ul>{marker_row}</ul>"));
    }

    #[test]
    fn wraps_empty_and_non_empty_lists() {
        assert_eq!(list(""), "<ul></ul>");
        let rows = [row("/a.txt"), row("/dir/")].concat();
        assert_eq!(
            list(&rows),
            r#"<ul><li><a href="/a.txt">a.txt</a></li><li><a href="/dir/">dir/</a></li></ul>"#
        );
    }

    #[test]
    fn rejects_invalid_paths() {
        let invalid = [
            "",
            "/",
            "//",
            "//evil.com/x",
            "/../x",
            "/./x",
            "/a/../b",
            "/a/./b",
            "/.",
            "/..",
            "/./",
            "/../",
            "/a//b",
            "/a//",
            "/\\evil.com",
            "/a\\b",
            "relative/path.txt",
            "file.txt",
            "./file.txt",
            "../file.txt",
            "/a\x00b",
            "/a\tb",
            "/a\nb",
            "/a\rb",
            "/a\x1fb",
            "/a\x7fb",
        ];
        for path in invalid {
            assert_eq!(row(path), "", "expected invalid path to be rejected: {path:?}");
        }
    }
}
