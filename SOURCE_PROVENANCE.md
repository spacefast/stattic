# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `4588cfe528455532c36db6be564c3fcf07dea7bd`
- Runtime source hash: `ba82d31b6d445f562167c80a8edd5cd4923704b90651255f79b3e09cd461376d`
- Matching release tag: `runtime-4588cfe528455532c36db6be564c3fcf07dea7bd`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
