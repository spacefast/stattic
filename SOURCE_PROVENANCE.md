# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `fe2a499aa09a57c2e2db6a872364693180bba0b9`
- Runtime source hash: `e458aacf78d93dc711872f878d499328946aa6e9b562d1897dc00062214876a9`
- Matching release tag: `runtime-fe2a499aa09a57c2e2db6a872364693180bba0b9`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
