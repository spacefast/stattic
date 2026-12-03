# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `0f38c0c7ed618536e34110dca33562162defa242`
- Runtime source hash: `39c9f16d3312eda5b00afdcad65d98c3c6faf760919534a14a23b40b1a50b172`
- Matching release tag: `runtime-0f38c0c7ed618536e34110dca33562162defa242`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
