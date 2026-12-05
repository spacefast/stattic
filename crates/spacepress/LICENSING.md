# Licensing

SpacePress is licensed by component. The rule: anything that runs inside
WordPress as a SpacePress runtime plugin is GPL-2.0-or-later, because WordPress
plugins are derivative works of WordPress. Everything else — the Rust compiler
and CLI binary, all published npm packages, the typed client, and your own
compiled application files — is MIT (or your chosen license).

- MIT: full text in [`LICENSE`](LICENSE).
- GPL-2.0-or-later: full text in
  [`licenses/GPL-2.0-or-later.txt`](licenses/GPL-2.0-or-later.txt).

## GPL-2.0-or-later

| Path | What |
|---|---|
| `migrate/zero/wp/` | the offline WordPress importer, licensed under GPL-2.0-or-later |
| `runtime/SpacePress/` | the PHP runtime, shipped as the `spacepress-runtime` plugin (excluding the MIT data contracts and markup templates listed below) |
| `runtime/identity/` | the `spacepress-identity` plugin and its screens |
| `runtime/admin/` | the `spacepress-admin` plugin and its screens, emitted unless `admin: false` |
| `runtime/spacepress-plugin/` | the `spacepress` WordPress deployment plugin |
| `runtime/wp-plugin/` | the `spacepress-runtime`, loader, commerce bootstrap, and test fixture templates |

These WordPress runtime plugins are packaged separately from the CLI as a
versioned, SHA-256-pinned archive (`spacepress-runtime-v<version>.tar.gz` +
`.sha256`).

## MIT

| Path | What |
|---|---|
| `src/`, `crates/`, `build.rs`, `Cargo.toml`, `Cargo.lock` | the Rust compiler and CLI (`license = "MIT"`) |
| `runtime/client/` | the typed TypeScript client |
| `runtime/SpacePress/Cli/commands.json`, `runtime/SpacePress/Wp/guard.json`, `runtime/SpacePress/Commerce/operations.json`, `runtime/SpacePress/theme/spacepress-default/theme.json` | shared JSON contract/data tables read by the compiler |
| `runtime/SpacePress/Render/FileList.html`, `runtime/SpacePress/Render/FileListRow.html` | shared HTML templates read by the static host renderer and the PHP runtime |
| `types/` | the `"spacepress"` type declarations |
| `packages/` | all npm packages (`spacepress`, `@spacepress/cli-*`, `create-spacepress`, `@spacepress/astro`, `@spacepress/blocks`) |
| `examples/`, `www/`, `skills/`, `scripts/`, `tests/` | examples, the website and documentation, agent skills, tooling and tests |

and everything else not listed under GPL-2.0-or-later above.

## How the two stay separate

The compiled `spacepress` Rust CLI binary is **pure MIT** and embeds **zero**
GPL-2.0-or-later PHP runtime files (`Cargo.toml` declares `license = "MIT"`).
Offline checks (`spacepress check`, `spacepress init`, `spacepress mcp`, etc.)
never touch the PHP runtime archive.

When a command emits or deploys WordPress runtime plugins (`spacepress build`,
`spacepress dev`, `spacepress push`, `spacepress plugin`, `spacepress deploy`),
the CLI resolves the separately distributed GPL-2.0-or-later runtime archive
(`spacepress-runtime-v<version>.tar.gz`), verifies its SHA-256 digest against
the release pin, and caches it under `~/.cache/sp/runtime/<version>-<sha256>/`
with owner-only permissions. In local source checkouts and tests, the CLI
resolves `CARGO_MANIFEST_DIR/runtime` (or `SP_RUNTIME_DIR`) offline.

### Generated plugins and your application code

- The SpacePress runtime plugins written under `sp/dist/wp-content/plugins`
  (`spacepress-runtime`, `spacepress-identity`, `spacepress-admin`) are
  GPL-2.0-or-later and carry the GPL license text.
