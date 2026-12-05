# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `494a3913e72f71710f197e551a4cb2de4443266a`
- Runtime source hash: `f6724a52d744081d998a1ecba505cc86fbc8f2595998c42d6cf6d5e25e074860`
- Matching release tag: `runtime-494a3913e72f71710f197e551a4cb2de4443266a`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
