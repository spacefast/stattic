/**
 * A zero.config.ts project with one synced post, in the shape Write published
 * before it moved to SpacePress. Spaces that already run one keep seeding it.
 */
export function zeroV2WriteFixture() {
  const shell = `<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Posts</title>
<style>body{font:1.1rem/1.7 system-ui,sans-serif;max-width:46rem;margin:4rem auto;padding:0 1rem}article{margin-block:3rem}img{max-width:100%;height:auto}h1,h2{line-height:1.2}a{color:inherit}</style></head>
<body><main><h1>Posts</h1><div id="posts" aria-live="polite">Loading posts…</div></main>
<script type="module">
import { createClient } from "/__zero/client.js";
const zero = createClient({ url: "/wp-json/zero/v1" });
const root = document.getElementById("posts");
try {
  const records = await zero.posts.list({ limit: 50, orderBy: { publishedAt: "desc" } });
  const selectedSlug = location.pathname.startsWith("/posts/") ? decodeURIComponent(location.pathname.split("/")[2] ?? "") : "";
  const posts = selectedSlug ? records.filter((post) => post.slug === selectedSlug) : records;
  root.replaceChildren();
  for (const post of posts) {
    const article = document.createElement("article");
    const title = document.createElement("h2");
    const link = document.createElement("a");
    link.href = "/posts/" + encodeURIComponent(post.slug) + "/";
    link.textContent = post.title;
    title.append(link);
    document.title = selectedSlug ? post.title : "Posts";
    article.id = post.slug;
    article.append(title);
    const content = document.createElement("div");
    // Rich text is rendered and sanitized by Zero's collection API.
    content.innerHTML = post.body ?? "";
    article.append(content);
    root.append(article);
  }
  if (!posts.length) root.textContent = "No posts yet.";
} catch (error) { root.textContent = error.message; }
</script></body></html>
`;
  return {
    ".gitignore": ".zero/\nnode_modules/\n",
    "README.md": [
      "# A first post",
      "",
      "A Zero collection app created with Spacefast Write.",
      "",
      "Posts live in content/posts/*.md. Front matter supplies the fields; the Markdown body supplies body.",
      "Run sf zero dev locally. Use sf zero check before publishing. Publish seeds new posts without deleting or overwriting editable posts. Use sf zero sync to merge later edits.",
      "",
    ].join("\n"),
    "sf.jsonc": `${JSON.stringify({ name: "A first post" }, null, 2)}\n`,
    "zero.config.ts": `import { collection, defineConfig, richText, slug, text } from "zero";

export const posts = collection({
  title: text().notNull().max(2000),
  slug: slug({ source: "title" }),
  body: richText(),
}, {
  title: "title",
  content: "body",
  sync: "content/posts/*.md",
  access: { read: "anyone", create: "editor", update: "editor", delete: "editor" },
});

export default defineConfig({
  name: "a-first-post",
  collections: { posts },
});
`,
    "public/index.html": shell,
    "public/posts/index.html": shell,
    "public/_redirects": "/posts/* /posts/index.html 200\n",
    "content/posts/a-first-post.md": [
      "---",
      'title: "A first post"',
      'slug: "a-first-post"',
      "status: published",
      'publishedAt: "2026-11-06T00:00:00Z"',
      "---",
      "Hello **Zero**. This post came from Write.",
      "",
    ].join("\n"),
  };
}
