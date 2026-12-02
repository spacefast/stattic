# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `001728712f9fe4f2122f05a9d0ca20059e37a983`
- Runtime source hash: `4b0ca6dfe377cf0c17e9100dcebcfdddebe724ee07373d8cf982c06dc4fb30bf`
- Matching release tag: `runtime-001728712f9fe4f2122f05a9d0ca20059e37a983`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
