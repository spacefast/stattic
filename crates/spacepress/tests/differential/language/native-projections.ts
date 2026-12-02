import { defineConfig, mutation } from "spacepress";

function datePrefix(ms: number) {
  return new Date(ms).toISOString().slice(0, 10);
}

function keepDate(ms: number) {
  const d = new Date(ms);
  return [d === d, d === new Date(ms), d.getTime()];
}

function ordinaryIso() {
  const formatter = { toISOString: () => "😀123456789" };
  return formatter.toISOString().slice(0, 10);
}

function fields(row: { name?: string | null }) {
  const { name = "default" } = row;
  let assigned: string | null = "";
  ({ name: assigned = "default" } = row);
  return [name, assigned];
}

function search(text: string, needle: string) {
  return [text.includes(needle), text.startsWith(needle), text.endsWith(needle)];
}

export const dates = mutation({}, () => {
  let calls = 0;
  const next = () => { calls++; return 0; };
  const prefix = new Date(next()).toISOString().slice(0, 10);
  let invalid = false;
  try { datePrefix(NaN); } catch { invalid = true; }
  return {
    prefix, calls, invalid,
    limits: [datePrefix(-8640000000000000), datePrefix(8640000000000000)],
    json: new Date(NaN).toJSON(),
    clipped: new Date(3.75).getTime(),
    value: new Date(-12).valueOf(),
    ordinary: ordinaryIso(), kept: keepDate(0),
  };
});

export const properties = mutation({}, () => [fields({ name: "ok" }), fields({ name: null }), fields({})]);
// The row annotation cannot guarantee that a string was actually supplied at runtime.
function searchField(row: { text: string }, needle: string) {
  return row.text.includes(needle);
}

export const searches = mutation({}, () => [
  search("日本😀", "😀"), search("日本😀", "日"), search("日本😀", ""), search("", "あ"),
  searchField({ text: "🦀" }, "🦀"),
  searchField(JSON.parse('{"text":["needle"]}') as { text: string }, "needle"),
]);
export default defineConfig({ name: "language-native-projections" });
