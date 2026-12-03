# Source provenance

The `main` branch is an automated, allowlisted source history of the Spacefast runtime.

- Source repository: `spacefast/monorepo`
- Source revision: `c078cd53fc3c20235ef2fb3dba363bb8ca2a3d89`
- Runtime source hash: `c27235c9f14995f425e0205c46cde32ebb5aa3491ff54b138c9eb177a474a1b1`
- Matching release tag: `runtime-c078cd53fc3c20235ef2fb3dba363bb8ca2a3d89`

The private monorepo is the development authority. Every published source
change appends an automated commit to this one-way public mirror. GitHub Actions
are intentionally disabled for this repository, and the exported tree contains
no workflow files.

The snapshot includes the allowlisted Rust runtime crates, PHP engine, runtime
tests, and selected runtime build scripts. It excludes the Spacefast control
plane, dashboards, infrastructure configuration, credentials, and build outputs.
