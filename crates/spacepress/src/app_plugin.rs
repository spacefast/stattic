//! The generated app plugin, `spacepress-app-<name>`: every file in it, as (path below the plugins
//! directory, bytes). `spacepress build` (`emit::app_files`) and the browser compiler
//! (`wasm::compile`) both build the plugin through [`package`].
//!
//! User-authored compiled artifacts (`sp/app/schema.php`, `sp/app/functions.php`, migrations,
//! client modules, assets) are never stamped with a forced GPL-2.0-or-later header or `LICENSE`
//! file unless the user explicitly sets a GPL license via `defineConfig({ license })`.
//!
//! CLI vs. browser difference for explicit GPL-2.0 licenses: `emit::app_files` appends the full
//! GPL-2.0 `LICENSE` text from the separately distributed runtime assets when `defineConfig({
//! license })` selects a GPL-2.0 license, whereas `wasm::compile` returns [`package`] output
//! without a `LICENSE` file because the browser build cannot read external runtime assets and the
//! MIT compiler binary intentionally does not embed GNU GPL text.

use crate::{pipeline::Built, platform, schema};

/// Minimal WordPress plugin bootstrap shim delegating to `SpacePress\Wp\Runtime::app`.
/// Emits a `License:` header only when `schema.license` is explicitly configured.
fn render_bootstrap(vars: &[(&'static str, String)], license: Option<&str>) -> String {
    let license_line = license.map(|lic| format!(" * License: {lic}\n")).unwrap_or_default();
    let template = format!(
        r#"<?php
/**
 * Plugin Name: {{{{label}}}} (SpacePress app)
 * Version: {{{{spVersion}}}}+{{{{schemaHash}}}}
 * Requires at least: {{{{wpVersion}}}}
 * Requires PHP: {{{{phpVersion}}}}
 * Requires Plugins: {{{{requires}}}}
{license_line} */
declare(strict_types=1);
defined( 'ABSPATH' ) || exit;
register_activation_hook(
	__FILE__,
	static function (): void {{
		$plugin = class_exists( \SpacePress\Wp\Runtime::class ) ? \SpacePress\Wp\Runtime::app( __DIR__, __FILE__ ) : null;
		if ( null === $plugin ) {{
			wp_die( esc_html( 'SpacePress: activate a compatible SpacePress Runtime and the required plugins first.' ), 'SpacePress', array( 'back_link' => true ) );
		}}
		$plugin->activate();
	}}
);
register_deactivation_hook(
	__FILE__,
	static function (): void {{
		class_exists( \SpacePress\Wp\Hardening::class ) && \SpacePress\Wp\Hardening::deactivate();
		class_exists( \SpacePress\Wp\InstallMarker::class ) && \SpacePress\Wp\InstallMarker::forget();
		class_exists( \SpacePress\Wp\PublicFiles::class ) && \SpacePress\Wp\PublicFiles::removeSymlinks();
	}}
);
add_action(
	'plugins_loaded',
	static function (): void {{
		if ( ! class_exists( \SpacePress\Wp\Runtime::class ) ) {{
			add_action( 'admin_notices', static fn () => printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( 'SpacePress: the spacepress-runtime plugin is not active; {{{{name}}}} is not running.' ) ) );
			return;
		}}
		\SpacePress\Wp\Runtime::app( __DIR__, __FILE__ );
	}},
	1
);
"#
    );
    substitute(&template, vars)
}

const APP_UNINSTALL_PHP: &str = r#"<?php
/**
 * Deleting the app plugin in wp-admin (or `wp plugin uninstall`) runs this without loading the plugin.
 *
 * Removed: the app's installation options and every capability WordPress derives from its post types
 * on every role (whatever granted them).
 * Kept: content (posts and their fields, `editor: false` tables, globals, media, private files), the
 * app's migration ledger rows, the site's runtime schema versions and its active one (spec §2.10:
 * they are schema that exists nowhere else until `spacepress pull`), and its queued jobs with their Action Scheduler deliveries, so
 * installing the app again picks everything straight back up and runs the queued work. To drop queued
 * work for good, `wp spacepress jobs cancel <id>` before deleting the plugin; drop content with a database
 * tool. (The jobs tables are shared and record no owning app, so uninstall can't safely pick rows.)
 */
declare(strict_types=1);
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$schema = require __DIR__ . '/sp/app/schema.php';
$app    = (string) ( $schema['name'] ?? '' );
if ( '' === $app ) {
	return;
}

delete_option( 'sp_' . $app . '_schema' );
delete_option( 'sp_' . $app . '_post_types' );
delete_option( 'sp_' . $app . '_refused' );
delete_option( 'sp_' . $app . '_seed_refused' );
delete_option( 'sp_' . $app . '_seed_collections' );
delete_option( 'sp_rewrite_rules' );

// Exactly the capability names WordPress derives from this app's `capability_type` ([<type>_item,
// <type>]): the meta caps on the singular and the primitive caps on the plural. Matched whole, so
// another plugin's `edit_acme_sp_posts` is never touched, whoever granted what.
$caps = array();
foreach ( (array) ( $schema['collections'] ?? array() ) as $collection ) {
	if ( ( $collection['editor'] ?? true ) && isset( $collection['wp']['postType'] ) ) {
		$type = (string) $collection['wp']['postType'];
		foreach ( array( 'edit_%s', 'read_%s', 'delete_%s' ) as $meta ) {
			$caps[] = sprintf( $meta, $type . '_item' );
		}
		foreach ( array(
			'edit_%s',
			'edit_others_%s',
			'edit_private_%s',
			'edit_published_%s',
			'publish_%s',
			'read_private_%s',
			'delete_%s',
			'delete_private_%s',
			'delete_published_%s',
			'delete_others_%s',
		) as $primitive ) {
			$caps[] = sprintf( $primitive, $type );
		}
	}
}
foreach ( wp_roles()->role_objects as $role ) {
	foreach ( $caps as $cap ) {
		if ( isset( $role->capabilities[ $cap ] ) ) {
			$role->remove_cap( $cap );
		}
	}
}
"#;

/// Whether a user-configured `license` string explicitly opts into GPL-2.0.
#[cfg(feature = "host")]
pub(crate) fn is_gpl2_license(license: &str) -> bool {
    matches!(
        license.trim().to_ascii_lowercase().as_str(),
        "gpl-2.0" | "gpl-2.0-only" | "gpl-2.0-or-later" | "gpl-2.0+" | "gplv2" | "gplv2 or later"
    )
}

/// Packages the app plugin's files and renders `schema.php`: writes `sp/app/public-files.json`
/// (manifest of safe root-symlinkable `public/` files and their 12-hex content digests) and copies
/// only safe `public/` files (never PHP or dotfiles outside `.well-known/`), plus `public/.htaccess`.
///
/// Note: for explicit GPL-2.0 `defineConfig({ license })` configs, CLI packaging (`emit::app_files`)
/// additionally appends `spacepress-app-<name>/LICENSE` from external runtime assets; `wasm::compile`
/// returns this output directly without embedding GPL text in the browser binary.
pub(crate) fn package(
    built: &Built,
    migrations: impl IntoIterator<Item = (String, Vec<u8>)>,
    public: Vec<(String, Vec<u8>)>,
) -> (String, Vec<(String, Vec<u8>)>) {
    use sha2::{Digest, Sha256};

    // Literal `sp/app/` page paths win over a `public/` file of the same path.
    let literal_pages: std::collections::HashSet<String> = built
        .schema
        .app
        .as_ref()
        .map(|app| {
            app.routes
                .iter()
                .filter(|r| r.page.is_some() && !r.pattern.contains(':') && !r.pattern.contains('*'))
                .map(|r| r.pattern.trim_matches('/').to_string())
                .collect()
        })
        .unwrap_or_default();

    let mut manifest: std::collections::BTreeMap<String, String> = std::collections::BTreeMap::new();
    for (path, bytes) in &public {
        if !crate::assets::root_public_path(path) {
            continue;
        }
        let page_key = path.strip_suffix("/index.html").unwrap_or(path).trim_matches('/');
        if literal_pages.contains(page_key) {
            continue;
        }
        manifest.insert(path.clone(), crate::hex(&Sha256::digest(bytes)[..6]));
    }

    let mut variants = crate::assets::responsive::Variants::new();
    for (file, meta) in &built.schema.assets_meta {
        if let Some(bytes) = built.schema.assets.get(file)
            && let Some(images) = crate::assets::responsive::generate(file, bytes, meta)
        {
            variants.insert(file.clone(), images);
        }
    }
    let schema_php = crate::schema_php::render_with_variants(&built.schema, &variants);
    let mut files = build_files(built, &built.schema, &schema_php, migrations, public, &manifest);
    for image in variants.into_values().flatten() {
        files.push((
            format!(
                "spacepress-app-{}/{}/{}",
                built.schema.name,
                crate::assets::DIR,
                image.file
            ),
            image.bytes,
        ));
    }
    (schema_php, files)
}

/// The app plugin's files. `migrations` are the ledger's files by name (only `.sql` ones go in);
/// `public` holds the project's `public/` files by path below it.
fn build_files(
    built: &Built,
    schema: &schema::Schema,
    schema_php: &str,
    migrations: impl IntoIterator<Item = (String, Vec<u8>)>,
    public: Vec<(String, Vec<u8>)>,
    manifest: &std::collections::BTreeMap<String, String>,
) -> Vec<(String, Vec<u8>)> {
    let slug = format!("spacepress-app-{}", schema.name);
    let vars = plugin_vars(schema, schema_php);
    let at = |rel: &str| format!("{slug}/{rel}");
    let mut files = vec![
        (
            at(&format!("{slug}.php")),
            render_bootstrap(&vars, schema.license.as_deref()).into_bytes(),
        ),
        (at("uninstall.php"), APP_UNINSTALL_PHP.as_bytes().to_vec()),
        (
            at("readme.txt"),
            app_readme(&slug, schema.license.as_deref()).into_bytes(),
        ),
        (at("sp/app/schema.php"), schema_php.as_bytes().to_vec()),
    ];
    if let Some(wpml) = crate::wpml_config::render(schema) {
        files.push((at("wpml-config.xml"), wpml.into_bytes()));
    }
    files.push((at("sp/app/functions.php"), built.functions_php.as_bytes().to_vec()));
    files.push((
        at("sp/app/functions.map.php"),
        built.functions_map_php.as_bytes().to_vec(),
    ));
    // Public file manifest: always written (even `{}`) so removing the last `public/` file
    // overwrites any stale manifest on disk and triggers root-symlink cleanup.
    files.push((
        at("sp/app/public-files.json"),
        serde_json::to_vec(manifest).expect("public files manifest serializes"),
    ));
    if let Some(references) = &built.references {
        let php = format!(
            "<?php\n\n// Generated by `spacepress build`. Do not edit.\n\ndeclare(strict_types=1);\n\nreturn {};\n",
            crate::compile::php_json(references)
        );
        files.push((at("sp/app/references.php"), php.into_bytes()));
    }
    // The API's description, which the site serves at /wp-json/spacepress/v1/openapi.json (SpacePress\OpenApi).
    files.push((
        at("sp/app/openapi.json"),
        crate::openapi::render(&built.openapi).into_bytes(),
    ));
    // The project's styles (`sp/theme.json`), which the runtime merges over the active theme's
    // theme.json, below the site owner's Global Styles (SpacePress\Wp\ThemeStyles).
    if let Some(theme) = &built.theme {
        files.push((
            at(crate::theme::SHIPPED),
            (serde_json::to_string_pretty(theme).expect("JSON") + "\n").into_bytes(),
        ));
    }
    // `defineConfig({ style })`: its theme.json with the project's file merged over it, the semantic
    // variables and dark variant the runtime inlines on the site and in the editor canvas, and the
    // build-time token sheet a host loads for its own UI.
    if let Some(style) = &schema.style {
        let layer = crate::theme::combine(Some(crate::theme::theme_json(style)), built.theme.clone())
            .expect("a generated layer");
        let light = crate::theme::site_palette(style, built.theme.as_ref());
        files.push((
            at(crate::theme::PRESET_SHIPPED),
            (serde_json::to_string_pretty(&layer).expect("JSON") + "\n").into_bytes(),
        ));
        files.push((
            at(crate::theme::RUNTIME_SHIPPED),
            crate::theme::runtime_css(style, &light).into_bytes(),
        ));
        files.push((
            at(crate::theme::HOST_SHIPPED),
            crate::theme::host_css(style, &light).into_bytes(),
        ));
    }
    // Each `page.md`'s Markdown, which the site stores as a WordPress Page on its first request.
    if let Some(bodies) = crate::content_page::bodies_php(schema) {
        files.push((at("sp/app/content.php"), bodies.into_bytes()));
    }
    // The typed client as a browser module (`@spacepress/client`): what keeps a page's data live, so it
    // polls and subscribes with the same code every other caller of the API runs.
    if let Some((_, js)) = built.client_files.iter().find(|(name, _)| name == "client.js") {
        // Minified for the browser; sp/_generated/client/client.js keeps the readable source.
        let js = crate::minify::module(&String::from_utf8_lossy(js)).into_bytes();
        // Its name is fixed, so the page loads it with this digest of its bytes as the version
        // (`SpacePress\Islands::registerClient`): a new build's client is never an old cached copy.
        use sha2::Digest;
        let version = crate::hex(&sha2::Sha256::digest(&js)[..6]);
        files.push((at("sp/app/client/spacepress-client.js"), js));
        files.push((
            at("sp/app/client-version.php"),
            format!("<?php\n\n// Generated by `spacepress build`. Do not edit.\n\nreturn '{version}';\n").into_bytes(),
        ));
    }
    // Compiled `"use client"` stores, which the page loads as script modules (generator B).
    for island in schema.islands.values() {
        if let Some((file, source)) = &island.entry {
            files.push((at(&format!("sp/app/client/{file}")), source.as_bytes().to_vec()));
        }
        files.push((
            at(&format!("sp/app/client/{}", island.file)),
            island.shipped.as_bytes().to_vec(),
        ));
    }
    // Those are named by their bytes (`stem.<12 hex>.js`): browsers may keep them for good.
    if !schema.islands.is_empty() {
        files.push((at("sp/app/client/.htaccess"), CLIENT_HTACCESS.as_bytes().to_vec()));
    }
    // Imported stylesheets and images, named by their bytes (`crate::assets`).
    if !schema.assets.is_empty() {
        files.push((
            at(&format!("{}/.htaccess", crate::assets::DIR)),
            crate::assets::HTACCESS.as_bytes().to_vec(),
        ));
        for (name, bytes) in &schema.assets {
            files.push((at(&format!("{}/{name}", crate::assets::DIR)), bytes.clone()));
        }
    }
    for (rel, bytes) in migrations {
        if let Some((id, file)) = rel.split_once('/')
            && !id.is_empty()
            && !id.contains("..")
            && !file.contains('/')
            && matches!(file, "migration.sql" | "ops.json")
        {
            files.push((at(&format!("sp/app/migrations/{id}/{file}")), bytes));
        }
    }
    let mut has_public = false;
    let mut shippable_public: std::collections::BTreeSet<String> = std::collections::BTreeSet::new();
    let mut raw_immutable_records: Vec<(&str, Vec<u8>)> = Vec::new();
    for (rel, bytes) in public {
        if crate::assets::shippable_public_path(&rel) {
            has_public = true;
            shippable_public.insert(rel.clone());
            files.push((at(&format!("public/{rel}")), bytes));
            continue;
        }
        for dir in crate::assets::GENERATED_PUBLIC_DIRS {
            if let Some(rest) = rel.strip_prefix(dir).and_then(|s| s.strip_prefix('/'))
                && rest == crate::assets::IMMUTABLE_RECORD
            {
                raw_immutable_records.push((dir, bytes));
                break;
            }
        }
    }

    let mut immutable_public: std::collections::BTreeSet<String> = std::collections::BTreeSet::new();
    for (dir, bytes) in raw_immutable_records {
        let Ok(value) = serde_json::from_slice::<serde_json::Value>(&bytes) else {
            continue;
        };
        if value.get("version").and_then(serde_json::Value::as_u64) != Some(1) {
            continue;
        }
        let Some(entries) = value.get("files").and_then(serde_json::Value::as_array) else {
            continue;
        };
        for entry in entries {
            let Some(rel) = entry.as_str() else {
                continue;
            };
            let full = format!("{dir}/{rel}");
            if shippable_public.contains(&full) {
                immutable_public.insert(full);
            }
        }
    }

    // Build-recorded immutable public asset map (always written so stale entries are overwritten).
    let immutable_map: serde_json::Map<String, serde_json::Value> = immutable_public
        .iter()
        .map(|rel| (rel.clone(), serde_json::Value::Bool(true)))
        .collect();
    files.push((
        at("sp/app/public-immutable.php"),
        format!(
            "<?php\n\n// Generated by `spacepress build`. Do not edit.\n\ndeclare(strict_types=1);\n\nreturn {};\n",
            crate::compile::php_json(&serde_json::Value::Object(immutable_map))
        )
        .into_bytes(),
    ));

    if has_public {
        files.push((
            at("public/.htaccess"),
            crate::assets::PUBLIC_HTACCESS.as_bytes().to_vec(),
        ));
        let mut immutable_by_dir: std::collections::BTreeMap<String, std::collections::BTreeSet<String>> =
            std::collections::BTreeMap::new();
        for rel in &immutable_public {
            if let Some((parent, name)) = rel.rsplit_once('/')
                && !parent.is_empty()
                && !name.is_empty()
                && !parent.contains('"')
                && !parent.contains('%')
                && !name.contains('"')
                && !name.contains('%')
                && !parent.bytes().any(|b| b < 0x20 || b == 0x7f)
                && !name.bytes().any(|b| b < 0x20 || b == 0x7f)
            {
                immutable_by_dir
                    .entry(parent.to_string())
                    .or_default()
                    .insert(name.to_string());
            }
        }
        for (dir, names) in immutable_by_dir {
            if let Some(htaccess) = crate::assets::immutable_htaccess(&dir, &names) {
                files.push((at(&format!("public/{dir}/.htaccess")), htaccess.into_bytes()));
            }
        }
    }
    files
}

/// The cache header for the content-hashed store modules in `sp/app/client/`, as
/// `crate::assets::HTACCESS` gives the hashed assets; `spacepress-client.js` has a fixed name and a
/// version instead, so it is left out.
const CLIENT_HTACCESS: &str = "# Generated by `spacepress build`. Each store module here is named by a hash of its bytes.\n<FilesMatch \"\\.[0-9a-f]{12}\\.js$\">\n  <IfModule mod_headers.c>\n    Header set Cache-Control \"public, max-age=31536000, immutable\"\n  </IfModule>\n  <IfModule !mod_headers.c>\n    <IfModule mod_expires.c>\n      ExpiresActive On\n      ExpiresDefault \"access plus 1 year\"\n    </IfModule>\n  </IfModule>\n</FilesMatch>\n";

/// SpacePress's plugins for this app, in the order WordPress must activate them: the runtime, then the
/// plugins that require it.
pub(crate) fn sp_plugins(schema: &schema::Schema) -> Vec<String> {
    let mut slugs = vec![
        "spacepress-runtime".to_string(),
        "spacepress-identity".to_string(),
        format!("spacepress-app-{}", schema.name),
    ];
    if schema.admin {
        slugs.push("spacepress-admin".to_string());
    }
    slugs
}

/// `readme.txt` for SpacePress's own GPL-2.0-or-later runtime plugins.
#[cfg(feature = "host")]
pub(crate) fn runtime_readme(slug: &str) -> String {
    format!(
        "=== {slug} ===\nStable tag: {}\nLicense: GPL-2.0-or-later\n",
        env!("CARGO_PKG_VERSION")
    )
}

/// `readme.txt` for a user-authored app plugin: omits `License:` unless the user configured one.
pub(crate) fn app_readme(slug: &str, license: Option<&str>) -> String {
    match license {
        Some(lic) => format!(
            "=== {slug} ===\nStable tag: {}\nLicense: {lic}\n",
            env!("CARGO_PKG_VERSION")
        ),
        None => format!("=== {slug} ===\nStable tag: {}\n", env!("CARGO_PKG_VERSION")),
    }
}

pub(crate) fn plugin_vars(schema: &schema::Schema, schema_php: &str) -> Vec<(&'static str, String)> {
    let hash = {
        // FNV-1a: a stable fingerprint of the built schema (changes when the plugin must migrate).
        let mut h: u64 = 0xcbf2_9ce4_8422_2325;
        for b in schema_php.bytes() {
            h ^= u64::from(b);
            h = h.wrapping_mul(0x0100_0000_01b3);
        }
        format!("{h:016x}")
    };
    let label = schema::title_case(&schema.name);
    vec![
        ("name", schema.name.clone()),
        ("slug", format!("spacepress-app-{}", schema.name)),
        ("runtimeSeries", platform::SERIES.to_string()),
        ("wpVersion", platform::WORDPRESS.to_string()),
        ("phpVersion", platform::PHP.to_string()),
        (
            "requires",
            platform::app_plugins(schema.locales.is_some(), schema.store.is_some())
                .into_iter()
                .map(|p| p.slug)
                .chain(["spacepress-runtime".to_string()])
                .collect::<Vec<_>>()
                .join(", "),
        ),
        ("label", label.clone()),
        ("Name", label),
        ("version", env!("CARGO_PKG_VERSION").to_string()),
        ("schemaHash", hash),
        ("spVersion", env!("CARGO_PKG_VERSION").to_string()),
    ]
}

/// `{{key}}` → value. Unknown placeholders are left as they are.
pub(crate) fn substitute(text: &str, vars: &[(&'static str, String)]) -> String {
    let mut out = text.to_string();
    for (k, v) in vars {
        out = out.replace(&format!("{{{{{k}}}}}"), v);
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::{loader, pipeline};
    use std::path::Path;
    use std::rc::Rc;

    fn memory_fs(config: &str) -> Rc<crate::wasm::Memory> {
        let mut map = std::collections::BTreeMap::new();
        map.insert(
            std::path::PathBuf::from("/app/spacepress.config.ts"),
            config.to_string(),
        );
        Rc::new(crate::wasm::Memory::new(map))
    }

    fn build_app(config: &str) -> (String, Vec<(String, Vec<u8>)>) {
        let program = loader::load_from(memory_fs(config), Path::new("/app/spacepress.config.ts")).expect("load");
        let built =
            pipeline::build(Path::new("/app"), &program, || Ok(pipeline::Previous::none()), |_| None).expect("build");
        package(&built, Vec::new(), Vec::new())
    }

    #[test]
    fn default_app_plugin_omits_forced_gpl_license_and_headers() {
        let (_, files) =
            build_app(r#"import { defineConfig } from 'spacepress'; export default defineConfig({ name: 'demo' });"#);
        let find = |path: &str| {
            files
                .iter()
                .find(|(p, _)| p == path)
                .map(|(_, b)| String::from_utf8_lossy(b).into_owned())
        };
        assert!(find("spacepress-app-demo/LICENSE").is_none());
        let php = find("spacepress-app-demo/spacepress-app-demo.php").unwrap();
        assert!(
            !php.contains("License:"),
            "default app header must not stamp License: {php}"
        );
        assert!(!php.contains("GPL"), "{php}");
        let readme = find("spacepress-app-demo/readme.txt").unwrap();
        assert!(!readme.contains("License:"), "{readme}");
        let schema_php = find("spacepress-app-demo/sp/app/schema.php").unwrap();
        assert!(!schema_php.contains("GPL"), "{schema_php}");
        let functions_php = find("spacepress-app-demo/sp/app/functions.php").unwrap();
        assert!(!functions_php.contains("GPL"), "{functions_php}");
    }

    #[test]
    fn configured_license_is_stamped_without_forcing_gpl() {
        let (_, files) = build_app(
            r#"import { defineConfig } from 'spacepress'; export default defineConfig({ name: 'demo', license: 'Proprietary' });"#,
        );
        let find = |path: &str| {
            files
                .iter()
                .find(|(p, _)| p == path)
                .map(|(_, b)| String::from_utf8_lossy(b).into_owned())
        };
        assert!(find("spacepress-app-demo/LICENSE").is_none());
        let php = find("spacepress-app-demo/spacepress-app-demo.php").unwrap();
        assert!(php.contains(" * License: Proprietary\n"), "{php}");
        let readme = find("spacepress-app-demo/readme.txt").unwrap();
        assert!(readme.contains("License: Proprietary\n"), "{readme}");
    }

    #[test]
    fn invalid_license_is_rejected() {
        let fs = memory_fs(
            r#"import { defineConfig } from 'spacepress'; export default defineConfig({ name: 'demo', license: "MIT\n */ evil" });"#,
        );
        let program = loader::load_from(fs, Path::new("/app/spacepress.config.ts")).expect("load");
        let errs = pipeline::build(Path::new("/app"), &program, || Ok(pipeline::Previous::none()), |_| None)
            .err()
            .expect("multiline license should fail");
        assert!(errs.iter().any(|d| d.message.contains("`license`")), "{errs:?}");
    }

    #[test]
    fn generated_public_htaccess_scopes_immutable_cache_to_build_recorded_files() {
        let fs =
            memory_fs(r#"import { defineConfig } from 'spacepress'; export default defineConfig({ name: 'demo' });"#);
        let program = loader::load_from(fs, Path::new("/app/spacepress.config.ts")).expect("load");
        let built =
            pipeline::build(Path::new("/app"), &program, || Ok(pipeline::Previous::none()), |_| None).expect("build");
        let (_, files) = package(
            &built,
            Vec::new(),
            vec![
                (
                    "spacepress-styles/.spacepress-immutable.json".to_string(),
                    br#"{"version":1,"files":["assets/app-a1b2c3d4.css","assets/missing.css","../escape.css"]}"#
                        .to_vec(),
                ),
                ("spacepress-styles/assets/app.css".to_string(), b"body{}".to_vec()),
                (
                    "spacepress-styles/assets/app-default2.css".to_string(),
                    b"body{color:blue}".to_vec(),
                ),
                (
                    "spacepress-styles/assets/app-a1b2c3d4.css".to_string(),
                    b"body{color:red}".to_vec(),
                ),
                (
                    "spacepress-styles/assets/child/app-a1b2c3d4.css".to_string(),
                    b"body{color:purple}".to_vec(),
                ),
                (
                    "spacepress-styles/custom/app-a1b2c3d4.css".to_string(),
                    b"body{color:green}".to_vec(),
                ),
                (
                    "spacepress-assets/assets/ui-mobilev2.js".to_string(),
                    b"export const mobile = true;".to_vec(),
                ),
                (
                    "spacepress-islands/.spacepress-immutable.json".to_string(),
                    br#"{"version":1,"files":["assets/counter-Bx7kP9_2.js"]}"#.to_vec(),
                ),
                (
                    "spacepress-islands/assets/counter-Bx7kP9_2.js".to_string(),
                    b"export const count = 1;".to_vec(),
                ),
            ],
        );
        let find = |path: &str| {
            files
                .iter()
                .find(|(p, _)| p == path)
                .map(|(_, b)| String::from_utf8_lossy(b).into_owned())
        };
        assert!(
            find("spacepress-app-demo/public/spacepress-styles/.spacepress-immutable.json").is_none(),
            "build-time immutable record dotfile must never be shipped as a public file"
        );
        assert!(
            find("spacepress-app-demo/public/spacepress-styles/.htaccess").is_none(),
            "parent dir without direct immutable files must not emit .htaccess"
        );
        assert!(
            find("spacepress-app-demo/public/spacepress-styles/custom/.htaccess").is_none(),
            "sibling dir with unrecorded same-named file must not emit .htaccess"
        );
        assert!(
            find("spacepress-app-demo/public/spacepress-assets/assets/.htaccess").is_none(),
            "dir without build-recorded immutable files must not emit .htaccess"
        );

        let styles_htaccess =
            find("spacepress-app-demo/public/spacepress-styles/assets/.htaccess").expect("styles assets .htaccess");
        assert!(
            styles_htaccess.contains(
                "<If \"%{REQUEST_FILENAME} =~ m#/public/spacepress-styles/assets/(?:app-a1b2c3d4\\.css)$# && !(%{REQUEST_FILENAME} =~ m#/public/spacepress-styles/assets/.+/#)\">"
            ),
            "expected directory-scoped <If> rule in styles .htaccess: {styles_htaccess}"
        );
        assert!(!styles_htaccess.contains("app.css"), "{styles_htaccess}");
        assert!(!styles_htaccess.contains("app-default2.css"), "{styles_htaccess}");
        assert!(!styles_htaccess.contains("missing.css"), "{styles_htaccess}");

        let islands_htaccess =
            find("spacepress-app-demo/public/spacepress-islands/assets/.htaccess").expect("islands assets .htaccess");
        assert!(
            islands_htaccess.contains(
                "<If \"%{REQUEST_FILENAME} =~ m#/public/spacepress-islands/assets/(?:counter-Bx7kP9_2\\.js)$# && !(%{REQUEST_FILENAME} =~ m#/public/spacepress-islands/assets/.+/#)\">"
            ),
            "expected directory-scoped <If> rule in islands .htaccess: {islands_htaccess}"
        );

        let immutable_php =
            find("spacepress-app-demo/sp/app/public-immutable.php").expect("sp/app/public-immutable.php");
        assert!(
            immutable_php.contains("'spacepress-styles/assets/app-a1b2c3d4.css' => true"),
            "{immutable_php}"
        );
        assert!(
            immutable_php.contains("'spacepress-islands/assets/counter-Bx7kP9_2.js' => true"),
            "{immutable_php}"
        );
        assert!(!immutable_php.contains("app.css"), "{immutable_php}");
        assert!(!immutable_php.contains("app-default2.css"), "{immutable_php}");
        assert!(!immutable_php.contains("ui-mobilev2.js"), "{immutable_php}");
        assert!(!immutable_php.contains("child/app-a1b2c3d4.css"), "{immutable_php}");
        assert!(!immutable_php.contains("custom/app-a1b2c3d4.css"), "{immutable_php}");
        assert!(!immutable_php.contains("missing.css"), "{immutable_php}");
    }

    #[cfg(feature = "host")]
    #[test]
    fn gpl2_license_detection_matches_gpl2_variants_only() {
        assert!(is_gpl2_license("GPL-2.0-or-later"));
        assert!(is_gpl2_license("GPL-2.0-only"));
        assert!(is_gpl2_license("gpl-2.0"));
        assert!(!is_gpl2_license("MIT"));
        assert!(!is_gpl2_license("Proprietary"));
        assert!(!is_gpl2_license("Apache-2.0"));
    }
}
