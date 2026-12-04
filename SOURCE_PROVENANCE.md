# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `411fb521d3f07263bd0ae08da96aad314d04360b`
- Runtime source hash: `7b5b4a1b7cad43d55a8d652abadf85e8dcf28bf9f021058ab96c2647154440da`
- Matching release tag: `runtime-411fb521d3f07263bd0ae08da96aad314d04360b`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
