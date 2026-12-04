# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `01e9dbd3e69e74caefa8e551e86f62c8d0b58ebf`
- Runtime source hash: `dd3a4e4ec5fb69eae84f03e2c0840d972217a80626b893d7a5a176afcba4727e`
- Matching release tag: `runtime-01e9dbd3e69e74caefa8e551e86f62c8d0b58ebf`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
