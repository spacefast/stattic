import { defineConfig, env } from "spacepress";
import { defineStyle, editorial } from "spacepress/styles";
import kitchenPolicy from "./sp/plugins/kitchen-policy/index";

// The kitchen's look: the editorial starter with its own terracotta, shared as one value.
const kitchen = defineStyle({
  ...editorial,
  appearance: "system",
  colors: { ...editorial.colors, light: { ...editorial.colors?.light, primary: "#b4532a" } },
  tokens: { "kitchen-tile": "#f4ede1" },
});

export default defineConfig({
  name: "kitchen-sink",
  license: "MIT",
  // What anyone may see about the kitchen, even before signing in. The logo is the whisk the app
  // already draws; the favicon and Open Graph image are found by their conventional names.
  meta: {
    title: "The Kitchen Sink",
    description: "Recipes, a journal, a shop and a handbook: every SpacePress feature in one site.",
    logo: "./sp/app/whisk.svg",
  },
  style: kitchen,
  use: [kitchenPolicy({ notice: "Made in a kitchen that handles nuts, wheat and dairy." })],
  media: { sizes: { card: { width: 600, height: 400, fit: "cover" } } },
  uploads: { backend: "local" },
  plugins: { "classic-editor": "1.6.7" },
  // The journal names its authors: author archives and the users sitemap stay as WordPress ships them.
  publicAuthors: true,
  // Keep soft-deleted rows and revisions indefinitely unless explicitly purged.
  retention: { deleted: "forever", revisions: "forever" },
  // The kitchen takes no remote publishing or pingbacks.
  xmlrpc: false,
  pings: false,
  // A fresh install imports the synced Markdown under content/, so the pages have something to show.
  seed: true,
  webhooks: [{
    url: env("KITCHEN_WEBHOOK_URL"),
    secret: env("KITCHEN_WEBHOOK_SECRET"),
    events: ["events.created", "events.updated"],
  }],
});
