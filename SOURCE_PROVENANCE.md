# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `6b08f9229c91438a8241cd0b8b59dd90b42b3654`
- Runtime source hash: `0f474df931c3f308ac538a51231292089dd1c69fd346f7ee13eba943623bfb1a`
- Matching release tag: `runtime-6b08f9229c91438a8241cd0b8b59dd90b42b3654`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
