# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `e942030bbc0a3dfb3fd8d006e93177fef6b7a349`
- Runtime source hash: `4b63a4e97483a6b18ae9069cb822565254f0d3b15087ef7d9d6f0c6893903dc3`
- Matching release tag: `runtime-e942030bbc0a3dfb3fd8d006e93177fef6b7a349`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
