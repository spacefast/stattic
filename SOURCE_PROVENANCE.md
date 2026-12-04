# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `81a798e0902095e3104ced490df0fa2f067957e8`
- Runtime source hash: `1cc6aa7eca22b06e11133c53b6fd8a4b3fd5faaaa26c129570756642d6df640e`
- Matching release tag: `runtime-81a798e0902095e3104ced490df0fa2f067957e8`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
