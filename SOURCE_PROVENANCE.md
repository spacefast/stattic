# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `ee1f135a0b1c41b05ee52b2ba2dec2d47b37f9a2`
- Runtime source hash: `b2f3a9222d0e62126c2a085e8f9bcddb06291acfc3dfcb31626261e52f8331c7`
- Matching release tag: `runtime-ee1f135a0b1c41b05ee52b2ba2dec2d47b37f9a2`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
