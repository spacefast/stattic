# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `3e1fc0e08822af860f9d4bd2364f3c1a9b1a74f9`
- Runtime source hash: `8ea3b6554221906d42282d9833ae3f6b4e30dc9418ae59d9f963e902707d6d87`
- Matching release tag: `runtime-3e1fc0e08822af860f9d4bd2364f3c1a9b1a74f9`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
