# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `c40add4d7a7fc3fee094348c9cffafde9efd606e`
- Runtime source hash: `2c82cea5963723d43d67eeb14df7d0f83c79c36d5dfdf3543de1694b4fa00b12`
- Matching release tag: `runtime-c40add4d7a7fc3fee094348c9cffafde9efd606e`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
