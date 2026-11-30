# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `ca59cdb8c62df9f8524e6daebfa2f4775900ad8a`
- Runtime source hash: `a7be686b9a1c50a17c060cf91deeac23a005aed7ff99ea401c2eaec41fb225c8`
- Matching release tag: `runtime-ca59cdb8c62df9f8524e6daebfa2f4775900ad8a`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
