# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `ed5c927a581c4543501a4312cf5866e5eaa4965a`
- Runtime source hash: `c4702984dc4219c7950e5f74220f9bf2e22205602bb7b068b2f31fbff35ac61c`
- Matching release tag: `runtime-ed5c927a581c4543501a4312cf5866e5eaa4965a`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
