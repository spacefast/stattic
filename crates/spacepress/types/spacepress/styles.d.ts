// `"spacepress/styles"`: starters for `defineConfig({ style })`. Each is a plain `StyleConfig` object;
// spread one and override what you change:
//   style: { ...studio, colors: { ...studio.colors, light: { ...studio.colors?.light, primary: "#0f766e" } } }
// The values are in src/style.rs (`starters`); tests/style_starters.rs checks this file lists the same names.
import type { StyleConfig, StyleColors } from "./index";

export type { StyleConfig, StyleColors };

/** Types a style a package or a project shares, and returns it as given. */
export declare function defineStyle<const T extends StyleConfig>(style: T): T;

/** SpacePress's neutral base: no overrides. */
export declare const defaultStyle: StyleConfig;
/** Warm paper, a serif heading (Fraunces), narrow measure. */
export declare const editorial: StyleConfig;
/** Indigo on zinc, Inter, follows the system's dark mode. */
export declare const studio: StyleConfig;
/** Teal on neutral, Inter and JetBrains Mono, follows the system's dark mode. */
export declare const docs: StyleConfig;
/** Tailwind's gray scales as the neutral colors. */
export declare const slate: StyleConfig;
export declare const zinc: StyleConfig;
export declare const stone: StyleConfig;
/** A brand primary on the neutral base, readable in light and dark. */
export declare const indigo: StyleConfig;
export declare const emerald: StyleConfig;
export declare const amber: StyleConfig;
export declare const rose: StyleConfig;
