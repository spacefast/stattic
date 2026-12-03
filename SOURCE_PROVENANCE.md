# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `7aa1b52e966ad21075a1ef53c63eb9401340da72`
- Runtime source hash: `21216b9df0415c04a7dea544017b2f589859256b669d02d38b9851935c2efbab`
- Matching release tag: `runtime-7aa1b52e966ad21075a1ef53c63eb9401340da72`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
