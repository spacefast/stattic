# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `b0a9e3147ce143e1b44fe824e2c0eea536cd69cf`
- Runtime source hash: `5535e5da2776218e4f78072a06d4e58a8fb6962d9b86ff8ef50d1f89e1d13fe0`
- Matching release tag: `runtime-b0a9e3147ce143e1b44fe824e2c0eea536cd69cf`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
