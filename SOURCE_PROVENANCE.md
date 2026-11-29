# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `f62a0882a1d0cf47fe3101407e3d300cda6965dd`
- Runtime source hash: `733f0082a74635ef14f6ca0c960d16017be797507deb7d237971741ef5bfc782`
- Matching release tag: `runtime-f62a0882a1d0cf47fe3101407e3d300cda6965dd`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
