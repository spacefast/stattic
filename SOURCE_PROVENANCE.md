# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `b024f3e79188010c17d8ed2d53ebb691dbea6ab7`
- Runtime source hash: `e379c71a93be730884d8c7f916273efd7bcc0662a2a53c502bba4a53d66a5977`
- Matching release tag: `runtime-b024f3e79188010c17d8ed2d53ebb691dbea6ab7`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
