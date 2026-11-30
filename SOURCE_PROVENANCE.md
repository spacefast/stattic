# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `89f1f06cc250df3ced24bb1500194aae14369908`
- Runtime source hash: `b81936cabbc412c6e9f889c71326262e132d6903dac7d859551050b073ffdbed`
- Matching release tag: `runtime-89f1f06cc250df3ced24bb1500194aae14369908`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
