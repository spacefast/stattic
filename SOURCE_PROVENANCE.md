# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `3c26b51d7e06c31a306251dc5a6558cc5fef50f9`
- Runtime source hash: `89f82bd49388dc4c46e8a48941161884c35d40a3019c9022e5d7e608b8869d67`
- Matching release tag: `runtime-3c26b51d7e06c31a306251dc5a6558cc5fef50f9`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
