# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `f52efdb8740661480b6d33346303555e4009403a`
- Runtime source hash: `6ba3e64a93bf9f6170008ca01e0a9fe26e2833f941d48fe9c586a8ed2b79644c`
- Matching release tag: `runtime-f52efdb8740661480b6d33346303555e4009403a`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
