# The database module

Added by `spacepress add db`. Everything here is yours to change.

Your app now has two kinds of storage, and each builder always picks the same one:

| | `collection()` | `table()` |
|---|---|---|
| Stored as | WordPress posts and post meta | its own SQL table |
| Edited in | the WordPress editor: drafts, revisions, publishing | your app, through the API and the typed client |
| Good for | what people write and publish | rows your app filters, sorts, counts and joins |

Post meta has no column types and no foreign keys, and filtering or sorting on it is slow. Data
your app queries belongs in a table.

## Files

- `sp/tables.ts`: example tables. Any `.ts` file under `sp/` works; a `table()` registers
  under its export name.
- `tables.client.ts`: the example tables from a frontend, through the generated client.
- `tsconfig.json` is yours and is not changed. For `tsc` to check the two files above, its
  `include` needs `"sp/**/*.ts"` and `"*.client.ts"`. A project from
  `npm create spacepress` already has both.
- `sp/_generated/migrations/`: each migration has `ops.json` and `migration.sql`.
  Commit these files. The next build uses the previous operations to plan schema changes.

## Changing the schema

Edit the tables and run `spacepress build`. Read the generated migration before deploying.

- Give a new field on a populated table a default value or make it optional.
- Removing a field or table from the schema retires it and keeps its stored data.
- To rename the export for `wp_sp_tasks`, set `storageName: "tasks"` on the table.
  Omit the WordPress prefix and `sp_`.
- To rename a field stored in SQL column `old_sql`, use `.column("old_sql")` on the new field.
  Add `.alias("oldField")` if REST clients still send the previous API field name `oldField`.

## Reading and writing

- From a browser or another server: the generated client (`first.tasks.list(...)`) or
  `/wp-json/spacepress/v1/tasks`. Both apply the table's `access` rules.
- From a query, mutation, hook or job: use `ctx.db.tasks.list()`, `ctx.db.tasks.create()` and the rest (or `import { db } from "spacepress/server"` in async server components and standalone helpers). A mutation runs in one transaction with everything it writes, to tables and to WordPress content alike; a throw rolls all of it back.
