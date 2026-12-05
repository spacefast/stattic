# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `0913489df41ea16cd240d93878af45095a0f81ab`
- Runtime source hash: `b5bc069be5668aaf7f6fda5673f86eb1cc8f171a9d8e81245ec6b995471526b8`
- Matching release tag: `runtime-0913489df41ea16cd240d93878af45095a0f81ab`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
