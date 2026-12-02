# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `831f8f0aab851a1f1f97e0f8bde143d267ec3677`
- Runtime source hash: `c057654115dab4d1a5e2f4417166b0ffba149d69281b3e669904b040992f2afd`
- Matching release tag: `runtime-831f8f0aab851a1f1f97e0f8bde143d267ec3677`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
