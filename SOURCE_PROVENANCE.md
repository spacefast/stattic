# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `be4dab790b788f51341dd290d1f8b9934819bc56`
- Runtime source hash: `b726ed3b5e9103c91165c2abe34c4b47fe2d1b8af4c210baf5ea65712d2dc95e`
- Matching release tag: `runtime-be4dab790b788f51341dd290d1f8b9934819bc56`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
