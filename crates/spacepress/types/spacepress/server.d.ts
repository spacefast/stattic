// "spacepress/server": server-only runtime APIs (compiled to PHP by SpacePress).
// Never import this module from "use client" components or browser bundles.
import type {
  AccessCtx,
  AnyFileBucket,
  Connectors,
  Db,
  EnqueueOptions,
  FieldAccessCtx,
  FileBucket,
  FileRule,
  Files,
  HookCtx,
  Id,
  JobCtx,
  Locale,
  Mail,
  MailAddress,
  MailMessage,
  MutationCtx,
  Once,
  PrivateFileInfo,
  QueryCtx,
  ReadOnlyDb,
  Role,
  RouteCtx,
  RouteQuery,
  RouteRequest,
  RouteResponse,
  Status,
  SystemDb,
  SystemReadOnlyDb,
  User,
  ValidateCtx,
} from "./index.d.ts";

export type {
  AccessCtx,
  AnyFileBucket,
  Connectors,
  Db,
  EnqueueOptions,
  FieldAccessCtx,
  FileBucket,
  FileRule,
  Files,
  HookCtx,
  Id,
  JobCtx,
  Locale,
  Mail,
  MailAddress,
  MailMessage,
  MutationCtx,
  Once,
  PrivateFileInfo,
  QueryCtx,
  ReadOnlyDb,
  Role,
  RouteCtx,
  RouteQuery,
  RouteRequest,
  RouteResponse,
  Status,
  SystemDb,
  SystemReadOnlyDb,
  User,
  ValidateCtx,
};

/**
 * Database handle for async React Server Components (`sp/components/*.tsx`) and standalone helpers.
 * Inside `query()`, `mutation()`, `job()`, `cron()`, `page.tsx`, `route.ts`, `.on()` hooks, and
 * `access` rules, prefer the capability-typed `db` passed on `ctx` / props.
 */
export declare const db: Db;

/** Throw from a hook, query, mutation, or route to choose the HTTP response. */
export declare class HttpError extends Error {
  /** `pointer` names the input field the error is about (`"/email"`), so a form shows it beside that field. */
  constructor(status: number, code: string, message: string, pointer?: string);
  readonly status: number;
  readonly code: string;
}

/** Server byte helpers backed by PHP hash and zlib. Views use only their selected bytes. */
export declare const bytes: {
  /** Bun.hash.xxHash32 with an optional unsigned 32-bit integer seed. */
  xxHash32(input: string | ArrayBuffer | ArrayBufferView, seed?: number): number;
  /** Raw DEFLATE. All compression helpers use default settings and cap output at 16 MiB. */
  deflateSync(input: string | ArrayBuffer | ArrayBufferView): Uint8Array;
  inflateSync(input: string | ArrayBuffer | ArrayBufferView): Uint8Array;
  gzipSync(input: string | ArrayBuffer | ArrayBufferView): Uint8Array;
  /** Decode the first gzip member, like Bun.gunzipSync. */
  gunzipSync(input: string | ArrayBuffer | ArrayBufferView): Uint8Array;
};

/**
 * Read up to 256 KiB, 4096 records and 65536 cells using PHP's permissive CSV quoting.
 * A blank record contains one empty string. Invalid delimiters and limit violations throw HttpError (422, invalid_input).
 */
export declare function parseCsv(text: string, delimiter: string): string[][];

/** Explicit decimal notation shared by parseMinorUnits and formatMinorUnits. */
export interface MoneyFormat {
  /** Digits after the decimal separator, from 0 through 12. */
  scale: number;
  /** A period or a comma. */
  decimalSeparator: string;
  /** Empty disables grouping. Otherwise groups of three use a distinct separator. */
  groupSeparator: string;
}

/** Convert signed decimal text to a JS-safe integer. Invalid input or overflow throws HttpError (422, invalid_input). */
export declare function parseMinorUnits(text: string, format: MoneyFormat): number;

/** Print a JS-safe integer at the given scale, including trailing fractional zeros. */
export declare function formatMinorUnits(minorUnits: number, format: MoneyFormat): string;
