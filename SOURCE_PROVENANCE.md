# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `1b529512368bf9c61bba4af1384e23976e3922da`
- Runtime source hash: `5d7841c6331f012e5566f03d4afa389593a50eb404a3680228ba7dafb96bfbb6`
- Matching release tag: `runtime-1b529512368bf9c61bba4af1384e23976e3922da`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
