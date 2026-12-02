# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `66ac9aaa819c2411f9dd8f09cff006787281675d`
- Runtime source hash: `ce44ab7a5dc5044d89f16e40a7dc98db0f667ef968cff6fa06e1ecfc28f1ca8c`
- Matching release tag: `runtime-66ac9aaa819c2411f9dd8f09cff006787281675d`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
