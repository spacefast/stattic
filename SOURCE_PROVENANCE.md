# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `e7002f91d212d2b4cfe696a8da608da4c28b7fa5`
- Runtime source hash: `e211ef3ffd096088510533ed9799876f47093657b61d4e0e2df1dc62eedfe6d2`
- Matching release tag: `runtime-e7002f91d212d2b4cfe696a8da608da4c28b7fa5`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
