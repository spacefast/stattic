# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `1358b9cb74999680affb5c88ed4d97881c6e3dcb`
- Runtime source hash: `ab300d1be63109fbd024a847e0f4b99f7c642bfdadf31e0bbac13f8f6b2718c5`
- Matching release tag: `runtime-1358b9cb74999680affb5c88ed4d97881c6e3dcb`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
