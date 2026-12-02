# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `af0e8b5bfc78beccb20e9777548e12ff1651df07`
- Runtime source hash: `f72da5157e03b7f1469cbb40f1a77d1c2c4b6e86a3a16fa1539af85ba39feec4`
- Matching release tag: `runtime-af0e8b5bfc78beccb20e9777548e12ff1651df07`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
