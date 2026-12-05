// `useQuery(api.<kind>.list, reactiveArgs)` and `useLive(api.<kind>.list(...))` in a "use client"
// component. All hooks and `<Live>` regions on the page share one normalized per-page client cache
// (`globalThis[Symbol.for("sp/pageClient")]`), so optimistic `useMutation` updates apply synchronously
// with 0 ms latency and reactive argument changes cancel stale in-flight requests via `AbortController`.
import { createClient } from "@spacepress/client";

const PAGE_CLIENT = Symbol.for("sp/pageClient");

function pageNonce() {
  try {
    const nonce = JSON.parse(
      document.querySelector('script[type="application/json"][id="wp-script-module-data-@spacepress/client"]')?.textContent || "{}",
    ).nonce;
    return typeof nonce === "string" ? { nonce, wordpress: true } : {};
  } catch {
    return {};
  }
}

export const pageClient = () => (globalThis[PAGE_CLIENT] ??= createClient(pageNonce()));

function resolveRead(client, kind, op, args, id) {
  const collection = client?.[kind];
  if (!collection) return undefined;
  if (op === "get" && typeof collection.get === "function") return collection.get(id, args);
  if (op === "count" && typeof collection.count === "function") return collection.count(args);
  if (op === "paginate" && typeof collection.paginate === "function") return collection.paginate(args);
  return typeof collection.list === "function" ? collection.list(args) : undefined;
}

function stableKey(value) {
  if (value === null || typeof value !== "object") return JSON.stringify(value);
  if (Array.isArray(value)) return `[${value.map((item) => (item === undefined ? "null" : stableKey(item))).join(",")}]`;
  return `{${Object.entries(value)
    .filter(([, v]) => v !== undefined)
    .sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))
    .map(([k, v]) => `${JSON.stringify(k)}:${stableKey(v)}`)
    .join(",")}}`;
}

// Initial PHP-seeded context read once directly from the DOM attribute (never through the reactive
// Interactivity proxy, so `data-wp-watch` callbacks never subscribe to `context[field]`).
const initialSeeds = new WeakMap();
const consumedSeeds = new WeakMap();
const lastKnownData = new WeakMap();

function readSeed(element, field) {
  const host = element?.closest?.("[data-wp-context]") ?? element;
  if (!host || typeof host.getAttribute !== "function") return null;
  let parsed = initialSeeds.get(host);
  if (parsed === undefined) {
    try {
      parsed = JSON.parse(host.getAttribute("data-wp-context") || "null");
    } catch {
      parsed = null;
    }
    initialSeeds.set(host, parsed);
  }
  return parsed && typeof parsed === "object" ? parsed[field] ?? null : null;
}

/** Static `useLive` / `useQuery` subscription (mounted via `data-wp-init`). */
export function live(context, field) {
  const value = context[field];
  const read = value?.$live;
  if (!read) return undefined;
  const query = resolveRead(pageClient(), read.kind, read.op ?? "list", read.query, read.id);
  if (!query) return undefined;
  const seed = value.error === undefined && read.token ? { token: read.token, data: value.data } : undefined;
  // `data` stays while a later refresh fails, as useQuery keeps it.
  return query.subscribe(
    (data) => {
      context[field] = { ...context[field], data, error: undefined, loading: false };
    },
    (error) => {
      const refused = error.status === 401 || error.status === 403 || error.status === 404;
      context[field] = {
        ...context[field],
        data: refused ? undefined : context[field]?.data,
        error: { code: error.code, message: error.message },
        loading: false,
      };
    },
    seed,
  );
}

/**
 * Reactive `useQuery` / `useLive` subscription (run via `data-wp-watch`).
 *
 * Hydrates synchronously from PHP-seeded JSON on first paint (0 ms flash), hydrates synchronously
 * from the normalized per-page client cache on repeat visits to previous arguments, and returns an
 * unsubscribe cleanup so reactive argument transitions cancel stale in-flight requests via AbortController.
 */
export function liveWatch(context, element, field, kind, op, args, enabled = true, id = undefined) {
  const client = pageClient();
  const host = element?.closest?.("[data-wp-context]") ?? element ?? context;
  let fieldState = lastKnownData.get(host);
  if (!fieldState) {
    fieldState = new Map();
    lastKnownData.set(host, fieldState);
  }

  if (
    !enabled ||
    args === "skip" ||
    args === false ||
    args === null ||
    ((op ?? "list") === "get" && (id === undefined || id === null || id === false || id === "skip"))
  ) {
    fieldState.delete(field);
    context[field] = { data: undefined, error: undefined, loading: false };
    return undefined;
  }

  const query = resolveRead(client, kind, op ?? "list", args ?? {}, id);
  if (!query) {
    context[field] = { data: undefined, error: undefined, loading: false };
    return undefined;
  }

  // Match the server-rendered seed on first mount without touching `context[field]` reactively.
  let seed;
  let consumed = consumedSeeds.get(host);
  if (!consumed) {
    consumed = new Set();
    consumedSeeds.set(host, consumed);
  }
  if (!consumed.has(field)) {
    consumed.add(field);
    const initial = readSeed(element, field);
    const meta = initial?.$live;
    if (
      meta &&
      meta.kind === kind &&
      (meta.op ?? "list") === (op ?? "list") &&
      (meta.id ?? undefined) === (id ?? undefined) &&
      stableKey(meta.query ?? {}) === stableKey(args ?? {})
    ) {
      if (initial.error === undefined) {
        fieldState.set(field, initial.data);
        if (meta.token) seed = { token: meta.token, data: initial.data };
      }
    }
  }

  // Synchronous hydration from the normalized query cache when switching back to previous args.
  if (seed === undefined) {
    const cached = client.cache?.get?.(query);
    if (cached !== undefined) {
      fieldState.set(field, cached);
      context[field] = { data: cached, error: undefined, loading: false };
    } else {
      context[field] = { data: fieldState.get(field), error: undefined, loading: true };
    }
  }

  return query.subscribe(
    (data) => {
      fieldState.set(field, data);
      context[field] = { data, error: undefined, loading: false };
    },
    (error) => {
      const refused = error.status === 401 || error.status === 403 || error.status === 404;
      const nextData = refused ? undefined : fieldState.get(field);
      if (refused) fieldState.delete(field);
      context[field] = {
        data: nextData,
        error: { code: error.code, message: error.message },
        loading: false,
      };
    },
    seed,
  );
}
