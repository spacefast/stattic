# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `ad12d46e9a59b6c3710c08c83d9f256b90d7435f`
- Runtime source hash: `2cf8e9e16074e152e31a1922d0b51faf60760394721466fa893cd3f321a3e6cd`
- Matching release tag: `runtime-ad12d46e9a59b6c3710c08c83d9f256b90d7435f`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
