# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `828a6a7e1824c3ee515008ccfa64d6d592084bbd`
- Runtime source hash: `f9b98a0dc31e2bfa11af037d8e442f1bb5ecdd3a18c13df24fade638a3a90f08`
- Matching release tag: `runtime-828a6a7e1824c3ee515008ccfa64d6d592084bbd`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
