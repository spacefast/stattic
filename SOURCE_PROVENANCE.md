# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `081435e3054c948b5af8e036ffe061e81b8255af`
- Runtime source hash: `93556fb23263bb99eb91d4f8a25a9e7f43385f6e5db2d93d54eb17efb504c641`
- Matching release tag: `runtime-081435e3054c948b5af8e036ffe061e81b8255af`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
