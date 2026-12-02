# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `badf430188ede36128c1caa98f74167aeff057ce`
- Runtime source hash: `b1452557f926897e431d85aeed50144501b5bcd0651930882906ac0cbf84254a`
- Matching release tag: `runtime-badf430188ede36128c1caa98f74167aeff057ce`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
