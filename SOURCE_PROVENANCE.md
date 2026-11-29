# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `8c2406ff357abd43cc62c8260a5e8f334beeb52f`
- Runtime source hash: `731a55a6fcb4bfb01d999ad25ee9d5a94f6ead74337560fc362c9cc86254cc96`
- Matching release tag: `runtime-8c2406ff357abd43cc62c8260a5e8f334beeb52f`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
