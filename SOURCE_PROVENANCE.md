# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `a5468c232e8ce84d29eb7f7fc9a8cf181fc772b9`
- Runtime source hash: `4455a374bba2967ed951075fdf2669d087c04b7003e9f765dbf1b66b5fc85b67`
- Matching release tag: `runtime-a5468c232e8ce84d29eb7f7fc9a8cf181fc772b9`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
