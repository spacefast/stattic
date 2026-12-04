# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `cf9f17855e21029cea355aba832a524eed92bc5c`
- Runtime source hash: `7d4817bb6b1e89af31d35ba07ef0743f9dee893ec0778ff27bdd63c9274853a6`
- Matching release tag: `runtime-cf9f17855e21029cea355aba832a524eed92bc5c`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
