# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `4fb5a3dfa69766fdf71d6be40d7222e650521d0f`
- Runtime source hash: `a25e48b53af7e05567a321a4aad5d04bd7931b44ad5aab67359cc1d320aba032`
- Matching release tag: `runtime-4fb5a3dfa69766fdf71d6be40d7222e650521d0f`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
