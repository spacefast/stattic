// SpacePress typed client runtime. `spacepress build` copies this file next to the generated `types.ts`
// (interfaces) and `schema.ts` (the SCHEMA descriptor) in `sp/_generated/client/`. Do not edit the copy.
//
// No dependencies; `fetch`-based; erasable TypeScript only, so Node (type stripping), Bun, Deno and
// bundlers run it as-is. A kind's list, get, create, update, delete, paginate and staged steps, an
// action and a global are the app's WordPress Abilities, run through core's run route
// (`/wp-json/wp-abilities/v1/abilities/<app>/<name>/run`). The app's own REST routes
// (`/wp-json/spacepress/v1/…`) carry the rest: `count()` and subscriptions (`_live`), media,
// revisions, soft-delete restore and purge, `auth.me()`, uploads, file streams, sign-in, the schema,
// and every call on a kind that has no abilities (a taxonomy). On a WordPress page `createClient()` reads the site's REST root, the
// app API's namespace and, for a signed-in visitor, the REST nonce the page prints for it.

import { SCHEMA } from "./schema.ts";
import type { Actions, Collections, Globals, Locale, Media, PrivateFile, RevisionDiff, RevisionSummary, Status, User } from "./types.ts";

export type * from "./types.ts";
export { SCHEMA };

// ---------------------------------------------------------------------------
// Types derived from the generated interfaces and the SCHEMA descriptor
// ---------------------------------------------------------------------------

type Descriptor = typeof SCHEMA;
type CollectionDescriptors = Descriptor["collections"];

/** Schema keys of every collection (`client.<key>`). */
export type CollectionKey = keyof Collections & keyof CollectionDescriptors & string;

type Row<K extends CollectionKey> = Collections[K]["row"];
type Rels<K extends CollectionKey> = CollectionDescriptors[K]["relations"];
type IdOf<K extends CollectionKey> = Row<K>[CollectionDescriptors[K]["primaryKey"] & keyof Row<K>];

/** `with` keys that load something (`false`/`undefined` entries load nothing). */
type Requested<W> = { [P in keyof W]-?: W[P] extends false | undefined | null ? never : P }[keyof W];

type NestedWith<V> = V extends { with: infer W } ? W : {};

type RelationValue<R, V> = R extends { kind: "one"; collection: infer T extends CollectionKey; optional: infer O }
  ? RowWith<T, NestedWith<V>> | (O extends false ? never : null)
  : R extends { kind: "many"; collection: infer T extends CollectionKey }
    ? RowWith<T, NestedWith<V>>[]
    : never;

type WithValue<K extends CollectionKey, P, V> = P extends keyof Rels<K>
  ? RelationValue<Rels<K>[P], V>
  : P extends CollectionDescriptors[K]["mediaList"][number]
    ? Media[] | (null extends Row<K>[P & keyof Row<K>] ? null : never)
    : P extends CollectionDescriptors[K]["media"][number]
      ? Media | null
      : P extends CollectionDescriptors[K]["files"][number]
        ? PrivateFile | number | (null extends Row<K>[P & keyof Row<K>] ? null : never)
        : never;

/**
 * A row of collection `K` loaded with `with: W`: `one` relations become the related row (or null when
 * optional), `many` relations a list, and requested media columns are replaced in place by media rows.
 * Requested file columns become the file row when the bucket's read rule admits the viewer, else stay the id.
 */
export type RowWith<K extends CollectionKey, W> = [Requested<W>] extends [never]
  ? Row<K>
  : ([Requested<W> & keyof Row<K>] extends [never] ? Row<K> : Omit<Row<K>, Requested<W> & keyof Row<K>>) & {
      -readonly [P in Exclude<Requested<W>, OptionalKeys<Row<K>>>]: WithValue<K, P, W[P]>;
    } & {
      // A column the viewer may not read (field access) stays optional when populated.
      -readonly [P in Extract<Requested<W>, OptionalKeys<Row<K>>>]?: WithValue<K, P, W[P]>;
    };

type OptionalKeys<T> = { [P in keyof T]-?: {} extends Pick<T, P> ? P : never }[keyof T] & PropertyKey;

/** Rejects `with` keys that are neither relations nor media columns (`with: { autor: true }`). */
type ExactWith<K extends CollectionKey, W> = W & { [P in Exclude<keyof W, keyof Collections[K]["with"]>]: never };

type StatusQuery<K extends CollectionKey> = CollectionDescriptors[K]["drafts"] extends true
  ? { /** Shorthand for `where: { status }` (ANDed with `where`). */ status?: Status }
  : {};

type LocaleQuery<K extends CollectionKey> = CollectionDescriptors[K]["localized"] extends true
  ? { /** Rows in this locale, falling back to the default locale per translation group; `"*"` = every row. Default: the default locale. */ locale?: Locale | "*" }
  : {};

export type ListQuery<K extends CollectionKey, W = Collections[K]["with"]> = {
  where?: Collections[K]["filter"];
  /** `{ createdAt: "desc", title: "asc" }` or the wire form `"-createdAt,title"`. */
  orderBy?: Collections[K]["order"];
  limit?: number;
  offset?: number;
  search?: string;
  with?: W;
  /** Soft-delete filter: `"exclude"` (default), `"include"`, or `"only"`. Non-default modes require `restore` or `delete` access. */
  deleted?: "exclude" | "include" | "only";
} & StatusQuery<K> & LocaleQuery<K>;

/**
 * A read. Await it for one answer, or `subscribe` to keep it current: the callback gets the result
 * now and again whenever it changes, always as this client's visitor reads it.
 */
export interface Query<T> extends Promise<T> {
  /** The same for the same call with the same arguments: what a cache or a hook keys on. */
  readonly key: string;
  /**
   * Calls `onData` with the result, and again each time it changes. `onError` gets the problem of a
   * read the server refuses (a `get` whose row is missing or unreadable is a 404) and network
   * failures; the subscription continues. `seed` is an answer rendered on the server
   * (`SpacePress\Live\Module::evaluate`): its data is delivered at once and its token sent with the
   * first request. Returns a function that ends the subscription.
   */
  subscribe(onData: (data: T) => void, onError?: (error: SpacePressError) => void, seed?: { token: string; data: T }): () => void;
  /**
   * Shows subscribers `update(current)` at once, before the server has answered a write. Call
   * `settle()` when the write succeeded (the change stays until the server's next answer replaces
   * it) or `rollback()` when it failed (subscribers get the server's data back).
   */
  optimistic(update: (current: T) => T): { settle(): void; rollback(): void };
}

export interface CollectionClient<K extends CollectionKey> {
  list<const W extends Collections[K]["with"] = Extract<{}, Collections[K]["with"]>>(q?: ListQuery<K, ExactWith<K, W>>): Query<RowWith<K, W>[]>;
  /**
   * One page and the `cursor` of the next (null on the last page): pass it back as `cursor`. A page
   * with `offset` can be awaited but not subscribed to (`subscribe` throws): subscribe by `cursor`.
   */
  paginate<const W extends Collections[K]["with"] = Extract<{}, Collections[K]["with"]>>(
    q?: ListQuery<K, ExactWith<K, W>> & { cursor?: string | null },
  ): Query<{ rows: RowWith<K, W>[]; cursor: string | null }>;
  /** With `locale`, the row of `id`'s translation group in that locale (or its fallback). */
  get<const W extends Collections[K]["with"] = Extract<{}, Collections[K]["with"]>>(id: IdOf<K>, q?: { with?: ExactWith<K, W> } & LocaleQuery<K>): Query<RowWith<K, W>>;
  /** How many rows `list` with this filter would return without a limit. */
  count(q?: { where?: Collections[K]["filter"] } & StatusQuery<K> & LocaleQuery<K>): Query<number>;
  create(data: Collections[K]["insert"]): Promise<Row<K>>;
  /**
   * On a collection, add `_rev` (from a read) to the patch to refuse the update when the row changed
   * since: a 409 `stale_revision`. While someone else has the row open in the editor the update is a
   * 409 `locked`; `takeover: true` takes over their edit lock.
   */
  update(id: IdOf<K>, patch: Collections[K]["patch"] & WriteConditions): Promise<Row<K>>;
  delete(id: IdOf<K>, options?: WriteConditions): Promise<Row<K>>;
  /** Restores a soft-deleted row (and any cascade-deleted children sharing its deletion group). */
  restore(id: IdOf<K>): Promise<Row<K>>;
  /** Permanently removes the row from storage (default access `"system"`). */
  purge(id: IdOf<K>): Promise<Row<K>>;
  /** `list(q).subscribe(onRows, onError)`. Returns a function that stops watching. */
  watch<const W extends Collections[K]["with"] = Extract<{}, Collections[K]["with"]>>(
    q: ListQuery<K, ExactWith<K, W>> | undefined,
    onRows: (rows: RowWith<K, W>[]) => void,
    onError?: (error: SpacePressError) => void,
  ): () => void;
  revisions: {
    /** Newest first. Needs `update` access on the row. */
    list(id: IdOf<K>): Promise<RevisionSummary[]>;
    get(id: IdOf<K>, revisionId: number): Promise<Row<K>>;
    /** Diffs two revisions (by version or revision id) as this viewer may read them. */
    diff(id: IdOf<K>, fromVersion: number, toVersion: number): Promise<RevisionDiff<Row<K>>>;
    /** Runs the update pipeline with the revision as the patch; returns the updated row. */
    restore(id: IdOf<K>, revisionId: number): Promise<Row<K>>;
  };
  /**
   * Save `patch` as the item's staged version: the live row stays as it is until `promote`. One
   * staged version per item, shared by everyone who may update it; each call adds to it. Post
   * kinds only. Every staged call needs `update` access on the row, and answers 404 without it.
   */
  stage(id: IdOf<K>, patch: Collections[K]["patch"] & WriteConditions): Promise<StagedVersion<K>>;
  /** The staged version: the row as it would be once promoted. 404 when nothing is staged. */
  staged(id: IdOf<K>): Promise<StagedVersion<K>>;
  /** The staged fields whose value differs from the live row, with both values. */
  compare(id: IdOf<K>): Promise<StagedComparison<K>>;
  /**
   * Make the staged version live, as an update of the row by the caller. With `at` (a future ISO
   * time) the promote is scheduled instead, and `at: null` cancels a scheduled one; both return
   * the staged version.
   */
  promote(id: IdOf<K>, options?: WriteConditions): Promise<Row<K>>;
  promote(id: IdOf<K>, options: { at: string | null } & WriteConditions): Promise<StagedVersion<K>>;
  /** End the staged version. It stays in the row's revisions, as `revision`. */
  discard(id: IdOf<K>, options?: WriteConditions): Promise<{ revision: number }>;
  /** A signed link to the staged version that works without signing in for `ttl` seconds (an hour by default). */
  previewLink(id: IdOf<K>, options?: { ttl?: number }): Promise<StagedPreview>;
}

/** A staged version: the row once promoted, the fields that are staged, who staged last. */
/**
 * A write's conditions on a collection's row: `_rev`, the token a read returned (the row's own, or a
 * staged version's for stage, promote and discard), refuses the write if the row changed since;
 * `takeover` takes over another user's edit lock.
 */
export interface WriteConditions {
  _rev?: string;
  takeover?: boolean;
}

export interface StagedVersion<K extends CollectionKey> {
  /** The revision holding it. */
  id: number;
  row: Row<K>;
  fields: (keyof Row<K> & string)[];
  by: { id: number; name: string } | null;
  at: string;
  /** When a scheduled promote runs, or null. */
  promoteAt: string | null;
  /** The staged version's token, for the next stage, promote or discard. */
  _rev: string;
  /** Why the last scheduled promote did not run. */
  error?: { code: string; detail: string; at: string };
}

export interface StagedComparison<K extends CollectionKey> extends Omit<StagedVersion<K>, "row" | "fields"> {
  changes: { [F in keyof Row<K> & string]: { field: F; live: Row<K>[F]; staged: Row<K>[F] } }[keyof Row<K> & string][];
}

export interface StagedPreview {
  token: string;
  expiresAt: string;
  /** Reads the staged version without signing in. */
  api: string;
  /** The item's own page showing the staged version, when the kind has a public URL. */
  url: string | null;
}

export interface MediaQuery {
  where?: Record<string, unknown>;
  orderBy?: Record<string, "asc" | "desc"> | string;
  limit?: number;
  offset?: number;
}

export interface MediaClient {
  list(q?: MediaQuery): Promise<Media[]>;
  get(id: number): Promise<Media>;
  /** `multipart/form-data` with fields `file` and `alt`. */
  upload(file: Blob, opts?: { alt?: string; filename?: string }): Promise<Media>;
  /** Editors only. A new `focal` point (0..1 from the top-left) regenerates every `cover` size. */
  update(id: number, patch: { alt?: string | null; focal?: { x: number; y: number } | null }): Promise<Media>;
  delete(id: number): Promise<Media>;
}

export interface FileBucketClient {
  /** `multipart/form-data` field `file`; the bucket's `accept`, `maxBytes` and `create` rule apply. */
  upload(file: Blob, opts?: { filename?: string }): Promise<PrivateFile>;
  /** The row with a fresh `url`: a signed download link valid for 5 minutes. */
  get(id: number): Promise<PrivateFile>;
  delete(id: number): Promise<PrivateFile>;
}

export type FilesClient = { readonly [B in Descriptor["buckets"][number]]: FileBucketClient };

export type ActionsClient = {
  [A in keyof Actions]: {} extends Actions[A]["input"]
    ? (input?: Actions[A]["input"]) => Promise<Actions[A]["output"]>
    : (input: Actions[A]["input"]) => Promise<Actions[A]["output"]>;
};

export type GlobalsClient = {
  [G in keyof Globals]: {
    get(): Promise<Globals[G]["row"]>;
    update(patch: Globals[G]["patch"]): Promise<Globals[G]["row"]>;
  };
};

/** The tokens a signed-in client holds (`auth.session()`). */
export interface Session {
  accessToken: string;
  refreshToken: string;
  /** Epoch milliseconds. */
  expiresAt: number;
}

export interface AuthClient {
  /** Redirects to `<issuer>/authorize` (PKCE S256); the promise never settles. */
  signIn(opts?: { returnTo?: string }): Promise<never>;
  /** On the redirect URI: exchanges `?code` at `<issuer>/token`, keeps the tokens, returns the user. */
  handleCallback(): Promise<User>;
  /** Starts a guest session (`role: "guest"`) and keeps its tokens. */
  guest(): Promise<User>;
  /** Sends the current guest to the issuer's screens to upgrade in place; never settles. */
  upgrade(): Promise<never>;
  /** The signed-in user (with `member`, the auth collection row, when the app has one), or null. */
  me(): Promise<User | null>;
  /** Revokes the session and forgets the tokens; also signs out at the issuer when `returnTo` is given. */
  signOut(opts?: { returnTo?: string }): Promise<void>;
  /** The held tokens, for server-side callers that forward them; null when signed out. */
  session(): Session | null;
}

/** Reference to a query accepted by `client.cache` (a `Query`, an `api.<kind>.list(...)` ref, or a cache key). */
export type CacheTarget<T = unknown> =
  | Query<T>
  | { readonly __sp: "query"; readonly kind: string; readonly op: "list" | "get" | "count" | "paginate"; readonly id?: string | number; readonly args?: Record<string, unknown> }
  | string;

