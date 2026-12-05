export interface FrontendOptions {
  /** The SpacePress project directory. Defaults to the current directory. */
  root?: string;
  /** The app directory, `defineConfig({ dir })`, relative to root. Defaults to "sp" (or "." for project root). */
  dir?: string;
  /** Public browser entries, relative to root. Defaults to { main: "browser/index.ts" }. */
  entries?: Record<string, string>;
  /** JSX uses React by default. Other JSX transforms are scoped to the supplied project-relative globs. */
  frameworks?: {
    preact?: string[];
    solid?: string[];
    vue?: boolean;
  };
}

export interface EntryMetadata {
  scripts: string[];
  links: { rel: "stylesheet" | "modulepreload"; href: string }[];
}

/** Compile the entries and write the generated WordPress route metadata. */
export function buildFrontend(options?: FrontendOptions): Promise<Record<string, EntryMetadata>>;

export interface ReactIslandSsrCase {
  key: string;
  props: Record<string, unknown>;
  hasChildren: boolean;
}

export interface ReactIslandInput {
  id: string;
  namespace: string;
  source: string;
  exportName: string;
  isDefault: boolean;
  loading?: string | null;
  isBlock: boolean;
  blockName?: string | null;
  ssrCases?: ReactIslandSsrCase[];
}

export interface ReactIslandEntry {
  scripts: string[];
  links: { rel: "stylesheet" | "modulepreload"; href: string }[];
  blockScripts?: string[];
  blockLinks?: { rel: "stylesheet" | "modulepreload"; href: string }[];
  ssr?: Record<string, string>;
  loading?: string;
}

/** Bundle Tier 3 `"use client"` React 19 islands, optional Gutenberg editor bundles, and build-time SSR HTML. */
export function buildReactIslands(options?: {
  root?: string;
  dir?: string;
  islands?: ReactIslandInput[];
  logLevel?: "info" | "warn" | "error" | "silent";
}): Promise<Record<string, ReactIslandEntry>>;
