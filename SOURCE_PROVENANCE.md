# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `4f405fae0d7f0110f5e7e5ee3d5f40c2b129aa86`
- Runtime source hash: `e03162721613b1e3b54e4fd6fb658ffa567389ebdffd697d2662356c479edb2b`
- Matching release tag: `runtime-4f405fae0d7f0110f5e7e5ee3d5f40c2b129aa86`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
