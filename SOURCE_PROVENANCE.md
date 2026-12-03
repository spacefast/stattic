# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `d930519b68665356493f2529c32d011e69511c0a`
- Runtime source hash: `10505ef24c057fcc6fe0a0a103c84eb4c718b754f00a0f307b5180f67b2715b2`
- Matching release tag: `runtime-d930519b68665356493f2529c32d011e69511c0a`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
