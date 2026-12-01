# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `9c826ea16230c03c64af107cf300fd4f5c7390ff`
- Runtime source hash: `1703d31b42fd58d5b32d7a30a1424493cb26c715756acea17fd932525ea067a3`
- Matching release tag: `runtime-9c826ea16230c03c64af107cf300fd4f5c7390ff`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
