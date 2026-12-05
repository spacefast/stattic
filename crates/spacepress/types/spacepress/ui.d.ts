// "spacepress/ui" (and "@spacepress/ui"): dual-target interactive UI primitives.
// In Server TSX these compile to PHP SSR + `@wordpress/interactivity` (0 KB React);
// in React 19 `"use client"` islands and Gutenberg `edit()` they resolve to the React adapter.
import type { JSX } from "./jsx-runtime.d.ts";

export type ReactNode =
  | JSX.Children
  | { readonly type: unknown; readonly props: unknown }
  | Iterable<unknown>
  | null
  | undefined;

export interface TabItem {
  id: string;
  label: string;
  content: ReactNode;
}

export interface TabsProps {
  items: readonly TabItem[];
  defaultTab?: string;
  label?: string;
  id?: string;
  className?: string;
}

export interface DisclosureProps {
  summary: ReactNode;
  defaultOpen?: boolean;
  id?: string;
  className?: string;
  children?: ReactNode;
}

export interface ModalProps {
  trigger: ReactNode;
  title?: string;
  defaultOpen?: boolean;
  closeLabel?: string;
  id?: string;
  className?: string;
  children?: ReactNode;
}

export interface CopyButtonProps {
  text: string;
  label?: string;
  copiedLabel?: string;
  timeout?: number;
  id?: string;
  className?: string;
  children?: ReactNode;
}

export interface ThemeToggleProps {
  defaultTheme?: "light" | "dark" | "system";
  storageKey?: string;
  lightLabel?: string;
  darkLabel?: string;
  label?: string;
  id?: string;
  className?: string;
}

export declare function Tabs(props: TabsProps): any;
export declare function Disclosure(props: DisclosureProps): any;
export declare function Modal(props: ModalProps): any;
export declare function CopyButton(props: CopyButtonProps): any;
export declare function ThemeToggle(props: ThemeToggleProps): any;
