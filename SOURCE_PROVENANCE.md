# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `baef6031daf622a777d1abd91dc6554048b0770e`
- Runtime source hash: `7691769f4dae5309dce7a6b79604e167431e45563096d671dc646111c97f5907`
- Matching release tag: `runtime-baef6031daf622a777d1abd91dc6554048b0770e`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
