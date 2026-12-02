# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `9711c5d3d34638d217109bfc31e0e81a4be1013f`
- Runtime source hash: `d875e44fe441f134f9328aaef8b933e30bcb4eecfadaf946da964d450a5fee6a`
- Matching release tag: `runtime-9711c5d3d34638d217109bfc31e0e81a4be1013f`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
