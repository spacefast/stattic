# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `f552c73d9b692aac3669891514bb0c4ec443a5bc`
- Runtime source hash: `06f2f9de8733a3c9105e58b8455b034ecd9bc4efc26d1d63f07f1f495a4126ac`
- Matching release tag: `runtime-f552c73d9b692aac3669891514bb0c4ec443a5bc`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
