# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `0251964941e3d488451ba2ba07a3cd5aa0104f8e`
- Runtime source hash: `1011c66ebab5734577716c5db681dbd603944e892777239f11c861f6d4bc4174`
- Matching release tag: `runtime-0251964941e3d488451ba2ba07a3cd5aa0104f8e`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
