# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `1cd0d241603810748b5e16ff14bbf265061789e7`
- Runtime source hash: `95355679f1cc1d547c1412737f13f7fcdb45a7a60d5d3b28f22c14198dbfd725`
- Matching release tag: `runtime-1cd0d241603810748b5e16ff14bbf265061789e7`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
