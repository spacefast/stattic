# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `ab7cd736523d28485c801aad6ef897da61b59aaf`
- Runtime source hash: `574135c5855a2eac1fc2201259fd77d26ece6a1293eca8e0bc3aa2111010eccc`
- Matching release tag: `runtime-ab7cd736523d28485c801aad6ef897da61b59aaf`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