- Your application plugin (`spacepress-app-<name>`) contains your compiled
  application code (`sp/app/schema.php`, `sp/app/functions.php`, migrations,
  client modules, assets, `public/`) behind a minimal WordPress bootstrap shim
  (`spacepress-app-<name>.php`) that delegates hooks to `spacepress-runtime`.
  Files the compiler generates from your `spacepress.config.ts` and `sp/`
  (`schema.php`, `functions.php`, migrations, `sp/_generated/db.d.ts`,
  `sp/_generated/openapi.json`, `sp/_generated/client/types.ts` and `schema.ts`)
  are yours. By default, SpacePress does **not** stamp a `License: GPL-2.0-or-later`
  header or copy `GPL-2.0-or-later.txt` into `spacepress-app-<name>`. Set
  `defineConfig({ license: "..." })` if you want a specific `License:` header
  declared on the generated app plugin (setting a GPL-2.0 license also includes
  the GPL-2.0-or-later `LICENSE` file).
- The client's `index.ts`, `react.ts` and `README.md` are copied from
  `runtime/client/` and stay MIT; the copy ships with its LICENSE. An app that
  declares a `store()` also gets `commerce.ts`, `cart-store.ts` and
  `cart-react.ts`, copied from the same directory under the same terms; that
  LICENSE then names the Woo Store SDK they are adapted from (see below).

## npm packages

| Package | License |
|---|---|
| `spacepress` | MIT. Launches the MIT compiler binary from `@spacepress/cli-<platform>` or downloads the MIT compiler archive. |
| `@spacepress/cli-*` | MIT. Carries only the MIT compiler binary, `LICENSE`, `LICENSING.md`, `Cargo.lock`, and Rust dependency notices. |
| `create-spacepress` | MIT |
| `@spacepress/astro` | MIT |
| `@spacepress/blocks` | MIT. Contains no vendored WordPress bundle; resolves `@wordpress/blocks`, `@wordpress/block-library`, and `@wordpress/element` peer dependencies (GPL-2.0-or-later) from the user's installed `node_modules` at runtime. |

## Third-party code

Third-party code keeps its own license and is not relicensed by this file:

| Path | What |
|---|---|
| `runtime/SpacePress/vendor-prefixed/` | WordPress PHP toolkit (GPL-2.0-or-later) and the libraries it bundles |
| `runtime/identity/vendor-prefixed/` | passkey, JWT and TOTP libraries |
| `runtime/identity/build/` | the bundled identity screens |
| `runtime/admin/build/` | the bundled admin screens |
| `tests/emdash/` | examples adapted from EmDash (MIT, Copyright Cloudflare Inc.); each keeps its upstream license file |
| `migrate/src/zero/client08/preact/` | Preact (MIT), for imported client pages |
| `types/node/`, `types/undici-types/` | the `.d.ts` files of `@types/node` 22.19.17 (MIT, Copyright Microsoft Corporation) and `undici-types` 6.21.0 (MIT, Copyright Matteo Collina and Undici contributors), unmodified, with their `LICENSE` and `package.json`; the compiler embeds them for the type check in `spacepress check` |
| `runtime/client/commerce.ts`, `runtime/client/cart-store.ts`, `runtime/client/cart-react.ts` | the Woo cart client, its optimistic store and its React hooks, adapted from Spacefast's Woo Store SDK ([spacefast/woo-store-sdk](https://github.com/spacefast/woo-store-sdk), MIT): the cart contracts, the error handling and the optimistic quantity and removal updates follow `@woo/storefront-core` (`packages/core/src/contracts.ts`, `transport.ts` and `resources/cart.ts`). That repository has no root LICENSE file; each of its packages declares MIT in its `package.json`. |
| `tests/fixtures/openapi-3.1.schema.json` | the OpenAPI Initiative's JSON Schema for OpenAPI 3.1 documents (Apache-2.0), unmodified; a test validates the generated `openapi.json` with it and no build ships it |

Each vendored runtime directory carries a `THIRD-PARTY-LICENSES.txt` listing
every package and its license. Rust dependencies are under their own
permissive licenses, recorded in each crate's metadata and license files
(`Cargo.lock` names the crates and versions); every compiler release archive
retains them under `licenses/rust/`.