/** Normalized per-page query cache exposed at `client.cache`. */
export interface ClientCache {
  get<T = unknown>(target: CacheTarget<T>): T | undefined;
  set<T = unknown>(target: CacheTarget<T>, valueOrUpdater: T | ((current: T | undefined) => T)): { settle(): void; rollback(): void };
  optimistic<T = unknown>(target: CacheTarget<T>, update: (current: T) => T): { settle(): void; rollback(): void };
  updateKind(kind: string, update: (current: unknown, descriptor: { kind?: string; op: string; id?: string | number; args?: Record<string, unknown> }) => unknown): { settle(): void; rollback(): void };
  invalidate(topics?: string | readonly string[]): void;
  revisions(): Record<string, number>;
  applyRevisions(revs: Record<string, number>): string[];
  sync(topics?: Record<string, number>): Promise<{ status: number; revisions: Record<string, number>; changed: string[] }>;
}

export type Client = { readonly [K in CollectionKey]: CollectionClient<K> } & {
  readonly media: MediaClient;
  readonly files: FilesClient;
  readonly actions: ActionsClient;
  readonly globals: GlobalsClient;
  readonly auth: AuthClient;
  readonly cache: ClientCache;
  /** `GET /wp-json/spacepress/v1`: the app's description (kinds, fields, globals, actions), as `spacepress pull` reads it. */
  schema(): Promise<unknown>;
};

/** One committed transaction's changes, as the runtime's `sp_realtime_changes` hook sends them. */
export interface ChangeNotice {
  id: string;
  at: string;
  /** `ids: null` means "some rows changed": too many to list, or ids withheld from a shared room. */
  changes: { collection: string; ops: ("create" | "update" | "delete")[]; ids: (string | number)[] | null }[];
}

/**
 * Delivers change notices from the host (Cast, a WebSocket relay, Pusher, ...). SpacePress ships none.
 * `connect` starts delivery and returns a stop function; call `status("live")` once notices flow
 * and `status("down")` when they stop, so the client polls meanwhile.
 */
export interface RealtimeTransport {
  connect(deliver: (notice: ChangeNotice) => void, status: (state: "live" | "down") => void): () => void;
}

export interface RealtimeOptions {
  /** The transport. Default: the one a host registered with `registerRealtimeTransport`; `false` = polling only. */
  transport?: RealtimeTransport | false;
  /**
   * How often subscriptions ask the server while no transport is live. Default: adaptive, between
   * the bounds the server gives (2 s after a change, growing by half up to 30 s while nothing
   * changes, each wait jittered by 20%). `{ min, max }` sets the bounds, a number a fixed interval,
   * and `false` turns polling off. A hidden tab doesn't poll; it asks once when it is shown again.
   */
  pollMs?: number | false | { min?: number; max?: number };
  /**
   * A slow safety refresh while the transport is live, covering a notice the transport lost.
   * Default 60000 with up to ±20% jitter per refresh; `false` turns it off.
   */
  livePollMs?: number | false;
  /** Enable lightweight `GET /_sync?topics=...` 304 revision checks on poll ticks (default: true). */
  sync?: boolean;
  /** Enable Spacefast Server-Sent Events (`GET /_events?topics=...`) push invalidation (default: auto from page capability). */
  sse?: boolean;
  /** Optional custom `EventSource` constructor (for tests or non-browser runtimes). */
  EventSource?: new (url: string, init?: { withCredentials?: boolean }) => EventSourceLike;
}

export interface EventSourceLike {
  readonly readyState: number;
  addEventListener(type: string, listener: (event: { data?: string; lastEventId?: string }) => void): void;
  removeEventListener?(type: string, listener: (event: { data?: string; lastEventId?: string }) => void): void;
  close(): void;
}

/**
 * The page-wide registry, on `globalThis` so a host script and an app bundle that each carry their
 * own copy of this client still meet.
 */
interface Registry {
  transport?: RealtimeTransport;
  waiters: Set<() => void>;
}
function registry(): Registry {
  const g = globalThis as { __spRealtime?: Registry };
  return (g.__spRealtime ??= { waiters: new Set() });
}

/** For host scripts: every client on this page, created before or after, uses this transport by default. */
export function registerRealtimeTransport(transport: RealtimeTransport): void {
  const r = registry();
  r.transport = transport;
  for (const wake of [...r.waiters]) wake();
}

export interface ClientOptions {
  /**
   * The site's REST root: "https://x.test/wp-json" (or "https://x.test/?rest_route=" without pretty
   * permalinks; WordPress names it in the `Link: <…>; rel="https://api.w.org/"` header of every page).
   * The app's API URL ("https://x.test/wp-json/spacepress/v1") is accepted too, and a site URL without
   * either is taken as its `/wp-json`. Default: the root a SpacePress page names for the client, else
   * `/wp-json` on the page's origin.
   */
  url?: string;
  /**
   * The app API's route below the REST root, when the site serves it somewhere other than
   * `/spacepress/v1` (`sp_api_namespace`). With it, `url` is taken as the REST root as given, so a
   * site with another REST prefix (`https://x.test/api`) works too. A SpacePress page names both.
   */
  api?: string;
  /**
   * Use what a WordPress page prints for the client (`wp-script-module-data-@spacepress/client`): its
   * REST root and the app API's namespace (unless `url` is given), and a signed-in visitor's REST
   * nonce (unless `fetch`, `headers`, `nonce` or `auth` brings another credential; `true` uses it
   * anyway). Default: on; `false` ignores the page.
   */
  wordpress?: boolean;
  /** WordPress cookie auth: the REST nonce; sent as `X-WP-Nonce` with `credentials: "same-origin"`. */
  nonce?: string;
  fetch?: typeof fetch;
  /** Extra headers on every request (e.g. `Authorization: Basic ...` for application passwords). They win over the above. */
  headers?: Record<string, string>;
  /** Frontend sign-in (design §6.2). */
  auth?: AuthOptions;
  /** Live updates for `subscribe` and `watch`. */
  realtime?: RealtimeOptions;
}

export interface AuthOptions {
  /** The spacepress-identity OIDC issuer (`https://x.test/identity`). Default: `issuer` from `GET /auth/config`. */
  issuer?: string;
  /** The registered application's client id. */
  clientId?: string;
  /** Where the issuer sends the browser back (the page that calls `handleCallback()`). */
  redirectUri?: string;
  /** Where tokens live: in memory (default) or `sessionStorage` under `spacepress.auth:<base url>`. */
  storage?: "memory" | "session";
  /** A write rejected as unauthenticated while signed out starts a guest session and is retried once. */
  guests?: boolean;
}

// ---------------------------------------------------------------------------
// Errors
// ---------------------------------------------------------------------------

/** RFC 9457 problem document, as the runtime sends it. */
export interface Problem {
  type: string;
  title: string;
  status: number;
  code: string;
  detail: string;
  pointer?: string;
}

/** Thrown for every non-2xx response; the fields are the problem document. Network failures: status 0, code "network". */
export class SpacePressError extends Error {
  readonly status: number;
  readonly code: string;
  readonly detail: string;
  readonly title: string;
  readonly type: string;
  readonly pointer?: string;

  constructor(problem: Problem) {
    super(problem.detail);
    this.name = "SpacePressError";
    this.status = problem.status;
    this.code = problem.code;
    this.detail = problem.detail;
    this.title = problem.title;
    this.type = problem.type;
    this.pointer = problem.pointer;
  }
}

function networkError(detail: string): SpacePressError {
  return new SpacePressError({ type: "about:blank", title: "Network error", status: 0, code: "network", detail });
}

// ---------------------------------------------------------------------------
// Wire encoding
// ---------------------------------------------------------------------------

type Json = Record<string, unknown>;

const isObject = (v: unknown): v is Json => typeof v === "object" && v !== null && !Array.isArray(v);

/** `{ a: "asc", b: "desc" }` → `"a,-b"`. */
function orderParam(order: unknown): string {
  if (typeof order === "string") return order;
  if (!isObject(order)) return "";
  return Object.entries(order)
    .filter(([, dir]) => dir === "asc" || dir === "desc")
    .map(([col, dir]) => (dir === "desc" ? `-${col}` : col))
    .join(",");
}

/** `"a,-b"` → `{ a: "asc", b: "desc" }` (nested `with` options travel as JSON objects). */
function orderObject(order: unknown): unknown {
  if (typeof order !== "string") return order;
  const out: Record<string, "asc" | "desc"> = {};
  for (const part of order.split(",").map((s) => s.trim()).filter(Boolean)) {
    out[part.replace(/^[-+]/, "")] = part.startsWith("-") ? "desc" : "asc";
  }
  return out;
}

function withJson(w: Json): Json {
  const out: Json = {};
  for (const [name, v] of Object.entries(w)) {
    if (v === true) out[name] = true;
    else if (isObject(v)) {
      out[name] = {
        ...v,
        ...(v.orderBy !== undefined ? { orderBy: orderObject(v.orderBy) } : {}),
        ...(isObject(v.with) ? { with: withJson(v.with) } : {}),
      };
    }
  }
  return out;
}

/** Comma list when every entry is `true`; JSON when any entry carries options. */
function withParam(w: unknown): string {
  if (!isObject(w)) return "";
  const json = withJson(w);
  const names = Object.keys(json);
  if (names.length === 0) return "";
  return names.some((n) => json[n] !== true) ? JSON.stringify(json) : names.join(",");
}

function listParams(q: Json | undefined): URLSearchParams {
  const p = new URLSearchParams();
  if (!q) return p;
  if (q.where !== undefined) p.set("where", JSON.stringify(q.where));
  if (typeof q.status === "string") p.set("status", q.status);
  if (typeof q.locale === "string") p.set("locale", q.locale);
  if (typeof q.deleted === "string") p.set("deleted", q.deleted);
  if (q.orderBy !== undefined) {
    const order = orderParam(q.orderBy);
    if (order) p.set("orderBy", order);
  }
  if (typeof q.limit === "number") p.set("limit", String(q.limit));
  if (typeof q.offset === "number") p.set("offset", String(q.offset));
  if (typeof q.search === "string" && q.search !== "") p.set("search", q.search);
  const w = withParam(q.with);
  if (w) p.set("with", w);
  return p;
}

/** One subscribed read, as `POST /_live` takes it: the kind query API's call on a kind. */
type ReadCall =
  | { kind: string; op: "list" | "paginate" | "get" | "count"; args?: Json; id?: string | number }
  /** One `<Live>` region of a page (SpacePress's own pages only): `{ html, kinds }`. */
  | { kind?: undefined; op: "page"; args: { url: string; region: string }; id?: undefined };

/** The client's query as that call's arguments: `status` folded into `where`, `orderBy` as an object. */
function liveArgs(q: Json | undefined): Json {
  const args: Json = {};
  if (!q) return args;
  const where = typeof q.status !== "string" ? q.where : q.where === undefined ? { status: q.status } : { AND: [q.where, { status: q.status }] };
  if (where !== undefined) args.where = where;
  const order = orderObject(q.orderBy);
  if (isObject(order) && Object.keys(order).length > 0) args.orderBy = order;
  if (typeof q.limit === "number") args.limit = q.limit;
  if (typeof q.offset === "number") args.offset = q.offset;
  if (typeof q.cursor === "string") args.cursor = q.cursor;
  if (typeof q.search === "string" && q.search !== "") args.search = q.search;
  if (typeof q.locale === "string") args.locale = q.locale;
  if (typeof q.deleted === "string") args.deleted = q.deleted;
  if (isObject(q.with) && Object.keys(withJson(q.with)).length > 0) args.with = withJson(q.with);
  return args;
}

/** Deterministic JSON serialization so equivalent argument objects normalize to one cache key while preserving `orderBy` sort precedence. */
function stableStringify(value: unknown, preserveOrder = false, inWhere = false): string {
  if (value === null || typeof value !== "object") return JSON.stringify(value);
  if (Array.isArray(value)) return `[${value.map((item) => (item === undefined ? "null" : stableStringify(item, preserveOrder, inWhere))).join(",")}]`;
  const entries = Object.entries(value as Record<string, unknown>).filter(([, v]) => v !== undefined);
  if (!preserveOrder) entries.sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));
  return `{${entries.map(([k, v]) => `${JSON.stringify(k)}:${stableStringify(v, preserveOrder || (!inWhere && k === "orderBy"), inWhere || k === "where")}`).join(",")}}`;
}

/** Parse a wire `X-SpacePress-Revisions` header (`buckets:4,tasks:15`) into a map. */
function parseRevisionsHeader(header: string | null | undefined): Record<string, number> | null {
  if (!header) return null;
  const out: Record<string, number> = {};
  let count = 0;
  for (const part of header.split(",")) {
    const trimmed = part.trim();
    if (!trimmed) continue;
    const colon = trimmed.lastIndexOf(":");
    if (colon <= 0) continue;
    const topic = trimmed.slice(0, colon).trim();
    const rev = Number(trimmed.slice(colon + 1).trim());
    if (topic && Number.isInteger(rev) && rev >= 0) {
      out[topic] = rev;
      count++;
    }
  }
  return count > 0 ? out : null;
}

const seg = (v: string | number) => encodeURIComponent(String(v));

/** A GET or DELETE ability's input, as core's run route reads it: `?input=<JSON>` (Abilities\Register::jsonInput). */
function inputQuery(input: Json): URLSearchParams | undefined {
  return Object.keys(input).length === 0 ? undefined : new URLSearchParams({ input: JSON.stringify(input) });
}

