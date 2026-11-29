# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `1f594b696cd4e1a0944aa5590cace2e397f565eb`
- Runtime source hash: `2add705406129d5aef2d8012300abeb67757e9252e0bc5e2e9823f8984a00583`
- Matching release tag: `runtime-1f594b696cd4e1a0944aa5590cace2e397f565eb`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
