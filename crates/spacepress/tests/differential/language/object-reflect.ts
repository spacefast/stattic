// Object.assign, Reflect.ownKeys and Object.prototype.toString.call in imported JavaScript, which
// files-sdk 3.1.2 (`Object.assign(this, surface)`, `Reflect.ownKeys(surface)`), picomatch
// (`Object.assign(picomatch, pico)`), ret (`Object.assign({}, lookup)`) and safe-regex2
// (`Object.prototype.toString.call(x) === '[object RegExp]'`) use at run time. Every action runs
// under Node and as compiled PHP; the JSON results must be byte-identical.
import { defineConfig, mutation } from "spacepress";
import {
  assigns as assignsImpl,
  editNestedFrozen,
  freeze,
  freezes as freezesImpl,
  ownKeys as ownKeysImpl,
  prototypes as prototypesImpl,
  tags as tagsImpl,
} from "./object-reflect-helpers.mjs";

const run = (handler: () => unknown) => mutation({}, handler);

export const assigns = run(() => assignsImpl());

export const freezes = run(() => freezesImpl());

function writeFrozen(value: { count: number }): [number, boolean] {
  freeze(value);
  try {
    value.count += 1;
  } catch (error) {
    return [value.count, error instanceof TypeError];
  }
  return [value.count, false];
}

export const typedFreezeWrite = run(() => writeFrozen({ count: 1 }));

export const freezeResultAliasesInput = run(() => {
  const value = { inner: { count: 1 } };
  editNestedFrozen(value);
  return value.inner.count + 2;
});

export const ownKeys = run(() => ownKeysImpl());

export const prototypes = run(() => prototypesImpl());

export const tags = run(() => tagsImpl());

export default defineConfig({ name: "language-object-reflect" });
