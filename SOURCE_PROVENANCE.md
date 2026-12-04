# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `746c5d8864f5e186eee3d498f393247bf3911f13`
- Runtime source hash: `45549b57a746e654daf854d551a28fde8d997d451e84e4d53da891f2c1e7a1b3`
- Matching release tag: `runtime-746c5d8864f5e186eee3d498f393247bf3911f13`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
