# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `f8a80c50cbd199bca53193031551c264bd63d343`
- Runtime source hash: `ccca2da7c45c792915f8a1bc308caa74d7e4954577cf16e9b5b42dd5623434b5`
- Matching release tag: `runtime-f8a80c50cbd199bca53193031551c264bd63d343`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
