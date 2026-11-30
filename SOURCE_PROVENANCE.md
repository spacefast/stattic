# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `68575b0281f1724828dca974f075109d9a9e49af`
- Runtime source hash: `76226d41a25c8c9733c90d519444bae65435665f19123d33a0be5d2ce4a7f346`
- Matching release tag: `runtime-68575b0281f1724828dca974f075109d9a9e49af`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
