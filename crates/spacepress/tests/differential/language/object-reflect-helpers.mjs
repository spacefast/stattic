// Untyped JavaScript for tests/differential/language/object-reflect.ts: Object.assign,
// Reflect.ownKeys and Object.prototype.toString.call through SpacePress's checked JavaScript dispatch.

const BRAND = Symbol.for("object-reflect.brand");

export function freeze(value) {
  return Object.freeze(value);
}

export function editNestedFrozen(value) {
  const frozen = Object.freeze(value);
  frozen.inner.count = "changed";
}

function throwsTypeError(write) {
  try {
    write();
    return false;
  } catch (error) {
    return error instanceof TypeError;
  }
}

export function freezes() {
  const object = { count: 1, nested: { value: 2 }, [BRAND]: 3, zero: -0 };
  const frozen = freeze(object);
  const rejected = [
    () => { object.count = 2; },
    () => { object.added = 4; },
    () => { object[BRAND] = 4; },
    () => { object[Symbol("new")] = 4; },
    () => { delete object.count; },
    () => { delete object[BRAND]; },
    () => Object.assign(object, { count: 2 }),
    () => Object.defineProperty(object, "count", { value: 2 }),
    () => Object.defineProperty(object, BRAND, { configurable: true }),
    () => Object.defineProperty(object, "zero", { value: 0 }),
  ].map(throwsTypeError);
  const sameDescriptors = Object.defineProperty(object, "count", { value: 1 }) === object &&
    Object.defineProperty(object, BRAND, { value: 3 }) === object;
  object.nested.value = 4;
  const copy = { ...object };
  copy.count = 5;
  const dictionary = freeze({ __proto__: null, count: 6 });
  return {
    identity: frozen === object && freeze(frozen) === frozen,
    rejected,
    sameDescriptors,
    missing: delete object.missing && delete object[Symbol("missing")],
    values: [object.count, object[BRAND], object.nested.value, copy.count],
    primitives: [freeze(null) === null, freeze(1) === 1, Object.freeze() === undefined],
    dictionary: throwsTypeError(() => { dictionary.count = 7; }),
  };
}

export function assigns() {
  const target = { b: 1, a: 2 };
  const returned = Object.assign(target, { c: 3, a: 9 }, null, undefined, { d: 4 });
  const merged = Object.assign({}, { x: 1 }, { y: 2 }, { x: 3 });
  const numbered = Object.assign({ z: 0 }, { 2: "two", 1: "one", k: "k" });
  const withSymbol = Object.assign({}, { [BRAND]: true, plain: 1 });
  const fromArray = Object.assign({}, ["p", "q"]);
  const intoArray = Object.assign([1, 2], { 1: "b", extra: "e" });
  const copied = { nested: { deep: 1 } };
  const shallow = Object.assign({}, copied);
  shallow.nested.deep = 2;
  let error;
  try {
    Object.assign(null, { a: 1 });
  } catch (e) {
    error = e.name;
  }
  return {
    returnsTarget: returned === target,
    target,
    keyOrder: Object.keys(target),
    merged,
    numbered: Object.keys(numbered),
    withSymbol: [withSymbol[BRAND], withSymbol.plain],
    fromArray,
    intoArray: [intoArray[0], intoArray[1], intoArray.extra, intoArray.length],
    shallowShares: copied.nested.deep,
    nullTarget: error,
  };
}

export function ownKeys() {
  const o = { b: 1, 2: "two", a: 2, 1: "one" };
  o[BRAND] = "brand";
  const plugin = { list: () => 1, get: () => 2 };
  // files-sdk's plugin surface check: every own key of the surface, strings then symbols.
  const seen = [];
  for (const key of Reflect.ownKeys(plugin)) {
    if (key === "then") throw new Error("then");
    seen.push(String(key));
  }
  return {
    object: Reflect.ownKeys(o).map((k) => (typeof k === "symbol" ? k.description : k)),
    array: Reflect.ownKeys(["x", "y"]),
    empty: Reflect.ownKeys({}),
    plugin: seen,
  };
}

export function tags() {
  const values = [/x/, [], {}, null, undefined, "s", 1, true, new Map(), new Set(), new Date(0), () => 1, new Error("e"), Symbol("t")];
  // safe-regex2's check, exactly: Object.prototype.toString.call(x) === '[object RegExp]'
  const isRegExp = (x) => Object.prototype.toString.call(x) === "[object RegExp]";
  return { tags: values.map((v) => Object.prototype.toString.call(v)), isRegExp: [isRegExp(/a/), isRegExp("a"), isRegExp({})] };
}

class PrototypeBase {}
class PrototypeChild extends PrototypeBase {}

function isPlainObject(value) {
  if (typeof value !== "object" || value === null || Object.prototype.toString.call(value) !== "[object Object]") {
    return false;
  }
  const prototype = Object.getPrototypeOf(value);
  if (prototype === null) return true;
  let root = value;
  while (Object.getPrototypeOf(root) !== null) root = Object.getPrototypeOf(root);
  return prototype === root;
}

function prototypeError(value) {
  try {
    Object.getPrototypeOf(value);
  } catch (error) {
    return error.name;
  }
}

export function prototypes() {
  const plain = {};
  const dictionary = { __proto__: null };
  const child = new PrototypeChild();
  const objectPrototype = Object.getPrototypeOf(plain);
  return {
    plain: objectPrototype === Object.getPrototypeOf({ x: 1 }) && objectPrototype === Object.prototype,
    nulls: [Object.getPrototypeOf(objectPrototype) === null, Object.getPrototypeOf(dictionary) === null],
    child: Object.getPrototypeOf(child) === PrototypeChild.prototype,
    parent: Object.getPrototypeOf(PrototypeChild.prototype) === PrototypeBase.prototype,
    root: Object.getPrototypeOf(PrototypeBase.prototype) === objectPrototype,
    classifications: [plain, dictionary, child, [], null].map(isPlainObject),
    nullishErrors: [prototypeError(null), prototypeError(undefined)],
  };
}
