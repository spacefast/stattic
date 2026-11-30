# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `d7873f47eaf9aefa08297ae8e91adab42eee1cf3`
- Runtime source hash: `7dd58ccca5cea1197b6aa78a886df53cb858b0cae248b886d35440bfbaba34b5`
- Matching release tag: `runtime-d7873f47eaf9aefa08297ae8e91adab42eee1cf3`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
