# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `07302962fa5a60e6eb320faa114da3722a6cf836`
- Runtime source hash: `731a55a6fcb4bfb01d999ad25ee9d5a94f6ead74337560fc362c9cc86254cc96`
- Matching release tag: `runtime-07302962fa5a60e6eb320faa114da3722a6cf836`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
