# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `d665b20c4de022867ae0f3215e1de3c0180e3420`
- Runtime source hash: `5bda8279ae937b7d166126b370a7f1c8cc29515ad98ad3ae2753ccf03ade0d3d`
- Matching release tag: `runtime-d665b20c4de022867ae0f3215e1de3c0180e3420`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
