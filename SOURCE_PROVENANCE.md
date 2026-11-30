# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `53c1fbf7eb4f99ba12350036582e9a7fc77060da`
- Runtime source hash: `b1cc3c3ee5848c60257fdb30f2d1a46ef55d6db226c10a5fc5aa6984e6e9af0e`
- Matching release tag: `runtime-53c1fbf7eb4f99ba12350036582e9a7fc77060da`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
