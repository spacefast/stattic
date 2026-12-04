# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `ec8d1b06f11285ca64c2f231a4a56c26bcd7768e`
- Runtime source hash: `956fa33603cf80e316ef37ddeda96309b207d69953cd469e0cfe16845b253523`
- Matching release tag: `runtime-ec8d1b06f11285ca64c2f231a4a56c26bcd7768e`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
