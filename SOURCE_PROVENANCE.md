# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `d2188f866c84d20d761be4af0a30ea0376df883f`
- Runtime source hash: `1b40d483a056ac6a02492b832166d1cf97bc49d1e90eb2c62c0e45c26a2c3351`
- Matching release tag: `runtime-d2188f866c84d20d761be4af0a30ea0376df883f`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
