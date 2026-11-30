# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `e8b43718acfb92406289b02ec88caf035ae96513`
- Runtime source hash: `821edf154b756601b17f1376409bb50a77c303d20bf0ce0a45c7caf09cbfdafe`
- Matching release tag: `runtime-e8b43718acfb92406289b02ec88caf035ae96513`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