/** The opaque cursor of the page that starts at `offset`: the same `{ offset }` the server's paginate issues. */
function encodeCursor(offset: number): string {
  return btoa(JSON.stringify({ offset })).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

function decodeCursor(cursor: string): number {
  try {
    // Only the token the server issues: `{"offset":<digits>}`. `1e2` or `1.0` decode to integers in
    // JavaScript, but the server refuses them, so the client does too.
    const text = atob(cursor.replace(/-/g, "+").replace(/_/g, "/"));
    const m = /^\{"offset":([1-9][0-9]{0,14})\}$/.exec(text);
    if (m) return Number(m[1]);
  } catch {
    // refused below
  }
  throw invalidQuery("cursor is not one paginate() returned", "/cursor");
}

/** A page argument refused before anything is sent, as the app API refuses it. */
function invalidQuery(detail: string, pointer: string): SpacePressError {
  return new SpacePressError({ type: "about:blank", title: "Invalid query", status: 400, code: "invalid_query", detail, pointer });
}

/** The app's API namespace under the REST root when `url` names none (a host may serve it elsewhere: `sp_api_namespace`). */
const DEFAULT_API = "/spacepress/v1";
/** Server cap on topics per `GET /_sync` or `GET /_events` request (`SyncTransport::MAX_TOPICS`). */
const MAX_SYNC_TOPICS = 32;
/** Server counter trust window (`Module::TRUST_SECONDS`, 300 s): force a full `/_live` read once elapsed. */
const SYNC_TRUST_MS = 300_000;

/**
 * `url` as the REST root and the app's API route below it (SpacePress's own routes: uploads, files,
 * `_live`, sign-in). `…/wp-json` and `…?rest_route=` are roots; a route after either
 * (`…/wp-json/spacepress/v1`, the app's API URL) names the API; a URL ending in the default API
 * namespace is that API on a custom REST prefix; any other URL is a site, whose root is `/wp-json`.
 */
function endpoints(url: string): { root: string; api: string } {
  const [path, search = ""] = url.split(/\?(.*)/s, 2);
  const trimmed = path.replace(/\/+$/, "");
  const suffix = search ? `?${search}` : "";
  const params = new URLSearchParams(search);
  const restRoute = params.get("rest_route");
  if (restRoute !== null) {
    const route = restRoute.replace(/^\/*/, "/").replace(/\/+$/, "");
    params.set("rest_route", "");
    return { root: `${path}?${params}`, api: route || DEFAULT_API };
  }
  const prefix = /\/wp-json(?=\/|$)/.exec(trimmed);
  if (prefix) {
    const split = prefix.index + "/wp-json".length;
    const route = trimmed.slice(split).replace(/^\/*/, "/").replace(/\/+$/, "");
    return { root: trimmed.slice(0, split) + suffix, api: route || DEFAULT_API };
  }
  if (trimmed.endsWith(DEFAULT_API)) return { root: trimmed.slice(0, -DEFAULT_API.length) + suffix, api: DEFAULT_API };
  return { root: `${trimmed}/wp-json` + suffix, api: DEFAULT_API };
}

/**
 * `root` + `/route?query`. Under `?rest_route=` the route is that parameter's value (after any prefix
 * it already has), set by name so the root's other parameters (`&lang=de`) keep theirs, and the
 * route's own query follows with `&`.
 */
function restUrl(root: string, route: string, query?: string): string {
  const [path, search = ""] = root.split(/\?(.*)/s, 2);
  const params = new URLSearchParams(search);
  const restRoute = params.get("rest_route");
  if (restRoute !== null) {
    params.set("rest_route", restRoute.replace(/\/+$/, "") + route);
    return `${path}?${params}${query ? `&${query}` : ""}`;
  }
  const suffix = [search, query].filter(Boolean).join("&");
  return path.replace(/\/+$/, "") + route + (suffix ? `?${suffix}` : "");
}

/**
 * What a SpacePress page prints for the client (`SpacePress\Islands::clientData`): the REST root as a
 * path on the site, the app API's namespace, and a signed-in visitor's REST nonce. A signed-out page
 * (cached, prebuilt, exported) has no nonce. Read once per client.
 */
interface PageData {
  root?: string;
  api?: string;
  sse?: boolean;
  nonce?: string;
  nonceEndpoint?: string;
  /** Proof that the nonce belongs to the WordPress login session that rendered the page. */
  nonceSession?: string;
}
function pageData(): PageData | null {
  // The script element WordPress prints, by tag and type as well as id: post content may carry an
  // element with the same id (kses allows `id`), which getElementById would find first.
  const doc = (globalThis as { document?: { querySelector(selector: string): { textContent: string | null } | null } }).document;
  const text = doc?.querySelector?.('script[type="application/json"][id="wp-script-module-data-@spacepress/client"]')?.textContent;
  if (!text) return null;
  try {
    const v: unknown = JSON.parse(text);
    return isObject(v) ? (v as PageData) : null;
  } catch {
    return null;
  }
}

/** How core's run route takes an ability: GET when readonly, DELETE when destructive and idempotent, else POST. */
interface Annotations {
  readonly?: boolean;
  destructive?: boolean;
  idempotent?: boolean;
}

// ---------------------------------------------------------------------------
// Client
// ---------------------------------------------------------------------------

interface Send {
  query?: URLSearchParams;
  json?: unknown;
  form?: FormData;
  signal?: AbortSignal;
  /** Optional per-request capture of piggybacked `X-SpacePress-Revisions` headers. */
  onRevisions?: (revs: Record<string, number>) => void;
  /** Token and guest endpoints: no held Bearer, no refresh or guest retry. */
  anonymous?: boolean;
  /** Return the whole `{ data, cursor }` envelope of a list instead of `data`. */
  envelope?: boolean;
  /** The answer is the route's own JSON (an ability's output), not a SpacePress `{ data }` envelope. */
  raw?: boolean;
}

/** What `auth.session()` exposes, plus what refresh and sign-out need. Stored as JSON under `spacepress.auth:<base>`. */
interface Held extends Session {
  clientId?: string;
  idToken?: string;
  /** One sign-in: random when tokens are first issued, kept by refreshes. Shared through storage. */
  sid?: string;
}

/** SpacePress's guest token response (`/auth/guest`). */
interface Issued {
  accessToken: string;
  refreshToken: string;
  expiresIn: number;
  user: User;
  clientId?: string;
}

/** The OIDC issuer's token response (`<issuer>/token`). */
interface OidcTokens {
  access_token: string;
  refresh_token: string;
  expires_in: number;
  id_token?: string;
}

/** The browser globals sign-in touches, looked up at call time (absent on servers). */
interface BrowserGlobals {
  sessionStorage?: { getItem(key: string): string | null; setItem(key: string, value: string): void; removeItem(key: string): void };
  location?: { search: string; href: string; assign(url: string): void };
}

const browser = () => globalThis as unknown as BrowserGlobals;

const PKCE_KEY = "spacepress.auth.pkce";

function base64url(bytes: Uint8Array): string {
  let bin = "";
  for (const b of bytes) bin += String.fromCharCode(b);
  return btoa(bin).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

function randomString(bytes: number): string {
  return base64url(crypto.getRandomValues(new Uint8Array(bytes)));
}

async function s256(verifier: string): Promise<string> {
  return base64url(new Uint8Array(await crypto.subtle.digest("SHA-256", new TextEncoder().encode(verifier))));
}

function authError(status: number, code: string, detail: string): SpacePressError {
  return new SpacePressError({ type: "about:blank", title: code, status, code, detail });
}

/** In-flight refreshes of sessionStorage-backed sessions, by storage key (shared by clients in this tab). */
const refreshes = new Map<string, Promise<boolean>>();

export function createClient(options: ClientOptions = {}): Client {
  // Where the client calls: `url` when given; else, on a SpacePress page, the REST root and API
  // namespace the page prints for it (whatever credential the client brings: `auth`, `headers`).
  const site = options.wordpress === false || options.url !== undefined ? null : pageData();
  const pageRoot = typeof site?.root === "string" && site.root !== "" ? site.root : null;
  const given = options.api !== undefined && options.url !== undefined ? { root: options.url, api: "/" + options.api.replace(/^\/+|\/+$/g, "") } : null;
  const resolved = given ?? endpoints(options.url ?? "/wp-json");
  const root = pageRoot ?? resolved.root;
  const API = options.api !== undefined ? "/" + options.api.replace(/^\/+|\/+$/g, "") : typeof site?.api === "string" && site.api.startsWith("/") ? site.api : resolved.api;
  // The page's own REST nonce only for a client that brings no credential of its own;
  // `wordpress: true` asks for it explicitly.
  const cookie = site !== null && (options.wordpress === true || (options.fetch === undefined && options.headers === undefined && options.nonce === undefined && options.auth === undefined));
  let nonce = options.nonce ?? (cookie ? site?.nonce : undefined);
  const pageNonce = cookie && (options.nonce === undefined || (options.wordpress === true && options.nonce === site?.nonce));
  const hasAuthHeader = Object.keys(options.headers ?? {}).some((k) => k.toLowerCase() === "authorization");
  // Session storage is keyed as before the client ran abilities: by `url`, else the default API URL.
  const base = (options.url ?? "/wp-json/spacepress/v1").replace(/\/+$/, "");
  const app: string = SCHEMA.app;
  const authOpts = options.auth ?? {};
  const doFetch = (input: string, init: RequestInit) => (options.fetch ?? globalThis.fetch)(input, init);

  // Token storage: memory by default, sessionStorage on request. The record always exists once
  // written: signed out, it keeps only a `sid`, so every sign-in and sign-out (including from the
  // anonymous state) is a distinct generation that late results can be checked against.
  const storageKey = `spacepress.auth:${base}`;
  let memory: Stored = {};
  type Stored = Partial<Held> & { sid?: string };
  function stored(): Stored {
    if (authOpts.storage !== "session") return memory;
    const raw = browser().sessionStorage?.getItem(storageKey);
    if (!raw) return {};
    try {
      const v: unknown = JSON.parse(raw);
      return isObject(v) ? (v as Stored) : {};
    } catch {
      return {};
    }
  }
  function store(next: Stored): void {
    if (authOpts.storage !== "session") {
      memory = next;
      return;
    }
    browser().sessionStorage?.setItem(storageKey, JSON.stringify(next));
  }
  function held(): Held | null {
    const v = stored();
    return typeof v.accessToken === "string" && typeof v.refreshToken === "string" ? (v as Held) : null;
  }
  // Who is signed in is the stored `sid`, shared by every client on the same storage. A sign-in,
  // guest, callback or sign-out starts a new one; a refresh keeps it. Every request, refresh and
  // sign-in remembers the sid it started from and acts only if it is still current: a 401 that
  // arrives after the identity changed is never retried as the new user, and a late result never
  // overwrites or clears a newer session.
  const sidOf = (v: Stored | null): string => v?.sid ?? v?.accessToken ?? "";
  const currentSid = (): string => sidOf(stored());
  function switchTo(next: Held | null, from: string): boolean {
    if (currentSid() !== from) return false;
    store({ ...(next ?? {}), sid: randomString(12) });
    identityChanged?.();
    return true;
  }
  /** Set once subscriptions exist: a sign-in or sign-out asks every one of them again, as the new visitor. */
  let identityChanged: (() => void) | null = null;
  /** Keep the same identity (refresh): replace the tokens, keep the sid. */
  function hold(next: Held, sid: string): void {
    store({ ...next, sid });
  }
  const expiresAt = (expiresIn: number) => Date.now() + expiresIn * 1000;

  /** Hook installed once the query cache is constructed: consumes `X-SpacePress-Revisions` from any response. */
  let onResponseRevisions: ((path: string, revs: Record<string, number>, invalidate: boolean) => void) | null = null;

  async function call(url: string, init: RequestInit, label: string): Promise<{ res: Response; parsed: unknown }> {
    let res: Response;
    let text: string;
    try {
      res = await doFetch(url, init);
      text = await res.text();
    } catch (e) {
      if (init.signal?.aborted || (e instanceof Error && e.name === "AbortError")) throw e;
      throw networkError(`${label}: ${e instanceof Error ? e.message : String(e)}`);
    }
    try {
      return { res, parsed: text === "" ? undefined : JSON.parse(text) };
    } catch {
      throw networkError(`${label}: HTTP ${res.status} with a non-JSON body`);
    }
  }

  /** One REST request: `route` below the REST root (`/spacepress/v1/me`, `/wp-abilities/v1/…`). */
  async function request<T>(method: string, path: string, send: Send = {}, retried = false): Promise<T> {
    const qs = send.query?.toString();
    const headers: Record<string, string> = { accept: "application/json" };
    const tokens = send.anonymous ? null : held();
    const started = currentSid();
    if (tokens) headers.authorization = `Bearer ${tokens.accessToken}`;
    // A held Bearer authenticates on its own. An explicit nonce is sent as given.
    const sendNonce = nonce !== undefined && (options.nonce !== undefined || !tokens);
    if (sendNonce && nonce !== undefined) headers["x-wp-nonce"] = nonce;
    let body: string | FormData | undefined;
    if (send.form) body = send.form;
    else if (send.json !== undefined) {
      headers["content-type"] = "application/json";
      body = JSON.stringify(send.json);
    }
    for (const [k, v] of Object.entries(options.headers ?? {})) headers[k.toLowerCase()] = v;

    const init: RequestInit = { method, headers, body, ...(send.signal ? { signal: send.signal } : {}) };
    if (sendNonce) init.credentials = "same-origin";
    else if (tokens) init.credentials = "omit";
    const sentPageNonce = pageNonce && sendNonce && headers["x-wp-nonce"] === nonce;
    const address = restUrl(root, path, qs);
    const label = `${method} ${path}`;
    let { res, parsed } = await call(address, init, label);
    // The app API puts WordPress's nonce error code in a header.
    const expired = res.status === 403 && (
      (isObject(parsed) && parsed.code === "rest_cookie_invalid_nonce") || res.headers?.get("spacepress-reason") === "rest_cookie_invalid_nonce"
    );
    if (expired && sentPageNonce && !retried && currentSid() === started) {
      const fresh = await freshNonce();
      if (fresh !== null && currentSid() === started) {
        nonce = fresh;
        headers["x-wp-nonce"] = fresh;
        ({ res, parsed } = await call(address, init, label));
        retried = true;
      }
    }
    // Core sends a fresh nonce with every cookie-authenticated answer: keep it for the next request.
    const renewed = sentPageNonce ? res.headers?.get("x-wp-nonce") : null;
    if (renewed) nonce = renewed;
    if (res.ok) {
      const revs = parseRevisionsHeader(res.headers?.get("x-spacepress-revisions"));
      if (revs) {
        onResponseRevisions?.(path, revs, send.onRevisions === undefined);
        send.onRevisions?.(revs);
      }
      return unwrapped<T>(parsed, send, label);
    }
    const error = toError(res, parsed);
    // `unauthenticated` from the app API; Identity's own `invalid_token` from any other REST route
    // (core's ability run route), for a Bearer that has expired.
    if (error.status === 401 && (error.code === "unauthenticated" || error.code === "invalid_token") && !send.anonymous && !retried) {
      // Only a 401 for the Bearer this client holds is ours to repair, and only for the identity
      // that sent it: after a sign-in or sign-out in between, the request fails as it was sent.
      if (tokens && headers.authorization === `Bearer ${tokens.accessToken}`) {
        // Refresh and retry only while the session that sent it is still the current one.
        if (currentSid() === started && (await renew(tokens)) && currentSid() === started) return request<T>(method, path, send, true);
      } else if (!tokens && authOpts.guests && method !== "GET" && headers.authorization === undefined) {
        // An anonymous write becomes a guest's: the one it starts, or the one a concurrent first
        // write started from the same anonymous state. Never a user who signed in meanwhile.
        // Only the guest started from this request's own anonymous generation: one begun later
        // (after a sign-in and sign-out) belongs to someone else's anonymous state.
        if (!held()) await startGuest(started).catch(() => undefined);
        if (guestSid !== "" && currentSid() === guestSid && guestFromSid === started) return request<T>(method, path, send, true);
      }
    }
    throw error;
  }

  /** The server issues a fresh nonce only while the page's WordPress login session is active. */
  async function freshNonce(): Promise<string | null> {
    const endpoint = site?.nonceEndpoint;
    const session = site?.nonceSession;
    if (typeof endpoint !== "string" || typeof session !== "string") return null;
    try {
      const res = await doFetch(endpoint, {
        credentials: "same-origin",
        mode: "same-origin",
        cache: "no-store",
        headers: { "x-spacepress-rest-session": session },
      });
      if (res.status === 409) throw authError(409, "session_changed", "The WordPress login session changed. Reload the page.");
      const text = res.ok ? (await res.text()).trim() : "";
      return /^[a-z0-9]{10}$/i.test(text) ? text : null;
    } catch (error) {
      if (error instanceof SpacePressError) throw error;
      return null;
    }
  }

  /** A route's answer: an ability's own output, or SpacePress's `{ data }` envelope. */
  function unwrapped<T>(parsed: unknown, send: Send, label: string): T {
    if (send.raw) return (parsed === undefined ? null : parsed) as T;
    if (!isObject(parsed) || !("data" in parsed)) throw networkError(`${label}: response has no data`);
    return (send.envelope ? { rows: parsed.data, cursor: parsed.cursor ?? null } : parsed.data) as T;
  }

  /**
   * Runs the app's ability `<app>/<name>` with `input` at core's run route, with the method its
   * annotations ask for. The server checks its input schema, its permission and its output, and
   * answers SpacePress's own errors (with their pointer). `@wordpress/abilities` is not used: its
   * browser-side schema check refuses values the server accepts (a URL with `[]` or `|`), and its
   * GET encoding drops `null`, `[]` and `{}`.
   */
  async function ability<T>(name: string, input: Json, annotations: Annotations = {}, onRevisions?: (revs: Record<string, number>) => void): Promise<T> {
    const full = `${app}/${name}`;
    const route = `/wp-abilities/v1/abilities/${full}/run`;
    const method = annotations.readonly ? "GET" : annotations.destructive && annotations.idempotent ? "DELETE" : "POST";
    if (method === "POST") return request<T>("POST", route, { json: { input }, raw: true, onRevisions });
    return request<T>(method, route, { query: inputQuery(input), raw: true, onRevisions });
  }

  // One refresh at a time across every client on the same storage: refresh tokens rotate, and
  // presenting a used one revokes the whole family. sessionStorage belongs to one tab, so clients
  // sharing it share this module: an in-flight refresh is kept per storage key, not per client.
  /** Refresh the session `sent` belongs to (the caller checked it is still the current one). */
  function renew(sent: Held): Promise<boolean> {
    const current = held();
    if (!current) return Promise.resolve(false);
    if (current.accessToken !== sent.accessToken) return Promise.resolve(true); // already refreshed
    // Keyed by the session too: a refresh of an earlier sign-in never stands in for this one's.
    const key = `${authOpts.storage === "session" ? storageKey : clientKey}#${currentSid()}`;
    const shared = refreshes.get(key);
    if (shared) return shared;
    const started = refresh(current).finally(() => {
      if (refreshes.get(key) === started) refreshes.delete(key);
    });
    refreshes.set(key, started);
    return started;
  }
  const clientKey = `memory:${randomString(9)}`;

  /** True on a rotated pair. A rejected refresh forgets the tokens; a network failure keeps them for a later try. */
  async function refresh(current: Held): Promise<boolean> {
    const started = currentSid();
    // A rotated pair for a session no longer held is dropped, not stored; the sid stays the same.
    const keep = (next: Held): boolean => {
      if (currentSid() !== started) return false;
      hold(next, started);
      return true;
    };
    try {
      const clientId = current.clientId ?? authOpts.clientId ?? "";
      const out = await issuerPost<OidcTokens>("/token", { grant_type: "refresh_token", refresh_token: current.refreshToken, client_id: clientId });
      return keep({
        accessToken: out.access_token,
        refreshToken: out.refresh_token,
        expiresAt: expiresAt(out.expires_in),
        ...(current.clientId !== undefined ? { clientId: current.clientId } : {}),
        ...((out.id_token ?? current.idToken) !== undefined ? { idToken: out.id_token ?? current.idToken } : {}),
      });
    } catch (e) {
      // A refused refresh signs this session out: a new generation, like any sign-out.
      if (!(e instanceof SpacePressError) || e.status !== 0) switchTo(null, started);
      return false;
    }
  }

  /** Store a guest's tokens unless the session changed since `from` (then the newer one stays). */
  function adopt(out: Issued, from: string): User {
    const adopted = switchTo({
      accessToken: out.accessToken,
      refreshToken: out.refreshToken,
      expiresAt: expiresAt(out.expiresIn),
      ...(typeof out.clientId === "string" ? { clientId: out.clientId } : {}),
    }, from);
    if (!adopted) throw authError(409, "session_changed", "Another sign-in or sign-out happened first");
    return out.user;
  }

  // Concurrent first writes share one guest.
  /** The sid of the guest session this client started ("" when none), and the anonymous sid it replaced. */
  let guestSid = "";
  let guestFromSid = "";
  // Shared only between calls starting from the same session state; an older completion never
  // clears a newer request.
  const guestings = new Map<string, Promise<User>>();
  function startGuest(from: string): Promise<User> {
    const existing = guestings.get(from);
    if (existing) return existing;
    const started: Promise<User> = request<Issued>("POST", `${API}/auth/guest`, { json: {}, anonymous: true })
      .then((out) => {
        const user = adopt(out, from);
        guestFromSid = from;
        guestSid = currentSid();
        return user;
      })
      .finally(() => {
        if (guestings.get(from) === started) guestings.delete(from);
      });
    guestings.set(from, started);
    return started;
  }

  let issuerUrl: string | undefined = authOpts.issuer?.replace(/\/+$/, "");
  async function issuer(): Promise<string> {
    if (issuerUrl === undefined) {
      const config = await request<{ issuer: string | null }>("GET", `${API}/auth/config`, { anonymous: true });
      if (typeof config.issuer !== "string") throw authError(400, "not_supported", "This app has no sign-in issuer");
      issuerUrl = config.issuer.replace(/\/+$/, "");
    }
    return issuerUrl;
  }

  /** OAuth endpoints answer bare JSON; failures are `{ error, error_description }`. */
  async function issuerPost<T>(path: string, form: Record<string, string>, accessToken?: string): Promise<T> {
    const url = (await issuer()) + path;
    const headers: Record<string, string> = { "content-type": "application/x-www-form-urlencoded" };
    if (accessToken !== undefined) headers.authorization = `Bearer ${accessToken}`;
    const { res, parsed } = await call(url, { method: "POST", headers, body: new URLSearchParams(form).toString() }, `POST ${url}`);
    if (res.ok) return parsed as T;
    const body = isObject(parsed) ? parsed : {};
    const code = typeof body.error === "string" ? body.error : "http_error";
    throw authError(res.status, code, typeof body.error_description === "string" ? body.error_description : `HTTP ${res.status}`);
  }

  async function redirectToIssuer(returnTo: string | undefined, extra: Record<string, string>): Promise<never> {
    const { clientId, redirectUri } = authOpts;
    if (!clientId || !redirectUri) throw authError(400, "invalid_input", "auth.clientId and auth.redirectUri are required to sign in");
    const { sessionStorage, location } = browser();
    if (!sessionStorage || !location) throw authError(400, "not_supported", "Redirect sign-in needs a browser");
    const verifier = randomString(64);
    const state = randomString(32);
    const nonce = randomString(32);
    const params = new URLSearchParams({
      response_type: "code",
      client_id: clientId,
      redirect_uri: redirectUri,
      scope: "openid profile email",
      state,
      nonce,
      code_challenge: await s256(verifier),
      code_challenge_method: "S256",
      ...extra,
    });
    const url = `${await issuer()}/authorize?${params}`;
    sessionStorage.setItem(PKCE_KEY, JSON.stringify({ verifier, state, nonce, ...(returnTo !== undefined ? { returnTo } : {}) }));
    location.assign(url);
    return new Promise<never>(() => {});
  }

  const auth: AuthClient = {
    signIn(opts = {}) {
      return redirectToIssuer(opts.returnTo, {});
    },
    async handleCallback() {
      const { sessionStorage, location } = browser();
      const params = new URLSearchParams(location?.search ?? "");
      let pkce: Json = {};
      try {
        const v: unknown = JSON.parse(sessionStorage?.getItem(PKCE_KEY) ?? "null");
        if (isObject(v)) pkce = v;
      } catch {
        // No usable sign-in in progress: the state check below refuses it.
      }
      const state = params.get("state");
      if (typeof pkce.state !== "string" || typeof pkce.verifier !== "string" || state !== pkce.state) {
        throw authError(400, "invalid_state", "This sign-in response does not match a sign-in started here");
      }
      sessionStorage?.removeItem(PKCE_KEY);
      const failed = params.get("error");
      if (failed) throw authError(400, failed, params.get("error_description") ?? failed);
      const code = params.get("code");
      if (!code) throw authError(400, "invalid_input", "The sign-in response has no code");
      const clientId = authOpts.clientId ?? "";
      const from = currentSid();
      const out = await issuerPost<OidcTokens>("/token", {
        grant_type: "authorization_code",
        code,
        redirect_uri: authOpts.redirectUri ?? "",
        client_id: clientId,
        code_verifier: pkce.verifier,
      });
      if (!switchTo({
        accessToken: out.access_token,
        refreshToken: out.refresh_token,
        expiresAt: expiresAt(out.expires_in),
        clientId,
        ...(out.id_token !== undefined ? { idToken: out.id_token } : {}),
      }, from)) throw authError(409, "session_changed", "Another sign-in or sign-out happened first");
      const user = await auth.me();
      if (!user) throw authError(401, "unauthenticated", "The issuer's tokens were not accepted");
      // Back to where signIn({ returnTo }) started: only to this origin, and only when the tokens
      // survive a page load (sessionStorage); with memory storage the caller navigates itself.
      if (typeof pkce.returnTo === "string" && location && authOpts.storage === "session") {
        let to: URL | null = null;
        try {
          to = new URL(pkce.returnTo, location.href);
        } catch {
          to = null;
        }
        if (to && to.origin === new URL(location.href).origin) location.assign(to.href);
      }
      return user;
    },
    guest: () => startGuest(currentSid()),
    async upgrade() {
      const current = held();
      if (!current) throw authError(401, "unauthenticated", "Only a guest session can be upgraded");
      const { handoff } = await issuerPost<{ handoff: string }>("/handoff", {}, current.accessToken);
      return redirectToIssuer(undefined, { handoff });
    },
    // An app built before `<app>/me` was the signed-in user may have its own `me` action; its
    // `auth.me()` reads the app API's `/me` instead.
    // The app API's `/me`: the user with their member row's fields on it, as before abilities.
    me: () => request<User | null>("GET", `${API}/me`),
    async signOut(opts = {}) {
      const current = held();
      const from = currentSid();
      if (!current) {
        // Already signed out: still a new generation, so a sign-in or guest started before this
        // call can't complete into a session afterwards.
        switchTo(null, from);
        return;
      }
      try {
        await issuerPost("/revoke", { token: current.refreshToken, client_id: current.clientId ?? authOpts.clientId ?? "" });
      } catch (e) {
        // A session the server already ended is signed out; anything else is the caller's to see.
        if (!(e instanceof SpacePressError && e.status === 401)) throw e;
      } finally {
        switchTo(null, from); // only the session this sign-out began with
      }
      if (opts.returnTo !== undefined && current.idToken !== undefined) {
        const params = new URLSearchParams({ id_token_hint: current.idToken, post_logout_redirect_uri: opts.returnTo });
        browser().location?.assign(`${await issuer()}/logout?${params}`);
      }
    },
    session() {
      const current = held();
      return current ? { accessToken: current.accessToken, refreshToken: current.refreshToken, expiresAt: current.expiresAt } : null;
    },
  };

  // One transport connection per client while anything is watched; polling while it is not live.
  const rtOpts = options.realtime ?? {};
  const pollOpt = rtOpts.pollMs;
  // The exported watch() helper re-runs an arbitrary read on a fixed interval.
  const pollMs = pollOpt === false ? false : typeof pollOpt === "number" ? pollOpt : pollOpt?.max ?? 30_000;
  const livePollMs = rtOpts.livePollMs === undefined ? 60_000 : rtOpts.livePollMs;
  // `poll` listeners are refreshed by the interval above; subscriptions keep their own (see `subscriptions`).
  const listeners = new Set<{ collections: ReadonlySet<string> | null; poll: boolean; onChange: (n: ChangeNotice | null) => void }>();
  const statusListeners = new Set<() => void>();
  let disconnect: (() => void) | null = null;
  let live = false;
  // One timer: `pollMs` while down, `livePollMs` (jittered) while live. Rearmed after each refresh.
  let poller: ReturnType<typeof setTimeout> | null = null;
  let pollerLive = false;
  const dispatch = (notice: ChangeNotice | null) => {
    for (const l of [...listeners]) {
      if (notice === null ? l.poll : l.collections === null || notice.changes.some((c) => l.collections?.has(c.collection))) l.onChange(notice);
    }
  };
  const syncPolling = () => {
    const every = live ? livePollMs : pollMs;
    const want = [...listeners].some((l) => l.poll) && every !== false;
    if (poller !== null && (!want || pollerLive !== live)) {
      clearTimeout(poller);
      poller = null;
    }
    if (!want || poller !== null) return;
    pollerLive = live;
    // Jitter only the live safety poll: every tab of a busy page must not refresh at once.
    const delay = live ? Math.round((every as number) * (0.8 + Math.random() * 0.4)) : (every as number);
    poller = setTimeout(() => {
      poller = null;
      dispatch(null);
      syncPolling();
    }, delay);
  };
  // Built-in Spacefast SSE transport (`GET /_events?topics=...`), opt-in via `SP_SSE_ENABLED`
  // (`site.sse === true`) or `realtime.sse === true`, with automatic fallback to `_sync` if unavailable.
  const EventSourceCtor = rtOpts.EventSource ?? (globalThis as { EventSource?: new (url: string, init?: { withCredentials?: boolean }) => EventSourceLike }).EventSource;
  let sseDisabled = false;
  let sseReconnects = 0;
  let sseRestart: (() => void) | null = null;
  let subscribedTopicsFn: () => Record<string, number> = () => ({});
  let applyTopicRevisionsFn: (revs: Record<string, number>, invalidate?: boolean) => string[] = () => [];
  const sseWanted = (): boolean =>
    !sseDisabled &&
    !held() &&
    !hasAuthHeader &&
    rtOpts.transport === undefined &&
    !registry().transport &&
    typeof EventSourceCtor === "function" &&
    (rtOpts.sse === true || (rtOpts.sse !== false && site?.sse === true));
  const createSseTransport = (): RealtimeTransport => ({
    connect(deliverNotice, setStatus) {
      let source: EventSourceLike | null = null;
      let closed = false;
      let currentTopicNames = "";
      const open = () => {
        if (closed || sseDisabled || typeof EventSourceCtor !== "function" || held() || hasAuthHeader) {
          source?.close();
          source = null;
          currentTopicNames = "";
          if (!closed) setStatus("down");
          return;
        }
        const map = subscribedTopicsFn();
        const names = Object.keys(map).sort();
        if (names.length === 0 || names.length > MAX_SYNC_TOPICS) {
          source?.close();
          source = null;
          currentTopicNames = "";
          setStatus("down");
          return;
        }
        const topicNamesKey = names.join(",");
        if (source && topicNamesKey === currentTopicNames) return;
        source?.close();
        currentTopicNames = topicNamesKey;
        const topicsParam = names.map((t) => `${t}:${map[t] ?? 0}`).join(",");
        const params = new URLSearchParams({ topics: topicsParam });
        const sendCreds = nonce !== undefined && (options.nonce !== undefined || !held());
        if (sendCreds && nonce !== undefined) params.set("_wpnonce", nonce);
        const url = restUrl(root, `${API}/_events`, params.toString());
        source = new EventSourceCtor(url, sendCreds ? { withCredentials: true } : undefined);
        source.addEventListener("open", () => {
          if (closed) return;
          sseReconnects = 0;
          setStatus("live");
        });
        source.addEventListener("ready", (ev) => {
          if (closed || typeof ev.data !== "string") return;
          try {
            const payload = JSON.parse(ev.data) as { revisions?: Record<string, number> };
            if (isObject(payload?.revisions)) applyTopicRevisionsFn(payload.revisions as Record<string, number>, false);
          } catch {
            // ignore malformed frame
          }
          setStatus("live");
        });
        source.addEventListener("invalidate", (ev) => {
          if (closed || typeof ev.data !== "string") return;
          try {
            const payload = JSON.parse(ev.data) as { revisions?: Record<string, number>; changed?: string[] };
            if (isObject(payload?.revisions)) applyTopicRevisionsFn(payload.revisions as Record<string, number>, false);
            const changed = Array.isArray(payload?.changed) ? payload.changed.filter((c): c is string => typeof c === "string") : [];
            if (changed.length > 0) {
              deliverNotice({
                id: ev.lastEventId || randomString(8),
                at: new Date().toISOString(),
                changes: changed.map((collection) => ({ collection, ops: ["update"], ids: null })),
              });
            }
          } catch {
            // ignore malformed frame
          }
        });
        source.addEventListener("error", () => {
          if (closed) return;
          setStatus("down");
          sseReconnects++;
          // If the host rejected SSE (readyState === 2 / CLOSED) or failed repeatedly, fall back to `_sync`.
          if (source?.readyState === 2 || sseReconnects >= 3) {
            sseDisabled = true;
            source?.close();
            source = null;
          }
        });
      };
      sseRestart = open;
      open();
      return () => {
        closed = true;
        if (sseRestart === open) sseRestart = null;
        source?.close();
        source = null;
      };
    },
  });

  const connect = () => {
    if (disconnect !== null || listeners.size === 0 || rtOpts.transport === false) return;
    const transport = rtOpts.transport ?? registry().transport ?? (sseWanted() ? createSseTransport() : undefined);
    if (!transport || typeof transport.connect !== "function") return;
    registry().waiters.delete(connect);
    let current = true;
    const stop = transport.connect(
      (notice) => {
        if (current && isObject(notice) && Array.isArray(notice.changes)) dispatch(notice);
      },
      (state) => {
        if (!current) return;
        const was = live;
        live = state === "live";
        syncPolling();
        // Back online: catch up on whatever changed while the transport was down.
        if (live && !was) dispatch(null);
        if (live !== was) for (const changed of [...statusListeners]) changed();
      },
    );
    disconnect = () => {
      current = false;
      live = false;
      stop();
    };
  };
  const realtime = {
    subscribe(collections: readonly string[] | null, onChange: (notice: ChangeNotice | null) => void): () => void {
      const entry = { collections: collections === null ? null : new Set(collections), poll: collections !== null, onChange };
      listeners.add(entry);
      registry().waiters.add(connect);
      connect();
      syncPolling();
      return () => {
        listeners.delete(entry);
        if (listeners.size === 0) {
          registry().waiters.delete(connect);
          disconnect?.();
          disconnect = null;
        }
        syncPolling();
      };
    },
  };

  // Subscriptions (docs/realtime.md). Every subscribed read of this client travels in one
  // `POST /_live`, each with the token of its last answer; the server answers "not modified" or the
  // fresh result. Without a live transport the requests repeat on an adaptive interval; with one, a
  // notice asks at once for the reads it names and the interval becomes the slow safety poll.
  interface Subscriber { onData: (data: unknown) => void; onError?: (error: SpacePressError) => void }
  interface Overlay {
    apply: (current: unknown) => unknown;
    /** Last request number sent for this read before the write was known to be committed (`null`: unsettled, `0`: settled while unsubscribed). */
    after: number | null;
    /** Session id active when this optimistic update was created. */
    sid: string;
  }
  interface Subscription {
    key: string;
    descriptor: ReadCall;
    deps: ReadonlySet<string>;
    token?: string;
    has: boolean;
    /** Backend-confirmed (or seeded) data paired with `token`. Never overwritten by optimistic updates. */
    data: unknown;
    error?: SpacePressError;
    due: boolean;
    /** True when the server returned `{ pending: true }` for this read: retry directly via `_live`, never `_sync`. */
    pendingRetry: boolean;
    /** Session id that owns this subscription's confirmed data and token. */
    sid: string;
    /** Topic revisions confirmed by the server when `data`/`token` were last settled via `_live`. */
    revisions: Map<string, number>;
    /** Epoch ms when this subscription last completed a full `/_live` evaluation. */
    lastFullAt: number;
    subscribers: Set<Subscriber>;
    /** Requests that carried this read: the last one sent, and the last one answered. */
    sent: number;
    answered: number;
    /** `sent` when the last write through this client returned. */
    sentAtWrite: number;
  }
  const subscriptions = new Map<string, Subscription>();
  // Pending optimistic overlays per normalized query key, stored separately from confirmed data so
  // concurrent updates on inactive cache entries roll back independently and survive remounts.
  const overlaysByKey = new Map<string, Overlay[]>();
  // Normalized per-page query cache: retains recent backend-confirmed results across reactive
  // argument transitions (bounded LRU) scoped to the session that produced them.
  const MAX_CACHE_ENTRIES = 200;
  interface CacheEntry {
    descriptor: ReadCall;
    deps: ReadonlySet<string>;
    data: unknown;
    token?: string;
    sid: string;
  }
  const cacheEntries = new Map<string, CacheEntry>();
  const touchCache = (key: string, entry: CacheEntry) => {
    cacheEntries.delete(key);
    cacheEntries.set(key, entry);
    if (cacheEntries.size > MAX_CACHE_ENTRIES) {
      const oldest = cacheEntries.keys().next().value;
      if (oldest !== undefined) {
        cacheEntries.delete(oldest);
        if (!subscriptions.has(oldest)) overlaysByKey.delete(oldest);
      }
    }
  };
  // Known server monotonic topic revisions (`topic => revision`), populated from `_live`, `_sync`,
  // `_events`, and piggybacked `X-SpacePress-Revisions` headers on mutation responses.
  const topicRevisions = new Map<string, number>();
  const syncEnabled = rtOpts.sync !== false;
  let syncSupported = true;
  // Active in-flight batch requests so stale requests are cancelled via `AbortController` when all
  // subscriptions in a batch unsubscribe or transition to new reactive arguments.
  const inFlight = new Map<number, { controller: AbortController; keys: Set<string> }>();
  const abortUnsubscribed = (key: string) => {
    for (const entry of inFlight.values()) {
      entry.keys.delete(key);
      if (entry.keys.size === 0) entry.controller.abort();
    }
  };
  const subscribedTopics = (): Record<string, number> => {
    const out: Record<string, number> = {};
    for (const s of subscriptions.values()) {
      for (const dep of s.deps) out[dep] = topicRevisions.get(dep) ?? 0;
    }
    return out;
  };
  subscribedTopicsFn = subscribedTopics;
  const applyTopicRevisions = (revs: Record<string, number>, invalidateOnBump = true): string[] => {
    const bumped: string[] = [];
    for (const [topic, rev] of Object.entries(revs)) {
      if (typeof rev !== "number" || !Number.isInteger(rev) || rev < 0) continue;
      const prev = topicRevisions.get(topic);
      if (prev === undefined || rev > prev) {
        topicRevisions.set(topic, rev);
        if (prev !== undefined || invalidateOnBump) bumped.push(topic);
      }
    }
    if (invalidateOnBump && bumped.length > 0 && subscriptions.size > 0) {
      const set = new Set(bumped);
      markDue((s) => [...s.deps].some((d) => set.has(d)));
      if (!hidden()) kick();
    }
    return bumped;
  };
  applyTopicRevisionsFn = applyTopicRevisions;
  onResponseRevisions = (path, revs, invalidate) => {
    const isRead = path === `${API}/_live` || path === `${API}/_sync`;
    applyTopicRevisions(revs, !isRead && invalidate);
  };
  let serverWindow = { min: 2_000, max: 30_000 };
  const bounds = () =>
    typeof pollOpt === "number" ? { min: pollOpt, max: pollOpt } : { min: (pollOpt || {}).min ?? serverWindow.min, max: (pollOpt || {}).max ?? serverWindow.max };
  let gap = bounds().min;
  let liveTimer: ReturnType<typeof setTimeout> | null = null;
  /** When the armed poll fires (Date.now() milliseconds). */
  let liveAt = 0;
  let asking = false;
  let askAgain = false;
  let nonTimerKick = false;
  let kicked = false;
  // Requests are numbered as they are sent. An answer to a request for a read sent after a write
  // committed holds that write; each read keeps the numbers of its own requests.
  let sent = 0;
  let writes = 0;
  let stopNotices: (() => void) | null = null;
  /** The visitor the held tokens and data are for: the stored session's id when they were last asked. */
  let askedAs = currentSid();
  /** A new visitor: invalidate cached entries, active snapshots, overlays, and topic revisions. */
  const forget = () => {
    askedAs = currentSid();
    cacheEntries.clear();
    overlaysByKey.clear();
    topicRevisions.clear();
    for (const s of subscriptions.values()) {
      s.sid = askedAs;
      s.due = true;
      s.pendingRetry = false;
      s.token = undefined; // a token is for the visitor it was issued to
      s.has = false;
      s.data = undefined;
      s.error = undefined;
      s.revisions.clear();
      s.lastFullAt = 0;
    }
    gap = bounds().min;
  };
  const syncTransport = () => {
    if (subscriptions.size === 0) return;
    if (sseRestart !== null || (disconnect === null && sseWanted())) {
      disconnect?.();
      disconnect = null;
      connect();
      if (disconnect === null && listeners.size > 0) registry().waiters.add(connect);
      syncPolling();
      reschedule(true);
    }
  };
  const syncIdentity = () => {
    if (currentSid() !== askedAs) {
      forget();
      syncTransport();
    }
  };
  type Listens = { addEventListener?(type: string, fn: (event: unknown) => void): void; removeEventListener?(type: string, fn: (event: unknown) => void): void };
  const page = () => (globalThis as { document?: Listens & { visibilityState?: string; prerendering?: boolean } }).document;
  // A prerendered page is hidden until it is activated, whatever visibilityState says meanwhile.
  const hidden = () => page()?.visibilityState === "hidden" || page()?.prerendering === true;
  const markDue = (which: (s: Subscription) => boolean) => {
    for (const s of subscriptions.values()) if (which(s)) s.due = true;
  };
  /**
   * Runs one subscriber callback. A subscriber's own failure (its render threw, its error handler
   * threw) is its own: the others, the answer and the requests after it all stand. It is reported
   * as the page reports an uncaught error.
   */
  const guarded = (fn: () => void) => {
    try {
      fn();
    } catch (e) {
      const report = (globalThis as { reportError?: (e: unknown) => void }).reportError;
      if (typeof report === "function") report(e);
      else console.error(e);
    }
  };
  /** Tells every subscriber of `s` about `error`, each in its own guarded call. */
  const fail = (s: Subscription, error: SpacePressError) => {
    for (const to of [...s.subscribers]) guarded(() => to.onError?.(error));
  };
  const notFoundError = (kind?: string) =>
    new SpacePressError({ type: "about:blank", title: "Not found", status: 404, code: "not_found", detail: `No ${kind} row` });
  const effectiveData = (confirmed: unknown, key: string): unknown => {
    const list = overlaysByKey.get(key);
    if (!list || list.length === 0) return confirmed;
    return list.reduce((current, overlay) => (overlay.sid === askedAs ? overlay.apply(current) : current), confirmed);
  };
  const deliver = (s: Subscription, to: Subscriber) => {
    syncIdentity();
    if (s.sid !== askedAs) return;
    if (s.error) return guarded(() => to.onError?.(s.error!));
    if (!s.has) return;
    // A `get` of a row that is missing, or that this visitor may not read, is the API's 404.
    if (s.descriptor.op === "get" && s.data === null) return guarded(() => to.onError?.(notFoundError(s.descriptor.kind)));
    const data = effectiveData(s.data, s.key);
    guarded(() => to.onData(data));
  };
  const emit = (s: Subscription) => {
    for (const to of [...s.subscribers]) deliver(s, to);
  };
  /**
   * Arms the interval poll. It asks for every subscription, so other requests (a notice, a write,
   * a new subscriber) don't restart it: `restart` is only for a changed interval or state.
   */
  const reschedule = (restart = false) => {
    const every = live ? livePollMs : pollOpt === false ? false : gap;
    const off = subscriptions.size === 0 || every === false || hidden();
    if (off) {
      if (liveTimer !== null) clearTimeout(liveTimer);
      liveTimer = null;
      return;
    }
    // Jittered, so the tabs of a busy page don't all ask at once. A fixed interval is taken as given.
    const jitter = !live && typeof pollOpt === "number" ? 1 : 0.8 + Math.random() * 0.4;
    const due = Date.now() + Math.round(every * jitter);
    // An armed poll is kept unless this one would come sooner: other requests (a notice, a write,
    // a new subscriber) ask only for some reads, and must never push back the one that asks for all.
    if (liveTimer !== null && !restart && due >= liveAt) return;
    if (liveTimer !== null) clearTimeout(liveTimer);
    liveAt = due;
    liveTimer = setTimeout(() => {
      liveTimer = null;
      markDue(() => true);
      void ask(true);
    }, due - Date.now());
  };
  /** Single `GET /_sync?topics=...` request for at most `MAX_SYNC_TOPICS` topics. */
  async function syncProbeChunk(
    names: string[],
    topicsMap: Record<string, number>,
    signal?: AbortSignal,
    retried = false,
  ): Promise<{ status: number; revisions: Record<string, number>; changed: string[]; poll?: { minMs?: unknown; maxMs?: unknown } }> {
    const topicsParam = names.map((t) => `${t}:${topicsMap[t] ?? 0}`).join(",");
    const headers: Record<string, string> = { accept: "application/json" };
    const tokens = held();
    const started = currentSid();
    if (tokens) headers.authorization = `Bearer ${tokens.accessToken}`;
    const sendNonce = nonce !== undefined && (options.nonce !== undefined || !tokens);
    if (sendNonce && nonce !== undefined) headers["x-wp-nonce"] = nonce;
    for (const [k, v] of Object.entries(options.headers ?? {})) headers[k.toLowerCase()] = v;
    const init: RequestInit = { method: "GET", headers, ...(signal ? { signal } : {}) };
    if (sendNonce) init.credentials = "same-origin";
    else if (tokens) init.credentials = "omit";
    const sentPageNonce = pageNonce && sendNonce && headers["x-wp-nonce"] === nonce;
    const address = restUrl(root, `${API}/_sync`, new URLSearchParams({ topics: topicsParam }).toString());
    const label = `GET ${API}/_sync`;
    let res: Response;
    try {
      res = await doFetch(address, init);
    } catch (e) {
      if (signal?.aborted || (e instanceof Error && e.name === "AbortError")) throw e;
      throw networkError(`${label}: ${e instanceof Error ? e.message : String(e)}`);
    }
    const renewed = sentPageNonce ? res.headers?.get("x-wp-nonce") : null;
    if (renewed) nonce = renewed;
    if (res.status === 304) {
      const revs = parseRevisionsHeader(res.headers?.get("x-spacepress-revisions")) ?? Object.fromEntries(names.map((t) => [t, topicsMap[t] ?? 0]));
      if (currentSid() === started) applyTopicRevisions(revs, false);
      return { status: 304, revisions: revs, changed: [] };
    }
    if (res.status === 404 || res.status === 405) {
      return { status: res.status, revisions: {}, changed: names };
    }
    let text: string;
    try {
      text = await res.text();
    } catch (e) {
      if (signal?.aborted || (e instanceof Error && e.name === "AbortError")) throw e;
      throw networkError(`${label}: ${e instanceof Error ? e.message : String(e)}`);
    }
    let parsed: unknown;
    try {
      parsed = text === "" ? undefined : JSON.parse(text);
    } catch {
      throw networkError(`${label}: HTTP ${res.status} with a non-JSON body`);
    }
    const expired = res.status === 403 && (
      (isObject(parsed) && parsed.code === "rest_cookie_invalid_nonce") || res.headers?.get("spacepress-reason") === "rest_cookie_invalid_nonce"
    );
    if (expired && sentPageNonce && !retried && currentSid() === started) {
      const fresh = await freshNonce();
      if (fresh !== null && currentSid() === started) {
        nonce = fresh;
        return syncProbeChunk(names, topicsMap, signal, true);
      }
    }
    if (!res.ok) {
      const error = toError(res, parsed);
      if (
        error.status === 401 &&
        (error.code === "unauthenticated" || error.code === "invalid_token") &&
        !retried &&
        tokens &&
        headers.authorization === `Bearer ${tokens.accessToken}` &&
        currentSid() === started &&
        (await renew(tokens)) &&
        currentSid() === started
      ) {
        return syncProbeChunk(names, topicsMap, signal, true);
      }
      throw error;
    }
    const data = isObject(parsed) && isObject(parsed.data) ? parsed.data : {};
    const revisions = isObject(data.revisions) ? (data.revisions as Record<string, number>) : {};
    const changed = Array.isArray(data.changed) ? data.changed.filter((c): c is string => typeof c === "string") : names;
    const poll = isObject(data.poll) ? (data.poll as { minMs?: unknown; maxMs?: unknown }) : undefined;
    if (currentSid() === started) applyTopicRevisions(revisions, false);
    return { status: res.status, revisions, changed, poll };
  }
  /** Lightweight `GET /_sync?topics=...` check returning `304` when unchanged or changed topics, chunked within the 32-topic server limit. */
  async function syncProbe(
    topicsMap: Record<string, number>,
    signal?: AbortSignal,
  ): Promise<{ status: number; revisions: Record<string, number>; changed: string[]; poll?: { minMs?: unknown; maxMs?: unknown } }> {
    const names = Object.keys(topicsMap).sort();
    if (names.length === 0) return { status: 304, revisions: {}, changed: [] };
    if (names.length <= MAX_SYNC_TOPICS) return syncProbeChunk(names, topicsMap, signal);
    const revisions: Record<string, number> = {};
    const changed = new Set<string>();
    let poll: { minMs?: unknown; maxMs?: unknown } | undefined;
    let status = 304;
    for (let i = 0; i < names.length; i += MAX_SYNC_TOPICS) {
      const part = await syncProbeChunk(names.slice(i, i + MAX_SYNC_TOPICS), topicsMap, signal);
      if (part.status === 404 || part.status === 405) {
        return { status: part.status, revisions: {}, changed: names };
      }
      Object.assign(revisions, part.revisions);
      for (const topic of part.changed) changed.add(topic);
      if (part.poll) poll = part.poll;
      if (part.status !== 304) status = part.status;
    }
    return { status, revisions, changed: [...changed].sort(), ...(poll ? { poll } : {}) };
  }
  /** One answer applied to its subscription; true when the result changed. */
  const settle = (key: string, s: Subscription, result: unknown, request: number, batchRevisions?: Record<string, number>): boolean => {
    if (!isObject(result)) {
      fail(s, networkError("POST /_live: the answer has no result for this read"));
      return false;
    }
    if (result.pending === true) {
      // The server ran out of time for this request; ask again at once directly via `_live`.
      // No data came, so an optimistic update stays and `revisions` and `answered` are untouched.
      s.pendingRetry = true;
      s.due = askAgain = true;
      return false;
    }
    s.pendingRetry = false;
    if (isObject(result.error)) {
      s.token = undefined;
      s.revisions.clear();
      s.lastFullAt = 0;
      const error = toError(new Response(null, { status: typeof result.error.status === "number" && result.error.status >= 400 ? result.error.status : 500 }), result.error);
      if (error.status === 401 || error.status === 403 || error.status === 404) cacheEntries.delete(s.key);
      // A read that stays refused reports it once, not on every poll.
      const same = s.error !== undefined && s.error.status === error.status && s.error.code === error.code && s.error.detail === error.detail;
      s.error = error;
      if (!same) emit(s);
      return false;
    }
    // An answer with data (fresh, or "not modified" over what is held) holds every write committed
    // before its request was sent: advance confirmation and drop updates settled before then.
    s.answered = Math.max(s.answered, request);
    const existing = overlaysByKey.get(key);
    const beforeOverlays = existing?.length ?? 0;
    if (existing) {
      const remaining = existing.filter((o) => o.sid === s.sid && (o.after === null || request <= o.after));
      if (remaining.length === 0) overlaysByKey.delete(key);
      else overlaysByKey.set(key, remaining);
    }
    const dropped = (overlaysByKey.get(key)?.length ?? 0) !== beforeOverlays;
    if (typeof result.token === "string") s.token = result.token;
    const changed = result.changed === true;
    if (changed) {
      s.has = true;
      s.data = result.data;
    }
    if (batchRevisions) {
      for (const dep of s.deps) {
        const rev = batchRevisions[dep];
        if (typeof rev === "number" && Number.isInteger(rev) && rev >= 0) s.revisions.set(dep, rev);
        else s.revisions.delete(dep);
      }
    } else {
      s.revisions.clear();
    }
    const now = Date.now();
    if (changed || s.lastFullAt === 0 || now - s.lastFullAt >= SYNC_TRUST_MS) s.lastFullAt = now;
    if (s.has) touchCache(key, { descriptor: s.descriptor, deps: s.deps, data: s.data, token: s.token, sid: s.sid });
    const recovered = s.error !== undefined;
    s.error = undefined;
    if (changed || dropped || recovered) emit(s);
    return changed;
  };
  async function ask(fromTimer = false): Promise<void> {
    if (asking) {
      askAgain = true;
      if (!fromTimer) nonTimerKick = true;
      return;
    }
    asking = true;
    let timerPass = fromTimer;
    try {
      do {
        askAgain = false;
        if (nonTimerKick) {
          timerPass = false;
          nonTimerKick = false;
        }
        // Another client on the same storage signed in or out: this one's reads are the old visitor's.
        syncIdentity();
        let due = [...subscriptions.entries()].filter(([, s]) => s.due);
        if (due.length === 0) break;
        let changed = false;
        let failed = false;

        // Pressable / stateless PHP default: on timer polls, subscriptions whose cached rows match
        // known server topic revisions (and are within the counter trust window and not pending a
        // retry) run a lightweight `GET /_sync?topics=...` probe first. A `304 Not Modified` skips
        // `POST /_live` completely (<2 ms).
        if (timerPass && syncEnabled && syncSupported) {
          const now = Date.now();
          const probeDue: [string, Subscription][] = [];
          const directDue: [string, Subscription][] = [];
          for (const entry of due) {
            const s = entry[1];
            const eligible =
              s.has &&
              !s.pendingRetry &&
              s.deps.size > 0 &&
              s.lastFullAt > 0 &&
              now - s.lastFullAt < SYNC_TRUST_MS &&
              [...s.deps].every((d) => s.revisions.has(d) && topicRevisions.get(d) === s.revisions.get(d));
            if (eligible) probeDue.push(entry);
            else directDue.push(entry);
          }
          if (probeDue.length > 0) {
            const probeTopics: Record<string, number> = {};
            for (const [, s] of probeDue) {
              s.due = false;
              for (const dep of s.deps) probeTopics[dep] = s.revisions.get(dep)!;
            }
            const visitor = currentSid();
            const controller = new AbortController();
            const probeNum = ++sent;
            inFlight.set(probeNum, { controller, keys: new Set(probeDue.map(([k]) => k)) });
            try {
              const probe = await syncProbe(probeTopics, controller.signal);
              if (currentSid() !== visitor) {
                due = [];
                askAgain = true;
              } else {
                const { minMs, maxMs } = probe.poll ?? {};
                if (typeof minMs === "number" && typeof maxMs === "number" && minMs > 0 && maxMs >= minMs) serverWindow = { min: minMs, max: maxMs };
                if (probe.status === 304) {
                  // Accept 304 only for subscriptions that were not dirtied while the probe was out
                  // and whose cached rows still match the probed revisions and latest topic revisions.
                  const stale = probeDue.filter(
                    ([key, s]) =>
                      subscriptions.get(key) === s &&
                      (s.due ||
                        [...s.deps].some((d) => s.revisions.get(d) !== probeTopics[d] || topicRevisions.get(d) !== probeTopics[d])),
                  );
                  due = [...directDue, ...stale];
                } else if (probe.status === 404 || probe.status === 405) {
                  syncSupported = false;
                  due = [...directDue, ...probeDue];
                } else if (probe.status === 200) {
                  const bumpedSet = new Set(probe.changed);
                  const changedSubs = probeDue.filter(
                    ([key, s]) =>
                      subscriptions.get(key) === s &&
                      (s.due ||
                        [...s.deps].some(
                          (d) => bumpedSet.has(d) || s.revisions.get(d) !== probeTopics[d] || topicRevisions.get(d) !== probeTopics[d],
                        )),
                  );
                  due = [...directDue, ...changedSubs];
                }
              }
            } catch (e) {
              if (controller.signal.aborted || currentSid() !== visitor) {
                due = [];
              } else if (e instanceof SpacePressError && (e.status === 401 || e.status === 403)) {
                // Fall through to POST /_live so authorization refusals are isolated per subscription.
                due = [...directDue, ...probeDue];
              } else {
                failed = true;
                const error = e instanceof SpacePressError ? e : networkError(String(e));
                for (const [key, s] of probeDue) if (subscriptions.get(key) === s) fail(s, error);
                due = directDue;
              }
            } finally {
              inFlight.delete(probeNum);
            }
          } else {
            due = directDue;
          }
        }

        for (const batch of batches(due)) {
          const number = ++sent;
          const visitor = currentSid();
          const controller = new AbortController();
          inFlight.set(number, { controller, keys: new Set(batch.map(([k]) => k)) });
          for (const [, s] of batch) {
            s.due = false;
            s.sent = number;
          }
          try {
            const out = await request<{ results?: unknown[]; revisions?: Record<string, number>; poll?: { minMs?: unknown; maxMs?: unknown } }>("POST", `${API}/_live`, {
              json: { queries: batch.map(([, s]) => (s.token === undefined ? s.descriptor : { ...s.descriptor, token: s.token })) },
              signal: controller.signal,
            });
            // Sent as a visitor who has since signed in or out: the new visitor's request is already due.
            if (currentSid() !== visitor) continue;
            const batchRevisions = isObject(out.revisions) ? (out.revisions as Record<string, number>) : undefined;
            if (batchRevisions) applyTopicRevisions(batchRevisions, false);
            const { minMs, maxMs } = out.poll ?? {};
            if (typeof minMs === "number" && typeof maxMs === "number" && minMs > 0 && maxMs >= minMs) serverWindow = { min: minMs, max: maxMs };
            // A subscription ended, or ended and started again, while the request was out has no use for its answer.
            batch.forEach(([key, s], j) => {
              if (subscriptions.get(key) !== s) return;
              changed = settle(key, s, out.results?.[j], number, batchRevisions) || changed;
            });
          } catch (e) {
            if (controller.signal.aborted || currentSid() !== visitor) continue;
            failed = true;
            const error = e instanceof SpacePressError ? e : networkError(String(e));
            const refused = error.status === 401 || error.status === 403;
            for (const [key, s] of batch) {
              if (refused) cacheEntries.delete(key);
              if (subscriptions.get(key) !== s) continue;
              if (refused) {
                s.token = undefined;
                s.revisions.clear();
                s.lastFullAt = 0;
                s.has = false;
                s.data = undefined;
                s.error = error;
              }
              fail(s, error);
            }
          } finally {
            inFlight.delete(number);
          }
        }
        // Back off while nothing changes, further while the server fails; start over after a change.
        const { min, max } = bounds();
        gap = failed ? Math.min(300_000, Math.max(gap, min) * 2) : changed ? min : Math.min(max, Math.max(gap, min) * 1.5);
        // Any follow-up iteration (pending retry, write during probe, identity change) runs `_live` directly.
        timerPass = false;
      } while (askAgain);
    } finally {
      asking = false;
      // The interval's own poll arms the next one; any other request may only bring it sooner.
      reschedule(fromTimer);
    }
  }
  /**
   * Requests of at most 20 reads and 30,000 bytes, under the endpoint's 20 and 32 KiB. A read too
   * large alone still goes alone, and the server answers it with its 413.
   */
  const utf8 = new TextEncoder();
  const batches = <T extends [string, Subscription]>(due: T[]): T[][] => {
    const out: T[][] = [];
    let batch: T[] = [];
    let size = 0;
    for (const entry of due) {
      const s = entry[1];
      // UTF-8 bytes, as the server counts its body, not UTF-16 characters.
      const bytes = utf8.encode(JSON.stringify(s.token === undefined ? s.descriptor : { ...s.descriptor, token: s.token })).length + 1;
      if (batch.length > 0 && (batch.length === 20 || size + bytes > 30_000)) {
        out.push(batch);
        batch = [];
        size = 0;
      }
      batch.push(entry);
      size += bytes;
    }
    if (batch.length > 0) out.push(batch);
    return out;
  };
  /** Ask soon: every subscription marked due in this turn travels in one request. */
  const kick = () => {
    if (kicked) return;
    kicked = true;
    queueMicrotask(() => {
      kicked = false;
      void ask();
    });
  };
  /** A write through this client: the reads of that collection (or server-returned bumped topics) are asked for at once. */
  const wrote = <T>(run: (onRevisions: (revs: Record<string, number>) => void) => Promise<T>, collection?: string): Promise<T> => {
    let capturedRevs: Record<string, number> | null = null;
    return run((revs) => {
      capturedRevs = capturedRevs === null ? { ...revs } : { ...capturedRevs, ...revs };
    }).then((result) => {
      writes++;
      for (const s of subscriptions.values()) s.sentAtWrite = s.sent;
      if (subscriptions.size > 0) {
        const bumped = capturedRevs ? Object.keys(capturedRevs) : null;
        if (bumped !== null && bumped.length > 0) {
          const set = new Set(bumped);
          markDue(
            (s) =>
              [...s.deps].some((d) => set.has(d) || (collection === undefined && !topicRevisions.has(d))) ||
              (collection !== undefined && s.deps.has(collection)),
          );
        } else {
          markDue((s) => collection === undefined || s.deps.has(collection));
        }
        kick();
      }
      return result;
    });
  };
  identityChanged = () => {
    // Always invalidate prior-viewer cached entries, overlays, and snapshots even with zero active subscriptions.
    forget();
    if (subscriptions.size === 0) return;
    // Re-evaluate SSE transport for the new identity (tear down anonymous SSE after Bearer sign-in,
    // or open SSE after signing out of a Bearer session while subscriptions remain).
    syncTransport();
    if (!hidden()) kick();
  };
  const shown = () => {
    if (hidden()) return reschedule(true); // stops the interval
    gap = bounds().min;
    markDue(() => true);
    kick();
  };
  /** `pageshow`: only a page restored from the back/forward cache (`persisted`) needs to ask again. */
  const restored = (event: unknown) => {
    if ((event as { persisted?: boolean } | null)?.persisted === true) shown();
  };
  function subscribe(key: string, descriptor: ReadCall, deps: readonly string[], to: Subscriber, seed?: { token: string; data: unknown }): () => void {
    syncIdentity();
    let s = subscriptions.get(key);
    if (!s) {
      const entry = seed === undefined ? cacheEntries.get(key) : undefined;
      const cached = entry && entry.sid === askedAs ? entry : undefined;
      const hasInitial = seed !== undefined || cached !== undefined;
      s = {
        key,
        descriptor,
        deps: new Set(deps),
        has: hasInitial,
        data: seed !== undefined ? seed.data : cached?.data,
        token: seed !== undefined ? seed.token : cached?.token,
        due: true,
        pendingRetry: false,
        sid: askedAs,
        revisions: new Map(),
        lastFullAt: 0,
        subscribers: new Set(),
        sent: 0,
        answered: 0,
        sentAtWrite: 0,
      };
      if (seed !== undefined) touchCache(key, { descriptor, deps: s.deps, data: seed.data, token: seed.token, sid: askedAs });
      subscriptions.set(key, s);
      if (subscriptions.size === 1) {
        // Shown again: a tab made visible, a prerendered page activated (speculation rules), or a page
        // restored from the back/forward cache, which may have been frozen for a long time.
        page()?.addEventListener?.("visibilitychange", shown);
        page()?.addEventListener?.("prerenderingchange", shown);
        (globalThis as Listens).addEventListener?.("pageshow", restored);
        const onStatus = () => {
          // Catch up on what changed while the transport was down; a hidden tab does so when shown.
          if (live) markDue(() => true);
          if (live && !hidden()) kick();
          reschedule(true);
        };
        statusListeners.add(onStatus);
        const stop = realtime.subscribe(null, (notice) => {
          markDue((sub) => notice === null || notice.changes.some((c) => sub.deps.has(c.collection)));
          if (!hidden()) kick(); // a hidden tab asks when it is shown again
        });
        stopNotices = () => {
          statusListeners.delete(onStatus);
          stop();
        };
      } else {
        sseRestart?.();
      }
    }
    const subscription = s;
    subscription.subscribers.add(to);
    // What an earlier subscriber or normalized cache already holds, at once.
    if (subscription.has || subscription.error) queueMicrotask(() => subscription.subscribers.has(to) && deliver(subscription, to));
    // A hidden tab (opened in the background, or prerendered) sends nothing: a seeded read already
    // shows its server-rendered answer, and an unseeded one has no one to show an answer to. Both
    // stay due, and the `shown` handler asks for them when the tab becomes visible.
    if (!hidden()) kick();
    return () => {
      subscription.subscribers.delete(to);
      if (subscription.subscribers.size > 0 || subscriptions.get(key) !== subscription) return;
      subscriptions.delete(key);
      if (!cacheEntries.has(key)) overlaysByKey.delete(key);
      abortUnsubscribed(key);
      if (subscriptions.size > 0) {
        sseRestart?.();
        return;
      }
      page()?.removeEventListener?.("visibilitychange", shown);
      page()?.removeEventListener?.("prerenderingchange", shown);
      (globalThis as Listens).removeEventListener?.("pageshow", restored);
      stopNotices?.();
      stopNotices = null;
      gap = bounds().min;
      reschedule(true);
    };
  }
  function optimistic(key: string, update: (current: unknown) => unknown): { settle(): void; rollback(): void } {
    syncIdentity();
    const s = subscriptions.get(key);
    const cached = cacheEntries.get(key);
    const activeSid = askedAs;
    if (!(s && s.sid === activeSid) && !(cached && cached.sid === activeSid)) {
      return { settle() {}, rollback() {} };
    }
    const overlay: Overlay = { apply: update, after: null, sid: activeSid };
    const since = writes;
    let dropped = false;
    // Stored in `overlaysByKey` separately from confirmed `data`/`token`, so concurrent updates
    // roll back independently and survive unmount/remount transitions.
    const list = overlaysByKey.get(key);
    if (list) list.push(overlay);
    else overlaysByKey.set(key, [overlay]);
    const drop = () => {
      if (dropped) return;
      dropped = true;
      const cur = overlaysByKey.get(key);
      if (!cur || !cur.includes(overlay)) return;
      const next = cur.filter((o) => o !== overlay);
      if (next.length === 0) overlaysByKey.delete(key);
      else overlaysByKey.set(key, next);
      const liveSub = subscriptions.get(key);
      if (liveSub && liveSub.sid === activeSid && currentSid() === activeSid) emit(liveSub);
    };
    if (s && s.sid === activeSid) {
      try {
        emit(s);
      } catch (e) {
        drop();
        throw e;
      }
    }
    return {
      settle() {
        const cur = overlaysByKey.get(key);
        if (!cur || !cur.includes(overlay)) return;
        const liveSub = subscriptions.get(key);
        if (!liveSub || liveSub.sid !== activeSid) {
          // Inactive cache entry: keep the settled overlay until the next `/_live` read replaces it
          // with server-confirmed data.
          overlay.after = 0;
          return;
        }
        // Kept until an answer that holds the write arrives: one to a request sent after the write
        // returned (a write through this client), or else to one sent from now on.
        overlay.after = writes > since ? liveSub.sentAtWrite : liveSub.sent;
        if (liveSub.answered > overlay.after) return drop(); // that answer is already shown
        if (liveSub.sent > overlay.after) return; // it is on its way
        liveSub.due = true;
        kick();
      },
      rollback: drop,
    };
  }
  /** Resolve a `Query`, an `api.<kind>.list(...)` ref, or a raw key into its normalized cache key. */
  const resolveCacheKey = (target: CacheTarget): string | null => {
    if (typeof target === "string") return target;
    if (!target || typeof target !== "object") return null;
    if ("key" in target && typeof target.key === "string") return target.key;
    if ("__sp" in target && target.__sp === "query") {
      const args = liveArgs(target.args as Json | undefined);
      return stableStringify([target.kind, target.op, target.id ?? null, args]);
    }
    return null;
  };
  /** Read a query's current session-scoped cached state, preserving 404 for cached `get` misses. */
  const readCachedState = (key: string, descriptor?: ReadCall): { has: true; data: unknown } | { error: SpacePressError } | undefined => {
    syncIdentity();
    const s = subscriptions.get(key);
    if (s && s.sid === askedAs) {
      if (s.error) return { error: s.error };
      if (!s.has) return undefined;
      const desc = descriptor ?? s.descriptor;
      if (desc.op === "get" && s.data === null) return { error: notFoundError(desc.kind) };
      return { has: true, data: effectiveData(s.data, key) };
    }
    const entry = cacheEntries.get(key);
    if (entry && entry.sid === askedAs) {
      const desc = descriptor ?? entry.descriptor;
      if (desc.op === "get" && entry.data === null) return { error: notFoundError(desc.kind) };
      return { has: true, data: effectiveData(entry.data, key) };
    }
    return undefined;
  };
  const cache: ClientCache & { [CACHE_STATE]: (target: CacheTarget) => { has: true; data: unknown } | { error: SpacePressError } | undefined } = {
    get<T = unknown>(target: CacheTarget<T>): T | undefined {
      const key = resolveCacheKey(target);
      if (key === null) return undefined;
      const state = readCachedState(key);
      return state && "has" in state ? (state.data as T) : undefined;
    },
    set<T = unknown>(target: CacheTarget<T>, valueOrUpdater: T | ((current: T | undefined) => T)): { settle(): void; rollback(): void } {
      const key = resolveCacheKey(target);
      if (key === null) return { settle() {}, rollback() {} };
      const updater = typeof valueOrUpdater === "function"
        ? (valueOrUpdater as (current: unknown) => unknown)
        : () => valueOrUpdater;
      return optimistic(key, updater);
    },
    optimistic<T = unknown>(target: CacheTarget<T>, update: (current: T) => T): { settle(): void; rollback(): void } {
      const key = resolveCacheKey(target);
      if (key === null) return { settle() {}, rollback() {} };
      return optimistic(key, update as (current: unknown) => unknown);
    },
    updateKind(kind: string, update: (current: unknown, descriptor: { kind?: string; op: string; id?: string | number; args?: Record<string, unknown> }) => unknown) {
      syncIdentity();
      const handles: { settle(): void; rollback(): void }[] = [];
      const seen = new Set<string>();
      try {
        for (const [key, s] of subscriptions.entries()) {
          if (s.sid === askedAs && (s.descriptor.kind === kind || s.deps.has(kind))) {
            seen.add(key);
            handles.push(optimistic(key, (current) => update(current, s.descriptor)));
          }
        }
        for (const [key, entry] of cacheEntries.entries()) {
          if (!seen.has(key) && entry.sid === askedAs && (entry.descriptor.kind === kind || entry.deps.has(kind))) {
            handles.push(optimistic(key, (current) => update(current, entry.descriptor)));
          }
        }
      } catch (e) {
        for (let i = handles.length - 1; i >= 0; i--) handles[i].rollback();
        throw e;
      }
      return {
        settle() {
          for (const h of handles) h.settle();
        },
        rollback() {
          for (let i = handles.length - 1; i >= 0; i--) handles[i].rollback();
        },
      };
    },
    invalidate(topics?: string | readonly string[]) {
      if (topics === undefined) {
        markDue(() => true);
      } else {
        const set = new Set(typeof topics === "string" ? [topics] : topics);
        markDue((s) => [...s.deps].some((d) => set.has(d)));
      }
      if (subscriptions.size > 0 && !hidden()) kick();
    },
    revisions() {
      syncIdentity();
      return Object.fromEntries(topicRevisions.entries());
    },
    applyRevisions(revs: Record<string, number>) {
      syncIdentity();
      return applyTopicRevisions(revs, true);
    },
    async sync(topics?: Record<string, number>) {
      syncIdentity();
      const target = topics ?? subscribedTopics();
      const out = await syncProbe(target);
      if (out.status === 200 && out.changed.length > 0 && subscriptions.size > 0) {
        const set = new Set(out.changed);
        markDue((s) => [...s.deps].some((d) => set.has(d)));
        if (!hidden()) kick();
      }
      return { status: out.status, revisions: out.revisions, changed: out.changed };
    },
    [CACHE_STATE](target: CacheTarget) {
      const key = resolveCacheKey(target);
      return key === null ? undefined : readCachedState(key);
    },
  };
  /** One answer to one read through `/_live`, for reads with no route of their own. */
  async function once<T>(descriptor: ReadCall): Promise<T> {
    const out = await request<{ results?: unknown[] }>("POST", `${API}/_live`, { json: { queries: [descriptor] } });
    const result = out.results?.[0];
    if (isObject(result) && isObject(result.error)) throw toError(new Response(null, { status: typeof result.error.status === "number" && result.error.status >= 400 ? result.error.status : 500 }), result.error);
    if (!isObject(result) || !("data" in result)) throw networkError("POST /_live: the answer has no result");
    return result.data as T;
  }
  /**
   * `refuse`: why this read can't be subscribed to (it can still be awaited). `keyed`: arguments
   * that tell two reads apart without being sent with the subscription (a paginate's `offset`).
   */
  function query<T>(descriptor: ReadCall, deps: readonly string[], run: () => Promise<T>, refuse?: string, keyed?: Json): Query<T> {
    // A page read is keyed apart from every kind read, whatever a kind is called.
    const key = stableStringify(descriptor.op === "page" ? ["page", descriptor.args.url, descriptor.args.region] : [descriptor.kind, descriptor.op, descriptor.id ?? null, descriptor.args ?? {}, ...(keyed ? [keyed] : [])]);
    // Nothing is sent until the read is awaited or subscribed to.
    let started: Promise<T> | undefined;
    const promise = () => (started ??= run());
    const read: Omit<Query<T>, typeof Symbol.toStringTag> & {
      [Symbol.toStringTag]: string;
      [QUERY_CACHE]: ClientCache;
      [QUERY_STATE]: () => { has: true; data: unknown } | { error: SpacePressError } | undefined;
    } = {
      key,
      then: (onFulfilled, onRejected) => promise().then(onFulfilled, onRejected),
      catch: (onRejected) => promise().catch(onRejected),
      finally: (onFinally) => promise().finally(onFinally),
      [Symbol.toStringTag]: "Query",
      subscribe: (onData, onError, seed) => {
        if (refuse !== undefined) throw new TypeError(refuse);
        return subscribe(key, descriptor, deps, { onData: onData as (data: unknown) => void, onError }, seed);
      },
      optimistic: (update) => optimistic(key, update as (current: unknown) => unknown),
      [QUERY_CACHE]: cache,
      [QUERY_STATE]: () => readCachedState(key, descriptor),
    };
    return read as Query<T>;
  }

  /** A write's conditions (`_rev`, `takeover`) as ability input. */
  function conditions(options?: WriteConditions): Json {
    const out: Json = {};
    if (options?._rev !== undefined) out._rev = options._rev;
    if (options?.takeover) out.takeover = true;
    return out;
  }

  /** A patch with its write conditions taken out: `{ patch, _rev?, takeover? }` as the update ability takes it. */
  function patchInput(id: string | number, patch: unknown): Json {
    const { _rev, takeover, ...fields } = (isObject(patch) ? patch : {}) as Json & WriteConditions;
    return { id, patch: fields, ...conditions({ _rev, takeover }) };
  }

  const readonly: Annotations = { readonly: true, idempotent: true };
  const destructive: Annotations = { destructive: true };

  function collection(key: CollectionKey) {
    const desc: { path: string; ability?: string } = SCHEMA.collections[key];
    // The kind's own REST routes, for what has no ability: soft-delete restore and purge, a revision
    // diff, and every operation of a kind without abilities (a taxonomy).
    const path = `${API}/${seg(desc.path)}`;
    const one = (id: string | number) => `${path}/${seg(id)}`;
    const kind = desc.ability;
    const op = (suffix: string) => `${kind}-${suffix}`;
    const reads = (q: Json | undefined) => dependencies(key, q?.with, q?.where);
    // A read's input is the subscription's: `status` folded into `where`, `orderBy` as an object (liveArgs).
    const rows = async (q: Json | undefined) => (await ability<{ rows: unknown[] }>(op("list"), liveArgs(q), readonly)).rows;
    // At most 100 rows, as a subscribed list and the app API's lists answer (the ability allows 200).
    const capped = (q: Json | undefined) => (typeof q?.limit === "number" && q.limit > 100 ? { ...q, limit: 100 } : q);
    const list = (q?: Json) =>
      query({ kind: key, op: "list", args: liveArgs(q) }, reads(q), () => (kind === undefined ? request("GET", path, { query: listParams(q) }) : rows(capped(q))));
    const paginate = (q?: Json) => {
      const run = async () => {
        if (kind === undefined) {
          const params = listParams(q);
          if (typeof q?.cursor === "string") params.set("cursor", q.cursor);
          return request("GET", path, { query: params, envelope: true });
        }
        // One row past the page says whether another follows; the cursor is the next page's offset.
        // A page's arguments are refused as the app API refuses them: 400 invalid_query.
        if (q?.limit !== undefined && !(Number.isInteger(q.limit) && (q.limit as number) >= 1)) throw invalidQuery("limit must be a positive integer", "/limit");
        if (q?.offset !== undefined && !(Number.isInteger(q.offset) && (q.offset as number) >= 0)) throw invalidQuery("offset must be a non-negative integer", "/offset");
        const limit = Math.min(typeof q?.limit === "number" ? q.limit : 50, 100);
        const offset = typeof q?.cursor === "string" ? decodeCursor(q.cursor) : typeof q?.offset === "number" ? q.offset : 0;
        const page = await rows({ ...(q ?? {}), cursor: undefined, offset, limit: limit + 1 });
        return { rows: page.slice(0, limit), cursor: page.length > limit ? encodeCursor(offset + limit) : null };
      };
      // A subscribed page is reached by `cursor`: the subscription's paginate takes no `offset`.
      return query({ kind: key, op: "paginate", args: liveArgs(q && { ...q, offset: undefined }) }, reads(q), run,
        typeof q?.offset === "number" ? "paginate({ offset }) can be awaited but not subscribed to: page by cursor" : undefined, typeof q?.offset === "number" ? { offset: q.offset } : undefined);
    };
    const getOne = (id: string | number, q?: Json) =>
      kind === undefined
        ? request("GET", one(id), { query: listParams(q ? { with: q.with, locale: q.locale } : undefined) })
        : ability(op("get"), { id, ...liveArgs(q ? { with: q.with, locale: q.locale } : undefined) }, readonly);
    return {
      list,
      paginate,
      watch: (q: Json | undefined, onRows: (rows: unknown) => void, onError?: (error: SpacePressError) => void) => list(q).subscribe(onRows, onError),
      get: (id: string | number, q?: Json) =>
        query({ kind: key, op: "get", id, args: liveArgs(q ? { with: q.with, locale: q.locale } : undefined) }, reads(q), () => getOne(id, q)),
      count: (q?: Json) => {
        const descriptor: ReadCall = { kind: key, op: "count", args: liveArgs(q ? { where: q.where, search: q.search, status: q.status, locale: q.locale } : undefined) };
        return query<number>(descriptor, dependencies(key, undefined, q?.where), () => once(descriptor));
      },
      create: (data: unknown) =>
        wrote((onRevisions) => (kind === undefined ? request("POST", path, { json: data, onRevisions }) : ability(op("create"), isObject(data) ? data : {}, {}, onRevisions)), key),
      update: (id: string | number, patch: unknown) =>
        wrote((onRevisions) => (kind === undefined ? request("PATCH", one(id), { json: patch, onRevisions }) : ability(op("update"), patchInput(id, patch), {}, onRevisions)), key),
      delete: (id: string | number, options?: WriteConditions) =>
        wrote((onRevisions) => (kind === undefined ? request("DELETE", one(id), { onRevisions }) : ability(op("delete"), { id, ...conditions(options) }, destructive, onRevisions)), key),
      restore: (id: string | number) => wrote((onRevisions) => request("POST", `${one(id)}/restore`, { onRevisions }), key),
      purge: (id: string | number) => wrote((onRevisions) => request("DELETE", `${one(id)}/purge`, { onRevisions }), key),
      // Revisions on the app API's routes, which page them, guard a restore against another editor's
      // lock (`_rev`) and read each one as this viewer may.
      revisions: {
        // Every revision, newest first: the API pages them ({ data, cursor }), this follows the cursor.
        list: async (id: string | number) => {
          const all: unknown[] = [];
          let cursor: string | null = null;
          do {
            const query = new URLSearchParams({ limit: "100" });
            if (cursor !== null) query.set("cursor", cursor);
            const page = await request<{ rows: unknown[]; cursor: string | null }>("GET", `${one(id)}/revisions`, { query, envelope: true });
            all.push(...page.rows);
            cursor = page.cursor;
          } while (cursor !== null);
          return all;
        },
        get: (id: string | number, rid: number) => request("GET", `${one(id)}/revisions/${seg(rid)}`),
        diff: (id: string | number, from: number, to: number) =>
          request("GET", `${one(id)}/revisions/diff`, { query: new URLSearchParams({ from: String(from), to: String(to) }) }),
        restore: (id: string | number, rid: number) => wrote((onRevisions) => request("POST", `${one(id)}/revisions/${seg(rid)}/restore`, { onRevisions }), key),
      },
      stage: (id: string | number, patch: unknown) => ability(op("stage"), patchInput(id, patch)),
      staged: (id: string | number) => ability(op("staged-get"), { id }, readonly),
      compare: (id: string | number) => ability(op("staged-compare"), { id }, readonly),
      promote: (id: string | number, options?: { at?: string | null } & WriteConditions) =>
        wrote((onRevisions) => ability(op("staged-promote"), { id, ...(options && "at" in options ? { at: options.at } : {}), ...conditions(options) }, {}, onRevisions), key),
      discard: (id: string | number, options?: WriteConditions) => ability(op("staged-discard"), { id, ...conditions(options) }),
      previewLink: (id: string | number, options?: { ttl?: number }) => ability(op("staged-preview"), { id, ...(options?.ttl !== undefined ? { ttl: options.ttl } : {}) }),
    };
  }

  /** A multipart upload to one of SpacePress's REST routes (abilities carry no files). */
  const upload = (route: string, file: Blob, fields: Record<string, string>, filename?: string) => {
    const form = new FormData();
    form.append("file", file, filename ?? ("name" in file && typeof file.name === "string" ? file.name : "upload"));
    for (const [k, v] of Object.entries(fields)) form.append(k, v);
    return request("POST", route, { form });
  };

  const client: Json = {
    // Media on the app API's routes, which read each item as WordPress lets this viewer see it
    // (an attachment of a draft only for those who may read the draft).
    media: {
      list: (q?: Json) => request("GET", `${API}/media`, { query: listParams(q) }),
      get: (id: number) => request("GET", `${API}/media/${seg(id)}`),
      upload: (file: Blob, opts: { alt?: string; filename?: string } = {}) => upload(`${API}/media`, file, opts.alt !== undefined ? { alt: opts.alt } : {}, opts.filename),
      update: (id: number, patch: unknown) => request("PATCH", `${API}/media/${seg(id)}`, { json: patch }),
      delete: (id: number) => request("DELETE", `${API}/media/${seg(id)}`),
    },
    files: Object.fromEntries(
      SCHEMA.buckets.map((bucket: string) => [
        bucket,
        {
          upload: (file: Blob, opts: { filename?: string } = {}) => upload(`${API}/files/${seg(bucket)}`, file, {}, opts.filename),
          get: (id: number) => request("GET", `${API}/files/${seg(bucket)}/${seg(id)}`),
          delete: (id: number) => request("DELETE", `${API}/files/${seg(bucket)}/${seg(id)}`),
        },
      ]),
    ),
    actions: Object.fromEntries(
      // An action may write any kind: every subscribed read is asked for once it returns.
      SCHEMA.actions.map((name: string) => {
        const meta: { ability: string } & Annotations = (SCHEMA.abilities.actions as Record<string, { ability: string } & Annotations>)[name];
        return [name, (input?: unknown) => wrote((onRevisions) => ability(meta.ability, isObject(input) ? input : {}, meta, onRevisions))];
      }),
    ),
    globals: Object.fromEntries(
      SCHEMA.globals.map((name: string) => {
        const k: string = (SCHEMA.abilities.globals as Record<string, string>)[name];
        return [name, { get: () => ability(`global-${k}-get`, {}, readonly), update: (patch: unknown) => ability(`global-${k}-update`, isObject(patch) ? patch : {}) }];
      }),
    ),
    auth,
    cache,
    schema: () => request("GET", API),
  };
  for (const key of Object.keys(SCHEMA.collections)) client[key] = collection(key as CollectionKey);
  hubs.set(client, realtime);
  pageReads.set(client, (url, region, deps) => query<{ html: string; kinds: string[] }>({ op: "page", args: { url, region } }, deps, () => once({ op: "page", args: { url, region } })));
  return client as unknown as Client;
}

type Hub = { subscribe(collections: readonly string[] | null, onChange: (notice: ChangeNotice | null) => void): () => void };
const hubs = new WeakMap<object, Hub>();
const pageReads = new WeakMap<object, (url: string, region: string, deps: readonly string[]) => Query<{ html: string; kinds: string[] }>>();
const QUERY_CACHE = Symbol.for("sp/queryCache");
const QUERY_STATE = Symbol.for("sp/queryState");
const CACHE_STATE = Symbol.for("sp/cacheState");

/**
 * @internal SpacePress's own `<Live>` regions only; not part of the client's API. One region of one of
 * this site's pages as a read: `{ html, kinds }`, kept current like any other subscription (the
 * same batch, polling and notices). `deps` are the kinds the server said the region read: a notice
 * or a write through `client` for one of them asks again at once.
 */
export function pageRead(client: Client, url: string, region: string, deps: readonly string[]): Query<{ html: string; kinds: string[] }> {
  const read = pageReads.get(client) ?? (() => {
    throw new TypeError("pageRead() needs a client from createClient()");
  })();
  return read(url, region, deps);
}

/**
 * Runs `read` now and again whenever one of `collections` (schema keys) changes, while `client`'s
 * transport is live, or on its polling interval otherwise. For reads a `subscribe` can't express:
 * an action's result, a global. Returns a function that stops watching.
 */
export function watch<T>(
  client: Client,
  collections: readonly CollectionKey[],
  read: () => Promise<T>,
  onResult: (value: T) => void,
  onError?: (error: SpacePressError) => void,
): () => void {
  const hub = hubs.get(client) ?? (() => {
    throw new TypeError("watch() needs a client from createClient()");
  })();
  return watchWith(hub, collections, read, onResult, onError);
}

function watchWith<T>(hub: Hub, collections: readonly string[], read: () => Promise<T>, onResult: (value: T) => void, onError?: (error: SpacePressError) => void): () => void {
  // Coalesced: one read in flight; changes during it schedule exactly one more.
  let stopped = false;
  let running = false;
  let again = false;
  const refresh = async (): Promise<void> => {
    if (running) {
      again = true;
      return;
    }
    running = true;
    try {
      do {
        again = false;
        try {
          const value = await read();
          if (!stopped) onResult(value);
        } catch (e) {
          if (!stopped) onError?.(e instanceof SpacePressError ? e : networkError(String(e)));
        }
      } while (again && !stopped);
    } finally {
      running = false;
    }
  };
  const unsubscribe = hub.subscribe(collections, () => void refresh());
  void refresh();
  return () => {
    stopped = true;
    unsubscribe();
  };
}

/** The collection and every collection its `with` loads: a change to any of them refreshes the read. */
function dependencies(key: string, w: unknown, where?: unknown, seen = new Set<string>()): string[] {
  seen.add(key);
  const relations: Record<string, { collection?: string }> = (SCHEMA.collections as Record<string, { relations?: Record<string, { collection?: string }> }>)[key]?.relations ?? {};
  if (isObject(w)) {
    for (const [name, v] of Object.entries(w)) {
      const target = relations[name]?.collection;
      if (!v || typeof target !== "string") continue;
      dependencies(target, isObject(v) ? v.with : undefined, isObject(v) ? v.where : undefined, seen);
    }
  }
  // A filter through a relation (`{ author: { name: "x" } }`, under AND, OR or NOT too) reads that kind.
  const filter = (f: unknown) => {
    if (Array.isArray(f)) return f.forEach(filter);
    if (!isObject(f)) return;
    for (const [name, v] of Object.entries(f)) {
      if (name === "AND" || name === "OR" || name === "NOT") filter(v);
      // `{ rel: { ... } }` filters the related rows; `{ rel: [] }` asks for rows with none of them.
      else if (typeof relations[name]?.collection === "string" && (isObject(v) || (Array.isArray(v) && v.length === 0))) dependencies(relations[name]!.collection!, undefined, isObject(v) ? v : undefined, seen);
    }
  };
  filter(where);
  return [...seen];
}

/** WordPress's error codes as the client's: the status and code callers already handle. */
function wordPressError(wpCode: string, message: string, givenStatus: number, body: Json, data: Json): SpacePressError {
  // SpacePress's own errors travel through core as `sp_<code>`, with their status and pointer.
  let code = wpCode.startsWith("sp_") ? wpCode.slice(3) : wpCode;
  let status = givenStatus;
  switch (code) {
    // Core answers 401 to a caller it doesn't know and 403 to one it does (rest_authorization_required_code).
    case "ability_permission_denied":
    case "ability_invalid_permissions":
    case "rest_ability_cannot_execute":
    case "rest_forbidden":
    case "rest_cannot_create":
    case "rest_cannot_edit":
    case "rest_cannot_delete":
    case "rest_cannot_read":
      code = status === 401 ? "unauthenticated" : "forbidden";
      status = code === "unauthenticated" ? 401 : 403;
      break;
    case "ability_invalid_input":
    case "rest_invalid_param":
    case "rest_missing_callback_param":
      code = "invalid_input";
      status = status && status !== 400 ? status : 422;
      break;
    case "rest_ability_not_found":
    case "rest_no_route":
    case "rest_post_invalid_id":
      code = "not_found";
      status = 404;
      break;
    case "rest_ability_invalid_method":
    case "rest_no_route_method":
      code = "method_not_allowed";
      status = 405;
      break;
    case "rest_cookie_invalid_nonce":
      code = "forbidden";
      status = 403;
      break;
    default:
      if (code === "") code = status ? "http_error" : "error";
  }
  const pointer = typeof data.pointer === "string" ? data.pointer : typeof body.pointer === "string" ? body.pointer : undefined;
  let title = typeof body.title === "string" ? body.title : typeof data.title === "string" ? data.title : undefined;
  // Core adds status-only data to permission errors, moving the original data into additional_data.
  if (title === undefined && Array.isArray(body.additional_data)) {
    title = body.additional_data.find((entry: unknown): entry is { title: string } => isObject(entry) && typeof entry.title === "string")?.title;
  }
  return new SpacePressError({
    type: typeof body.type === "string" ? body.type : "about:blank",
    title: title ?? code,
    status: status || 500,
    code,
    detail: message,
    ...(pointer !== undefined ? { pointer } : {}),
  });
}

/** Problem documents map field by field; WordPress core errors (`{ code, message, data: { status } }`) are mapped onto the same shape. */
function toError(res: Response, body: unknown): SpacePressError {
  // A WordPress error (`{ code, message, data }`, no `detail`): core's codes as the client's.
  if (isObject(body) && typeof body.code === "string" && typeof body.detail !== "string" && typeof body.message === "string") {
    const data = isObject(body.data) ? body.data : {};
    return wordPressError(body.code, body.message, typeof data.status === "number" ? data.status : res.status, body, data);
  }
  if (isObject(body) && typeof body.code === "string") {
    const detail = typeof body.detail === "string" ? body.detail : typeof body.message === "string" ? body.message : res.statusText;
    return new SpacePressError({
      type: typeof body.type === "string" ? body.type : "about:blank",
      title: typeof body.title === "string" ? body.title : res.statusText || `HTTP ${res.status}`,
      status: typeof body.status === "number" ? body.status : res.status,
      code: body.code,
      detail,
      ...(typeof body.pointer === "string" ? { pointer: body.pointer } : {}),
    });
  }
  return new SpacePressError({
    type: "about:blank",
    title: res.statusText || `HTTP ${res.status}`,
    status: res.status,
    code: "http_error",
    detail: `HTTP ${res.status}`,
  });
}

export * from "./commerce.ts";
export * from "./cart-store.ts";
