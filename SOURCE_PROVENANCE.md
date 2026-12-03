# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `97d872cf383bfa9d450419c08134cedc7c517701`
- Runtime source hash: `f4c7948b652ac5ce40686db72ecae67dbde469b563ecf54f7bf2c543e1447060`
- Matching release tag: `runtime-97d872cf383bfa9d450419c08134cedc7c517701`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
