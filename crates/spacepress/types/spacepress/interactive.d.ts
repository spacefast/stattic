// "spacepress/interactive": explicit zero-React signal hooks for `"use interactive"` components
// compiled to the WordPress Interactivity API (`@wordpress/interactivity`).

export interface LiveQueryRef<T = unknown> {
  readonly __sp: "query";
  readonly kind: string;
  readonly op: "list" | "get";
  readonly id?: string | number;
  readonly args: Record<string, unknown>;
  readonly __type?: T;
}

export interface LiveActionQueryRef<T = unknown> {
  readonly __sp: "actionQuery";
  readonly name: string;
  readonly input: Record<string, unknown>;
  readonly __type?: T;
}

export interface LiveGlobalRef<T = unknown> {
  readonly __sp: "global";
  readonly name: string;
  readonly op: "get";
  readonly __type?: T;
}

export interface BucketRef<Name extends string = string> {
  readonly __sp: "bucket";
  readonly bucket: Name;
}

export interface ActionRef<Input = void, Output = unknown, Kind extends "query" | "mutation" = "mutation"> {
  readonly __sp: "action";
  readonly name: string;
  readonly kind: Kind;
  readonly ability?: string;
  readonly __input?: Input;
  readonly __output?: Output;
}

export type MutationArgs<Input> =
  [Input] extends [never] ? [] :
  [Input] extends [void] ? [] :
  Record<string, never> extends Input ? [input?: Input] :
  [input: Input];

export interface LiveState<T> {
  data: T | undefined;
  error: { code: string; message: string } | undefined;
  loading: boolean;
}

export interface Mutation<A extends unknown[], R> {
  mutate(...args: A): Promise<R>;
  pending: boolean;
  error: { code: string; message: string } | undefined;
  reset(): void;
}

export interface UploadedFile {
  id: number;
  bucket: string;
  filename: string;
  mime: string;
  size: number;
  ownerId: number | null;
  createdAt: string;
  url: string;
}

export type SignalSetter<T> = (next: T | ((prev: T) => T)) => void;
export type WatchCleanup = void | (() => void);

export interface RefObject<T> {
  readonly current: T | null;
}

/** Reactive signal state backed by `data-wp-context` and Preact Signals (0 KB React). */
export declare function useSignal<T>(initial: T): [T, SignalSetter<T>];
export declare function useSignal<T = undefined>(): [T | undefined, SignalSetter<T | undefined>];

/**
 * Auto-tracking reactive watcher (`data-wp-watch`): runs on mount and re-runs whenever any
 * signal, prop, derived value, or `sharedState` field read inside `effect` changes.
 */
export declare function useWatch(effect: () => WatchCleanup): void;

/** Runs once when the component's element is hydrated (`data-wp-init`); optional return cleans up on unmount. */
export declare function useMount(effect: () => WatchCleanup): void;

/** Listens for a DOM event on `window` (default) or `document` (`data-wp-on-window--*` / `data-wp-on-document--*`). */
export declare function useEvent<K extends string = string>(
  event: K,
  listener: (event: any) => void,
  target?: "window" | "document",
): void;

/** Attaches a ref handle to one element in this component (`<div ref={el}>`). */
export declare function useRef<T = unknown>(initial?: T | null): RefObject<T>;

/** Shared global state across all instances of this module's Interactivity API store. */
export declare function sharedState<T extends object>(initial: T): T;

/** Server-seeded live query subscribed automatically in the browser. */
export declare function useLive<T>(
  query: LiveQueryRef<T> | LiveActionQueryRef<T> | LiveGlobalRef<T>,
  options?: { enabled?: boolean },
): LiveState<T>;

/** Typed server action mutation handle (`{ mutate, pending, error, reset }`). */
export declare function useMutation<Input, Output, Kind extends "query" | "mutation">(
  action: ActionRef<Input, Output, Kind>,
): Mutation<MutationArgs<Input>, Output>;

/** Uploads a `File` or `Blob` to a registered `files()` bucket. */
export declare function uploadFile(
  bucket: BucketRef | string,
  file: { readonly size: number; readonly type: string },
  options?: { filename?: string },
): Promise<UploadedFile>;
