# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `655ca69ad2764058dba3221896289f8a5345bcfc`
- Runtime source hash: `fd27d6b232a146a5bd244569b49adcfca7efc0d1e49783f2d301a7697ffddaba`
- Matching release tag: `runtime-655ca69ad2764058dba3221896289f8a5345bcfc`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
