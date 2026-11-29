# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `97e75515ed39690596a1dc801c6bdbcc2f111acb`
- Runtime source hash: `c5fc5fe8f997efdf1cb40634967e1bb68b21608f96abf3551557ecbc6e721d21`
- Matching release tag: `runtime-97e75515ed39690596a1dc801c6bdbcc2f111acb`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
