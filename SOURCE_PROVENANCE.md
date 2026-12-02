# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `1643a57a5e3729d87ce28c429d4d888b4b4454cd`
- Runtime source hash: `c8e0b8442dd6971092bda20a1f0e2e8ef37069f2a977098ac4164eeecbc2a55e`
- Matching release tag: `runtime-1643a57a5e3729d87ce28c429d4d888b4b4454cd`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
