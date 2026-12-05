//! Compiles hooks, actions, and the helpers they call into PHP.
//!
//! Each function is type-checked against what the config declared (the schema
//! gives hooks their row types) and lowered to native PHP wherever the types
//! make it safe. Where JavaScript and PHP genuinely differ (truthiness, `+` on
//! unknown operands, string indexing, sort order) the output calls a `Js::`
//! helper. Where neither is sound, the build fails with a location and a fix.

mod annotations;
mod app;
mod content;
pub use content::{CONTENT_EXPORTS, CONTENT_TYPES};
mod classes;
mod client;
mod effects;
mod host;
mod html;
mod inputs;
pub use inputs::apply_inputs;
mod javascript;
mod projection;
pub(crate) mod sourcemaps;
mod ui;

use crate::builtins::ERROR_CONSTRUCTORS;
use crate::diag::{Diag, Result, Span, suggest};
use crate::eval::{BINARY_GLOBALS, Evaluator};
use crate::extract::{Extracted, Root, Slot};
use crate::ir::*;
use crate::num::php_number;
use crate::schema::{ColType, Column, HookKind, Owner, RelKind, RouteDependency, Schema};
use crate::types::{self, JSON_TYPES, Ty};
use crate::value::*;
use indexmap::IndexMap;
use std::collections::{HashMap, HashSet};
use std::fmt::Write as _;
use std::rc::Rc;

pub fn php_str(s: &str) -> String {
    // Generated bodies are indented after compilation; physical line breaks in
    // quoted literals would acquire that indentation as part of their value.
    if s.contains(['\n', '\r']) {
        let mut out = String::with_capacity(s.len() + 2);
        out.push('"');
        for c in s.chars() {
            match c {
                '\n' => out.push_str("\\n"),
                '\r' => out.push_str("\\r"),
                '\\' => out.push_str("\\\\"),
                '"' => out.push_str("\\\""),
                '$' => out.push_str("\\$"),
                c => out.push(c),
            }
        }
        out.push('"');
        return out;
    }
    let mut out = String::with_capacity(s.len() + 2);
    out.push('\'');
    for c in s.chars() {
        match c {
            '\'' => out.push_str("\\'"),
            '\\' => out.push_str("\\\\"),
            c => out.push(c),
        }
    }
    out.push('\'');
    out
}

/// PHP literal for a JSON value (used for constants captured by hooks).
pub fn php_json(v: &serde_json::Value) -> String {
    use serde_json::Value as J;
    match v {
        J::Null => "null".into(),
        J::Bool(b) => b.to_string(),
        J::Number(n) => match n.as_i64() {
            Some(i) => i.to_string(),
            None => php_number(n.as_f64().unwrap_or(f64::NAN)),
        },
        J::String(s) => php_str(s),
        J::Array(items) => format!("[{}]", items.iter().map(php_json).collect::<Vec<_>>().join(", ")),
        J::Object(map) => format!(
            "[{}]",
            map.iter()
                .map(|(k, v)| format!("{} => {}", php_str(k), php_json(v)))
                .collect::<Vec<_>>()
                .join(", ")
        ),
    }
}

fn err<T>(span: Span, msg: impl Into<String>) -> Result<T> {
    Err(Diag::new(span, msg))
}

/// Rejects non-children, non-key prop types on a Tier 3 React island that cannot round-trip
/// through `Js::jsonStringify` / `JSON.parse` (e.g. `Date`, functions, `Html`, `Map`, `Set`,
/// `BigInt`, `RegExp`, `URL`, `Promise`, server handles).
fn validate_react_island_props(props_ty: &Ty, span: Span) -> Result<()> {
    fn check_value(ty: &Ty, path: &str, span: Span) -> Result<()> {
        match ty {
            Ty::Str
            | Ty::StrLit(_)
            | Ty::FreshStrLit(_)
            | Ty::Num
            | Ty::NumLit(_)
            | Ty::FreshNumLit(_)
            | Ty::Bool
            | Ty::BoolLit(_)
            | Ty::FreshBoolLit(_)
            | Ty::Null
            | Ty::Undefined
            | Ty::Void
            | Ty::Never
            | Ty::Unknown
            | Ty::Dynamic => Ok(()),
            Ty::Array(elem) | Ty::NonEmptyArray(elem) | Ty::Map(elem) => check_value(elem, path, span),
            Ty::Tuple(elems) | Ty::ArrayLiteral(elems) | Ty::Union(elems) => {
                for elem in elems {
                    check_value(elem, path, span)?;
                }
                Ok(())
            }
            Ty::Obj(fields) => {
                for (name, (field_ty, _)) in fields {
                    let sub = if path.is_empty() {
                        name.clone()
                    } else {
                        format!("{path}.{name}")
                    };
                    check_value(field_ty, &sub, span)?;
                }
                Ok(())
            }
            other => err_help(
                span,
                format!("React island prop `{path}` has non-JSON type `{}`", other.describe()),
                "React island props cross the server-to-browser boundary as JSON (strings, numbers, booleans, null, arrays, and plain objects); pass a string/number representation instead (e.g. an ISO date string instead of `Date`), or use `children` for server-rendered JSX",
            ),
        }
    }

    if let Ty::Obj(fields) = props_ty {
        for (name, (field_ty, _)) in fields {
            if name == "children" || name == "key" {
                continue;
            }
            check_value(field_ty, name, span)?;
        }
    }
    Ok(())
}

fn err_help<T>(span: Span, msg: impl Into<String>, help: impl Into<String>) -> Result<T> {
    Err(Diag::new(span, msg).help(help))
}

fn is_env_name(s: &str) -> bool {
    let mut chars = s.chars();
    chars.next().is_some_and(|c| c == '_' || c.is_ascii_alphabetic())
        && chars.all(|c| c == '_' || c.is_ascii_alphanumeric())
}

/// WordPress's own secrets: its database login, its keys and salts, the Secrets API site key, and
/// the credentials core reads for its filesystem (`FTP_*`) and outgoing proxy.
/// App code never reads them,
/// on any host; `SpacePress\\Env::HOST_SECRETS` answers null for the same names at runtime, and
/// `host_secrets_match_the_runtime` keeps the lists equal.
const HOST_SECRETS: &[&str] = &[
    "DB_NAME",
    "DB_USER",
    "DB_PASSWORD",
    "DB_HOST",
    "AUTH_KEY",
    "SECURE_AUTH_KEY",
    "LOGGED_IN_KEY",
    "NONCE_KEY",
    "AUTH_SALT",
    "SECURE_AUTH_SALT",
    "LOGGED_IN_SALT",
    "NONCE_SALT",
    "SECRET_KEY",
    "SECRET_SALT",
    "WP_CACHE_KEY_SALT",
    "WP_SECRETS_KEY",
    "WP_SECRETS_KEY_PREVIOUS",
    "FTP_USER",
    "FTP_PASS",
    "FTP_PUBKEY",
    "FTP_PRIVKEY",
    "WP_PROXY_USERNAME",
    "WP_PROXY_PASSWORD",
];

pub(crate) fn reserved_env_name(name: &str) -> bool {
    HOST_SECRETS.contains(&name.to_ascii_uppercase().as_str())
}

pub(crate) fn reserved_env_error<T>(span: Span, name: &str) -> Result<T> {
    err_help(
        span,
        format!("`{name}` is a host setting, not an app variable"),
        "WordPress's database login, keys and salts, and core's FTP and proxy credentials, can't be read from app code; give the app its own variable",
    )
}

const ATTRIBUTE_HELP: &str = "PHP objects carry only ordinary properties; read the value inside a function instead, or assign the property normally while the module runs";

fn validate_captured_data(v: &Value, span: Span, seen: &mut HashSet<usize>) -> Result<()> {
    match v {
        Value::Array(a) => {
            if !seen.insert(Rc::as_ptr(a) as usize) {
                return err_help(
                    span,
                    "captured data cannot contain cycles",
                    "capture plain data without circular references",
                );
            }
            for value in a.borrow().iter() {
                validate_captured_data(value, span, seen)?;
            }
            seen.remove(&(Rc::as_ptr(a) as usize));
            Ok(())
        }
        Value::Object(o) => {
            if o.has_attributes() {
                return err_help(
                    span,
                    "captured data contains an object with a getter, setter, or non-enumerable, read-only or non-configurable property (from Object.defineProperty), which compiled code doesn't support yet",
                    ATTRIBUTE_HELP,
                );
            }
            if !seen.insert(Rc::as_ptr(o) as usize) {
                return err_help(
                    span,
                    "captured data cannot contain cycles",
                    "capture plain data without circular references",
                );
            }
            for value in o.borrow().values() {
                validate_captured_data(value, span, seen)?;
            }
            seen.remove(&(Rc::as_ptr(o) as usize));
            Ok(())
        }
        Value::Env(_) => err_help(
            span,
            "env() values can't be stored inside captured data",
            "read it where it's used: `env(\"NAME\")` inside the hook, action or job",
        ),
        Value::Null | Value::Undef | Value::Bool(_) | Value::Num(_) | Value::Str(_) | Value::Asset(_) => Ok(()),
        _ => err_help(
            span,
            format!("captured data contains {}, which can't be used in PHP", v.describe()),
            "capture plain data, or call and read the members of an object that holds functions directly (`ns.fn(x)`)",
        ),
    }
}

/// An unexported, build-initialized mutable binding in the caller's own JavaScript module.
/// A stable seed object lets the emitter and effect analysis reuse the captured-data graph.
fn module_binding_cell(name: &str, binding: &Binding, scope: &Scope, caller: usize) -> Option<Value> {
    if scope.module != caller
        || !binding.module_level
        || !binding.mutable
        || !binding.initialized
        || scope.exported.borrow().contains(name)
    {
        return None;
    }
    scope
        .module_binding_cells
        .borrow_mut()
        .entry(name.to_string())
        .or_insert_with(|| {
            validate_captured_data(&binding.value, Span::NONE, &mut HashSet::new()).ok()?;
            Some(Value::null_prototype_object(IndexMap::from([(
                name.to_string(),
                binding.value.clone(),
            )])))
        })
        .clone()
}

/// A build-time object or function that has no PHP form, so compiled code may only follow
/// member chains through it: an object holding code (functions, classes, regexes, env tokens)
/// or a function with own properties. Plain data keeps its runtime singleton.
fn is_static_namespace(v: &Value) -> bool {
    fn holds_env(v: &Value, seen: &mut HashSet<usize>) -> bool {
        match v {
            Value::Env(_) => true,
            Value::Array(a) if seen.insert(Rc::as_ptr(a) as usize) => a.borrow().iter().any(|v| holds_env(v, seen)),
            Value::Object(o) if seen.insert(Rc::as_ptr(o) as usize) => o.borrow().values().any(|v| holds_env(v, seen)),
            _ => false,
        }
    }
    match v {
        // env() tokens keep their own diagnostic: read them where they're used.
        Value::Object(_) => {
            validate_captured_data(v, Span::NONE, &mut HashSet::new()).is_err() && !holds_env(v, &mut HashSet::new())
        }
        Value::Closure(c) => c.has_props(),
        _ => false,
    }
}

/// The first member of a static namespace that has no PHP data form, as `name.key`.
fn namespace_example(name: &str, v: &Value) -> String {
    let Value::Object(o) = v else {
        return format!("{name}.member");
    };
    let o = o.borrow();
    let key = o
        .iter()
        .find(|(_, v)| matches!(v, Value::Closure(_)))
        .or_else(|| o.iter().next())
        .map_or("member", |(k, _)| k.as_str());
    match o.get(key) {
        Some(Value::Closure(_)) => format!("{name}.{key}(...)"),
        _ => format!("{name}.{key}"),
    }
}

/// A compiled expression: PHP source, its type, and whether it's a plain variable/property path.
#[derive(Clone, Debug)]
struct Out {
    php: String,
    ty: Ty,
    /// Assignable PHP place (`$x`, `$x['k']`) rooted at a local.
    place: Option<String>,
    /// Precedence: true when `php` is atomic (no parens needed).
    atomic: bool,
    /// Set when the value is a compiled helper: call it by name.
    helper: Option<String>,
}

/// Writes keep their authored constraint even when flow changes the type read
/// from the same location. Dereferences and read-modify-write results use read.
struct AssignmentPlace {
    read: Out,
    constraint: Ty,
    /// A captured handle and key keep the reference stable while the right side runs.
    target: Option<WriteTarget>,
}

struct WriteTarget {
    receiver: String,
    key: String,
    kind: WriteKind,
}

enum WriteKind {
    Object,
    NativeObject,
    Array,
    Dynamic,
    /// A `#name` slot owned by the PHP class descriptor expression.
    Private(String),
}

enum CapturedPlace {
    Binding(String),
    Object {
        receiver: String,
        key: String,
    },
    NativeObject {
        receiver: String,
        key: String,
    },
    Array {
        receiver: String,
        key: String,
    },
    Dynamic {
        receiver: String,
        key: String,
    },
    Private {
        class: String,
        receiver: String,
        key: String,
    },
}

impl Out {
    fn new(php: impl Into<String>, ty: Ty) -> Out {
        Out {
            php: php.into(),
            ty,
            place: None,
            atomic: false,
            helper: None,
        }
    }

    fn atom(php: impl Into<String>, ty: Ty) -> Out {
        Out {
            php: php.into(),
            ty,
            place: None,
            atomic: true,
            helper: None,
        }
    }

    fn checked_str(self, arg: &Out, span: Span) -> Result<Out> {
        if arg.ty.is_str() {
            Ok(self)
        } else {
            err(span, format!("this needs a string, not {}", arg.ty.describe()))
        }
    }

    fn wrapped(&self) -> String {
        if self.atomic {
            self.php.clone()
        } else {
            format!("({})", self.php)
        }
    }
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum NativeParameter {
    Object,
    String,
}

#[derive(Clone)]
struct Local {
    php: String,
    ty: Ty,
    constraint: Ty,
    mutable: bool,
    binding: Span,
    view: Vec<effects::Step>,
    /// The actual PHP parameter hint, retained only when no assignment can replace its value.
    native_parameter: Option<NativeParameter>,
    initialized: bool,
    /// Set on an uninitialized `const`/`let` whose whole initializer is a function expression:
    /// closures inside that initializer may capture the binding, since none of them can run
    /// before the declaration assigns it. The type their reads see; `Unknown` when TypeScript
    /// gives none, which refuses the reference (docs/decisions/2026-11-09-self-referencing-bindings.md).
    self_closure: Option<Ty>,
}

/// Binding reads may be widened by runtime effects independently of what the
/// authored declaration permits assigning.
struct BindingTypes {
    read: Ty,
    constraint: Ty,
}

/// What an identifier in compiled code refers to, resolved through the closure's captured scope.
enum Resolved {
    Local(Local),
    Value(Value, Binding),
    ModuleBinding(Value),
    Global(&'static str),
}

#[derive(Clone)]
struct Refinement {
    path: String,
    yes: Option<Ty>,
    no: Option<Ty>,
}

impl Refinement {
    fn branches(path: String, mut yes: Ty, mut no: Ty, negate: bool) -> Self {
        if negate {
            std::mem::swap(&mut yes, &mut no);
        }
        Self {
            path,
            yes: Some(yes),
            no: Some(no),
        }
    }
}

#[derive(Clone, Copy, PartialEq, Eq, Hash, Debug)]
pub(super) enum DbMode {
    /// Full database reads/writes and host effects (hooks, actions, jobs, routes, pages).
    Full,
    /// Read-only trusted DB queries (`db.query.*`, `db.globals.*.get`, `<kind>.system` reads);
    /// writes, viewer-scoped kind reads, fetch, mail, jobs, once and WP calls are refused.
    ReadOnly,
    /// Pure: no database access at all (field access rules, email templates).
    None,
}

impl DbMode {
    pub(super) fn allows_read(self) -> bool {
        matches!(self, Self::Full | Self::ReadOnly)
    }

    pub(super) fn allows_write(self) -> bool {
        matches!(self, Self::Full)
    }

    pub(super) fn is_restricted(self) -> bool {
        !matches!(self, Self::Full)
    }
}

struct FnCtx {
    function: Span,
    scopes: Vec<HashMap<String, Local>>,
    is_async: bool,
    /// `function*`: `yield` is legal and the body compiles to a PHP Generator.
    is_generator: bool,
    ret: Option<Ty>,
    /// Inferred return types (when no annotation).
    returns: Vec<Ty>,
    /// Exception classes explicitly thrown in this function's own body.
    throws: indexmap::IndexSet<&'static str>,
    /// Expressions proven not to complete by their compiled type.
    diverging: HashSet<Span>,
    /// Switch statements whose cases cover the compiled discriminant type.
    exhaustive_switches: HashSet<Span>,
    loop_bindings: HashSet<Span>,
    /// The closure whose captured environment resolves free names.
    env: Rc<Scope>,
    module: usize,
    /// PHP names reserved by locals, temporaries and enclosing capture candidates.
    php_names: HashSet<String>,
    /// Inside a nested closure: names from the enclosing function it uses.
    captures: Option<Vec<(String, bool)>>,
    outer: Option<Box<FnCtx>>,
    tmp: usize,
    /// Enclosing loops, switches and labeled blocks, innermost last. PHP's `break N` and
    /// `continue N` count each of them as one level.
    jumps: Vec<JumpTarget>,
    /// Labels for the next statement compiled, when it is a loop or switch.
    pending_labels: Vec<String>,
    conditional_depth: usize,
    /// Database and effect authority inside this function and its nested closures.
    db_mode: DbMode,
    /// Set while compiling an access rule's own body: (collection table, op). Its returns are
    /// `true`/`false` or a filter literal checked against that collection.
    access: Option<(Option<String>, String)>,
}

pub struct Compiler<'a, 'p> {
    classes: HashMap<usize, classes::CompiledClass>,
    /// Class ids by (owning plugin, class value).
    class_ids: HashMap<(usize, usize), usize>,
    pub schema: &'a Schema,
    ev: &'a mut Evaluator<'p>,
    collections: &'a [Rc<CollectionVal>],
    /// Each registered action's allocation → its registered name (`Extracted::action_values`).
    action_values: &'a HashMap<usize, String>,
    /// Each registered job's allocation → its registered name (`Extracted::job_values`).
    job_values: &'a HashMap<usize, String>,
    type_aliases: HashMap<(usize, String), (Vec<TypeParam>, TyAnn)>,
    duplicate_type_aliases: HashSet<(usize, String)>,
    annotation_depth: usize,
    annotation_steps: usize,
    resolving_json_types: HashSet<usize>,
    /// Compiled module-level helpers, separated by their database authority mode.
    helpers: HashMap<(usize, usize, DbMode), String>,
    /// Failed helper compilations for the current receiver-typing scope. These survive speculative
    /// rollbacks so a refused helper chain is not retried exponentially.
    failed_helpers: HashMap<(usize, usize, DbMode), Diag>,
    helper_values: HashMap<(usize, usize), String>,
    helper_closures: HashMap<usize, Rc<Closure>>,
    helper_types: HashMap<usize, Ty>,
    /// Emitted helpers for captured values: (plugin owner, kind, allocation). Kinds in use:
    /// 0 array, 1 object, 2 regex, 3 Map/Set (`Value::Coll`), 5 unregistered symbol, 6
    /// WeakMap/WeakSet, 7 the per-request receiver of a namespace object. feat/binary-data claims 4 (Value::Native); a new value kind takes the
    /// next unused number so addresses of different kinds never collide.
    data_helpers: HashMap<(usize, u8, usize), String>,
    effects: effects::Effects,
    /// A folded element with dynamic children (`fold_element`), by the PHP it compiled to: its
    /// parts, so an enclosing folded element can place them inline.
    folded_parts: HashMap<String, Vec<String>>,
    used_names: HashSet<String>,
    pending: Vec<(Rc<Closure>, String, Option<Vec<Ty>>)>,
    pub output: String,
    source_files: sourcemaps::SourceFileTable,
    /// The `"use client"` component being compiled (generator B), if any.
    client: Option<client::ClientCtx>,
    /// Inside `<form action={name}>`: the action's name and its input fields, which the form's
    /// named fields are checked against and get their state from (`Forms::control`).
    form_scope: Option<(String, Vec<(String, bool)>)>,
    /// Compiled `"use client"` / `"use interactive"` components (generator B): namespace → analysis.
    pub islands: Vec<crate::client_component::Analysis>,
    /// Compiled Tier 3 React 19 `"use client"` islands: (component key, namespace, optional loading policy).
    pub react_islands: Vec<(String, String, Option<String>)>,
    fx: Option<FnCtx>,
    /// Inferred result type of each action handler (for the typed client).
    pub action_results: HashMap<String, Ty>,
    /// Each server component's props type (`sp/components/x.tsx#Name` → its first parameter),
    /// for the blocks Markdown pages use (`crate::content_blocks`).
    pub component_props: HashMap<String, Ty>,
    /// Each compiled `emails/` template's function, by its closure, for `mail.render()`.
    email_templates: HashMap<usize, String>,
    /// `emails/` templates whose own compile failed, by closure: `mail.render()` of one adds no error.
    failed_email_templates: HashSet<usize>,
    /// The `this` type for the next object-literal method compiled (the literal's own type).
    implicit_this: Option<Ty>,
    /// The build-time object the next `captured_use` reads a member of, as a method call's
    /// receiver or a member of a receiver object: a module-level literal's method that reads
    /// `this` is typed as its own object, so it is used only through that object.
    home_receiver: Option<usize>,
    /// Module-level literal methods whose `this` type is being built, by (owner, closure): a
    /// sibling method that reads one of them leaves it out of its `this`.
    typing_this: HashSet<(usize, usize)>,
    /// A named function expression passed as a callback: its inner declaration's span and the
    /// callback's parameter types.
    named_callback: Option<(Span, Vec<Ty>)>,
    /// Generated code queues promise jobs, so roots reaching one drain them and check rejections at their end.
    uses_jobs: bool,
    /// Functions (and `%classN` nodes) whose body queues/awaits jobs, creates Promises, or runs async.
    job_functions: HashSet<String>,
    /// Every ability `abilities.call` may name, typed (src/abilities.rs).
    pub abilities: crate::wordpress::abilities::Catalog,
    /// What the compiled code uses from WordPress, in source order (see [`Compiler::use_wordpress`]).
    pub wordpress_uses: Vec<WordPressUse>,
    /// `(table, column)` pairs a compiled `where` or `orderBy` names: candidates for an index (spec §2.9).
    pub queried: std::collections::BTreeSet<(String, String)>,
    /// The plugin whose root is compiling, and its name; `None` for the app's own code.
    plugin: Option<(usize, String)>,
    /// The PHP function compiling right now, for the read→send report.
    current: String,
    /// Every capability-bearing call in a plugin's compiled code.
    pub uses: Vec<crate::plugins::Use>,
    /// Which compiled functions each function calls, for the read→send report.
    pub calls: HashMap<String, HashSet<String>>,
    /// Where each compiled function writes (a kind write, a queued job, an email), for the check
    /// that a query never writes.
    writes: HashMap<String, Vec<(Span, &'static str)>>,
    /// The compiled functions that read a WooCommerce order kind, or call an ability that needs the
    /// `personal` grant ([`Catalog::personal`](crate::wordpress::abilities::Catalog)).
    pub personal: HashSet<String>,
    /// The app's own abilities each compiled function calls with `abilities.call`, by ability name.
    /// The pipeline follows the ones that are actions to settle [`Action::personal`].
    pub ability_calls: HashMap<String, HashSet<String>>,
    pub route_effects: RouteEffects,
    route_columns: HashMap<Span, std::collections::BTreeSet<String>>,
    plugin_names: Vec<String>,
    /// Each plugin's PHP function answering its locked fetch hosts, written once the lock settles.
    pub host_functions: Vec<String>,
}

/// Render effects by emitted function, combined with the helper graph after compilation.
#[derive(Default)]
pub struct RouteEffects {
    pub dependencies: HashMap<String, HashSet<RouteDependency>>,
    pub private: HashSet<String>,
    pub literal_markup: HashSet<String>,
}

fn literal_markup(f: &Func, layout: bool) -> bool {
    #[derive(Clone, Copy)]
    enum Children<'a> {
        None,
        Binding(&'a str),
        Props(&'a str),
    }

    fn markup(expr: &Expr, children: Children<'_>) -> bool {
        match &expr.kind {
            ExprKind::Str(_) | ExprKind::Num(_) | ExprKind::Bool(_) | ExprKind::Null => true,
            ExprKind::Ident(name) => matches!(children, Children::Binding(binding) if name == binding),
            ExprKind::Member { obj, prop, .. } if prop == "children" => {
                matches!((&obj.kind, children), (ExprKind::Ident(name), Children::Props(binding)) if name == binding)
            }
            ExprKind::Jsx(jsx) if !matches!(jsx.kind, JsxKind::Component(_)) => {
                jsx.attrs
                    .iter()
                    .all(|attr| matches!(attr, JsxAttr::Named { value, .. } if markup(value, Children::None)))
                    && jsx.children.iter().all(|child| markup(child, children))
            }
            _ => false,
        }
    }

    let children = match f.params.as_slice() {
        [] => Children::None,
        [param] if layout && !param.rest && param.default.is_none() => match &param.pat {
            Pat::Id(name, _) => Children::Props(name),
            Pat::Obj { props, rest: None, .. } => match props.as_slice() {
                [(key, Pat::Id(name, _))] if key == "children" => Children::Binding(name),
                _ => return false,
            },
            _ => return false,
        },
        _ => return false,
    };
    match &f.body {
        FnBody::Expr(expr) => markup(expr, children),
        FnBody::Block(stmts) => matches!(stmts.as_slice(), [Stmt::Return(Some(expr), _)] if markup(expr, children)),
    }
}

fn object_prop<'a>(expr: &'a Expr, name: &str) -> Option<&'a Expr> {
    let ExprKind::Object(props) = &expr.kind else {
        return None;
    };
    props.iter().rev().find_map(|prop| match prop {
        Prop::KV(PropKey::Static(key), value) if key == name => Some(value),
        _ => None,
    })
}

/// What kind of WordPress feature a module uses: the capability kinds a plugin gate counts.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Hash, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub enum WordPressKind {
    /// `abilities.call("vendor/name", ...)`.
    Ability,
    /// A `wp-hooks/<hook>` handler.
    Hook,
    /// A WordPress function called from TypeScript.
    Function,
}

/// One use of a WordPress feature, located at the source that makes it.
#[derive(Debug, Clone, PartialEq, Eq, serde::Serialize)]
pub struct WordPressUse {
    pub kind: WordPressKind,
    pub name: String,
    /// The project-relative or absolute path of the module that makes the use.
    pub module: String,
    #[serde(skip)]
    pub span: Span,
}

fn closure_key(c: &Rc<Closure>) -> usize {
    Rc::as_ptr(c) as usize
}

impl<'a, 'p> Compiler<'a, 'p> {
    pub fn new(
        schema: &'a Schema,
        ev: &'a mut Evaluator<'p>,
        ext: &'a Extracted,
        program: &crate::loader::Program,
    ) -> Self {
        let mut type_aliases = HashMap::new();
        let mut duplicate_type_aliases = HashSet::new();
        for m in &program.modules {
            collect_aliases(&m.body, m.id, &mut type_aliases, &mut duplicate_type_aliases);
        }
        Compiler {
            classes: HashMap::new(),
            class_ids: HashMap::new(),
            schema,
            ev,
            collections: &ext.collections,
            action_values: &ext.action_values,
            job_values: &ext.job_values,
            type_aliases,
            duplicate_type_aliases,
            annotation_depth: 0,
            annotation_steps: 0,
            resolving_json_types: HashSet::new(),
            implicit_this: None,
            home_receiver: None,
            typing_this: HashSet::new(),
            named_callback: None,
            uses_jobs: false,
            job_functions: HashSet::new(),
            helpers: HashMap::new(),
            failed_helpers: HashMap::new(),
            helper_values: HashMap::new(),
            helper_closures: HashMap::new(),
            helper_types: HashMap::new(),
            data_helpers: HashMap::new(),
            effects: effects::Effects::default(),
            folded_parts: HashMap::new(),
            used_names: HashSet::new(),
            pending: Vec::new(),
            output: String::new(),
            fx: None,
            action_results: HashMap::new(),
            component_props: HashMap::new(),
            email_templates: HashMap::new(),
            failed_email_templates: HashSet::new(),
            plugin: None,
            current: String::new(),
            uses: Vec::new(),
            calls: HashMap::new(),
            writes: HashMap::new(),
            personal: HashSet::new(),
            ability_calls: HashMap::new(),
            route_effects: RouteEffects::default(),
            route_columns: HashMap::new(),
            host_functions: Vec::new(),
            plugin_names: ext.uses.iter().map(|p| p.name.clone()).collect(),
            abilities: crate::wordpress::abilities::Catalog::default(),
            wordpress_uses: Vec::new(),
            queried: std::collections::BTreeSet::new(),
            client: None,
            form_scope: None,
            islands: Vec::new(),
            react_islands: Vec::new(),
            source_files: sourcemaps::SourceFileTable::default(),
        }
    }

    pub(crate) fn source_files(&self) -> Vec<String> {
        self.source_files.files()
    }

    fn source_marker(&mut self, span: Span, indent: usize) -> String {
        let root = self.ev_program().root.clone();
        self.source_files.marker(span, &root, indent)
    }

    /// What registering a plugin root itself uses: the collection a hook sees, its own action or
    /// route, and the secret a signature reads.
    fn root_capabilities(&mut self, root: &Root) {
        let span = root.closure.func.span;
        match &root.slot {
            Slot::Hook { table, kind } => {
                let key = self.schema.collections[table].key.clone();
                // Every hook receives its row: that read is granted, but it isn't data the
                // handler chose to read, so the flow report doesn't attribute it.
                let handler = std::mem::take(&mut self.current);
                self.uses("read", key.clone(), span);
                self.current = handler;
                self.uses("hooks", format!("{key}.{}", kind.name()), span);
            }
            Slot::ActionHandler { action } => {
                self.uses("actions", action.clone(), span);
                if let Some(env) = self.schema.actions[action]
                    .signature
                    .as_ref()
                    .and_then(|s| s["secret"]["env"].as_str())
                {
                    self.uses("env", env.to_string(), span);
                }
            }
            _ => {}
        }
    }

    /// A before-hook writes the fields it sets on `data` (directly, through helpers it passes
    /// `data` to, or through `ctx.data`) and the fields of a replacement it returns.
    fn hook_writes(&mut self, root: &Root) {
        let Slot::Hook {
            table,
            kind: hook_kind @ (HookKind::BeforeCreate | HookKind::BeforeUpdate),
        } = &root.slot
        else {
            return;
        };
        if self.plugin.is_none() {
            return;
        }
        let key = self.schema.collections[table].key.clone();
        let f = &root.closure.func;
        let mut fields = std::collections::BTreeSet::new();
        let target_key = if *hook_kind == HookKind::BeforeCreate {
            "data"
        } else {
            "patch"
        };
        if let Some(p) = f.params.first() {
            let columns = &self.schema.collections[table].columns;
            match &p.pat {
                Pat::Id(..) => {
                    for path in self.effects.writes_below(p.pat.span()) {
                        match path.as_slice() {
                            [] => {}
                            [effects::Step::Field(k), effects::Step::Field(name), ..]
                                if k == target_key && columns.contains_key(name) =>
                            {
                                fields.insert(name.clone());
                            }
                            [effects::Step::Field(k), ..] if k == target_key => {
                                fields.insert("*".to_string());
                            }
                            _ => {}
                        }
                    }
                }
                Pat::Obj { props, .. } => {
                    if let Some((_, prop_pat)) = props.iter().find(|(k, _)| k == target_key) {
                        for path in self.effects.writes_below(prop_pat.span()) {
                            match path.as_slice() {
                                [] => {}
                                [effects::Step::Field(name), ..] if columns.contains_key(name) => {
                                    fields.insert(name.clone());
                                }
                                _ => {
                                    fields.insert("*".to_string());
                                }
                            }
                        }
                        if !matches!(prop_pat, Pat::Id(..)) {
                            fields.insert("*".to_string());
                        }
                    }
                }
                _ => {
                    fields.insert("*".to_string());
                }
            }
        }
        if let Some(Ty::Fn(_, ret)) = self.helper_types.get(&closure_key(&root.closure)) {
            let ret = match &**ret {
                Ty::Promise(t) => (**t).clone(),
                t => t.clone(),
            };
            let parts = match ret {
                Ty::Union(ts) => ts,
                t => vec![t],
            };
            for t in parts {
                match t {
                    Ty::Void | Ty::Undefined | Ty::Null | Ty::Never => {}
                    Ty::Obj(f) | Ty::ObjLiteral(f) => fields.extend(f.keys().cloned()),
                    _ => {
                        fields.insert("*".to_string());
                    }
                }
            }
        }
        for field in fields {
            self.uses("write", format!("{key}.{field}"), f.span);
        }
    }

    /// One PHP function running several hooks of a collection in order: plugins in `use` order,
    /// then the app's. A before-hook's returned replacement becomes the next hook's `data`.
    pub fn chain(&mut self, table: &str, kind: HookKind, functions: &[String]) -> String {
        let name = self.unique_name(&format!("{table}__{}__chain", kind.name()));
        let calls: Vec<String> = functions
            .iter()
            .map(|f| format!("'\\\\SpacePressApp\\\\{f}'"))
            .collect();
        let list = calls.join(", ");
        let body = match kind {
            HookKind::BeforeCreate => format!(
                "function {name}(\\SpacePress\\JsObject $ctx) {{\n\tforeach ([{list}] as $hook) {{\n\t\t$result = $hook($ctx);\n\t\tif ($result instanceof \\SpacePress\\JsObject) {{\n\t\t\t$ctx->write_data('data', $result);\n\t\t}}\n\t}}\n\treturn $ctx->p['data'];\n}}\n\n"
            ),
            HookKind::BeforeUpdate => format!(
                "function {name}(\\SpacePress\\JsObject $ctx) {{\n\tforeach ([{list}] as $hook) {{\n\t\t$result = $hook($ctx);\n\t\tif ($result instanceof \\SpacePress\\JsObject) {{\n\t\t\t$ctx->write_data('patch', $result);\n\t\t}}\n\t}}\n\treturn $ctx->p['patch'];\n}}\n\n"
            ),
            _ => format!(
                "function {name}(\\SpacePress\\JsObject $ctx) {{\n\tforeach ([{list}] as $hook) {{\n\t\t$hook($ctx);\n\t}}\n}}\n\n"
            ),
        };
        self.output.push_str(&body);
        name
    }

    /// Records that the function compiling now writes at `span` (`what`: "writes posts").
    fn writes(&mut self, span: Span, what: &'static str) {
        self.writes.entry(self.current.clone()).or_default().push((span, what));
    }

    /// A query may not write: refuses the first write each query handler, or anything it calls, makes.
    fn check_queries(&self, out: &[(Slot, String)]) -> Vec<Diag> {
        let mut errors = Vec::new();
        for (slot, name) in out {
            let Slot::ActionHandler { action } = slot else { continue };
            if !self.schema.actions[action].query {
                continue;
            }
            let mut seen = HashSet::from([name.clone()]);
            let mut stack = vec![name.clone()];
            while let Some(f) = stack.pop() {
                if let Some((span, what)) = self.writes.get(&f).and_then(|w| w.first()) {
                    let via = if &f == name {
                        ""
                    } else {
                        " (in a function the query calls)"
                    };
                    errors.push(
                        Diag::new(
                            *span,
                            format!("`{action}` is a query, so it can't write: this {what}{via}"),
                        )
                        .help(format!(
                            "make it a mutation (`export const {action} = mutation({{ ... }}, ...)`), which runs in one transaction; or move the write into a mutation or a job"
                        ))
                        .phase(crate::diag::Code::Compile),
                    );
                    break;
                }
                for callee in self.calls.get(&f).into_iter().flatten() {
                    if seen.insert(callee.clone()) {
                        stack.push(callee.clone());
                    }
                }
            }
        }
        errors
    }

    fn route_dep(&mut self, dep: RouteDependency) {
        if self.schema.app.is_some() {
            self.route_effects
                .dependencies
                .entry(self.current.clone())
                .or_default()
                .insert(dep);
        }
    }

    fn route_opaque(&mut self, call: impl Into<String>) {
        if self.schema.app.is_some() {
            self.route_dep(RouteDependency::opaque(call));
        }
    }

    fn route_private(&mut self) {
        if self.schema.app.is_some() {
            self.route_effects.private.insert(self.current.clone());
        }
    }

    /// Records a capability the plugin compiling now uses; app code is unrestricted.
    fn uses(&mut self, kind: &'static str, value: impl Into<String>, span: Span) {
        let value = value.into();
        let personal = match kind {
            "read" => self
                .schema
                .collections
                .values()
                .any(|c| c.key == value && c.commerce.as_deref() == Some("order")),
            "abilities" => {
                self.ability_calls
                    .entry(self.current.clone())
                    .or_default()
                    .insert(value.clone());
                self.abilities.personal.contains(&value)
            }
            _ => false,
        };
        if personal {
            self.personal.insert(self.current.clone());
        }
        if let Some((plugin, _)) = &self.plugin {
            self.uses.push(crate::plugins::Use {
                plugin: *plugin,
                function: self.current.clone(),
                kind,
                value,
                span,
            });
        }
    }

    /// Plugins never share compiled state: their helpers, captured data and classes are emitted
    /// once per plugin under its own prefix.
    fn owner(&self) -> usize {
        self.plugin.as_ref().map_or(0, |(i, _)| i + 1)
    }

    fn named(&self, base: &str) -> String {
        match &self.plugin {
            Some((_, name)) => {
                let prefix = php_function_base(&format!("plugin_{name}__"));
                if php_function_base(base).starts_with(&prefix) {
                    base.to_string()
                } else {
                    format!("{prefix}{base}")
                }
            }
            None => base.to_string(),
        }
    }

    fn fx(&mut self) -> &mut FnCtx {
        self.fx.as_mut().expect("inside a function")
    }

    fn unique_name(&mut self, base: &str) -> String {
        let mut name = php_function_base(&self.named(base));
        if name.is_empty()
            || name.starts_with(|c: char| c.is_ascii_digit())
            || matches!(
                name.to_ascii_lowercase().as_str(),
                "__halt_compiler"
                    | "abstract"
                    | "and"
                    | "array"
                    | "as"
                    | "break"
                    | "callable"
                    | "case"
                    | "catch"
                    | "class"
                    | "clone"
                    | "const"
                    | "continue"
                    | "declare"
                    | "default"
                    | "die"
                    | "do"
                    | "echo"
                    | "else"
                    | "elseif"
                    | "empty"
                    | "enddeclare"
                    | "endfor"
                    | "endforeach"
                    | "endif"
                    | "endswitch"
                    | "endwhile"
                    | "enum"
                    | "eval"
                    | "exit"
                    | "extends"
                    | "false"
                    | "final"
                    | "finally"
                    | "fn"
                    | "for"
                    | "foreach"
                    | "function"
                    | "global"
                    | "goto"
                    | "if"
                    | "implements"
                    | "include"
                    | "include_once"
                    | "instanceof"
                    | "insteadof"
                    | "interface"
                    | "isset"
                    | "list"
                    | "match"
                    | "namespace"
                    | "new"
                    | "null"
                    | "or"
                    | "parent"
                    | "print"
                    | "private"
                    | "protected"
                    | "public"
                    | "readonly"
                    | "require"
                    | "require_once"
                    | "return"
                    | "self"
                    | "static"
                    | "switch"
                    | "throw"
                    | "trait"
                    | "true"
                    | "try"
                    | "unset"
                    | "use"
                    | "var"
                    | "while"
                    | "xor"
                    | "yield"
            )
        {
            name = format!("sp_{name}");
        }
        if self.used_names.contains(&name.to_ascii_lowercase()) {
            let mut i = 2;
            while self.used_names.contains(&format!("{name}_{i}").to_ascii_lowercase()) {
                i += 1;
            }
            name = format!("{name}_{i}");
        }
        self.used_names.insert(name.to_ascii_lowercase());
        name
    }

    /// Resolves all JSON annotations before any function is compiled, including nested handler inputs.
    pub fn resolve_json_types(&mut self) -> Result<()> {
        JSON_TYPES.with(|m| m.borrow_mut().clear());
        for collection in self.schema.collections.values() {
            self.resolve_json_columns(&collection.columns)?;
        }
        for global in self.schema.globals.values() {
            self.resolve_json_columns(&global.fields)?;
        }
        for action in self.schema.actions.values() {
            self.resolve_json_columns(&action.input)?;
        }
        for job in self.schema.jobs.values() {
            self.resolve_json_columns(&job.input)?;
        }
        Ok(())
    }

    fn resolve_json_columns(&mut self, columns: &IndexMap<String, Column>) -> Result<()> {
        for col in columns.values() {
            self.resolve_json_column(col)?;
            if let Some(fields) = &col.fields {
                self.resolve_json_columns(fields)?;
            }
            if let Some(layouts) = &col.layouts {
                for fields in layouts.values() {
                    self.resolve_json_columns(fields)?;
                }
            }
        }
        Ok(())
    }

    fn resolve_json_column(&mut self, col: &Column) -> Result<()> {
        let Some((ann, module, span)) = &col.ts_type else {
            return Ok(());
        };
        let key = col as *const Column as usize;
        if JSON_TYPES.with(|m| m.borrow().contains_key(&key)) {
            return Ok(());
        }
        if self.resolving_json_types.len() >= 96 {
            return err(*span, "JSON model expansion exceeds SpacePress's 96-level limit");
        }
        if !self.resolving_json_types.insert(key) {
            return err(*span, "recursive JSON model annotations aren't supported");
        }
        let result = (|| {
            let authored = self.resolve_annotation_root(ann, *module)?;
            let ty = annotations::runtime_type(authored.clone());
            if classes::wire_type(&ty) != ty {
                return err_help(
                    *span,
                    "JSON schemas cannot use class instance types",
                    "describe the stored own fields with an object type; JSON does not restore methods or instanceof identity",
                );
            }
            if !assignable(&types::json_wire_type(&ty), &ty) {
                return err_help(
                    *span,
                    "JSON schemas must accept their serialized values",
                    "use null for undefined array slots, and optional properties for omitted values",
                );
            }
            JSON_TYPES.with(|m| m.borrow_mut().insert(key, types::JsonType { authored, runtime: ty }));
            Ok(())
        })();
        self.resolving_json_types.remove(&key);
        result
    }

    /// Compiles every root (hooks, actions, defaults) and returns slot → PHP function name.
    /// Collects diagnostics across all roots and pending helpers instead of stopping at the first.
    pub fn compile_roots(&mut self, roots: &[Root]) -> std::result::Result<Vec<(Slot, String)>, Vec<Diag>> {
        // Solve all roots together before emitting shared helper signatures.
        self.effects = effects::Effects::analyze(roots, self.schema, self.ev_program());
        let mut out = Vec::new();
        let mut errors = Vec::new();
        for i in 0..self.plugin_names.len() {
            self.plugin = Some((i, self.plugin_names[i].clone()));
            let name = self.unique_name("fetch_hosts");
            self.host_functions.push(name);
        }
        for root in roots {
            self.client = None;
            match self.compile_root(root) {
                Ok(compiled) => out.push(compiled),
                Err(d) => {
                    self.client = None;
                    if let Slot::Email { .. } = &root.slot {
                        self.failed_email_templates.insert(closure_key(&root.closure));
                    }
                    errors.push(d.phase(crate::diag::Code::Compile));
                }
            }
        }
        self.plugin = None;
        while let Some((closure, name, params)) = self.pending.pop() {
            if let Err(d) = self.compile_function(&closure, &name, params, None, DbMode::Full) {
                errors.push(d.phase(crate::diag::Code::Compile));
            }
        }
        errors.extend(self.check_queries(&out));
        if !errors.is_empty() {
            return Err(errors);
        }
        if self.uses_jobs {
            self.wrap_roots_with_job_queue(&out);
        }
        Ok(out)
    }

    fn compile_root(&mut self, root: &Root) -> Result<(Slot, String)> {
        self.plugin = root.plugin.map(|i| (i, self.plugin_names[i].clone()));
        let params = self.root_params(&root.slot);
        let name = self.unique_name(&root.name);
        // Tier 3 `"use client"` React 19 island: emit a PHP wrapper calling `\SpacePress\Islands::react(...)`
        // and keep its statically checked TypeScript props signature for call sites and Gutenberg blocks.
        if let Slot::Component { name: component } = &root.slot
            && self.ev_program().modules[root.closure.func.module].react_island
        {
            let module = &self.ev_program().modules[root.closure.func.module];
            let export = component.rsplit('#').next().unwrap_or_default();
            let export = if export == "default" {
                root.closure.func.name.clone().unwrap_or_else(|| "Component".into())
            } else {
                export.to_string()
            };
            let namespace = format!("{}/{export}", self.schema.name);
            if self.islands.iter().any(|a| a.namespace == namespace)
                || self.react_islands.iter().any(|(_, ns, _)| *ns == namespace)
            {
                return err_help(
                    root.closure.func.span,
                    format!("two client components are named `{export}`"),
                    "give each client component its own name; the name is its island namespace",
                );
            }
            let mut loading: Option<String> = None;
            let mut local_inits: HashMap<&str, &Expr> = HashMap::new();
            for stmt in &module.body {
                if let Stmt::Decl {
                    pat: Pat::Id(var_name, _),
                    init: Some(init),
                    ..
                } = stmt
                {
                    local_inits.insert(var_name.as_str(), init);
                }
                if let Stmt::Exported(inner) = stmt
                    && let Stmt::Decl {
                        pat: Pat::Id(var_name, _),
                        init: Some(init),
                        ..
                    } = inner.as_ref()
                    && var_name == "islandLoading"
                {
                    let mut resolved = init;
                    let mut seen = std::collections::HashSet::new();
                    while let ExprKind::Ident(n) = &resolved.kind {
                        if !seen.insert(n.as_str()) {
                            break;
                        }
                        if let Some(next) = local_inits.get(n.as_str()) {
                            resolved = next;
                        } else {
                            break;
                        }
                    }
                    loading = crate::client_component::parse_island_loading(resolved)?;
                }
            }
            let key = closure_key(&root.closure);
            let f = &root.closure.func;
            let props_ty = match f.params.first().and_then(|p| p.ann.as_ref()) {
                Some(ann) => self.resolve_runtime_ann(ann, f.module)?,
                None => Ty::Obj(IndexMap::new()),
            };
            validate_react_island_props(&props_ty, f.span)?;
            let callable_params = if f.params.is_empty() {
                Vec::new()
            } else {
                vec![props_ty.clone()]
            };
            self.helper_types
                .insert(key, Ty::Fn(callable_params, Box::new(Ty::Html)));
            self.component_props.insert(component.clone(), props_ty);
            let loading_php = match &loading {
                Some(l) => php_str(l),
                None => "null".to_string(),
            };
            let _ = writeln!(
                self.output,
                "/**\n * Render the Tier 3 React 19 island `{namespace}`.\n *\n * @param mixed $props Island props object.\n * @return \\SpacePress\\Html\n */\nfunction {name}(mixed $props = null): \\SpacePress\\Html {{\n    return \\SpacePress\\Islands::react({}, $props, {loading_php});\n}}\n",
                php_str(&namespace),
            );
            for mode in [DbMode::Full, DbMode::ReadOnly, DbMode::None] {
                self.helpers
                    .entry((self.owner(), key, mode))
                    .or_insert_with(|| name.clone());
            }
            self.react_islands.push((component.clone(), namespace, loading));
            return Ok((root.slot.clone(), name));
        }
        // A `"use client"` / `"use interactive"` component (Generator B): analyse before its server body compiles.
        self.client = None;
        if let Slot::Component { name: component } = &root.slot
            && self.ev_program().modules[root.closure.func.module].is_interactivity_client()
        {
            let module = &self.ev_program().modules[root.closure.func.module];
            let export = component.rsplit('#').next().unwrap_or_default();
            let export = if export == "default" {
                root.closure.func.name.clone().unwrap_or_else(|| "Component".into())
            } else {
                export.to_string()
            };
            let namespace = format!("{}/{export}", self.schema.name);
            if self.islands.iter().any(|a| a.namespace == namespace)
                || self.react_islands.iter().any(|(_, ns, _)| *ns == namespace)
            {
                return err_help(
                    root.closure.func.span,
                    format!("two \"use client\" components are named `{export}`"),
                    "give each client component its own name; the name is its Interactivity store namespace",
                );
            }
            let actions: std::collections::BTreeSet<String> = self.schema.actions.keys().cloned().collect();
            let file_buckets: std::collections::BTreeSet<String> = self.schema.files.keys().cloned().collect();
            let program = self.ev_program();
            let assets: Vec<(String, &crate::assets::Asset)> = module
                .body
                .iter()
                .filter_map(|s| match s {
                    crate::ir::Stmt::Import { source, specs, .. } => Some((source, specs)),
                    _ => None,
                })
                .filter_map(|(source, specs)| {
                    let target = program.resolved.get(&(module.id, source.clone()))?;
                    let asset = program.assets.get(target)?;
                    let local = specs
                        .iter()
                        .find(|s| matches!(s.imported, crate::ir::ImportName::Default))
                        .map(|s| s.local.clone())?;
                    Some((local, asset))
                })
                .collect();
            // Refuse transitive server-only imports reached through non-action relative helpers.
            for stmt in &module.body {
                let Stmt::Import {
                    source,
                    specs,
                    type_only,
                    span,
                } = stmt
                else {
                    continue;
                };
                if *type_only || !source.starts_with('.') {
                    continue;
                }
                let Some(&target_id) = program.resolved.get(&(module.id, source.clone())) else {
                    continue;
                };
                if program.assets.contains_key(&target_id) {
                    continue;
                }
                // If every non-type imported binding is a registered server action, the helper
                // runs on the server and is called over RPC, never bundled to the browser.
                let value_specs: Vec<_> = specs.iter().filter(|s| !s.type_only).collect();
                let all_actions = !value_specs.is_empty()
                    && value_specs.iter().all(|s| match &s.imported {
                        crate::ir::ImportName::Named(n) => actions.contains(n),
                        _ => false,
                    });
                if all_actions {
                    continue;
                }
                // BFS over the helper's transitive imports for any server-only module.
                let mut seen = std::collections::HashSet::new();
                let mut queue = std::collections::VecDeque::from([target_id]);
                while let Some(mid) = queue.pop_front() {
                    if !seen.insert(mid) {
                        continue;
                    }
                    let m = &program.modules[mid];
                    for s in &m.body {
                        let Stmt::Import {
                            source: dep,
                            specs: dep_specs,
                            type_only: dep_type_only,
                            span: dep_span,
                        } = s
                        else {
                            continue;
                        };
                        if *dep_type_only || (!dep_specs.is_empty() && dep_specs.iter().all(|d| d.type_only)) {
                            continue;
                        }
                        if crate::loader::is_server_only_module(dep) {
                            let helper_rel = m.path.strip_prefix(&program.root).unwrap_or(&m.path).display();
                            return err_help(
                                *span,
                                format!(
                                    "a \"use client\" component can't import \"{source}\" because {helper_rel} imports server-only module \"{dep}\""
                                ),
                                format!(
                                    "move server work into a query() or mutation() action and call it from the client component, or read data via @spacepress/client (server import at line {})",
                                    dep_span.start
                                ),
                            );
                        }
                        if let Some(&next) = program.resolved.get(&(mid, dep.clone())) {
                            queue.push_back(next);
                        }
                    }
                }
            }
            let analysis = crate::client_component::analyse(
                namespace,
                &root.closure.func,
                module,
                program,
                &actions,
                &file_buckets,
                &assets,
            )?;
            self.client = Some(client::ClientCtx {
                analysis,
                root_pending: true,
                template: false,
            });
        }
        self.current = name.clone();
        self.root_capabilities(root);
        // A hook given by reference (`afterCreate: restock`) reuses the helper's compiled body.
        let key = closure_key(&root.closure);
        let db_mode = match root.slot {
            Slot::Access { .. } | Slot::AppAccess { .. } => DbMode::ReadOnly,
            Slot::FieldAccess { .. } | Slot::Email { .. } => DbMode::None,
            _ => DbMode::Full,
        };
        self.compile_function(&root.closure, &name, Some(params), Some(&root.slot), db_mode)?;
        if let Some(ctx) = self.client.take() {
            if ctx.root_pending {
                return err_help(
                    root.closure.func.span,
                    "a client component returns one element",
                    "wrap what it returns in an element, e.g. `<div>…</div>`; React's fragments and components can't carry the Interactivity directives",
                );
            }
            if let Some(name) = ctx.analysis.unattached_ref() {
                return err_help(
                    root.closure.func.span,
                    format!("`{name}` is a `useRef()` no element has"),
                    format!("attach it: `<div ref={{{name}}}>`, or remove it"),
                );
            }
            self.islands.push(ctx.analysis);
        }
        if let Slot::Component { name: component } = &root.slot
            && let Some(Ty::Fn(params, _)) = self.helper_types.get(&key)
        {
            let props = params.first().cloned().unwrap_or(Ty::Obj(IndexMap::new()));
            self.component_props.insert(component.clone(), props);
        }
        if let Slot::Email { .. } = &root.slot {
            if !matches!(self.helper_types.get(&key), Some(Ty::Fn(_, ret)) if **ret == Ty::Html) {
                return err(root.closure.func.span, "an email template must return JSX");
            }
            self.email_templates.insert(key, name.clone());
        }
        if let Slot::ActionHandler { action } = &root.slot
            && let Some(Ty::Fn(_, ret)) = self.helper_types.get(&key)
        {
            let ret = match &**ret {
                Ty::Promise(t) => (**t).clone(),
                t => t.clone(),
            };
            crate::builtins::check_json_serialization_type(&ret, root.closure.func.span)?;
            self.check_class_wire_type(&ret, root.closure.func.span)?;
            self.action_results.insert(action.clone(), ret);
        }
        if let Slot::WpHook { index } = &root.slot {
            let hook = &self.schema.wp_hooks[*index];
            let catalog = crate::wordpress::hook(&hook.hook).expect("catalog hook");
            let returns = catalog.returns;
            let ret = match self.helper_types.get(&key) {
                Some(Ty::Fn(_, ret)) => (**ret).clone(),
                _ => Ty::Unknown,
            };
            if matches!(ret, Ty::Promise(_)) && !catalog.async_handler {
                return err_help(
                    root.closure.func.span,
                    format!("a `{}` handler can't be async", hook.hook),
                    "WordPress calls hooks synchronously; remove `async` and `await`",
                );
            }
            if hook.filter && !assignable(&ret, &returns) {
                return err_help(
                    root.closure.func.span,
                    format!(
                        "the `{}` filter must return {}, not {}",
                        hook.hook,
                        returns.describe(),
                        ret.describe()
                    ),
                    "return the filtered value, changed or not",
                );
            }
            self.use_wordpress(WordPressKind::Hook, &hook.hook, root.closure.func.span);
        }
        if let Slot::AppStaticParams { file } = &root.slot {
            let ret = match self.helper_types.get(&key) {
                Some(Ty::Fn(_, ret)) => match &**ret {
                    Ty::Promise(t) => (**t).clone(),
                    t => t.clone(),
                },
                _ => Ty::Unknown,
            };
            let Ty::Obj(props) = self.app_props(file) else {
                unreachable!()
            };
            let params = props["params"].0.clone();
            if !assignable(&ret, &Ty::Array(Box::new(params.clone()))) {
                return err_help(
                    root.closure.func.span,
                    format!(
                        "staticParams in {file} returns {}, not a list of {}",
                        ret.describe(),
                        params.describe()
                    ),
                    "return one object per page to build, with a string for each `[name]` folder and a string[] for each `[...name]`",
                );
            }
        }
        if let Slot::AppHandler { file, method } = &root.slot {
            let ret = match self.helper_types.get(&key) {
                Some(Ty::Fn(_, ret)) => match &**ret {
                    Ty::Promise(t) => (**t).clone(),
                    t => t.clone(),
                },
                _ => Ty::Unknown,
            };
            if !assignable(&ret, &types::route_response()) {
                return err_help(
                    root.closure.func.span,
                    format!("{method} in {file} returns {}, not a route response", ret.describe()),
                    "return { status?: number, headers?: Record<string, string>, body?: string }",
                );
            }
        }
        self.helpers
            .entry((self.owner(), key, db_mode))
            .or_insert_with(|| name.clone());
        self.hook_writes(root);
        Ok((root.slot.clone(), name))
    }

    fn root_params(&self, slot: &Slot) -> Vec<Ty> {
        match slot {
            Slot::Hook { table, kind } => {
                let row = types::row(self.schema, table);
                match kind {
                    HookKind::BeforeCreate => {
                        let data = types::insert(self.schema, table);
                        vec![types::hook_before_create_ctx(data)]
                    }
                    HookKind::BeforeUpdate => {
                        let patch = types::partial(types::insert(self.schema, table));
                        vec![types::hook_before_update_ctx(patch, row)]
                    }
                    HookKind::BeforeDelete | HookKind::BeforeRestore | HookKind::BeforePurge => {
                        vec![types::hook_before_row_ctx(row)]
                    }
                    HookKind::AfterUpdate | HookKind::AfterPublish => {
                        vec![types::hook_after_ctx(row.clone(), Some(row))]
                    }
                    HookKind::AfterCreate | HookKind::AfterDelete | HookKind::AfterRestore | HookKind::AfterPurge => {
                        vec![types::hook_after_ctx(row, None)]
                    }
                }
            }
            Slot::JobHandler { job } => vec![
                types::job_ctx(),
                match &self.schema.jobs[job].input_ty {
                    Some(t) => t.clone(),
                    None => types::action_input(&self.schema.jobs[job].input, &types::json_ty),
                },
            ],
            Slot::FieldAccess { .. } => vec![types::field_access_ctx()],
            Slot::WpHook { index } => {
                let mut params = vec![types::wp_ctx()];
                if let Some(hook) = crate::wordpress::hook(&self.schema.wp_hooks[*index].hook) {
                    params.extend(hook.params.into_iter().map(|(_, t)| t));
                } else {
                    for _ in 0..self.schema.wp_hooks[*index].args {
                        params.push(Ty::Unknown);
                    }
                }
                params
            }
            // A component's own annotation types its props (see `compile_function`); a page's
            // `metadata` function takes the same props.
            Slot::Component { .. } => vec![],
            Slot::Email { file } if file == crate::loader::INVITATION_EMAIL => vec![Ty::Obj(
                ["siteName", "identityUrl", "invitationCode", "expiresIn"]
                    .into_iter()
                    .map(|name| (name.to_owned(), (Ty::Str, false)))
                    .collect(),
            )],
            // Other templates type their props with their own annotation, as components do.
            Slot::Email { .. } => vec![],
            Slot::AppPage { file } | Slot::AppMetadata { file } => vec![self.app_props(file)],
            Slot::AppGuard { .. } | Slot::AppAccess { .. } => vec![types::access_ctx(Ty::Map(Box::new(Ty::Unknown)))],
            Slot::AppHandler { .. } => vec![types::route_request(), types::route_ctx()],
            Slot::AppStaticParams { .. } => vec![types::static_params_ctx()],
            Slot::ActionHandler { action } => {
                let act = &self.schema.actions[action];
                let ctx = if act.query {
                    types::query_ctx()
                } else {
                    types::mutation_ctx()
                };
                vec![
                    ctx,
                    match &act.input_ty {
                        Some(t) => t.clone(),
                        None => types::action_input(&act.input, &types::json_ty),
                    },
                ]
            }
            Slot::Access { owner, op } => {
                let data = match owner {
                    Owner::Collection(t) if op == "create" => types::partial(types::insert(self.schema, t)),
                    Owner::Collection(t) if op == "update" => types::partial(types::insert(self.schema, t)),
                    Owner::Global(g) if op == "update" => types::partial(types::global_row(&self.schema.globals[g])),
                    _ => Ty::Map(Box::new(Ty::Unknown)),
                };
                vec![types::access_ctx(data)]
            }
            Slot::Validate { at } => {
                let col = self.schema.column_at(at);
                let fields = match &at.owner {
                    Owner::Collection(table) => &self.schema.collections[table].columns,
                    Owner::Global(name) => &self.schema.globals[name].fields,
                    Owner::Action(name) => &self.schema.actions[name].input,
                    Owner::Job(name) => &self.schema.jobs[name].input,
                    Owner::FileBucket(_) => unreachable!("file buckets have no validator fields"),
                };
                vec![
                    types::col_base(col, &types::json_ty, false),
                    types::data_ctx(types::action_input(fields, &types::json_ty)),
                ]
            }
            Slot::Default { .. } | Slot::OnUpdate { .. } => vec![],
        }
    }

    fn compile_function(
        &mut self,
        closure: &Rc<Closure>,
        name: &str,
        params: Option<Vec<Ty>>,
        slot: Option<&Slot>,
        db_mode: DbMode,
    ) -> Result<()> {
        // Keep identity keys alive while helper signatures and wrappers refer to them.
        self.helper_closures
            .entry(closure_key(closure))
            .or_insert_with(|| closure.clone());
        let f = closure.func.clone();
        if f.is_generator && !self.javascript_module(f.module) {
            return err_help(
                f.span,
                "generators only work in imported JavaScript",
                "return an array, or move the generator into a .js module",
            );
        }
        if matches!(slot, Some(Slot::FieldAccess { .. })) && f.is_async {
            return err_help(
                f.span,
                "field rules must be synchronous",
                "return a boolean without async/await",
            );
        }
        let mut fx = FnCtx {
            function: f.span,
            scopes: vec![HashMap::new()],
            is_async: f.is_async,
            is_generator: f.is_generator,
            ret: None,
            returns: Vec::new(),
            throws: indexmap::IndexSet::new(),
            diverging: HashSet::new(),
            exhaustive_switches: HashSet::new(),
            loop_bindings: HashSet::new(),
            env: closure.env.clone(),
            module: f.module,
            php_names: HashSet::new(),
            captures: None,
            outer: None,
            tmp: 0,
            jumps: Vec::new(),
            pending_labels: Vec::new(),
            conditional_depth: 0,
            db_mode,
            access: match slot {
                Some(Slot::FieldAccess { .. }) => Some((None, "field".into())),
                Some(Slot::Access { owner, op }) => Some((
                    match owner {
                        Owner::Collection(t) => Some(t.clone()),
                        _ => None,
                    },
                    op.clone(),
                )),
                _ => None,
            },
        };
        if !f.type_params.is_empty() {
            return err_help(
                f.span,
                "generic runtime functions aren't supported",
                "use generic type aliases with concrete function signatures",
            );
        }
        if params.is_some() && receives_this(&f) {
            return err_help(
                f.span,
                "SpacePress calls this function without a receiver, so `this` is undefined in it",
                "read what you need from the handler's parameters, or from a variable it captures, instead of `this`",
            );
        }
        if matches!(slot, Some(Slot::Component { .. } | Slot::Email { .. })) {
            if f.params.len() > 1 {
                return err_help(
                    f.span,
                    "a component takes one props object",
                    "destructure every prop from the first parameter",
                );
            }
            if let Some(p) = f.params.first()
                && p.ann.is_none()
            {
                return err_help(
                    p.span,
                    "a component's props need a type",
                    "annotate them, e.g. `({ title }: { title: string })`",
                );
            }
            // `children` holds what JSX renders (text, numbers, rendered JSX, arrays of those). It
            // can be read as its type (`children.toUpperCase()` on string children), as in React,
            // but never as a structure to take apart (`Children.map`, `cloneElement`).
            if let Some(p) = f.params.first()
                && let Some(ann) = &p.ann
                && let Ty::Obj(fields) = self.resolve_runtime_ann(ann, f.module)?
                && let Some((children, _)) = fields.get("children")
                && self.jsx_child_type(children, p.span).is_err()
            {
                return err_help(
                    p.span,
                    format!("`children` is typed {}, which JSX can't pass", children.describe()),
                    "type it `ReactNode`, `JSX.Element`, `string` or `number`",
                );
            }
        }
        let mut param_tys = Vec::new();
        // A module-level literal's method types its hidden receiver as its object (see
        // `home_this_type`), as `closure_with_types` does for a literal inside a function.
        let mut implicit_this = if params.is_none() {
            self.implicit_this.take()
        } else {
            None
        };
        for (i, p) in f.params.iter().enumerate() {
            if i == 0
                && p.ann.is_none()
                && params.is_none()
                && let Some(this) = implicit_this.take()
            {
                param_tys.push(this);
                continue;
            }
            if i == 0 && receives_this(&f) && p.ann.is_none() && !self.javascript_module(f.module) {
                return Err(untyped_this(p.span));
            }
            let declared = match &p.ann {
                // `PageProps`/`LayoutProps` from "spacepress/app" are whatever the router passes this route.
                Some(a) if self.app_props_annotation(a, f.module) && params.is_some() => None,
                Some(a) => Some(self.resolve_runtime_ann(a, f.module)?),
                None => None,
            };
            let given = params.as_ref().and_then(|ps| ps.get(i)).map(|ty| match ty {
                Ty::Rest(inner) => (**inner).clone(),
                other => other.clone(),
            });
            let t = match (declared, given) {
                (Some(d), Some(g)) => {
                    // A route file names the props it reads; the router passes more (params,
                    // search, children), so only the named ones are checked, as TypeScript does
                    // for a non-literal argument.
                    let g = match (slot, &g, &d) {
                        (
                            Some(Slot::AppPage { .. } | Slot::AppMetadata { .. } | Slot::Email { .. }),
                            Ty::Obj(given),
                            Ty::Obj(named),
                        ) => Ty::Obj(
                            given
                                .iter()
                                .filter(|(k, _)| named.contains_key(*k))
                                .map(|(k, v)| (k.clone(), v.clone()))
                                .collect(),
                        ),
                        _ => g,
                    };
                    let expected = parameter_input_type(p, d.clone());
                    if matches!(slot, Some(Slot::ActionHandler { .. } | Slot::JobHandler { .. }))
                        && i == usize::from(receives_this(&f))
                    {
                        check_handler_ctx_parameter(&g, &expected, &d, p.span)?;
                    } else {
                        check_parameter_argument(&g, &expected, p.span)?;
                    }
                    d
                }
                (Some(d), None) => d,
                (None, Some(g)) => widen_fresh_literals(&g),
                (None, None) if self.javascript_module(f.module) => {
                    if p.rest {
                        Ty::Array(Box::new(Ty::Dynamic))
                    } else {
                        Ty::Dynamic
                    }
                }
                (None, None) => {
                    return err_help(
                        p.span,
                        "this parameter needs a type",
                        "annotate it, e.g. `(item: Item)`; SpacePress compiles by type",
                    );
                }
            };
            param_tys.push(parameter_input_type(p, t));
        }
        let predicate = self.function_predicate(&f, &param_tys)?;
        if predicate.is_some() {
            fx.ret = Some(Ty::Bool);
        } else if let Some(r) = &f.ret {
            let t = self.resolve_runtime_ann(r, f.module)?;
            fx.ret = Some(match t {
                Ty::Promise(inner) if f.is_async => *inner,
                t => t,
            });
        }
        if let Some(ps) = &params
            && !matches!(
                slot,
                Some(Slot::Component { .. } | Slot::Email { .. } | Slot::AppPage { .. } | Slot::AppMetadata { .. })
            )
            && ps.len()
                < f.params
                    .iter()
                    .filter(|p| !p.optional && p.default.is_none() && !p.rest)
                    .count()
        {
            return err(
                f.span,
                format!(
                    "this function takes {} parameters, but SpacePress calls it with {}",
                    f.params.len(),
                    ps.len()
                ),
            );
        }
        // Recursive calls need the signature before the body is compiled.
        if fx.ret.is_some() || self.javascript_module(f.module) {
            let fallback = Ty::Dynamic;
            let ret = fx.ret.as_ref().unwrap_or(&fallback);
            let ret = if let Some(predicate) = &predicate {
                predicate.clone()
            } else if f.is_async {
                Ty::Promise(Box::new(ret.clone()))
            } else {
                ret.clone()
            };
            self.helper_types.insert(
                closure_key(closure),
                Ty::Fn(callable_parameters(&f, &param_tys), Box::new(ret)),
            );
        }
        let saved = self.fx.replace(fx);
        // A function compiled while another is (a helper its caller needs first) is not inside
        // the caller's `<form>`.
        let saved_form = self.form_scope.take();
        // A function compiled while compiling a class (a method, the constructor, an initializer)
        // runs when the class is used: the class reaches it in the call graph.
        if self.current.starts_with("%class") {
            let class = self.current.clone();
            self.calls.entry(class).or_default().insert(name.to_string());
        }
        let caller = std::mem::replace(&mut self.current, name.to_string());
        if self.schema.app.is_some() {
            if self.javascript_module(f.module) {
                self.route_opaque("JavaScript module");
            } else if literal_markup(
                &f,
                matches!(slot, Some(Slot::AppPage { file }) if file.ends_with("/layout.tsx")),
            ) {
                self.route_effects.literal_markup.insert(name.to_string());
            }
        }
        if matches!(slot, Some(Slot::AppPage { .. }))
            && let Some((call, fields)) = projection::list_fields(&f)
        {
            self.route_columns.insert(call, fields);
        }
        let result = self.compile_function_body(&f, name, &param_tys, slot);
        self.form_scope = saved_form;
        self.current = caller;
        let fx = std::mem::replace(&mut self.fx, saved).expect("function context");
        let (params_php, body, mut parameter_docs) = result?;
        if !parameter_docs.is_empty() && !fx.throws.is_empty() {
            parameter_docs.push_str(" *\n");
        }
        for exception in &fx.throws {
            let _ = writeln!(
                parameter_docs,
                " * @throws {exception} When the source callback throws."
            );
        }
        let ret_ty = predicate.unwrap_or_else(|| {
            fx.ret
                .clone()
                .unwrap_or_else(|| strip_fresh_obj(&Ty::union(fx.returns.clone())))
        });
        let source = crate::diag::position(f.span, &self.ev_program().root)
            .filter(|(file, _, _)| !std::path::Path::new(file).is_absolute())
            .map(|(file, line, _)| format!(" at `{file}:{line}`"))
            .unwrap_or_default();
        let language = if self.javascript_module(f.module) {
            "JavaScript"
        } else {
            "TypeScript"
        };
        let summary = format!("Execute the compiled {language} callback{source}.");
        let docs = php_function_doc(&summary, &parameter_docs, &php_doc_type(&ret_ty, fx.access.is_some()));
        self.helper_types.insert(
            closure_key(closure),
            Ty::Fn(
                callable_parameters(&f, &param_tys),
                Box::new(if f.is_async {
                    Ty::Promise(Box::new(ret_ty))
                } else {
                    ret_ty
                }),
            ),
        );
        if self.suspends(&f) {
            if f.is_async {
                self.uses_jobs = true;
                self.job_functions.insert(name.to_string());
            }
            let body_name = self.unique_name(&format!("{name}__body"));
            let wrapper = self.suspending_wrapper(&f, &format!("\\SpacePressApp\\{body_name}"));
            let body_docs = php_function_doc(
                &summary,
                &parameter_docs,
                if f.is_generator { "\\Generator" } else { "mixed" },
            );
            let wrapper_docs = php_function_doc(
                "Start the compiled asynchronous or generator callback.",
                " * @param mixed ...$args Arguments forwarded to the callback.\n",
                match (f.is_async, f.is_generator) {
                    (true, true) => "\\SpacePress\\JsAsyncGenerator",
                    (false, true) => "\\SpacePress\\JsGenerator",
                    _ => "\\SpacePress\\JsPromise",
                },
            );
            let _ = writeln!(
                self.output,
                "{body_docs}function {body_name}({params_php}) {{\n{body}}}\n\n{wrapper_docs}function {name}(mixed ...$args) {{\n\treturn {wrapper};\n}}\n"
            );
        } else {
            let _ = writeln!(self.output, "{docs}function {name}({params_php}) {{\n{body}}}\n");
        }
        Ok(())
    }

    fn function_predicate(&mut self, f: &Func, params: &[Ty]) -> Result<Option<Ty>> {
        let Some(TyAnn::Predicate(name, target, span)) = &f.ret else {
            return Ok(None);
        };
        if f.is_async {
            return err(*span, "type predicates must be synchronous");
        }
        let Some(index) = f
            .params
            .iter()
            .position(|p| matches!(&p.pat, Pat::Id(n, _) if n == name))
        else {
            return err(*span, "a type predicate must name one plain function parameter");
        };
        if f.params[index].rest {
            return err(*span, "a type predicate cannot refine a rest parameter");
        }
        let target = self.resolve_annotation_root(target, f.module)?;
        let parameter = &f.params[index];
        let declared = if let Some(annotation) = &parameter.ann {
            let declared = self.resolve_annotation_root(annotation, f.module)?;
            if parameter.optional || parameter.default.is_some() {
                Ty::union([declared, Ty::Undefined])
            } else {
                declared
            }
        } else {
            params[index].clone()
        };
        if !annotations::structural_extends(&target, &declared) {
            return err(
                *span,
                format!(
                    "predicate target {} must be assignable to parameter {}",
                    target.describe(),
                    declared.describe()
                ),
            );
        }
        Ok(Some(Ty::Predicate(index, Box::new(annotations::runtime_type(target)))))
    }

    fn compile_function_body(
        &mut self,
        f: &Func,
        _name: &str,
        param_tys: &[Ty],
        slot: Option<&Slot>,
    ) -> Result<(String, String, String)> {
        let arguments = self.javascript_arguments(f, 1)?;
        let language = if self.javascript_module(f.module) {
            "JavaScript"
        } else {
            "TypeScript"
        };
        let mut params_php = Vec::new();
        let mut parameter_docs = Vec::new();
        let mut prologue = String::new();
        for (i, p) in f.params.iter().enumerate() {
            let t = param_tys[i].clone();
            if p.rest {
                let Pat::Id(name, _) = &p.pat else {
                    return err(p.span, "rest parameters need a plain name");
                };
                let local_type = if self.javascript_module(f.module) {
                    Ty::Dynamic
                } else {
                    t
                };
                let php = self.declare_local(name, local_type, true, p.pat.span());
                let rest = self.tmp_var();
                params_php.push(format!("...{rest}"));
                parameter_docs.push((
                    "mixed".to_string(),
                    format!("...{rest}"),
                    format!("Remaining {language} arguments."),
                ));
                let _ = writeln!(prologue, "\t{php} = new \\SpacePress\\JsArray({rest});");
                continue;
            }
            match &p.pat {
                Pat::Id(_, _) => {
                    let php = self.declare_parameter(p, &t, &mut prologue, 1)?;
                    let default = if self.javascript_module(f.module) {
                        " = \\SpacePress\\JsUndefined::Value"
                    } else {
                        parameter_default_suffix(&f.params[i..], &param_tys[i..f.params.len()])
                    };
                    // A hidden receiver is whatever the call supplies, undefined for a detached
                    // call, so it takes no PHP type: reading through it throws as in JavaScript.
                    // Nor does a validator's value: it is the input it is there to check, and a
                    // `json<T>()` value can be any JSON, whatever T says.
                    let unchecked = i == 0 && (receives_this(f) || matches!(slot, Some(Slot::Validate { .. })));
                    let hint = if unchecked { "" } else { php_hint(&t) };
                    let Pat::Id(source_name, _) = &p.pat else {
                        unreachable!()
                    };
                    parameter_docs.push((
                        if hint.is_empty() { "mixed" } else { hint.trim() }.to_string(),
                        php.clone(),
                        format!("{language} parameter `{}`.", php_doc_text(source_name)),
                    ));
                    if p.default.is_none() && !self.effects.binding_reassigned(p.pat.span()) {
                        let native = match hint {
                            "\\SpacePress\\JsObject " if matches!(t, Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_)) => {
                                Some(NativeParameter::Object)
                            }
                            "string " => Some(NativeParameter::String),
                            _ => None,
                        };
                        self.fx()
                            .scopes
                            .last_mut()
                            .expect("scope")
                            .get_mut(source_name)
                            .expect("parameter")
                            .native_parameter = native;
                    }
                    params_php.push(format!("{hint}{php}{default}"));
                }
                pat => {
                    let tmp = self.tmp_var();
                    let hint = php_hint(&t);
                    parameter_docs.push((
                        if hint.is_empty() { "mixed" } else { hint.trim() }.to_string(),
                        tmp.clone(),
                        format!("Destructured {language} argument."),
                    ));
                    params_php.push(format!(
                        "{}{tmp}{}",
                        php_hint(&t),
                        parameter_default_suffix(&f.params[i..], &param_tys[i..f.params.len()])
                    ));
                    let (read, initialization) = self.initialize_parameter(p, &tmp, &t, 1)?;
                    prologue.push_str(&initialization);
                    self.bind_pattern_types(
                        pat,
                        &tmp,
                        BindingTypes {
                            read,
                            constraint: t.clone(),
                        },
                        true,
                        &mut prologue,
                        1,
                    )?;
                }
            }
        }
        let mut body = arguments + &self.javascript_prologue(f, 1)?;
        body.push_str(&prologue);
        body.push_str(&self.generator_prologue(f, 1));
        match &f.body {
            FnBody::Expr(e) => {
                body.push_str(&self.source_marker(e.span, 1));
                let v = self.return_value(e)?;
                self.note_return(&v.ty, e.span)?;
                let _ = writeln!(body, "\treturn {};", v.php);
            }
            FnBody::Block(stmts) if self.client.is_some() => {
                let rewritten = Self::client_server_body(stmts, &self.client.as_ref().expect("client").analysis);
                body.push_str(&self.block(&rewritten, 1)?);
                if self.note_fallthrough(&rewritten, f.span)? {
                    body.push_str("\treturn \\SpacePress\\JsUndefined::Value;\n");
                }
            }
            FnBody::Block(stmts) => {
                body.push_str(&self.block(stmts, 1)?);
                if self.note_fallthrough(stmts, f.span)? {
                    body.push_str("\treturn \\SpacePress\\JsUndefined::Value;\n");
                }
            }
        }
        let type_width = parameter_docs.iter().map(|(ty, _, _)| ty.len()).max().unwrap_or(0);
        let name_width = parameter_docs.iter().map(|(_, name, _)| name.len()).max().unwrap_or(0);
        let parameter_docs = parameter_docs
            .iter()
            .fold(String::new(), |mut docs, (ty, name, description)| {
                let _ = writeln!(docs, " * @param {ty:<type_width$} {name:<name_width$} {description}");
                docs
            });
        Ok((params_php.join(", "), body, parameter_docs))
    }

    fn note_return(&mut self, t: &Ty, span: Span) -> Result<()> {
        let (is_async, module) = {
            let fx = self.fx();
            (fx.is_async, fx.module)
        };
        let t = if is_async && !self.javascript_module(module) {
            self.unwrap_promise_checked(t, span)?
        } else {
            t.clone()
        };
        let fx = self.fx();
        if matches!(&fx.access, Some((_, op)) if op == "field") && !assignable(&t, &Ty::Bool) {
            return err_help(
                span,
                "field rules must return a boolean on every path",
                "return true or false, or throw an error",
            );
        }
        if let Some(r) = &fx.ret {
            if !assignable(&t, r) {
                let r = r.clone();
                return err(
                    span,
                    format!(
                        "this returns {}, but the function is declared to return {}",
                        t.describe(),
                        r.describe()
                    ),
                );
            }
        } else {
            fx.returns.push(t);
        }
        Ok(())
    }

    fn note_fallthrough(&mut self, stmts: &[Stmt], span: Span) -> Result<bool> {
        let fx = self.fx();
        let normal = block_completions(stmts, &fx.diverging, &fx.exhaustive_switches).contains(&Completion::Normal);
        if normal {
            self.note_return(&Ty::Undefined, span)?;
        }
        Ok(normal)
    }

    // ---- scopes -------------------------------------------------------------

    fn declare_local(&mut self, name: &str, ty: Ty, mutable: bool, binding: Span) -> String {
        let read_ty = self.effects.parameter_type(binding, &ty);
        let fx = self.fx();
        let php = if let Some(local) = fx.scopes.last().expect("scope").get(name)
            && local.binding == binding
        {
            local.php.clone()
        } else {
            let base = php_local_base(name);
            let mut candidate = base.clone();
            while !fx.php_names.insert(candidate.clone()) {
                fx.tmp += 1;
                candidate = format!("{base}_{}", fx.tmp);
            }
            format!("${candidate}")
        };
        fx.scopes.last_mut().expect("scope").insert(
            name.to_string(),
            Local {
                php: php.clone(),
                constraint: ty.clone(),
                ty: read_ty,
                mutable,
                binding,
                view: Vec::new(),
                native_parameter: None,
                initialized: true,
                self_closure: None,
            },
        );
        php
    }

    fn predeclare_lexical(&mut self, pat: &Pat, mutable: bool) {
        let mut bindings = Vec::new();
        pat.bindings(&mut bindings);
        for (name, binding) in bindings {
            if self
                .fx()
                .scopes
                .last()
                .expect("scope")
                .get(name)
                .is_some_and(|local| local.binding == binding)
            {
                continue;
            }
            self.declare_local(name, Ty::Unknown, mutable, binding);
            self.fx()
                .scopes
                .last_mut()
                .expect("scope")
                .get_mut(name)
                .expect("binding")
                .initialized = false;
        }
    }

    fn set_local_ty(&mut self, name: &str, ty: Ty) {
        for s in self.fx().scopes.iter_mut().rev() {
            if let Some(l) = s.get_mut(name) {
                l.ty = ty;
                return;
            }
        }
    }

    fn resolve(&mut self, name: &str, span: Span) -> Result<Resolved> {
        // Locals of the current function, then enclosing compiled functions (closures).
        let fx = self.fx.as_mut().expect("fn");
        for s in fx.scopes.iter().rev() {
            if let Some(l) = s.get(name) {
                require_initialized_local(name, l, span)?;
                return Ok(Resolved::Local(l.clone()));
            }
        }
        let mut functions = vec![fx.function];
        let mut outer = fx.outer.as_deref();
        let mut found = None;
        let mut by_reference = false;
        while let Some(o) = outer {
            if let Some(l) = o.scopes.iter().rev().find_map(|s| s.get(name)) {
                let mut l = l.clone();
                // A closure in its own binding's initializer: read through a PHP reference, since
                // the closure is created before the binding is assigned.
                if let (false, Some(ty)) = (l.initialized, l.self_closure.take()) {
                    if ty == Ty::Unknown {
                        return err_help(
                            span,
                            format!("`{name}` refers to itself before its type is known"),
                            format!(
                                "annotate every parameter and the return type, e.g. `const {name} = (n: number): number => ...`"
                            ),
                        );
                    }
                    l.ty = ty.clone();
                    l.constraint = ty;
                    l.initialized = true;
                    by_reference = true;
                }
                require_initialized_local(name, &l, span)?;
                found = Some(l);
                break;
            }
            functions.push(o.function);
            outer = o.outer.as_deref();
        }
        if let Some(mut l) = found {
            for function in functions.into_iter().rev() {
                l.ty = self
                    .effects
                    .capture_type(function, l.binding, &l.view, &l.ty, &l.constraint);
            }
            // Record the capture on every closure level between here and the owner.
            let fx = self.fx.as_mut().expect("fn");
            let var = l.php.trim_start_matches('$').to_string();
            let mut cur = Some(fx);
            while let Some(c) = cur {
                if c.scopes.iter().any(|s| s.values().any(|x| x.php == l.php)) {
                    break;
                }
                c.php_names.insert(var.clone());
                if let Some(caps) = &mut c.captures
                    && !caps.iter().any(|(n, _)| *n == var)
                {
                    caps.push((var.clone(), l.mutable || by_reference));
                }
                cur = c.outer.as_deref_mut();
            }
            return Ok(Resolved::Local(l));
        }
        if let Some((b, scope)) = fx.env.lookup_with_scope(name) {
            if !b.initialized {
                return err_help(
                    span,
                    format!("`{name}` isn't initialized"),
                    "initialize the lexical binding before reading or assigning it",
                );
            }
            let module = fx.module;
            if self.ev.program().modules[module].dynamic
                && let Some(cell) = module_binding_cell(name, &b, scope, module)
                && self.effects.module_binding_reassigned(&cell, name)
            {
                return Ok(Resolved::ModuleBinding(cell));
            }
            return Ok(Resolved::Value(b.value.clone(), b));
        }
        if let Some(g) = crate::eval::provided_global(name) {
            return Ok(Resolved::Global(g));
        }
        let mut d = Diag::new(span, format!("`{name}` isn't defined"));
        let names: Vec<String> = fx.scopes.iter().flat_map(|s| s.keys().cloned()).collect();
        if let Some(s) = suggest(name, names.iter().map(String::as_str)) {
            d = d.help(format!("did you mean `{s}`?"));
        }
        Err(d)
    }

    // ---- types --------------------------------------------------------------

    fn ev_program(&self) -> &crate::loader::Program {
        self.ev.program()
    }

    fn collection_from_query(&mut self, path: &[String], span: Span, module: usize) -> Result<String> {
        let scope = self.ev.module_scope(module).expect("module evaluated");
        let mut v = match scope.lookup(&path[0]) {
            Some(b) => b.value,
            None => return err(span, format!("`{}` isn't defined", path[0])),
        };
        for p in &path[1..] {
            v = match &v {
                Value::Object(o) => o.borrow().get(p).cloned().unwrap_or(Value::Undef),
                _ => Value::Undef,
            };
        }
        match v {
            Value::Collection(c) => self.table_of(&c, span),
            other => err(
                span,
                format!("`typeof {}` is {}, not a collection", path.join("."), other.describe()),
            ),
        }
    }

    fn table_of(&self, c: &Rc<CollectionVal>, span: Span) -> Result<String> {
        if self.collections.iter().any(|x| Rc::ptr_eq(x, c)) {
            Ok(c.table().to_string())
        } else {
            err(span, format!("collection \"{}\" is not registered", c.table()))
        }
    }

    // ---- statements -----------------------------------------------------------

    fn block(&mut self, stmts: &[Stmt], indent: usize) -> Result<String> {
        self.fx().scopes.push(HashMap::new());
        let r = self.stmts(stmts, indent);
        self.fx().scopes.pop();
        r
    }

    fn stmts(&mut self, stmts: &[Stmt], indent: usize) -> Result<String> {
        let mut out = String::new();
        for stmt in stmts {
            if let Stmt::Decl { kind, pat, .. } = stmt
                && *kind != DeclKind::Var
            {
                self.predeclare_lexical(pat, *kind == DeclKind::Let);
            }
        }
        // Local function declarations are hoisted: compile them first. A declared signature (or
        // an imported-JavaScript function) types the binding before its body compiles, so the
        // body may call itself; PHP sees the binding by reference, so the call finds the closure.
        for s in stmts {
            if let Stmt::Func(f) = s {
                let name = f.name.clone().expect("named");
                let context = self
                    .named_callback
                    .take_if(|(span, _)| *span == f.span)
                    .map(|(_, params)| params);
                let signature = self.declared_signature(f)?;
                let recursive = signature.is_some();
                let php = self.declare_local(&name, signature.unwrap_or(Ty::Unknown), recursive, f.span);
                let c = match &context {
                    Some(params) => self.closure_with_types(f, Some(params))?,
                    None => self.closure_expr(f)?,
                };
                self.set_local_ty(&name, c.ty.clone());
                let _ = writeln!(out, "{}{php} = {};", pad(indent), c.php);
            }
        }
        let mut terminated = false;
        for s in stmts {
            if terminated {
                return err(stmt_span(s), "this code can never run");
            }
            out.push_str(&self.stmt(s, indent)?);
            terminated = matches!(
                s,
                Stmt::Return(..) | Stmt::Throw(_) | Stmt::Break(..) | Stmt::Continue(..)
            );
        }
        Ok(out)
    }

    fn conditional_stmts(&mut self, stmts: &[Stmt], indent: usize) -> Result<String> {
        self.fx().conditional_depth += 1;
        let result = self.stmts(stmts, indent);
        self.fx().conditional_depth -= 1;
        result
    }

    fn stmt(&mut self, s: &Stmt, indent: usize) -> Result<String> {
        let p = pad(indent);
        let mut out = self.source_marker(stmt_span(s), indent);
        // Labels written directly on this statement (only a loop or switch receives them).
        let labels = std::mem::take(&mut self.fx().pending_labels);
        match s {
            Stmt::Decl {
                kind,
                pat,
                ann,
                init,
                span,
            } => {
                if *kind == DeclKind::Var {
                    if let Some(init) = init {
                        let value = self.expr(init)?;
                        let value = self.finish_value(value, init.span)?;
                        let Pat::Id(name, _) = pat else {
                            return err(*span, "destructured var declarations aren't supported yet");
                        };
                        let Resolved::Local(local) = self.resolve(name, *span)? else {
                            return err(*span, "var binding wasn't hoisted");
                        };
                        if let Some(ann) = ann {
                            let declared = self.resolve_runtime_ann(ann, self.fx.as_ref().expect("fn").module)?;
                            if !assignable(&value.ty, &declared) {
                                return err(*span, "var initializer doesn't fit its annotation");
                            }
                        }
                        let _ = writeln!(out, "{p}{} = {};", local.php, value.php);
                        if local.constraint != Ty::Dynamic {
                            let value_ty = widen_fresh_literals(&value.ty);
                            let ty = if self.fx().conditional_depth > 0 {
                                Ty::union([local.ty.clone(), value_ty.clone()])
                            } else {
                                value_ty.clone()
                            };
                            for scope in self.fx().scopes.iter_mut().rev() {
                                if let Some(local) = scope.get_mut(name) {
                                    if local.constraint == Ty::Unknown {
                                        local.constraint = value_ty.clone();
                                    }
                                    local.ty = ty;
                                    break;
                                }
                            }
                        }
                    }
                    return Ok(out);
                }
                self.predeclare_lexical(pat, *kind == DeclKind::Let);
                let javascript = self.javascript_module(self.fx.as_ref().expect("fn").module);
                let declared = match ann {
                    Some(a) => {
                        let module = self.fx().module;
                        Some(self.resolve_runtime_ann(a, module)?)
                    }
                    None => None,
                };
                if let (Pat::Id(name, binding), Some(f)) = (pat, init.as_ref().and_then(function_initializer)) {
                    // A self-reference reads the binding as it is when the closure runs. A `const`, or a
                    // typed `let` whose later assignments are held to the function's own type, still
                    // holds this function then. Any other `let` may hold something else: it reads as
                    // its declared type, or as a dynamic value in imported JavaScript.
                    let reassignable = *kind == DeclKind::Let;
                    let ty = match &declared {
                        Some(d @ Ty::Fn(..)) => d.clone(),
                        Some(d) if reassignable => d.clone(),
                        None if reassignable && javascript => Ty::Dynamic,
                        _ => self.declared_signature(f)?.unwrap_or(Ty::Unknown),
                    };
                    if let Some(local) = self.fx().scopes.last_mut().expect("scope").get_mut(name)
                        && local.binding == *binding
                    {
                        local.self_closure = Some(ty);
                    }
                }
                let value = match init {
                    Some(e) => {
                        let v = self.expr(e)?;
                        Some(self.finish_value(v, e.span)?)
                    }
                    None => None,
                };
                let ty = match (&declared, &value) {
                    (None, _) if javascript => Ty::Dynamic,
                    (Some(d), Some(v)) => {
                        if !assignable(&v.ty, d) {
                            let help = if matches!(d.non_null(), Ty::MapOf(..) | Ty::SetOf(_)) {
                                "Map and Set type arguments must match exactly, because both are mutable; copy into a new collection to widen"
                            } else {
                                "change the annotation or the value so their types agree"
                            };
                            return err_help(
                                *span,
                                format!("{} isn't assignable to {}", v.ty.describe(), d.describe()),
                                help,
                            );
                        }
                        d.clone()
                    }
                    (Some(d), None) => Ty::union([d.clone(), Ty::Undefined]),
                    (None, Some(v)) => inferred_binding_type(&v.ty, *kind == DeclKind::Let),
                    (None, None) => {
                        return err_help(
                            *span,
                            "this variable needs a type or a value",
                            "write `let x: number = 0`",
                        );
                    }
                };
                let mutable = *kind != DeclKind::Const;
                match pat {
                    Pat::Id(n, _) => {
                        let php = self.declare_local(n, ty, mutable, pat.span());
                        let v = value
                            .map(|v| v.php)
                            .unwrap_or_else(|| "\\SpacePress\\JsUndefined::Value".into());
                        self.fresh_binding(&php, pat.span(), &mut out, indent);
                        let _ = writeln!(out, "{p}{php} = {v};");
                    }
                    pat => {
                        let v = value.expect("destructuring needs a value");
                        let src = if v.place.is_some() || v.atomic && v.php.starts_with('$') {
                            v.php.clone()
                        } else {
                            let tmp = self.tmp_var();
                            let _ = writeln!(out, "{p}{tmp} = {};", v.php);
                            tmp
                        };
                        self.bind_pattern(pat, &src, &ty, mutable, &mut out, indent)?;
                    }
                }
            }
            Stmt::Func(_) => {} // hoisted in `stmts`
            Stmt::TypeAlias { .. } => {}
            Stmt::Expr(e) => {
                let is_assign = matches!(&e.kind, ExprKind::Assign { .. });
                let v = match &e.kind {
                    ExprKind::Assign { op, target, value } => self.assign(*op, target, value, e.span, true)?,
                    _ => self.expr(e)?,
                };
                if !is_assign
                    && matches!(v.ty, Ty::Promise(_))
                    && !self.javascript_module(self.fx.as_ref().expect("fn").module)
                {
                    return err_help(
                        e.span,
                        "this async call isn't awaited",
                        "add `await`, or handle the returned Promise",
                    );
                }
                self.apply_effects(e.span);
                let _ = writeln!(out, "{p}{};", v.php.replace('\n', &format!("\n{p}")));
            }
            Stmt::Return(e, span) => match e {
                Some(e) => {
                    let v = self.return_value(e)?;
                    self.note_return(&v.ty, *span)?;
                    let _ = writeln!(out, "{p}return {};", v.php);
                }
                None => {
                    self.note_return(&Ty::Undefined, *span)?;
                    let _ = writeln!(out, "{p}return \\SpacePress\\JsUndefined::Value;");
                }
            },
            Stmt::If(test, then, otherwise) => {
                let narrow = self.narrowing(test);
                let t = self.cond(test)?;
                let _ = writeln!(out, "{p}if ({t}) {{");
                self.fx().scopes.push(HashMap::new());
                self.apply_narrowing(&narrow, true);
                out.push_str(&self.conditional_stmts(then, indent + 1)?);
                self.fx().scopes.pop();
                // A last statement that never completes (`notFound()`, a `never` call) exits too.
                let then_exits = ends_with_exit(then)
                    || matches!(then.last(), Some(Stmt::Expr(e)) if self.fx().diverging.contains(&e.span));
                if let Some(o) = otherwise {
                    let _ = writeln!(out, "{p}}} else {{");
                    self.fx().scopes.push(HashMap::new());
                    self.apply_narrowing(&narrow, false);
                    out.push_str(&self.conditional_stmts(o, indent + 1)?);
                    self.fx().scopes.pop();
                }
                let _ = writeln!(out, "{p}}}");
                // `if (!x) return;` narrows `x` for the rest of the block.
                if then_exits && otherwise.is_none() {
                    self.apply_narrowing(&narrow, false);
                }
            }
            Stmt::Block(b) => {
                let inner = self.block(b, indent)?;
                out.push_str(&inner);
            }
            Stmt::For {
                init,
                test,
                update,
                body,
                span,
            } => {
                self.fx().scopes.push(HashMap::new());
                if let Some(init) = init {
                    if let Stmt::Decl { kind, pat, .. } = init.as_ref()
                        && *kind != DeclKind::Var
                    {
                        self.predeclare_lexical(pat, *kind == DeclKind::Let);
                    }
                    out.push_str(&self.stmt(init, indent)?);
                }
                self.invalidate_loop(*span);
                let test_php = match test {
                    Some(t) => self.cond(t)?,
                    None => String::new(),
                };
                let update_php = match update {
                    Some(u) => self.expr(u)?.php,
                    None => String::new(),
                };
                // `for (let i ...)`: JS gives each iteration its own `i`, and a closure keeps the one
                // it saw. A fresh cell before each update keeps earlier closures on their binding,
                // including across `continue`; copying a handle preserves the object identity.
                let fresh: Vec<String> = match init.as_deref() {
                    Some(Stmt::Decl {
                        kind: DeclKind::Let,
                        pat,
                        ..
                    }) => {
                        // Every binding the declaration introduces (`let { i } = ...` too).
                        let mut bindings = Vec::new();
                        pat.bindings(&mut bindings);
                        let captured: Vec<Span> = bindings
                            .into_iter()
                            .map(|(_, span)| span)
                            .filter(|span| self.effects.captured(*span))
                            .collect();
                        let scope = self.fx().scopes.last().cloned().unwrap_or_default();
                        let mut locals: Vec<&Local> =
                            scope.values().filter(|l| captured.contains(&l.binding)).collect();
                        locals.sort_by(|a, b| a.php.cmp(&b.php));
                        locals
                            .into_iter()
                            .map(|l| format!("{php} = &\\SpacePress\\Js::cell({php})", php = l.php))
                            .collect()
                    }
                    _ => Vec::new(),
                };
                // JS also copies the initializer's bindings into the first iteration's: a closure
                // made in the initializer keeps the initializer's binding.
                for cell in &fresh {
                    let _ = writeln!(out, "{p}{cell};");
                }
                let update_php = fresh
                    .into_iter()
                    .chain((!update_php.is_empty()).then_some(update_php))
                    .collect::<Vec<_>>()
                    .join(", ");
                let _ = writeln!(out, "{p}for (; {test_php}; {update_php}) {{");
                out.push_str(&self.loop_body(body, indent + 1, labels.clone())?);
                let _ = writeln!(out, "{p}}}");
                self.fx().scopes.pop();
            }
            Stmt::ForOf {
                is_await,
                kind,
                pat,
                iter,
                body,
                span,
            } => {
                let module = self.fx().module;
                // Authored TypeScript has no job queue, so `for await` is accepted only where the
                // blocking model is exact: a sync iterable (array, tuple, string) whose elements are
                // SpacePress's own promises or plain values. Each element is then already settled, and
                // awaiting it yields its value. Async iterables, generators and values from imported
                // JavaScript go through the job queue, which only imported JavaScript has.
                let typed_await = *is_await && !self.javascript_module(module);
                if *is_await && !self.fx().is_async {
                    return err_help(
                        *span,
                        "`for await` only works in async functions",
                        "mark the function `async`",
                    );
                }
                self.fx().scopes.push(HashMap::new());
                if *kind != DeclKind::Var {
                    self.predeclare_lexical(pat, *kind == DeclKind::Let);
                }
                // `for await (const v of [a(), b()])` awaits each element as the loop reaches it, after
                // the previous iterations' bodies ran. The blocking model would settle every call
                // before the loop starts, so a promise in the literal is refused with the exact form.
                if typed_await && let ExprKind::Array(items) = &iter.kind {
                    for item in items {
                        let ArrEl::Item(e) = item else { continue };
                        let saved = self.fx().tmp;
                        let ty = self.expr(e).map(|v| v.ty);
                        self.fx().tmp = saved;
                        if matches!(ty, Ok(Ty::Promise(_))) {
                            return err_help(
                                e.span,
                                "`for await` over a promise written in an array literal isn't supported",
                                "await each call where it is written: `for (const v of [await a(), await b()])`",
                            );
                        }
                    }
                }
                let it = self.expr(iter)?;
                let it = self.finish_value(it, iter.span)?;
                let (el, src) = match &it.ty.non_null() {
                    Ty::Dynamic => (Ty::Dynamic, format!("\\SpacePress\\Js::dynamicIterator({})", it.php)),
                    Ty::Array(t) | Ty::NonEmptyArray(t) => ((**t).clone(), it.php.clone()),
                    Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => (Ty::union(ts.clone()), it.php.clone()),
                    t if t.is_str() => (Ty::Str, format!("\\SpacePress\\Js::from({})", it.php)),
                    t @ (Ty::MapOf(..) | Ty::SetOf(_) | Ty::Iter(_) | Ty::UrlParams) => (
                        self.iterable_element(t).expect("collection element"),
                        format!("\\SpacePress\\Js::iter({})", it.php),
                    ),
                    other => return err(iter.span, format!("can't loop over {}", other.describe())),
                };
                if it.ty.is_nullable() {
                    return err_help(
                        iter.span,
                        format!("this might be null ({})", it.ty.describe()),
                        "check it first, or use `?? []`",
                    );
                }
                if typed_await {
                    let settled = awaited_element(&el);
                    // A class instance may be a thenable through a `then` method; `for await` would
                    // adopt it, which only the job queue can do.
                    if el.non_null().all(|t| matches!(t, Ty::Instance(..) | Ty::Class(_))) && !el.is_nullable() {
                        return err_help(
                            iter.span,
                            "`for await` over class instances isn't supported in authored TypeScript",
                            "use `for (const v of items)`; `for await` would adopt an instance with a `then` method as a promise",
                        );
                    }
                    if it.ty == Ty::Dynamic || settled.is_none() {
                        return err_help(
                            *span,
                            "`for await` only works in imported JavaScript",
                            "await each value inside a `for ... of` loop",
                        );
                    }
                }
                let raw_el = el;
                // Each `for await` value is awaited, so its type is the awaited one.
                let el = if typed_await {
                    widen_fresh_literals(&awaited_element(&raw_el).expect("checked above"))
                } else if *is_await {
                    Ty::Dynamic
                } else {
                    widen_fresh_literals(&raw_el)
                };
                let await_elements = typed_await && needs_element_await(&raw_el);
                let mutable = *kind != DeclKind::Const;
                let source = self.tmp_var();
                let index = self.tmp_var();
                let value = self.tmp_var();
                // Checked JavaScript iterates by protocol and closes the iterator on any early exit.
                let protocol = (it.ty == Ty::Dynamic || *is_await) && self.javascript_module(module);
                if protocol {
                    let open = if *is_await { "openAsync" } else { "open" };
                    if *is_await {
                        self.mark_uses_jobs();
                    }
                    let _ = writeln!(
                        out,
                        "{p}{source} = \\SpacePress\\JsIter::{open}({});\n{p}try {{\n{p}while ({source}->step()) {{",
                        it.php
                    );
                    let _ = writeln!(out, "{}{value} = {source}->value;", pad(indent + 1));
                } else if it.ty == Ty::Dynamic
                    || matches!(it.ty, Ty::MapOf(..) | Ty::SetOf(_) | Ty::Iter(_) | Ty::UrlParams)
                {
                    let _ = writeln!(out, "{p}{source} = {src};\n{p}foreach ({source} as {value}) {{");
                } else {
                    let inner = pad(indent + 1);
                    let _ = writeln!(out, "{p}{source} = {src};\n{p}for ({index} = 0; ; {index}++) {{");
                    // JavaScript array iterators read the current length on every step.
                    let _ = writeln!(
                        out,
                        "{inner}if ({index} >= \\count({source}->a)) {{\n{inner}\tbreak;\n{inner}}}"
                    );
                    let _ = writeln!(out, "{inner}{value} = {source}->a[{index}];");
                }
                if await_elements {
                    self.mark_uses_jobs();
                    let site = php_str(&crate::diag::site(*span));
                    let _ = writeln!(
                        out,
                        "{}{value} = \\SpacePress\\JsJobs::await({value}, {site});",
                        pad(indent + 1)
                    );
                }
                let mut previous = None;
                if *kind == DeclKind::Var {
                    let Pat::Id(name, _) = pat else {
                        return err(*span, "destructured var loops aren't supported yet");
                    };
                    let Resolved::Local(local) = self.resolve(name, *span)? else {
                        return err(*span, "var loop binding wasn't hoisted");
                    };
                    previous = Some((name.clone(), local.ty.clone()));
                    let _ = writeln!(out, "{}{} = {value};", pad(indent + 1), local.php);
                    self.set_var_iteration_type(name, &el, *span)?;
                } else {
                    self.bind_pattern(pat, &value, &el, mutable, &mut out, indent + 1)?;
                }
                self.invalidate_loop(*span);
                out.push_str(&self.loop_body(body, indent + 1, labels.clone())?);
                let _ = writeln!(out, "{p}}}");
                if protocol {
                    // A throw closes quietly; break/return/normal completion close and may throw.
                    let _ = writeln!(
                        out,
                        "{p}}} catch (\\Throwable {value}) {{\n{p}\t{source}->abrupt();\n{p}\tthrow {value};\n{p}}} finally {{\n{p}\t{source}->close();\n{p}}}"
                    );
                }
                self.fx().scopes.pop();
                if let Some((name, before)) = previous
                    && let Resolved::Local(local) = self.resolve(&name, *span)?
                {
                    self.set_local_ty(&name, Ty::union([before, local.ty]));
                }
            }
            Stmt::ForIn {
                kind,
                target,
                iter,
                body,
                span,
            } => {
                self.fx().scopes.push(HashMap::new());
                if let Some(kind) = kind.filter(|kind| *kind != DeclKind::Var) {
                    let ExprKind::Ident(name) = &target.kind else {
                        return err(*span, "for-in declarations need a plain name");
                    };
                    self.predeclare_lexical(&Pat::Id(name.clone(), target.span), kind == DeclKind::Let);
                }
                let value = self.expr(iter)?;
                let source = self.tmp_var();
                let index = self.tmp_var();
                let mut previous = None;
                let php = if let Some(kind) = kind {
                    let ExprKind::Ident(name) = &target.kind else {
                        return err(*span, "for-in declarations need a plain name");
                    };
                    if *kind == DeclKind::Var {
                        let Resolved::Local(local) = self.resolve(name, target.span)? else {
                            return err(*span, "var loop binding wasn't hoisted");
                        };
                        previous = Some((name.clone(), local.ty.clone()));
                        self.set_var_iteration_type(name, &Ty::Str, *span)?;
                        local.php
                    } else {
                        self.declare_local(name, Ty::Str, *kind == DeclKind::Let, target.span)
                    }
                } else {
                    let place = self.place(target)?;
                    if place.target.is_some() {
                        return err(*span, "for-in assignment targets must be a local name");
                    }
                    if !assignable(&Ty::Str, &place.constraint) {
                        return err(
                            *span,
                            format!("a for-in key is a string, not {}", place.constraint.describe()),
                        );
                    }
                    if let ExprKind::Ident(name) = &target.kind {
                        previous = Some((name.clone(), place.read.ty.clone()));
                    }
                    place.read.php
                };
                let _ = writeln!(
                    out,
                    "{p}{source} = \\SpacePress\\Js::dynamicForIn({});\n{p}foreach ({source} as {index}) {{",
                    value.php
                );
                if matches!(kind, Some(DeclKind::Let | DeclKind::Const)) {
                    self.fresh_binding(&php, target.span, &mut out, indent + 1);
                }
                let _ = writeln!(out, "{}{php} = {index};", pad(indent + 1));
                self.invalidate_loop(*span);
                if let Some((name, _)) = &previous
                    && let Resolved::Local(local) = self.resolve(name, *span)?
                {
                    self.set_local_ty(
                        name,
                        if local.constraint == Ty::Dynamic {
                            Ty::Dynamic
                        } else {
                            Ty::Str
                        },
                    );
                }
                out.push_str(&self.loop_body(body, indent + 1, labels.clone())?);
                let _ = writeln!(out, "{p}}}");
                self.fx().scopes.pop();
                if let Some((name, before)) = previous
                    && let Resolved::Local(local) = self.resolve(&name, *span)?
                {
                    self.set_local_ty(&name, Ty::union([before, local.ty]));
                }
            }
            Stmt::While(test, body) => {
                self.invalidate_loop(test.span);
                let t = self.cond(test)?;
                let _ = writeln!(out, "{p}while ({t}) {{");
                out.push_str(&self.loop_body(body, indent + 1, labels.clone())?);
                let _ = writeln!(out, "{p}}}");
            }
            Stmt::Break(label, span) => {
                let level = self.jump_level(label.as_deref(), false, *span)?;
                let _ = writeln!(
                    out,
                    "{p}break{};",
                    if level == 1 { String::new() } else { format!(" {level}") }
                );
            }
            Stmt::Continue(label, span) => {
                let level = self.jump_level(label.as_deref(), true, *span)?;
                let _ = writeln!(
                    out,
                    "{p}continue{};",
                    if level == 1 { String::new() } else { format!(" {level}") }
                );
            }
            Stmt::DoWhile(body, test) => {
                self.invalidate_loop(test.span);
                let _ = writeln!(out, "{p}do {{");
                out.push_str(&self.loop_body(body, indent + 1, labels)?);
                let t = self.cond(test)?;
                let _ = writeln!(out, "{p}}} while ({t});");
            }
            Stmt::Labeled(label, body, _) => {
                let mut labels = labels;
                labels.push(label.clone());
                let mut body = &**body;
                while let Stmt::Labeled(label, inner, _) = body {
                    labels.push(label.clone());
                    body = inner;
                }
                if matches!(
                    body,
                    Stmt::While(..)
                        | Stmt::DoWhile(..)
                        | Stmt::For { .. }
                        | Stmt::ForOf { .. }
                        | Stmt::ForIn { .. }
                        | Stmt::Switch { .. }
                ) {
                    self.fx().pending_labels = labels;
                    out.push_str(&self.stmt(body, indent)?);
                } else {
                    // A labeled block is left by `break label`: PHP gets a one-pass loop to break.
                    self.fx().jumps.push(JumpTarget {
                        kind: JumpKind::Block,
                        labels,
                    });
                    let _ = writeln!(out, "{p}do {{");
                    self.fx().conditional_depth += 1;
                    let inner = self.stmts(std::slice::from_ref(body), indent + 1);
                    self.fx().conditional_depth -= 1;
                    self.fx().jumps.pop();
                    out.push_str(&inner?);
                    let _ = writeln!(out, "{p}}} while (false);");
                }
            }
            Stmt::Throw(e) => {
                let (v, json_arguments) = self.throw_value(e)?;
                if json_arguments {
                    let _ = writeln!(
                        out,
                        "{p}// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- HttpError arguments become JSON problem data; escape at the output sink."
                    );
                }
                let _ = writeln!(out, "{p}throw {v};");
                if json_arguments {
                    let _ = writeln!(
                        out,
                        "{p}// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped"
                    );
                }
            }
            Stmt::Try {
                block,
                param,
                handler,
                finalizer,
            } => {
                let _ = writeln!(out, "{p}try {{");
                self.fx().conditional_depth += 1;
                let inner = self.block(block, indent + 1);
                self.fx().conditional_depth -= 1;
                out.push_str(&inner?);
                if let Some(h) = handler {
                    self.fx().scopes.push(HashMap::new());
                    // JavaScript binds the thrown value itself; JsThrow carries non-JsError values.
                    let module = self.fx().module;
                    let javascript = self.javascript_module(module);
                    let caught = self.tmp_var();
                    // Database and validation errors propagate: they must roll back the request.
                    let _ = writeln!(out, "{p}}} catch (\\SpacePress\\JsError {caught}) {{");
                    if let Some((n, span)) = param {
                        let var =
                            self.declare_local(n, if javascript { Ty::Dynamic } else { Ty::Error }, javascript, *span);
                        // Typed catch bindings are Errors: Error subclass instances pass, other values are refused.
                        let unwrap = if javascript { "thrownValue" } else { "caughtError" };
                        let _ = writeln!(out, "{p}\t{var} = \\SpacePress\\Js::{unwrap}({caught});");
                    }
                    out.push_str(&self.conditional_stmts(h, indent + 1)?);
                    self.fx().scopes.pop();
                }
                if let Some(f) = finalizer {
                    let _ = writeln!(out, "{p}}} finally {{");
                    out.push_str(&self.block(f, indent + 1)?);
                }
                let _ = writeln!(out, "{p}}}");
            }
            Stmt::Switch { disc, cases, span } => {
                let d = self.expr(disc)?;
                let d = self.finish_value(d, disc.span)?;
                if !(d.ty == Ty::Dynamic || d.ty.is_num() || d.ty.non_null().is_str() || d.ty.non_null().is_bool()) {
                    return err(
                        *span,
                        format!(
                            "`switch` works on numbers, strings, and booleans, not {}",
                            d.ty.describe()
                        ),
                    );
                }
                // PHP `switch` compares loosely; compile to strict comparisons.
                let mut case_types = Vec::new();
                let tmp = self.tmp_var();
                let _ = writeln!(out, "{p}{tmp} = {};", d.php);
                let _ = writeln!(out, "{p}switch (true) {{");
                for (test, body) in cases {
                    match test {
                        Some(t) => {
                            let tv = self.expr(t)?;
                            let cmp = self.strict_eq(&Out::atom(tmp.clone(), d.ty.clone()), &tv);
                            case_types.push(tv.ty);
                            let _ = writeln!(out, "{p}\tcase {cmp}:");
                        }
                        None => {
                            let _ = writeln!(out, "{p}\tdefault:");
                        }
                    }
                    self.fx().jumps.push(JumpTarget {
                        kind: JumpKind::Switch,
                        labels: labels.clone(),
                    });
                    self.fx().conditional_depth += 1;
                    let inner = self.block(body, indent + 2);
                    self.fx().conditional_depth -= 1;
                    self.fx().jumps.pop();
                    out.push_str(&inner?);
                }
                if switch_is_exhaustive(&d.ty, &case_types) {
                    self.fx().exhaustive_switches.insert(*span);
                }
                let _ = writeln!(out, "{p}}}");
            }
            Stmt::Import { span, .. } | Stmt::ExportNames { span, .. } | Stmt::ExportAll { span, .. } => {
                return err(*span, "imports belong at the top level of a module");
            }
            Stmt::ExportDefault(e) => return err(e.span, "`export default` belongs at the top level"),
            Stmt::Exported(inner) => return self.stmt(inner, indent),
        }
        Ok(out)
    }

    fn invalidate_loop(&mut self, span: Span) {
        for local in self
            .fx
            .as_mut()
            .expect("fn")
            .scopes
            .iter_mut()
            .flat_map(|scope| scope.values_mut())
        {
            local.ty = self
                .effects
                .invalidate_loop(span, local.binding, &local.view, &local.ty, &local.constraint);
        }
    }

    /// PHP's level for `break` / `continue` (optionally to a label): the number of enclosing
    /// loops, switches and labeled blocks up to and including the target.
    fn jump_level(&mut self, label: Option<&str>, is_continue: bool, span: Span) -> Result<usize> {
        let jumps = &self.fx().jumps;
        let target = jumps.iter().rposition(|target| match label {
            Some(label) => target.labels.iter().any(|l| l == label),
            None if is_continue => target.kind == JumpKind::Loop,
            None => target.kind != JumpKind::Block,
        });
        let Some(index) = target else {
            return err(span, "this jump has no enclosing target");
        };
        if is_continue && jumps[index].kind != JumpKind::Loop {
            return err(span, "`continue` must name a loop");
        }
        Ok(jumps.len() - index)
    }

    fn loop_body(&mut self, body: &[Stmt], indent: usize, labels: Vec<String>) -> Result<String> {
        self.fx().jumps.push(JumpTarget {
            kind: JumpKind::Loop,
            labels,
        });
        let saved_bindings = self.fx().loop_bindings.clone();
        let bindings: Vec<_> = self
            .fx()
            .scopes
            .iter()
            .flat_map(|scope| scope.values().map(|l| l.binding))
            .collect();
        self.fx().loop_bindings.extend(bindings);
        self.fx().conditional_depth += 1;
        let r = self.block(body, indent);
        self.fx().conditional_depth -= 1;
        self.fx().loop_bindings = saved_bindings;
        self.fx().jumps.pop();
        r
    }

    fn tmp_var(&mut self) -> String {
        let fx = self.fx();
        loop {
            fx.tmp += 1;
            let name = format!("__t{}", fx.tmp);
            if fx.php_names.insert(name.clone()) {
                return format!("${name}");
            }
        }
    }

    /// A `return` operand. In an access rule it must be a boolean or a filter literal (§1.6).
    fn return_value(&mut self, e: &Expr) -> Result<Out> {
        let Some((table, op)) = self.fx().access.clone() else {
            let v = self.expr(e)?;
            return self.finish_value(v, e.span);
        };
        match &e.kind {
            ExprKind::Cond(t, a, b) => {
                let narrow = self.narrowing(t);
                let tc = self.cond(t)?;
                self.fx().scopes.push(HashMap::new());
                self.apply_narrowing(&narrow, true);
                let av = self.return_value(a);
                self.fx().scopes.pop();
                let av = av?;
                self.fx().scopes.push(HashMap::new());
                self.apply_narrowing(&narrow, false);
                let bv = self.return_value(b);
                self.fx().scopes.pop();
                let bv = bv?;
                Ok(Out::new(
                    format!("{} ? {} : {}", paren(&tc), av.wrapped(), bv.wrapped()),
                    Ty::union([av.ty, bv.ty]),
                ))
            }
            ExprKind::Object(_) => match table {
                Some(t) if op != "create" => {
                    let php = self.filter(&t, e, true)?;
                    Ok(Out::atom(php, Ty::Map(Box::new(Ty::Unknown))))
                }
                Some(_) => err_help(
                    e.span,
                    "create rules return a boolean",
                    "a new row has nothing to filter; return true or false (check `ctx.data` if needed)",
                ),
                None => err_help(
                    e.span,
                    format!("{op} rules here return a boolean"),
                    "filters only apply to collection read, update, and delete rules",
                ),
            },
            _ => {
                let v = self.expr(e)?;
                let v = self.finish_value(v, e.span)?;
                if v.ty.is_bool() || v.ty == Ty::Never {
                    return Ok(v);
                }
                err_help(
                    e.span,
                    format!("access rules return true, false, or a filter, not {}", v.ty.describe()),
                    "write a filter inline (`{ status: \"published\" }`) or turn the value into a boolean",
                )
            }
        }
    }

    fn throw_value(&mut self, e: &Expr) -> Result<(String, bool)> {
        if let ExprKind::New { callee, args, .. } = &e.kind {
            let callee_v = match &callee.kind {
                ExprKind::Ident(n) => self.resolve(n, callee.span)?,
                _ => return err(callee.span, "throw `new Error(...)` or `new HttpError(...)`"),
            };
            match callee_v {
                Resolved::Global(g) if ERROR_CONSTRUCTORS.contains(&g) => {
                    self.fx().throws.insert("\\SpacePress\\JsError");
                    return self.error_constructor(g, args).map(|value| (value.php, false));
                }
                Resolved::Value(Value::Builtin(Builtin::HttpError), _) => {
                    let mut parts = Vec::new();
                    let mut json_arguments = false;
                    for (i, a) in args.iter().enumerate() {
                        let ArrEl::Item(a) = a else {
                            return err(e.span, "spread arguments aren't supported here");
                        };
                        let v = self.expr(a)?;
                        let want = if i == 0 { Ty::Num } else { Ty::Str };
                        if !assignable(&v.ty, &want) {
                            return err(
                                a.span,
                                format!(
                                    "HttpError argument {} must be a {}, not {}",
                                    i + 1,
                                    want.describe(),
                                    v.ty.describe()
                                ),
                            );
                        }
                        json_arguments |= !(literal_php(&v) || literal_position(a));
                        parts.push(if i == 0 {
                            format!("(int) {}", v.wrapped())
                        } else {
                            v.php
                        });
                    }
                    if !(3..=4).contains(&parts.len()) {
                        return err(e.span, "HttpError takes (status, code, message)");
                    }
                    self.fx().throws.insert("\\SpacePress\\HttpError");
                    return Ok((
                        format!("new \\SpacePress\\HttpError({})", parts.join(", ")),
                        json_arguments,
                    ));
                }
                _ => {}
            }
        }
        let v = self.expr(e)?;
        if v.ty == Ty::Error {
            self.fx().throws.insert("\\SpacePress\\JsError");
            return Ok((v.php, false));
        }
        let module = self.fx().module;
        if self.javascript_module(module) || self.error_instance(&v.ty) {
            let v = self.finish_value(v, e.span)?;
            self.fx().throws.insert("\\Throwable");
            return Ok((format!("\\SpacePress\\Js::throwable({})", v.php), false));
        }
        err_help(
            e.span,
            "only errors can be thrown",
            "throw `new Error(\"...\")` or `new HttpError(status, code, message)`",
        )
    }

    fn bind_pattern(
        &mut self,
        pat: &Pat,
        src: &str,
        ty: &Ty,
        mutable: bool,
        out: &mut String,
        indent: usize,
    ) -> Result<()> {
        self.bind_pattern_types(
            pat,
            src,
            BindingTypes {
                read: ty.clone(),
                constraint: ty.clone(),
            },
            mutable,
            out,
            indent,
        )
    }

    fn declare_binding(&mut self, name: &str, types: BindingTypes, mutable: bool, binding: Span) -> String {
        let php = self.declare_local(name, types.constraint, mutable, binding);
        let read = self.effects.parameter_type(binding, &types.read);
        self.fx()
            .scopes
            .last_mut()
            .expect("scope")
            .get_mut(name)
            .expect("binding")
            .ty = read;
        php
    }

    fn fresh_binding(&self, php: &str, binding: Span, out: &mut String, indent: usize) {
        if self.effects.captured(binding) {
            let _ = writeln!(out, "{}unset({php});", pad(indent));
        }
    }

    fn bind_pattern_types(
        &mut self,
        pat: &Pat,
        src: &str,
        types: BindingTypes,
        mutable: bool,
        out: &mut String,
        indent: usize,
    ) -> Result<()> {
        let p = pad(indent);
        let BindingTypes { read: ty, constraint } = types;
        match pat {
            Pat::Id(n, _) => {
                let php = self.declare_binding(n, BindingTypes { read: ty, constraint }, mutable, pat.span());
                self.fresh_binding(&php, pat.span(), out, indent);
                let _ = writeln!(out, "{p}{php} = {src};");
            }
            Pat::Default(inner, default) => {
                let d = self.expr(default)?;
                let types = BindingTypes {
                    read: default_binding_type(&ty, &d.ty, mutable),
                    constraint: default_binding_type(&constraint, &d.ty, mutable),
                };
                let tmp = self.tmp_var();
                let _ = writeln!(out, "{p}{tmp} = {src};");
                let _ = writeln!(out, "{p}if (\\SpacePress\\JsUndefined::Value === {tmp}) {{");
                let _ = writeln!(out, "{}{tmp} = {};", pad(indent + 1), d.php);
                let _ = writeln!(out, "{p}}}");
                self.bind_pattern_types(inner, &tmp, types, mutable, out, indent)?;
            }
            Pat::Obj { props, rest, span } => {
                let source = self.tmp_var();
                let _ = writeln!(out, "{p}{source} = \\SpacePress\\Js::requirePresent({src});");
                let src = &source;
                let t = ty.non_null();
                if ty.is_nullable() && ty != Ty::Dynamic {
                    return err(*span, format!("can't destructure {}: it might be null", ty.describe()));
                }
                // Imported JavaScript: any field may be read, and an absent one is undefined.
                if ty == Ty::Dynamic {
                    for (key, p2) in props {
                        let access = format!("\\SpacePress\\Js::dynamicGet({src}, {})", php_str(key));
                        let types = BindingTypes {
                            read: Ty::Dynamic,
                            constraint: Ty::Dynamic,
                        };
                        self.bind_pattern_types(p2, &access, types, mutable, out, indent)?;
                    }
                    if let Some((name, span)) = rest {
                        let keys: Vec<String> = props.iter().map(|(k, _)| php_str(k)).collect();
                        let types = BindingTypes {
                            read: Ty::Dynamic,
                            constraint: Ty::Dynamic,
                        };
                        let php = self.declare_binding(name, types, mutable, *span);
                        self.fresh_binding(&php, *span, out, indent);
                        let _ = writeln!(
                            out,
                            "{p}{php} = \\SpacePress\\Js::dynamicRest({src}, [{}]);",
                            keys.join(", ")
                        );
                    }
                    return Ok(());
                }
                for (key, p2) in props {
                    let Some((ft, optional)) = t.field(key) else {
                        let mut d = Diag::new(p2.span(), format!("{} has no field `{key}`", t.describe()));
                        if let Ty::Obj(f) | Ty::ObjLiteral(f) = &t
                            && let Some(s) = suggest(key, f.keys().map(String::as_str))
                        {
                            d = d.help(format!("did you mean `{s}`?"));
                        }
                        return Err(d);
                    };
                    let access = if t.all(|part| matches!(part, Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_))) {
                        stable_object_field(src, &php_str(key))
                    } else {
                        format!("\\SpacePress\\Js::dataGet({src}, {})", php_str(key))
                    };
                    let read = if optional || matches!(t, Ty::Map(_)) {
                        Ty::union([ft, Ty::Undefined])
                    } else {
                        ft
                    };
                    let original = constraint.non_null();
                    let (ct, optional) = original.field(key).expect("authored field");
                    let constraint = if optional || matches!(original, Ty::Map(_)) {
                        Ty::union([ct, Ty::Undefined])
                    } else {
                        ct
                    };
                    self.bind_pattern_types(p2, &access, BindingTypes { read, constraint }, mutable, out, indent)?;
                }
                if let Some((name, span)) = rest {
                    let keys: Vec<String> = props.iter().map(|(k, _)| php_str(k)).collect();
                    let omit = |ty: &Ty| match ty.non_null() {
                        Ty::Obj(f) | Ty::ObjLiteral(f) => Ty::Obj(
                            f.into_iter()
                                .filter(|(k, _)| !props.iter().any(|(pk, _)| pk == k))
                                .collect(),
                        ),
                        other => other,
                    };
                    let types = BindingTypes {
                        read: omit(&ty),
                        constraint: omit(&constraint),
                    };
                    let php = self.declare_binding(name, types, mutable, *span);
                    self.fresh_binding(&php, *span, out, indent);
                    let _ = writeln!(out, "{p}{php} = \\SpacePress\\Js::omit({src}, [{}]);", keys.join(", "));
                }
            }
            Pat::Arr { elems, rest, span } => {
                let source = self.tmp_var();
                // Imported JavaScript destructures through the iterator protocol: it takes exactly
                // the elements the pattern names (all of them for a rest), then closes the iterator.
                if ty == Ty::Dynamic {
                    let take = if rest.is_some() {
                        "null".to_string()
                    } else {
                        elems.len().to_string()
                    };
                    let _ = writeln!(out, "{p}{source} = \\SpacePress\\Js::destructure({src}, {take});");
                    for (i, e) in elems.iter().enumerate() {
                        if let Some(e) = e {
                            let access = format!("\\SpacePress\\Js::dynamicGet({source}, {i})");
                            let types = BindingTypes {
                                read: Ty::Dynamic,
                                constraint: Ty::Dynamic,
                            };
                            self.bind_pattern_types(e, &access, types, mutable, out, indent)?;
                        }
                    }
                    if let Some((name, span)) = rest {
                        let types = BindingTypes {
                            read: Ty::Dynamic,
                            constraint: Ty::Dynamic,
                        };
                        let php = self.declare_binding(name, types, mutable, *span);
                        self.fresh_binding(&php, *span, out, indent);
                        let _ = writeln!(out, "{p}{php} = \\SpacePress\\Js::arrSlice({source}, {});", elems.len());
                    }
                    return Ok(());
                }
                let _ = writeln!(out, "{p}{source} = {src};");
                let src = &source;
                if ty.is_nullable() {
                    return err(*span, format!("can't destructure {}: it might be null", ty.describe()));
                }
                let element = |ty: &Ty, i: usize| match ty.non_null() {
                    Ty::Array(t) | Ty::NonEmptyArray(t) => Some(Ty::union([*t, Ty::Undefined])),
                    Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => Some(ts.get(i).cloned().unwrap_or(Ty::Undefined)),
                    _ => None,
                };
                if element(&ty, 0).is_none() {
                    return err(*span, format!("can't destructure {} as an array", ty.describe()));
                }
                let done = self.tmp_var();
                let _ = writeln!(out, "{p}{done} = false;");
                let mut changed = false;
                let live_element = |ty: &Ty, i: usize, changed: bool| {
                    if changed && let Ty::Tuple(items) | Ty::ArrayLiteral(items) = ty.non_null() {
                        Some(Ty::union(items.into_iter().chain([Ty::Undefined])))
                    } else {
                        element(ty, i)
                    }
                };
                for (i, e) in elems.iter().enumerate() {
                    let _ = writeln!(out, "{p}{done} = {done} || {i} >= \\count({src}->a);");
                    if let Some(e) = e {
                        let access = format!(
                            "({done} ? \\SpacePress\\JsUndefined::Value : \\SpacePress\\Js::dynamicGet({src}, {i}))"
                        );
                        let types = BindingTypes {
                            read: live_element(&ty, i, changed).expect("array read"),
                            constraint: live_element(&constraint, i, changed).expect("authored array"),
                        };
                        self.bind_pattern_types(e, &access, types, mutable, out, indent)?;
                        changed |= pattern_default_effects(e);
                    }
                }
                if let Some((name, span)) = rest {
                    let tail = |ty: &Ty| match ty.non_null() {
                        Ty::Array(t) | Ty::NonEmptyArray(t) => Ty::Array(t),
                        Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => {
                            Ty::Array(Box::new(Ty::union(ts.into_iter().skip(if changed {
                                0
                            } else {
                                elems.len()
                            }))))
                        }
                        _ => unreachable!("array binding"),
                    };
                    let types = BindingTypes {
                        read: tail(&ty),
                        constraint: tail(&constraint),
                    };
                    let php = self.declare_binding(name, types, mutable, *span);
                    self.fresh_binding(&php, *span, out, indent);
                    let _ = writeln!(
                        out,
                        "{p}{php} = {done} ? new \\SpacePress\\JsArray() : \\SpacePress\\Js::arrSlice({src}, {});",
                        elems.len()
                    );
                }
            }
        }
        Ok(())
    }

    // ---- narrowing ------------------------------------------------------------

    /// `x`, `!x`, `x === null`, `x != null`, `x && ...` narrow `x` in branches.
    fn narrowing(&mut self, test: &Expr) -> Vec<Refinement> {
        let mut out = Vec::new();
        self.collect_narrowing(test, false, &mut out);
        out
    }

    fn collect_narrowing(&mut self, test: &Expr, negate: bool, out: &mut Vec<Refinement>) {
        match &test.kind {
            ExprKind::Call {
                callee,
                args,
                optional: false,
                ..
            } => {
                if let Ok(function) = self.expr(callee)
                    && let Ty::Fn(_, result) = function.ty
                    && let Ty::Predicate(index, target) = *result
                    && let Some(ArrEl::Item(argument)) = args.get(index)
                    && let Some((path, original)) = self.path_ty(argument)
                    // The guard tests the value its argument had when it was read. An argument that
                    // writes the path (`isStr(x, (x = null))`) runs after that read, so no fact holds.
                    && args.iter().all(|(ArrEl::Item(e) | ArrEl::Spread(e))| self.refinement_survives(e, &path))
                {
                    let refined = *target;
                    out.push(Refinement::branches(path, refined, original, negate));
                }
            }
            ExprKind::Ident(_) | ExprKind::Member { .. } | ExprKind::Chain(_) => {
                if let Some((n, t)) = self.path_ty(test) {
                    // A truthy value is neither nullish nor `false`.
                    let (yes, no) = (t.non_null().without_bool(false), t.clone());
                    out.push(Refinement::branches(n, yes, no, negate));
                }
            }
            ExprKind::Unary(UnOp::Not, inner) => self.collect_narrowing(inner, !negate, out),
            // `x instanceof C` narrows an unknown or caught value to C's instance type. Only the
            // true branch narrows: a failed check says nothing about other classes.
            ExprKind::Instanceof(value, class) => {
                if let ExprKind::Ident(name) = &class.kind
                    && let Ok(Resolved::Value(Value::Class(class), _)) = self.resolve(name, class.span)
                    && let Some((path, original)) = self.path_ty(value)
                    && matches!(original, Ty::Unknown | Ty::Error)
                    && let Ok(id) = self.ensure_class(&class)
                    && !self.classes[&id].javascript
                {
                    let instance = self.classes[&id].instance.clone();
                    out.push(Refinement::branches(path, instance, original, negate));
                }
            }
            // `"key" in x` keeps the object-union members that declare `key` (TypeScript's `in`
            // narrowing). A member with an open map or an optional `key` stays on both sides.
            ExprKind::In(key, object) => {
                if let ExprKind::Str(key) = &key.kind
                    && let Some((path, original)) = self.path_ty(object)
                    && original == Ty::Unknown
                {
                    // TypeScript narrows `unknown` to `object & Record<key, unknown>`; reads
                    // through it stay checked (`dataGet`), whatever object the value is.
                    let yes = Ty::Obj([(key.clone(), (Ty::Unknown, false))].into_iter().collect());
                    out.push(Refinement::branches(path, yes, Ty::Unknown, negate));
                } else if let ExprKind::Str(key) = &key.kind
                    && let Some((path, original)) = self.path_ty(object)
                    && let Ty::Union(items) = &original
                {
                    let declares = |item: &Ty| match item {
                        Ty::Obj(fields) | Ty::ObjLiteral(fields) => {
                            fields.get(key.as_str()).map(|(_, optional)| !optional)
                        }
                        Ty::Instance(_, fields) => match &**fields {
                            Ty::Obj(fields) | Ty::ObjLiteral(fields) => {
                                fields.get(key.as_str()).map(|(_, optional)| !optional)
                            }
                            _ => None,
                        },
                        _ => None,
                    };
                    let (mut hit, mut miss) = (Vec::new(), Vec::new());
                    for item in items {
                        match item {
                            Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Instance(..) => match declares(item) {
                                Some(true) => hit.push(item.clone()),
                                Some(false) => {
                                    hit.push(item.clone());
                                    miss.push(item.clone());
                                }
                                None => miss.push(item.clone()),
                            },
                            // A nullish operand throws before either branch (`"k" in x!`).
                            Ty::Null | Ty::Undefined | Ty::Void => {}
                            other => {
                                hit.push(other.clone());
                                miss.push(other.clone());
                            }
                        }
                    }
                    let (yes, no) = (Ty::union(hit), Ty::union(miss));
                    out.push(Refinement::branches(path, yes, no, negate));
                }
            }
            ExprKind::IsNullish(inner, negated) => {
                if let Some((n, t)) = self.path_ty(inner) {
                    // `x == null` retains each nullish member, including undefined.
                    let is_null_branch = *negated == negate;
                    let (yes, no) = if is_null_branch {
                        (t.nullish(), t.non_null())
                    } else {
                        (t.non_null(), t.nullish())
                    };
                    out.push(Refinement::branches(n, yes, no, false));
                }
            }
            ExprKind::Binary(op @ (BinOp::Eq | BinOp::Ne), l, r) => {
                let typed = match (&l.kind, &r.kind) {
                    (ExprKind::Unary(UnOp::TypeOf, value), ExprKind::Str(kind))
                    | (ExprKind::Str(kind), ExprKind::Unary(UnOp::TypeOf, value)) => Some((value, kind)),
                    _ => None,
                };
                if let Some((value, kind)) = typed
                    && let Some(target) = match kind.as_str() {
                        "number" => Some(Ty::Num),
                        "string" => Some(Ty::Str),
                        "boolean" => Some(Ty::Bool),
                        _ => None,
                    }
                    && let Some((path, original)) = self.path_ty(value)
                {
                    let hit = scalar_typeof_part(&original, &target, true);
                    let miss = scalar_typeof_part(&original, &target, false);
                    out.push(Refinement::branches(path, hit, miss, (*op == BinOp::Ne) != negate));
                    return;
                }
                // `item.layout === "hero"` picks that member of a blocks item union.
                let (member, lit) = match (&l.kind, &r.kind) {
                    (ExprKind::Member { obj, prop, .. }, ExprKind::Str(s)) if prop == "layout" => (Some(obj), s),
                    (ExprKind::Str(s), ExprKind::Member { obj, prop, .. }) if prop == "layout" => (Some(obj), s),
                    _ => (None, &String::new()),
                };
                if let Some(obj) = member
                    && let Some((n, t)) = self.path_ty(obj)
                    && let Ty::Union(items) = t.non_null()
                    && items.iter().any(|i| types::layout_of(i).is_some())
                {
                    let (hit, miss): (Vec<Ty>, Vec<Ty>) = items
                        .iter()
                        .cloned()
                        .partition(|i| types::layout_of(i) == Some(lit.as_str()));
                    let yes_is_hit = (*op == BinOp::Eq) != negate;
                    let (yes, no) = if yes_is_hit {
                        (Ty::union(hit), Ty::union(miss))
                    } else {
                        (Ty::union(miss), Ty::union(hit))
                    };
                    out.push(Refinement::branches(n, yes, no, false));
                    return;
                }
                // `r.status === "fulfilled"` narrows a discriminated object union on a string-literal field.
                let disc_member = match (&l.kind, &r.kind) {
                    (
                        ExprKind::Member {
                            obj,
                            prop,
                            optional: false,
                            ..
                        },
                        ExprKind::Str(s),
                    )
                    | (
                        ExprKind::Str(s),
                        ExprKind::Member {
                            obj,
                            prop,
                            optional: false,
                            ..
                        },
                    ) => Some((obj, prop.as_str(), s.as_str())),
                    _ => None,
                };
                if let Some((obj, prop, lit)) = disc_member
                    && let Some((n, t)) = self.path_ty(obj)
                    && let Ty::Union(items) = &t
                    && items.iter().any(|item| {
                        let fields = match item {
                            Ty::Obj(f) | Ty::ObjLiteral(f) => Some(f),
                            Ty::Instance(_, inner) => match &**inner {
                                Ty::Obj(f) | Ty::ObjLiteral(f) => Some(f),
                                _ => None,
                            },
                            _ => None,
                        };
                        fields.is_some_and(|f| {
                            f.get(prop)
                                .is_some_and(|(ft, opt)| !opt && matches!(ft, Ty::StrLit(_) | Ty::FreshStrLit(_)))
                        })
                    })
                {
                    let (mut hit, mut miss) = (Vec::new(), Vec::new());
                    for item in items {
                        let field = match item {
                            Ty::Obj(f) | Ty::ObjLiteral(f) => f.get(prop),
                            Ty::Instance(_, inner) => match &**inner {
                                Ty::Obj(f) | Ty::ObjLiteral(f) => f.get(prop),
                                _ => None,
                            },
                            Ty::Null | Ty::Undefined | Ty::Void => continue,
                            _ => {
                                hit.push(item.clone());
                                miss.push(item.clone());
                                continue;
                            }
                        };
                        match field {
                            Some((ft, false)) if matches!(ft, Ty::StrLit(_) | Ty::FreshStrLit(_)) => {
                                if ft.can_be_str_literal(lit) {
                                    hit.push(item.clone());
                                } else {
                                    miss.push(item.clone());
                                }
                            }
                            Some((ft, false)) => {
                                if ft.can_be_str_literal(lit) {
                                    hit.push(item.clone());
                                }
                                if ft.without_str(lit) != Ty::Never {
                                    miss.push(item.clone());
                                }
                            }
                            Some((ft, true)) => {
                                if ft.can_be_str_literal(lit) {
                                    hit.push(item.clone());
                                }
                                miss.push(item.clone());
                            }
                            None => miss.push(item.clone()),
                        }
                    }
                    let (yes, no) = (Ty::union(hit), Ty::union(miss));
                    out.push(Refinement::branches(n, yes, no, (*op == BinOp::Ne) != negate));
                    return;
                }
                // `user === false` and `user !== false` split a union on its boolean literal, as
                // WordPress's "or false" results need (`get_userdata`, `get_permalink`).
                let literal = match (&l.kind, &r.kind) {
                    (_, ExprKind::Bool(value)) => Some((l, *value)),
                    (ExprKind::Bool(value), _) => Some((r, *value)),
                    _ => None,
                };
                if let Some((subject, value)) = literal
                    && let Some((n, t)) = self.path_ty(subject)
                    && let Ty::Union(items) = &t
                    && items.iter().any(|item| item.bool_literal() == Some(value))
                {
                    let hit = Ty::union(items.iter().filter(|item| item.bool_literal() == Some(value)).cloned());
                    let miss = t.without_bool(value);
                    out.push(Refinement::branches(n, hit, miss, (*op == BinOp::Ne) != negate));
                    return;
                }
                // `x === "editor"` and `x !== "editor"` narrow a string, string-literal union, or
                // unknown value to the matched literal on one side and remove it on the other.
                let str_lit = match (&l.kind, &r.kind) {
                    (_, ExprKind::Str(value)) => Some((l, value.as_str())),
                    (ExprKind::Str(value), _) => Some((r, value.as_str())),
                    _ => None,
                };
                if let Some((subject, value)) = str_lit
                    && let Some((n, t)) = self.path_ty(subject)
                    && t.can_be_str_literal(value)
                {
                    let hit = t.str_literal_part(value);
                    let miss = t.without_str(value);
                    out.push(Refinement::branches(n, hit, miss, (*op == BinOp::Ne) != negate));
                    return;
                }
                let (subject, other) = match (&l.kind, &r.kind) {
                    (ExprKind::Null | ExprKind::Undefined, _) => (r, l),
                    _ => (l, r),
                };
                if matches!(other.kind, ExprKind::Null | ExprKind::Undefined)
                    && let Some((n, t)) = self.path_ty(subject)
                {
                    let target = if matches!(other.kind, ExprKind::Undefined) {
                        Ty::Undefined
                    } else {
                        Ty::Null
                    };
                    let remaining = match &t {
                        Ty::Union(items) => Ty::union(items.iter().filter(|item| **item != target).cloned()),
                        t if *t == target => Ty::Never,
                        _ => t.clone(),
                    };
                    let is_null_branch = (*op == BinOp::Eq) != negate;
                    let (yes, no) = if is_null_branch {
                        (target, remaining)
                    } else {
                        (remaining, target)
                    };
                    out.push(Refinement::branches(n, yes, no, false));
                }
            }
            ExprKind::Logical(op @ (LogOp::And | LogOp::Or), l, r) if (*op == LogOp::And) != negate => {
                let start = out.len();
                self.collect_narrowing(l, negate, out);
                let after_left = out.len();
                // The right side is checked with only the left-side refinements that `r` cannot
                // mutate; otherwise a later comparison inside `r` would read a stale narrowing.
                let left: Vec<_> = out[start..after_left]
                    .iter()
                    .filter(|fact| self.refinement_survives(r, &fact.path))
                    .cloned()
                    .collect();
                self.fx().scopes.push(HashMap::new());
                self.apply_narrowing(&left, true);
                self.collect_narrowing(r, negate, out);
                self.fx().scopes.pop();
                let right = out.split_off(after_left);
                out.truncate(start);
                let mut left_by_path = HashMap::new();
                let mut right_by_path = HashMap::new();
                let mut order = Vec::new();
                // A fact holds when its own operand finishes. Drop a left fact on a path the right
                // operand can change, and a right fact on a path the left operand can change (it
                // was computed with the left facts applied). An operand's own writes don't undo its
                // fact: `isNamed(item)` still holds after the call, even if the call may write `item`.
                for fact in left.into_iter().filter(|fact| self.refinement_survives(r, &fact.path)) {
                    if !left_by_path.contains_key(&fact.path) {
                        order.push(fact.path.clone());
                    }
                    left_by_path.insert(fact.path, (fact.yes, fact.no));
                }
                for fact in right.into_iter().filter(|fact| self.refinement_survives(l, &fact.path)) {
                    if !left_by_path.contains_key(&fact.path) && !right_by_path.contains_key(&fact.path) {
                        order.push(fact.path.clone());
                    }
                    right_by_path.insert(fact.path, (fact.yes, fact.no));
                }
                for path in order {
                    let (left_yes, left_no) = left_by_path.remove(&path).unwrap_or_default();
                    let (right_yes, right_no) = right_by_path.remove(&path).unwrap_or_default();
                    // Both tests hold on the conjunction side. If one test supplies no fact on
                    // the other side, keep the incoming type by leaving that side without an
                    // override. In particular, the left test can skip an optional member read.
                    let yes = right_yes.or(left_yes);
                    let no = left_no.zip(right_no).map(|(left, right)| Ty::union([left, right]));
                    out.push(Refinement { path, yes, no });
                }
            }
            ExprKind::Logical(LogOp::And | LogOp::Or, _, _) => {
                let start = out.len();
                self.collect_narrowing(test, !negate, out);
                for fact in &mut out[start..] {
                    std::mem::swap(&mut fact.yes, &mut fact.no);
                }
            }
            _ => {}
        }
    }

    fn refinement_survives(&self, expression: &Expr, path: &str) -> bool {
        let mut parts = path.split('.');
        let name = parts.next().expect("path");
        let Some(local) = self.scope_local(name) else {
            return true;
        };
        let view: Vec<_> = parts.map(|part| effects::Step::Field(part.to_string())).collect();
        !self.effects.changes_refinement(expression.span, local.binding, &view)
    }

    /// `ctx.user` → ("ctx.user", its type) for paths rooted at a local. For `x!` it is the type of
    /// `x` itself: the assertion doesn't remove `null` from the path, so neither may a branch.
    fn path_ty(&mut self, mut e: &Expr) -> Option<(String, Ty)> {
        let path = self.path_of(e)?;
        while let ExprKind::NonNull(inner) = &e.kind {
            e = inner;
        }
        let saved_tmp = self.fx().tmp;
        let t = self.expr(e).ok().map(|o| o.ty);
        self.fx().tmp = saved_tmp;
        Some((path, t?))
    }

    fn scope_local(&self, name: &str) -> Option<&Local> {
        let mut context = self.fx.as_ref();
        while let Some(fx) = context {
            if let Some(local) = fx.scopes.iter().rev().find_map(|scope| scope.get(name)) {
                return Some(local);
            }
            context = fx.outer.as_deref();
        }
        None
    }

    fn path_of(&self, e: &Expr) -> Option<String> {
        match &e.kind {
            ExprKind::Ident(n) => self.scope_local(n).map(|_| n.clone()),
            ExprKind::Member { obj, prop, .. } => Some(format!("{}.{prop}", self.path_of(obj)?)),
            ExprKind::Chain(inner) | ExprKind::NonNull(inner) => self.path_of(inner),
            _ => None,
        }
    }

    fn native_parameter(&self, e: &Expr) -> Option<NativeParameter> {
        let ExprKind::Ident(name) = &e.kind else { return None };
        self.scope_local(name)?.native_parameter
    }

    fn native_string(&self, e: &Expr) -> bool {
        matches!(e.kind, ExprKind::Str(_)) || self.native_parameter(e) == Some(NativeParameter::String)
    }

    /// A narrowed type recorded for a member path (`ctx.user` after `if (ctx.user)`).
    fn narrowed_path(&self, path: &str) -> Option<Ty> {
        self.fx
            .as_ref()?
            .scopes
            .iter()
            .rev()
            .find_map(|s| s.get(path))
            .map(|l| {
                if self.fx.as_ref().unwrap().loop_bindings.contains(&l.binding) {
                    self.effects.read_view_type(l.binding, &l.view, &l.ty)
                } else {
                    l.ty.clone()
                }
            })
    }

    fn apply_narrowing(&mut self, facts: &[Refinement], truthy: bool) {
        for Refinement { path: name, yes, no } in facts {
            let Some(t) = (if truthy { yes } else { no }).clone() else {
                continue;
            };
            if name.contains('.') {
                let mut parts = name.split('.');
                let (binding, mut constraint) = match self.resolve(parts.next().unwrap(), Span::NONE) {
                    Ok(Resolved::Local(local)) => (local.binding, local.constraint),
                    _ => (Span::NONE, t.clone()),
                };
                let mut view = Vec::new();
                for part in parts {
                    constraint = constraint
                        .non_null()
                        .field(part)
                        .map(|(ty, optional)| if optional { Ty::union([ty, Ty::Undefined]) } else { ty })
                        .unwrap_or_else(|| t.clone());
                    view.push(effects::Step::Field(part.to_string()));
                }
                // Member path: a type override read by `member()`, never a PHP variable.
                self.fx().scopes.last_mut().expect("scope").insert(
                    name.clone(),
                    Local {
                        php: String::new(),
                        constraint,
                        ty: t,
                        mutable: false,
                        binding,
                        view,
                        native_parameter: None,
                        initialized: true,
                        self_closure: None,
                    },
                );
                continue;
            }
            let local = match self.resolve(name, Span::NONE) {
                Ok(Resolved::Local(local)) => local,
                _ => continue,
            };
            self.fx()
                .scopes
                .last_mut()
                .expect("scope")
                .insert(name.clone(), Local { ty: t, ..local });
        }
    }

    // ---- expressions ------------------------------------------------------------

    /// A condition: native when the value is boolean, `Js::truthy` otherwise.
    fn cond(&mut self, e: &Expr) -> Result<String> {
        let v = self.expr(e)?;
        let v = self.finish_value(v, e.span)?;
        Ok(self.truthy(&v))
    }

    fn truthy(&self, v: &Out) -> String {
        match &v.ty {
            t if t.is_bool() => v.php.clone(),
            // Objects, arrays, and functions are truthy; both nullish values are falsy.
            t if t.non_null().all(|x| {
                matches!(
                    x,
                    Ty::Obj(_)
                        | Ty::Map(_)
                        | Ty::Array(_)
                        | Ty::Tuple(_)
                        | Ty::ArrayLiteral(_)
                        | Ty::Fn(..)
                        | Ty::Date
                        | Ty::Error
                )
            }) =>
            {
                format!("!\\SpacePress\\Js::isNullish({})", v.php)
            }
            t if t.is_str() => format!("{} !== ''", v.wrapped()),
            _ => format!("\\SpacePress\\Js::truthy({})", v.php),
        }
    }

    /// Rejects values that can't exist at runtime as plain data (unawaited calls, builders).
    fn finish_value(&mut self, v: Out, span: Span) -> Result<Out> {
        if self.constructing_class() && matches!(v.ty.non_null(), Ty::Instance(..)) {
            return err_help(
                span,
                "instances cannot escape during construction",
                "assign fields through this; pass or capture the instance after new returns",
            );
        }
        match &v.ty {
            Ty::Class(_) => err(
                span,
                "class values can only be used with new, instanceof, typeof, or static member access",
            ),
            Ty::Collection(_) => err_help(
                span,
                "schema collections aren't runtime values; query through `db.<kind>`",
                "use `await db.<kind>.list(...)` or `await db.<kind>.create(...)`",
            ),
            _ => Ok(v),
        }
    }

    fn expr(&mut self, e: &Expr) -> Result<Out> {
        let span = e.span;
        let out = match &e.kind {
            ExprKind::Class(_) => return err(span, "class declarations must be at module scope"),
            ExprKind::Instanceof(left, right) => {
                // Built-in classes SpacePress implements answer `instanceof` from imported JavaScript.
                // None of them can be subclassed in compiled code, so the PHP class is exact.
                if let ExprKind::Ident(name) = &right.kind
                    && let Some(class) = builtin_instance_class(name)
                    && (self.javascript_module(self.fx.as_ref().expect("fn").module)
                        || matches!(name.as_str(), "Promise" | "FormData"))
                    && matches!(self.resolve(name, right.span)?, Resolved::Global(_))
                {
                    let left = self.expr(left)?;
                    return Ok(Out::atom(
                        format!("({} instanceof \\SpacePress\\{class})", left.php),
                        Ty::Bool,
                    ));
                }
                if let ExprKind::Ident(name) = &right.kind
                    && let Resolved::Global(g) = self.resolve(name, right.span)?
                    && BINARY_GLOBALS.contains(&g)
                {
                    self.binary_global(g, right.span)?;
                    let left = self.expr(left)?;
                    let left = self.finish_value(left, span)?;
                    return Ok(Out::atom(
                        format!("\\SpacePress\\JsBinary::instanceOf({}, {})", left.php, php_str(g)),
                        Ty::Bool,
                    ));
                }
                if let ExprKind::Ident(name) = &right.kind
                    && let Resolved::Global(g) = self.resolve(name, right.span)?
                    && ERROR_CONSTRUCTORS.contains(&g)
                {
                    let left = self.expr(left)?;
                    return Ok(Out::atom(
                        format!("\\SpacePress\\Js::isError({}, {})", left.php, php_str(g)),
                        Ty::Bool,
                    ));
                }
                let left = self.expr(left)?;
                let right = self.expr(right)?;
                if right.ty == Ty::Dynamic {
                    return Ok(Out::atom(
                        format!("\\SpacePress\\Js::dynamicInstanceof({}, {})", left.php, right.php),
                        Ty::Bool,
                    ));
                }
                if !matches!(right.ty, Ty::Class(_)) {
                    return err(span, "instanceof requires a named SpacePress class");
                }
                Out::atom(
                    format!("\\SpacePress\\JsClass::instanceOf({}, {})", left.php, right.php),
                    Ty::Bool,
                )
            }
            ExprKind::Delete(target) => self.delete(target, span)?,
            // A tagged template's strings: one frozen-in-spirit array per call site with a `raw`
            // property. Cached per site, as JavaScript reuses the same array for every call.
            ExprKind::TemplateStrings {
                cooked,
                raw,
                lone_surrogate,
            } => {
                if let Some(at) = lone_surrogate {
                    return Err(Diag::new(
                        *at,
                        "SpacePress code doesn't support strings with lone UTF-16 surrogates",
                    )
                    .help("use complete characters; a lone surrogate can't be stored as UTF-8")
                    .code(crate::diag::Code::Unsupported));
                }
                let items = cooked
                    .iter()
                    .map(|c| {
                        c.as_deref()
                            .map_or("\\SpacePress\\JsUndefined::Value".to_string(), php_str)
                    })
                    .collect::<Vec<_>>()
                    .join(", ");
                let raw = raw.iter().map(|r| php_str(r)).collect::<Vec<_>>().join(", ");
                // The site key keeps one array per call site across calls, as in JavaScript.
                let site = format!("{}:{}:{}", span.file, span.start, span.end);
                Out::atom(
                    format!(
                        "\\SpacePress\\Js::templateStrings({}, [{items}], [{raw}])",
                        php_str(&site)
                    ),
                    // TypeScript types every cooked string as `string`, so a TemplateStringsArray
                    // tag still accepts an invalid escape; its element is undefined at runtime.
                    Ty::NonEmptyArray(Box::new(Ty::Str)),
                )
            }
            ExprKind::AssignPattern(pattern, value) => self.assign_pattern(pattern, value)?,
            ExprKind::In(key, object) => {
                let key = self.expr(key)?;
                let key = self.finish_value(key, span)?;
                let object = self.expr(object)?;
                let object = if matches!(object.ty, Ty::Class(_)) {
                    object
                } else {
                    self.finish_value(object, span)?
                };
                // Js::hasProperty: own properties, then the value's fixed prototype chain.
                Out::atom(
                    format!("\\SpacePress\\Js::hasProperty({}, {})", key.php, object.php),
                    Ty::Bool,
                )
            }
            ExprKind::Num(n) => Out::atom(php_number(*n), Ty::FreshNumLit(*n)),
            ExprKind::BigInt(digits) => Out::atom(
                format!("\\SpacePress\\JsBigInt::literal({})", php_str(digits)),
                Ty::BigInt,
            ),
            ExprKind::Str(s) => Out::atom(php_str(s), Ty::FreshStrLit(s.clone())),
            ExprKind::Bool(b) => Out::atom(b.to_string(), Ty::FreshBoolLit(*b)),
            ExprKind::Undefined => Out::atom("\\SpacePress\\JsUndefined::Value", Ty::Undefined),
            ExprKind::Null => Out::atom("null", Ty::Null),
            ExprKind::Regex { pattern, flags } => {
                crate::builtins::check_regex(pattern, flags, span)?;
                let javascript = self.javascript_module(self.fx.as_ref().expect("fn").module);
                Out::atom(
                    if javascript {
                        format!("new \\SpacePress\\RegExp({}, {})", php_str(pattern), php_str(flags))
                    } else {
                        format!("\\SpacePress\\Js::re({}, {})", php_str(pattern), php_str(flags))
                    },
                    if javascript { Ty::Dynamic } else { Ty::Regex },
                )
            }
            ExprKind::Template(quasis, exprs) => {
                if exprs.is_empty() {
                    return Ok(Out::atom(php_str(&quasis[0]), Ty::FreshStrLit(quasis[0].clone())));
                }
                let mut parts = Vec::new();
                if !quasis[0].is_empty() {
                    parts.push(php_str(&quasis[0]));
                }
                for (i, x) in exprs.iter().enumerate() {
                    let v = self.expr(x)?;
                    let v = self.finish_value(v, x.span)?;
                    parts.push(self.to_string_php(&v, x.span)?);
                    if !quasis[i + 1].is_empty() {
                        parts.push(php_str(&quasis[i + 1]));
                    }
                }
                if exprs.len() == 1 {
                    if parts.len() == 1 {
                        Out::atom(format!("((string) {})", parts[0]), Ty::Str)
                    } else {
                        Out::atom(format!("({})", parts.join(" . ")), Ty::Str)
                    }
                } else {
                    Out::atom(format!("\\implode('', [{}])", parts.join(", ")), Ty::Str)
                }
            }
            ExprKind::Sequence(items) => {
                let mut values = Vec::new();
                let mut ty = Ty::Null;
                for item in items {
                    let value = self.expr(item)?;
                    ty = value.ty;
                    values.push(value.php);
                }
                let last = values.pop().unwrap_or_else(|| "null".into());
                Out::new(Self::sequence(values, last), ty)
            }
            ExprKind::Ident(n) => self.ident(n, span)?,
            ExprKind::Array(items) => {
                let mut parts = Vec::new();
                let mut tys = Vec::new();
                for item in items {
                    match item {
                        ArrEl::Item(x) => {
                            let v = self.expr(x)?;
                            let v = self.finish_value(v, x.span)?;
                            tys.push(v.ty.clone());
                            parts.push(v.php);
                        }
                        ArrEl::Spread(x) => {
                            let v = self.expr(x)?;
                            match v.ty.non_null() {
                                Ty::Dynamic => {
                                    tys.push(Ty::Dynamic);
                                    parts.push(format!("...(\\SpacePress\\Js::dynamicIterable({}))->a", v.php));
                                    continue;
                                }
                                Ty::Array(t) | Ty::NonEmptyArray(t) => tys.push(*t),
                                Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => tys.extend(ts),
                                t @ (Ty::MapOf(..) | Ty::SetOf(_) | Ty::Iter(_) | Ty::UrlParams) => {
                                    if v.ty.is_nullable() {
                                        return err(
                                            x.span,
                                            format!("can't spread {}: it might be null", v.ty.describe()),
                                        );
                                    }
                                    tys.push(self.iterable_element(&t).expect("collection element"));
                                    parts.push(format!("...(\\SpacePress\\Js::iterArray({}))->a", v.php));
                                    continue;
                                }
                                other => {
                                    return err(x.span, format!("can't spread {} into an array", other.describe()));
                                }
                            }
                            parts.push(format!("...({})->a", v.php));
                        }
                    }
                }
                let ty = if items.iter().all(|i| matches!(i, ArrEl::Item(_))) && !tys.is_empty() && tys.len() <= 8 {
                    Ty::ArrayLiteral(tys)
                } else {
                    Ty::Array(Box::new(Ty::union(tys)))
                };
                Out::atom(format!("(new \\SpacePress\\JsArray([{}]))", parts.join(", ")), ty)
            }
            ExprKind::Object(props)
                if self.javascript_module(self.fx.as_ref().expect("fn").module)
                    && props
                        .iter()
                        .any(|p| matches!(p, Prop::KV(PropKey::Computed(_), _) | Prop::Spread(_))) =>
            {
                self.javascript_object(props)?
            }
            ExprKind::Object(props) => {
                struct DeferredMethod<'a> {
                    slot: usize,
                    func: &'a Rc<Func>,
                    key_php: String,
                    name: String,
                    optional_overrides: Vec<Ty>,
                }

                impl DeferredMethod<'_> {
                    fn field_type(&self, ty: Ty) -> Ty {
                        Ty::union(std::iter::once(ty).chain(self.optional_overrides.iter().cloned()))
                    }
                }

                #[derive(Clone, Copy)]
                enum MethodState {
                    Pending,
                    Typing,
                    Done,
                    Deferred(usize),
                }

                struct MethodTyping<'a, 'f> {
                    methods: &'a [DeferredMethod<'f>],
                    owner: &'a HashMap<String, usize>,
                    untyped: HashSet<&'a str>,
                    states: Vec<MethodState>,
                    fields: &'a mut IndexMap<String, (Ty, bool)>,
                    parts: &'a mut [String],
                }

                impl MethodTyping<'_, '_> {
                    fn compile(&mut self, c: &mut Compiler<'_, '_>, i: usize, speculative: bool) -> Result<()> {
                        match self.states[i] {
                            MethodState::Typing | MethodState::Done => return Ok(()),
                            // Retry speculative failures once another sibling's type is known.
                            MethodState::Deferred(count) if speculative && count == self.untyped.len() => return Ok(()),
                            _ => {}
                        }
                        self.states[i] = MethodState::Typing;
                        let result = self.compile_pending(c, i, speculative);
                        self.states[i] = if result.is_ok() {
                            MethodState::Done
                        } else {
                            MethodState::Deferred(self.untyped.len())
                        };
                        result
                    }

                    fn compile_pending(&mut self, c: &mut Compiler<'_, '_>, i: usize, speculative: bool) -> Result<()> {
                        let method = &self.methods[i];
                        let mut whole = false;
                        for read in &method.func.this_reads {
                            match read {
                                ThisRead::Field(key) if self.untyped.contains(key.as_str()) => {
                                    self.compile(c, self.owner[key], speculative)?;
                                }
                                ThisRead::Whole => whole = true,
                                ThisRead::Field(_) => {}
                            }
                        }
                        if whole {
                            // Try untyped siblings first. A sibling that depends on this method
                            // can still be typed after it if the method never reads that sibling.
                            for (j, sibling) in self.methods.iter().enumerate() {
                                if self.untyped.contains(sibling.name.as_str()) && self.owner[&sibling.name] == j {
                                    let _ = self.compile(c, j, true);
                                }
                            }
                        }
                        let this = Ty::Obj(
                            self.fields
                                .iter()
                                .filter(|(key, _)| !self.untyped.contains(key.as_str()))
                                .map(|(key, (ty, optional))| (key.clone(), (widen_fresh_literals(ty), *optional)))
                                .collect(),
                        );
                        let build = |c: &mut Compiler<'_, '_>| c.method_with_this(method.func, this);
                        let result = if speculative { c.attempt(build) } else { build(c) };
                        let v = result.map_err(|d| {
                            this_cycle_help(d, &method.name, method.func, self.untyped.iter().copied(), |key| {
                                self.owner.get(key).map(|i| self.methods[*i].func.clone())
                            })
                        })?;
                        if self.owner.get(&method.name) == Some(&i) {
                            self.fields[&method.name].0 = method.field_type(v.ty);
                            self.untyped.remove(method.name.as_str());
                        }
                        self.parts[method.slot] = format!("[{} => {}]", method.key_php, v.php);
                        Ok(())
                    }
                }

                let mut parts = Vec::new();
                let mut fields: IndexMap<String, (Ty, bool)> = IndexMap::new();
                let mut map_values = Vec::new();
                let mut is_map = false;
                // TypeScript types `this` in an object literal's methods as the literal itself.
                // Methods with an inferred `this` compile after every other property (creating a
                // function evaluates nothing, so this keeps JavaScript's order), typed by the
                // finished fields; their PHP fills the slot reserved at their position.
                let mut deferred: Vec<DeferredMethod<'_>> = Vec::new();
                // The deferred method each key still holds; a later property or spread with the
                // same key replaces it, and the literal's field takes that value's type.
                let mut owner: HashMap<String, usize> = HashMap::new();
                for p in props {
                    match p {
                        Prop::KV(key, value) => {
                            let (key_php, name) = match key {
                                PropKey::Static(k) => (php_str(k), Some(k)),
                                PropKey::Computed(kx) => {
                                    let k = self.expr(kx)?;
                                    if !k.ty.all(|t| t.is_str() || t.is_num() || t.is_bool() || *t == Ty::Null) {
                                        return err(
                                            kx.span,
                                            format!("computed key type is not supported: {}", k.ty.describe()),
                                        );
                                    }
                                    is_map = true;
                                    (format!("\\SpacePress\\Js::key({})", k.php), None)
                                }
                            };
                            if let (ExprKind::Func(f), Some(k)) = (&value.kind, name)
                                && receives_this(f)
                                && f.params.first().is_some_and(|p| p.ann.is_none())
                                && !self.javascript_module(f.module)
                            {
                                fields.shift_remove(k);
                                fields.insert(k.clone(), (Ty::Unknown, false));
                                owner.insert(k.clone(), deferred.len());
                                deferred.push(DeferredMethod {
                                    slot: parts.len(),
                                    func: f,
                                    key_php,
                                    name: k.clone(),
                                    optional_overrides: Vec::new(),
                                });
                                parts.push(String::new());
                                continue;
                            }
                            let v = self.expr(value)?;
                            let v = self.finish_value(v, value.span)?;
                            if let Some(k) = name {
                                owner.remove(k);
                                fields.shift_remove(k);
                                fields.insert(k.clone(), (v.ty.clone(), false));
                            } else {
                                map_values.push(v.ty.clone());
                            }
                            parts.push(format!("[{key_php} => {}]", v.php));
                        }
                        Prop::Spread(x) => {
                            let v = self.expr(x)?;
                            let shape = match v.ty.non_null() {
                                Ty::Instance(_, fields) => *fields,
                                ty => ty,
                            };
                            match shape {
                                Ty::Obj(f) | Ty::ObjLiteral(f) => {
                                    for (key, (ty, optional)) in f {
                                        if optional {
                                            // An absent spread key leaves the previous value in place.
                                            if let Some(&i) = owner.get(&key) {
                                                deferred[i].optional_overrides.push(ty);
                                                continue;
                                            }
                                            if let Some((previous, _)) = fields.get_mut(&key) {
                                                *previous = Ty::union([previous.clone(), ty]);
                                                continue;
                                            }
                                        }
                                        owner.remove(&key);
                                        fields.shift_remove(&key);
                                        fields.insert(key, (ty, optional));
                                    }
                                }
                                Ty::Map(t) => {
                                    is_map = true;
                                    map_values.push(*t);
                                }
                                other => {
                                    return err(x.span, format!("can't spread {} into an object", other.describe()));
                                }
                            }
                            parts.push(format!("({})->p ?? []", v.wrapped()));
                        }
                        // The type stays the own fields: TypeScript's `__proto__: null` field
                        // isn't an own property, so it isn't added.
                        Prop::NullPrototype => {}
                    }
                }
                if !deferred.is_empty() {
                    // `this` is typed by the finished fields plus the methods typed so far: those
                    // whose annotations give their signature first (so a method may call itself),
                    // then each method once, after the sibling methods it reads through `this`
                    // (`Func::this_reads`). A method reading one that isn't typed yet (a cycle
                    // without annotations) sees no such field and is refused.
                    for (i, method) in deferred.iter().enumerate() {
                        if owner.get(&method.name) == Some(&i)
                            && let Some(ty) = self.declared_signature(method.func)?
                        {
                            fields[&method.name].0 = method.field_type(ty);
                        }
                    }
                    // Keys still held by a method with no type yet: left out of `this`.
                    let untyped = owner
                        .iter()
                        .filter(|(name, _)| fields[*name].0 == Ty::Unknown)
                        .map(|(name, _)| name.as_str())
                        .collect();
                    let mut typing = MethodTyping {
                        methods: &deferred,
                        owner: &owner,
                        untyped,
                        states: vec![MethodState::Pending; deferred.len()],
                        fields: &mut fields,
                        parts: &mut parts,
                    };
                    for i in 0..deferred.len() {
                        typing.compile(self, i, false)?;
                    }
                }
                let has_spread = props.iter().any(|p| matches!(p, Prop::Spread(_)));
                let ty = if is_map {
                    Ty::Map(Box::new(Ty::union(
                        fields.values().map(|(t, _)| t.clone()).chain(map_values),
                    )))
                } else if has_spread {
                    Ty::Obj(fields)
                } else {
                    Ty::ObjLiteral(fields)
                };
                let null_prototype = props.iter().any(|p| matches!(p, Prop::NullPrototype));
                let php = if props
                    .iter()
                    .all(|p| matches!(p, Prop::KV(PropKey::Static(_), _) | Prop::NullPrototype))
                {
                    let fields = parts.iter().map(|p| &p[1..p.len() - 1]).collect::<Vec<_>>().join(", ");
                    if null_prototype {
                        format!("(new \\SpacePress\\JsObject([{fields}], nullPrototype: true))")
                    } else {
                        format!("(new \\SpacePress\\JsObject([{fields}]))")
                    }
                } else if null_prototype {
                    format!(
                        "\\SpacePress\\Js::nullPrototype(\\SpacePress\\Js::obj({}))",
                        parts.join(", ")
                    )
                } else {
                    format!("\\SpacePress\\Js::obj({})", parts.join(", "))
                };
                Out::atom(php, ty)
            }
            ExprKind::Func(f) => self.closure_expr(f)?,
            ExprKind::Unary(op, x) => {
                if *op == UnOp::TypeOf
                    && let Some(kind) = self.global_type_of(x)?
                {
                    return Ok(Out::atom(php_str(kind), Ty::StrLit(kind.into())));
                }
                let v = self.expr(x)?;
                let v = if matches!(op, UnOp::TypeOf) && matches!(v.ty, Ty::Class(_)) {
                    v
                } else {
                    self.finish_value(v, x.span)?
                };
                match op {
                    UnOp::Not => {
                        let ty = match (truthiness_part(&v.ty, true), truthiness_part(&v.ty, false)) {
                            (Ty::Never, Ty::Never) => Ty::Never,
                            (Ty::Never, _) => Ty::FreshBoolLit(true),
                            (_, Ty::Never) => Ty::FreshBoolLit(false),
                            _ => Ty::Bool,
                        };
                        Out::new(format!("!{}", paren(&self.truthy(&v))), ty)
                    }
                    UnOp::Neg if v.ty == Ty::BigInt => {
                        Out::atom(format!("\\SpacePress\\Js::neg({})", v.php), Ty::BigInt)
                    }
                    UnOp::BitNot if v.ty == Ty::BigInt => {
                        Out::atom(format!("\\SpacePress\\Js::bitNot({})", v.php), Ty::BigInt)
                    }
                    UnOp::Plus if v.ty == Ty::BigInt => {
                        return err_help(
                            x.span,
                            "unary `+` on a bigint throws a TypeError",
                            "use Number(b) to convert",
                        );
                    }
                    UnOp::Neg => {
                        if v.ty != Ty::Dynamic {
                            self.need_num(&v, x.span, "`-`")?;
                        }
                        match v.ty {
                            Ty::NumLit(n) | Ty::FreshNumLit(n) if matches!(x.kind, ExprKind::Num(_)) => {
                                Out::atom(php_number(-n), Ty::FreshNumLit(-n))
                            }
                            // Js::neg: the operand as a JS number, like the binary operators (or a
                            // BigInt, which checked JavaScript can't rule out).
                            _ => Out::atom(
                                format!("\\SpacePress\\Js::neg({})", v.php),
                                if v.ty == Ty::Dynamic { Ty::Dynamic } else { Ty::Num },
                            ),
                        }
                    }
                    UnOp::BitNot => {
                        if v.ty != Ty::Dynamic {
                            self.need_num(&v, x.span, "`~`")?;
                        }
                        Out::atom(
                            format!("\\SpacePress\\Js::bitNot({})", v.php),
                            if v.ty == Ty::Dynamic { Ty::Dynamic } else { Ty::Num },
                        )
                    }
                    UnOp::Plus => {
                        if v.ty.is_num() {
                            v
                        } else {
                            Out::atom(format!("\\SpacePress\\Js::toNumber({})", v.php), Ty::Num)
                        }
                    }
                    UnOp::TypeOf if v.ty == Ty::Undefined => {
                        Out::atom(Self::sequence(vec![v.php], php_str("undefined")), Ty::Str)
                    }
                    UnOp::TypeOf => Out::atom(format!("\\SpacePress\\Js::typeOf({})", v.php), Ty::Str),
                }
            }
            ExprKind::Binary(op, l, r) => {
                let a = self.expr(l)?;
                let a = self.finish_value(a, l.span)?;
                let b = self.expr(r)?;
                let b = self.finish_value(b, r.span)?;
                if *op == BinOp::Add
                    && let Some(out) = self.unknown_plus_unchecked_text(&a, l, &b, r)
                {
                    return Ok(out);
                }
                let container = |ty: &Ty| {
                    ty.all(|t| {
                        matches!(
                            t,
                            Ty::Obj(_)
                                | Ty::Map(_)
                                | Ty::Array(_)
                                | Ty::NonEmptyArray(_)
                                | Ty::Tuple(_)
                                | Ty::ArrayLiteral(_)
                        )
                    })
                };
                if matches!(op, BinOp::Eq | BinOp::Ne) && container(&a.ty) && container(&b.ty) && pure_read(r) {
                    Out::new(
                        format!(
                            "{} {} {}",
                            a.wrapped(),
                            if *op == BinOp::Eq { "===" } else { "!==" },
                            b.wrapped()
                        ),
                        Ty::Bool,
                    )
                } else {
                    self.binary(*op, a, b, span)?
                }
            }
            ExprKind::IsNullish(x, negated) => {
                let v = self.expr(x)?;
                Out::atom(
                    format!(
                        "{}\\SpacePress\\Js::isNullish({})",
                        if *negated { "!" } else { "" },
                        v.php
                    ),
                    Ty::Bool,
                )
            }
            ExprKind::Logical(op, l, r) => {
                let a = self.expr(l)?;
                let a = self.finish_value(a, l.span)?;
                // Narrow the right side by the left (`x && x.y`).
                let narrow = self.narrowing(l);
                self.fx().scopes.push(HashMap::new());
                self.apply_narrowing(&narrow, *op == LogOp::And);
                let b = self.expr(r);
                self.fx().scopes.pop();
                let b = b?;
                let b = self.finish_value(b, r.span)?;
                let ty = logical_result_type(*op, &a.ty, &b.ty);
                match op {
                    LogOp::Nullish => {
                        // A literal fallback can be passed eagerly without observing a read,
                        // allocation or side effect on a branch JavaScript would skip.
                        if literal_php(&b) || literal_position(r) {
                            Out::atom(format!("\\SpacePress\\Js::coalesce({}, {})", a.php, b.php), ty)
                        } else {
                            let tmp = self.tmp_var();
                            Out::new(
                                format!(
                                    "(\\SpacePress\\Js::isNullish({}) ? {} : {tmp})",
                                    php_lazy_assignment(&tmp, &a.php),
                                    b.php
                                ),
                                ty,
                            )
                        }
                    }
                    LogOp::Or | LogOp::And => {
                        if a.ty.is_bool() && b.ty.is_bool() {
                            return Ok(Out::new(
                                format!(
                                    "{} {} {}",
                                    a.wrapped(),
                                    if *op == LogOp::And { "&&" } else { "||" },
                                    b.wrapped()
                                ),
                                ty,
                            ));
                        }
                        // `x || y` / `x && y` return an operand, not a boolean.
                        let tmp = self.tmp_var();
                        let test = self.truthy(&Out::new(php_lazy_assignment(&tmp, &a.php), a.ty.clone()));
                        let (yes, no) = if *op == LogOp::Or {
                            (tmp.clone(), b.wrapped())
                        } else {
                            (b.wrapped(), tmp.clone())
                        };
                        Out::new(format!("{} ? {yes} : {no}", paren(&test)), ty)
                    }
                }
            }
            ExprKind::Cond(t, a, b) => {
                let narrow = self.narrowing(t);
                let tc = self.cond(t)?;
                self.fx().scopes.push(HashMap::new());
                self.apply_narrowing(&narrow, true);
                let av = self.expr(a);
                self.fx().scopes.pop();
                let av = self.finish_value(av?, a.span)?;
                self.fx().scopes.push(HashMap::new());
                self.apply_narrowing(&narrow, false);
                let bv = self.expr(b);
                self.fx().scopes.pop();
                let bv = self.finish_value(bv?, b.span)?;
                Out::new(
                    format!("{} ? {} : {}", paren(&tc), av.wrapped(), bv.wrapped()),
                    Ty::union([av.ty, bv.ty]),
                )
            }
            ExprKind::Assign { op, target, value } => self.assign(*op, target, value, span, false)?,
            ExprKind::Update { inc, prefix, target } => self.update(target, *inc, *prefix)?,
            ExprKind::Call {
                callee,
                args,
                optional,
                type_args,
            } => self.call(callee, args, *optional, type_args, span)?,
            ExprKind::New {
                callee,
                args,
                type_args,
            } => self.new_expr(callee, args, type_args, span)?,
            ExprKind::Member {
                obj,
                prop,
                optional,
                prop_span,
            } => self.member(obj, prop, *optional, *prop_span, span)?,
            ExprKind::Index { obj, index, optional } => self.index(obj, index, *optional, span)?,
            ExprKind::Chain(inner) => {
                check_optional_chain(inner)?;
                self.expr(inner)?
            }
            ExprKind::Await(x) => self.await_expr(x, span)?,
            ExprKind::Jsx(jsx) => self.jsx(jsx, span)?,
            ExprKind::Yield { arg, delegate } => self.yield_expr(arg.as_deref(), *delegate, span)?,
            ExprKind::As(x, ann) => {
                let v = self.expr(x)?;
                let module = self.fx().module;
                let t = self.resolve_runtime_ann(ann, module)?;
                if classes::wire_type(&t) != t && !assignable(&v.ty, &t) {
                    return err(
                        span,
                        "a class instance must come from new; assertions cannot restore class identity",
                    );
                }
                // `b as unknown` and `x as bigint` are TypeScript's escape hatches; a value asserted
                // away from bigint is still a BigInt at runtime, so it stays on the checked path.
                if v.ty == Ty::BigInt && t == Ty::Unknown {
                    return Ok(Out { ty: Ty::Dynamic, ..v });
                }
                if !(assignable(&v.ty, &t) || assignable(&t, &v.ty) || v.ty == Ty::Unknown || v.ty == Ty::Dynamic) {
                    return err(span, format!("can't treat {} as {}", v.ty.describe(), t.describe()));
                }
                if v.ty == Ty::Dynamic {
                    // Typed code narrows a JavaScript value to a primitive with a run-time check,
                    // so `buf.toString("hex") as string` is a string from there on. A chained
                    // assertion (`1n as unknown as number`) stays a checked JavaScript value.
                    let primitive = match t {
                        _ if matches!(x.kind, ExprKind::As(..)) => None,
                        Ty::Str => Some("string"),
                        Ty::Num => Some("number"),
                        Ty::Bool => Some("boolean"),
                        _ => None,
                    };
                    return Ok(match primitive {
                        Some(kind) if !self.javascript_module(module) => {
                            Out::atom(format!("\\SpacePress\\Js::dynamicAs({}, {})", v.php, php_str(kind)), t)
                        }
                        _ => v,
                    });
                }
                Out { ty: t, ..v }
            }
            ExprKind::NonNull(x) => {
                let v = self.expr(x)?;
                let t = v.ty.non_null();
                Out { ty: t, ..v }
            }
        };
        if out.ty == Ty::Never {
            self.fx().diverging.insert(span);
        }
        self.apply_effects(span);
        Ok(out)
    }

    fn apply_effects(&mut self, span: Span) {
        // A closure's body is compiled now, but its captured writes occur at
        // its call sites. Do not apply them to the enclosing function here.
        for local in self
            .fx
            .as_mut()
            .expect("fn")
            .scopes
            .iter_mut()
            .flat_map(|scope| scope.values_mut())
        {
            local.ty = self
                .effects
                .invalidate(span, local.binding, &local.view, &local.ty, &local.constraint);
            local.ty = self.effects.write_type(span, local.binding, &local.view, &local.ty);
        }
    }

    fn need_num(&self, v: &Out, span: Span, what: &str) -> Result<()> {
        if v.ty.is_num() {
            Ok(())
        } else if v.ty.non_null().is_num() {
            err_help(
                span,
                format!("{what} needs a number, but this might be null"),
                "check it first, or use `?? 0`",
            )
        } else {
            err(span, format!("{what} needs a number, not {}", v.ty.describe()))
        }
    }

    /// The value as a PHP string expression, safe to join with `.`.
    fn to_string_php(&self, v: &Out, span: Span) -> Result<String> {
        crate::builtins::check_string_coercion_type(&v.ty, span)?;
        Ok(match &v.ty {
            t if t.is_str() => v.wrapped(),
            Ty::Num | Ty::NumLit(_) | Ty::FreshNumLit(_) => format!("\\SpacePress\\Js::numStr({})", v.php),
            Ty::BigInt => format!("(string) ({})", v.php),
            Ty::Promise(_) => return err(span, "this value needs `await` first"),
            _ => format!("\\SpacePress\\Js::str({})", v.php),
        })
    }

    /// Preserve missing string elements as undefined during checked addition.
    /// Unlike ordinary text concatenation, a missing element can produce NaN.
    fn unknown_plus_unchecked_text(&mut self, a: &Out, l: &Expr, b: &Out, r: &Expr) -> Option<Out> {
        let read = |out: &Out, e: &Expr, this: &mut Self| -> Option<String> {
            let ExprKind::Index {
                obj, optional: false, ..
            } = &e.kind
            else {
                return None;
            };
            let (Ty::Array(element) | Ty::NonEmptyArray(element)) = this.argument_constraint(obj)?.non_null() else {
                return None;
            };
            (element.is_str() && out.ty.is_nullable() && out.ty.non_null().is_str())
                .then(|| format!("({} ?? \\SpacePress\\JsUndefined::Value)", out.php))
        };
        let (left, right) = match (&a.ty, &b.ty) {
            (Ty::Unknown, _) => (a.php.clone(), read(b, r, self)?),
            (_, Ty::Unknown) => (read(a, l, self)?, b.php.clone()),
            _ => return None,
        };
        Some(Out::atom(
            format!("\\SpacePress\\Js::dynamicBinary('+', {left}, {right})"),
            Ty::union([Ty::Str, Ty::Num]),
        ))
    }

    fn binary(&mut self, op: BinOp, a: Out, b: Out, span: Span) -> Result<Out> {
        let bigint = |t: &Ty| *t == Ty::BigInt;
        if bigint(&a.ty) || bigint(&b.ty) {
            return self.bigint_binary(op, a, b, span);
        }
        if op == BinOp::Add {
            crate::builtins::check_string_coercion_type(&a.ty, span)?;
            crate::builtins::check_string_coercion_type(&b.ty, span)?;
        }
        if a.ty == Ty::Dynamic || b.ty == Ty::Dynamic || matches!(op, BinOp::LooseEq | BinOp::LooseNe) {
            return self.javascript_binary(op, a, b, span);
        }
        Ok(match op {
            BinOp::Add => {
                if a.ty.is_num() && b.ty.is_num() {
                    // Js::add: operands and result as JS numbers (exact ints past ±2^53 round, as in JS).
                    Out::atom(format!("\\SpacePress\\Js::add({}, {})", a.php, b.php), Ty::Num)
                } else if a.ty.is_str() || b.ty.is_str() {
                    Out::atom(
                        format!("\\SpacePress\\Js::dynamicBinary('+', {}, {})", a.php, b.php),
                        Ty::Str,
                    )
                } else {
                    return err_help(
                        span,
                        format!("`+` between {} and {} is ambiguous", a.ty.describe(), b.ty.describe()),
                        "make both sides numbers, or use a template literal for text",
                    );
                }
            }
            BinOp::Sub | BinOp::Mul | BinOp::Div | BinOp::Rem | BinOp::Exp => {
                let sym = match op {
                    BinOp::Sub => "-",
                    BinOp::Mul => "*",
                    BinOp::Div => "/",
                    BinOp::Rem => "%",
                    _ => "**",
                };
                self.need_num(&a, span, &format!("`{sym}`"))?;
                self.need_num(&b, span, &format!("`{sym}`"))?;
                if op == BinOp::Exp {
                    let literal = |ty: &Ty| match ty {
                        Ty::NumLit(n) | Ty::FreshNumLit(n) => Some(*n),
                        _ => None,
                    };
                    if let (Some(a), Some(b)) = (literal(&a.ty), literal(&b.ty)) {
                        crate::builtins::check_power(a, b, span)?;
                    }
                }
                match op {
                    BinOp::Div => Out::atom(format!("\\fdiv({}, {})", a.php, b.php), Ty::Num),
                    BinOp::Rem => Out::atom(format!("\\fmod({}, {})", a.php, b.php), Ty::Num),
                    BinOp::Exp => Out::atom(format!("\\SpacePress\\Js::pow({}, {})", a.php, b.php), Ty::Num),
                    BinOp::Sub => Out::atom(format!("\\SpacePress\\Js::sub({}, {})", a.php, b.php), Ty::Num),
                    _ => Out::atom(format!("\\SpacePress\\Js::mul({}, {})", a.php, b.php), Ty::Num),
                }
            }
            BinOp::Lt | BinOp::Le | BinOp::Gt | BinOp::Ge => {
                let sym = match op {
                    BinOp::Lt => "<",
                    BinOp::Le => "<=",
                    BinOp::Gt => ">",
                    _ => ">=",
                };
                if a.ty.is_num() && b.ty.is_num() {
                    self.number_compare(sym, a, b)
                } else if a.ty.is_str() && b.ty.is_str() {
                    Out::new(
                        format!("\\SpacePress\\Js::stringCompare({}, {}) {sym} 0", a.php, b.php),
                        Ty::Bool,
                    )
                } else {
                    return err(
                        span,
                        format!(
                            "can't compare {} with {} using `{sym}`",
                            a.ty.describe(),
                            b.ty.describe()
                        ),
                    );
                }
            }
            BinOp::Eq | BinOp::Ne => {
                let eq = self.strict_eq(&a, &b);
                if op == BinOp::Eq {
                    Out::new(eq, Ty::Bool)
                } else {
                    Out::new(format!("!({eq})"), Ty::Bool)
                }
            }
            BinOp::LooseEq | BinOp::LooseNe => unreachable!("loose equality uses checked JavaScript dispatch"),
            BinOp::BitAnd | BinOp::BitOr | BinOp::BitXor | BinOp::Shl | BinOp::Shr | BinOp::UShr => {
                let sym = op.bitwise_symbol().expect("bitwise operator");
                self.need_num(&a, span, &format!("`{sym}`"))?;
                self.need_num(&b, span, &format!("`{sym}`"))?;
                // Js::bitwise: ToInt32/ToUint32 on JS numbers, a signed or (`>>>`) unsigned 32-bit result.
                Out::atom(
                    format!("\\SpacePress\\Js::bitwise({}, {}, {})", php_str(sym), a.php, b.php),
                    Ty::Num,
                )
            }
        })
    }

    /// An operator with a BigInt operand. Arithmetic, shifts and bitwise operators need both sides
    /// BigInt (JavaScript throws TypeError on a mix); comparisons and equality compare
    /// mathematically across BigInt and number, as JavaScript does. `+` with a string concatenates.
    fn bigint_binary(&mut self, op: BinOp, a: Out, b: Out, span: Span) -> Result<Out> {
        // Checked JavaScript can't rule out a BigInt in a dynamic operand; the runtime decides.
        let both = matches!(a.ty, Ty::BigInt | Ty::Dynamic) && matches!(b.ty, Ty::BigInt | Ty::Dynamic);
        let symbol = match op {
            BinOp::Add => "+",
            BinOp::Sub => "-",
            BinOp::Mul => "*",
            BinOp::Div => "/",
            BinOp::Rem => "%",
            BinOp::Exp => "**",
            BinOp::Lt => "<",
            BinOp::Le => "<=",
            BinOp::Gt => ">",
            BinOp::Ge => ">=",
            BinOp::Eq => "===",
            BinOp::Ne => "!==",
            BinOp::LooseEq => "==",
            BinOp::LooseNe => "!=",
            BinOp::UShr => {
                return err_help(
                    span,
                    "BigInts have no unsigned right shift",
                    "use `>>`, as JavaScript requires",
                );
            }
            other => other.bitwise_symbol().expect("bitwise operator"),
        };
        let result = match op {
            BinOp::Lt | BinOp::Le | BinOp::Gt | BinOp::Ge | BinOp::Eq | BinOp::Ne | BinOp::LooseEq | BinOp::LooseNe => {
                Ty::Bool
            }
            BinOp::Add if a.ty.is_str() || b.ty.is_str() => Ty::Str,
            _ if !both => {
                // A static mix is a TypeError in JavaScript, so it is refused at the source.
                return err_help(
                    span,
                    format!(
                        "can't mix bigint and {} in `{symbol}`",
                        if a.ty == Ty::BigInt {
                            b.ty.describe()
                        } else {
                            a.ty.describe()
                        }
                    ),
                    "convert explicitly with BigInt(n) or Number(b), as JavaScript requires",
                );
            }
            _ => Ty::BigInt,
        };
        Ok(Out::atom(
            format!(
                "\\SpacePress\\Js::dynamicBinary({}, {}, {})",
                php_str(symbol),
                a.php,
                b.php
            ),
            result,
        ))
    }

    /// `a < b` (and `<=`, `>`, `>=`) on two operands typed `number`. A PHP int or float is
    /// compared natively, both sides as floats: that is JavaScript's comparison of two numbers,
    /// including NaN (false), -0 == 0, ±Infinity, and an exact integer past 2^53, which JavaScript
    /// reads as the nearest double (as `Js::n` does). Anything else at run time (a value the type
    /// system was told is a number, such as a BigInt cast with `as unknown as number`) takes
    /// `Js::dynamicBinary`, exactly as before. A literal operand needs no check.
    fn number_compare(&mut self, sym: &str, a: Out, b: Out) -> Out {
        let literal = numeric_literal_php;
        let plain = |v: &Out| literal(v) || is_php_variable(&v.php);
        // Operands are read left to right: when the right one must be evaluated into a temporary
        // (it may assign the left variable, as in `x < (x = 5)`), the left one is read first.
        let copy_a = !literal(&a) && (!plain(&a) || !plain(&b));
        let copy_b = !plain(&b);
        if copy_a || copy_b {
            // Avoid inline assignment inside conditions (flagged by WPCS); `dynamicBinary` handles
            // left-to-right operand evaluation and numeric comparisons directly.
            return Out::atom(
                format!(
                    "\\SpacePress\\Js::dynamicBinary({}, {}, {})",
                    php_str(sym),
                    a.php,
                    b.php
                ),
                Ty::Bool,
            );
        }
        let mut test = Vec::new();
        for v in [&a, &b] {
            if !literal(v) {
                test.push(format!("(\\is_int({}) || \\is_float({}))", v.php, v.php));
            }
        }
        let native = format!("(float) {} {sym} (float) {}", a.php, b.php);
        if test.is_empty() {
            return Out::new(native, Ty::Bool);
        }
        Out::atom(
            format!(
                "({} ? {native} : \\SpacePress\\Js::dynamicBinary({}, {}, {}))",
                test.join(" && "),
                php_str(sym),
                a.php,
                b.php
            ),
            Ty::Bool,
        )
    }

    /// `===` with JavaScript's meaning. Native PHP `===` is the same comparison when either side is
    /// a literal string, boolean, null or undefined (no int/float or BigInt case can arise), and
    /// `==` is the same for two PHP ints or floats (int 1 == float 1.0, NaN != NaN, -0 == 0, and
    /// PHP 8 compares an int with a float exactly as JavaScript compares the two numbers). Typed
    /// number operands are checked at run time, as in `number_compare`; anything else keeps
    /// `Js::strictEq`.
    fn strict_eq(&mut self, a: &Out, b: &Out) -> String {
        let exact = |t: &Ty| {
            matches!(
                t,
                Ty::StrLit(_) | Ty::FreshStrLit(_) | Ty::BoolLit(_) | Ty::FreshBoolLit(_) | Ty::Null | Ty::Undefined
            )
        };
        if (exact(&a.ty) && literal_php(a)) || (exact(&b.ty) && literal_php(b)) {
            // WordPress's standard wants the literal first when the other side is a variable.
            // A literal has no effect to order, and `===` is symmetric, so the swap changes nothing.
            if is_php_variable(&a.php) && literal_php(b) && !literal_php(a) {
                return format!("{} === {}", b.wrapped(), a.wrapped());
            }
            return format!("{} === {}", a.wrapped(), b.wrapped());
        }
        // Two typed numbers, each a numeric literal or a plain variable (read twice without effect).
        // Anything else, a call included, keeps the helper and its left-to-right evaluation.
        let literal = numeric_literal_php;
        if a.ty.is_num()
            && b.ty.is_num()
            && (literal(a) || is_php_variable(&a.php))
            && (literal(b) || is_php_variable(&b.php))
        {
            let test: Vec<String> = [a, b]
                .into_iter()
                .filter(|v| !literal(v))
                .map(|v| format!("(\\is_int({0}) || \\is_float({0}))", v.php))
                .collect();
            if test.is_empty() {
                return format!("{} == {}", a.php, b.php);
            }
            return format!(
                "({} ? {} == {} : \\SpacePress\\Js::strictEq({}, {}))",
                test.join(" && "),
                a.php,
                b.php,
                a.php,
                b.php
            );
        }
        format!("\\SpacePress\\Js::strictEq({}, {})", a.php, b.php)
    }

    fn ident(&mut self, n: &str, span: Span) -> Result<Out> {
        if let Some(field) = n.strip_prefix(client::LIVE_SEED)
            && self.client.is_some()
        {
            return self.client_live_seed(field, span);
        }
        if n.starts_with(client::MUTATION_SEED) && self.client.is_some() {
            return self.client_mutation_seed();
        }
        match self.resolve(n, span)? {
            Resolved::Local(l) => Ok(Out {
                php: l.php.clone(),
                ty: if self.fx().loop_bindings.contains(&l.binding) {
                    self.effects.read_view_type(l.binding, &l.view, &l.ty)
                } else {
                    l.ty
                },
                place: Some(l.php),
                atomic: true,
                helper: None,
            }),
            Resolved::Value(v, b) => self.captured(n, v, &b, span),
            Resolved::ModuleBinding(cell) => Ok(self.module_binding_place(n, &cell, span)?.read),
            Resolved::Global("NaN") => Ok(Out::atom("NAN", Ty::Num)),
            Resolved::Global("Infinity") => Ok(Out::atom("INF", Ty::Num)),
            Resolved::Global("Math") => Ok(Out::atom("\\SpacePress\\Js::dynamicNamespace('Math')", Ty::Dynamic)),
            Resolved::Global("Boolean") => Ok(boolean_function()),
            Resolved::Global("crypto") => Ok(self.web_crypto_value()),
            Resolved::Global("CryptoKey") => Ok(self.web_crypto_key_constructor()),
            Resolved::Global("AbortSignal") if self.javascript_module(self.fx.as_ref().expect("fn").module) => Ok(
                Out::atom("\\SpacePress\\Js::dynamicNamespace('AbortSignal')", Ty::Dynamic),
            ),
            Resolved::Global(g) if BINARY_GLOBALS.contains(&g) => {
                self.binary_global(g, span)?;
                Ok(Out::atom(
                    format!("\\SpacePress\\JsConstructor::of({})", php_str(g)),
                    Ty::Dynamic,
                ))
            }
            Resolved::Global("Buffer") => Ok(self.buffer_value()),
            Resolved::Global(g @ ("process" | "navigator")) => err_help(
                span,
                format!(
                    "`{g}` can only be used as `navigator.platform`, `process.platform`, `process.env.NAME` or under `typeof`"
                ),
                format!("read the member you need, e.g. `{g}.platform`; `{g}` itself isn't a value in SpacePress code"),
            ),
            Resolved::Global(g) => err_help(
                span,
                format!("`{g}` can't be used as a value; call one of its functions"),
                "use supported built-in calls or primitive values; host-global detection isn't supported",
            ),
        }
    }

    /// A name captured from the config's build-time scope.
    fn captured(&mut self, n: &str, v: Value, b: &Binding, span: Span) -> Result<Out> {
        self.captured_use(n, v, b, span, false, false)
    }

    /// `callee`: the value is called directly, so a function's own properties don't matter.
    /// `member`: the value was read through a static member chain (`ns.a.b`), so its type
    /// is the widened property type rather than a `const` binding's literal.
    fn captured_use(&mut self, n: &str, v: Value, b: &Binding, span: Span, callee: bool, member: bool) -> Result<Out> {
        let n = if n == crate::lower::COMMONJS_THIS { "this" } else { n };
        let home_receiver = self.home_receiver.take();
        if b.mutable && b.module_level && !self.javascript_module(self.fx.as_ref().expect("fn").module) {
            return err_help(
                span,
                format!("hooks can't read `{n}`: it's a module-level `let`"),
                "make it a `const`; each request starts fresh in PHP",
            );
        }
        match &v {
            Value::Class(class) => self.class_value(class),
            Value::Prototype(class) => {
                let out = self.class_value(class)?;
                if out.ty != Ty::Dynamic {
                    return err_help(
                        span,
                        format!("`{}.prototype` only works in imported JavaScript", class.class.name),
                        "check instances with instanceof, and members with `\"name\" in instance`",
                    );
                }
                Ok(Out::atom(format!("{}->prototype()", out.php), Ty::Dynamic))
            }
            Value::Closure(c) if c.has_props() && !callee => err_help(
                span,
                format!("`{n}` is a function with properties, which can't be used as a value in PHP"),
                format!(
                    "call it (`{n}(...)`) or read its properties directly (`{n}.{}`); a PHP closure can't carry properties",
                    c.props.borrow().keys().next().map_or("prop", String::as_str)
                ),
            ),
            Value::Closure(c) => {
                let key = closure_key(c);
                let home = self.method_home(c);
                if let Some(home) = &home
                    && home_receiver != Some(Rc::as_ptr(home) as usize)
                {
                    let method = n.rsplit('.').next().unwrap_or(n);
                    return Err(Diag::new(
                        span,
                        format!("SpacePress code doesn't support using `{n}` apart from the object literal that defines it"),
                    )
                    .code(crate::diag::Code::Unsupported)
                    .help(format!(
                        "`{method}` reads `this`, which is typed as that object, so call it on the object, e.g. `obj.{method}()`; to call it with another receiver, declare its `this`, e.g. `{method}(this: {{ count: number }})`"
                    )));
                }
                let helper_key = (self.owner(), key, self.fx().db_mode);
                if let Some(diag) = self.failed_helpers.get(&helper_key) {
                    return Err(diag.clone());
                }
                let name = match self.helpers.get(&helper_key) {
                    Some(n) => n.clone(),
                    None => {
                        let name = self.unique_name(c.func.name.as_deref().unwrap_or(n));
                        if let Err(diag) = self.attempt(|this| {
                            this.helpers.insert(helper_key, name.clone());
                            match &home {
                                Some(home) => this.compile_method_now(c, home, &name, n, b, span),
                                None => this.compile_helper_now(c, &name, None),
                            }
                        }) {
                            self.failed_helpers.insert(helper_key, diag.clone());
                            return Err(diag);
                        }
                        name
                    }
                };
                let caller = self.current.clone();
                self.calls.entry(caller).or_default().insert(name.clone());
                let ty = match self.helper_types.get(&key) {
                    Some(ty) => Some(ty.clone()),
                    // Resolving the helper's annotations can compile a class that calls it before
                    // compile_function publishes its signature. The class now has its field types.
                    None => self.declared_signature(&c.func)?,
                };
                let Some(ty) = ty else {
                    return err_help(
                        span,
                        format!("`{n}` calls itself, so it needs a return type"),
                        format!("annotate it: `function {n}(...): number`"),
                    );
                };
                let wrapper = match self.helper_values.get(&(self.owner(), key)) {
                    Some(wrapper) => wrapper.clone(),
                    None => {
                        let wrapper = self.unique_name(&format!("{name}_value"));
                        self.helper_values.insert((self.owner(), key), wrapper.clone());
                        // A helper that reads `this` takes its receiver first: its value binds it.
                        let receives_this = receives_this(&c.func);
                        let callable = format!("\\Closure::fromCallable('\\\\SpacePressApp\\\\{name}')");
                        let callable = if receives_this {
                            format!("\\SpacePress\\Js::receiverFunction({callable})")
                        } else {
                            callable
                        };
                        let _ = writeln!(
                            self.output,
                            "{}function {wrapper}(): \\Closure {{\n\tstatic $f;\n\treturn $f ??= {callable};\n}}\n",
                            php_function_doc(&format!("Return the shared callable for `{name}`."), "", "\\Closure"),
                        );
                        wrapper
                    }
                };
                let mut out = Out::atom(
                    format!("\\SpacePressApp\\{wrapper}()"),
                    if self.javascript_module(c.func.module) {
                        Ty::Dynamic
                    } else {
                        ty
                    },
                );
                // A direct call skips the wrapper, so a helper that reads `this` receives undefined
                // explicitly, as a plain call does in strict mode.
                out.helper = Some(if receives_this(&c.func) {
                    format!("\\SpacePressApp\\{name}(\\SpacePress\\JsUndefined::Value, ")
                } else {
                    format!("\\SpacePressApp\\{name}(")
                });
                Ok(out)
            }
            Value::Collection(c) => {
                let t = self.table_of(c, span)?;
                Ok(Out::atom(php_str(&t), Ty::Collection(t)))
            }
            Value::Builtin(Builtin::Db) => {
                if !self.fx().db_mode.allows_read() {
                    return Err(Diag::new(span, "field access rules can't query the database")
                        .code(crate::diag::Code::AccessQuery)
                        .help("return a boolean from field access rules without querying"));
                }
                let cap = if self.fx().db_mode == DbMode::ReadOnly {
                    types::DbCap::SystemReadOnly
                } else {
                    types::DbCap::Full
                };
                Ok(Out::atom("\\SpacePress\\db()", Ty::Db(cap)))
            }
            Value::Asset(file) => Ok(Out::atom(
                format!("\\SpacePress\\Assets::url({})", php_str(file)),
                Ty::Str,
            )),
            Value::Env(name) => {
                if reserved_env_name(name) {
                    return reserved_env_error(span, name);
                }
                self.uses("env", name.to_string(), span);
                Ok(Out::atom(
                    format!("\\SpacePress\\Env::get({})", php_str(name)),
                    Ty::Str.nullable(),
                ))
            }
            Value::Builtin(Builtin::Env) => err_help(
                span,
                "env() is a config reference for webhooks, signatures and upload credentials",
                "read runtime variables in handlers with `process.env.NAME`",
            ),
            Value::Builtin(
                Builtin::Once | Builtin::ParseCsv | Builtin::ParseMinorUnits | Builtin::FormatMinorUnits,
            ) => err_help(
                span,
                format!("`{n}` can't be used as a value"),
                format!("call it directly: `{n}(...)`"),
            ),
            Value::Builtin(Builtin::NodeModule(module, export)) => Ok(self.node_value(*module, *export)),
            Value::Builtin(Builtin::Mail) => err_help(
                span,
                "`mail` can't be used as a value",
                "call `mail.send({ to, subject, text })` directly",
            ),
            Value::Builtin(Builtin::Connectors) => err_help(
                span,
                "`connectors` can't be used as a value",
                "call `connectors.call(role, tool, args?)` or `connectors.enqueue(role, tool, args?, opts?)` directly",
            ),
            Value::Builtin(Builtin::WpFunction(name)) => err_help(
                span,
                format!("`{name}` from \"spacepress/server/wp\" can't be used as a value"),
                format!("call it directly: `{name}(...)`"),
            ),
            Value::Builtin(Builtin::Abilities) => err_help(
                span,
                "`abilities` can't be used as a value",
                "call `abilities.call(\"vendor/name\", input)` directly",
            ),
            Value::Job(_) => err_help(
                span,
                format!("`{n}` is a job: it runs on the queue, not as a function"),
                format!("queue it with `{n}.enqueue({{ ... }})`"),
            ),
            Value::Builtin(Builtin::HttpError) => err(span, "use `throw new HttpError(status, code, message)`"),
            Value::Builtin(Builtin::Static("Number", method)) if method.as_ref() == "isFinite" => {
                Ok(number_is_finite_function())
            }
            Value::Builtin(Builtin::Global("Boolean")) => Ok(boolean_function()),
            Value::FileBucket(b) => {
                let Some(name) = b.name.get() else {
                    return err_help(
                        span,
                        format!("`{n}` is a file bucket that isn't exported"),
                        "export it from `spacepress.config.ts` or under `sp/`: `export const inbox = files({ ... })`",
                    );
                };
                if !self.schema.files.contains_key(name) {
                    return err(span, format!("unknown file bucket `{name}`"));
                }
                Ok(Out::atom(php_str(name), Ty::FileBucket(name.clone())))
            }
            Value::Builtin(_)
            | Value::Column(_)
            | Value::ColRef(_)
            | Value::Action(_)
            | Value::Plugin(_)
            | Value::Screen(_)
            | Value::Bound(..) => err(
                span,
                format!("`{n}` is {}, which only exists while the config is built", v.describe()),
            ),
            Value::Coll(c) => {
                let key = (self.owner(), 3, Rc::as_ptr(c) as *const () as usize);
                let name = if let Some(name) = self.data_helpers.get(&key) {
                    name.clone()
                } else {
                    let name = self.unique_name("captured_collection");
                    let body = self.attempt(|this| {
                        this.data_helpers.insert(key, name.clone());
                        let mut body = format!(
                            "function {name}(): \\SpacePress\\{} {{\n\tstatic $value;\n\tif ($value === null) {{\n\t\t$value = new \\SpacePress\\{0}();\n",
                            if c.set { "JsSet" } else { "JsMap" }
                        );
                        for (k, v) in &c.entries {
                            validate_captured_data(k, span, &mut HashSet::new())?;
                            validate_captured_data(v, span, &mut HashSet::new())?;
                            let k = this.captured_data(k)?;
                            if c.set {
                                let _ = writeln!(body, "\t\t$value->add({k});");
                            } else {
                                let v = this.captured_data(v)?;
                                let _ = writeln!(body, "\t\t$value->set({k}, {v});");
                            }
                        }
                        body.push_str("\t}\n\treturn $value;\n}\n\n");
                        Ok(body)
                    })?;
                    self.output.push_str(&body);
                    name
                };
                let javascript = self.javascript_module(self.fx.as_ref().expect("fn").module);
                let ty = match self.declared_type(b, javascript)? {
                    Some(ty) => ty,
                    None => {
                        let keys = Ty::union(c.entries.iter().map(|(k, _)| widen_fresh_literals(&ty_of_data(k))));
                        let values = Ty::union(c.entries.iter().map(|(_, v)| widen_fresh_literals(&ty_of_data(v))));
                        if c.entries.is_empty() {
                            return err_help(
                                span,
                                format!("`{n}` is an empty collection without a type"),
                                "annotate it, for example `const seen: Set<string> = new Set()`",
                            );
                        }
                        if c.set {
                            Ty::SetOf(Box::new(keys))
                        } else {
                            Ty::MapOf(Box::new(keys), Box::new(values))
                        }
                    }
                };
                Ok(Out::atom(format!("\\SpacePressApp\\{name}()"), ty))
            }
            Value::Symbol(symbol) => {
                self.require_javascript_symbols(span)?;
                let php = self.symbol_php(symbol);
                Ok(Out::atom(php, Ty::Dynamic))
            }
            Value::Weak(weak) => {
                let kind = if weak.set { "WeakSet" } else { "WeakMap" };
                if !self.javascript_module(self.fx.as_ref().expect("fn").module) {
                    return err_help(
                        span,
                        format!("`{n}` is a {kind}, which TypeScript code here can't use"),
                        format!("use the {kind} from imported JavaScript, or key a Record<string, T> by a string id"),
                    );
                }
                let key = (self.owner(), 6, Rc::as_ptr(weak) as usize);
                let name = match self.data_helpers.get(&key) {
                    Some(name) => name.clone(),
                    None => {
                        let name = self.unique_name("captured_weak");
                        self.data_helpers.insert(key, name.clone());
                        let _ = writeln!(
                            self.output,
                            "function {name}(): \\SpacePress\\Js{kind} {{\n\tstatic $value;\n\treturn $value ??= new \\SpacePress\\Js{kind}();\n}}\n"
                        );
                        name
                    }
                };
                Ok(Out::atom(format!("\\SpacePressApp\\{name}()"), Ty::Dynamic))
            }
            Value::Native(native) => {
                if !self.javascript_module(self.fx.as_ref().expect("fn").module)
                    && !crate::eval::TYPED_BINARY_GLOBALS.contains(&native.constructor)
                {
                    return err_help(
                        span,
                        format!("`{n}` is {}, which typed code can't use yet", v.describe()),
                        "use it from imported JavaScript, or pass plain data",
                    );
                }
                let key = (self.owner(), 8, Rc::as_ptr(native) as usize);
                let name = match self.data_helpers.get(&key) {
                    Some(name) => name.clone(),
                    None => {
                        let mut args = Vec::new();
                        for arg in &native.args {
                            args.push(self.captured_data(arg)?);
                        }
                        let args = args.join(", ");
                        let build = match &native.method {
                            None => format!(
                                "\\SpacePress\\Js::dynamicConstruct({}, new \\SpacePress\\JsArray([{args}]))",
                                php_str(native.constructor)
                            ),
                            Some(m) => format!(
                                "\\SpacePress\\Js::dynamicStaticCall({}, {}, new \\SpacePress\\JsArray([{args}]))",
                                php_str(native.constructor),
                                php_str(m)
                            ),
                        };
                        let name = self.unique_name("captured_native");
                        self.data_helpers.insert(key, name.clone());
                        let _ = writeln!(
                            self.output,
                            "function {name}(): object {{\n\tstatic $value;\n\treturn $value ??= {build};\n}}\n"
                        );
                        name
                    }
                };
                Ok(Out::atom(format!("\\SpacePressApp\\{name}()"), Ty::Dynamic))
            }
            Value::BigInt(bi) => Ok(Out::atom(
                format!("\\SpacePress\\JsBigInt::literal({})", php_str(&bi.to_string())),
                if self.javascript_module(self.fx.as_ref().expect("fn").module) {
                    Ty::Dynamic
                } else {
                    Ty::BigInt
                },
            )),
            Value::Error(e) => Ok(Out::atom(
                format!(
                    "new \\SpacePress\\JsError({}, {}, {})",
                    php_str(&e.message),
                    php_str(&e.name),
                    if e.has_message { "true" } else { "false" }
                ),
                if self.javascript_module(self.fx.as_ref().expect("fn").module) {
                    Ty::Dynamic
                } else {
                    Ty::Error
                },
            )),
            Value::Regex(p, f) => {
                let key = (self.owner(), 2, Rc::as_ptr(p) as *const () as usize);
                let name = if let Some(name) = self.data_helpers.get(&key) {
                    name.clone()
                } else {
                    let name = self.unique_name("captured_regex");
                    self.data_helpers.insert(key, name.clone());
                    let _ = writeln!(
                        self.output,
                        "function {name}(): \\SpacePress\\RegExp {{\n\tstatic $value;\n\treturn $value ??= new \\SpacePress\\RegExp({}, {});\n}}\n",
                        php_str(p),
                        php_str(f)
                    );
                    name
                };
                Ok(Out::atom(
                    format!("\\SpacePressApp\\{name}()"),
                    if self.javascript_module(self.fx.as_ref().expect("fn").module) {
                        Ty::Dynamic
                    } else {
                        Ty::Regex
                    },
                ))
            }
            data => {
                // Plain data whose only obstacle is a property attribute gets the attribute error,
                // not the namespace one.
                if let Value::Object(o) = data
                    && o.has_attributes()
                    && o.borrow().values().all(|v| {
                        matches!(v, Value::Accessor(_)) || validate_captured_data(v, span, &mut HashSet::new()).is_ok()
                    })
                {
                    return Err(Diag::new(
                        span,
                        format!("SpacePress code doesn't support using `{n}` as a value: it has a getter, setter, or non-enumerable, read-only or non-configurable property defined with Object.defineProperty"),
                    )
                    .code(crate::diag::Code::Unsupported)
                    .help(ATTRIBUTE_HELP));
                }
                if is_static_namespace(data) {
                    return err_help(
                        span,
                        format!(
                            "`{n}` holds functions, so it exists only while the config is built and can't be used as a value in PHP"
                        ),
                        format!(
                            "call or read its members directly, e.g. `{}`; it can't be passed, stored, spread, iterated or written",
                            namespace_example(n, data)
                        ),
                    );
                }
                validate_captured_data(data, span, &mut HashSet::new())?;
                let javascript = self.javascript_module(self.fx.as_ref().expect("fn").module);
                let ty = match self.declared_type(b, javascript)? {
                    Some(ty) => ty,
                    None => inferred_binding_type(&ty_of_data(data), member),
                };
                let ty = self.effects.captured_data_type(data, &ty);
                Ok(Out::atom(self.captured_data(data)?, ty))
            }
        }
    }

    /// A captured binding's declared type. An import carries the type its module declared; when
    /// that type is one compiled code can't resolve (`React.CSSProperties`, `any`), the value's
    /// own type stands in, as it did before imports carried types. A local declaration's type is
    /// always resolved, so a bad one is an error.
    fn declared_type(&mut self, b: &Binding, javascript: bool) -> Result<Option<Ty>> {
        if javascript {
            return Ok(Some(Ty::Dynamic));
        }
        let Some((ann, module)) = &b.ann else { return Ok(None) };
        match self.resolve_runtime_ann(ann, *module) {
            Ok(ty) => Ok(Some(ty)),
            Err(_) if *module != self.fx.as_ref().expect("fn").module => Ok(None),
            Err(e) => Err(e),
        }
    }

    /// The build-time value at the end of `e` when `e` is a captured binding or a static
    /// member chain from one. Locals and other expressions are None.
    fn static_receiver(&mut self, e: &Expr) -> Result<Option<(String, Value, Binding)>> {
        match &e.kind {
            ExprKind::Ident(n) => Ok(match self.resolve(n, e.span) {
                Ok(Resolved::Value(v, b)) => Some((n.clone(), v, b)),
                _ => None,
            }),
            ExprKind::Member {
                obj, prop, prop_span, ..
            } => self.static_member(obj, prop, *prop_span),
            _ => Ok(None),
        }
    }

    /// `obj.prop` resolved at compile time when `obj` is a static namespace (see
    /// `is_static_namespace`). The namespace is never built in PHP, so its members are constant.
    fn static_member(&mut self, obj: &Expr, prop: &str, prop_span: Span) -> Result<Option<(String, Value, Binding)>> {
        let Some((path, receiver, binding)) = self.static_receiver(obj)? else {
            return Ok(None);
        };
        if !is_static_namespace(&receiver) {
            return Ok(None);
        }
        let path = format!("{path}.{prop}");
        let (own, function) = match &receiver {
            Value::Object(o) => (o.borrow().get(prop).cloned(), false),
            Value::Closure(c) => (c.props.borrow().get(prop).cloned(), true),
            _ => unreachable!("static namespaces are objects or functions"),
        };
        let value = match own {
            Some(Value::Accessor(_)) => {
                return Err(Diag::new(
                    prop_span,
                    format!("SpacePress code doesn't support reading `{path}`, a getter defined while the module was evaluated"),
                )
                .code(crate::diag::Code::Unsupported)
                .help("compiled code reads build-time objects as constants, and a getter must run on every read; assign the value as a plain property instead"));
            }
            Some(value) => value,
            None if function && crate::value::FUNCTION_BUILTIN_PROPERTIES.contains(&prop) => {
                return err_help(
                    prop_span,
                    format!("`{path}` isn't supported on a function with properties"),
                    "function `name`, `length`, `prototype` and `Function.prototype` members aren't modeled; read a property you assigned",
                );
            }
            None if !function && crate::builtins::contract("object", prop).is_some() => {
                if matches!(&receiver, Value::Object(o) if o.null_prototype()) {
                    // A `__proto__: null` object inherits nothing.
                    return Ok(Some((path, Value::Undef, Binding { ann: None, ..binding })));
                }
                return err_help(
                    prop_span,
                    format!("`{path}` reads an inherited property, which isn't supported"),
                    "read an own property of the object",
                );
            }
            None if !self.javascript_module(self.fx.as_ref().expect("fn").module) => {
                let keys: Vec<String> = match &receiver {
                    Value::Object(o) => o.borrow().keys().cloned().collect(),
                    Value::Closure(c) => c.props.borrow().keys().cloned().collect(),
                    _ => unreachable!(),
                };
                let mut d = Diag::new(prop_span, format!("`{path}` doesn't exist"));
                if let Some(s) = suggest(prop, keys.iter().map(String::as_str)) {
                    d = d.help(format!("did you mean `{s}`?"));
                }
                return Err(d);
            }
            None => Value::Undef,
        };
        Ok(Some((path, value, Binding { ann: None, ..binding })))
    }

    /// The PHP expression for a build-time symbol: registered and well-known symbols by name,
    /// others as one per-request static per allocation.
    pub(super) fn symbol_php(&mut self, symbol: &Rc<SymbolVal>) -> String {
        match &**symbol {
            SymbolVal::Registered(key) => format!("\\SpacePress\\JsSymbol::for({})", php_str(key)),
            SymbolVal::WellKnown(name) => format!("\\SpacePress\\JsSymbol::wellKnown({})", php_str(name)),
            SymbolVal::Unique(description) => {
                let key = (self.owner(), 5, Rc::as_ptr(symbol) as usize);
                let name = match self.data_helpers.get(&key) {
                    Some(name) => name.clone(),
                    None => {
                        let name = self.unique_name("captured_symbol");
                        self.data_helpers.insert(key, name.clone());
                        let description = description.as_deref().map(php_str).unwrap_or_default();
                        let _ = writeln!(
                            self.output,
                            "function {name}(): \\SpacePress\\JsSymbol {{\n\tstatic $value;\n\treturn $value ??= \\SpacePress\\JsSymbol::create(new \\SpacePress\\JsArray([{description}]));\n}}\n"
                        );
                        name
                    }
                };
                format!("\\SpacePressApp\\{name}()")
            }
        }
    }

    fn captured_data(&mut self, value: &Value) -> Result<String> {
        let owner = self.owner();
        let (key, array) = match value {
            Value::Array(a) => ((owner, 0, Rc::as_ptr(a) as usize), true),
            Value::Object(o) => ((owner, 1, Rc::as_ptr(o) as usize), false),
            _ => {
                return Ok(match value {
                    Value::Undef => "\\SpacePress\\JsUndefined::Value".into(),
                    Value::Null => "null".into(),
                    Value::Bool(b) => b.to_string(),
                    Value::Num(n) => php_number(*n),
                    Value::Str(s) => php_str(s),
                    Value::Asset(file) => format!("\\SpacePress\\Assets::url({})", php_str(file)),
                    _ => unreachable!("validated captured scalar"),
                });
            }
        };
        if let Some(name) = self.data_helpers.get(&key) {
            return Ok(format!("\\SpacePressApp\\{name}()"));
        }
        let name = self.unique_name("captured");
        self.data_helpers.insert(key, name.clone());
        let fields: Vec<(String, Value)> = match value {
            Value::Array(a) => a
                .borrow()
                .iter()
                .enumerate()
                .map(|(i, v)| (i.to_string(), v.clone()))
                .collect(),
            Value::Object(o) => o.borrow().iter().map(|(k, v)| (php_str(k), v.clone())).collect(),
            _ => unreachable!(),
        };
        let class = if array { "JsArray" } else { "JsObject" };
        let storage = if array { "a" } else { "p" };
        let arguments = match value {
            Value::Object(o) if o.null_prototype() => "nullPrototype: true",
            _ => "",
        };
        let mut body = format!(
            "/**\n * Return a value the app's configuration captured.\n *\n * @return \\SpacePress\\{class}\n */\nfunction {name}(): \\SpacePress\\{class} {{\n\tstatic $value;\n\tif (null === $value) {{\n\t\t$value = new \\SpacePress\\{class}({arguments});\n"
        );
        for (key, value) in fields {
            let value = self.captured_data(&value)?;
            let _ = writeln!(body, "\t\t$value->{storage}[{key}] = {value};");
        }
        if self.ev.is_module_namespace(value) {
            body.push_str("\t\t$value->freeze();\n");
        }
        body.push_str("\t}\n\treturn $value;\n}\n\n");
        self.output.push_str(&body);
        Ok(format!("\\SpacePressApp\\{name}()"))
    }

    /// The per-request object behind a read of `obj` when `obj` is, or sits inside, a static
    /// namespace object that has a method reading `this`. Those methods may write its fields, so
    /// reads go to that object rather than to the build-time constant.
    fn stateful_namespace(&mut self, obj: &Expr) -> Result<Option<String>> {
        if let Some((_, Value::Object(o), _)) = self.static_receiver(obj)? {
            // A module namespace's functions can't take it as `this` (see `receiver_value`), so
            // its fields keep their build-time values.
            if self
                .ev
                .namespace_imports
                .contains(&(Rc::as_ptr(&o) as *const () as usize))
            {
                return Ok(None);
            }
            let stateful = o
                .borrow()
                .values()
                .any(|v| matches!(v, Value::Closure(c) if receives_this(&c.func)));
            if stateful {
                return self.receiver_object(obj).map(Some);
            }
        }
        let ExprKind::Member { obj: inner, prop, .. } = &obj.kind else {
            return Ok(None);
        };
        Ok(self
            .stateful_namespace(inner)?
            .map(|outer| format!("\\SpacePress\\Js::dynamicGet({outer}, {})", php_str(prop))))
    }

    /// A static namespace materialized as the receiver of a method that reads `this`.
    fn receiver_object(&mut self, obj: &Expr) -> Result<String> {
        let Some((path, value, binding)) = self.static_receiver(obj)? else {
            let recv = self.expr(obj)?;
            return Ok(self.finish_value(recv, obj.span)?.php);
        };
        self.receiver_value(&path, &value, &binding, obj.span)
    }

    /// One per-request PHP object for a build-time namespace object: data properties become their
    /// captured values, function members their callable values, and nested namespace objects
    /// their own receivers, so `this.a.b` and `ns.a.b` read the same object.
    fn receiver_value(&mut self, path: &str, value: &Value, binding: &Binding, span: Span) -> Result<String> {
        let Value::Object(o) = value else {
            return err_help(
                span,
                format!("`{path}` can't be the receiver of a method that reads `this`"),
                "call the method on a plain object",
            );
        };
        if self.ev.is_module_namespace(value) {
            return Err(Diag::new(
                span,
                format!("SpacePress code doesn't support calling a function that reads `this` through the module namespace `{path}`"),
            )
            .code(crate::diag::Code::Unsupported)
            .help(
                "JavaScript binds the frozen namespace object as `this`, which PHP can't build; export an object that holds the function (`export const api = { f }`) and call `api.f()`, or stop reading `this` in the function",
            ));
        }
        if o.has_attributes() {
            return Err(Diag::new(
                span,
                format!("SpacePress code doesn't support `{path}` as a method receiver: it has properties defined with Object.defineProperty"),
            )
            .code(crate::diag::Code::Unsupported)
            .help(ATTRIBUTE_HELP));
        }
        let key = (self.owner(), 7, Rc::as_ptr(o) as usize);
        if let Some(name) = self.data_helpers.get(&key) {
            return Ok(format!("\\SpacePressApp\\{name}()"));
        }
        let name = self.unique_name("receiver");
        let fields: Vec<(String, Value)> = o.borrow().iter().map(|(k, v)| (k.clone(), v.clone())).collect();
        let arguments = if o.null_prototype() { "nullPrototype: true" } else { "" };
        let body = self.attempt(|this| {
            this.data_helpers.insert(key, name.clone());
            let mut body = format!(
                "function {name}(): \\SpacePress\\JsObject {{\n\tstatic $value;\n\tif ($value === null) {{\n\t\t$value = new \\SpacePress\\JsObject({arguments});\n"
            );
            for (key, member) in fields {
                let member_path = format!("{path}.{key}");
                // Every member gets its run-time form or a compile error: a dropped field would read
                // as undefined through `this`.
                let php = if matches!(member, Value::Object(_)) && is_static_namespace(&member) {
                    this.receiver_value(&member_path, &member, binding, span)?
                } else if matches!(&member, Value::Closure(c) if c.has_props()) {
                    // A PHP closure can't carry properties, so `this.{key}.prop` would read undefined.
                    return Err(Diag::new(
                        span,
                        format!("SpacePress code doesn't support a function with properties (`{member_path}`) in an object whose methods read `this`"),
                    )
                    .code(crate::diag::Code::Unsupported)
                    .help(format!(
                        "the object is built in PHP as its methods' `this`, and a PHP function can't carry properties; move `{key}` out of `{path}`, or keep its properties in a plain object field"
                    )));
                } else {
                    this.home_receiver = Some(Rc::as_ptr(o) as usize);
                    this.captured_use(&member_path, member, binding, span, true, true)
                        .map_err(|d| {
                            if d.help.is_some() {
                                return d;
                            }
                            let help = format!(
                                "a method of `{path}` reads `this`, so the whole object is built in PHP; move `{key}` out of `{path}` or stop reading `this`"
                            );
                            d.help(help)
                        })?
                        .php
                };
                let _ = writeln!(body, "\t\t$value->p[{}] = {php};", php_str(&key));
            }
            body.push_str("\t}\n\treturn $value;\n}\n\n");
            Ok(body)
        })?;
        self.output.push_str(&body);
        Ok(format!("\\SpacePressApp\\{name}()"))
    }

    /// The object literal a TypeScript method that reads an untyped `this` was written in, when
    /// the literal was built while the config was evaluated (see `Evaluator::method_homes`).
    fn method_home(&self, c: &Rc<Closure>) -> Option<Obj> {
        let f = &c.func;
        if !receives_this(f) || f.params.first().is_some_and(|p| p.ann.is_some()) || self.javascript_module(f.module) {
            return None;
        }
        self.ev.method_homes.get(&closure_key(c)).map(|(_, home)| home.clone())
    }

    /// Compiles a module-level literal's method with `this` typed as its object, as
    /// `method_with_this` does for a literal inside a function: its fields, plus the sibling
    /// methods typed so far (annotated or compiled), plus the siblings it reads through `this`
    /// (`Func::this_reads`), each compiled first. A sibling still being typed (a cycle without
    /// return types) is left out, and the refusal names the annotation that breaks the cycle.
    fn compile_method_now(
        &mut self,
        c: &Rc<Closure>,
        home: &Obj,
        name: &str,
        path: &str,
        b: &Binding,
        span: Span,
    ) -> Result<()> {
        let typing = (self.owner(), closure_key(c));
        self.typing_this.insert(typing);
        let outer_failures = std::mem::take(&mut self.failed_helpers);
        let home_path = path.rsplit_once('.').map_or(path, |(home, _)| home);
        let binding = Binding { ann: None, ..b.clone() };
        let result = self
            .home_this_type(home, home_path, &c.func.this_reads, &binding, span, &mut Vec::new())
            .and_then(|(this, left_out)| {
                self.compile_helper_now(c, name, Some(this)).map_err(|d| {
                    let method = path.rsplit('.').next().unwrap_or(path);
                    this_cycle_help(
                        d,
                        method,
                        &c.func,
                        left_out.iter().map(String::as_str),
                        |key| match home.borrow().get(key) {
                            Some(Value::Closure(c)) => Some(c.func.clone()),
                            _ => None,
                        },
                    )
                })
            });
        self.typing_this.remove(&typing);
        self.failed_helpers = outer_failures;
        result
    }

    /// The type of `home` as a method's `this`, and the keys left out because their method is
    /// still being typed. `reads` names the members the method reads through `this`.
    fn home_this_type(
        &mut self,
        home: &Obj,
        path: &str,
        reads: &[ThisRead],
        binding: &Binding,
        span: Span,
        seen: &mut Vec<usize>,
    ) -> Result<(Ty, Vec<String>)> {
        seen.push(Rc::as_ptr(home) as usize);
        let members: Vec<(String, Value)> = home.borrow().iter().map(|(k, v)| (k.clone(), v.clone())).collect();
        let mut fields = IndexMap::new();
        let mut left_out = Vec::new();
        let whole = reads.iter().any(|read| matches!(read, ThisRead::Whole));
        for (key, member) in members {
            let named = reads
                .iter()
                .any(|read| matches!(read, ThisRead::Field(name) if name == &key));
            let needed = named || whole;
            let member_path = format!("{path}.{key}");
            let ty = match &member {
                Value::Closure(c) => {
                    if let Some(ty) = self.helper_types.get(&closure_key(c)).cloned() {
                        Some(ty)
                    } else if let Some(ty) = self.declared_signature(&c.func)? {
                        Some(ty)
                    } else if needed && !self.typing_this.contains(&(self.owner(), closure_key(c))) {
                        let built = self.attempt(|this| {
                            this.home_receiver = Some(Rc::as_ptr(home) as usize);
                            this.captured_use(&member_path, member.clone(), binding, span, true, true)
                        });
                        if named {
                            built?;
                        }
                        self.helper_types.get(&closure_key(c)).cloned()
                    } else {
                        None
                    }
                }
                Value::Object(o) if is_static_namespace(&member) => {
                    if seen.contains(&(Rc::as_ptr(o) as usize)) {
                        None
                    } else {
                        // A nested object's methods are compiled when the method reads it.
                        let reads = if needed { &[ThisRead::Whole][..] } else { &[] };
                        Some(self.home_this_type(o, &member_path, reads, binding, span, seen)?.0)
                    }
                }
                _ => match self
                    .ev
                    .method_home_fields
                    .get(&(Rc::as_ptr(home) as usize, key.clone()))
                    .cloned()
                {
                    Some((ann, module)) => Some(self.resolve_runtime_ann(&ann, module)?),
                    // `receiver_value` builds every member in PHP, so a member that can't be
                    // built is refused here, the first time it is compiled, never dropped.
                    None => Some(
                        self.attempt(|this| this.captured_use(&member_path, member.clone(), binding, span, false, true))
                            .map_err(|d| {
                                if d.help.is_some() {
                                    return d;
                                }
                                d.help(format!(
                                    "a method of `{path}` reads `this`, so the whole object is built in PHP; move `{key}` out of `{path}` or stop reading `this`"
                                ))
                            })?
                            .ty,
                    ),
                },
            };
            match ty {
                Some(ty) => {
                    fields.insert(key, (widen_fresh_literals(&ty), false));
                }
                None => left_out.push(key),
            }
        }
        seen.pop();
        Ok((Ty::Obj(fields), left_out))
    }

    /// Builds a helper, class or captured-value helper so that a refusal registers nothing.
    /// Narrowing and path typing compile an expression only for its type and drop the error. If a
    /// failed build kept a name, signature or class it added, including a nested helper that
    /// compiled fine but names the failed class, the real compile would reuse it: the refusal
    /// would be lost, or a later read would find a class id that was never finished.
    fn attempt<T>(&mut self, build: impl FnOnce(&mut Self) -> Result<T>) -> Result<T> {
        fn keys<K: Clone + Eq + std::hash::Hash, V>(map: &HashMap<K, V>) -> HashSet<K> {
            map.keys().cloned().collect()
        }
        let classes = keys(&self.classes);
        let class_ids = keys(&self.class_ids);
        let helpers = keys(&self.helpers);
        let helper_types = keys(&self.helper_types);
        let helper_values = keys(&self.helper_values);
        let data_helpers = keys(&self.data_helpers);
        let output_len = self.output.len();
        let uses_len = self.uses.len();
        let wp_uses_len = self.wordpress_uses.len();
        let uses_jobs = self.uses_jobs;
        let used_names = self.used_names.clone();
        // These records are read after compilation. Stage additions without copying the call graphs.
        let calls = std::mem::take(&mut self.calls);
        let ability_calls = std::mem::take(&mut self.ability_calls);
        let writes = std::mem::take(&mut self.writes);
        let personal = std::mem::take(&mut self.personal);
        let job_functions = std::mem::take(&mut self.job_functions);
        let route_effects = std::mem::take(&mut self.route_effects);
        let built = build(self);
        for (graph, prior) in [(&mut self.calls, calls), (&mut self.ability_calls, ability_calls)] {
            let added = std::mem::replace(graph, prior);
            if built.is_ok() {
                for (caller, targets) in added {
                    graph.entry(caller).or_default().extend(targets);
                }
            }
        }
        // A discarded helper's name can be reused, so its writes mustn't outlive it.
        let added = std::mem::replace(&mut self.writes, writes);
        if built.is_ok() {
            for (function, records) in added {
                self.writes.entry(function).or_default().extend(records);
            }
        }
        let added = std::mem::replace(&mut self.route_effects, route_effects);
        if built.is_ok() {
            for (name, dependencies) in added.dependencies {
                self.route_effects
                    .dependencies
                    .entry(name)
                    .or_default()
                    .extend(dependencies);
            }
            self.route_effects.private.extend(added.private);
            self.route_effects.literal_markup.extend(added.literal_markup);
        }
        if built.is_err() {
            self.classes.retain(|k, _| classes.contains(k));
            self.class_ids.retain(|k, _| class_ids.contains(k));
            self.helpers.retain(|k, _| helpers.contains(k));
            self.helper_types.retain(|k, _| helper_types.contains(k));
            self.helper_values.retain(|k, _| helper_values.contains(k));
            self.data_helpers.retain(|k, _| data_helpers.contains(k));
            self.output.truncate(output_len);
            self.uses.truncate(uses_len);
            self.wordpress_uses.truncate(wp_uses_len);
            self.uses_jobs = uses_jobs;
            self.used_names = used_names;
            self.personal = personal;
            self.job_functions = job_functions;
        } else {
            self.personal.extend(personal);
            self.job_functions.extend(job_functions);
        }
        built
    }

    /// `this`: the type of a module-level literal method's hidden receiver (`compile_method_now`).
    fn compile_helper_now(&mut self, c: &Rc<Closure>, name: &str, this: Option<Ty>) -> Result<()> {
        // Compile the helper before its caller so its return type is known.
        let db_mode = self.fx().db_mode;
        let saved_out = std::mem::take(&mut self.output);
        let saved_fx = self.fx.take();
        let saved_this = std::mem::replace(&mut self.implicit_this, this);
        // A helper is compiled once and reused by every caller, so it never takes on its first
        // caller's `"use client"` analysis: a server component a client component renders stays
        // a server component.
        let saved_client = self.client.take();
        let r = self.compile_function(c, name, None, None, db_mode);
        self.client = saved_client;
        self.implicit_this = saved_this;
        self.fx = saved_fx;
        let helper_src = std::mem::replace(&mut self.output, saved_out);
        self.output.push_str(&helper_src);
        r
    }

    fn closure_expr(&mut self, f: &Rc<Func>) -> Result<Out> {
        self.closure_with_types(f, None)
    }

    fn initialize_parameter(&mut self, parameter: &Param, php: &str, ty: &Ty, indent: usize) -> Result<(Ty, String)> {
        let read = self.effects.parameter_type(parameter.pat.span(), ty);
        let Some(default) = &parameter.default else {
            return Ok((read, String::new()));
        };
        let value = self.expr(default)?;
        if !assignable(&value.ty, ty) {
            return err(
                default.span,
                format!(
                    "this default is {}, but the parameter expects {}",
                    value.ty.describe(),
                    ty.describe()
                ),
            );
        }
        let present = defined_type(&read);
        let initialized = if assignable(&value.ty, &present) {
            present
        } else {
            Ty::union([present, value.ty])
        };
        let initialization = format!(
            "{}if ({php} === \\SpacePress\\JsUndefined::Value) {{ {php} = {}; }}\n",
            pad(indent),
            value.php
        );
        Ok((initialized, initialization))
    }

    fn declare_parameter(&mut self, parameter: &Param, ty: &Ty, body: &mut String, indent: usize) -> Result<String> {
        let Pat::Id(name, _) = &parameter.pat else {
            unreachable!("identifier parameter")
        };
        let php = self.declare_local(name, ty.clone(), true, parameter.pat.span());
        let (read, initialization) = self.initialize_parameter(parameter, &php, ty, indent)?;
        let read = if name == "this" {
            self.constructor_receiver_read(&read)
        } else {
            read
        };
        body.push_str(&initialization);
        let local = self
            .fx()
            .scopes
            .last_mut()
            .expect("scope")
            .get_mut(name)
            .expect("parameter");
        local.ty = read;
        Ok(php)
    }

    fn closure_body(&mut self, f: &Func, param_tys: &[Ty]) -> Result<(String, String)> {
        let arguments = self.javascript_arguments(f, 2)?;
        let mut params = Vec::new();
        let mut body = String::new();
        for (i, p) in f.params.iter().enumerate() {
            if p.rest {
                let Pat::Id(name, _) = &p.pat else {
                    return err(p.span, "rest parameters need a plain name");
                };
                let local_type = if self.javascript_module(f.module) {
                    Ty::Dynamic
                } else {
                    param_tys[i].clone()
                };
                let php = self.declare_local(name, local_type, true, p.pat.span());
                let rest = self.tmp_var();
                params.push(format!("...{rest}"));
                let _ = writeln!(body, "\t\t{php} = new \\SpacePress\\JsArray({rest});");
                continue;
            }
            match &p.pat {
                Pat::Id(_, _) => {
                    let php = self.declare_parameter(p, &param_tys[i], &mut body, 2)?;
                    let default = if self.javascript_module(f.module) {
                        " = \\SpacePress\\JsUndefined::Value"
                    } else {
                        parameter_default_suffix(&f.params[i..], &param_tys[i..f.params.len()])
                    };
                    params.push(format!("{php}{default}"));
                }
                pat => {
                    let tmp = self.tmp_var();
                    params.push(format!(
                        "{tmp}{}",
                        parameter_default_suffix(&f.params[i..], &param_tys[i..f.params.len()])
                    ));
                    let (read, initialization) = self.initialize_parameter(p, &tmp, &param_tys[i], 2)?;
                    body.push_str(&initialization);
                    self.bind_pattern_types(
                        pat,
                        &tmp,
                        BindingTypes {
                            read,
                            constraint: param_tys[i].clone(),
                        },
                        true,
                        &mut body,
                        2,
                    )?;
                }
            }
        }
        body = arguments + &self.javascript_prologue(f, 2)? + &body + &self.generator_prologue(f, 2);
        match &f.body {
            FnBody::Expr(e) => {
                let v = self.expr(e)?;
                let v = self.finish_value(v, e.span)?;
                self.note_return(&v.ty, e.span)?;
                let _ = writeln!(body, "{}return {};", pad(2), v.php);
            }
            FnBody::Block(stmts) => {
                body.push_str(&self.block(stmts, 2)?);
                if self.note_fallthrough(stmts, f.span)? {
                    body.push_str("\t\treturn \\SpacePress\\JsUndefined::Value;\n");
                }
            }
        }
        Ok((params.join(", "), body))
    }

    /// Compiles a callback argument with its parameters typed from context.
    fn callback(&mut self, e: &Expr, params: &[Ty]) -> Result<Out> {
        if let ExprKind::Func(f) = &e.kind {
            return self.closure_with_types(f, Some(params));
        }
        // A named function expression lowers to `(() => { function name() {} return name; })()`;
        // its inner declaration takes the callback's parameter types, as the bare function would.
        if let Some(inner) = named_function_expression(e) {
            let saved = self.named_callback.replace((inner.span, params.to_vec()));
            let v = self.expr(e);
            self.named_callback = saved;
            return v;
        }
        let v = self.expr(e)?;
        let Ty::Fn(declared, _) = &v.ty else {
            return err(e.span, format!("expected a function, got {}", v.ty.describe()));
        };
        self.check_callback_reference(e)?;
        check_callback_parameters(params, declared, e.span)?;
        Ok(checked_function(v))
    }

    fn check_callback_reference(&mut self, e: &Expr) -> Result<()> {
        if let Some((_, Value::Closure(c), _)) = self.static_receiver(e)?
            && receives_this(&c.func)
            && let Some(ann) = c.func.params.first().and_then(|p| p.ann.as_ref())
        {
            let receiver = self.resolve_runtime_ann(ann, c.func.module)?;
            check_callback_receiver(&receiver, e.span)?;
        }
        Ok(())
    }

    /// An object-literal method that reads `this`, compiled with `this` typed as the literal.
    fn method_with_this(&mut self, f: &Rc<Func>, this: Ty) -> Result<Out> {
        let saved = self.implicit_this.replace(this);
        let out = self.closure_with_types(f, None);
        self.implicit_this = saved;
        out
    }

    /// A function's type from its annotations alone: every parameter and the result annotated,
    /// or a function in imported JavaScript. `None` when the body must be compiled to know it.
    fn declared_signature(&mut self, f: &Func) -> Result<Option<Ty>> {
        if self.javascript_module(f.module) {
            let params = f
                .params
                .iter()
                .map(|p| {
                    if p.rest {
                        Ty::Rest(Box::new(Ty::Array(Box::new(Ty::Dynamic))))
                    } else {
                        Ty::Dynamic
                    }
                })
                .collect();
            return Ok(Some(Ty::Fn(params, Box::new(Ty::Dynamic))));
        }
        let (Some(ret), false) = (&f.ret, f.is_async || !f.type_params.is_empty()) else {
            return Ok(None);
        };
        let mut params = Vec::new();
        for p in f.params.iter().skip(usize::from(receives_this(f))) {
            let Some(ann) = &p.ann else { return Ok(None) };
            let ty = parameter_input_type(p, self.resolve_runtime_ann(ann, f.module)?);
            params.push(if p.rest { Ty::Rest(Box::new(ty)) } else { ty });
        }
        let ret = self.resolve_runtime_ann(ret, f.module)?;
        Ok(Some(Ty::Fn(params, Box::new(ret))))
    }

    fn closure_with_types(&mut self, f: &Rc<Func>, params: Option<&[Ty]>) -> Result<Out> {
        let implicit_this = self.implicit_this.take();
        if !f.type_params.is_empty() {
            return err_help(
                f.span,
                "generic runtime functions aren't supported",
                "use a concrete signature, for example function identity(value: string): string",
            );
        }
        let module = f.module;
        let mut param_tys = Vec::new();
        // A receiver function's hidden first parameter is `this`, supplied by the call and never
        // an argument: the callback's argument `i` is its parameter `i + 1`.
        let receiver = usize::from(receives_this(f));
        for (i, p) in f.params.iter().enumerate() {
            let is_this = i < receiver;
            let given = params.filter(|_| !is_this).and_then(|ps| {
                let i = i - receiver;
                if p.rest {
                    Some(Ty::Array(Box::new(Ty::union(
                        ps.iter().skip(i).map(widen_fresh_literals),
                    ))))
                } else {
                    ps.get(i).cloned()
                }
            });
            let implicit_this = implicit_this.as_ref().filter(|_| is_this);
            let t = match (&p.ann, implicit_this) {
                (None, Some(this)) => this.clone(),
                // A callback is called without a receiver it could rely on.
                (None, None) if is_this && params.is_some() => Ty::Unknown,
                (Some(a), _) => {
                    let declared = self.resolve_runtime_ann(a, module)?;
                    // A callback is called without a receiver, so its `this` is undefined.
                    if is_this && params.is_some() {
                        check_callback_receiver(&declared, p.span)?;
                    }
                    if let Some(given) = &given {
                        check_parameter_argument(given, &parameter_input_type(p, declared.clone()), p.span)?;
                    } else if params.is_some() && !is_this && !p.optional && p.default.is_none() {
                        return err(p.span, "this callback parameter is never given a value");
                    }
                    declared
                }
                (None, None) => match given {
                    Some(t) => widen_fresh_literals(&t),
                    None if self.javascript_module(f.module) => {
                        if p.rest {
                            Ty::Array(Box::new(Ty::Dynamic))
                        } else {
                            Ty::Dynamic
                        }
                    }
                    None if is_this => return Err(untyped_this(p.span)),
                    None => return err(p.span, "this callback parameter is never given a value"),
                },
            };
            param_tys.push(parameter_input_type(p, t));
        }
        let mut inner = FnCtx {
            function: f.span,
            scopes: vec![HashMap::new()],
            is_async: f.is_async,
            is_generator: f.is_generator,
            ret: None,
            returns: Vec::new(),
            throws: indexmap::IndexSet::new(),
            diverging: HashSet::new(),
            exhaustive_switches: HashSet::new(),
            loop_bindings: HashSet::new(),
            env: self.fx().env.clone(),
            module,
            php_names: self.fx().php_names.clone(),
            captures: Some(Vec::new()),
            outer: None,
            tmp: 0,
            jumps: Vec::new(),
            pending_labels: Vec::new(),
            conditional_depth: 0,
            db_mode: self.fx().db_mode,
            access: None,
        };
        if f.is_generator && !self.javascript_module(module) {
            return err_help(
                f.span,
                "generators only work in imported JavaScript",
                "return an array, or move the generator into a .js module",
            );
        }
        let predicate = self.function_predicate(f, &param_tys)?;
        if predicate.is_some() {
            inner.ret = Some(Ty::Bool);
        } else if let Some(r) = &f.ret {
            inner.ret = Some(match self.resolve_runtime_ann(r, module)? {
                Ty::Promise(t) if f.is_async => *t,
                t => t,
            });
        }
        let outer = self.fx.take().expect("fn");
        inner.outer = Some(Box::new(outer));
        self.fx = Some(inner);
        let result = self.closure_body(f, &param_tys);
        let mut inner = self.fx.take().expect("inner");
        self.fx = Some(*inner.outer.take().expect("outer"));
        let (params_php, body) = result?;
        let ret = predicate.unwrap_or_else(|| {
            inner
                .ret
                .clone()
                .unwrap_or_else(|| strip_fresh_obj(&Ty::union(inner.returns.clone())))
        });
        let caps = inner.captures.take().unwrap_or_default();
        let uses: Vec<String> = caps
            .iter()
            .map(|(n, m)| format!("{}${n}", if *m { "&" } else { "" }))
            .collect();
        let use_clause = if uses.is_empty() {
            String::new()
        } else {
            format!(" use ({})", uses.join(", "))
        };
        // Single-expression arrows become PHP arrow functions (auto-capture by value).
        let php = match (&f.body, caps.iter().any(|(_, m)| *m)) {
            (FnBody::Expr(e), false) => {
                let ret_line = body
                    .trim()
                    .trim_start_matches("return ")
                    .trim_end_matches(';')
                    .to_string();
                if body.trim().lines().count() == 1 {
                    format!("fn({params_php}) => {ret_line}")
                } else {
                    let marker = self.source_marker(e.span, 2);
                    format!("function ({params_php}){use_clause} {{\n{marker}{body}{}}}", pad(1))
                }
            }
            (FnBody::Expr(e), true) => {
                let marker = self.source_marker(e.span, 2);
                format!("function ({params_php}){use_clause} {{\n{marker}{body}{}}}", pad(1))
            }
            _ => format!("function ({params_php}){use_clause} {{\n{body}{}}}", pad(1)),
        };
        let php = if self.suspends(f) {
            self.suspending_closure(f, php)
        } else {
            php
        };
        // A function reading `this` takes its receiver as a hidden first parameter. Registered as
        // a receiver function, a plain call passes undefined and a method call, `call` or `apply`
        // passes the receiver (Js::receiverFunction).
        let php = if receives_this(f) {
            format!("\\SpacePress\\Js::receiverFunction({php})")
        } else {
            php
        };
        let php = if let Some((keys, descending)) = crate::builtins::sort_key(f) {
            let keys = keys.iter().map(|key| php_str(key)).collect::<Vec<_>>().join(", ");
            format!(
                "\\SpacePress\\Js::sortComparator({php}, [{keys}], {})",
                if descending { "true" } else { "false" }
            )
        } else {
            php
        };
        let ret = if f.is_async { Ty::Promise(Box::new(ret)) } else { ret };
        Ok(Out::atom(
            php,
            Ty::Fn(callable_parameters(f, &param_tys), Box::new(ret)),
        ))
    }

    fn assign(
        &mut self,
        op: Option<AssignOp>,
        target: &Expr,
        value: &Expr,
        span: Span,
        statement: bool,
    ) -> Result<Out> {
        let prototype_receiver = match &target.kind {
            ExprKind::Member { obj, prop, .. } if prop == "__proto__" => Some(obj),
            ExprKind::Index { obj, index, .. } if matches!(&index.kind, ExprKind::Str(key) if key == "__proto__") => {
                Some(obj)
            }
            _ => None,
        };
        if let Some(receiver) = prototype_receiver {
            let own = self
                .argument_constraint(receiver)
                .is_some_and(|ty| matches!(ty.non_null(), Ty::Obj(fields) | Ty::ObjLiteral(fields) if fields.contains_key("__proto__")));
            if !own {
                return err_help(
                    target.span,
                    "prototype mutation isn't supported",
                    "use an ordinary own data property",
                );
            }
        }
        let place = self.place(target)?;
        if op.is_none()
            && !statement
            && let Some(target) = place.target.as_ref()
            && !matches!(target.kind, WriteKind::NativeObject | WriteKind::Private(_))
        {
            let v = self.expr(value)?;
            let v = self.finish_value(v, value.span)?;
            if !assignable(&v.ty, &place.constraint) {
                return err(
                    span,
                    format!(
                        "can't assign {} to something of type {}",
                        v.ty.describe(),
                        place.constraint.describe()
                    ),
                );
            }
            return Ok(Out::atom(
                format!(
                    "\\SpacePress\\Js::{}({}, {}, {})",
                    match target.kind {
                        WriteKind::Dynamic => "dynamicSet",
                        WriteKind::Array => "setAt",
                        WriteKind::Object => "set",
                        WriteKind::NativeObject | WriteKind::Private(_) => unreachable!(),
                    },
                    target.receiver,
                    target.key,
                    v.php
                ),
                v.ty,
            ));
        }
        let (mut steps, read, write) = self.capture_place(place.target, &place.read);
        if let Some(op) = op {
            let old = self.tmp_var();
            steps.push(format!("{old} = {read}"));
            let present = if matches!(op, AssignOp::Bin(_)) {
                match &write {
                    CapturedPlace::Binding(_) | CapturedPlace::Dynamic { .. } | CapturedPlace::Private { .. } => None,
                    CapturedPlace::Array { receiver, key }
                    | CapturedPlace::Object { receiver, key }
                    | CapturedPlace::NativeObject { receiver, key } => {
                        let present = self.tmp_var();
                        steps.push(format!("{present} = \\SpacePress\\Js::has({receiver}, {key})"));
                        Some(present)
                    }
                }
            } else {
                None
            };
            let v = self.expr(value)?;
            let v = self.finish_value(v, value.span)?;
            let (result, ty) = match op {
                AssignOp::Bin(b) => {
                    let mut left = Out::atom(old.clone(), place.read.ty.clone());
                    if let Some(present) = &present
                        && place.constraint.non_null().is_num()
                    {
                        left = Out::atom(
                            format!("({present} ? \\SpacePress\\Js::toNumber({old}) : NAN)"),
                            Ty::Num,
                        );
                    }
                    let right = v.php.clone();
                    let mut result = self.binary(b, left, v, span)?;
                    if b == BinOp::Add
                        && let Some(present) = present
                    {
                        result.php = format!("\\SpacePress\\Js::plus({old}, {right}, !{present})");
                        result.atomic = true;
                    }
                    if !(assignable(&result.ty, &place.constraint) || result.ty.is_num() && place.constraint.is_num()) {
                        return err(
                            span,
                            format!(
                                "can't assign {} to something of type {}",
                                result.ty.describe(),
                                place.constraint.describe()
                            ),
                        );
                    }
                    (Self::write_place(&write, &result.php, statement), result.ty)
                }
                AssignOp::Log(l) => {
                    if !assignable(&v.ty, &place.constraint) {
                        return err(
                            span,
                            format!(
                                "can't assign {} to something of type {}",
                                v.ty.describe(),
                                place.constraint.describe()
                            ),
                        );
                    }
                    let ty = logical_result_type(l, &place.read.ty, &v.ty);
                    let keep = match l {
                        LogOp::Nullish => format!("!\\SpacePress\\Js::isNullish({old})"),
                        LogOp::Or => self.truthy(&Out::atom(old.clone(), place.read.ty)),
                        LogOp::And => format!("!({})", self.truthy(&Out::atom(old.clone(), place.read.ty))),
                    };
                    (
                        format!("({keep} ? {old} : {})", Self::write_place(&write, &v.php, false)),
                        ty,
                    )
                }
            };
            return Ok(Out::new(Self::assignment_sequence(steps, result, statement), ty));
        }
        let v = self.expr(value)?;
        let v = self.finish_value(v, value.span)?;
        if !assignable(&v.ty, &place.constraint) {
            return err(
                span,
                format!(
                    "can't assign {} to something of type {}",
                    v.ty.describe(),
                    place.constraint.describe()
                ),
            );
        }
        Ok(Out::new(
            Self::assignment_sequence(steps, Self::write_place(&write, &v.php, statement), statement),
            v.ty,
        ))
    }

    /// `[a, b] = value` / `({ a, b: c.d = 1, ...rest } = value)`. The value is evaluated once and is
    /// the result. Each leaf runs in JavaScript order: its computed key, then its target reference,
    /// then the read from the value, then its default (only for undefined), then the write.
    fn assign_pattern(&mut self, pattern: &AssignPat, value: &Expr) -> Result<Out> {
        let v = self.expr(value)?;
        let v = self.finish_value(v, value.span)?;
        let source = self.tmp_var();
        let mut steps = vec![format!("{source} = {}", v.php)];
        // Untyped JavaScript reads absent fields as undefined: destructure through checked dispatch.
        let ty = if self.javascript_module(self.fx.as_ref().expect("fn").module) {
            Ty::Dynamic
        } else {
            v.ty.clone()
        };
        self.assign_pattern_steps(pattern, &source, None, &ty, &mut steps)?;
        Ok(Out::new(Self::sequence(steps, source), v.ty))
    }

    /// `pending` is the step that reads this pattern's value into `src`. A leaf target resolves
    /// its reference first, as JavaScript does; a nested pattern reads first.
    fn assign_pattern_steps(
        &mut self,
        pattern: &AssignPat,
        src: &str,
        pending: Option<String>,
        ty: &Ty,
        steps: &mut Vec<String>,
    ) -> Result<()> {
        match pattern {
            AssignPat::Target(target) => self.assign_pattern_leaf(target, None, src, pending, ty, steps),
            AssignPat::Default(inner, default) => {
                if let AssignPat::Target(target) = &**inner {
                    return self.assign_pattern_leaf(target, Some(default), src, pending, ty, steps);
                }
                steps.extend(pending);
                let (value, ty) = self.assign_pattern_default(default, src, ty, steps)?;
                self.assign_pattern_steps(inner, &value, None, &ty, steps)
            }
            AssignPat::Obj { props, rest, span } => {
                steps.extend(pending);
                if ty.is_nullable() && *ty != Ty::Dynamic {
                    return err(*span, format!("can't destructure {}: it might be null", ty.describe()));
                }
                let object = self.tmp_var();
                steps.push(format!("{object} = \\SpacePress\\Js::requirePresent({src})"));
                let mut keys = Vec::new();
                let mut literal_keys: Vec<Option<String>> = Vec::new();
                for (key, p) in props {
                    let mut computed_literal = None;
                    let (key_php, field_ty) = match key {
                        PropKey::Static(k) => {
                            let field = if *ty == Ty::Dynamic {
                                Some(Ty::Dynamic)
                            } else {
                                ty.non_null().field(k).map(|(t, optional)| {
                                    if optional || matches!(ty.non_null(), Ty::Map(_)) {
                                        Ty::union([t, Ty::Undefined])
                                    } else {
                                        t
                                    }
                                })
                            };
                            let Some(field) = field else {
                                return Err(self.no_field(ty, k, p.span()));
                            };
                            (php_str(k), field)
                        }
                        PropKey::Computed(k) => {
                            let key = self.expr(k)?;
                            let key = self.finish_value(key, k.span)?;
                            let tmp = self.tmp_var();
                            steps.push(format!("{tmp} = \\SpacePress\\Js::key({})", key.php));
                            let literal = match &key.ty {
                                Ty::StrLit(s) | Ty::FreshStrLit(s) => Some(s.clone()),
                                _ => None,
                            };
                            computed_literal = literal.clone();
                            let field = match ty.non_null() {
                                Ty::Dynamic => Ty::Dynamic,
                                Ty::Map(t) => Ty::union([*t, Ty::Undefined]),
                                fields @ (Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Instance(..)) if literal.is_some() => {
                                    let name = literal.expect("literal key");
                                    let Some((t, optional)) = fields.field(&name) else {
                                        return Err(self.no_field(ty, &name, k.span));
                                    };
                                    if optional { Ty::union([t, Ty::Undefined]) } else { t }
                                }
                                other => {
                                    return err(
                                        k.span,
                                        format!(
                                            "a computed destructuring key needs an open map, not {}",
                                            other.describe()
                                        ),
                                    );
                                }
                            };
                            (tmp, field)
                        }
                    };
                    keys.push(key_php.clone());
                    literal_keys.push(match key {
                        PropKey::Static(k) => Some(k.clone()),
                        PropKey::Computed(_) => computed_literal.clone(),
                    });
                    let read = self.tmp_var();
                    let access = if *ty == Ty::Dynamic {
                        format!("\\SpacePress\\Js::dynamicGet({object}, {key_php})")
                    } else if ty
                        .non_null()
                        .all(|t| matches!(t, Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_)))
                    {
                        stable_object_field(&object, &key_php)
                    } else {
                        format!("\\SpacePress\\Js::dataGet({object}, {key_php})")
                    };
                    let pending = format!("{read} = {access}");
                    self.assign_pattern_steps(p, &read, Some(pending), &field_ty, steps)?;
                }
                if let Some(r) = rest {
                    let value = self.tmp_var();
                    let pending = format!("{value} = \\SpacePress\\Js::omit({object}, [{}])", keys.join(", "));
                    let rest_ty = match ty.non_null() {
                        Ty::Obj(f) | Ty::ObjLiteral(f) => Ty::Obj(
                            f.into_iter()
                                .filter(|(k, _)| !literal_keys.iter().flatten().any(|taken| taken == k))
                                .collect(),
                        ),
                        other => other,
                    };
                    self.assign_pattern_steps(r, &value, Some(pending), &rest_ty, steps)?;
                }
                Ok(())
            }
            AssignPat::Arr { elems, rest, span } => {
                steps.extend(pending);
                let element = match ty.non_null() {
                    Ty::Dynamic => None,
                    Ty::Array(t) | Ty::NonEmptyArray(t) => Some(Ty::union([*t, Ty::Undefined])),
                    Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => Some(Ty::union(ts.into_iter().chain([Ty::Undefined]))),
                    _ => return err(*span, format!("can't destructure {} as an array", ty.describe())),
                };
                if ty.is_nullable() && *ty != Ty::Dynamic {
                    return err(*span, format!("can't destructure {}: it might be null", ty.describe()));
                }
                // An array is read live, element by element, as JavaScript's array iterator does,
                // so an earlier target write is seen by later reads. Checked JavaScript may pass any
                // other iterable, which is read once up front.
                let list = self.tmp_var();
                steps.push(match element {
                    None => format!("{list} = \\SpacePress\\Js::dynamicIterableLive({src})"),
                    Some(_) => format!("{list} = {src}"),
                });
                for (i, p) in elems.iter().enumerate() {
                    let Some(p) = p else { continue };
                    let read = self.tmp_var();
                    let el_ty = match (&element, ty.non_null()) {
                        (None, _) => Ty::Dynamic,
                        (Some(_), Ty::Tuple(ts) | Ty::ArrayLiteral(ts)) => ts.get(i).cloned().unwrap_or(Ty::Undefined),
                        (Some(t), _) => t.clone(),
                    };
                    let pending = format!("{read} = \\SpacePress\\Js::dynamicGet({list}, {i})");
                    self.assign_pattern_steps(p, &read, Some(pending), &el_ty, steps)?;
                }
                if let Some(r) = rest {
                    let value = self.tmp_var();
                    let pending = format!("{value} = \\SpacePress\\Js::restFrom({list}, {})", elems.len());
                    let rest_ty = match (&element, ty.non_null()) {
                        (None, _) => Ty::Dynamic,
                        (Some(_), Ty::Tuple(ts) | Ty::ArrayLiteral(ts)) => {
                            Ty::Array(Box::new(Ty::union(ts.into_iter().skip(elems.len()))))
                        }
                        (Some(_), Ty::Array(t) | Ty::NonEmptyArray(t)) => Ty::Array(t),
                        _ => unreachable!("array element type"),
                    };
                    self.assign_pattern_steps(r, &value, Some(pending), &rest_ty, steps)?;
                }
                Ok(())
            }
        }
    }

    fn assign_pattern_default(
        &mut self,
        default: &Expr,
        src: &str,
        ty: &Ty,
        steps: &mut Vec<String>,
    ) -> Result<(String, Ty)> {
        let value = self.tmp_var();
        let d = self.expr(default)?;
        let d = self.finish_value(d, default.span)?;
        steps.push(format!(
            "{value} = ({src} === \\SpacePress\\JsUndefined::Value ? {} : {src})",
            d.php
        ));
        Ok((value, Ty::union([defined_type(ty), d.ty])))
    }

    fn assign_pattern_leaf(
        &mut self,
        target: &Expr,
        default: Option<&Expr>,
        src: &str,
        pending: Option<String>,
        ty: &Ty,
        steps: &mut Vec<String>,
    ) -> Result<()> {
        let place = self.place(target)?;
        let (captured, _, write) = self.capture_place(place.target, &place.read);
        steps.extend(captured);
        steps.extend(pending);
        let (value, ty) = match default {
            Some(default) => self.assign_pattern_default(default, src, ty, steps)?,
            None => (src.to_string(), ty.clone()),
        };
        if !assignable(&ty, &place.constraint) {
            return err(
                target.span,
                format!(
                    "can't assign {} to something of type {}",
                    ty.describe(),
                    place.constraint.describe()
                ),
            );
        }
        steps.push(Self::write_place(&write, &value, false));
        if let ExprKind::Ident(name) = &target.kind {
            self.set_local_ty(name, ty);
        }
        Ok(())
    }

    fn assignment_sequence(mut steps: Vec<String>, result: String, statement: bool) -> String {
        if statement {
            steps.push(result);
            return steps.join(";\n");
        }
        Self::sequence(steps, result)
    }

    fn sequence(mut steps: Vec<String>, result: String) -> String {
        if steps.is_empty() {
            return result;
        }
        let index = steps.len();
        steps.push(result);
        format!("[{}][{index}]", steps.join(", "))
    }

    fn capture_place(&mut self, target: Option<WriteTarget>, read: &Out) -> (Vec<String>, String, CapturedPlace) {
        match target {
            None => (Vec::new(), read.php.clone(), CapturedPlace::Binding(read.php.clone())),
            Some(target) => {
                let receiver = self.tmp_var();
                let key = self.tmp_var();
                let steps = vec![
                    format!("{receiver} = {}", target.receiver),
                    format!("{key} = {}", target.key),
                ];
                let read = match target.kind {
                    WriteKind::Dynamic | WriteKind::Array => format!("\\SpacePress\\Js::dynamicGet({receiver}, {key})"),
                    // Present non-null values skip the checked read; absent keys keep dataGet's semantics.
                    WriteKind::NativeObject => {
                        format!("({receiver}->p[{key}] ?? \\SpacePress\\Js::dataGet({receiver}, {key}))")
                    }
                    WriteKind::Object => format!("\\SpacePress\\Js::dataGet({receiver}, {key})"),
                    WriteKind::Private(ref class) => format!("{class}->privateGet({receiver}, {key})"),
                };
                let write = match target.kind {
                    WriteKind::Private(class) => CapturedPlace::Private { class, receiver, key },
                    WriteKind::Dynamic => CapturedPlace::Dynamic { receiver, key },
                    WriteKind::Array => CapturedPlace::Array { receiver, key },
                    WriteKind::NativeObject => CapturedPlace::NativeObject { receiver, key },
                    WriteKind::Object => CapturedPlace::Object { receiver, key },
                };
                (steps, read, write)
            }
        }
    }

    fn write_place(write: &CapturedPlace, value: &str, statement: bool) -> String {
        match write {
            CapturedPlace::Binding(binding) => {
                if statement {
                    format!("{binding} = {value}")
                } else {
                    format!("({binding} = {value})")
                }
            }
            CapturedPlace::Object { receiver, key } => format!("\\SpacePress\\Js::set({receiver}, {key}, {value})"),
            CapturedPlace::NativeObject { receiver, key } => format!("{receiver}->write_data({key}, {value})"),
            CapturedPlace::Array { receiver, key } => format!("\\SpacePress\\Js::setAt({receiver}, {key}, {value})"),
            CapturedPlace::Dynamic { receiver, key } => {
                format!("\\SpacePress\\Js::dynamicSet({receiver}, {key}, {value})")
            }
            CapturedPlace::Private { class, receiver, key } => {
                format!("{class}->privateSet({receiver}, {key}, {value})")
            }
        }
    }

    fn update(&mut self, target: &Expr, inc: bool, prefix: bool) -> Result<Out> {
        let place = self.place(target)?;
        // Private slots always exist once read; the presence check only applies to properties.
        let property_number = place
            .target
            .as_ref()
            .is_some_and(|t| !matches!(t.kind, WriteKind::Private(_)))
            && place.constraint.non_null().is_num();
        if !property_number && place.read.ty != Ty::Dynamic {
            self.need_num(&place.read, target.span, if inc { "`++`" } else { "`--`" })?;
        }
        let (mut steps, read, write) = self.capture_place(place.target, &place.read);
        let old = self.tmp_var();
        steps.push(format!("{old} = {read}"));
        if place.read.ty == Ty::Dynamic {
            steps.push(format!("{old} = \\SpacePress\\Js::toNumber({old})"));
        }
        if property_number {
            let (CapturedPlace::Array { receiver, key }
            | CapturedPlace::Object { receiver, key }
            | CapturedPlace::NativeObject { receiver, key }) = &write
            else {
                unreachable!()
            };
            steps.push(format!(
                "{old} = (\\SpacePress\\Js::has({receiver}, {key}) ? \\SpacePress\\Js::toNumber({old}) : NAN)"
            ));
        }
        let value = format!("\\SpacePress\\Js::add({old}, {})", if inc { "1" } else { "-1" });
        let written = Self::write_place(&write, &value, false);
        let result = if prefix {
            written
        } else {
            steps.push(written);
            old
        };
        Ok(Out::new(Self::sequence(steps, result), Ty::Num))
    }

    fn module_binding_place(&mut self, name: &str, cell: &Value, span: Span) -> Result<AssignmentPlace> {
        // A function stored by an unrestricted handler was compiled with that handler's authority.
        if self.fx().db_mode.is_restricted() {
            return err_help(
                span,
                format!("access rules and email templates can't use mutable module binding `{name}`"),
                "use a local variable",
            );
        }
        self.writes(span, "uses mutable JavaScript module state");
        let receiver = self.captured_data(cell)?;
        Ok(self.javascript_place(Out::atom(receiver, Ty::Dynamic), Out::atom(php_str(name), Ty::Str)))
    }

    fn place(&mut self, target: &Expr) -> Result<AssignmentPlace> {
        self.host_place(target)?;
        match &target.kind {
            ExprKind::Ident(n) => match self.resolve(n, target.span)? {
                Resolved::Local(l) => {
                    if !l.mutable {
                        return err(target.span, format!("can't assign to `{n}`: it's a constant"));
                    }
                    Ok(AssignmentPlace {
                        constraint: l.constraint,
                        target: None,
                        read: Out::atom(l.php, l.ty),
                    })
                }
                Resolved::ModuleBinding(cell) => self.module_binding_place(n, &cell, target.span),
                Resolved::Value(_, binding) if binding.mutable && binding.module_level => err_help(
                    target.span,
                    format!("hooks can't change `{n}`: it's a module-level `let`"),
                    "store state in the database or use a local variable",
                ),
                _ => err(target.span, format!("can't assign to `{n}`")),
            },
            ExprKind::Member {
                obj, prop, prop_span, ..
            } => {
                if prop.starts_with('#') {
                    let (class, ty) = self.private_member(prop, *prop_span)?;
                    let o = self.private_receiver(obj)?;
                    return Ok(AssignmentPlace {
                        read: Out::atom(format!("{class}->privateGet({}, {})", o.php, php_str(prop)), ty.clone()),
                        constraint: ty,
                        target: Some(WriteTarget {
                            receiver: o.php,
                            key: php_str(prop),
                            kind: WriteKind::Private(class),
                        }),
                    });
                }
                let mut o = self.expr(obj)?;
                if o.ty == Ty::Dynamic {
                    return Ok(self.javascript_place(o, Out::atom(php_str(prop), Ty::Str)));
                }
                if o.ty == Ty::Arguments && prop == "length" {
                    let mut place = self.javascript_place(o, Out::atom(php_str(prop), Ty::Str));
                    place.read.ty = Ty::Num;
                    place.constraint = Ty::Num;
                    return Ok(place);
                }
                if let Some(path) = self.path_of(obj)
                    && let Some(ty) = self.narrowed_path(&path)
                {
                    o.ty = ty;
                }
                if o.ty.is_nullable() {
                    return err(target.span, format!("can't set `{prop}`: the object might be null"));
                }
                if let Some(ty) = self.class_accessor_write(&o.ty, prop, *prop_span)? {
                    return Ok(AssignmentPlace {
                        read: Out::atom(
                            format!("\\SpacePress\\Js::dynamicGet({}, {})", o.php, php_str(prop)),
                            ty.clone(),
                        ),
                        constraint: ty,
                        target: Some(WriteTarget {
                            receiver: o.php,
                            key: php_str(prop),
                            kind: WriteKind::Dynamic,
                        }),
                    });
                }
                // URL component setters (`u.pathname = "/x"`) run the URL Standard's setter steps in
                // `JsUrl::set` through checked property assignment.
                if o.ty == Ty::Url {
                    if !URL_SETTERS.contains(&prop.as_str()) {
                        return err_help(
                            *prop_span,
                            format!("URL has no writable property `{prop}`"),
                            format!("assign one of {}", URL_SETTERS.join(", ")),
                        );
                    }
                    return Ok(AssignmentPlace {
                        read: Out::atom(format!("{}->get({})", o.wrapped(), php_str(prop)), Ty::Str),
                        constraint: Ty::Str,
                        target: Some(WriteTarget {
                            receiver: o.php,
                            key: php_str(prop),
                            kind: WriteKind::Dynamic,
                        }),
                    });
                }
                if let Ty::Class(id) = o.ty {
                    o.ty = self.class_shape(id);
                }
                if !matches!(
                    o.ty.non_null(),
                    Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_) | Ty::Union(_) | Ty::Instance(..)
                ) {
                    return err(target.span, "can't assign this property");
                }
                let Some((ft, optional)) = o.ty.non_null().field(prop) else {
                    return Err(self.no_field(&o.ty, prop, *prop_span));
                };
                let constraint = self
                    .argument_constraint(obj)
                    .unwrap_or(o.ty.clone())
                    .non_null()
                    .field(prop)
                    .map(|(t, optional)| if optional { Ty::union([t, Ty::Undefined]) } else { t })
                    .unwrap_or(ft.clone());
                let read_ty = self
                    .path_of(target)
                    .and_then(|path| self.narrowed_path(&path))
                    .unwrap_or_else(|| {
                        if optional || matches!(o.ty.non_null(), Ty::Map(_)) {
                            Ty::union([ft, Ty::Undefined])
                        } else {
                            ft
                        }
                    });
                let read = Out::atom(
                    format!("\\SpacePress\\Js::dataGet({}, {})", o.php, php_str(prop)),
                    read_ty,
                );
                Ok(AssignmentPlace {
                    constraint,
                    read,
                    target: Some(WriteTarget {
                        receiver: o.php,
                        key: php_str(prop),
                        kind: if self.native_parameter(obj) == Some(NativeParameter::Object) {
                            WriteKind::NativeObject
                        } else {
                            WriteKind::Object
                        },
                    }),
                })
            }
            ExprKind::Index { obj, index, .. } => {
                let o = self.expr(obj)?;
                let i = self.expr(index)?;
                if o.ty == Ty::Dynamic {
                    return Ok(self.javascript_place(o, i));
                }
                if o.ty == Ty::Arguments && i.ty.is_num() {
                    let mut place = self.javascript_place(o, i);
                    place.read.ty = Ty::Unknown;
                    place.constraint = Ty::Unknown;
                    return Ok(place);
                }
                if o.ty.is_nullable() {
                    return err(target.span, "can't index this: it might be null");
                }
                let original = self.argument_constraint(obj).unwrap_or(o.ty.clone());
                let (ty, constraint, array) = match (o.ty.non_null(), original.non_null()) {
                    (Ty::Array(t) | Ty::NonEmptyArray(t), Ty::Array(c) | Ty::NonEmptyArray(c)) if i.ty.is_num() => {
                        (*t, *c, true)
                    }
                    (Ty::Tuple(ts) | Ty::ArrayLiteral(ts), Ty::Tuple(cs) | Ty::ArrayLiteral(cs)) if i.ty.is_num() => {
                        (Ty::union(ts), Ty::union(cs), true)
                    }
                    (Ty::Map(t), Ty::Map(c)) if i.ty.is_str() => (*t, *c, false),
                    _ => {
                        return err(
                            target.span,
                            format!("can't assign into {} with {}", o.ty.describe(), i.ty.describe()),
                        );
                    }
                };
                let getter = if array { "dynamicGet" } else { "dataGet" };
                let read = Out::atom(
                    format!("\\SpacePress\\Js::{getter}({}, {})", o.php, i.php),
                    Ty::union([ty, Ty::Undefined]),
                );
                let key = if array {
                    i.php
                } else {
                    format!("\\SpacePress\\Js::key({})", i.php)
                };
                Ok(AssignmentPlace {
                    read,
                    constraint,
                    target: Some(WriteTarget {
                        receiver: o.php,
                        key,
                        kind: if array {
                            WriteKind::Array
                        } else if self.native_parameter(obj) == Some(NativeParameter::Object) {
                            WriteKind::NativeObject
                        } else {
                            WriteKind::Object
                        },
                    }),
                })
            }
            ExprKind::NonNull(x) => {
                let mut p = self.place(x)?;
                p.read.ty = p.read.ty.non_null();
                Ok(p)
            }
            ExprKind::As(x, _) => self.place(x),
            _ => err(target.span, "can't assign to this"),
        }
    }

    /// `delete obj.key` / `delete obj[key]` / `delete obj?.key`. As in TypeScript, a typed object
    /// may lose only an optional property (or a map entry), so later reads stay sound; arrays,
    /// checked JavaScript and other receivers go through Js::delete's runtime semantics.
    fn delete(&mut self, target: &Expr, span: Span) -> Result<Out> {
        let (chain, inner) = match &target.kind {
            ExprKind::Chain(inner) => {
                check_optional_chain(inner)?;
                (true, &**inner)
            }
            _ => (false, target),
        };
        let (obj, key, optional, prop) = match &inner.kind {
            ExprKind::Member {
                obj, prop, optional, ..
            } => (obj, None, *optional, Some(prop.as_str())),
            ExprKind::Index { obj, index, optional } => (obj, Some(index), *optional, None),
            _ => return err(span, "`delete` needs an object property"),
        };
        if chain && !optional {
            return err_help(
                span,
                "`delete` through an optional chain is supported only at its last step",
                "check the earlier steps first",
            );
        }
        let o = self.expr(obj)?;
        let o = if matches!(o.ty, Ty::Class(_)) {
            o
        } else {
            self.finish_value(o, obj.span)?
        };
        let key_php = match (key, prop) {
            (Some(index), _) => {
                let k = self.expr(index)?;
                self.finish_value(k, index.span)?.php
            }
            (None, Some(prop)) => php_str(prop),
            _ => unreachable!(),
        };
        let receiver_ty = self.argument_constraint(obj).unwrap_or(o.ty.clone());
        if key.is_some()
            && matches!(
                receiver_ty.non_null(),
                Ty::Array(_) | Ty::NonEmptyArray(_) | Ty::Tuple(_) | Ty::ArrayLiteral(_)
            )
        {
            return err_help(
                span,
                "`delete` on an array element would leave a hole; SpacePress arrays are dense",
                "remove it with `splice(index, 1)`, or assign `undefined` to keep the length",
            );
        }
        if let Some(prop) = prop.map(str::to_string).or_else(|| match key.map(|k| &k.kind) {
            Some(ExprKind::Str(s)) => Some(s.clone()),
            _ => None,
        }) {
            let required = |ty: &Ty| match ty {
                Ty::Obj(fields) | Ty::ObjLiteral(fields) => fields.get(&prop).is_some_and(|(_, optional)| !optional),
                Ty::Instance(_, fields) => {
                    matches!(&**fields, Ty::Obj(f) if f.get(&prop).is_some_and(|(_, optional)| !optional))
                }
                _ => false,
            };
            let mut members = Vec::new();
            match receiver_ty.non_null() {
                Ty::Union(items) => members.extend(items),
                other => members.push(other),
            }
            if members.iter().any(required) {
                return err_help(
                    span,
                    format!("can't delete `{prop}`: the type requires it"),
                    "make the property optional (`key?: T`), as TypeScript requires for `delete`",
                );
            }
            // A closed object type without the property: TypeScript rejects the read, and a typo
            // here would silently delete nothing.
            let closed_without = |ty: &Ty| match ty {
                Ty::Obj(fields) | Ty::ObjLiteral(fields) => !fields.contains_key(&prop),
                Ty::Instance(_, fields) => matches!(&**fields, Ty::Obj(f) if !f.contains_key(&prop)),
                _ => false,
            };
            if members.iter().any(closed_without) {
                return Err(self.no_field(&receiver_ty, &prop, span));
            }
        } else if matches!(
            receiver_ty.non_null(),
            Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Instance(..)
        ) {
            return err_help(
                span,
                "`delete` with a computed key needs an open map type",
                "use Record<string, T>, or delete a named optional property",
            );
        }
        if o.ty.is_nullable() && !optional {
            return err_help(
                span,
                format!("can't delete from this: it might be null ({})", o.ty.describe()),
                "check it first, or use `delete obj?.key`",
            );
        }
        // Js::delete: strict-mode [[Delete]] on SpacePress's value model.
        Ok(if optional {
            let tmp = self.tmp_var();
            Out::atom(
                format!(
                    "(\\SpacePress\\Js::isNullish({tmp} = {}) ? true : \\SpacePress\\Js::delete({tmp}, {key_php}))",
                    o.php
                ),
                Ty::Bool,
            )
        } else {
            Out::atom(format!("\\SpacePress\\Js::delete({}, {key_php})", o.php), Ty::Bool)
        })
    }

    fn no_field(&self, t: &Ty, prop: &str, span: Span) -> Diag {
        let mut d = Diag::new(span, format!("{} has no field `{prop}`", t.non_null().describe()));
        if let Ty::Obj(f) | Ty::ObjLiteral(f) = t.non_null()
            && let Some(s) = suggest(prop, f.keys().map(String::as_str))
        {
            d = d.help(format!("did you mean `{s}`?"));
        }
        d
    }

    fn member(&mut self, obj: &Expr, prop: &str, optional: bool, prop_span: Span, span: Span) -> Result<Out> {
        if matches!(&obj.kind, ExprKind::Ident(n) if n == "super") {
            return self.super_member(prop, prop_span);
        }
        if prop.starts_with('#') {
            return self.private_read(obj, prop, optional, prop_span);
        }
        if let Some(out) = self.host_member(obj, prop, prop_span)? {
            return Ok(out);
        }
        if let ExprKind::Member {
            obj: ctor,
            prop: prototype,
            ..
        } = &obj.kind
            && prototype == "prototype"
            && self.javascript_module(self.fx.as_ref().expect("fn").module)
        {
            // The Node 22 byte surface has no Uint8Array.prototype.toBase64.
            if prop == "toBase64" && self.is_global(ctor, "Uint8Array") {
                return Ok(Out::atom("\\SpacePress\\Js::undefined()", Ty::Undefined));
            }
            if prop == "has" && self.is_global(ctor, "Set") {
                return Ok(Out::atom(
                    "\\SpacePress\\Js::builtin_method_value('Set', 'has')",
                    Ty::Dynamic,
                ));
            }
        }
        let native_object = self.native_parameter(obj) == Some(NativeParameter::Object);
        // A local or parameter no assignment ever replaces, captures included.
        let stable_local = matches!(&obj.kind, ExprKind::Ident(name)
            if self.scope_local(name).is_some_and(|local| !self.effects.binding_reassigned(local.binding)));
        // Namespaces: Math.PI etc.
        if let ExprKind::Ident(n) = &obj.kind
            && let Ok(Resolved::Global(g)) = self.resolve(n, obj.span)
        {
            if BINARY_GLOBALS.contains(&g) {
                self.binary_global(g, obj.span)?;
                return Ok(Out::atom(
                    format!(
                        "\\SpacePress\\Js::dynamicGet(\\SpacePress\\JsConstructor::of({}), {})",
                        php_str(g),
                        php_str(prop)
                    ),
                    Ty::Dynamic,
                ));
            }
            return match (g, prop) {
                ("Math", "PI") => Ok(Out::atom("M_PI", Ty::Num)),
                ("Math", "E") => Ok(Out::atom("M_E", Ty::Num)),
                ("Math", "LN2") => Ok(Out::atom("M_LN2", Ty::Num)),
                ("Math", "LN10") => Ok(Out::atom("M_LN10", Ty::Num)),
                ("Math", "LOG2E") => Ok(Out::atom("M_LOG2E", Ty::Num)),
                ("Math", "LOG10E") => Ok(Out::atom("M_LOG10E", Ty::Num)),
                ("Math", "SQRT1_2") => Ok(Out::atom("M_SQRT1_2", Ty::Num)),
                ("Math", "SQRT2") => Ok(Out::atom("M_SQRT2", Ty::Num)),
                ("Intl", name @ ("DateTimeFormat" | "NumberFormat" | "Collator" | "PluralRules")) => Ok(Out::atom(
                    format!("\\SpacePress\\JsConstructor::of({})", php_str(&format!("Intl.{name}"))),
                    Ty::Dynamic,
                )),
                ("Number", "MAX_SAFE_INTEGER") => Ok(Out::atom("9007199254740991", Ty::Num)),
                ("Number", "MIN_SAFE_INTEGER") => Ok(Out::atom("-9007199254740991", Ty::Num)),
                ("Number", "isFinite") => Ok(number_is_finite_function()),
                ("String", "fromCharCode") if self.javascript_module(self.fx.as_ref().expect("fn").module) => {
                    Ok(Out::atom(
                        "\\SpacePress\\Js::builtin_method_value('String', 'fromCharCode', true)",
                        Ty::Dynamic,
                    ))
                }
                ("Object", "prototype") if self.javascript_module(self.fx.as_ref().expect("fn").module) => {
                    Ok(Out::atom("\\SpacePress\\JsPrototype::object_prototype()", Ty::Dynamic))
                }
                ("globalThis", _) => match crate::eval::global_member(prop) {
                    crate::eval::GlobalMember::Absent => {
                        Ok(Out::atom("\\SpacePress\\JsUndefined::Value", Ty::Undefined))
                    }
                    crate::eval::GlobalMember::Provided("NaN") => Ok(Out::atom("NAN", Ty::Num)),
                    crate::eval::GlobalMember::Provided("Infinity") => Ok(Out::atom("INF", Ty::Num)),
                    crate::eval::GlobalMember::Provided("Boolean") => Ok(boolean_function()),
                    crate::eval::GlobalMember::Provided(g) => err_help(
                        span,
                        format!("`globalThis.{g}` can't be used as a value"),
                        format!("use `{g}` directly; `typeof globalThis.{g}` is resolved at compile time"),
                    ),
                    crate::eval::GlobalMember::Refused => Err(crate::eval::refused_global_member(prop, prop_span)),
                },
                ("Symbol", name) if WELL_KNOWN_SYMBOLS.contains(&name) => {
                    self.require_javascript_symbols(span)?;
                    Ok(Out::atom(
                        format!("\\SpacePress\\JsSymbol::wellKnown({})", php_str(name)),
                        Ty::Dynamic,
                    ))
                }
                (
                    "Math",
                    method @ ("abs" | "floor" | "ceil" | "trunc" | "round" | "min" | "max" | "pow" | "sqrt" | "sign"),
                ) if self.javascript_module(self.fx.as_ref().expect("fn").module) => Ok(Out::atom(
                    format!(
                        "\\SpacePress\\Js::dynamicGet(\\SpacePress\\Js::dynamicNamespace('Math'), {})",
                        php_str(method)
                    ),
                    Ty::Dynamic,
                )),
                ("AbortSignal", method @ ("any" | "abort" | "timeout"))
                    if self.javascript_module(self.fx.as_ref().expect("fn").module) =>
                {
                    if method == "timeout" {
                        self.uses("timers", "AbortSignal.timeout", span);
                    }
                    Ok(Out::atom(
                        format!(
                            "\\SpacePress\\Js::dynamicGet(\\SpacePress\\Js::dynamicNamespace('AbortSignal'), {})",
                            php_str(method)
                        ),
                        Ty::Dynamic,
                    ))
                }
                _ => err(span, format!("`{g}.{prop}` isn't supported")),
            };
        }
        // A literal's method typed by its object is used only through it: reading it as a value
        // is refused where it is read (see `captured_use`).
        if let Some((path, value @ Value::Closure(_), binding)) = self.static_member(obj, prop, prop_span)?
            && matches!(&value, Value::Closure(c) if self.method_home(c).is_some())
        {
            return self.captured_use(&path, value, &binding, span, false, true);
        }
        // A namespace with methods that read `this` is one per-request object: its methods may
        // write its fields, so reads go to that object rather than the build-time constant.
        if let Some(receiver) = self.stateful_namespace(obj)? {
            let javascript = self.javascript_module(self.fx.as_ref().expect("fn").module);
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::dynamicGet({receiver}, {})", php_str(prop)),
                if javascript { Ty::Dynamic } else { Ty::Unknown },
            ));
        }
        if let Some((path, value, binding)) = self.static_member(obj, prop, prop_span)? {
            return self.captured_use(&path, value, &binding, span, false, true);
        }
        let o = self.expr(obj)?;
        if matches!(o.ty.non_null(), Ty::Instance(..) | Ty::Class(_)) {
            if optional {
                return err(
                    span,
                    "optional class member reads are unsupported; check the instance first",
                );
            }
            return self.class_member(o, prop, prop_span);
        }
        match &o.ty {
            Ty::Db(cap) if prop == "system" => {
                return Ok(Out::atom("\\SpacePress\\db()", Ty::Db(cap.as_system())));
            }
            Ty::Db(_) if let Some(diag) = removed_db_api(prop, prop_span) => {
                return Err(diag);
            }
            Ty::Db(cap) => {
                if let Some(c) = self.schema.by_key(prop) {
                    return Ok(Out::atom("\\SpacePress\\db()", Ty::Kind(c.table.clone(), *cap)));
                }
                if self.schema.globals.contains_key(prop) {
                    return Ok(Out::atom("\\SpacePress\\db()", Ty::DbGlobal(prop.to_string(), *cap)));
                }
                let mut d = Diag::new(
                    prop_span,
                    format!("`db.{prop}` doesn't match any collection, table, taxonomy, or global"),
                );
                let names: Vec<&str> = self
                    .schema
                    .collections
                    .values()
                    .map(|c| c.key.as_str())
                    .chain(self.schema.globals.keys().map(String::as_str))
                    .collect();
                if let Some(s) = suggest(prop, names) {
                    d = d.help(format!("did you mean `db.{s}`?"));
                }
                return Err(d);
            }
            Ty::Kind(t, cap) if prop == "revisions" => {
                return Ok(Out::atom("\\SpacePress\\db()", Ty::KindRevisions(t.clone(), *cap)));
            }
            Ty::Kind(t, _) if prop == "system" => {
                let key = &self.schema.collections[t].key;
                return err_help(
                    prop_span,
                    format!("`{key}.system` is now `db.system.{key}`"),
                    format!("write `await db.system.{key}.list(...)`"),
                );
            }
            Ty::Collection(t) => {
                let key = &self.schema.collections[t].key;
                return err_help(
                    prop_span,
                    format!("query `{key}` through `db.{key}`, not the schema export"),
                    format!("write `await db.{key}.{prop}(...)`"),
                );
            }
            Ty::Files => {
                if self.schema.files.contains_key(prop) {
                    return Ok(Out::atom("null", Ty::FileBucket(prop.to_string())));
                }
                let mut d = Diag::new(prop_span, format!("`files.{prop}` doesn't match any `files()` bucket"));
                if let Some(s) = suggest(prop, self.schema.files.keys().map(String::as_str)) {
                    d = d.help(format!("did you mean `files.{s}`?"));
                }
                return Err(d);
            }
            _ => {}
        }
        let mut o = self.finish_value(o, obj.span)?;
        if o.ty == Ty::Arguments && prop == "length" {
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::dynamicGet({}, 'length')", o.php),
                Ty::Num,
            ));
        }
        if o.ty == Ty::Dynamic
            || (self.javascript_module(self.fx.as_ref().expect("fn").module)
                && prop == "slice"
                && matches!(
                    o.ty.non_null(),
                    Ty::Array(_) | Ty::NonEmptyArray(_) | Ty::Tuple(_) | Ty::ArrayLiteral(_)
                ))
        {
            return Ok(self.javascript_get(o, Out::atom(php_str(prop), Ty::Str), optional));
        }
        if let Some(path) = self.path_of(obj)
            && let Some(t) = self.narrowed_path(&path)
        {
            o.ty = t;
        }
        let base = o.ty.non_null();
        if o.ty.is_nullable() && !optional {
            return err_help(
                span,
                format!("can't read `{prop}`: this might be null ({})", o.ty.describe()),
                "check it first, or use `?.`",
            );
        }
        let suffix_null = |t: Ty| {
            if optional && o.ty.is_nullable() {
                Ty::union([t, Ty::Undefined])
            } else {
                t
            }
        };
        // `x?.length` on a nullable value: evaluate once, short-circuit to undefined.
        let guarded = |c: &mut Self, f: &dyn Fn(&str) -> String| {
            if optional && o.ty.is_nullable() {
                let tmp = c.tmp_var();
                format!(
                    "(\\SpacePress\\Js::isNullish({tmp} = {}) ? \\SpacePress\\JsUndefined::Value : {})",
                    o.php,
                    f(&tmp)
                )
            } else {
                f(&o.php)
            }
        };
        Ok(match (&base, prop) {
            (t, "length") if t.is_str() => {
                let php = guarded(self, &|x| format!("\\SpacePress\\Js::length({x})"));
                Out::atom(php, suffix_null(Ty::Num))
            }
            (Ty::Array(_) | Ty::NonEmptyArray(_) | Ty::Tuple(_) | Ty::ArrayLiteral(_), "length") => {
                let php = guarded(self, &|x| format!("\\count(({x})->a)"));
                Out::atom(php, suffix_null(Ty::Num))
            }
            // `TemplateStringsArray.raw`: a tagged template's strings carry their source text.
            // The annotation resolves to a non-empty string array; a plain array has no `raw`,
            // so the checked read throws instead of returning a wrong value.
            (Ty::NonEmptyArray(element) | Ty::Array(element), "raw") if **element == Ty::Str => {
                let php = guarded(self, &|x| format!("\\SpacePress\\Js::templateRaw({x})"));
                Out::atom(php, suffix_null(Ty::Array(Box::new(Ty::Str))))
            }
            (Ty::Error, "cause") => {
                let php = guarded(self, &|x| format!("\\SpacePress\\Js::dynamicGet({x}, 'cause')"));
                Out::atom(php, Ty::Unknown)
            }
            (Ty::Error, "message" | "name" | "stack") => {
                // A caught value may be an Error subclass instance, so read through JavaScript lookup.
                let php = guarded(self, &|x| {
                    format!(
                        "\\SpacePress\\Js::str(\\SpacePress\\Js::dynamicGet({x}, {}))",
                        php_str(prop)
                    )
                });
                Out::atom(php, suffix_null(Ty::Str))
            }
            (Ty::Regex, "source" | "flags") => {
                let php = guarded(self, &|x| format!("({x})->{prop}"));
                Out::atom(php, suffix_null(Ty::Str))
            }
            (Ty::AbortController, "signal") => {
                let php = guarded(self, &|x| format!("({x})->signal"));
                Out::atom(php, suffix_null(Ty::AbortSignal))
            }
            (Ty::AbortSignal, "aborted") => {
                let php = guarded(self, &|x| format!("({x})->aborted"));
                Out::atom(php, suffix_null(Ty::Bool))
            }
            (Ty::AbortSignal, "reason") => {
                let php = guarded(self, &|x| format!("({x})->reason"));
                Out::atom(php, Ty::Unknown)
            }
            (Ty::Url, "searchParams") => {
                let php = guarded(self, &|x| format!("({x})->get('searchParams')"));
                Out::atom(php, suffix_null(Ty::UrlParams))
            }
            (Ty::Url, p) if URL_PROPERTIES.contains(&p) => {
                let php = guarded(self, &|x| format!("({x})->get({})", php_str(p)));
                Out::atom(php, suffix_null(Ty::Str))
            }
            (Ty::UrlParams, "size") => {
                let php = guarded(self, &|x| format!("({x})->size()"));
                Out::atom(php, suffix_null(Ty::Num))
            }
            (Ty::AbortController | Ty::AbortSignal | Ty::Url | Ty::UrlParams, _) => {
                return err(prop_span, format!("{} has no property `{prop}`", base.describe()));
            }
            (Ty::Intl(crate::types::IntlKind::DateTimeFormat), "format") => {
                let php = guarded(self, &|x| format!("({x})->get_property('format')"));
                Out::atom(
                    php,
                    suffix_null(Ty::Fn(
                        vec![Ty::union([Ty::Date, Ty::Num, Ty::Undefined])],
                        Box::new(Ty::Str),
                    )),
                )
            }
            (Ty::Intl(crate::types::IntlKind::NumberFormat), "format") => {
                let php = guarded(self, &|x| format!("({x})->get_property('format')"));
                Out::atom(
                    php,
                    suffix_null(Ty::Fn(vec![Ty::union([Ty::Num, Ty::BigInt])], Box::new(Ty::Str))),
                )
            }
            (Ty::Intl(crate::types::IntlKind::Collator), "compare") => {
                let php = guarded(self, &|x| format!("({x})->get_property('compare')"));
                Out::atom(php, suffix_null(Ty::Fn(vec![Ty::Str, Ty::Str], Box::new(Ty::Num))))
            }
            (Ty::Intl(_), _) => {
                return err(prop_span, format!("{} has no property `{prop}`", base.describe()));
            }
            (Ty::MapOf(..) | Ty::SetOf(_), "size") => {
                let php = guarded(self, &|x| format!("({x})->size()"));
                Out::atom(php, suffix_null(Ty::Num))
            }
            (Ty::MapOf(..) | Ty::SetOf(_) | Ty::Iter(_), _) => {
                return err(prop_span, format!("{} has no property `{prop}`", base.describe()));
            }
            (Ty::Host(h), _) => self.host_property(h, &o, prop, prop_span)?,
            (Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_) | Ty::Union(_), _) => {
                let Some((ft, opt_field)) = base.field(prop) else {
                    if matches!(base, Ty::Union(_)) {
                        return err(prop_span, format!("{} has no property `{prop}`", base.describe()));
                    }
                    return Err(self.no_field(&o.ty, prop, prop_span));
                };
                let map = matches!(base, Ty::Map(_));
                // Every shape the receiver can have is a plain object (`JsObject`), never an array.
                let plain_objects = base.all(|t| matches!(t, Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_)));
                let php = if optional && o.ty.is_nullable() {
                    format!("\\SpacePress\\Js::optionalDataGet({}, {})", o.php, php_str(prop))
                } else {
                    guarded(self, &|x| {
                        // Present non-null values skip the checked read; absent keys, null values and any
                        // receiver that is not a JsObject (null, undefined, a primitive: `??` reads them
                        // without a diagnostic) keep dataGet's semantics. Beyond a proven parameter, the
                        // receiver must be a local no assignment replaces, read as a plain variable.
                        if (native_object && !map && !opt_field)
                            || (plain_objects && stable_local && is_php_variable(x))
                        {
                            stable_object_field(x, &php_str(prop))
                        } else {
                            format!("\\SpacePress\\Js::dataGet({x}, {})", php_str(prop))
                        }
                    })
                };
                let ft = if map || opt_field {
                    Ty::union([ft, Ty::Undefined])
                } else {
                    ft
                };
                let place = o.place.as_ref().map(|p| format!("{p}->p[{}]", php_str(prop)));
                let ty = self
                    .path_of(obj)
                    .and_then(|path| self.narrowed_path(&format!("{path}.{prop}")))
                    .unwrap_or_else(|| suffix_null(ft));
                Out {
                    php,
                    ty,
                    place,
                    atomic: true,
                    helper: None,
                }
            }
            (Ty::Unknown, _) => {
                return err_help(
                    span,
                    format!("can't read `{prop}` of a value with unknown shape"),
                    "give it a type, e.g. `json<{ ... }>()`",
                );
            }
            _ => return err(prop_span, format!("{} has no property `{prop}`", base.describe())),
        })
    }

    fn index(&mut self, obj: &Expr, index: &Expr, optional: bool, span: Span) -> Result<Out> {
        if let Some(out) = self.host_index(obj, index)? {
            return Ok(out);
        }
        // `Function.prototype[Symbol.hasInstance]`, which a class's own [Symbol.hasInstance]
        // calls for subclasses. Other Function.prototype members throw at run time.
        if let ExprKind::Member {
            obj: function, prop, ..
        } = &obj.kind
            && prop == "prototype"
            && let ExprKind::Ident(name) = &function.kind
            && self.javascript_module(self.fx.as_ref().expect("fn").module)
            && matches!(self.resolve(name, function.span)?, Resolved::Global("Function"))
        {
            let key = self.expr(index)?;
            return Ok(Out::atom(
                format!("\\SpacePress\\JsClass::functionPrototypeGet({})", key.php),
                Ty::Dynamic,
            ));
        }
        let o = self.expr(obj)?;
        let mut o = self.finish_value(o, obj.span)?;
        let i = self.expr(index)?;
        if o.ty == Ty::Arguments {
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::dynamicGet({}, {})", o.php, i.php),
                Ty::Unknown,
            ));
        }
        if let Ty::NonEmptyArray(element) = &o.ty
            && matches!(index.kind, ExprKind::Num(n) if n == 0.0)
        {
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::dynamicGet({}, {})", o.php, i.php),
                (**element).clone(),
            ));
        }
        if o.ty == Ty::Dynamic {
            return Ok(self.javascript_get(o, i, optional));
        }
        if o.ty.is_nullable() && !optional {
            return err_help(
                span,
                format!("can't index this: it might be null ({})", o.ty.describe()),
                "check it first, or use `?.[]`",
            );
        }
        let base = o.ty.non_null();
        let receiver = o.php.clone();
        let guard = optional && o.ty.is_nullable();
        if guard {
            o.php = self.tmp_var();
            o.place = None;
        }
        let wrap = |t: Ty| {
            if optional && o.ty.is_nullable() {
                Ty::union([t, Ty::Undefined])
            } else {
                t
            }
        };
        let mut out = match (&base, &i.ty) {
            (Ty::Array(t) | Ty::NonEmptyArray(t), it) if it.is_num() => Out::atom(
                format!("\\SpacePress\\Js::dynamicGet({}, {})", o.php, i.php),
                wrap(Ty::union([(**t).clone(), Ty::Undefined])),
            ),
            (Ty::Tuple(ts) | Ty::ArrayLiteral(ts), _) => match &index.kind {
                ExprKind::Num(n) if n.fract() == 0.0 && *n >= 0.0 => {
                    let t = ts.get(*n as usize).cloned().unwrap_or(Ty::Undefined);
                    let place = o.place.as_ref().map(|p| format!("{p}->a[{}]", *n as usize));
                    Out {
                        php: format!("\\SpacePress\\Js::dynamicGet({}, {})", o.php, *n as usize),
                        ty: wrap(Ty::union([t, Ty::Undefined])),
                        place,
                        atomic: true,
                        helper: None,
                    }
                }
                _ if i.ty.is_num() => Out::atom(
                    format!("\\SpacePress\\Js::dynamicGet({}, {})", o.php, i.php),
                    wrap(Ty::union(ts.iter().cloned().chain([Ty::Undefined]))),
                ),
                _ => return err(index.span, "tuples are indexed by number"),
            },
            (Ty::Map(t), key_ty) if key_ty.is_str() => Out::atom(
                format!("\\SpacePress\\Js::dataGet({}, {})", o.php, i.php),
                wrap(Ty::union([(**t).clone(), Ty::Undefined])),
            ),
            (Ty::Obj(fields) | Ty::ObjLiteral(fields), key_ty) if key_ty.is_str() => {
                if let ExprKind::Str(k) = &index.kind {
                    return self.member(obj, k, optional, index.span, span);
                }
                let keys = match key_ty {
                    Ty::Union(parts) => parts.clone(),
                    t => vec![t.clone()],
                };
                let mut values = Vec::new();
                for key in keys {
                    let name = match key {
                        Ty::StrLit(k) | Ty::FreshStrLit(k) => k,
                        _ => {
                            return err_help(
                                index.span,
                                "dynamic keys on an object need a finite key union",
                                "use `keyof` on a finite object, a `Record<string, T>` or a `switch`",
                            );
                        }
                    };
                    let Some((t, opt)) = fields.get(&name) else {
                        return err(index.span, format!("this object has no property `{name}`"));
                    };
                    values.push(if *opt {
                        Ty::union([t.clone(), Ty::Undefined])
                    } else {
                        t.clone()
                    });
                }
                Out::atom(
                    format!("\\SpacePress\\Js::dataGet({}, {})", o.php, i.php),
                    wrap(Ty::union(values)),
                )
            }
            (s, it) if s.is_str() && it.is_num() => Out::atom(
                format!("\\SpacePress\\Js::strIndex({}, {})", o.php, i.php),
                wrap(Ty::union([Ty::Str, Ty::Undefined])),
            ),
            _ => {
                return err(
                    span,
                    format!("can't index {} with {}", base.describe(), i.ty.describe()),
                );
            }
        };
        if guard {
            out.php = format!(
                "(\\SpacePress\\Js::isNullish({} = {receiver}) ? \\SpacePress\\JsUndefined::Value : {})",
                o.php, out.php
            );
            out.place = None;
        }
        Ok(out)
    }

    // ---- JSX (docs/decisions/2026-11-08-tsx-to-php.md) -----------------------------------------

    /// A JSX node as rendered HTML. Literal parts fold to escaped strings at build time; every
    /// value goes through `\SpacePress\Html`, which follows react-dom/server's child and attribute rules.
    fn jsx(&mut self, jsx: &Jsx, span: Span) -> Result<Out> {
        match &jsx.kind {
            JsxKind::Component(call) => {
                let ExprKind::Call { callee, args, .. } = &call.kind else {
                    unreachable!("lowering builds component calls")
                };
                let [ArrEl::Item(props_expr)] = args.as_slice() else {
                    unreachable!("a component call has one props object")
                };
                if let Some(name) = self.app_builtin(callee)? {
                    return self.app_component(name, props_expr, span);
                }
                if let Some(name) = self.ui_builtin(callee)? {
                    return self.ui_component(name, props_expr, span);
                }
                let f = self.expr(callee)?;
                let f = self.finish_value(f, callee.span)?;
                let Ty::Fn(params, ret) = f.ty.clone() else {
                    return err_help(
                        callee.span,
                        format!("{} isn't a component", f.ty.describe()),
                        "use a function that takes one props object and returns JSX",
                    );
                };
                // React builds the element now and calls the component when it renders it.
                let props = self.expr(props_expr)?;
                let props = self.finish_value(props, props_expr.span)?;
                // `key` evaluates for its effects and is then dropped, as React drops it from props.
                let key = match jsx.attrs.as_slice() {
                    [JsxAttr::Named { value, .. }] => {
                        let v = self.expr(value)?;
                        Some(self.finish_value(v, value.span)?.php)
                    }
                    _ => None,
                };
                // `children` is what JSX passes, for any component: exported or local.
                if let Some(Ty::Obj(fields)) = callable_argument(&params, 0).map(|t| t.non_null())
                    && let Some((children, _)) = fields.get("children")
                    && self.jsx_child_type(children, callee.span).is_err()
                {
                    return err_help(
                        callee.span,
                        format!(
                            "this component types `children` as {}, which JSX can't pass",
                            children.describe()
                        ),
                        "type it `ReactNode`, `JSX.Element`, `string` or `number`",
                    );
                }
                match callable_argument(&params, 0) {
                    Some(want) if !assignable(&props.ty, &want) => {
                        return err(
                            props_expr.span,
                            format!(
                                "these props are {}, but the component expects {}",
                                props.ty.describe(),
                                want.describe()
                            ),
                        );
                    }
                    None if !matches!(&props_expr.kind, ExprKind::Object(p) if p.is_empty()) => {
                        return err_help(
                            props_expr.span,
                            "this component takes no props",
                            "remove the attributes and children",
                        );
                    }
                    _ => {}
                }
                // An async server component blocks until its data is in (handlers' blocking `await`).
                let ret = match *ret {
                    Ty::Promise(t) => *t,
                    t => t,
                };
                self.jsx_child_type(&ret, callee.span).map_err(|_| {
                    Diag::new(
                        callee.span,
                        format!("this component returns {}, which JSX can't render", ret.describe()),
                    )
                    .help("return JSX, a string, a number or null")
                })?;
                let props = match key {
                    // `[props, key][0]` evaluates both in source order and keeps the props.
                    Some(key) => format!("[{}, {key}][0]", props.php),
                    None => props.php,
                };
                Ok(Out::atom(
                    format!("\\SpacePress\\Html::component({}, {props})", checked_function(f).php),
                    Ty::Html,
                ))
            }
            JsxKind::Fragment => {
                let children = self.jsx_children(&jsx.children)?;
                Ok(Out::atom(self.fold_children(children), Ty::Html))
            }
            JsxKind::Intrinsic(tag) => self.jsx_element(tag, jsx, span),
        }
    }

    fn jsx_children(&mut self, children: &[Expr]) -> Result<Vec<String>> {
        let mut out = Vec::new();
        for child in children {
            if let ExprKind::Str(text) = &child.kind {
                out.push(format!("\\SpacePress\\Html::raw({})", php_str(&jsx_escape(text))));
                continue;
            }
            let v = self.expr(child)?;
            let v = self.finish_value(v, child.span)?;
            self.jsx_child_type(&v.ty, child.span)?;
            out.push(v.php);
        }
        Ok(merge_static(out))
    }

    /// What React accepts as a child: text, numbers, booleans and nullish (which render nothing),
    /// rendered JSX, and arrays of those.
    fn jsx_child_type(&self, ty: &Ty, span: Span) -> Result<()> {
        let ok = ty.all(|t| match t {
            Ty::Html
            | Ty::Str
            | Ty::StrLit(_)
            | Ty::FreshStrLit(_)
            | Ty::Num
            | Ty::NumLit(_)
            | Ty::FreshNumLit(_)
            | Ty::BigInt
            | Ty::Bool
            | Ty::BoolLit(_)
            | Ty::FreshBoolLit(_)
            | Ty::Null
            | Ty::Undefined
            | Ty::Void
            | Ty::Never
            | Ty::Dynamic => true,
            // `ReactNode`'s nested arrays: `\SpacePress\Html::child` checks each element when it renders.
            Ty::Array(inner) | Ty::NonEmptyArray(inner) if **inner == Ty::Unknown => true,
            Ty::Array(inner) | Ty::NonEmptyArray(inner) => self.jsx_child_type(inner, span).is_ok(),
            Ty::Tuple(items) | Ty::ArrayLiteral(items) => items.iter().all(|t| self.jsx_child_type(t, span).is_ok()),
            _ => false,
        });
        if ok {
            Ok(())
        } else {
            err_help(
                span,
                format!("{} can't be rendered as a JSX child", ty.describe()),
                "render one of its fields, e.g. `{item.title}`, or map it to elements",
            )
        }
    }

    fn jsx_element(&mut self, tag: &str, jsx: &Jsx, span: Span) -> Result<Out> {
        // Browsers lowercase tag names, so every tag rule matches the lowercased name
        // (docs/decisions/2026-11-08-tsx-to-php.md, "Contexts text escaping can't make safe").
        let folded_tag = tag.to_ascii_lowercase();
        // React hoists or preloads these into the document head, which a fragment of a page can't
        // reproduce; workstream 6's root layout owns the head.
        if matches!(
            folded_tag.as_str(),
            "title" | "meta" | "link" | "script" | "style" | "base"
        ) {
            // The fix differs by tag, and `metadata` is where each of them goes.
            let help = match folded_tag.as_str() {
                "script" => {
                    "load a script with `scripts` in `export const metadata`: `scripts: [\"/app.js\"]` is the module public/app.js (an https:// URL also works), `{ inline: \"...\" }` runs in <head> before the page paints, `{ src, strategy: \"defer\" }` is a classic script; JSON-LD goes in `jsonLd`"
                }
                "style" => "put the rules in a .css file and import it: `import \"./site.css\"`",
                "link" => {
                    "import a stylesheet from TSX (`import \"./site.css\"`); any other `<link>` goes in `links` in `export const metadata`"
                }
                _ => "set the title, description and other head tags with `export const metadata`",
            };
            return err_help(span, format!("a component can't render `<{tag}>`"), help);
        }
        if folded_tag == "textarea" && !jsx.children.is_empty() {
            return err_help(
                span,
                "`<textarea>` can't have children",
                "set its text with `defaultValue`",
            );
        }
        // Raw-text and embedding elements: text escaping can't make an expression safe inside them.
        if RAW_TEXT_TAGS.contains(&folded_tag.as_str()) {
            for child in &jsx.children {
                match &child.kind {
                    ExprKind::Str(text) if !text.to_ascii_lowercase().contains(&format!("</{folded_tag}")) => {}
                    ExprKind::Str(_) => {
                        return err_help(
                            child.span,
                            format!("this text closes `<{tag}>` early"),
                            format!("remove `</{folded_tag}` from the text"),
                        );
                    }
                    _ => {
                        return err_help(
                            child.span,
                            format!("`<{tag}>` takes only literal text"),
                            "its content isn't parsed as escaped text, so values can't be placed in it safely",
                        );
                    }
                }
            }
        }
        let mut entries = Vec::new();
        let mut spread = false;
        // A named field of `<form action={name}>`: checked against the action's input, and given
        // the last submit's state for it (`Forms::control`) before the author's own attributes.
        if let Some(entry) = self.form_field(&folded_tag, jsx)? {
            entries.push(entry);
            spread = true;
        }
        let mut form_action: Option<String> = None;
        for attr in &jsx.attrs {
            match attr {
                JsxAttr::Named { name, value, span } => {
                    let literal = match &value.kind {
                        ExprKind::Str(text) => Some(text.as_str()),
                        _ => None,
                    };
                    // In a client component, handlers and refs exist only in the browser: the
                    // directives below carry them, and the server HTML has no attribute for them.
                    let folded = name.to_ascii_lowercase();
                    if name == "ref" && self.client.is_none() {
                        return err_help(
                            *span,
                            "`ref` in a server component",
                            "move the element into a \"use client\" component",
                        );
                    }
                    if self.client.is_some()
                        && (name == "ref"
                            || (folded.starts_with("on")
                                && folded.len() > 2
                                && literal.is_none()
                                && !matches!(value.kind, ExprKind::Template(..))))
                    {
                        continue;
                    }
                    if self.client.is_some() && name.to_ascii_lowercase().starts_with("data-wp-") {
                        return err_help(
                            *span,
                            format!("`{name}` is a directive SpacePress writes"),
                            "use state, props and handlers; the compiler adds the directives",
                        );
                    }
                    // `<form action={subscribe}>`: a form that posts to the action, with or without
                    // JavaScript (docs/spec/rendering.md §4.2).
                    if folded_tag == "form"
                        && name == "action"
                        && let Some(action) = self.action_named(value)?
                    {
                        if self.client.is_some() {
                            return err_help(
                                value.span,
                                "a \"use client\" component's form calls its action from a handler",
                                "write `onSubmit` and call the action there, or move the form into a server component",
                            );
                        }
                        form_action = Some(action);
                        continue;
                    }
                    self.jsx_attribute_rule(&folded_tag, name, literal, value, *span)?;
                    // In a list's or conditional's `<template>`, a value the browser computes is
                    // left to its directive: the server has no item to compute it from. A style
                    // object keeps the properties that don't change.
                    let value = match self.client.as_ref() {
                        Some(ctx) if ctx.template && ctx.analysis.reactive(value) => match &value.kind {
                            ExprKind::Object(props) if name.eq_ignore_ascii_case("style") => {
                                let fixed: Vec<Prop> = props
                                    .iter()
                                    .filter(|p| !matches!(p, Prop::KV(_, v) if ctx.analysis.reactive(v)))
                                    .cloned()
                                    .collect();
                                &Expr {
                                    kind: ExprKind::Object(fixed),
                                    span: value.span,
                                }
                            }
                            _ => continue,
                        },
                        _ => value,
                    };
                    if name == "key" && self.client.is_some() {
                        continue;
                    }
                    let v = self.expr(value)?;
                    let v = self.finish_value(v, value.span)?;
                    let php = if name.eq_ignore_ascii_case("style") {
                        self.jsx_style_type(&v.ty, value.span)?;
                        style_of(&v.php, &v.ty)
                    } else {
                        v.php
                    };
                    entries.push(format!("{} => {}", php_str(name), php));
                }
                JsxAttr::Spread(value) => {
                    let v = self.expr(value)?;
                    let v = self.finish_value(v, value.span)?;
                    // Only a spread with a closed set of keys: each key meets the rules as if written out.
                    let fields = match v.ty.non_null() {
                        Ty::Obj(fields) | Ty::ObjLiteral(fields) => fields,
                        Ty::Instance(_, fields) => match *fields {
                            Ty::Obj(fields) | Ty::ObjLiteral(fields) => fields,
                            other => {
                                return err(value.span, format!("can't spread {} into attributes", other.describe()));
                            }
                        },
                        other => {
                            return err_help(
                                value.span,
                                format!("can't spread {} into attributes", other.describe()),
                                "spread an object whose type lists its keys, or write the attributes out",
                            );
                        }
                    };
                    for (key, (ty, _)) in &fields {
                        let literal = match ty {
                            Ty::StrLit(text) | Ty::FreshStrLit(text) => Some(text.as_str()),
                            _ => None,
                        };
                        self.jsx_attribute_rule(&folded_tag, key, literal, value, value.span)
                            .map_err(|d| d.help(format!("the spread sets `{key}`; write the attributes out")))?;
                        if key.eq_ignore_ascii_case("style") {
                            self.jsx_style_type(ty, value.span)?;
                        }
                    }
                    spread = true;
                    // A spread is narrowed to the keys its type declares, and its `style` to the
                    // properties the style's type declares: extra keys in the data are dropped.
                    let keys: Vec<String> = fields.keys().map(|k| php_str(k)).collect();
                    let narrowed = format!(
                        "\\array_intersect_key(({})->p ?? [], \\array_flip([{}]))",
                        v.wrapped(),
                        keys.join(", ")
                    );
                    let narrowed = match fields.iter().find(|(k, _)| k.as_str() == "style") {
                        Some((_, (style_ty, _))) => format!(
                            "(static function (array $a): array {{ if (\\array_key_exists('style', $a)) {{ $a['style'] = {}; }} return $a; }})({narrowed})",
                            style_of("$a['style']", style_ty)
                        ),
                        None => narrowed,
                    };
                    entries.push(format!("...{narrowed}"));
                }
            }
        }
        entries.extend(self.client_directives(jsx)?);
        if let Some(action) = &form_action {
            if jsx.attrs.iter().any(|a| matches!(a, JsxAttr::Named { name, .. } if name.eq_ignore_ascii_case("method") || name.eq_ignore_ascii_case("encType")))
            {
                return err_help(
                    span,
                    "a form with an action posts it form-encoded",
                    "remove `method` and `encType`; SpacePress sets them",
                );
            }
            entries.push(format!(
                "...\\SpacePress\\Render\\Forms::attributes({})",
                php_str(action)
            ));
            spread = true;
        }
        // A client element's dynamic text: `data-wp-text` on the element when it is the only
        // child, otherwise a compiler `<span>` around it (generator B).
        let mut client_children = None;
        if self.client.is_some() && !RAW_TEXT_TAGS.contains(&folded_tag.as_str()) {
            let alone = jsx.children.len() == 1;
            let mut out = Vec::new();
            for child in &jsx.children {
                if let ExprKind::Str(text) = &child.kind {
                    out.push(format!("\\SpacePress\\Html::raw({})", php_str(&jsx_escape(text))));
                    continue;
                }
                // A list or conditional over state: the server renders it now, and the browser
                // re-renders it from a `<template>` when the state changes.
                if let Some(reactive) = self.client_reactive(child)? {
                    out.push(self.client_reactive_php(child, reactive)?);
                    continue;
                }
                let v = self.expr(child)?;
                let v = self.finish_value(v, child.span)?;
                self.jsx_child_type(&v.ty, child.span)?;
                let (php, directive) = self.client_text(child, v.php, alone)?;
                if let Some(r) = directive {
                    entries.push(format!("'data-wp-text' => {}", php_str(&r)));
                }
                out.push(php);
            }
            client_children = Some(out);
        }
        let attrs = if spread {
            // A later attribute replaces an earlier spread key, as object spread does.
            format!(
                "\\array_merge({})",
                entries
                    .iter()
                    .map(|e| match e.strip_prefix("...") {
                        Some(s) => s.to_string(),
                        None => format!("[{e}]"),
                    })
                    .collect::<Vec<_>>()
                    .join(", ")
            )
        } else {
            format!("[{}]", entries.join(", "))
        };
        // The browser reads an HTML tag in any case as its lowercase name, so the output uses that
        // name and `Html::element` applies the tag's rules (`<bR/>` is a void `<br/>`; React would
        // print `<bR></bR>`, which browsers parse as two line breaks). SVG's camelCase elements and
        // custom elements keep the case they were written in.
        let output_tag = if SVG_CAMEL_TAGS.contains(&tag) || tag.contains('-') {
            tag.to_string()
        } else {
            folded_tag.clone()
        };
        let mut args = vec![php_str(&output_tag), attrs];
        // The return path and, for a signed-in render, the REST nonce, after the author's fields.
        let form_fields = form_action
            .as_ref()
            .map(|action| format!("\\SpacePress\\Render\\Forms::fields({})", php_str(action)));
        // A literal string child stays a string, so `Html::element` can apply React's rules that
        // depend on it (the doubled leading newline in `<pre>`).
        match (jsx.children.as_slice(), client_children) {
            (
                [
                    Expr {
                        kind: ExprKind::Str(text),
                        ..
                    },
                ],
                _,
            ) => args.push(php_str(text)),
            (_, Some(children)) => args.extend(children),
            (children, None) => {
                // The fields of `<form action={name}>` are the ones its children name.
                let outer = form_action.as_ref().map(|action| {
                    let act = &self.schema.actions[action];
                    // Each input field, and whether it holds a list (several values of one name).
                    let fields = act
                        .input
                        .values()
                        .map(|c| {
                            let list = matches!(c.ty, ColType::Select | ColType::RefList | ColType::MediaList)
                                || c.shape.as_ref().is_some_and(|s| s["type"] == "array");
                            (c.name.clone(), list)
                        })
                        .collect();
                    // A typed input that couldn't be read has its own error: its fields are unknown.
                    let known = !act.typed_input || act.input_ty.is_some();
                    std::mem::replace(&mut self.form_scope, known.then(|| (action.clone(), fields)))
                });
                let children = self.jsx_children(children);
                if let Some(outer) = outer {
                    self.form_scope = outer;
                }
                args.extend(children?);
            }
        }
        args.extend(form_fields);
        if let Some(folded) = self.fold_element(&output_tag, jsx, spread || form_action.is_some(), &args[2..]) {
            return Ok(Out::atom(folded, Ty::Html));
        }
        Ok(Out::atom(
            format!("\\SpacePress\\Html::element({})", args.join(", ")),
            Ty::Html,
        ))
    }

    /// The element as markup computed now (`html::open_tag`), when everything `Html::element`
    /// would read is known at build time: a tag it renders from attributes and children alone,
    /// literal attribute values only, no spread, form action or client directive. `children` are the
    /// compiled children; static ones are already escaped markup. A fully static element is one
    /// `Html::raw`; one with dynamic children places them between its static open and close tags.
    /// A field inside `<form action={name}>` (`<input>`, `<textarea>`, `<select>`, `<button>`) with a
    /// literal `name`, written in the form's own JSX: the name must be one of the action's input
    /// fields, as the action refuses any other, and the field gets `Forms::control`'s attributes:
    /// `aria-invalid` when the last submit's error names it, and after that error the value typed or
    /// the boxes checked. A control the browser never sends (`type="button"`, `disabled`, a submitter
    /// posting elsewhere) and a field of another form (`form="id"`) are left alone.
    fn form_field(&self, tag: &str, jsx: &Jsx) -> Result<Option<String>> {
        let Some((action, fields)) = &self.form_scope else {
            return Ok(None);
        };
        if !matches!(tag, "input" | "textarea" | "select" | "button") {
            return Ok(None);
        }
        let attr = |key: &str| {
            jsx.attrs.iter().find_map(|a| match a {
                JsxAttr::Named { name, value, .. } if name == key => Some(value),
                _ => None,
            })
        };
        let literal = |key: &str| {
            attr(key).map(|v| match &v.kind {
                ExprKind::Str(text) => Some(text.as_str()),
                _ => None,
            })
        };
        let set = |keys: &[&str]| keys.iter().any(|k| attr(k).is_some());
        let kind = match literal("type") {
            Some(Some(kind)) => Some(kind.to_ascii_lowercase()),
            Some(None) => None,
            None if tag == "button" => Some("submit".to_string()),
            None if tag == "input" => Some("text".to_string()),
            None => Some(tag.to_string()),
        };
        // Sent with another form, never sent, or sent to another address.
        let disabled = attr("disabled").is_some_and(|v| matches!(v.kind, ExprKind::Bool(true)));
        if set(&["form", "formAction"]) || disabled || matches!(kind.as_deref(), Some("button" | "reset")) {
            return Ok(None);
        }
        let Some(name_expr) = attr("name") else { return Ok(None) };
        let ExprKind::Str(name) = &name_expr.kind else {
            return Ok(None);
        };
        if kind.as_deref() == Some("image") {
            return err_help(
                name_expr.span,
                format!(
                    "an image button named `{name}` sends `{name}.x` and `{name}.y`, which `{action}` would refuse"
                ),
                "remove `name`, or use a `<button>` with an image inside",
            );
        }
        let field = name.strip_suffix("[]").unwrap_or(name);
        // What `Forms::decode` drops before the action reads the body.
        if matches!(field, "_sp_return" | "_sp_form" | "_wpnonce" | "_locale" | "_method") {
            return Ok(None);
        }
        let Some((_, list)) = fields.iter().find(|(f, _)| f == field) else {
            let help = match suggest(field, fields.iter().map(|(f, _)| f.as_str())) {
                Some(s) => format!("did you mean `{s}`?"),
                None if fields.is_empty() => format!("`{action}` takes no input; remove the name"),
                None => format!(
                    "`{action}` takes {}",
                    fields
                        .iter()
                        .map(|(f, _)| format!("`{f}`"))
                        .collect::<Vec<_>>()
                        .join(", ")
                ),
            };
            return err_help(
                name_expr.span,
                format!("`{field}` isn't an input of `{action}`, so the action would refuse this form"),
                help,
            );
        };
        // `value` refills what was typed (over a `defaultValue` the page wrote, such as the stored
        // value of an edit form; a `value` the page sets wins); `checked` checks the box or option
        // again when its value was sent (over a `defaultChecked`); `none` only marks the field. One text box can't hold a list's values, so a list field's
        // boxes are refilled only when they are checkboxes.
        let (mode, option) = match kind.as_deref() {
            Some("submit") => return Ok(None),
            Some("checkbox" | "radio") if set(&["checked"]) => ("none", None),
            Some("checkbox" | "radio") => match literal("value") {
                None => ("checked", None),
                Some(Some(v)) => ("checked", Some(v)),
                Some(None) => ("none", None),
            },
            Some("password" | "hidden" | "file") | None => ("none", None),
            Some("select") if attr("multiple").is_some_and(|v| !matches!(v.kind, ExprKind::Bool(false))) => {
                ("none", None)
            }
            _ if *list || name.ends_with("[]") || set(&["value"]) => ("none", None),
            _ => ("value", None),
        };
        let option = option.map_or_else(|| "null".to_string(), php_str);
        Ok(Some(format!(
            "...\\SpacePress\\Render\\Forms::control({}, {}, {}, {option})",
            php_str(action),
            php_str(name),
            php_str(mode)
        )))
    }

    fn fold_element(&mut self, tag: &str, jsx: &Jsx, spread: bool, children: &[String]) -> Option<String> {
        if spread || self.client.is_some() || !html::foldable_tag(tag) {
            return None;
        }
        // A void element renders no children, but `Html::element` still receives (evaluates) them:
        // their effects and errors stay on the runtime path.
        if html::is_void(tag) && !jsx.children.is_empty() {
            return None;
        }
        let mut attrs = Vec::new();
        for attr in &jsx.attrs {
            let JsxAttr::Named { name, value, .. } = attr else {
                return None;
            };
            let literal = match &value.kind {
                ExprKind::Str(text) => html::Lit::Str(text),
                ExprKind::Bool(b) => html::Lit::Bool(*b),
                _ => return None,
            };
            attrs.push((name.as_str(), literal));
        }
        let open = html::open_tag(tag, &attrs)?;
        if html::is_void(tag) {
            return Some(format!("\\SpacePress\\Html::raw({})", php_str(&format!("{open}/>"))));
        }
        // A single literal string child is passed to `Html::element` unescaped (see above).
        let children: Vec<String> = match jsx.children.as_slice() {
            [
                Expr {
                    kind: ExprKind::Str(text),
                    ..
                },
            ] => vec![format!("\\SpacePress\\Html::raw({})", php_str(&jsx_escape(text)))],
            _ => children.to_vec(),
        };
        let mut parts = vec![format!("\\SpacePress\\Html::raw({})", php_str(&format!("{open}>")))];
        parts.extend(children);
        parts.push(format!("\\SpacePress\\Html::raw({})", php_str(&format!("</{tag}>"))));
        Some(self.fold_children(parts))
    }

    /// Flatten static runs across nested tags and fragments. Only compiler-escaped literals
    /// enter the template. The other children keep their source evaluation order and render lazily.
    fn fold_children(&mut self, children: Vec<String>) -> String {
        let mut parts = Vec::new();
        for child in children {
            match self.folded_parts.remove(&child) {
                Some(inner) => parts.extend(inner),
                None => parts.push(child),
            }
        }
        let parts = merge_static(parts);
        let mut literals = vec![String::new()];
        let mut slots = Vec::new();
        for part in &parts {
            if let Some(markup) = static_markup(part) {
                literals.last_mut().unwrap().push_str(&markup);
            } else {
                slots.push(part.as_str());
                literals.push(String::new());
            }
        }
        if slots.is_empty() {
            return format!("\\SpacePress\\Html::raw({})", php_str(&literals[0]));
        }
        let php = if literals.iter().all(String::is_empty) {
            format!("\\SpacePress\\Html::children({})", slots.join(", "))
        } else {
            let literals = literals.iter().map(|s| php_str(s)).collect::<Vec<_>>().join(", ");
            format!("\\SpacePress\\Html::template([{literals}], {})", slots.join(", "))
        };
        self.folded_parts.insert(php.clone(), parts);
        php
    }

    /// One attribute of an intrinsic element, named in the source or set by a closed spread,
    /// against the record's build-time rules. `literal` is its value when that is a known string.
    fn jsx_attribute_rule(&self, tag: &str, name: &str, literal: Option<&str>, value: &Expr, span: Span) -> Result<()> {
        if !valid_attribute_name(name) {
            return err_help(
                span,
                format!("`{name}` isn't a valid attribute name"),
                "attribute names start with a letter, `_` or `:`, then letters, digits, `_`, `.`, `:` or `-`",
            );
        }
        let folded = name.to_ascii_lowercase();
        // `style` is narrowed to its declared properties; any other spelling would skip that.
        if folded == "style" && name != "style" {
            return err_help(
                span,
                format!("`{name}` is spelled `style`"),
                "write `style` in lowercase",
            );
        }
        if folded == "dangerouslysetinnerhtml" {
            return err_help(
                span,
                "`dangerouslySetInnerHTML` isn't supported",
                "render the value as a child, which is escaped; trusted markup will use `<Html>`",
            );
        }
        if folded == "srcdoc" {
            return err_help(
                span,
                "`srcDoc` isn't supported",
                "it is a document parsed as HTML; link to the document with `src`, and trusted markup will use `<Html>`",
            );
        }
        if folded.starts_with("on") && folded.len() > 2 {
            return if literal.is_some() || matches!(value.kind, ExprKind::Str(_) | ExprKind::Template(..)) {
                err_help(
                    span,
                    format!("`{name}` with a string is inline script"),
                    "handle events in a \"use client\" component with a function",
                )
            } else {
                err_help(
                    span,
                    format!("server components can't handle events (`{name}`)"),
                    "move the handler into a \"use client\" component",
                )
            };
        }
        if is_url_attribute(&folded)
            && let Some(url) = literal
            && !safe_url(url)
            && !safe_data_media_url(tag, &folded, url)
        {
            return err_help(
                value.span,
                format!("`{name}` is an unsafe URL"),
                "use an http(s) or mailto URL, or one without a scheme (`/path`, `?page=2`, `#top`)",
            );
        }
        // SVG animation can set any attribute of its target, URL attributes included, so it takes
        // only literal values, and never targets a URL attribute.
        if matches!(tag, "animate" | "set" | "animatemotion" | "animatetransform") {
            if folded == "attributename"
                && let Some(target) = literal
                && (is_url_attribute(&target.to_ascii_lowercase()) || target.to_ascii_lowercase().starts_with("on"))
            {
                return err_help(
                    span,
                    format!("SVG animation of `{target}`"),
                    "animate presentation attributes only",
                );
            }
            if matches!(folded.as_str(), "attributename" | "values" | "to" | "from" | "by") && literal.is_none() {
                return err_help(
                    span,
                    format!("`{name}` on `<{tag}>` must be literal"),
                    "SVG animation can rewrite its target's attributes, so its values can't come from data",
                );
            }
        }
        Ok(())
    }

    /// `style` takes an object whose keys are known at build time, so request data can only fill
    /// values (which `\SpacePress\Html` escapes), never choose properties.
    fn jsx_style_type(&self, ty: &Ty, span: Span) -> Result<()> {
        match ty.non_null() {
            Ty::Obj(fields) | Ty::ObjLiteral(fields)
                if fields.values().all(|(t, _)| {
                    t.all(|t| {
                        t.is_str() || t.is_num() || matches!(t, Ty::Undefined | Ty::Null | Ty::Bool | Ty::BoolLit(_))
                    })
                }) =>
            {
                Ok(())
            }
            Ty::Undefined | Ty::Never => Ok(()),
            other => err_help(
                span,
                format!("`style` needs an object with fixed keys, not {}", other.describe()),
                "write the properties out, e.g. `style={{ color: c }}`",
            ),
        }
    }

    fn await_expr(&mut self, x: &Expr, span: Span) -> Result<Out> {
        if !self.fx().is_async {
            return err_help(
                span,
                "`await` only works in async functions",
                "mark the function `async`",
            );
        }
        let v = self.expr(x)?;
        let module = self.fx().module;
        let site = php_str(&crate::diag::site(span));
        if self.javascript_module(module) && !matches!(v.ty, Ty::Promise(_)) {
            let v = self.finish_value(v, x.span)?;
            self.mark_uses_jobs();
            return Ok(Out::atom(
                format!("\\SpacePress\\JsJobs::await({}, {site})", v.php),
                Ty::Dynamic,
            ));
        }
        let awaited_ty = match &v.ty {
            Ty::Promise(_) => Some(self.unwrap_promise_checked(&v.ty, x.span)?),
            Ty::Union(ts) if ts.iter().any(|t| matches!(t, Ty::Promise(_))) => {
                Some(self.unwrap_promise_checked(&v.ty, x.span)?)
            }
            Ty::Dynamic => Some(Ty::Dynamic),
            Ty::Unknown => Some(Ty::Unknown),
            _ => None,
        };
        match awaited_ty {
            Some(ty) => {
                self.mark_uses_jobs();
                Ok(Out::atom(format!("\\SpacePress\\JsJobs::await({}, {site})", v.php), ty))
            }
            None => err_help(
                span,
                format!("awaiting {} does nothing", v.ty.describe()),
                "only await Promises, SpacePress database/fetch calls, and async functions",
            ),
        }
    }

    fn date_milliseconds(&mut self, args: &[ArrEl], span: Span) -> Result<String> {
        let argv = self.plain_args(args)?;
        match argv.as_slice() {
            [] => {
                self.route_opaque("new Date()");
                Ok("\\SpacePress\\Js::now()".into())
            }
            [value] => Ok(format!("\\SpacePress\\Js::date({})", value.php)),
            many => {
                for (i, a) in many.iter().enumerate() {
                    if !a.ty.is_num() && a.ty != Ty::Dynamic && a.ty != Ty::Unknown {
                        return err(
                            span,
                            format!(
                                "argument {} of new Date() must be a number, not {}",
                                i + 1,
                                a.ty.describe()
                            ),
                        );
                    }
                }
                let list = many.iter().map(|a| a.php.clone()).collect::<Vec<_>>().join(", ");
                Ok(format!("(\\SpacePress\\JsDate::from_components({list}))->milliseconds"))
            }
        }
    }

    fn new_expr(&mut self, callee: &Expr, args: &[ArrEl], type_args: &[TyAnn], span: Span) -> Result<Out> {
        if let ExprKind::Member {
            obj,
            prop,
            optional: false,
            ..
        } = &callee.kind
            && let ExprKind::Ident(ns) = &obj.kind
            && ns == "Intl"
            && matches!(self.resolve("Intl", obj.span)?, Resolved::Global("Intl"))
            && let Some(kind) = match prop.as_str() {
                "DateTimeFormat" => Some(crate::types::IntlKind::DateTimeFormat),
                "NumberFormat" => Some(crate::types::IntlKind::NumberFormat),
                "Collator" => Some(crate::types::IntlKind::Collator),
                "PluralRules" => Some(crate::types::IntlKind::PluralRules),
                _ => None,
            }
        {
            self.builtin_args("constructor", &format!("Intl.{prop}"), args, span)?;
            let argv = self.plain_args(args)?;
            let locales = argv
                .first()
                .map(|a| a.php.as_str())
                .unwrap_or("\\SpacePress\\JsUndefined::Value");
            let options = argv
                .get(1)
                .map(|a| a.php.as_str())
                .unwrap_or("\\SpacePress\\JsUndefined::Value");
            let ty = if self.javascript_module(self.fx.as_ref().expect("fn").module) {
                Ty::Dynamic
            } else {
                Ty::Intl(kind)
            };
            return Ok(Out::atom(
                format!(
                    "\\SpacePress\\JsIntl::construct({}, {locales}, {options})",
                    php_str(prop)
                ),
                ty,
            ));
        }
        if let ExprKind::Ident(name) = &callee.kind
            && let Resolved::Global(g) = self.resolve(name, callee.span)?
            && BINARY_GLOBALS.contains(&g)
        {
            self.binary_global(g, callee.span)?;
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::dynamicConstruct({}, {argv})", php_str(g)),
                Ty::Dynamic,
            ));
        }
        if let Some(out) = self.host_new(callee, args, span)? {
            return Ok(out);
        }
        if let ExprKind::Ident(name) = &callee.kind
            && matches!(self.resolve(name, callee.span)?, Resolved::Global(_))
            && (!matches!(name.as_str(), "Map" | "Set" | "WeakMap" | "WeakSet")
                || self.javascript_module(self.fx.as_ref().expect("fn").module))
        {
            self.builtin_args("constructor", name, args, span)?;
        }
        if let ExprKind::Ident(name) = &callee.kind
            && matches!(name.as_str(), "Map" | "Set")
            && matches!(self.resolve(name, callee.span)?, Resolved::Global(_))
            && !self.javascript_module(self.fx.as_ref().expect("fn").module)
        {
            return self.typed_collection(name == "Map", args, type_args, span);
        }
        if let ExprKind::Ident(name) = &callee.kind
            && matches!(name.as_str(), "URL" | "URLSearchParams")
            && matches!(self.resolve(name, callee.span)?, Resolved::Global(_))
            && !self.javascript_module(self.fx.as_ref().expect("fn").module)
        {
            return self.typed_url(name == "URL", args, span);
        }
        if let ExprKind::Ident(name) = &callee.kind
            && name == "AbortController"
            && matches!(self.resolve(name, callee.span)?, Resolved::Global(_))
            && !self.javascript_module(self.fx.as_ref().expect("fn").module)
        {
            if !args.is_empty() {
                return err(span, "`new AbortController()` takes no arguments");
            }
            return Ok(Out::atom(
                "(new \\SpacePress\\JsAbortController())",
                Ty::AbortController,
            ));
        }
        if let ExprKind::Ident(name) = &callee.kind
            && name == "RegExp"
            && matches!(self.resolve(name, callee.span)?, Resolved::Global("RegExp"))
            && !self.javascript_module(self.fx.as_ref().expect("fn").module)
        {
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::dynamicConstruct('RegExp', {argv})"),
                Ty::Regex,
            ));
        }
        if let ExprKind::Ident(name) = &callee.kind
            && name == "Promise"
            && matches!(self.resolve(name, callee.span)?, Resolved::Global("Promise"))
            && !self.javascript_module(self.fx.as_ref().expect("fn").module)
        {
            if let Some(ArrEl::Spread(x)) = args.iter().find(|a| matches!(a, ArrEl::Spread(_))) {
                return err(x.span, "spread arguments aren't supported in this call");
            }
            let module = self.fx().module;
            let resolved_ty = match type_args.first() {
                Some(ann) => {
                    let ty = self.resolve_runtime_ann(ann, module)?;
                    self.unwrap_promise_checked(&ty, span)?
                }
                None => Ty::Unknown,
            };
            let resolve_arg = if matches!(resolved_ty, Ty::Void | Ty::Undefined | Ty::Unknown) {
                Ty::union([
                    resolved_ty.clone(),
                    Ty::Promise(Box::new(resolved_ty.clone())),
                    Ty::Undefined,
                ])
            } else {
                Ty::union([resolved_ty.clone(), Ty::Promise(Box::new(resolved_ty.clone()))])
            };
            let resolve_fn = Ty::Fn(vec![resolve_arg], Box::new(Ty::Undefined));
            let reject_fn = Ty::Fn(vec![Ty::union([Ty::Unknown, Ty::Undefined])], Box::new(Ty::Undefined));
            let exec_expr = self.arg(args, 0, span, "an executor")?;
            let exec = self.callback(exec_expr, &[resolve_fn, reject_fn])?;
            self.mark_uses_jobs();
            return Ok(Out::atom(
                format!("\\SpacePress\\JsPromise::construct({})", exec.php),
                Ty::Promise(Box::new(resolved_ty)),
            ));
        }
        if self.javascript_module(self.fx.as_ref().expect("fn").module)
            && let ExprKind::Ident(name) = &callee.kind
            && matches!(
                name.as_str(),
                "Promise" | "ReadableStream" | "WritableStream" | "TransformStream"
            )
            && matches!(self.resolve(name, callee.span)?, Resolved::Global(_))
        {
            let argv = self.javascript_args(args)?;
            self.mark_uses_jobs();
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::dynamicConstruct({}, {argv})", php_str(name)),
                Ty::Dynamic,
            ));
        }
        if self.javascript_module(self.fx.as_ref().expect("fn").module) {
            if let ExprKind::Ident(name) = &callee.kind
                && matches!(
                    name.as_str(),
                    "Set"
                        | "Map"
                        | "WeakMap"
                        | "WeakSet"
                        | "Date"
                        | "RegExp"
                        | "URL"
                        | "URLSearchParams"
                        | "AbortController"
                )
                && matches!(self.resolve(name, callee.span)?, Resolved::Global(_))
            {
                if name == "Date" {
                    crate::builtins::check_date_literal(args, span)?;
                }
                let argv = self.javascript_args(args)?;
                return Ok(Out::atom(
                    format!("\\SpacePress\\Js::dynamicConstruct({}, {argv})", php_str(name)),
                    Ty::Dynamic,
                ));
            }
            if !matches!(&callee.kind, ExprKind::Ident(name) if self.scope_local(name).is_none()
                && !matches!(self.resolve(name, callee.span), Ok(Resolved::ModuleBinding(_))))
            {
                let ctor = self.expr(callee)?;
                if ctor.ty == Ty::Dynamic {
                    self.class_access_guard(span)?;
                    let argv = self.javascript_args(args)?;
                    return Ok(Out::atom(
                        format!("\\SpacePress\\Js::construct_value({}, {argv})", ctor.php),
                        Ty::Dynamic,
                    ));
                }
            }
        }
        if let ExprKind::Ident(n) = &callee.kind
            && let Resolved::Value(Value::Class(class), _) = self.resolve(n, callee.span)?
        {
            return self.construct_class(&class, args, span);
        }
        let ExprKind::Ident(n) = &callee.kind else {
            return err(span, "`new` only works with Date, Error, and HttpError");
        };
        match self.resolve(n, callee.span)? {
            Resolved::Global("Date") => {
                let ms = self.date_milliseconds(args, span)?;
                Ok(Out::atom(format!("new \\SpacePress\\JsDate({ms})"), Ty::Date))
            }
            Resolved::Global(g) if ERROR_CONSTRUCTORS.contains(&g) => self.error_constructor(g, args),
            Resolved::Global(g @ ("Boolean" | "String" | "Number")) => {
                Err(crate::builtins::wrapper_object_refusal(g, span))
            }
            Resolved::Value(Value::Builtin(Builtin::HttpError), _) => err(
                span,
                "create HttpError directly in a `throw`: `throw new HttpError(404, \"not_found\", \"...\")`",
            ),
            _ => err_help(
                span,
                format!("`new {n}` isn't supported"),
                if n == "Map" {
                    "use Record<string, T> for string keys, or an array for simple membership; these do not provide Map key identity"
                } else if matches!(n.as_str(), "WeakMap" | "WeakSet") {
                    "use it from imported JavaScript, or key a Record<string, T> by a string id"
                } else {
                    "use plain objects and arrays, or a supported named class"
                },
            ),
        }
    }

    fn collection_method(&mut self, recv: &Out, m: &str, args: &[ArrEl], span: Span, m_span: Span) -> Result<Out> {
        let r = recv.wrapped();
        let (key, value, set) = match &recv.ty.non_null() {
            Ty::MapOf(k, v) => ((**k).clone(), (**v).clone(), false),
            Ty::SetOf(t) => ((**t).clone(), (**t).clone(), true),
            Ty::Iter(_) => {
                return err_help(
                    m_span,
                    format!("calling `{m}()` on an iterator isn't supported in typed code"),
                    "iterate with for…of, spread or Array.from",
                );
            }
            _ => unreachable!("collection receiver"),
        };
        let arg = |this: &mut Self, i: usize, want: &Ty, what: &str| -> Result<Out> {
            let x = this.arg(args, i, span, what)?;
            let v = this.expr(x)?;
            let v = this.finish_value(v, x.span)?;
            if !assignable(&v.ty, want) {
                return err_help(
                    x.span,
                    format!("{} isn't assignable to {}", v.ty.describe(), want.describe()),
                    "pass a value of the collection's declared type, or widen its type arguments",
                );
            }
            Ok(v)
        };
        let iter = |kind: &str, el: Ty| {
            Out::atom(
                format!(
                    "(new \\SpacePress\\JsIterator({r}->{kind}Iterator(), {}))",
                    php_str(if set { "Set Iterator" } else { "Map Iterator" })
                ),
                Ty::Iter(Box::new(el)),
            )
        };
        Ok(match (set, m) {
            (false, "get") => {
                let k = arg(self, 0, &key, "a key")?;
                Out::atom(format!("{r}->get({})", k.php), Ty::union([value, Ty::Undefined]))
            }
            (false, "set") => {
                let k = arg(self, 0, &key, "a key")?;
                let v = arg(self, 1, &value, "a value")?;
                Out::atom(format!("{r}->set({}, {})", k.php, v.php), recv.ty.non_null())
            }
            (true, "add") => {
                let k = arg(self, 0, &key, "a value")?;
                Out::atom(format!("{r}->add({})", k.php), recv.ty.non_null())
            }
            (_, "has" | "delete") => {
                // Like TypeScript, a probe must have the key type; SameValueZero then decides.
                let k = arg(self, 0, &key, "a key")?;
                Out::atom(format!("{r}->{m}({})", k.php), Ty::Bool)
            }
            (_, "clear") => Out::atom(format!("\\SpacePress\\Js::clearCollection({r})"), Ty::Undefined),
            (_, "forEach") => {
                let f = self.arg(args, 0, span, "a function")?;
                let cb = self.callback(f, &[value, key, recv.ty.non_null()])?;
                Out::atom(
                    format!("\\SpacePress\\Js::collectionForEach({r}, {})", cb.php),
                    Ty::Undefined,
                )
            }
            (false, "keys") => iter("keys", key),
            (_, "values") => iter("values", value),
            (true, "keys") => iter("values", key),
            (_, "entries") => iter("entries", Ty::Tuple(vec![key, value])),
            _ => return err(m_span, format!("{} has no method `{m}`", recv.ty.describe())),
        })
    }

    fn abort_method(&mut self, recv: &Out, m: &str, args: &[ArrEl], span: Span, m_span: Span) -> Result<Out> {
        let r = recv.wrapped();
        Ok(match (&recv.ty.non_null(), m) {
            (Ty::AbortController, "abort") => {
                let reason = match args.first() {
                    None => "\\SpacePress\\JsUndefined::Value".to_string(),
                    Some(ArrEl::Item(x)) => {
                        let v = self.expr(x)?;
                        self.finish_value(v, x.span)?.php
                    }
                    Some(ArrEl::Spread(x)) => return err(x.span, "spread arguments aren't supported here"),
                };
                Out::atom(format!("{r}->abort({reason})"), Ty::Undefined)
            }
            (Ty::AbortSignal, "throwIfAborted") => Out::atom(format!("{r}->throwIfAborted()"), Ty::Undefined),
            (Ty::AbortSignal, "addEventListener" | "removeEventListener") => {
                let kind = self.arg(args, 0, span, "an event type")?;
                if !matches!(&kind.kind, ExprKind::Str(t) if t == "abort") {
                    return err_help(kind.span, "AbortSignal only dispatches \"abort\"", "pass \"abort\"");
                }
                let f = self.arg(args, 1, span, "a listener")?;
                let cb = self.callback(f, &[Ty::Unknown])?;
                let options = match args.get(2) {
                    None => "\\SpacePress\\JsUndefined::Value".to_string(),
                    Some(ArrEl::Item(x)) => {
                        let v = self.expr(x)?;
                        self.finish_value(v, x.span)?.php
                    }
                    Some(ArrEl::Spread(x)) => return err(x.span, "spread arguments aren't supported here"),
                };
                Out::atom(format!("{r}->{m}('abort', {}, {options})", cb.php), Ty::Undefined)
            }
            _ => return err(m_span, format!("{} has no method `{m}`", recv.ty.describe())),
        })
    }

    /// `new URL(url, base?)` and `new URLSearchParams(init?)` in typed code.
    fn typed_url(&mut self, url: bool, args: &[ArrEl], span: Span) -> Result<Out> {
        let mut argv = Vec::new();
        for (i, a) in args.iter().enumerate() {
            let ArrEl::Item(x) = a else {
                return err(span, "spread arguments aren't supported here");
            };
            let v = self.expr(x)?;
            let v = self.finish_value(v, x.span)?;
            let ok = if url {
                v.ty.is_str() || v.ty == Ty::Url || (i == 1 && v.ty == Ty::Undefined)
            } else {
                v.ty.is_str()
                    || v.ty == Ty::UrlParams
                    || match v.ty.non_null() {
                        Ty::Obj(fields) | Ty::ObjLiteral(fields) => fields.values().all(|(t, optional)| !optional && t.is_str()),
                        Ty::Map(t) => t.is_str(),
                        _ => false,
                    }
                    || self.iterable_element(&v.ty).is_some_and(|el| {
                        let pair = |t: &Ty| {
                            matches!(t, Ty::Tuple(ts) | Ty::ArrayLiteral(ts) if ts.len() == 2 && ts.iter().all(Ty::is_str))
                        };
                        match &el {
                            Ty::Union(parts) => parts.iter().all(pair),
                            t => pair(t),
                        }
                    })
            };
            if !ok {
                return err_help(
                    x.span,
                    format!(
                        "`new {}` doesn't take {}",
                        if url { "URL" } else { "URLSearchParams" },
                        v.ty.describe()
                    ),
                    if url {
                        "pass a string or URL"
                    } else {
                        "pass a query string, [name, value] string pairs, or a Record<string, string>"
                    },
                );
            }
            argv.push(v.php);
        }
        if url && !(1..=2).contains(&argv.len()) || !url && argv.len() > 1 {
            return err(span, "wrong number of arguments");
        }
        let class = if url { "JsUrl" } else { "JsUrlSearchParams" };
        Ok(Out::atom(
            format!("\\SpacePress\\{class}::construct({})", argv.join(", ")),
            if url { Ty::Url } else { Ty::UrlParams },
        ))
    }

    fn url_method(&mut self, recv: &Out, m: &str, args: &[ArrEl], span: Span, m_span: Span) -> Result<Out> {
        let r = recv.wrapped();
        let mut strs = Vec::new();
        for a in args {
            let ArrEl::Item(x) = a else {
                return err(span, "spread arguments aren't supported here");
            };
            if m == "forEach" {
                break;
            }
            let v = self.expr(x)?;
            let v = self.finish_value(v, x.span)?;
            if !v.ty.is_str() {
                return err_help(
                    x.span,
                    format!("`{m}` needs strings, not {}", v.ty.describe()),
                    "convert with String(...)",
                );
            }
            strs.push(v.php);
        }
        let call = |ty: Ty| Out::atom(format!("{r}->{m}({})", strs.join(", ")), ty);
        let iter = |kind: &str, el: Ty| {
            Out::atom(
                format!("(new \\SpacePress\\JsIterator({r}->{kind}Iterator(), 'URLSearchParams Iterator'))"),
                Ty::Iter(Box::new(el)),
            )
        };
        Ok(match (&recv.ty.non_null(), m) {
            (Ty::Url, "toString" | "toJSON") => call(Ty::Str),
            (Ty::UrlParams, "toString") => call(Ty::Str),
            (Ty::UrlParams, "get") => call(Ty::Str.nullable()),
            (Ty::UrlParams, "getAll") => call(Ty::Array(Box::new(Ty::Str))),
            (Ty::UrlParams, "has") => call(Ty::Bool),
            (Ty::UrlParams, "append" | "set" | "delete" | "sort") => call(Ty::Undefined),
            (Ty::UrlParams, "keys" | "values") => iter(m, Ty::Str),
            (Ty::UrlParams, "entries") => iter("entries", Ty::Tuple(vec![Ty::Str, Ty::Str])),
            (Ty::UrlParams, "forEach") => {
                let f = self.arg(args, 0, span, "a function")?;
                let cb = self.callback(f, &[Ty::Str, Ty::Str, Ty::UrlParams])?;
                Out::atom(format!("{r}->forEach({})", cb.php), Ty::Undefined)
            }
            _ => return err(m_span, format!("{} has no method `{m}`", recv.ty.describe())),
        })
    }

    /// `new Map<K, V>(entries?)` / `new Set<T>(values?)` in typed code. Type arguments come from the
    /// call or are inferred from a non-empty source; an empty `new Map()` needs them.
    fn typed_collection(&mut self, map: bool, args: &[ArrEl], type_args: &[TyAnn], span: Span) -> Result<Out> {
        let what = if map { "Map" } else { "Set" };
        if args.len() > 1 {
            return err(span, format!("`new {what}` takes at most one iterable"));
        }
        let module = self.fx().module;
        let mut declared = Vec::new();
        for a in type_args {
            declared.push(self.resolve_runtime_ann(a, module)?);
        }
        if !declared.is_empty() && declared.len() != if map { 2 } else { 1 } {
            return err(
                span,
                format!(
                    "`{what}` takes {} type argument{}",
                    if map { 2 } else { 1 },
                    if map { "s" } else { "" }
                ),
            );
        }
        let source = match args.first() {
            None => None,
            Some(ArrEl::Spread(x)) => return err(x.span, "spread arguments aren't supported here"),
            Some(ArrEl::Item(x)) => {
                let v = self.expr(x)?;
                let v = self.finish_value(v, x.span)?;
                if matches!(v.ty, Ty::Null | Ty::Undefined) {
                    None
                } else {
                    let el = self.iterable_element(&v.ty).ok_or_else(|| {
                        Diag::new(
                            x.span,
                            format!("`new {what}` needs an iterable, not {}", v.ty.describe()),
                        )
                    })?;
                    Some((v, el, x.span))
                }
            }
        };
        fn entry(el: &Ty) -> Option<(Ty, Ty)> {
            match el {
                Ty::Tuple(ts) | Ty::ArrayLiteral(ts) if ts.len() >= 2 => Some((ts[0].clone(), ts[1].clone())),
                Ty::Array(t) | Ty::NonEmptyArray(t) => Some(((**t).clone(), (**t).clone())),
                Ty::Union(parts) => {
                    let pairs: Option<Vec<_>> = parts.iter().map(entry).collect();
                    let (ks, vs): (Vec<_>, Vec<_>) = pairs?.into_iter().unzip();
                    Some((Ty::union(ks), Ty::union(vs)))
                }
                _ => None,
            }
        }
        let elem = |el: &Ty, at: Span| -> Result<(Ty, Ty)> {
            entry(el).ok_or_else(|| {
                Diag::new(
                    at,
                    format!("Map entries must be [key, value] pairs, not {}", el.describe()),
                )
            })
        };
        let ty = match (map, declared.as_slice(), &source) {
            (true, [k, v], src) => {
                if let Some((_, el, at)) = src {
                    let (ek, ev) = elem(el, *at)?;
                    if !assignable(&ek, k) || !assignable(&ev, v) {
                        return err(
                            *at,
                            format!("these entries don't fit Map<{}, {}>", k.describe(), v.describe()),
                        );
                    }
                }
                Ty::MapOf(Box::new(k.clone()), Box::new(v.clone()))
            }
            (false, [t], src) => {
                if let Some((_, el, at)) = src
                    && !assignable(el, t)
                {
                    return err(*at, format!("these values don't fit Set<{}>", t.describe()));
                }
                Ty::SetOf(Box::new(t.clone()))
            }
            (true, [], Some((_, el, at))) => {
                let (k, v) = elem(el, *at)?;
                Ty::MapOf(Box::new(widen_fresh_literals(&k)), Box::new(widen_fresh_literals(&v)))
            }
            (false, [], Some((_, el, _))) => Ty::SetOf(Box::new(widen_fresh_literals(el))),
            _ => {
                return err_help(
                    span,
                    format!("an empty `new {what}()` needs type arguments"),
                    if map {
                        "write `new Map<string, number>()`"
                    } else {
                        "write `new Set<string>()`"
                    },
                );
            }
        };
        let php = match source {
            Some((v, _, _)) => format!("\\SpacePress\\Js::new{what}({})", v.php),
            None => format!("\\SpacePress\\Js::new{what}()"),
        };
        Ok(Out::atom(php, ty))
    }

    /// The element type `for…of`, spread and `Array.from` see for a typed iterable.
    fn iterable_element(&self, t: &Ty) -> Option<Ty> {
        Some(match t {
            Ty::Array(t) | Ty::NonEmptyArray(t) => (**t).clone(),
            Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => Ty::union(ts.clone()),
            t if t.is_str() => Ty::Str,
            Ty::MapOf(k, v) => Ty::Tuple(vec![(**k).clone(), (**v).clone()]),
            Ty::SetOf(t) | Ty::Iter(t) => (**t).clone(),
            Ty::UrlParams => Ty::Tuple(vec![Ty::Str, Ty::Str]),
            _ => return None,
        })
    }

    /// The PHP value model erases undefined into null. Only literal string-search positions are
    /// accepted: runtime positions can hide that distinction through assertions, aliases or calls.
    fn position_args(&mut self, args: &[ArrEl], position: usize, m: &str) -> Result<Vec<Out>> {
        let mut argv = self.plain_args(args)?;
        let Some(ArrEl::Item(p)) = args.get(position) else {
            return Ok(argv);
        };
        let mut e: &Expr = p;
        while let ExprKind::As(x, _) | ExprKind::NonNull(x) = &e.kind {
            e = x;
        }
        match &e.kind {
            ExprKind::Undefined => argv.truncate(position),
            ExprKind::Null => argv[position] = Out::atom("0", Ty::Num),
            _ if literal_position(e) => {}
            _ => {
                return err_help(
                    p.span,
                    format!("`{m}()`'s position must be a literal number, null or undefined"),
                    "use a literal position (for example `0` or `-1`), or leave the argument out",
                );
            }
        }
        Ok(argv)
    }

    fn plain_args(&mut self, args: &[ArrEl]) -> Result<Vec<Out>> {
        let mut out = Vec::new();
        for a in args {
            match a {
                ArrEl::Item(x) => {
                    let v = self.expr(x)?;
                    out.push(self.finish_value(v, x.span)?);
                }
                ArrEl::Spread(x) => return err(x.span, "spread arguments aren't supported in this call"),
            }
        }
        Ok(out)
    }

    fn arg<'e>(&self, args: &'e [ArrEl], i: usize, span: Span, what: &str) -> Result<&'e Expr> {
        match args.get(i) {
            Some(ArrEl::Item(x)) => Ok(x),
            Some(ArrEl::Spread(x)) => err(x.span, "spread arguments aren't supported in this call"),
            None => err(span, format!("missing {what}")),
        }
    }

    /// Numeric updates broaden read/return inference, while authored parameter
    /// and assignment constraints still govern which values can be supplied.
    fn argument_constraint(&mut self, e: &Expr) -> Option<Ty> {
        match &e.kind {
            ExprKind::Ident(name) => match self.resolve(name, e.span).ok()? {
                Resolved::Local(local) => Some(local.constraint),
                _ => None,
            },
            ExprKind::Member {
                obj, prop, optional, ..
            } => {
                let receiver = self.argument_constraint(obj)?;
                let missing = *optional && receiver.is_nullable();
                let shape = receiver.non_null();
                shape.field(prop).map(|(ty, optional)| {
                    if optional || missing || matches!(shape, Ty::Map(_)) {
                        Ty::union([ty, Ty::Undefined])
                    } else {
                        ty
                    }
                })
            }
            ExprKind::Index { obj, index, optional } => {
                let receiver = self.argument_constraint(obj)?;
                let missing = *optional && receiver.is_nullable();
                match receiver.non_null() {
                    Ty::Array(ty) | Ty::NonEmptyArray(ty) | Ty::Map(ty) => Some(Ty::union([*ty, Ty::Undefined])),
                    Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => match &index.kind {
                        ExprKind::Num(n) if *n >= 0.0 && n.fract() == 0.0 => Some(Ty::union([
                            ts.get(*n as usize).cloned().unwrap_or(Ty::Undefined),
                            Ty::Undefined,
                        ])),
                        _ => Some(Ty::union(ts.into_iter().chain([Ty::Undefined]))),
                    },
                    Ty::Obj(fields) | Ty::ObjLiteral(fields) => match &index.kind {
                        ExprKind::Str(key) => fields.get(key).map(|(t, optional)| {
                            if *optional || missing {
                                Ty::union([t.clone(), Ty::Undefined])
                            } else {
                                t.clone()
                            }
                        }),
                        _ => None,
                    },
                    _ => None,
                }
            }
            ExprKind::NonNull(e) => self.argument_constraint(e).map(|ty| ty.non_null()),
            _ => None,
        }
    }

    /// `Object.prototype`, read from the global `Object` (not a local binding of that name).
    fn is_object_prototype(&mut self, e: &Expr) -> bool {
        let ExprKind::Member { obj, prop, .. } = &e.kind else {
            return false;
        };
        let ExprKind::Ident(name) = &obj.kind else {
            return false;
        };
        prop == "prototype"
            && name == "Object"
            && matches!(self.resolve(name, obj.span), Ok(Resolved::Global("Object")))
    }

    /// `f?.(args)` and `o.m?.(args)` in imported JavaScript: the callee is read once (with its
    /// receiver bound for a member), and when it is null or undefined the call is skipped, its
    /// arguments are not evaluated, and the value is undefined. Typed code keeps the refusal.
    fn optional_call(&mut self, callee: &Expr, args: &[ArrEl], span: Span) -> Result<Out> {
        if !self.javascript_module(self.fx.as_ref().expect("fn").module) {
            return err_help(
                span,
                "optional calls (`f?.()`) aren't supported in TypeScript code yet",
                "check the function first: `if (f) f(...)`",
            );
        }
        // SpacePress always provides this Error static, and global Error properties are read-only.
        if let ExprKind::Member { obj, prop, .. } = &callee.kind
            && prop == "captureStackTrace"
            && let ExprKind::Ident(name) = &obj.kind
            && matches!(self.resolve(name, obj.span)?, Resolved::Global("Error"))
        {
            return self.static_call("Error", prop, args, &[], span);
        }
        let f = self.tmp_var();
        let read = match &callee.kind {
            ExprKind::Member {
                obj, prop, optional, ..
            } if !prop.starts_with('#') && !matches!(&obj.kind, ExprKind::Ident(n) if n == "super") => {
                let recv = self.expr(obj)?;
                let recv = self.finish_value(recv, obj.span)?;
                let name = php_str(prop);
                if *optional {
                    let r = self.tmp_var();
                    format!(
                        "(\\SpacePress\\Js::isNullish({r} = {}) ? null : \\SpacePress\\Js::optionalMethod({r}, {name}))",
                        recv.php
                    )
                } else {
                    format!("\\SpacePress\\Js::optionalMethod({}, {name})", recv.php)
                }
            }
            ExprKind::Index { obj, index, optional } => {
                let recv = self.expr(obj)?;
                let recv = self.finish_value(recv, obj.span)?;
                let r = self.tmp_var();
                let key = self.expr(index)?;
                let key = self.finish_value(key, index.span)?;
                if *optional {
                    format!(
                        "(\\SpacePress\\Js::isNullish({r} = {}) ? null : \\SpacePress\\Js::optionalMethod({r}, {}))",
                        recv.php, key.php
                    )
                } else {
                    format!("\\SpacePress\\Js::optionalMethod({}, {})", recv.php, key.php)
                }
            }
            _ => {
                let v = self.expr(callee)?;
                let v = self.finish_value(v, callee.span)?;
                let t = self.tmp_var();
                format!("(\\SpacePress\\Js::isNullish({t} = {}) ? null : {t})", v.php)
            }
        };
        let argv = self.javascript_args(args)?;
        Ok(Out::atom(
            format!(
                "(({f} = {read}) === null ? \\SpacePress\\JsUndefined::Value : \\SpacePress\\Js::dynamicCall({f}, {argv}))"
            ),
            Ty::Dynamic,
        ))
    }

    /// A freshly constructed Date used by a built-in projection never exposes its object identity.
    /// The ISO string is ASCII, so a constant slice of its first ten code units is also a byte slice.
    fn fresh_date_call(&mut self, receiver: &Expr, method: &str, args: &[ArrEl], span: Span) -> Result<Option<Out>> {
        let prefix = method == "slice";
        let (receiver, method, args, method_span) = if prefix {
            let [ArrEl::Item(start), ArrEl::Item(end)] = args else {
                return Ok(None);
            };
            if !matches!(start.kind, ExprKind::Num(0.0)) || !matches!(end.kind, ExprKind::Num(10.0)) {
                return Ok(None);
            }
            let ExprKind::Call {
                callee,
                args,
                optional: false,
                ..
            } = &receiver.kind
            else {
                return Ok(None);
            };
            let ExprKind::Member {
                obj,
                prop,
                optional: false,
                ..
            } = &callee.kind
            else {
                return Ok(None);
            };
            if prop != "toISOString" {
                return Ok(None);
            }
            (obj.as_ref(), prop.as_str(), args.as_slice(), receiver.span)
        } else {
            (receiver, method, args, span)
        };
        let ExprKind::New {
            callee,
            args: ctor_args,
            ..
        } = &receiver.kind
        else {
            return Ok(None);
        };
        if !matches!(method, "getTime" | "valueOf" | "toJSON" | "toISOString")
            || !matches!(&callee.kind, ExprKind::Ident(name) if name == "Date")
            || self.javascript_module(self.fx.as_ref().expect("fn").module)
            || !matches!(self.resolve("Date", callee.span)?, Resolved::Global("Date"))
        {
            return Ok(None);
        }
        self.builtin_args("constructor", "Date", ctor_args, receiver.span)?;
        let ms = self.date_milliseconds(ctor_args, receiver.span)?;
        self.builtin_args("date", method, args, method_span)?;
        let result = date_projection(&ms, method, method_span)?;
        Ok(Some(if prefix {
            Out::atom(format!("\\substr({}, 0, 10)", result.php), Ty::Str)
        } else {
            result
        }))
    }

    fn call(&mut self, callee: &Expr, args: &[ArrEl], optional: bool, type_args: &[TyAnn], span: Span) -> Result<Out> {
        if let ExprKind::Member {
            obj,
            prop,
            optional: false,
            ..
        } = &callee.kind
            && prop == "supportedLocalesOf"
            && let ExprKind::Member {
                obj: ns_expr,
                prop: kind_name,
                optional: false,
                ..
            } = &obj.kind
            && let ExprKind::Ident(ns) = &ns_expr.kind
            && ns == "Intl"
            && matches!(self.resolve("Intl", ns_expr.span)?, Resolved::Global("Intl"))
            && matches!(
                kind_name.as_str(),
                "DateTimeFormat" | "NumberFormat" | "Collator" | "PluralRules"
            )
        {
            let argv = self.plain_args(args)?;
            let locales = argv
                .first()
                .map(|a| a.php.as_str())
                .unwrap_or("\\SpacePress\\JsUndefined::Value");
            let options = argv
                .get(1)
                .map(|a| a.php.as_str())
                .unwrap_or("\\SpacePress\\JsUndefined::Value");
            return Ok(Out::atom(
                format!(
                    "\\SpacePress\\JsIntl::supported_locales_of({}, {locales}, {options})",
                    php_str(kind_name)
                ),
                Ty::Array(Box::new(Ty::Str)),
            ));
        }
        if let ExprKind::Member { obj, prop, .. } = &callee.kind
            && prop == "call"
            && let ExprKind::Member {
                obj: prototype, prop, ..
            } = &obj.kind
            && prop == "toString"
            && (matches!(&prototype.kind, ExprKind::Object(props) if props.is_empty())
                || self.is_object_prototype(prototype))
        {
            self.arg(args, 0, span, "a receiver")?;
            let argv = self.plain_args(args)?;
            let values = argv
                .iter()
                .map(|value| value.php.clone())
                .collect::<Vec<_>>()
                .join(", ");
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::dynamicObjectTag([{values}][0])"),
                Ty::Str,
            ));
        }
        if let ExprKind::Ident(name) = &callee.kind
            && let Some(out) = self.class_internal_call(name, args, span)?
        {
            return Ok(out);
        }
        if optional {
            return self.optional_call(callee, args, span);
        }
        if let Some(out) = self.host_call(callee, args, span)? {
            return Ok(out);
        }
        if let Some(out) = self.jobs_call(callee, args, span)? {
            return Ok(out);
        }
        if let Some(out) = self.connectors_path_call(callee, args, span)? {
            return Ok(out);
        }
        if let Some(name) = self.app_builtin(callee)? {
            return self.app_call(name, args, span);
        }
        // `once(key, fn)` destructured from job/cron `ctx`: `const { once } = ctx; await once(...)`.
        if let ExprKind::Ident(n) = &callee.kind
            && matches!(self.resolve(n, callee.span), Ok(Resolved::Local(l)) if l.ty == Ty::Once)
        {
            return self.once_call(args, span);
        }
        match &callee.kind {
            ExprKind::Member {
                obj,
                prop,
                optional: opt,
                prop_span,
            } => {
                if matches!(&obj.kind, ExprKind::Ident(n) if n == "super") {
                    return self.super_method(prop, args, span);
                }
                if prop.starts_with('#') {
                    return self.private_call(obj, prop, *opt, *prop_span, args, span);
                }
                // Static functions on globals: Math.max, Object.keys, ...
                if let ExprKind::Ident(n) = &obj.kind
                    && let Ok(Resolved::Global(g)) = self.resolve(n, obj.span)
                {
                    return self.static_call(g, prop, args, type_args, span);
                }
                // `ns.f(x)` on a build-time namespace calls the resolved function directly, unless
                // the function reads `this`: then the namespace is its receiver, as in JavaScript.
                if let Some((path, value, binding)) = self.static_member(obj, prop, *prop_span)? {
                    if matches!(&value, Value::Closure(c) if receives_this(&c.func)) {
                        if let Some((_, Value::Object(o), _)) = self.static_receiver(obj)? {
                            self.home_receiver = Some(Rc::as_ptr(&o) as usize);
                        }
                        let f = self.captured_use(&path, value, &binding, callee.span, true, true)?;
                        // The namespace exists only at build time; the receiver is a run-time copy of
                        // it, built once per request, holding its data and its functions' values.
                        let recv = self.receiver_object(obj)?;
                        let argv = self.javascript_args(args)?;
                        let ret = match &f.ty {
                            Ty::Fn(_, ret) => match &**ret {
                                Ty::Predicate(..) => Ty::Bool,
                                ret => ret.clone(),
                            },
                            _ => Ty::Dynamic,
                        };
                        return Ok(Out::atom(
                            format!("\\SpacePress\\Js::callWithReceiver({}, {}, {argv})", f.php, recv),
                            ret,
                        ));
                    }
                    let f = self.captured_use(&path, value, &binding, callee.span, true, true)?;
                    return self.call_value(f, args, span, callee.span);
                }
                if !opt && let Some(value) = self.fresh_date_call(obj, prop, args, span)? {
                    return Ok(value);
                }
                let recv = self.expr(obj)?;
                self.method_call(recv, obj, prop, *opt, *prop_span, args, span)
            }
            ExprKind::Index {
                obj,
                index,
                optional: opt,
            } => {
                let recv = self.expr(obj)?;
                if recv.ty == Ty::Dynamic || self.javascript_module(self.fx.as_ref().expect("fn").module) {
                    let recv = self.finish_value(recv, obj.span)?;
                    let key = self.expr(index)?;
                    let argv = self.javascript_args(args)?;
                    let receiver = if *opt { self.tmp_var() } else { recv.php.clone() };
                    let call = format!(
                        "(\\SpacePress\\Js::dynamicMethod({receiver}, {}))(...({argv})->a)",
                        key.php
                    );
                    return Ok(Out::atom(
                        if *opt {
                            format!(
                                "(\\SpacePress\\Js::isNullish({receiver} = {}) ? \\SpacePress\\JsUndefined::Value : {call})",
                                recv.php
                            )
                        } else {
                            call
                        },
                        Ty::Dynamic,
                    ));
                }
                let mut f = self.expr(callee)?;
                let key = self.expr(index)?;
                let receiver = if *opt && recv.ty.is_nullable() {
                    self.tmp_var()
                } else {
                    recv.php.clone()
                };
                // Retain the indexed callee's type checks, but bind its receiver before
                // evaluating arguments, just as for a direct data-property call.
                f.php = format!("\\SpacePress\\Js::dataMethod({receiver}, {})", key.php);
                f.helper = None;
                let mut out = self.call_value(f, args, span, callee.span)?;
                if *opt && recv.ty.is_nullable() {
                    out.php = format!(
                        "(\\SpacePress\\Js::isNullish({receiver} = {}) ? \\SpacePress\\JsUndefined::Value : {})",
                        recv.php, out.php
                    );
                }
                Ok(out)
            }
            ExprKind::Ident(n) => {
                let f = match self.resolve(n, callee.span)? {
                    Resolved::Global(g) => return self.global_call(g, args, span),
                    Resolved::Value(v @ Value::Closure(_), b) => {
                        self.captured_use(n, v, &b, callee.span, true, false)?
                    }
                    _ => self.ident(n, callee.span)?,
                };
                self.call_value(f, args, span, callee.span)
            }
            _ => {
                let f = self.expr(callee)?;
                self.call_value(f, args, span, callee.span)
            }
        }
    }

    // ---- jobs (§6.1, lane D) ------------------------------------------------------

    /// `once(key, fn)`, `jobName.enqueue(input, opts?)` and `env("NAME")`; None for any other call.
    fn jobs_call(&mut self, callee: &Expr, args: &[ArrEl], span: Span) -> Result<Option<Out>> {
        let builtin = |this: &mut Self, e: &Expr| -> Result<Option<Builtin>> {
            let ExprKind::Ident(n) = &e.kind else { return Ok(None) };
            Ok(match this.resolve(n, e.span)? {
                Resolved::Value(
                    Value::Builtin(
                        b @ (Builtin::Once
                        | Builtin::Env
                        | Builtin::ParseCsv
                        | Builtin::ParseMinorUnits
                        | Builtin::FormatMinorUnits
                        | Builtin::Mail
                        | Builtin::Connectors
                        | Builtin::Abilities
                        | Builtin::WpFunction(_)),
                    ),
                    _,
                ) => Some(b),
                _ => None,
            })
        };
        match &callee.kind {
            ExprKind::Ident(_) => match builtin(self, callee)? {
                Some(Builtin::ParseCsv) => self
                    .native_input_call(
                        "\\SpacePress\\Csv::parse",
                        vec![Ty::Str, Ty::Str],
                        Ty::Array(Box::new(Ty::Array(Box::new(Ty::Str)))),
                        args, span,
                    )
                    .map(Some),
                Some(Builtin::ParseMinorUnits) => self
                    .native_input_call("\\SpacePress\\Money::parse_minor_units", vec![Ty::Str, types::money_format()], Ty::Num, args, span)
                    .map(Some),
                Some(Builtin::FormatMinorUnits) => self
                    .native_input_call("\\SpacePress\\Money::format_minor_units", vec![Ty::Num, types::money_format()], Ty::Str, args, span)
                    .map(Some),
                Some(Builtin::Once) => self.once_call(args, span).map(Some),
                Some(Builtin::WpFunction(name)) => self.wp_function_call(&name, args, span).map(Some),
                Some(Builtin::Env) => err_help(
                    callee.span,
                    "env() is a config reference for webhooks, signatures and upload credentials",
                    "read runtime variables in handlers with `process.env.NAME`",
                ),
                _ => Ok(None),
            },
            ExprKind::Member { obj, prop, .. }
                if matches!(&obj.kind, ExprKind::Ident(n) if n != "super")
                    && builtin(self, obj).ok().flatten() == Some(Builtin::Mail) =>
            {
                self.mail_call(prop, args, span).map(Some)
            }
            ExprKind::Member { obj, prop, .. }
                if matches!(&obj.kind, ExprKind::Ident(n) if n != "super")
                    && builtin(self, obj).ok().flatten() == Some(Builtin::Connectors) =>
            {
                self.connectors_call(prop, args, span).map(Some)
            }
            ExprKind::Member { obj, prop, .. }
                if matches!(&obj.kind, ExprKind::Ident(n) if n != "super")
                    && builtin(self, obj).ok().flatten() == Some(Builtin::Abilities) =>
            {
                self.abilities_call(prop, args, span).map(Some)
            }
            ExprKind::Member { obj, prop, .. } if prop == "enqueue" => match &obj.kind {
                // `notifyLowStock.enqueue(...)` on the job's own export.
                ExprKind::Ident(n) => match self.resolve(n, obj.span).map_err(|d| {
                    if d.help.is_none() {
                        d.help(format!(
                            "a job is queued through its export: `export const {n} = job({{ ... }}, async (input) => ...)`, imported where it's queued"
                        ))
                    } else {
                        d
                    }
                })? {
                    Resolved::Value(Value::Job(j), _) => {
                        let Some(job) = self.job_values.get(&(Rc::as_ptr(&j) as usize)).cloned() else {
                            return err_help(
                                obj.span,
                                format!("`{n}` is a job that isn't registered"),
                                format!("export it: `export const {n} = job(...)`"),
                            );
                        };
                        self.enqueue_call(&job, obj.span, args, span).map(Some)
                    }
                    _ => Ok(None),
                },
                _ => Ok(None),
            },
            _ => Ok(None),
        }
    }

    fn native_input_call(&mut self, target: &str, params: Vec<Ty>, ret: Ty, args: &[ArrEl], span: Span) -> Result<Out> {
        let mut function = Out::atom(format!("{target}(...)"), Ty::Fn(params, Box::new(ret)));
        function.helper = Some(format!("{target}("));
        self.call_value(function, args, span, span)
    }

    fn mail_call(&mut self, name: &str, args: &[ArrEl], span: Span) -> Result<Out> {
        if name == "render" {
            return self.mail_render(args, span);
        }
        if name != "send" {
            return err_help(
                span,
                format!("`mail` has no function `{name}`"),
                "use `mail.send(message)` or `mail.render(Template, props)`",
            );
        }
        if self.fx().db_mode.is_restricted() {
            return err_help(
                span,
                "access rules can't send mail",
                "move it into a hook, action, route or job",
            );
        }
        if args.len() != 1 {
            return err_help(
                span,
                "mail.send() takes one message",
                "write mail.send({ to, subject, text })",
            );
        }
        let e = self.arg(args, 0, span, "a message")?;
        let v = self.expr(e)?;
        let v = self.finish_value(v, e.span)?;
        let address = |t: &Ty| {
            t.is_str() && !t.is_nullable()
                || matches!(t, Ty::Obj(f) | Ty::ObjLiteral(f) if f.keys().all(|k| k == "email" || k == "name")
                    && f.get("email").is_some_and(|(t, o)| !o && t.is_str() && !t.is_nullable()))
        };
        let list = |t: &Ty| {
            address(t)
                || matches!(t, Ty::Array(x) | Ty::NonEmptyArray(x) if address(x))
                || matches!(t, Ty::ArrayLiteral(xs) | Ty::Tuple(xs) if xs.iter().all(address))
        };
        let optional = |t: &Ty, ok: &dyn Fn(&Ty) -> bool| t.all(|t| matches!(t, Ty::Null | Ty::Undefined) || ok(t));
        let ok = match &v.ty {
            Ty::Obj(f) | Ty::ObjLiteral(f) => {
                f.keys().all(|k| {
                    [
                        "from", "to", "subject", "text", "html", "cc", "bcc", "replyTo", "headers",
                    ]
                    .contains(&k.as_str())
                }) && f.get("to").is_some_and(|(t, o)| !o && list(t))
                    && f.get("subject")
                        .is_some_and(|(t, o)| !o && t.is_str() && !t.is_nullable())
                    && (f.contains_key("text") || f.contains_key("html"))
                    && f.iter().all(|(k, (t, _))| match k.as_str() {
                        "to" | "subject" => true,
                        "text" | "html" => optional(t, &|t| t.is_str()),
                        "from" | "replyTo" => optional(t, &address),
                        "cc" | "bcc" => optional(t, &list),
                        "headers" => optional(t, &|t| matches!(t, Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_))),
                        _ => false,
                    })
            }
            _ => false,
        };
        if !ok {
            return err_help(
                e.span,
                format!(
                    "mail.send() needs {{ to, subject, text or html }}, not {}",
                    v.ty.describe()
                ),
                "addresses are strings or { email, name? }; to/cc/bcc may be lists",
            );
        }
        self.uses("mail", "send", span);
        self.writes(span, "sends an email");
        Ok(self.settled_promise(
            format!("\\SpacePress\\Mail::send({})", v.php),
            types::obj_pub(&[("id", Ty::Str)]),
        ))
    }

    /// `connectors.call(role, tool, args?)` from "spacepress" / "spacepress" invokes a host connector
    /// now; `connectors.enqueue(role, tool, args?, { delay?, key? })` queues the call in the caller's
    /// transaction as the built-in `spacepress.connector` job, which runs after commit.
    fn connectors_call(&mut self, name: &str, args: &[ArrEl], span: Span) -> Result<Out> {
        let queued = match name {
            "call" => false,
            "enqueue" => true,
            _ => {
                return err_help(
                    span,
                    format!("`connectors` has no function `{name}`"),
                    "use `connectors.call(role, tool, args?)`, `connectors.enqueue(role, tool, args?, { key?, delay? })`, or name the tool: `connectors.slack.post_message(args?)`",
                );
            }
        };
        self.connectors_allowed(span)?;
        let max = if queued { 4 } else { 3 };
        if args.len() < 2 || args.len() > max {
            return err_help(
                span,
                format!(
                    "connectors.{name}() takes a connector role, a tool name, {}",
                    if queued {
                        "optional args and optional options"
                    } else {
                        "and optional args"
                    }
                ),
                if queued {
                    "write connectors.enqueue(\"slack\", \"post_message\", { channel, text }, { key: \"order-42\" })"
                } else {
                    "write connectors.call(\"slack\", \"post_message\", { channel, text })"
                },
            );
        }
        let label = format!("connectors.{name}()");
        let role_expr = self.arg(args, 0, span, "a connector role")?;
        let role = self.expr(role_expr)?;
        let role = self.finish_value(role, role_expr.span)?;
        if !role.ty.is_str() || role.ty.is_nullable() {
            return err_help(
                role_expr.span,
                format!("{label} role must be a string, not {}", role.ty.describe()),
                "pass the connector role name as a string, e.g. \"slack\"",
            );
        }
        let tool_expr = self.arg(args, 1, span, "a connector tool name")?;
        let tool = self.expr(tool_expr)?;
        let tool = self.finish_value(tool, tool_expr.span)?;
        if !tool.ty.is_str() || tool.ty.is_nullable() {
            return err_help(
                tool_expr.span,
                format!("{label} tool must be a string, not {}", tool.ty.describe()),
                "pass the connector tool name as a string",
            );
        }
        let cap = match (&role_expr.kind, &tool_expr.kind) {
            (ExprKind::Str(r), ExprKind::Str(t)) => format!("{r}:{t}"),
            (ExprKind::Str(r), _) => format!("{r}:*"),
            _ => "*".to_string(),
        };
        self.connector_request(queued, &label, &role.php, &tool.php, cap, &args[2..], false, span)
    }

    /// `connectors.crm.deals.list(args?)` and `connectors.crm.deals.list.enqueue(args?, opts?)`: the
    /// first segment after `connectors` is the role and the rest, joined with dots, is the tool. They
    /// compile to the same `SpacePress\Connectors::call` / `::enqueue` as the explicit form. None when
    /// the callee isn't such a path.
    fn connectors_path_call(&mut self, callee: &Expr, args: &[ArrEl], span: Span) -> Result<Option<Out>> {
        let Some(mut path) = self.connectors_path(callee) else {
            return Ok(None);
        };
        // `connectors.call(...)`, `connectors.enqueue(...)` and unknown one-word functions keep the
        // explicit form's own checks.
        if path.len() < 2 {
            return Ok(None);
        }
        let written = format!("connectors.{}()", path.join("."));
        if matches!(path[0], "call" | "enqueue") {
            return err_help(
                span,
                format!("`{written}` names no connector tool"),
                "name the role, then the tool: `connectors.slack.post_message(args?)`, or write `connectors.call(role, tool, args?)`",
            );
        }
        let queued = path.last() == Some(&"enqueue");
        if queued {
            path.pop();
            if path.len() < 2 {
                return err_help(
                    span,
                    format!("`{written}` names no connector tool to queue"),
                    format!(
                        "name the tool before `.enqueue`: `connectors.{}.post_message.enqueue(args?, opts?)`",
                        path[0]
                    ),
                );
            }
        }
        self.connectors_allowed(span)?;
        let max = if queued { 2 } else { 1 };
        if args.len() > max {
            return err_help(
                span,
                format!(
                    "{written} takes {}",
                    if queued {
                        "optional args and optional options"
                    } else {
                        "optional args"
                    }
                ),
                if queued {
                    "write connectors.slack.post_message.enqueue({ channel, text }, { key: \"order-42\" })"
                } else {
                    "write connectors.slack.post_message({ channel, text })"
                },
            );
        }
        let (role, tool) = (path[0], path[1..].join("."));
        let cap = format!("{role}:{tool}");
        self.connector_request(queued, &written, &php_str(role), &php_str(&tool), cap, args, true, span)
            .map(Some)
    }

    /// The member names after a `Connectors` value in `callee` (`ctx.connectors.crm.deals.list` →
    /// `["crm", "deals", "list"]`), found from the local's declared type without compiling anything.
    fn connectors_path<'e>(&self, callee: &'e Expr) -> Option<Vec<&'e str>> {
        let mut props = Vec::new();
        let mut e = callee;
        let root = loop {
            match &e.kind {
                ExprKind::Member {
                    obj,
                    prop,
                    optional: false,
                    ..
                } if !prop.starts_with('#') => {
                    props.push(prop.as_str());
                    e = obj;
                }
                ExprKind::Ident(n) => break self.scope_local(n)?,
                _ => return None,
            }
        };
        let mut ty = root.ty.clone();
        while ty != Ty::Connectors {
            let prop = props.pop()?;
            ty = match ty {
                Ty::Obj(fields) | Ty::ObjLiteral(fields) => fields.get(prop)?.0.clone(),
                _ => return None,
            };
        }
        props.reverse();
        Some(props)
    }

    fn connectors_allowed(&mut self, span: Span) -> Result<()> {
        if self.fx().db_mode.is_restricted() {
            return err_help(
                span,
                "access rules can't call connectors",
                "move the call into a hook, action, route or job",
            );
        }
        Ok(())
    }

    /// The connector call itself, once role and tool are PHP strings: `rest` is `[args?, opts?]`.
    /// `object_args` refuses arguments that can only be a non-object (the runtime refuses them too).
    #[allow(clippy::too_many_arguments)]
    fn connector_request(
        &mut self,
        queued: bool,
        written: &str,
        role: &str,
        tool: &str,
        cap: String,
        rest: &[ArrEl],
        object_args: bool,
        span: Span,
    ) -> Result<Out> {
        let args_php = match rest.first() {
            None => "null".to_string(),
            Some(_) => {
                let e = self.arg(rest, 0, span, "connector arguments")?;
                let v = self.expr(e)?;
                let v = self.finish_value(v, e.span)?;
                let not_object = |t: &Ty| {
                    t.is_num()
                        || t.is_str()
                        || matches!(
                            t,
                            Ty::Bool
                                | Ty::BoolLit(_)
                                | Ty::FreshBoolLit(_)
                                | Ty::BigInt
                                | Ty::Array(_)
                                | Ty::NonEmptyArray(_)
                                | Ty::Tuple(_)
                                | Ty::ArrayLiteral(_)
                        )
                };
                if object_args && !v.ty.all(|t| !not_object(t)) {
                    return err_help(
                        e.span,
                        format!("{written} arguments must be an object, not {}", v.ty.describe()),
                        "pass the tool's arguments as an object, e.g. { channel, text }",
                    );
                }
                v.php
            }
        };
        self.uses("connectors", &cap, span);
        if !queued {
            return Ok(self.settled_promise(
                format!("\\SpacePress\\Connectors::call({role}, {tool}, {args_php})"),
                Ty::Unknown,
            ));
        }
        self.writes(span, "queues a connector call");
        let opts = match rest.get(1) {
            None => "null".to_string(),
            Some(_) => {
                let e = self.arg(rest, 1, span, "options")?;
                let v = self.expr(e)?;
                let v = self.finish_value(v, e.span)?;
                let mut fields = IndexMap::new();
                fields.insert("delay".to_string(), (Ty::Num, true));
                fields.insert("key".to_string(), (Ty::Str, true));
                let want = Ty::Obj(fields);
                if !assignable(&v.ty, &want) {
                    return err_help(
                        e.span,
                        format!(
                            "connectors.enqueue() options are {}, not {}",
                            want.describe(),
                            v.ty.describe()
                        ),
                        "use { delay: seconds, key: \"dedupe-key\" }",
                    );
                }
                v.php
            }
        };
        Ok(self.settled_promise(
            format!("\\SpacePress\\Connectors::enqueue({role}, {tool}, {args_php}, {opts})"),
            types::obj_pub(&[("id", Ty::Str)]),
        ))
    }

    /// `mail.render(Template, props)`: an `emails/` template's HTML and plain text for `mail.send()`.
    fn mail_render(&mut self, args: &[ArrEl], span: Span) -> Result<Out> {
        let help = "import the template from emails/ and write mail.render(Welcome, { name })";
        if args.len() != 2 {
            return err_help(span, "mail.render() takes a template and its props", help);
        }
        let template = self.arg(args, 0, span, "a template")?;
        let closure = match &template.kind {
            ExprKind::Ident(n) => match self.resolve(n, template.span)? {
                Resolved::Value(Value::Closure(c), _) => Some(c),
                _ => None,
            },
            _ => None,
        };
        let rendered = types::obj_pub(&[("html", Ty::Str), ("text", Ty::Str)]);
        // The template's own error already fails the build; blaming this call would hide it.
        if closure
            .as_ref()
            .is_some_and(|c| self.failed_email_templates.contains(&closure_key(c)))
        {
            let e = self.arg(args, 1, span, "props")?;
            let props = self.expr(e)?;
            self.finish_value(props, e.span)?;
            return Ok(Out::atom("null", rendered));
        }
        let Some((function, Some(Ty::Fn(params, _)))) = closure
            .map(|c| {
                let key = closure_key(&c);
                (
                    self.email_templates.get(&key).cloned(),
                    self.helper_types.get(&key).cloned(),
                )
            })
            .and_then(|(f, t)| f.map(|f| (f, t)))
        else {
            return err_help(
                template.span,
                "mail.render() renders the default export of an emails/ template",
                help,
            );
        };
        let e = self.arg(args, 1, span, "props")?;
        let props = self.expr(e)?;
        let props = self.finish_value(props, e.span)?;
        let declared = params.first().cloned().unwrap_or(Ty::Obj(IndexMap::new()));
        // The check an ordinary call makes, so `{ kind: "welcome" }` meets `kind: "welcome" | "reminder"`.
        if !assignable(&props.ty, &declared)
            && (props.ty.is_nullable() && !declared.is_nullable()
                || !self.argument_constraint(e).is_some_and(|t| assignable(&t, &declared)))
        {
            return err(
                e.span,
                format!(
                    "these props are {}, but the template expects {}",
                    props.ty.describe(),
                    declared.describe()
                ),
            );
        }
        self.uses("mail", "render", span);
        Ok(Out::atom(
            format!(
                "\\SpacePress\\Render\\Email::message({}, {})",
                php_str(&format!("\\SpacePressApp\\{function}")),
                props.php
            ),
            rendered,
        ))
    }

    /// Records one use of a WordPress feature: in `Built::wordpress_uses` for every module, and as
    /// a capability when a plugin's code makes it. This is the single place each use is noted.
    pub fn use_wordpress(&mut self, kind: WordPressKind, name: &str, span: Span) {
        match kind {
            WordPressKind::Ability => self.uses("abilities", name, span),
            WordPressKind::Hook => self.uses("wpHooks", name, span),
            WordPressKind::Function => self.uses("php", format!("{}:{name}", crate::loader::WORDPRESS_MODULE), span),
        }
        let module = self
            .ev_program()
            .modules
            .iter()
            .find(|m| m.file == span.file)
            .map(|m| m.path.display().to_string())
            .unwrap_or_default();
        self.wordpress_uses.push(WordPressUse {
            kind,
            name: name.to_string(),
            module,
            span,
        });
    }

    /// `abilities.call("vendor/name", input?)` from "php/wordpress": core's `WP_Ability::execute()`.
    fn abilities_call(&mut self, name: &str, args: &[ArrEl], span: Span) -> Result<Out> {
        if name != "call" {
            return err_help(
                span,
                format!("`abilities` has no function `{name}`"),
                "use `abilities.call(\"vendor/name\", input)`",
            );
        }
        if self.fx().db_mode.is_restricted() {
            return err_help(
                span,
                "access rules can't call abilities",
                "move the call into a hook, action, route or job",
            );
        }
        if args.is_empty() || args.len() > 2 {
            return err_help(
                span,
                "abilities.call() takes an ability name and its input",
                "write abilities.call(\"vendor/name\", { ... })",
            );
        }
        let name_expr = self.arg(args, 0, span, "an ability name")?;
        let ExprKind::Str(ability) = &name_expr.kind else {
            return err_help(
                name_expr.span,
                "abilities.call() needs the ability name as a string literal",
                "write the name in place, e.g. abilities.call(\"woocommerce/create-order\", input), so the build can type it",
            );
        };
        let Some((input_ty, output_ty)) = self.abilities.abilities.get(ability).cloned() else {
            let mut d = Diag::new(name_expr.span, format!("unknown ability `{ability}`"));
            d = match suggest(ability, self.abilities.abilities.keys().map(String::as_str)) {
                Some(s) => d.help(format!("did you mean `{s}`?")),
                None => d.help(format!(
                    "abilities outside this app come from {}; run `spacepress abilities pull --site <url>` and commit it",
                    crate::wordpress::abilities::LOCK
                )),
            };
            return Err(d);
        };
        let input = match args.get(1) {
            // No schema: core wants no input at all. An object schema gets `{}`, which core's
            // validation accepts when nothing is required.
            None if accepts_omission(&input_ty) => "null".to_string(),
            None if matches!(&input_ty, Ty::Map(_))
                || matches!(&input_ty, Ty::Obj(f) if f.values().all(|(_, o)| *o)) =>
            {
                "new \\SpacePress\\JsObject()".to_string()
            }
            None => {
                return err_help(
                    span,
                    format!("`{ability}` needs input {}", input_ty.describe()),
                    "pass the input as the second argument",
                );
            }
            Some(_) => {
                let e = self.arg(args, 1, span, "the ability input")?;
                let v = self.expr(e)?;
                let v = self.finish_value(v, e.span)?;
                // An inline literal keeps its literal type, so `{ status: "draft" }` meets an enum.
                if !assignable(&v.ty, &input_ty) {
                    return err_help(
                        e.span,
                        format!("`{ability}` takes {}, not {}", input_ty.describe(), v.ty.describe()),
                        "the input type comes from the ability's input schema",
                    );
                }
                v.php
            }
        };
        if !self.abilities.readonly.contains(ability.as_str()) {
            self.writes(name_expr.span, "calls an ability that isn't read-only");
        }
        self.route_opaque(format!("ability {ability}"));
        self.use_wordpress(WordPressKind::Ability, ability, name_expr.span);
        Ok(self.settled_promise(
            format!("\\SpacePress\\Wp\\Abilities\\Call::run({}, {input})", php_str(ability)),
            output_ty,
        ))
    }

    /// A catalog WordPress function: arguments checked against the catalog's types, called through
    /// `SpacePress\Wp\Functions::call` with the catalog's fixed arguments appended.
    fn wp_function_call(&mut self, name: &str, args: &[ArrEl], span: Span) -> Result<Out> {
        let f = crate::wordpress::function(name).expect("only catalog functions are imported");
        if matches!(name, "update_option" | "delete_option" | "wp_insert_post") {
            self.writes(span, "calls a WordPress function that writes");
        }
        if self.fx().db_mode.is_restricted() {
            return err_help(
                span,
                format!("access rules can't call `{name}`"),
                "move the call into a hook, action, route or job",
            );
        }
        if args.len() > f.params.len() {
            return err_help(
                span,
                format!("`{name}` takes {} argument(s) from TypeScript", f.params.len()),
                "SpacePress admits the arguments that map soundly; later PHP parameters keep their defaults",
            );
        }
        let mut php = Vec::new();
        for (i, (param, want)) in f.params.iter().enumerate() {
            let Some(_) = args.get(i) else {
                return err_help(
                    span,
                    format!("`{name}` needs `{param}` ({})", want.describe()),
                    format!("pass {} argument(s)", f.params.len()),
                );
            };
            let e = self.arg(args, i, span, param)?;
            let v = self.expr(e)?;
            let v = self.finish_value(v, e.span)?;
            if !assignable(&v.ty, want) {
                return err_help(
                    e.span,
                    format!(
                        "`{name}` takes `{param}` as {}, not {}",
                        want.describe(),
                        v.ty.describe()
                    ),
                    "the type comes from WordPress's own documentation of the function",
                );
            }
            if i == 0
                && let Some(access) = crate::wordpress::option_access(name)
            {
                protected_option_literal(name, access, &v.ty, e.span)?;
            }
            php.push(v.php);
        }
        php.extend(f.fixed.iter().map(php_json));
        match (name, args.first()) {
            (
                "get_option",
                Some(ArrEl::Item(Expr {
                    kind: ExprKind::Str(option),
                    ..
                })),
            ) => {
                self.route_dep(RouteDependency::Option { name: option.clone() });
            }
            ("is_user_logged_in" | "current_user_can" | "get_current_user_id", _) => {
                self.route_private();
                self.route_opaque(name);
            }
            _ => self.route_opaque(name),
        }
        self.use_wordpress(WordPressKind::Function, name, span);
        Ok(Out::atom(
            format!(
                "\\SpacePress\\Wp\\Functions::call({}, [{}])",
                php_str(name),
                php.join(", ")
            ),
            f.returns,
        ))
    }

    fn once_call(&mut self, args: &[ArrEl], span: Span) -> Result<Out> {
        if self.fx().db_mode.is_restricted() {
            return err_help(span, "access rules can't use once()", "move it into a hook or action");
        }
        self.writes(span, "records a once() result");
        if args.len() != 2 {
            return err_help(
                span,
                "once() takes a key and a function",
                "write once(key, async () => ...)",
            );
        }
        let key_expr = self.arg(args, 0, span, "a key")?;
        let key = self.expr(key_expr)?;
        let key = self.finish_value(key, key_expr.span)?;
        if !key.ty.is_str() || key.ty.is_nullable() {
            return err_help(key_expr.span, "once key must be a string", "use a stable string key");
        }
        let f = self.arg(args, 1, span, "a function")?;
        let cb = self.callback(f, &[])?;
        let Ty::Fn(_, ret) = cb.ty else {
            return err(f.span, "once() needs a function as its second argument");
        };
        let ret = match *ret {
            Ty::Promise(t) => *t,
            t => t,
        };
        Ok(self.settled_promise(
            // Receipts are shared storage: each plugin keeps its own `once` keys.
            format!(
                "\\SpacePress\\Jobs\\Receipts::once({}, {}, {})",
                php_str(
                    &self
                        .plugin
                        .as_ref()
                        .map_or("fn".to_string(), |(_, p)| format!("plugin:{p}"))
                ),
                key.php,
                cb.php
            ),
            classes::wire_type(&ret),
        ))
    }

    /// `x.enqueue(input, { delay, key })` for the job registered as `job`.
    fn enqueue_call(&mut self, job: &str, job_span: Span, args: &[ArrEl], span: Span) -> Result<Out> {
        self.uses("jobs", job, job_span);
        self.writes(job_span, "queues a job");
        let Some(spec) = self.schema.jobs.get(job) else {
            let mut d = Diag::new(job_span, format!("unknown job `{job}`"));
            if let Some(s) = suggest(job, self.schema.jobs.keys().map(String::as_str)) {
                d = d.help(format!("did you mean `{s}`?"));
            } else {
                d = d.help(format!("export it: `export const {job} = job(...)`"));
            }
            return Err(d);
        };
        if self.fx().db_mode.is_restricted() {
            return err_help(span, "access rules can't enqueue jobs", "enqueue from a hook or action");
        }
        if args.is_empty() || args.len() > 2 {
            return err_help(
                span,
                "enqueue() takes the job input and optional options",
                "write notifySubscribers.enqueue({ postId }, { delay: 60, key: \"post-42\" })",
            );
        }
        let want = match &spec.input_ty {
            Some(t) => t.clone(),
            None => types::columns_insert(&spec.input, &types::json_ty),
        };
        let input_expr = self.arg(args, 0, span, "the job input")?;
        let input = self.expr(input_expr)?;
        let input = self.finish_value(input, input_expr.span)?;
        if !assignable(&input.ty, &want) {
            if let (Ty::Obj(have) | Ty::ObjLiteral(have), Ty::Obj(need)) = (&input.ty, &want) {
                if let Some(k) = have.keys().find(|k| !need.contains_key(*k)) {
                    return Err(self.no_field(&want, k, input_expr.span));
                }
                if let Some((k, _)) = need
                    .iter()
                    .find(|(k, (_, optional))| !optional && !have.contains_key(*k))
                {
                    return err(input_expr.span, format!("missing required field `{k}`"));
                }
            }
            return err(
                input_expr.span,
                format!("{} doesn't fit job `{job}` ({})", input.ty.describe(), want.describe()),
            );
        }
        let opts = match args.get(1) {
            None => "null".to_string(),
            Some(_) => {
                let e = self.arg(args, 1, span, "options")?;
                let v = self.expr(e)?;
                let v = self.finish_value(v, e.span)?;
                let mut fields = IndexMap::new();
                fields.insert("delay".to_string(), (Ty::Num, true));
                fields.insert("key".to_string(), (Ty::Str, true));
                let want = Ty::Obj(fields);
                if !assignable(&v.ty, &want) {
                    return err_help(
                        e.span,
                        format!("enqueue options are {}, not {}", want.describe(), v.ty.describe()),
                        "use { delay: seconds, key: \"dedupe-key\" }",
                    );
                }
                v.php
            }
        };
        let mut result = IndexMap::new();
        result.insert("id".to_string(), (Ty::Str, false));
        Ok(self.settled_promise(
            format!("\\SpacePress\\Seam::enqueue({}, {}, {opts})", php_str(job), input.php),
            Ty::Obj(result),
        ))
    }

    fn call_value(&mut self, f: Out, args: &[ArrEl], span: Span, callee_span: Span) -> Result<Out> {
        if f.ty == Ty::Dynamic {
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::dynamicCall({}, {argv})", f.php),
                Ty::Dynamic,
            ));
        }
        let Ty::Fn(params, ret) = f.ty.clone() else {
            return err(callee_span, format!("{} isn't a function", f.ty.describe()));
        };
        if params.iter().skip(args.len()).any(|ty| !accepts_omission(ty)) {
            return err_help(
                span,
                "missing required function arguments",
                "pass every required argument, or declare the parameter optional",
            );
        }
        let mut argv = Vec::new();
        for (i, a) in args.iter().enumerate() {
            let ArrEl::Item(x) = a else {
                return err(span, "spread arguments aren't supported in calls");
            };
            let want = callable_argument(&params, i);
            let v = match (&x.kind, &want) {
                (ExprKind::Func(_), Some(Ty::Fn(ps, _))) => self.callback(x, ps)?,
                _ => {
                    let v = self.expr(x)?;
                    self.finish_value(v, x.span)?
                }
            };
            if let Some(w) = &want
                && !assignable(&v.ty, w)
                && (v.ty.is_nullable() && !w.is_nullable()
                    || !self.argument_constraint(x).is_some_and(|t| assignable(&t, w)))
            {
                return err(
                    x.span,
                    format!(
                        "this argument is {}, but the function expects {}",
                        v.ty.describe(),
                        w.describe()
                    ),
                );
            }
            if want.is_none() {
                return err(x.span, "too many arguments");
            }
            argv.push(v.php);
        }
        let argv = argv.join(", ");
        let php = match &f.helper {
            // `helper` is the call's opening: the function name, plus a leading receiver.
            Some(open) => format!(
                "{}{argv})",
                if argv.is_empty() {
                    open.trim_end_matches(", ")
                } else {
                    open
                }
            ),
            None => format!("{}({argv})", checked_function(f).php),
        };
        Ok(Out::new(
            php,
            match *ret {
                Ty::Predicate(..) => Ty::Bool,
                ret => ret,
            },
        ))
    }

    fn builtin_args(&self, surface: &str, name: &str, args: &[ArrEl], span: Span) -> Result<()> {
        if matches!(surface, "global" | "constructor") && name == "RegExp" {
            crate::builtins::check_regex_literals(args, span)?;
        }
        if args.iter().any(|arg| matches!(arg, ArrEl::Spread(_))) {
            if matches!(surface, "string" | "number" | "array" | "date" | "regex") {
                return err_help(
                    span,
                    "spread arguments aren't supported in this call",
                    "pass the supported arguments directly",
                );
            }
            return Ok(());
        }
        let phase = if self.javascript_module(self.fx.as_ref().expect("fn").module) {
            crate::builtins::Phase::Runtime
        } else {
            crate::builtins::Phase::Emitter
        };
        crate::builtins::check(surface, name, args.len(), phase, span)
    }

    /// `typeof Symbol`, `typeof globalThis.X`: decided at compile time for globals.
    /// None when `x` is not a global name or `globalThis` member.
    fn global_type_of(&mut self, x: &Expr) -> Result<Option<&'static str>> {
        let global = |this: &mut Self, e: &Expr| match &e.kind {
            ExprKind::Ident(n) => match this.resolve(n, e.span) {
                Ok(Resolved::Global(g)) => Some(g),
                _ => None,
            },
            _ => None,
        };
        let name = match &x.kind {
            ExprKind::Member { obj, prop, .. }
                if (prop == "crypto" || crate::eval::HOST_OBJECTS.contains(&prop.as_str()))
                    && global(self, obj) == Some("globalThis") =>
            {
                return Ok(Some("object"));
            }
            ExprKind::Member { obj, prop, .. } if prop == "CryptoKey" && global(self, obj) == Some("globalThis") => {
                return Ok(Some("function"));
            }
            ExprKind::Member {
                obj, prop, prop_span, ..
            } if global(self, obj) == Some("globalThis") => match crate::eval::global_member(prop) {
                crate::eval::GlobalMember::Provided(g) => g,
                crate::eval::GlobalMember::Absent => return Ok(Some("undefined")),
                crate::eval::GlobalMember::Refused => return Err(crate::eval::refused_global_member(prop, *prop_span)),
            },
            _ => match global(self, x) {
                Some(g) => g,
                None => return Ok(None),
            },
        };
        if name == "crypto" {
            return Ok(Some("object"));
        }
        if matches!(
            name,
            "require" | "fetch" | "setTimeout" | "Promise" | "eval" | "Function"
        ) {
            return err_help(
                x.span,
                format!("typeof `{name}` depends on the host and isn't supported"),
                "use supported JavaScript values instead of host-global detection",
            );
        }
        Ok(Some(crate::eval::global_type_of(name)))
    }

    /// Symbols are values of imported JavaScript. Authored TypeScript has no symbol type yet.
    fn require_javascript_symbols(&self, span: Span) -> Result<()> {
        if self.javascript_module(self.fx.as_ref().expect("fn").module) {
            return Ok(());
        }
        err_help(
            span,
            "symbols aren't supported in TypeScript code yet",
            "use a string key, or keep the symbol in imported JavaScript",
        )
    }

    fn global_call(&mut self, g: &str, args: &[ArrEl], span: Span) -> Result<Out> {
        if BINARY_GLOBALS.contains(&g) {
            self.binary_global(g, span)?;
            return err_help(
                span,
                format!("`{g}` must be called with `new`"),
                format!("write `new {g}(...)`"),
            );
        }
        if matches!(g, "atob" | "btoa") {
            if !self.javascript_module(self.fx.as_ref().expect("fn").module) {
                return err_help(
                    span,
                    format!("`{g}` is only available in imported JavaScript so far"),
                    "call a JavaScript or npm helper that uses it",
                );
            }
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!("\\SpacePress\\JsBinary::{g}(...({argv})->a)"),
                Ty::Dynamic,
            ));
        }
        if g == "Symbol" {
            self.require_javascript_symbols(span)?;
        }
        self.builtin_args("global", g, args, span)?;
        if g == "parseInt" {
            crate::builtins::check_parse_int_literals(args, span)?;
        }
        if ERROR_CONSTRUCTORS.contains(&g) {
            return self.error_constructor(g, args);
        }
        if matches!(g, "parseInt" | "parseFloat") && self.javascript_module(self.fx.as_ref().expect("fn").module) {
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::dynamicStaticCall('Number', {}, {argv})", php_str(g)),
                Ty::Num,
            ));
        }
        if g == "RegExp" {
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::dynamicRegExpCall({argv})"),
                Ty::Dynamic,
            ));
        }
        if matches!(g, "setTimeout" | "clearTimeout") {
            return self.timer_call(g, args, span);
        }
        if g == "Symbol" {
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!("\\SpacePress\\JsSymbol::create({argv})"),
                Ty::Dynamic,
            ));
        }
        if g == "globalThis" {
            return err_help(span, "`globalThis` isn't a function", "remove the call");
        }
        let argv = self.plain_args(args)?;
        let a0 = argv.first();
        Ok(match (g, a0) {
            ("String", None) => Out::atom("''", Ty::Str),
            ("Number", None) => Out::atom("0", Ty::Num),
            ("Boolean", None) | ("isFinite", None) => Out::atom("false", Ty::Bool),
            ("isNaN", None) => Out::atom("true", Ty::Bool),
            ("String", Some(v)) if v.ty == Ty::Dynamic => {
                Out::atom(format!("\\SpacePress\\Js::stringOf({})", v.php), Ty::Str)
            }
            ("String", Some(v)) => Out::new(self.to_string_php(v, span)?, Ty::Str),
            ("structuredClone", Some(v)) => {
                Out::atom(format!("\\SpacePress\\Js::clone({})", v.php), classes::wire_type(&v.ty))
            }
            ("BigInt", Some(v)) => Out::atom(format!("\\SpacePress\\JsBigInt::of({})", v.php), Ty::BigInt),
            ("Number", Some(v)) if v.ty == Ty::BigInt => Out::atom(format!("({})->toNumber()", v.php), Ty::Num),
            ("Number", Some(v)) => {
                if v.ty.is_num() {
                    v.clone()
                } else {
                    // Number(value): ToNumeric, then a BigInt becomes its nearest double.
                    Out::atom(format!("\\SpacePress\\Js::number({})", v.php), Ty::Num)
                }
            }
            ("Boolean", Some(v)) => Out::new(self.truthy(v), Ty::Bool),
            ("encodeURI" | "encodeURIComponent", Some(v)) => {
                Out::atom(format!("\\SpacePress\\Js::{g}({})", v.php), Ty::Str).checked_str(v, span)?
            }
            ("parseInt", Some(v)) => {
                let radix = argv
                    .get(1)
                    .map(|a| format!(", \\SpacePress\\Js::toNumber({})", a.php))
                    .unwrap_or_default();
                Out::atom(format!("\\SpacePress\\Js::parseInt({}{radix})", v.php), Ty::Num).checked_str(v, span)?
            }
            ("parseFloat", Some(v)) => {
                Out::atom(format!("\\SpacePress\\Js::parseFloat({})", v.php), Ty::Num).checked_str(v, span)?
            }
            ("isNaN", Some(v)) => Out::atom(
                format!("\\is_nan((float) \\SpacePress\\Js::toNumber({}))", v.php),
                Ty::Bool,
            ),
            ("isFinite", Some(v)) => Out::atom(
                format!("\\SpacePress\\Js::isFinite(\\SpacePress\\Js::toNumber({}))", v.php),
                Ty::Bool,
            ),
            ("Buffer", _) => {
                return err_help(
                    span,
                    "`Buffer()` is deprecated in Node",
                    "use `Buffer.from(value)` or `Buffer.alloc(size)`",
                );
            }
            ("process" | "navigator" | "crypto", _) => {
                return err_help(
                    span,
                    format!("`{g}` can't be called"),
                    "use `process.env.NAME`, `crypto.randomUUID()` or \"node:crypto\"",
                );
            }
            ("Headers" | "URLSearchParams" | "Promise" | "URL" | "Response" | "FormData" | "Blob", _) => {
                return err_help(span, format!("`{g}` needs `new`"), format!("write `new {g}(...)`"));
            }
            ("eval" | "Function" | "globalThis" | "Request", _) => {
                return err_help(
                    span,
                    format!("`{g}` isn't available in SpacePress code"),
                    "use supported server capabilities in a hook or action",
                );
            }
            _ => return err(span, format!("`{g}(...)` isn't supported")),
        })
    }

    /// `setTimeout(callback, delay?, ...args)` / `clearTimeout(id)`: a `SpacePress\\Timers` entry that runs
    /// only while the request waits. The site names the call in the handler-end refusal.
    fn timer_call(&mut self, g: &str, args: &[ArrEl], span: Span) -> Result<Out> {
        if g == "clearTimeout" {
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!("\\SpacePress\\Timers::clear(({argv})->a[0] ?? \\SpacePress\\JsUndefined::Value)"),
                Ty::Undefined,
            ));
        }
        self.uses("timers", "setTimeout", span);
        let javascript = self.javascript_module(self.fx.as_ref().expect("fn").module);
        let callback = self.arg(args, 0, span, "a callback")?;
        let cb = if javascript {
            let v = self.expr(callback)?;
            format!("\\SpacePress\\Js::timerCallback({})", v.php)
        } else {
            self.callback(callback, &[])?.php
        };
        let mut rest = Vec::new();
        for a in args.iter().skip(1) {
            let ArrEl::Item(x) = a else {
                return err(span, "spread arguments aren't supported here");
            };
            let v = self.expr(x)?;
            rest.push(self.finish_value(v, x.span)?);
        }
        if !javascript {
            if let Some(d) = rest.first()
                && !d.ty.is_num()
            {
                return err_help(
                    span,
                    "setTimeout's delay must be a number",
                    "pass the delay in milliseconds",
                );
            }
            if rest.len() > 1 {
                return err_help(
                    span,
                    "extra setTimeout arguments aren't supported in typed code",
                    "capture them in the callback",
                );
            }
        }
        let delay = rest.first().map_or_else(|| "0".to_string(), |d| d.php.clone());
        let extra: Vec<String> = rest.iter().skip(1).map(|v| v.php.clone()).collect();
        let site = self.site(span);
        let set = format!(
            "\\SpacePress\\Timers::set({cb}, {delay}, [{}], {})",
            extra.join(", "),
            php_str(&site)
        );
        // Node returns a Timeout object, so typed code gets the same opaque handle: only clearTimeout uses it.
        Ok(Out::atom(
            format!("\\SpacePress\\Timers::handle({set})"),
            if javascript { Ty::Dynamic } else { Ty::Unknown },
        ))
    }

    fn site(&self, span: Span) -> String {
        crate::diag::site(span)
    }

    /// `URL.parse`/`URL.canParse` and `AbortSignal.abort`/`any`/`timeout` in typed code.
    fn typed_standard_static(&mut self, g: &str, m: &str, args: &[ArrEl], span: Span) -> Result<Out> {
        let mut argv = Vec::new();
        for a in args {
            let ArrEl::Item(x) = a else {
                return err(span, "spread arguments aren't supported here");
            };
            let v = self.expr(x)?;
            argv.push((self.finish_value(v, x.span)?, x.span));
        }
        let need = |ok: bool, at: Span, what: &str| -> Result<()> {
            if ok {
                Ok(())
            } else {
                err_help(at, format!("`{g}.{m}` needs {what}"), format!("pass {what}"))
            }
        };
        Ok(match (g, m) {
            ("URL", "parse" | "canParse") => {
                for (i, (v, at)) in argv.iter().enumerate() {
                    need(
                        v.ty.is_str() || v.ty == Ty::Url || (i == 1 && v.ty == Ty::Undefined),
                        *at,
                        "a string or URL",
                    )?;
                }
                let list: Vec<&str> = argv.iter().map(|(v, _)| v.php.as_str()).collect();
                let call = format!("\\SpacePress\\JsUrl::{}({})", m, list.join(", "));
                if m == "parse" {
                    Out::atom(call, Ty::Url.nullable())
                } else {
                    Out::atom(call, Ty::Bool)
                }
            }
            ("AbortSignal", "abort") => {
                let reason = argv
                    .first()
                    .map_or_else(|| "\\SpacePress\\JsUndefined::Value".into(), |(v, _)| v.php.clone());
                Out::atom(
                    format!("\\SpacePress\\JsAbortSignal::aborted({reason})"),
                    Ty::AbortSignal,
                )
            }
            ("AbortSignal", "timeout") => {
                let (ms, at) = &argv[0];
                need(ms.ty.is_num(), *at, "a number of milliseconds")?;
                self.uses("timers", "AbortSignal.timeout", span);
                Out::atom(
                    format!("\\SpacePress\\JsAbortSignal::timeout({})", ms.php),
                    Ty::AbortSignal,
                )
            }
            ("AbortSignal", "any") => {
                let (signals, at) = &argv[0];
                let ok = self
                    .iterable_element(&signals.ty)
                    .is_some_and(|el| el.all(|t| *t == Ty::AbortSignal));
                need(ok, *at, "an array of AbortSignals")?;
                Out::atom(
                    format!(
                        "\\SpacePress\\JsAbortSignal::any(\\SpacePress\\Js::iter({}))",
                        signals.php
                    ),
                    Ty::AbortSignal,
                )
            }
            _ => return err(span, format!("`{g}.{m}` isn't supported")),
        })
    }

    fn unwrap_promise_checked(&self, ty: &Ty, span: Span) -> Result<Ty> {
        match ty {
            Ty::Promise(inner) => self.unwrap_promise_checked(inner, span),
            Ty::Union(ts) => {
                let mut out = Vec::with_capacity(ts.len());
                for t in ts {
                    out.push(self.unwrap_promise_checked(t, span)?);
                }
                Ok(Ty::union(out))
            }
            Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_) if may_be_thenable_obj(ty) => err_help(
                span,
                "custom thenable objects aren't supported in typed Promise operations",
                "pass a real Promise or an async function",
            ),
            Ty::Instance(identity, fields)
                if may_be_thenable_obj(fields)
                    || self.class_has_then_member(identity.id)
                    || identity.ancestors.iter().any(|&a| self.class_has_then_member(a)) =>
            {
                err_help(
                    span,
                    "custom thenable objects aren't supported in typed Promise operations",
                    "pass a real Promise or an async function",
                )
            }
            other => Ok(other.clone()),
        }
    }

    fn settled_promise(&mut self, php: String, inner: Ty) -> Out {
        self.mark_uses_jobs();
        Out::atom(
            format!("\\SpacePress\\JsPromise::from({php})"),
            Ty::Promise(Box::new(inner)),
        )
    }

    fn promise_static_call(&mut self, m: &str, args: &[ArrEl], type_args: &[TyAnn], span: Span) -> Result<Out> {
        self.mark_uses_jobs();
        let module = self.fx().module;
        if self.javascript_module(module) {
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!("\\SpacePress\\JsPromise::staticCall({}, ({argv})->a)", php_str(m)),
                Ty::Dynamic,
            ));
        }
        if let Some(ArrEl::Spread(x)) = args.iter().find(|a| matches!(a, ArrEl::Spread(_))) {
            return err(x.span, "spread arguments aren't supported in this call");
        }
        match m {
            "resolve" => match args.first() {
                None => Ok(Out::atom(
                    "\\SpacePress\\JsPromise::staticCall('resolve', [])",
                    Ty::Promise(Box::new(Ty::Undefined)),
                )),
                Some(_) => {
                    let e = self.arg(args, 0, span, "a value")?;
                    let v = self.expr(e)?;
                    let v = self.finish_value(v, e.span)?;
                    let inner = self.unwrap_promise_checked(&v.ty, e.span)?;
                    Ok(Out::atom(
                        format!("\\SpacePress\\JsPromise::staticCall('resolve', [{}])", v.php),
                        Ty::Promise(Box::new(inner)),
                    ))
                }
            },
            "reject" => match args.first() {
                None => Ok(Out::atom(
                    "\\SpacePress\\JsPromise::staticCall('reject', [])",
                    Ty::Promise(Box::new(Ty::Never)),
                )),
                Some(_) => {
                    let e = self.arg(args, 0, span, "a reason")?;
                    let v = self.expr(e)?;
                    let v = self.finish_value(v, e.span)?;
                    Ok(Out::atom(
                        format!("\\SpacePress\\JsPromise::staticCall('reject', [{}])", v.php),
                        Ty::Promise(Box::new(Ty::Never)),
                    ))
                }
            },
            "withResolvers" => {
                let resolved_ty = match type_args.first() {
                    Some(ann) => {
                        let ty = self.resolve_runtime_ann(ann, module)?;
                        self.unwrap_promise_checked(&ty, span)?
                    }
                    None => Ty::Unknown,
                };
                let resolve_arg = if matches!(resolved_ty, Ty::Void | Ty::Undefined | Ty::Unknown) {
                    Ty::union([
                        resolved_ty.clone(),
                        Ty::Promise(Box::new(resolved_ty.clone())),
                        Ty::Undefined,
                    ])
                } else {
                    Ty::union([resolved_ty.clone(), Ty::Promise(Box::new(resolved_ty.clone()))])
                };
                let mut fields = IndexMap::new();
                fields.insert("promise".into(), (Ty::Promise(Box::new(resolved_ty)), false));
                fields.insert(
                    "resolve".into(),
                    (Ty::Fn(vec![resolve_arg], Box::new(Ty::Undefined)), false),
                );
                fields.insert(
                    "reject".into(),
                    (
                        Ty::Fn(vec![Ty::union([Ty::Unknown, Ty::Undefined])], Box::new(Ty::Undefined)),
                        false,
                    ),
                );
                Ok(Out::atom(
                    "\\SpacePress\\JsPromise::staticCall('withResolvers', [])",
                    Ty::Obj(fields),
                ))
            }
            "all" | "allSettled" | "race" | "any" => {
                let e = self.arg(args, 0, span, "an iterable")?;
                let v = self.expr(e)?;
                let v = self.finish_value(v, e.span)?;
                let inner = match &v.ty.non_null() {
                    Ty::Dynamic => Ty::Dynamic,
                    Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => {
                        let mut unwrapped = Vec::with_capacity(ts.len());
                        for t in ts {
                            unwrapped.push(self.unwrap_promise_checked(t, e.span)?);
                        }
                        match m {
                            "all" => Ty::Tuple(unwrapped),
                            "allSettled" => Ty::Tuple(unwrapped.into_iter().map(settled_result_ty).collect()),
                            _ => Ty::union(unwrapped),
                        }
                    }
                    other => {
                        let Some(el) = self.iterable_element(other) else {
                            return err(
                                e.span,
                                format!("Promise.{m}() needs an iterable, not {}", v.ty.describe()),
                            );
                        };
                        let unwrapped = self.unwrap_promise_checked(&el, e.span)?;
                        match m {
                            "all" => Ty::Array(Box::new(unwrapped)),
                            "allSettled" => Ty::Array(Box::new(settled_result_ty(unwrapped))),
                            _ => unwrapped,
                        }
                    }
                };
                Ok(Out::atom(
                    format!("\\SpacePress\\JsPromise::staticCall({}, [{}])", php_str(m), v.php),
                    Ty::Promise(Box::new(inner)),
                ))
            }
            _ => err(span, format!("`Promise.{m}` isn't supported")),
        }
    }

    fn promise_method(
        &mut self,
        recv: &Out,
        inner: &Ty,
        m: &str,
        args: &[ArrEl],
        span: Span,
        m_span: Span,
    ) -> Result<Out> {
        self.mark_uses_jobs();
        if let Some(ArrEl::Spread(x)) = args.iter().find(|a| matches!(a, ArrEl::Spread(_))) {
            return err(x.span, "spread arguments aren't supported in this call");
        }
        let r = recv.wrapped();
        let mut handler_arg = |index: usize, params: &[Ty]| -> Result<(String, Option<Ty>)> {
            let Some(_) = args.get(index) else {
                return Ok(("null".into(), None));
            };
            let e = self.arg(args, index, span, "a callback")?;
            if matches!(e.kind, ExprKind::Null | ExprKind::Undefined) {
                return Ok(("null".into(), None));
            }
            let cb = self.callback(e, params)?;
            let ret = match &cb.ty {
                Ty::Fn(_, ret) => self.unwrap_promise_checked(ret, e.span)?,
                _ => Ty::Unknown,
            };
            Ok((cb.php, Some(ret)))
        };
        match m {
            "then" => {
                let (on_f_php, on_f_ty) = handler_arg(0, std::slice::from_ref(inner))?;
                let (on_r_php, on_r_ty) = handler_arg(1, &[Ty::Unknown])?;
                let out_ty = match (on_f_ty, on_r_ty) {
                    (Some(a), Some(b)) => Ty::union([a, b]),
                    (Some(a), None) => a,
                    (None, Some(b)) => Ty::union([inner.clone(), b]),
                    (None, None) => inner.clone(),
                };
                Ok(Out::atom(
                    format!("({r}->call('then', [{on_f_php}, {on_r_php}]))"),
                    Ty::Promise(Box::new(out_ty)),
                ))
            }
            "catch" => {
                let (on_r_php, on_r_ty) = handler_arg(0, &[Ty::Unknown])?;
                let out_ty = match on_r_ty {
                    Some(b) => Ty::union([inner.clone(), b]),
                    None => inner.clone(),
                };
                Ok(Out::atom(
                    format!("({r}->call('catch', [{on_r_php}]))"),
                    Ty::Promise(Box::new(out_ty)),
                ))
            }
            "finally" => {
                let (on_fin_php, _) = handler_arg(0, &[])?;
                Ok(Out::atom(
                    format!("({r}->call('finally', [{on_fin_php}]))"),
                    Ty::Promise(Box::new(inner.clone())),
                ))
            }
            _ => err(m_span, format!("Promise has no method `{m}`")),
        }
    }

    fn static_call(&mut self, g: &str, m: &str, args: &[ArrEl], type_args: &[TyAnn], span: Span) -> Result<Out> {
        if matches!((g, m), ("Math", "random") | ("Date", "now") | ("crypto", _)) {
            self.route_opaque(format!("{g}.{m}"));
        }
        if BINARY_GLOBALS.contains(&g) {
            self.binary_global(g, span)?;
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!(
                    "\\SpacePress\\Js::dynamicStaticCall({}, {}, {argv})",
                    php_str(g),
                    php_str(m)
                ),
                Ty::Dynamic,
            ));
        }
        if (g, m) == ("Error", "captureStackTrace") {
            // SpacePress records no frames; the target gets Error's header-only stack.
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!(
                    "\\SpacePress\\JsClass::captureStackTrace((({argv})->a)[0] ?? \\SpacePress\\JsUndefined::Value)"
                ),
                Ty::Undefined,
            ));
        }
        if g == "globalThis" {
            return match crate::eval::global_member(m) {
                crate::eval::GlobalMember::Provided(g) => self.global_call(g, args, span),
                crate::eval::GlobalMember::Absent => err_help(
                    span,
                    format!("`globalThis.{m}` is undefined in SpacePress, so this call always throws"),
                    format!("check `typeof globalThis.{m}` first, or remove the call"),
                ),
                crate::eval::GlobalMember::Refused => Err(crate::eval::refused_global_member(m, span)),
            };
        }
        if g == "Symbol" {
            self.require_javascript_symbols(span)?;
        }
        self.builtin_args(g, m, args, span)?;
        if !self.javascript_module(self.fx.as_ref().expect("fn").module) && matches!(g, "URL" | "AbortSignal") {
            return self.typed_standard_static(g, m, args, span);
        }
        if g == "Symbol" && matches!(m, "for" | "keyFor") {
            let argv = self.javascript_args(args)?;
            let method = if m == "for" { "for" } else { "keyFor" };
            return Ok(Out::atom(
                format!("\\SpacePress\\JsSymbol::{method}(...({argv})->a)"),
                Ty::Dynamic,
            ));
        }
        if g == "Promise" {
            return self.promise_static_call(m, args, type_args, span);
        }
        if (g, m) == ("Math", "pow") {
            crate::builtins::check_power_literals(args, span)?;
        }
        if g == "BigInt" {
            let argv = self.plain_args(args)?;
            return Ok(Out::atom(
                format!(
                    "\\SpacePress\\JsBigInt::asIntN({}, {}, {})",
                    argv[0].php,
                    argv[1].php,
                    if m == "asIntN" { "true" } else { "false" }
                ),
                Ty::BigInt,
            ));
        }
        if g == "Math" && matches!(m, "log" | "exp") {
            crate::builtins::check_transcendental_literals(m, args, span)?;
        }
        if (g, m) == ("Number", "parseInt") {
            crate::builtins::check_parse_int_literals(args, span)?;
        }
        if (g, m) == ("String", "raw") {
            // String.raw reads only `raw`, so a cooked string with a lone surrogate is never read.
            let mut args = args.to_vec();
            if let Some(ArrEl::Item(Expr {
                kind: ExprKind::TemplateStrings { lone_surrogate, .. },
                ..
            })) = args.first_mut()
            {
                *lone_surrogate = None;
            }
            let argv = self.javascript_args(&args)?;
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::stringRaw(...({argv})->a)"),
                Ty::Str,
            ));
        }
        if g == "String" && matches!(m, "fromCharCode" | "fromCodePoint") {
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(format!("\\SpacePress\\Js::{m}(...({argv})->a)"), Ty::Str));
        }
        if (self.javascript_module(self.fx.as_ref().expect("fn").module)
            || args.iter().any(|a| matches!(a, ArrEl::Spread(_))))
            && matches!(
                g,
                "Math" | "Array" | "Object" | "Reflect" | "Number" | "JSON" | "URL" | "AbortSignal"
            )
        {
            if (g, m) == ("AbortSignal", "timeout") {
                self.uses("timers", "AbortSignal.timeout", span);
            }
            let argv = self.javascript_args(args)?;
            return Ok(Out::atom(
                format!(
                    "\\SpacePress\\Js::dynamicStaticCall({}, {}, {argv})",
                    php_str(g),
                    php_str(m)
                ),
                Ty::Dynamic,
            ));
        }
        if g == "Number" && matches!(m, "parseInt" | "parseFloat") {
            return self.global_call(m, args, span);
        }
        if (g, m) == ("Array", "from") {
            let src = self.arg(args, 0, span, "an argument")?;
            if let ExprKind::Object(props) = &src.kind
                && let [Prop::KV(PropKey::Static(k), len)] = props.as_slice()
                && k == "length"
            {
                let n = self.expr(len)?;
                self.need_num(&n, len.span, "`length`")?;
                let f = self.arg(args, 1, span, "a function")?;
                let cb = self.callback(f, &[Ty::Undefined, Ty::Num])?;
                let Ty::Fn(_, ret) = &cb.ty else { unreachable!() };
                let ret = (**ret).clone();
                return Ok(Out::atom(
                    format!("\\SpacePress\\Js::range({}, {})", n.php, cb.php),
                    Ty::Array(Box::new(ret)),
                ));
            }
            let v = self.expr(src)?;
            let nonempty = array_proven_nonempty(&v.ty);
            if let t @ (Ty::MapOf(..) | Ty::SetOf(_) | Ty::Iter(_) | Ty::UrlParams) = &v.ty {
                let el = self.iterable_element(t).expect("collection element");
                if let Some(ArrEl::Item(f)) = args.get(1) {
                    let cb = self.callback(f, &[el, Ty::Num])?;
                    let Ty::Fn(_, ret) = &cb.ty else { unreachable!() };
                    return Ok(Out::atom(
                        format!("\\SpacePress\\Js::iterArray({}, {})", v.php, cb.php),
                        Ty::Array(ret.clone()),
                    ));
                }
                return Ok(Out::atom(
                    format!("\\SpacePress\\Js::iterArray({})", v.php),
                    Ty::Array(Box::new(el)),
                ));
            }
            if matches!(v.ty, Ty::Dynamic | Ty::Arguments) {
                let mut element = if v.ty == Ty::Arguments {
                    Ty::Unknown
                } else {
                    Ty::Dynamic
                };
                let mut argv = vec![v.php];
                if let Some(ArrEl::Item(callback)) = args.get(1) {
                    let mapper = self.callback(callback, &[element.clone(), Ty::Num])?;
                    if let Ty::Fn(_, result) = &mapper.ty {
                        element = (**result).clone();
                    }
                    argv.push(mapper.php);
                }
                return Ok(Out::atom(
                    format!(
                        "\\SpacePress\\Js::dynamicStaticCall('Array', 'from', new \\SpacePress\\JsArray([{}]))",
                        argv.join(", ")
                    ),
                    Ty::Array(Box::new(element)),
                ));
            }
            let el = match v.ty.non_null() {
                Ty::Array(t) | Ty::NonEmptyArray(t) => *t,
                Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => Ty::union(ts),
                t if t.is_str() => Ty::Str,
                Ty::Union(parts)
                    if parts.iter().all(|part| {
                        part.is_str()
                            || matches!(
                                part,
                                Ty::Array(_) | Ty::NonEmptyArray(_) | Ty::ArrayLiteral(_) | Ty::Tuple(_)
                            )
                    }) =>
                {
                    Ty::union(parts.into_iter().map(|part| match part {
                        Ty::Array(el) | Ty::NonEmptyArray(el) => *el,
                        Ty::ArrayLiteral(items) | Ty::Tuple(items) => Ty::union(items),
                        _ => Ty::Str,
                    }))
                }
                _ => return err(src.span, "Array.from needs an array, string or `{ length: n }`"),
            };
            if let Some(ArrEl::Item(f)) = args.get(1) {
                let cb = self.callback(f, &[el.clone(), Ty::Num])?;
                let Ty::Fn(_, ret) = &cb.ty else { unreachable!() };
                return Ok(Out::atom(
                    format!("\\SpacePress\\Js::from({}, {})", v.php, cb.php),
                    Ty::Array(ret.clone()),
                ));
            }
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::from({})", v.php),
                if nonempty {
                    Ty::NonEmptyArray(Box::new(el))
                } else {
                    Ty::Array(Box::new(el))
                },
            ));
        }
        let argv = self.plain_args(args)?;
        if argv.iter().any(|v| matches!(v.ty, Ty::Dynamic | Ty::Arguments))
            && matches!(g, "Math" | "Array" | "Object" | "Number" | "JSON")
        {
            let ty = match (g, m) {
                ("Object", "keys") => Ty::Array(Box::new(Ty::Str)),
                ("Array", "isArray") | ("Number", "isFinite") => Ty::Bool,
                ("Math", _) => Ty::Num,
                _ => Ty::Dynamic,
            };
            return Ok(Out::atom(
                format!(
                    "\\SpacePress\\Js::dynamicStaticCall({}, {}, new \\SpacePress\\JsArray([{}]))",
                    php_str(g),
                    php_str(m),
                    argv.iter().map(|v| v.php.clone()).collect::<Vec<_>>().join(", ")
                ),
                ty,
            ));
        }
        let php_args = || argv.iter().map(|a| a.php.clone()).collect::<Vec<_>>().join(", ");
        let all_num = |what: &str| -> Result<()> {
            for (i, a) in argv.iter().enumerate() {
                if !a.ty.is_num() {
                    return err(
                        span,
                        format!("argument {} of {what} must be a number, not {}", i + 1, a.ty.describe()),
                    );
                }
            }
            Ok(())
        };
        let a0 = argv.first();
        Ok(match (g, m) {
            ("Math", "max" | "min" | "hypot") => {
                all_num(&format!("Math.{m}"))?;
                Out::atom(format!("\\SpacePress\\Js::{m}({})", php_args()), Ty::Num)
            }
            (
                "Math",
                "floor" | "ceil" | "abs" | "sqrt" | "trunc" | "round" | "sign" | "pow" | "log" | "exp" | "log2"
                | "log10" | "log1p" | "expm1" | "sin" | "cos" | "tan" | "asin" | "acos" | "atan" | "atan2" | "sinh"
                | "cosh" | "tanh" | "asinh" | "acosh" | "atanh" | "cbrt" | "imul" | "clz32",
            ) => {
                all_num(&format!("Math.{m}"))?;
                let x = php_args();
                let php = match m {
                    "floor" => format!("\\floor({x})"),
                    "ceil" => format!("\\ceil({x})"),
                    "abs" => format!("\\abs({x})"),
                    "sqrt" => format!("\\sqrt({x})"),
                    "trunc" => format!("\\SpacePress\\Js::trunc({x})"),
                    "round" => format!("\\SpacePress\\Js::round({x})"),
                    "sign" => format!("\\SpacePress\\Js::sign({x})"),
                    "pow" => format!(
                        "\\SpacePress\\Js::pow({}, {})",
                        argv[0].php,
                        argv.get(1).map(|a| a.php.as_str()).unwrap_or("NAN")
                    ),
                    "atan2" => format!(
                        "\\SpacePress\\Js::atan2({}, {})",
                        argv[0].php,
                        argv.get(1).map(|a| a.php.as_str()).unwrap_or("NAN")
                    ),
                    "imul" => format!(
                        "\\SpacePress\\Js::imul({}, {})",
                        argv[0].php,
                        argv.get(1).map(|a| a.php.as_str()).unwrap_or("0")
                    ),
                    "clz32" => format!("\\SpacePress\\Js::clz32({x})"),
                    _ => format!("\\SpacePress\\Js::mathTranscendental('{}', {x})", m),
                };
                Out::atom(php, Ty::Num)
            }
            ("Math", "random") => Out::atom("\\SpacePress\\Js::random()", Ty::Num),
            ("Date", "now") => Out::atom("\\SpacePress\\Js::now()", Ty::Num),
            ("Date", "UTC") => {
                all_num("Date.UTC")?;
                Out::atom(format!("\\SpacePress\\Js::dateUTC({})", php_args()), Ty::Num)
            }
            ("Date", "parse") => {
                let s = a0.map(|a| a.php.as_str()).unwrap_or("''");
                Out::atom(format!("\\SpacePress\\Js::dateParse({s})"), Ty::Num)
            }
            ("Intl", kind_name @ ("DateTimeFormat" | "NumberFormat" | "Collator")) => {
                let kind = match kind_name {
                    "DateTimeFormat" => crate::types::IntlKind::DateTimeFormat,
                    "NumberFormat" => crate::types::IntlKind::NumberFormat,
                    _ => crate::types::IntlKind::Collator,
                };
                let locales = a0.map(|a| a.php.as_str()).unwrap_or("\\SpacePress\\JsUndefined::Value");
                let options = argv
                    .get(1)
                    .map(|a| a.php.as_str())
                    .unwrap_or("\\SpacePress\\JsUndefined::Value");
                Out::atom(
                    format!(
                        "\\SpacePress\\JsIntl::construct({}, {locales}, {options})",
                        php_str(kind_name)
                    ),
                    Ty::Intl(kind),
                )
            }
            ("Object", "keys") => Out::atom(
                format!("\\SpacePress\\Js::keys({})", self.obj_arg(a0, span)?),
                Ty::Array(Box::new(Ty::Str)),
            ),
            ("Object", "values") => {
                let t = obj_values_ty(a0.map(|a| &a.ty));
                Out::atom(
                    format!("\\SpacePress\\Js::values({})", self.obj_arg(a0, span)?),
                    Ty::Array(Box::new(t)),
                )
            }
            ("Object", "entries") => {
                let t = obj_values_ty(a0.map(|a| &a.ty));
                Out::atom(
                    format!("\\SpacePress\\Js::entries({})", self.obj_arg(a0, span)?),
                    Ty::Array(Box::new(Ty::Tuple(vec![Ty::Str, t]))),
                )
            }
            ("Object", "fromEntries") => {
                let t = match a0.map(|a| a.ty.non_null()) {
                    Some(Ty::Array(el) | Ty::NonEmptyArray(el)) => match *el {
                        Ty::Tuple(ts) | Ty::ArrayLiteral(ts) if ts.len() == 2 => ts[1].clone(),
                        _ => Ty::Unknown,
                    },
                    _ => return err(span, "Object.fromEntries needs an array of [key, value] pairs"),
                };
                Out::atom(
                    format!("\\SpacePress\\Js::fromEntries({})", php_args()),
                    Ty::Map(Box::new(t)),
                )
            }
            ("Object", "hasOwn") => {
                if a0.is_some_and(|value| value.ty.all(|ty| matches!(ty, Ty::Fn(..) | Ty::Class(_)))) {
                    return err_help(
                        span,
                        "Object.hasOwn on functions isn't supported",
                        "inspect a plain object, array or primitive value",
                    );
                }
                Out::atom(
                    format!(
                        "\\SpacePress\\Js::dynamicStaticCall('Object', 'hasOwn', new \\SpacePress\\JsArray([{}]))",
                        php_args()
                    ),
                    Ty::Bool,
                )
            }
            ("Array", "isArray") => Out::atom(
                format!(
                    "({0} instanceof \\SpacePress\\JsArray)",
                    a0.map(|a| a.php.clone()).unwrap_or_default()
                ),
                Ty::Bool,
            ),
            ("Number", "isInteger") => Out::atom(format!("\\SpacePress\\Js::isInteger({})", php_args()), Ty::Bool),
            ("Number", "isFinite") => Out::atom(format!("\\SpacePress\\Js::isFinite({})", php_args()), Ty::Bool),
            ("Number", "parseInt") => Out::atom(format!("\\SpacePress\\Js::parseInt({})", php_args()), Ty::Num),
            ("Number", "parseFloat") => Out::atom(format!("\\SpacePress\\Js::parseFloat({})", php_args()), Ty::Num),
            ("JSON", "stringify") => {
                if let Some(value) = a0 {
                    crate::builtins::check_json_serialization_type(&value.ty, span)?;
                }
                let t = if a0.is_some_and(|value| {
                    value
                        .ty
                        .all(|ty| !matches!(ty, Ty::Undefined | Ty::Unknown | Ty::Dynamic | Ty::Fn(..)))
                }) {
                    Ty::Str
                } else {
                    Ty::union([Ty::Str, Ty::Undefined])
                };
                if argv
                    .get(1)
                    .is_some_and(|value| !matches!(value.ty, Ty::Null | Ty::Undefined))
                {
                    return err(span, "JSON.stringify replacers aren't supported");
                }
                Out::atom(
                    format!(
                        "\\SpacePress\\Js::dynamicStaticCall('JSON', 'stringify', new \\SpacePress\\JsArray([{}]))",
                        php_args()
                    ),
                    t,
                )
            }
            ("JSON", "parse") => {
                if argv
                    .get(1)
                    .is_some_and(|value| !matches!(value.ty, Ty::Null | Ty::Undefined))
                {
                    return err(span, "JSON.parse revivers aren't supported");
                }
                Out::atom(
                    format!(
                        "\\SpacePress\\Js::dynamicStaticCall('JSON', 'parse', new \\SpacePress\\JsArray([{}]))",
                        php_args()
                    ),
                    Ty::Unknown,
                )
            }
            ("console", "log" | "info" | "warn" | "error" | "debug") => Out::atom(
                format!("\\SpacePress\\Js::log({}, {})", php_str(m), php_args()),
                Ty::Undefined,
            ),
            _ => return err(span, format!("`{g}.{m}` isn't supported in SpacePress code")),
        })
    }

    fn obj_arg(&self, a: Option<&Out>, span: Span) -> Result<String> {
        match a {
            Some(v)
                if v.ty
                    .all(|t| matches!(t, Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_) | Ty::Instance(..)))
                    && !v.ty.is_nullable() =>
            {
                Ok(v.php.clone())
            }
            Some(v) => err(span, format!("this needs an object, not {}", v.ty.describe())),
            None => err(span, "missing argument"),
        }
    }

    #[allow(clippy::too_many_arguments)]
    fn method_call(
        &mut self,
        recv: Out,
        recv_expr: &Expr,
        m: &str,
        optional: bool,
        m_span: Span,
        args: &[ArrEl],
        span: Span,
    ) -> Result<Out> {
        if matches!(recv.ty.non_null(), Ty::Instance(..) | Ty::Class(_)) {
            if optional {
                return err(span, "optional class calls are unsupported; check the receiver first");
            }
            return self.class_method(recv, m, args, span);
        }
        let recv_span = recv_expr.span;
        match recv.ty.clone() {
            Ty::Kind(table, cap) => return self.kind_call(&table, cap, m, args, span, m_span),
            Ty::KindRevisions(table, cap) => {
                return self.kind_revisions_call(&table, cap.is_system(), m, args, span, m_span);
            }
            Ty::Db(_) => {
                if let Some(diag) = removed_db_api(m, m_span) {
                    return Err(diag);
                }
                return err_help(
                    m_span,
                    format!("`db` has no method `{m}`"),
                    "access a collection or global on `db`, e.g. `await db.posts.list()` or `await db.settings.get()`",
                );
            }
            Ty::DbGlobal(name, cap) => return self.db_global_call(&name, cap, m, args, m_span),
            Ty::Collection(table) => {
                let key = &self.schema.collections[&table].key;
                return err_help(
                    m_span,
                    format!("query `{key}` through `db.{key}`, not the schema export"),
                    format!("write `await db.{key}.{m}(...)`"),
                );
            }
            Ty::Mail => return self.mail_call(m, args, span),
            Ty::Connectors => return self.connectors_call(m, args, span),
            Ty::FileBucket(bucket) => return self.file_bucket_call(&bucket, m, args, span, m_span),
            Ty::Obj(_) | Ty::ObjLiteral(_)
                if m == "once" && recv.ty.field("once").is_some_and(|(t, _)| t == Ty::Once) =>
            {
                return self.once_call(args, span);
            }
            _ => {}
        }
        if recv.ty == Ty::BigInt {
            self.builtin_args("bigint", m, args, span)?;
            let argv = self.plain_args(args)?;
            return match m {
                "toString" => Ok(Out::atom(
                    match argv.first() {
                        Some(radix) => format!("({})->toRadixArg({})", recv.php, radix.php),
                        None => format!("(string) ({})", recv.php),
                    },
                    Ty::Str,
                )),
                "toLocaleString" => {
                    let locales = argv
                        .first()
                        .map(|a| a.php.as_str())
                        .unwrap_or("\\SpacePress\\JsUndefined::Value");
                    let options = argv
                        .get(1)
                        .map(|a| a.php.as_str())
                        .unwrap_or("\\SpacePress\\JsUndefined::Value");
                    Ok(Out::atom(
                        format!("\\SpacePress\\Js::toLocaleString({}, {locales}, {options})", recv.php),
                        Ty::Str,
                    ))
                }
                _ => err(m_span, format!("bigint has no method `{m}` in SpacePress code")),
            };
        }
        let family = match recv.ty.non_null() {
            Ty::Date => Some("date"),
            t if t.is_num() => Some("number"),
            t if t.is_str() => Some("string"),
            Ty::Array(_) | Ty::NonEmptyArray(_) | Ty::Tuple(_) | Ty::ArrayLiteral(_) => Some("array"),
            Ty::Regex => Some("regex"),
            Ty::MapOf(..) => Some("map"),
            Ty::SetOf(_) => Some("set"),
            Ty::Iter(_) => Some("iterator"),
            Ty::AbortController => Some("abortcontroller"),
            Ty::AbortSignal => Some("abortsignal"),
            Ty::Url => Some("url"),
            Ty::UrlParams => Some("urlsearchparams"),
            Ty::Promise(_) => Some("promise"),
            _ => None,
        };
        if let Some(family) = family {
            self.builtin_args(family, m, args, span)?;
        }
        let mut recv = self.finish_value(recv, recv_span)?;
        let javascript_instance = self.javascript_module(self.fx.as_ref().expect("fn").module) && family.is_some();
        // `f.call(thisArg, ...args)` / `f.apply(thisArg, args)` choose the receiver. A function that
        // reads `this` is a receiver function at run time, so the checked dispatcher binds it.
        let function_receiver = matches!(recv.ty.non_null(), Ty::Fn(..)) && matches!(m, "call" | "apply");
        if recv.ty == Ty::Dynamic || javascript_instance || function_receiver {
            let argv = self.javascript_args(args)?;
            let receiver = if optional { self.tmp_var() } else { recv.php.clone() };
            let call = format!(
                "(\\SpacePress\\Js::dynamicMethod({receiver}, {}))(...({argv})->a)",
                php_str(m)
            );
            return Ok(Out::atom(
                if optional {
                    format!(
                        "(\\SpacePress\\Js::isNullish({receiver} = {}) ? \\SpacePress\\JsUndefined::Value : {call})",
                        recv.php
                    )
                } else {
                    call
                },
                Ty::Dynamic,
            ));
        }
        if recv.ty.is_nullable() && !optional {
            let base = recv.ty.non_null();
            if base.is_str()
                || matches!(
                    base,
                    Ty::Array(_) | Ty::NonEmptyArray(_) | Ty::Tuple(_) | Ty::ArrayLiteral(_)
                )
            {
                recv.php = format!("\\SpacePress\\Js::requirePresent({})", recv.php);
            } else {
                return err_help(
                    recv_span,
                    format!("can't call `{m}`: this might be null ({})", recv.ty.describe()),
                    "check it first, or use `?.`",
                );
            }
        }
        let nullish_guard = if optional && recv.ty.is_nullable() {
            let receiver = self.tmp_var();
            let source = std::mem::replace(&mut recv.php, receiver.clone());
            recv.atomic = true;
            Some((receiver, source))
        } else {
            None
        };
        let base = recv.ty.non_null();
        let r = match &base {
            t if t.is_str() => self.string_method(&recv, recv_expr, m, args, span, m_span)?,
            Ty::Array(_) | Ty::NonEmptyArray(_) | Ty::Tuple(_) | Ty::ArrayLiteral(_) => {
                let constraint = self.argument_constraint(recv_expr);
                self.array_method(&recv, constraint.as_ref(), m, args, span, m_span)?
            }
            t if t.all(|t| matches!(t, Ty::Num | Ty::NumLit(_) | Ty::FreshNumLit(_))) => match m {
                "toFixed" => {
                    let argv = self.plain_args(args)?;
                    let d = argv.first().map(|a| a.php.clone()).unwrap_or_else(|| "0".into());
                    Out::atom(format!("\\SpacePress\\Js::toFixed({}, {d})", recv.php), Ty::Str)
                }
                "toString" => Out::atom(format!("\\SpacePress\\Js::numStr({})", recv.php), Ty::Str),
                "toLocaleString" => {
                    let argv = self.plain_args(args)?;
                    let locales = argv
                        .first()
                        .map(|a| a.php.as_str())
                        .unwrap_or("\\SpacePress\\JsUndefined::Value");
                    let options = argv
                        .get(1)
                        .map(|a| a.php.as_str())
                        .unwrap_or("\\SpacePress\\JsUndefined::Value");
                    Out::atom(
                        format!("\\SpacePress\\Js::toLocaleString({}, {locales}, {options})", recv.php),
                        Ty::Str,
                    )
                }
                _ => return err(m_span, format!("numbers have no method `{m}`")),
            },
            Ty::Date => self.date_method(&recv, m, args, span, m_span)?,
            Ty::Intl(kind) => self.intl_method(*kind, &recv, m, args, span, m_span)?,
            Ty::Host(h) => self.host_method(h, &recv, m, args, m_span, span)?,
            Ty::Regex => match m {
                "test" => {
                    let argv = self.plain_args(args)?;
                    let s = argv.first().ok_or_else(|| Diag::new(span, "test() needs a string"))?;
                    if !s.ty.is_str() {
                        return err(span, format!("test() needs a string, not {}", s.ty.describe()));
                    }
                    Out::atom(format!("{}->test({})", recv.wrapped(), s.php), Ty::Bool)
                }
                _ => return err(m_span, format!("regular expressions have no method `{m}`")),
            },
            Ty::MapOf(..) | Ty::SetOf(_) | Ty::Iter(_) => self.collection_method(&recv, m, args, span, m_span)?,
            Ty::AbortController | Ty::AbortSignal => self.abort_method(&recv, m, args, span, m_span)?,
            Ty::Url | Ty::UrlParams => self.url_method(&recv, m, args, span, m_span)?,
            Ty::Promise(inner) => self.promise_method(&recv, inner, m, args, span, m_span)?,
            Ty::Map(_) | Ty::Obj(_) | Ty::ObjLiteral(_) => {
                // Calling a function stored in an object field.
                let mut f = self.member_of_out(&recv, m, m_span)?;
                f.php = format!("\\SpacePress\\Js::dataMethod({}, {})", recv.php, php_str(m));
                self.call_value(f, args, span, m_span)?
            }
            other => return err(m_span, format!("{} has no method `{m}`", other.describe())),
        };
        if let Some((receiver, source)) = nullish_guard {
            return Ok(Out::new(
                format!(
                    "(\\SpacePress\\Js::isNullish({receiver} = {source}) ? \\SpacePress\\JsUndefined::Value : {})",
                    r.php
                ),
                Ty::union([r.ty, Ty::Undefined]),
            ));
        }
        Ok(r)
    }

    fn date_method(&mut self, recv: &Out, m: &str, args: &[ArrEl], span: Span, m_span: Span) -> Result<Out> {
        let argv = self.plain_args(args)?;
        let php_args = argv.iter().map(|a| a.php.clone()).collect::<Vec<_>>().join(", ");
        let target = recv.wrapped();
        match m {
            "toISOString" => Ok(Out::atom(
                format!("\\SpacePress\\Js::iso(({target})->milliseconds)"),
                Ty::Str,
            )),
            "toJSON" => Ok(Out::atom(
                format!("\\SpacePress\\Js::dateJSON(({target})->milliseconds)"),
                Ty::Str.nullable(),
            )),
            "getTime" | "valueOf" => Ok(Out::atom(format!("({target})->milliseconds"), Ty::Num)),
            "toString" | "toDateString" | "toTimeString" | "toUTCString" | "toGMTString" => {
                Ok(Out::atom(format!("{target}->{m}()"), Ty::Str))
            }
            "toLocaleString" | "toLocaleDateString" | "toLocaleTimeString" => {
                let locales = argv
                    .first()
                    .map(|a| a.php.as_str())
                    .unwrap_or("\\SpacePress\\JsUndefined::Value");
                let options = argv
                    .get(1)
                    .map(|a| a.php.as_str())
                    .unwrap_or("\\SpacePress\\JsUndefined::Value");
                Ok(Out::atom(format!("{target}->{m}({locales}, {options})"), Ty::Str))
            }
            "getFullYear" | "getYear" | "getMonth" | "getDate" | "getDay" | "getHours" | "getMinutes"
            | "getSeconds" | "getMilliseconds" | "getTimezoneOffset" | "getUTCFullYear" | "getUTCMonth"
            | "getUTCDate" | "getUTCDay" | "getUTCHours" | "getUTCMinutes" | "getUTCSeconds" | "getUTCMilliseconds" => {
                Ok(Out::atom(format!("{target}->{m}()"), Ty::Num))
            }
            "setTime" | "setYear" | "setMilliseconds" | "setSeconds" | "setMinutes" | "setHours" | "setDate"
            | "setMonth" | "setFullYear" | "setUTCMilliseconds" | "setUTCSeconds" | "setUTCMinutes" | "setUTCHours"
            | "setUTCDate" | "setUTCMonth" | "setUTCFullYear" => {
                for (i, a) in argv.iter().enumerate() {
                    if !a.ty.is_num() && a.ty != Ty::Dynamic && a.ty != Ty::Unknown {
                        return err(
                            span,
                            format!(
                                "argument {} of Date.{m}() must be a number, not {}",
                                i + 1,
                                a.ty.describe()
                            ),
                        );
                    }
                }
                Ok(Out::atom(format!("{target}->{m}({php_args})"), Ty::Num))
            }
            _ => err_help(
                m_span,
                format!("`Date.{m}` isn't supported"),
                "use a standard Date getter, setter, or formatting method",
            ),
        }
    }

    fn intl_method(
        &mut self,
        kind: crate::types::IntlKind,
        recv: &Out,
        m: &str,
        args: &[ArrEl],
        span: Span,
        m_span: Span,
    ) -> Result<Out> {
        use crate::types::IntlKind;
        let argv = self.plain_args(args)?;
        let target = recv.wrapped();
        let part_ty = Ty::Obj(IndexMap::from([
            ("type".into(), (Ty::Str, false)),
            ("value".into(), (Ty::Str, false)),
        ]));
        match (kind, m) {
            (IntlKind::DateTimeFormat, "format") => {
                let v = argv
                    .first()
                    .map(|a| a.php.as_str())
                    .unwrap_or("\\SpacePress\\JsUndefined::Value");
                Ok(Out::atom(format!("{target}->format({v})"), Ty::Str))
            }
            (IntlKind::DateTimeFormat, "formatToParts") => {
                let v = argv
                    .first()
                    .map(|a| a.php.as_str())
                    .unwrap_or("\\SpacePress\\JsUndefined::Value");
                Ok(Out::atom(
                    format!("{target}->formatToParts({v})"),
                    Ty::Array(Box::new(part_ty)),
                ))
            }
            (IntlKind::NumberFormat, "format") => {
                let v = argv
                    .first()
                    .ok_or_else(|| Diag::new(span, "Intl.NumberFormat.format() needs a number"))?;
                Ok(Out::atom(format!("{target}->format({})", v.php), Ty::Str))
            }
            (IntlKind::NumberFormat, "formatToParts") => {
                let v = argv
                    .first()
                    .ok_or_else(|| Diag::new(span, "Intl.NumberFormat.formatToParts() needs a number"))?;
                Ok(Out::atom(
                    format!("{target}->formatToParts({})", v.php),
                    Ty::Array(Box::new(part_ty)),
                ))
            }
            (IntlKind::Collator, "compare") => {
                let a = argv
                    .first()
                    .ok_or_else(|| Diag::new(span, "Intl.Collator.compare() needs two strings"))?;
                let b = argv
                    .get(1)
                    .ok_or_else(|| Diag::new(span, "Intl.Collator.compare() needs two strings"))?;
                Ok(Out::atom(format!("{target}->compare({}, {})", a.php, b.php), Ty::Num))
            }
            (IntlKind::PluralRules, "select") => {
                let v = argv
                    .first()
                    .ok_or_else(|| Diag::new(span, "Intl.PluralRules.select() needs a number"))?;
                Ok(Out::atom(format!("{target}->select({})", v.php), Ty::Str))
            }
            (_, "resolvedOptions") => Ok(Out::atom(
                format!("{target}->resolvedOptions()"),
                Ty::Map(Box::new(Ty::Unknown)),
            )),
            _ => err(m_span, format!("Intl.{} has no method `{m}`", kind.name())),
        }
    }

    fn member_of_out(&self, o: &Out, prop: &str, span: Span) -> Result<Out> {
        let Some((t, optional)) = o.ty.non_null().field(prop) else {
            return Err(self.no_field(&o.ty, prop, span));
        };
        let t = if optional || matches!(o.ty.non_null(), Ty::Map(_)) {
            Ty::union([t, Ty::Undefined])
        } else {
            t
        };
        Ok(Out::atom(
            format!("\\SpacePress\\Js::dataGet({}, {})", o.php, php_str(prop)),
            t,
        ))
    }

    fn string_method(
        &mut self,
        s: &Out,
        receiver: &Expr,
        m: &str,
        args: &[ArrEl],
        span: Span,
        m_span: Span,
    ) -> Result<Out> {
        self.builtin_args("string", m, args, span)?;
        if matches!(m, "replace" | "replaceAll") {
            let pat_e = self.arg(args, 0, span, "a pattern")?;
            let pat = self.expr(pat_e)?;
            let rep_e = self.arg(args, 1, span, "a replacement")?;
            if !(pat.ty.is_str() || pat.ty == Ty::Regex) {
                return err(
                    span,
                    format!("{m}() needs a string or regex pattern, not {}", pat.ty.describe()),
                );
            }
            let pattern = match &pat_e.kind {
                ExprKind::Regex { pattern, .. } => Some(pattern.clone()),
                ExprKind::Ident(name) => match self.resolve(name, pat_e.span)? {
                    Resolved::Value(Value::Regex(pattern, _), _) => Some(pattern.to_string()),
                    _ => None,
                },
                _ => None,
            };
            let parameters = |count| replacement_parameters(&pat.ty, pattern.as_deref(), count);
            let rep = if let ExprKind::Func(f) = &rep_e.kind {
                self.callback(rep_e, &parameters(f.params.len()))?
            } else {
                let rep = self.expr(rep_e)?;
                if let Ty::Fn(declared, _) = &rep.ty {
                    self.check_callback_reference(rep_e)?;
                    check_callback_parameters(&parameters(declared.len()), declared, rep_e.span)?;
                    checked_function(rep)
                } else if !rep.ty.is_str() {
                    return err(rep_e.span, "a replacement must be a string or a function");
                } else {
                    rep
                }
            };
            return Ok(Out::atom(
                format!("\\SpacePress\\Js::{m}({}, {}, {})", s.php, pat.php, rep.php),
                Ty::Str,
            ));
        }
        // Only String.prototype.lastIndexOf reads an `undefined` position as omitted; everywhere
        // else (and for arrays) null and undefined are both 0, which the runtime does.
        let argv = match m {
            "lastIndexOf" => self.position_args(args, 1, m)?,
            _ => self.plain_args(args)?,
        };
        let a = |i: usize| argv.get(i).map(|x| x.php.clone());
        let need_str = |i: usize, c: &Self| -> Result<String> {
            match argv.get(i) {
                Some(x) if x.ty.is_str() => Ok(x.php.clone()),
                Some(x) => err(span, format!("{m}() needs a string, not {}", x.ty.describe())),
                None => {
                    let _ = c;
                    err(span, format!("{m}() needs an argument"))
                }
            }
        };
        let js = |f: &str, extra: &[Option<String>]| {
            let mut parts = vec![s.php.clone()];
            parts.extend(extra.iter().flatten().cloned());
            Out::atom(format!("\\SpacePress\\Js::{f}({})", parts.join(", ")), Ty::Str)
        };
        let dispatch = || {
            format!(
                "\\SpacePress\\Js::dynamicCallMethod({}, {}, new \\SpacePress\\JsArray([{}]))",
                s.php,
                php_str(m),
                argv.iter()
                    .map(|value| value.php.clone())
                    .collect::<Vec<_>>()
                    .join(", ")
            )
        };
        Ok(match m {
            "concat" => {
                for value in &argv {
                    crate::builtins::check_string_coercion_type(&value.ty, span)?;
                }
                Out::atom(
                    format!(
                        "\\SpacePress\\Js::dynamicCallMethod({}, 'concat', new \\SpacePress\\JsArray([{}]))",
                        s.php,
                        argv.iter().map(|v| v.php.clone()).collect::<Vec<_>>().join(", ")
                    ),
                    Ty::Str,
                )
            }
            "toLowerCase" => Out::atom(format!("\\mb_strtolower({}, 'UTF-8')", s.php), Ty::Str),
            "toUpperCase" => Out::atom(format!("\\mb_strtoupper({}, 'UTF-8')", s.php), Ty::Str),
            "trim" | "trimStart" | "trimEnd" => js(m, &[]),
            "includes" | "startsWith" | "endsWith" if argv.len() > 1 => {
                return err_help(
                    span,
                    format!("`{m}()` with a position isn't supported"),
                    "slice the string first, for example `s.slice(start).startsWith(x)`",
                );
            }
            "includes" | "startsWith" | "endsWith" => {
                let needle = need_str(0, self)?;
                // A TS string annotation on an unchecked property is insufficient to skip coercion.
                let php = if self.native_string(receiver)
                    && matches!(args, [ArrEl::Item(value)] if self.native_string(value))
                {
                    let builtin = match m {
                        "includes" => "str_contains",
                        "startsWith" => "str_starts_with",
                        _ => "str_ends_with",
                    };
                    format!("\\{builtin}({}, {needle})", s.php)
                } else {
                    format!("\\SpacePress\\Js::stringSearch({}, {}, {needle})", s.php, php_str(m))
                };
                Out::atom(php, Ty::Bool)
            }
            "indexOf" | "lastIndexOf" => {
                need_str(0, self)?;
                Out {
                    ty: Ty::Num,
                    ..js(m, &[a(0), a(1)])
                }
            }
            "slice" | "substring" | "padStart" | "padEnd" | "repeat" | "charAt" => Out::atom(dispatch(), Ty::Str),
            "at" => Out::atom(
                format!(
                    "\\SpacePress\\Js::strAt({}, \\SpacePress\\Js::toNumber({}))",
                    s.php,
                    a(0).unwrap_or("0".into())
                ),
                Ty::union([Ty::Str, Ty::Undefined]),
            ),
            "split" => {
                if let Some(separator) = argv.first()
                    && !(separator.ty.is_str() || separator.ty == Ty::Regex)
                {
                    return err_help(
                        span,
                        "split() needs a string or regex separator",
                        "omit the separator for a one-element array, or pass a string",
                    );
                }
                if argv.is_empty() {
                    Out::atom(
                        format!("new \\SpacePress\\JsArray([{}])", s.php),
                        Ty::Array(Box::new(Ty::Str)),
                    )
                } else {
                    Out::atom(
                        dispatch(),
                        Ty::Array(Box::new(if argv.first().is_some_and(|v| v.ty == Ty::Regex) {
                            Ty::union([Ty::Str, Ty::Undefined])
                        } else {
                            Ty::Str
                        })),
                    )
                }
            }
            "localeCompare" => {
                let that = argv
                    .first()
                    .ok_or_else(|| Diag::new(span, "localeCompare() needs a comparison string"))?;
                if !that.ty.is_str() {
                    return err(
                        span,
                        format!("localeCompare() needs a string, not {}", that.ty.describe()),
                    );
                }
                let locales = argv
                    .get(1)
                    .map(|a| a.php.as_str())
                    .unwrap_or("\\SpacePress\\JsUndefined::Value");
                let options = argv
                    .get(2)
                    .map(|a| a.php.as_str())
                    .unwrap_or("\\SpacePress\\JsUndefined::Value");
                Out::atom(
                    format!(
                        "\\SpacePress\\JsIntl::locale_compare({}, {}, {locales}, {options})",
                        s.php, that.php
                    ),
                    Ty::Num,
                )
            }
            "match" => {
                if argv.first().map(|x| &x.ty) != Some(&Ty::Regex) {
                    return err(span, "match() needs a regular expression");
                }
                Out {
                    ty: Ty::Array(Box::new(Ty::union([Ty::Str, Ty::Undefined]))).nullable(),
                    ..js("strMatch", &[a(0)])
                }
            }
            "toString" => s.clone(),
            "length" => return err(m_span, "`length` is a property: write `s.length`"),
            _ => return err(m_span, format!("strings have no method `{m}` in SpacePress code")),
        })
    }

    fn array_method(
        &mut self,
        a: &Out,
        constraint: Option<&Ty>,
        m: &str,
        args: &[ArrEl],
        span: Span,
        m_span: Span,
    ) -> Result<Out> {
        self.builtin_args("array", m, args, span)?;
        let a = Out {
            php: format!("\\SpacePress\\Js::nativeArrayReceiver({}, {})", a.php, php_str(m)),
            ..a.clone()
        };
        let el = match a.ty.non_null() {
            Ty::Array(t) | Ty::NonEmptyArray(t) => *t,
            Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => Ty::union(ts),
            _ => unreachable!(),
        };
        let element_constraint = match constraint.unwrap_or(&a.ty).non_null() {
            Ty::Array(t) | Ty::NonEmptyArray(t) => *t,
            Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => Ty::union(ts),
            _ => el.clone(),
        };
        let check_insert = |items: &[Out]| -> Result<()> {
            for item in items {
                if !assignable(&item.ty, &element_constraint) && element_constraint != Ty::Never {
                    return err(
                        span,
                        format!(
                            "can't insert {} into an array of {}",
                            item.ty.describe(),
                            element_constraint.describe()
                        ),
                    );
                }
            }
            Ok(())
        };
        let cb = |c: &mut Self, extra: &[Ty]| -> Result<Out> {
            let f = c.arg(args, 0, span, "a function")?;
            let mut ps = vec![el.clone(), Ty::Num, a.ty.clone()];
            ps.splice(0..0, extra.iter().cloned());
            c.callback(f, &ps)
        };
        let ret_of = |f: &Out| match &f.ty {
            Ty::Fn(_, r) if matches!(**r, Ty::Predicate(..)) => Ty::Bool,
            Ty::Fn(_, r) => (**r).clone(),
            _ => Ty::Unknown,
        };
        Ok(match m {
            "map" => {
                let f = cb(self, &[])?;
                let r = ret_of(&f);
                Out::atom(
                    format!("\\SpacePress\\Js::map({}, {})", a.php, f.php),
                    if array_proven_nonempty(&a.ty) {
                        Ty::NonEmptyArray(Box::new(r))
                    } else {
                        Ty::Array(Box::new(r))
                    },
                )
            }
            "filter" => {
                let f = cb(self, &[])?;
                let narrowed = match &f.ty {
                    Ty::Fn(_, result) if matches!(**result, Ty::Predicate(0, _)) => {
                        let Ty::Predicate(_, target) = result.as_ref() else {
                            unreachable!()
                        };
                        (**target).clone()
                    }
                    _ => el,
                };
                Out::atom(
                    format!("\\SpacePress\\Js::filter({}, {})", a.php, f.php),
                    Ty::Array(Box::new(narrowed)),
                )
            }
            "find" | "findLast" => {
                let f = cb(self, &[])?;
                let narrowed = match &f.ty {
                    Ty::Fn(_, result) if matches!(**result, Ty::Predicate(0, _)) => {
                        let Ty::Predicate(_, target) = result.as_ref() else {
                            unreachable!()
                        };
                        (**target).clone()
                    }
                    _ => el,
                };
                Out::atom(
                    format!("\\SpacePress\\Js::{m}({}, {})", a.php, f.php),
                    Ty::union([narrowed, Ty::Undefined]),
                )
            }
            "findIndex" | "findLastIndex" => {
                let f = cb(self, &[])?;
                Out::atom(format!("\\SpacePress\\Js::{m}({}, {})", a.php, f.php), Ty::Num)
            }
            "some" | "every" => {
                let f = cb(self, &[])?;
                Out::atom(format!("\\SpacePress\\Js::{m}({}, {})", a.php, f.php), Ty::Bool)
            }
            "flatMap" => {
                let f = cb(self, &[])?;
                let flatten = |t| match t {
                    Ty::Array(t) | Ty::NonEmptyArray(t) => *t,
                    Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => Ty::union(ts),
                    t => t,
                };
                let r = match ret_of(&f) {
                    Ty::Union(ts) => Ty::union(ts.into_iter().map(flatten)),
                    t => flatten(t),
                };
                Out::atom(
                    format!("\\SpacePress\\Js::flatMap({}, {})", a.php, f.php),
                    Ty::Array(Box::new(r)),
                )
            }
            "forEach" => {
                let f = cb(self, &[])?;
                Out::atom(
                    format!("\\SpacePress\\Js::forEach({}, {})", a.php, f.php),
                    Ty::Undefined,
                )
            }
            "reduce" => {
                let init = match args.get(1) {
                    Some(ArrEl::Item(x)) => Some(self.expr(x)?),
                    Some(ArrEl::Spread(x)) => return err(x.span, "spread arguments aren't supported here"),
                    None => None,
                };
                let acc_ty = init
                    .as_ref()
                    .map(|i| widen_fresh_literals(&i.ty))
                    .unwrap_or_else(|| widen_fresh_literals(&el));
                let f = self.arg(args, 0, span, "a function")?;
                let f = self.callback(f, &[acc_ty.clone(), el.clone(), Ty::Num, a.ty.clone()])?;
                let r = ret_of(&f);
                if !assignable(&r, &acc_ty) {
                    return err(
                        span,
                        format!(
                            "the reducer returns {}, but the accumulator is {}",
                            r.describe(),
                            acc_ty.describe()
                        ),
                    );
                }
                let init_php = init.map(|i| format!(", {}", i.php)).unwrap_or_default();
                Out::atom(
                    format!("\\SpacePress\\Js::reduce({}, {}{init_php})", a.php, f.php),
                    acc_ty,
                )
            }
            "sort" | "toSorted" => {
                let f = match args.first() {
                    Some(ArrEl::Item(x)) => Some(self.callback(x, &[el.clone(), el.clone()])?),
                    _ => None,
                };
                if let Some(f) = &f
                    && !ret_of(f).is_num()
                {
                    return err(span, "the comparator must return a number");
                }
                let fp = f.map(|f| format!(", {}", f.php)).unwrap_or_default();
                Out::atom(format!("\\SpacePress\\Js::{m}({}{fp})", a.php), Ty::Array(Box::new(el)))
            }
            "push" | "unshift" => {
                let p = &a.php;
                let argv = self.plain_args(args)?;
                check_insert(&argv)?;
                let items: Vec<String> = argv.iter().map(|x| x.php.clone()).collect();
                Out::atom(
                    format!(
                        "\\SpacePress\\Js::{m}({p}{})",
                        if items.is_empty() {
                            String::new()
                        } else {
                            format!(", {}", items.join(", "))
                        }
                    ),
                    Ty::Num,
                )
            }
            "pop" => Out::atom(
                format!("\\SpacePress\\Js::pop({})", a.php),
                Ty::union([el, Ty::Undefined]),
            ),
            "shift" => Out::atom(
                format!("\\SpacePress\\Js::shift({})", a.php),
                Ty::union([el, Ty::Undefined]),
            ),
            "reverse" | "toReversed" => Out::atom(format!("\\SpacePress\\Js::{m}({})", a.php), Ty::Array(Box::new(el))),
            "splice" => {
                let argv = self.plain_args(args)?;
                check_insert(&argv[argv.len().min(2)..])?;
                let extra: Vec<String> = argv.iter().map(|x| x.php.clone()).collect();
                Out::atom(
                    format!(
                        "(\\SpacePress\\Js::dynamicMethod({}, 'splice'))({})",
                        a.php,
                        extra.join(", ")
                    ),
                    Ty::Array(Box::new(el)),
                )
            }
            "includes" | "indexOf" | "lastIndexOf" | "join" | "slice" | "at" | "concat" | "flat" | "fill" => {
                let argv = self.plain_args(args)?;
                let extra: Vec<String> = argv.iter().map(|x| x.php.clone()).collect();
                let all = std::iter::once(a.php.clone())
                    .chain(extra.iter().cloned())
                    .collect::<Vec<_>>()
                    .join(", ");
                let dispatch = || {
                    format!(
                        "(\\SpacePress\\Js::dynamicMethod({}, {}))({})",
                        a.php,
                        php_str(m),
                        extra.join(", ")
                    )
                };
                match m {
                    "includes" => Out::atom(format!("\\SpacePress\\Js::includes({all})"), Ty::Bool),
                    "indexOf" | "lastIndexOf" => Out::atom(format!("\\SpacePress\\Js::{m}({all})"), Ty::Num),
                    "join" => {
                        crate::builtins::check_string_coercion_type(&a.ty, span)?;
                        if let Some(sep) = argv.first()
                            && !sep.ty.is_str()
                        {
                            return err(span, "join() needs a string separator");
                        }
                        Out::atom(format!("\\SpacePress\\Js::join({all})"), Ty::Str)
                    }
                    "slice" => Out::atom(dispatch(), Ty::Array(Box::new(el))),
                    "at" => Out::atom(
                        format!("\\SpacePress\\Js::arrAt({all})"),
                        Ty::union([el, Ty::Undefined]),
                    ),
                    "concat" => {
                        let mut t = vec![el];
                        let mut parts = vec![a.php.clone()];
                        for x in &argv {
                            let flatten = |ty| match ty {
                                Ty::Array(e) | Ty::NonEmptyArray(e) => *e,
                                Ty::Tuple(items) | Ty::ArrayLiteral(items) => Ty::union(items),
                                other => other,
                            };
                            t.push(match x.ty.clone() {
                                Ty::Union(items) => Ty::union(items.into_iter().map(flatten)),
                                ty => flatten(ty),
                            });
                            parts.push(x.php.clone());
                        }
                        Out::atom(
                            format!("\\SpacePress\\Js::concat({})", parts.join(", ")),
                            Ty::Array(Box::new(Ty::union(t))),
                        )
                    }
                    "flat" => {
                        let depth = match argv.first().map(|v| &v.ty) {
                            None | Some(Ty::Undefined) => 1,
                            Some(Ty::Null) => 0,
                            Some(Ty::NumLit(n) | Ty::FreshNumLit(n)) if *n == 0.0 => 0,
                            Some(Ty::NumLit(n) | Ty::FreshNumLit(n)) if *n == 1.0 => 1,
                            _ => {
                                return err_help(
                                    span,
                                    "typed flat() supports only depths 0 and 1",
                                    "use a literal depth of 0 or 1, or flatten explicitly",
                                );
                            }
                        };
                        let flatten = |t| match t {
                            Ty::Array(t) | Ty::NonEmptyArray(t) => *t,
                            Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => Ty::union(ts),
                            t => t,
                        };
                        let inner = if depth == 0 {
                            el
                        } else {
                            match el {
                                Ty::Union(ts) => Ty::union(ts.into_iter().map(flatten)),
                                t => flatten(t),
                            }
                        };
                        Out::atom(dispatch(), Ty::Array(Box::new(inner)))
                    }
                    _ => {
                        check_insert(&argv[..argv.len().min(1)])?;
                        Out::atom(dispatch(), Ty::Array(Box::new(el)))
                    }
                }
            }
            "toLocaleString" => {
                let argv = self.plain_args(args)?;
                let locales = argv
                    .first()
                    .map(|a| a.php.as_str())
                    .unwrap_or("\\SpacePress\\JsUndefined::Value");
                let options = argv
                    .get(1)
                    .map(|a| a.php.as_str())
                    .unwrap_or("\\SpacePress\\JsUndefined::Value");
                Out::atom(
                    format!("\\SpacePress\\Js::toLocaleString({}, {locales}, {options})", a.php),
                    Ty::Str,
                )
            }
            _ => return err(m_span, format!("arrays have no method `{m}` in SpacePress code")),
        })
    }

    // ---- database ---------------------------------------------------------------

    fn projected_list(&self, table: &str, span: Span, options: Option<&Expr>, mut php: String) -> String {
        let Some(fields) = self.route_columns.get(&span) else {
            return php;
        };
        if options.is_some_and(|opts| object_prop(opts, "columns").is_some() || object_prop(opts, "with").is_some()) {
            return php;
        }
        let spec = &self.schema.collections[table];
        if !fields.iter().all(|field| {
            spec.columns.get(field).is_some_and(|col| match col.access.get("read") {
                None | Some(crate::schema::Access::Allow(true)) => true,
                Some(crate::schema::Access::Role(role)) => role == "anyone",
                _ => false,
            })
        }) {
            return php;
        }
        debug_assert!(php.starts_with('['));
        let fields = fields
            .iter()
            .map(|field| format!("{} => true", php_str(field)))
            .collect::<Vec<_>>()
            .join(", ");
        let comma = if php == "[]" { "" } else { ", " };
        php.insert_str(1, &format!("'columns' => [{fields}]{comma}"));
        php
    }

    /// `db.<kind>.list(q)`, `paginate`, `get`, `count`, `create`, `update`, `delete`, `restore`,
    /// `purge`, plus `nav(current?)` and `pager(current)` on hierarchical kinds.
    fn kind_call(
        &mut self,
        table: &str,
        cap: types::DbCap,
        m: &str,
        args: &[ArrEl],
        span: Span,
        m_span: Span,
    ) -> Result<Out> {
        if m == "nav" {
            return self.kind_nav(table, args, span);
        }
        if m == "pager" {
            return self.kind_pager(table, args, span);
        }
        let system = cap.is_system();
        const METHODS: [&str; 11] = [
            "list", "paginate", "get", "count", "create", "update", "delete", "restore", "purge", "nav", "pager",
        ];
        if !METHODS.contains(&m) {
            let mut d = Diag::new(m_span, format!("kinds have no method `{m}`"));
            if let Some(s) = suggest(m, METHODS) {
                d = d.help(format!("did you mean `{s}`?"));
            } else {
                d = d.help("use list, paginate, get, count, create, update, delete, restore, purge, nav or pager");
            }
            return Err(d);
        }
        let db_mode = self.fx().db_mode;
        if !db_mode.allows_read() {
            return Err(Diag::new(span, "field access rules can't query the database")
                .code(crate::diag::Code::AccessQuery)
                .help("return a boolean from field access rules without querying"));
        }
        let is_write = !matches!(m, "list" | "paginate" | "get" | "count");
        if is_write && (!cap.allows_write() || !db_mode.allows_write()) {
            let msg = if !db_mode.allows_write() {
                "access rules can't write to the database; put that in a hook or mutation"
            } else {
                "this context has a read-only `db`: writes aren't allowed here"
            };
            return Err(Diag::new(span, msg)
                .code(crate::diag::Code::AccessQuery)
                .help("move writes into a `mutation()`, hook, job, or route handler"));
        }
        if !db_mode.allows_write() && !system {
            let key = &self.schema.collections[table].key;
            return Err(Diag::new(
                span,
                "access rules can't call viewer-scoped reads; use `db` from the access context",
            )
            .code(crate::diag::Code::AccessQuery)
            .help(format!(
                "destructure `({{ user, db }}) => ...` and call `db.{key}.{m}(...)` so access rules don't recurse"
            )));
        }
        let key = self.schema.collections[table].key.clone();
        self.uses(
            if matches!(m, "create" | "update" | "restore") {
                "write"
            } else if matches!(m, "delete" | "purge") {
                "delete"
            } else {
                "read"
            },
            key.clone(),
            m_span,
        );
        match m {
            "create" => self.writes(m_span, "creates a row"),
            "update" => self.writes(m_span, "updates a row"),
            "delete" => self.writes(m_span, "deletes a row"),
            "restore" => self.writes(m_span, "restores a row"),
            "purge" => self.writes(m_span, "permanently deletes a row"),
            _ => {}
        }
        let mut plain = Vec::new();
        for a in args {
            match a {
                ArrEl::Item(x) => plain.push(x),
                ArrEl::Spread(x) => return err(x.span, "spread arguments aren't supported here"),
            }
        }
        let (least, most, want) = match m {
            "list" | "paginate" | "count" => (0, 1, "at most one options object"),
            "get" => (1, 2, "an id or a unique filter, then optional `{ with }`"),
            "create" => (1, 1, "one row"),
            "update" => (2, 2, "an id and a patch"),
            _ => (1, 1, "an id"),
        };
        if plain.len() < least || plain.len() > most {
            return err(span, format!("`{key}.{m}` takes {want}"));
        }
        let collection = table.to_string();
        match m {
            "list" | "paginate" => self.route_dep(RouteDependency::List { collection }),
            "get" => self.route_dep(RouteDependency::Row { collection }),
            "count" => self.route_dep(RouteDependency::Count { collection }),
            _ => self.route_opaque(format!("{key}.{m}")),
        }
        let trusted = if system { "true" } else { "false" };
        let row = types::row(self.schema, table);
        let pk_ty = self.schema.collections[table]
            .primary_key()
            .map(|c| types::col_base(c, &types::json_ty, true))
            .unwrap_or(Ty::Num);
        let id = |this: &mut Self, e: &Expr| -> Result<String> {
            let v = this.expr(e)?;
            let v = this.finish_value(v, e.span)?;
            if !assignable(&v.ty, &pk_ty) {
                return err(
                    e.span,
                    format!(
                        "`{key}.{m}` needs the row's id ({}), not {}",
                        pk_ty.describe(),
                        v.ty.describe()
                    ),
                );
            }
            Ok(v.php)
        };
        let (php, ty) = match m {
            "list" | "paginate" => {
                let (opts, row_ty) = match plain.first() {
                    None => ("[]".to_string(), row),
                    Some(o) => self.kind_opts(table, o, true, m == "paginate")?,
                };
                if m == "list" {
                    let opts = self.projected_list(table, span, plain.first().copied(), opts);
                    (
                        format!("\\SpacePress\\Seam::kindList({}, {opts}, {trusted})", php_str(table)),
                        Ty::Array(Box::new(row_ty)),
                    )
                } else {
                    let mut page = IndexMap::new();
                    page.insert("rows".to_string(), (Ty::Array(Box::new(row_ty)), false));
                    page.insert("cursor".to_string(), (Ty::Str.nullable(), false));
                    (
                        format!(
                            "\\SpacePress\\Seam::kindPaginate({}, {opts}, {trusted})",
                            php_str(table)
                        ),
                        Ty::Obj(page),
                    )
                }
            }
            "count" => {
                let opts = match plain.first() {
                    None => "[]".to_string(),
                    Some(o) => self.kind_opts(table, o, false, false)?.0,
                };
                (
                    format!("\\SpacePress\\Seam::kindCount({}, {opts}, {trusted})", php_str(table)),
                    Ty::Num,
                )
            }
            "get" => {
                let target = plain[0];
                let selector = if let ExprKind::Object(props) = &target.kind {
                    // Hierarchical kinds support `{ path: string[] | string }` to resolve a slug path via `parent`.
                    let path_val = if self.schema.collections[table].hierarchical && props.len() == 1 {
                        match &props[0] {
                            Prop::KV(PropKey::Static(key), value) if key == "path" => Some(value),
                            _ => None,
                        }
                    } else {
                        None
                    };
                    if let Some(pv) = path_val {
                        let v = self.expr(pv)?;
                        let v = self.finish_value(v, pv.span)?;
                        let want = Ty::union([Ty::Str, Ty::Array(Box::new(Ty::Str))]);
                        if !assignable(&v.ty, &want) {
                            return err_help(
                                pv.span,
                                format!(
                                    "`{key}.get({{ path }})` needs a string or string[], not {}",
                                    v.ty.describe()
                                ),
                                "pass `params.path` from a `[...path]` route or a path string like \"guides/getting-started\"",
                            );
                        }
                        format!("['path' => {}]", v.php)
                    } else {
                        format!("['where' => {}]", self.filter(table, target, true)?)
                    }
                } else {
                    if let Some(pk) = self.schema.collections[table].primary_key() {
                        self.queried.insert((table.to_string(), pk.name.clone()));
                    }
                    format!("['id' => {}]", id(self, target)?)
                };
                let (opts, row_ty) = match plain.get(1) {
                    None => ("[]".to_string(), row),
                    Some(o) => self.kind_opts(table, o, false, false)?,
                };
                (
                    format!(
                        "\\SpacePress\\Seam::kindGet({}, {selector}, {opts}, {trusted})",
                        php_str(table)
                    ),
                    row_ty.nullable(),
                )
            }
            "create" => {
                let values = self.write_values(table, plain[0], true)?;
                (
                    format!(
                        "\\SpacePress\\Seam::kindCreate({}, {values}, {trusted})",
                        php_str(table)
                    ),
                    row,
                )
            }
            "update" => {
                let target = id(self, plain[0])?;
                let patch = self.write_values(table, plain[1], false)?;
                (
                    format!(
                        "\\SpacePress\\Seam::kindUpdate({}, {target}, {patch}, {trusted})",
                        php_str(table)
                    ),
                    row,
                )
            }
            "restore" => {
                let target = id(self, plain[0])?;
                (
                    format!(
                        "\\SpacePress\\Seam::kindRestore({}, {target}, {trusted})",
                        php_str(table)
                    ),
                    row,
                )
            }
            "purge" => {
                let target = id(self, plain[0])?;
                (
                    format!("\\SpacePress\\Seam::kindPurge({}, {target}, {trusted})", php_str(table)),
                    row,
                )
            }
            _ => {
                let target = id(self, plain[0])?;
                (
                    format!(
                        "\\SpacePress\\Seam::kindDelete({}, {target}, {trusted})",
                        php_str(table)
                    ),
                    row,
                )
            }
        };
        Ok(self.settled_promise(php, ty))
    }

    /// `posts.revisions.{list,get,diff,restore}` (and `.system.revisions.*`): unified native revision API.
    fn kind_revisions_call(
        &mut self,
        table: &str,
        system: bool,
        m: &str,
        args: &[ArrEl],
        span: Span,
        m_span: Span,
    ) -> Result<Out> {
        const METHODS: [&str; 4] = ["list", "get", "diff", "restore"];
        if !METHODS.contains(&m) {
            let mut d = Diag::new(m_span, format!("`revisions` has no method `{m}`"));
            if let Some(s) = suggest(m, METHODS) {
                d = d.help(format!("did you mean `{s}`?"));
            } else {
                d = d.help("use list, get, diff or restore");
            }
            return Err(d);
        }
        let key = self.schema.collections[table].key.clone();
        self.uses(if m == "restore" { "write" } else { "read" }, key.clone(), m_span);
        if m == "restore" {
            self.writes(m_span, "restores a revision");
        }
        let mut plain = Vec::new();
        for a in args {
            match a {
                ArrEl::Item(x) => plain.push(x),
                ArrEl::Spread(x) => return err(x.span, "spread arguments aren't supported here"),
            }
        }
        let (want_n, want) = match m {
            "list" => (1, "an id"),
            "get" | "restore" => (2, "an id and a version number"),
            _ => (3, "an id, fromVersion, and toVersion"),
        };
        if plain.len() != want_n {
            return err(span, format!("`{key}.revisions.{m}` takes {want}"));
        }
        let trusted = if system { "true" } else { "false" };
        let row = types::row(self.schema, table);
        let pk_ty = self.schema.collections[table]
            .primary_key()
            .map(|c| types::col_base(c, &types::json_ty, true))
            .unwrap_or(Ty::Num);
        let mut arg_id = |e: &Expr| -> Result<String> {
            let v = self.expr(e)?;
            let v = self.finish_value(v, e.span)?;
            if !assignable(&v.ty, &pk_ty) {
                return err(
                    e.span,
                    format!(
                        "`{key}.revisions.{m}` needs the row's id ({}), not {}",
                        pk_ty.describe(),
                        v.ty.describe()
                    ),
                );
            }
            Ok(v.php)
        };
        let target = arg_id(plain[0])?;
        let mut arg_num = |e: &Expr, label: &str| -> Result<String> {
            let v = self.expr(e)?;
            let v = self.finish_value(v, e.span)?;
            if !assignable(&v.ty, &Ty::Num) {
                return err(
                    e.span,
                    format!("`{key}.revisions.{m}` needs a numeric {label}, not {}", v.ty.describe()),
                );
            }
            Ok(v.php)
        };
        let (php, ty) = match m {
            "list" => {
                let mut user_fields = IndexMap::new();
                user_fields.insert("id".into(), (Ty::Num, false));
                user_fields.insert("name".into(), (Ty::Str, false));
                let mut summary = IndexMap::new();
                summary.insert("id".into(), (Ty::Num, false));
                summary.insert("version".into(), (Ty::Num, false));
                summary.insert(
                    "op".into(),
                    (
                        Ty::Union(vec![
                            Ty::StrLit("create".into()),
                            Ty::StrLit("update".into()),
                            Ty::StrLit("delete".into()),
                            Ty::StrLit("restore".into()),
                            Ty::StrLit("purge".into()),
                        ]),
                        false,
                    ),
                );
                summary.insert("at".into(), (Ty::Str, false));
                summary.insert("user".into(), (Ty::Obj(user_fields).nullable(), false));
                summary.insert("schemaMigration".into(), (Ty::Str.nullable(), false));
                summary.insert("changed".into(), (Ty::Array(Box::new(Ty::Str)).nullable(), false));
                (
                    format!(
                        "\\SpacePress\\Seam::kindRevisionsList({}, {target}, {trusted})",
                        php_str(table)
                    ),
                    Ty::Array(Box::new(Ty::Obj(summary))),
                )
            }
            "get" => {
                let ver = arg_num(plain[1], "version")?;
                (
                    format!(
                        "\\SpacePress\\Seam::kindRevisionsGet({}, {target}, {ver}, {trusted})",
                        php_str(table)
                    ),
                    row,
                )
            }
            "restore" => {
                let ver = arg_num(plain[1], "version")?;
                (
                    format!(
                        "\\SpacePress\\Seam::kindRevisionsRestore({}, {target}, {ver}, {trusted})",
                        php_str(table)
                    ),
                    row,
                )
            }
            _ => {
                let from_v = arg_num(plain[1], "fromVersion")?;
                let to_v = arg_num(plain[2], "toVersion")?;
                let mut change = IndexMap::new();
                change.insert("field".into(), (Ty::Str, false));
                change.insert("from".into(), (Ty::Unknown, false));
                change.insert("to".into(), (Ty::Unknown, false));
                let mut diff = IndexMap::new();
                diff.insert("from".into(), (Ty::Num, false));
                diff.insert("to".into(), (Ty::Num, false));
                diff.insert("changes".into(), (Ty::Array(Box::new(Ty::Obj(change))), false));
                (
                    format!(
                        "\\SpacePress\\Seam::kindRevisionsDiff({}, {target}, {from_v}, {to_v}, {trusted})",
                        php_str(table)
                    ),
                    Ty::Obj(diff),
                )
            }
        };
        Ok(self.settled_promise(php, ty))
    }

    /// The options of a kind's list/paginate/count/get: `where`, `orderBy`, `with`, `search`, `limit`,
    /// `offset`, `columns`, `locale`, and `cursor` for paginate. `count` takes only `where`, `search`
    /// and `locale`; `get` only `with`, `columns` and `locale`.
    fn kind_opts(&mut self, table: &str, e: &Expr, list: bool, paginate: bool) -> Result<(String, Ty)> {
        let ExprKind::Object(props) = &e.kind else {
            return err_help(
                e.span,
                "options must be an object literal",
                "write them inline: `posts.list({ where: { ... } })`",
            );
        };
        let allowed: &[&str] = if paginate {
            &[
                "where", "orderBy", "with", "search", "limit", "cursor", "columns", "locale", "deleted",
            ]
        } else if list {
            &[
                "where", "orderBy", "with", "search", "limit", "offset", "columns", "locale", "deleted",
            ]
        } else if props
            .iter()
            .any(|p| matches!(p, Prop::KV(PropKey::Static(k), _) if k == "with" || k == "columns"))
        {
            &["with", "columns", "locale", "deleted"]
        } else {
            &["where", "search", "locale", "with", "columns", "deleted"]
        };
        let mut rest = Vec::new();
        let mut extra = Vec::new();
        for p in props {
            let Prop::KV(PropKey::Static(k), v) = p else {
                return err(e.span, "options can't be spread or computed");
            };
            if !allowed.contains(&k.as_str()) {
                let mut d = Diag::new(v.span, format!("these options have no `{k}`"));
                if let Some(s) = suggest(k, allowed.iter().copied()) {
                    d = d.help(format!("did you mean `{s}`?"));
                }
                return Err(d);
            }
            match k.as_str() {
                "search" | "cursor" => {
                    if k == "search" {
                        self.route_dep(RouteDependency::Search {
                            collection: table.to_string(),
                        });
                    }
                    let x = self.expr(v)?;
                    if !assignable(&x.ty, &Ty::Str.nullable()) {
                        return err(v.span, format!("`{k}` must be a string"));
                    }
                    extra.push(format!("{} => {}", php_str(k), x.wrapped()));
                }
                _ => rest.push(p.clone()),
            }
        }
        let opts = Expr {
            kind: ExprKind::Object(rest),
            span: e.span,
        };
        let (php, ty) = self.query_opts(table, &opts, list)?;
        if extra.is_empty() {
            return Ok((php, ty));
        }
        let inner = php.strip_prefix('[').and_then(|x| x.strip_suffix(']')).unwrap_or("");
        let sep = if inner.is_empty() { "" } else { ", " };
        Ok((format!("[{inner}{sep}{}]", extra.join(", ")), ty))
    }

    /// Compiles a query options literal, checking names against the schema and computing the result type.
    fn query_opts(&mut self, table: &str, e: &Expr, many: bool) -> Result<(String, Ty)> {
        let ExprKind::Object(props) = &e.kind else {
            return err_help(
                e.span,
                "query options must be an object literal",
                "write them inline: `findMany({ where: { ... } })`",
            );
        };
        let mut row = types::row(self.schema, table);
        let mut parts = Vec::new();
        let mut columns_pick: Option<Vec<String>> = None;
        let mut with_rels = Vec::new();
        for p in props {
            let Prop::KV(PropKey::Static(k), v) = p else {
                return err(e.span, "query options can't be spread or computed");
            };
            let php = match k.as_str() {
                "where" => self.filter(table, v, true)?,
                "orderBy" => self.order_by(table, v)?,
                "limit" | "offset" => {
                    if k == "limit" && !many {
                        return err(v.span, "findFirst always returns one row; drop `limit`");
                    }
                    let n = self.expr(v)?;
                    self.need_num(&n, v.span, &format!("`{k}`"))?;
                    format!("(int) {}", n.wrapped())
                }
                "columns" => {
                    let ExprKind::Object(cols) = &v.kind else {
                        return err(v.span, "`columns` must be an object like `{ id: true }`");
                    };
                    let mut picked = Vec::new();
                    let mut out = Vec::new();
                    for c in cols {
                        let Prop::KV(PropKey::Static(name), flag) = c else {
                            return err(v.span, "`columns` keys must be plain names");
                        };
                        self.check_column(table, name, flag.span)?;
                        let ExprKind::Bool(b) = flag.kind else {
                            return err(flag.span, "`columns` values must be true or false");
                        };
                        if b {
                            picked.push(name.clone());
                        }
                        out.push(format!("{} => {b}", php_str(name)));
                    }
                    columns_pick = Some(picked);
                    format!("[{}]", out.join(", "))
                }
                "with" => {
                    let (php, rels) = self.with_opts(table, v)?;
                    with_rels = rels;
                    php
                }
                // §7.3: a locale of the config or "*" (checked again at runtime).
                "locale" if self.schema.collections[table].localized => {
                    let l = self.expr(v)?;
                    if !assignable(&l.ty, &Ty::Str) {
                        return err(v.span, "`locale` must be a configured locale or \"*\"");
                    }
                    l.wrapped()
                }
                "deleted" => {
                    let d = self.expr(v)?;
                    if !assignable(&d.ty, &Ty::Str) {
                        return err(v.span, "`deleted` must be \"exclude\", \"include\" or \"only\"");
                    }
                    d.wrapped()
                }
                other => {
                    let mut d = Diag::new(v.span, format!("query options have no `{other}`"));
                    if let Some(s) = suggest(
                        other,
                        [
                            "where", "orderBy", "limit", "offset", "columns", "with", "locale", "deleted",
                        ],
                    ) {
                        d = d.help(format!("did you mean `{s}`?"));
                    }
                    return Err(d);
                }
            };
            parts.push(format!("{} => {php}", php_str(k)));
        }
        if let (Some(picked), Ty::Obj(fields)) = (&columns_pick, &row)
            && !picked.is_empty()
        {
            row = Ty::Obj(
                fields
                    .iter()
                    .filter(|(k, _)| picked.contains(k))
                    .map(|(k, v)| (k.clone(), v.clone()))
                    .collect(),
            );
        }
        for (rel, nested) in with_rels {
            row = match rel.strip_prefix('\u{0}') {
                // A media column populated in place.
                Some(col) => match row {
                    Ty::Obj(mut f) => {
                        f.insert(col.to_string(), (nested, false));
                        Ty::Obj(f)
                    }
                    other => other,
                },
                None => types::with_relations(self.schema, table, row, &rel, nested),
            };
        }
        Ok((format!("[{}]", parts.join(", ")), row))
    }

    fn with_opts(&mut self, table: &str, e: &Expr) -> Result<(String, Vec<(String, Ty)>)> {
        let ExprKind::Object(props) = &e.kind else {
            return err(e.span, "`with` must be an object like `{ location: true }`");
        };
        let mut parts = Vec::new();
        let mut rels = Vec::new();
        for p in props {
            let Prop::KV(PropKey::Static(rel), v) = p else {
                return err(e.span, "`with` keys must be relation names");
            };
            if let Some(col) = self.schema.collections[table].columns.get(rel)
                && matches!(col.ty, ColType::Media | ColType::MediaList | ColType::File)
            {
                if !matches!(v.kind, ExprKind::Bool(true)) {
                    return err(v.span, format!("`with.{rel}` loads the media or file row; use `true`"));
                }
                parts.push(format!("{} => true", php_str(rel)));
                let m = types::media_row();
                let t = match col.ty {
                    ColType::MediaList => Ty::Array(Box::new(m)),
                    // The id stays an id for a visitor the bucket's read rule refuses.
                    ColType::File => Ty::union([types::file_row(), Ty::Num]),
                    _ => m,
                };
                rels.push((format!("\u{0}{rel}"), if col.not_null { t } else { t.nullable() }));
                continue;
            }
            let r = self.check_relation(table, rel, v.span)?.clone();
            let target = self.schema.collections[&r.collection].key.clone();
            self.uses("read", target, v.span);
            self.route_dep(RouteDependency::Relation {
                collection: table.to_string(),
                field: rel.clone(),
                target: r.collection.clone(),
            });
            match &v.kind {
                ExprKind::Bool(true) => {
                    parts.push(format!("{} => true", php_str(rel)));
                    rels.push((rel.clone(), types::row(self.schema, &r.collection)));
                }
                ExprKind::Object(_) => {
                    let (php, t) = self.query_opts(&r.collection, v, r.kind == RelKind::Many)?;
                    parts.push(format!("{} => {php}", php_str(rel)));
                    rels.push((rel.clone(), t));
                }
                _ => return err(v.span, "`with` values must be `true` or nested options"),
            }
        }
        Ok((format!("[{}]", parts.join(", ")), rels))
    }

    fn order_by(&mut self, table: &str, e: &Expr) -> Result<String> {
        let ExprKind::Object(props) = &e.kind else {
            return err(e.span, "`orderBy` must be an object like `{ name: \"asc\" }`");
        };
        let mut parts = Vec::new();
        for p in props {
            let Prop::KV(PropKey::Static(col), dir) = p else {
                return err(e.span, "`orderBy` keys must be column names");
            };
            let c = self.check_column(table, col, dir.span)?;
            if c.ty.is_json_kind() {
                return err(dir.span, "`orderBy` isn't supported on JSON columns");
            }
            if c.ty.is_list_kind() {
                return err(dir.span, "`orderBy` isn't supported on list columns");
            }
            self.queried.insert((table.to_string(), col.to_string()));
            let coll = &self.schema.collections[table];
            if coll.editor && coll.content.as_deref() == Some(col.as_str()) {
                return err(
                    dir.span,
                    format!("`orderBy` on `{col}` isn't supported on editor collections"),
                );
            }
            match &dir.kind {
                ExprKind::Str(d) if d == "asc" || d == "desc" => {
                    parts.push(format!("{} => {}", php_str(col), php_str(d)))
                }
                _ => return err(dir.span, "sort direction must be \"asc\" or \"desc\""),
            }
        }
        Ok(format!("[{}]", parts.join(", ")))
    }

    fn check_column(&self, table: &str, col: &str, span: Span) -> Result<&crate::schema::Column> {
        let c = &self.schema.collections[table];
        c.columns.get(col).ok_or_else(|| {
            let mut d = Diag::new(span, format!("\"{table}\" has no column `{col}`"));
            if let Some(s) = suggest(col, c.columns.keys().map(String::as_str)) {
                d = d.help(format!("did you mean `{s}`?"));
            }
            d
        })
    }

    fn check_relation(&self, table: &str, rel: &str, span: Span) -> Result<&crate::schema::Relation> {
        let c = &self.schema.collections[table];
        c.relations.get(rel).ok_or_else(|| {
            let mut d = Diag::new(span, format!("\"{table}\" has no relation `{rel}`"));
            if let Some(s) = suggest(rel, c.relations.keys().map(String::as_str)) {
                d = d.help(format!("did you mean `{s}`?"));
            } else {
                d = d.help("define it in defineRelations()");
            }
            d
        })
    }

    /// A `where` filter. Literal objects are checked against the schema; other expressions must be typed objects.
    fn filter(&mut self, table: &str, e: &Expr, allow_relations: bool) -> Result<String> {
        let ExprKind::Object(props) = &e.kind else {
            let v = self.expr(e)?;
            if !matches!(v.ty.non_null(), Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_)) {
                return err(e.span, format!("a filter must be an object, not {}", v.ty.describe()));
            }
            return Ok(v.php);
        };
        let mut parts = Vec::new();
        for p in props {
            let Prop::KV(PropKey::Static(k), v) = p else {
                return err(e.span, "filter keys must be plain names");
            };
            let php = match k.as_str() {
                "OR" | "AND" => {
                    let ExprKind::Array(items) = &v.kind else {
                        return err(v.span, format!("`{k}` takes an array of filters"));
                    };
                    let mut subs = Vec::new();
                    for it in items {
                        let ArrEl::Item(x) = it else {
                            return err(v.span, "spread isn't supported here");
                        };
                        subs.push(self.filter(table, x, allow_relations)?);
                    }
                    format!("[{}]", subs.join(", "))
                }
                "NOT" => self.filter(table, v, allow_relations)?,
                name => {
                    let c = &self.schema.collections[table];
                    // A `ref()` field is both the id column and the relation: an object of other
                    // than field operators filters through the relation.
                    let through = c.relations.contains_key(name)
                        && (!c.columns.contains_key(name)
                            || matches!(&v.kind, ExprKind::Object(ps) if !ps.is_empty() && ps.iter().any(|p| !matches!(p, Prop::KV(PropKey::Static(k), _) if FILTER_OPS.contains(&k.as_str())))));
                    if let Some(col) = c.columns.get(name).filter(|_| !through) {
                        let col = col.clone();
                        let editor = c.editor;
                        self.queried.insert((table.to_string(), name.to_string()));
                        self.field_filter(&col, v, editor)?
                    } else if c.relations.contains_key(name) {
                        if !allow_relations {
                            return err(v.span, "relation filters only work in findMany/findFirst");
                        }
                        let target = c.relations[name].collection.clone();
                        let key = self.schema.collections[&target].key.clone();
                        self.uses("read", key, v.span);
                        self.route_dep(RouteDependency::Relation {
                            collection: table.to_string(),
                            field: name.to_string(),
                            target: target.clone(),
                        });
                        match &v.kind {
                            ExprKind::Bool(true) => "true".to_string(),
                            _ => self.filter(&target, v, true)?,
                        }
                    } else {
                        let mut d = Diag::new(v.span, format!("\"{table}\" has no column or relation `{name}`"));
                        let names: Vec<&str> = c.columns.keys().chain(c.relations.keys()).map(String::as_str).collect();
                        if let Some(s) = suggest(name, names) {
                            d = d.help(format!("did you mean `{s}`?"));
                        }
                        return Err(d);
                    }
                }
            };
            parts.push(format!("{} => {php}", php_str(k)));
        }
        Ok(format!("[{}]", parts.join(", ")))
    }

    /// `editor`: the collection is post-backed on WordPress (§3.5.1 limits what can be filtered).
    fn field_filter(&mut self, col: &crate::schema::Column, e: &Expr, editor: bool) -> Result<String> {
        let spread_meta = |op: &str, span: Span| -> Result<()> {
            if editor && col.ty.is_structured() {
                return err_help(
                    span,
                    format!(
                        "`{op}` on `{}` isn't supported on editor collections; filter on a scalar column",
                        col.name
                    ),
                    "on WordPress this value is spread over many postmeta rows; use isNull/isNotNull, or keep this data in a table()",
                );
            }
            Ok(())
        };
        let col_ty = col_value_ty(col);
        let is_json = col.ty.is_json_kind();
        let is_list = col.ty.is_list_kind();
        // `{ tags: ["a"] }` / `{ seo: {...} }`: a whole value, compared with `eq`.
        let whole_value = match &e.kind {
            // `{}` on a json() column is the empty object to compare with, not an empty operator map.
            ExprKind::Object(props) => {
                is_json
                    && (props.is_empty()
                        || !props
                            .iter()
                            .all(|p| matches!(p, Prop::KV(PropKey::Static(k), _) if FILTER_OPS.contains(&k.as_str()))))
            }
            ExprKind::Array(_) => is_list || is_json,
            _ => true,
        };
        if whole_value {
            let v = self.expr(e)?;
            let v = self.finish_value(v, e.span)?;
            if !assignable(&v.ty, &col_ty.clone().nullable()) {
                return err(
                    e.span,
                    format!(
                        "`{}` is {}, but this is {}",
                        col.name,
                        col_ty.describe(),
                        v.ty.describe()
                    ),
                );
            }
            if v.ty != Ty::Null {
                spread_meta("eq", e.span)?;
            }
            if is_list && !matches!(&e.kind, ExprKind::Array(a) if a.is_empty()) && v.ty != Ty::Null {
                return err_help(
                    e.span,
                    "`eq` isn't supported on list columns; use `has`",
                    format!("write `{{ {}: {{ has: ... }} }}`", col.name),
                );
            }
            return Ok(self.filter_value(col, &v));
        }
        let ExprKind::Object(props) = &e.kind else {
            unreachable!("non-objects are whole values")
        };
        let mut parts = Vec::new();
        for p in props {
            let Prop::KV(PropKey::Static(op), v) = p else {
                return err(e.span, "filter operators must be plain names");
            };
            if (is_json || is_list) && !matches!(op.as_str(), "isNull" | "isNotNull" | "NOT" | "OR" | "AND") {
                let allowed = if is_json {
                    matches!(op.as_str(), "eq" | "ne")
                } else {
                    op == "has" || (op == "eq" && matches!(&v.kind, ExprKind::Array(a) if a.is_empty()))
                };
                if !allowed && FILTER_OPS.contains(&op.as_str()) {
                    return Err(if is_json {
                        Diag::new(v.span, format!("`{op}` isn't supported on JSON columns"))
                    } else {
                        Diag::new(v.span, format!("`{op}` isn't supported on list columns; use `has`"))
                    });
                }
            }
            if matches!(op.as_str(), "eq" | "ne") && !matches!(v.kind, ExprKind::Null | ExprKind::Undefined) {
                spread_meta(op, v.span)?;
            }
            let php = match op.as_str() {
                "eq" | "ne" | "gt" | "gte" | "lt" | "lte" => {
                    let x = self.expr(v)?;
                    let x = self.finish_value(x, v.span)?;
                    let want = if matches!(col.ty, ColType::Timestamp | ColType::Date) {
                        Ty::union([Ty::Str, Ty::Num, Ty::Date])
                    } else {
                        col_ty.clone()
                    };
                    let want = if matches!(op.as_str(), "eq" | "ne") {
                        want.nullable()
                    } else {
                        want
                    };
                    if !assignable(&x.ty, &want) {
                        return err(
                            v.span,
                            format!(
                                "`{}` is {}, but this is {}",
                                col.name,
                                col_ty.describe(),
                                x.ty.describe()
                            ),
                        );
                    }
                    self.filter_value(col, &x)
                }
                "has" => {
                    let Ty::Array(el) = &col_ty else {
                        return err(v.span, "`has` is only supported on list columns");
                    };
                    let x = self.expr(v)?;
                    let x = self.finish_value(x, v.span)?;
                    if !assignable(&x.ty, el) {
                        return err(
                            v.span,
                            format!(
                                "`{}` holds {}, but this is {}",
                                col.name,
                                el.describe(),
                                x.ty.describe()
                            ),
                        );
                    }
                    x.php
                }
                "in" | "notIn" => {
                    let x = self.expr(v)?;
                    if !matches!(
                        x.ty.non_null(),
                        Ty::Array(_) | Ty::NonEmptyArray(_) | Ty::Tuple(_) | Ty::ArrayLiteral(_)
                    ) {
                        return err(v.span, format!("`{op}` takes an array"));
                    }
                    x.php
                }
                "like" | "ilike" | "notLike" | "notIlike" => {
                    let x = self.expr(v)?;
                    if !x.ty.is_str() {
                        return err(v.span, format!("`{op}` takes a string pattern"));
                    }
                    x.php
                }
                "isNull" | "isNotNull" => match v.kind {
                    ExprKind::Bool(true) => "true".into(),
                    _ => return err(v.span, format!("`{op}` takes `true`")),
                },
                "NOT" => self.field_filter(col, v, editor)?,
                "OR" | "AND" => {
                    let ExprKind::Array(items) = &v.kind else {
                        return err(v.span, format!("`{op}` takes an array"));
                    };
                    let mut subs = Vec::new();
                    for it in items {
                        let ArrEl::Item(x) = it else {
                            return err(v.span, "spread isn't supported here");
                        };
                        subs.push(self.field_filter(col, x, editor)?);
                    }
                    format!("[{}]", subs.join(", "))
                }
                other => {
                    let mut d = Diag::new(v.span, format!("unknown filter operator `{other}`"));
                    if let Some(s) = suggest(other, FILTER_OPS.iter().copied()) {
                        d = d.help(format!("did you mean `{s}`?"));
                    }
                    return Err(d);
                }
            };
            parts.push(format!("{} => {php}", php_str(op)));
        }
        Ok(format!("[{}]", parts.join(", ")))
    }

    /// Filter values for timestamp/date columns accept Dates (epoch ms): convert to the stored form.
    fn filter_value(&self, col: &crate::schema::Column, v: &Out) -> String {
        match (col.ty, &v.ty) {
            (ColType::Timestamp, Ty::Date) => format!("\\SpacePress\\Js::iso(({})->milliseconds)", v.php),
            (ColType::Date, Ty::Date) => format!("\\substr(\\SpacePress\\Js::iso(({})->milliseconds), 0, 10)", v.php),
            (ColType::Timestamp, Ty::Num | Ty::NumLit(_) | Ty::FreshNumLit(_)) => {
                format!("\\SpacePress\\Js::iso({})", v.php)
            }
            (ColType::Date, Ty::Num | Ty::NumLit(_) | Ty::FreshNumLit(_)) => {
                format!("\\substr(\\SpacePress\\Js::iso({}), 0, 10)", v.php)
            }
            _ => v.php.clone(),
        }
    }

    /// `db.globals.<key>.get()` / `.update(patch)`: trusted, like `db.query`.
    fn file_bucket_call(&mut self, bucket: &str, m: &str, args: &[ArrEl], span: Span, m_span: Span) -> Result<Out> {
        const METHODS: [&str; 3] = ["get", "readText", "readBase64"];
        if !METHODS.contains(&m) {
            let mut d = Diag::new(m_span, format!("file buckets have no method `{m}`"));
            if let Some(s) = suggest(m, METHODS) {
                d = d.help(format!("did you mean `{s}`?"));
            } else {
                d = d.help("use get(id), readText(id) or readBase64(id)");
            }
            return Err(d);
        }
        if self.fx().db_mode.is_restricted() {
            return Err(Diag::new(
                span,
                "access rules can't read private files; put that in a hook, action or job",
            )
            .code(crate::diag::Code::AccessQuery)
            .help("read file contents from a hook, query, mutation, route or background job"));
        }
        self.uses("read", format!("files.{bucket}"), m_span);
        self.route_opaque(format!("files.{bucket}.{m}"));
        if args.len() != 1 {
            return err_help(
                span,
                format!("`{bucket}.{m}()` takes one file id"),
                format!("write `await {bucket}.{m}(fileId)`"),
            );
        }
        let id_expr = self.arg(args, 0, span, "a file id")?;
        let id = self.expr(id_expr)?;
        let id = self.finish_value(id, id_expr.span)?;
        if !assignable(&id.ty, &Ty::Num) {
            return err(
                id_expr.span,
                format!("`{bucket}.{m}` needs a file id (number), not {}", id.ty.describe()),
            );
        }
        let (php, ty) = match m {
            "get" => {
                let mut fields = IndexMap::new();
                fields.insert("id".to_string(), (Ty::Num, false));
                fields.insert("bucket".to_string(), (Ty::Str, false));
                fields.insert("filename".to_string(), (Ty::Str, false));
                fields.insert("mime".to_string(), (Ty::Str, false));
                fields.insert("size".to_string(), (Ty::Num, false));
                fields.insert("ownerId".to_string(), (Ty::Num.nullable(), false));
                fields.insert("createdAt".to_string(), (Ty::Str, false));
                fields.insert("url".to_string(), (Ty::Str, false));
                (
                    format!(
                        "\\SpacePress\\Media\\Files::getOrNull({}, (int) ({}))",
                        php_str(bucket),
                        id.php
                    ),
                    Ty::Obj(fields).nullable(),
                )
            }
            "readText" => (
                format!(
                    "\\SpacePress\\Media\\Files::readText({}, (int) ({}))",
                    php_str(bucket),
                    id.php
                ),
                Ty::Str,
            ),
            "readBase64" => (
                format!(
                    "\\SpacePress\\Media\\Files::readBase64({}, (int) ({}))",
                    php_str(bucket),
                    id.php
                ),
                Ty::Str,
            ),
            _ => unreachable!(),
        };
        Ok(self.settled_promise(php, ty))
    }

    fn db_global_call(&mut self, name: &str, cap: types::DbCap, m: &str, args: &[ArrEl], m_span: Span) -> Result<Out> {
        if m == "update" && (!cap.allows_write() || !self.fx().db_mode.allows_write()) {
            let msg = if !self.fx().db_mode.allows_write() {
                "access rules can't write to the database; put that in a hook or mutation"
            } else {
                "this context has a read-only `db`: globals can't be updated here"
            };
            return Err(Diag::new(m_span, msg)
                .code(crate::diag::Code::AccessQuery)
                .help(format!(
                    "read globals with `await db.{name}.get()`, and move updates into a `mutation()`, hook, job, or route"
                )));
        }
        self.uses(
            if m == "update" { "write" } else { "read" },
            format!("globals.{name}"),
            m_span,
        );
        if m == "update" {
            self.writes(m_span, "updates a global");
        }
        if m == "get" {
            self.route_dep(RouteDependency::Global {
                name: name.to_string(),
                fields: self.schema.globals[name].fields.keys().cloned().collect(),
            });
        } else {
            self.route_opaque(format!("db.{name}.{m}"));
        }
        let trusted = if cap.is_system() { "true" } else { "false" };
        // Typed like collection rows: `json<T>()` fields read and write as T.
        let row = types::columns_row(&self.schema.globals[name].fields, &types::json_ty);
        let php = match (m, args) {
            ("get", []) => format!("\\SpacePress\\Seam::globalGet({}, {trusted})", php_str(name)),
            ("update", [ArrEl::Item(patch)]) => {
                let v = self.expr(patch)?;
                let v = self.finish_value(v, patch.span)?;
                let want = types::storage_input(types::partial(row.clone()));
                if !assignable(&v.ty, &want) {
                    if let (Ty::Obj(have) | Ty::ObjLiteral(have), Ty::Obj(need)) = (&v.ty, &want) {
                        for (k, (t, _)) in have {
                            match need.get(k) {
                                None => return Err(self.no_field(&want, k, patch.span)),
                                Some((nt, _)) if !assignable(t, nt) => {
                                    return err(
                                        patch.span,
                                        format!("`{k}` must be {}, not {}", nt.describe(), t.describe()),
                                    );
                                }
                                _ => {}
                            }
                        }
                    }
                    return err(
                        patch.span,
                        format!(
                            "{} doesn't fit global \"{name}\" ({})",
                            v.ty.describe(),
                            want.describe()
                        ),
                    );
                }
                format!(
                    "\\SpacePress\\Seam::globalUpdate({}, {}, {trusted})",
                    php_str(name),
                    v.php
                )
            }
            ("get", _) => return err(m_span, "`get()` takes no arguments"),
            ("update", _) => return err(m_span, "`update()` takes one patch object"),
            _ => {
                return err_help(
                    m_span,
                    format!("`db.{name}` has no method `{m}`"),
                    "use get() or update(patch)",
                );
            }
        };
        Ok(self.settled_promise(php, row))
    }

    /// Insert values / update patch: literal objects are checked field by field.
    fn write_values(&mut self, table: &str, e: &Expr, insert: bool) -> Result<String> {
        if let ExprKind::Array(items) = &e.kind
            && insert
        {
            let mut rows = Vec::new();
            for it in items {
                let ArrEl::Item(x) = it else {
                    return err(e.span, "spread isn't supported here");
                };
                rows.push(self.write_values(table, x, true)?);
            }
            return Ok(format!("[{}]", rows.join(", ")));
        }
        let v = self.expr(e)?;
        let v = self.finish_value(v, e.span)?;
        let key = self.schema.collections[table].key.clone();
        let fields: Vec<String> = match v.ty.non_null() {
            Ty::Obj(f) | Ty::ObjLiteral(f) => f.keys().cloned().collect(),
            Ty::Array(el) | Ty::NonEmptyArray(el) => match *el {
                Ty::Obj(f) | Ty::ObjLiteral(f) => f.keys().cloned().collect(),
                _ => vec!["*".into()],
            },
            Ty::Tuple(ts) | Ty::ArrayLiteral(ts) => ts
                .iter()
                .flat_map(|t| match t {
                    Ty::Obj(f) | Ty::ObjLiteral(f) => f.keys().cloned().collect(),
                    _ => vec!["*".to_string()],
                })
                .collect(),
            _ => vec!["*".into()],
        };
        for field in fields {
            self.uses("write", format!("{key}.{field}"), e.span);
        }
        let want = if insert {
            types::insert(self.schema, table)
        } else {
            types::partial(types::insert(self.schema, table))
        };
        let want = types::storage_input(want);
        let ok = match (&v.ty, insert) {
            (Ty::Array(el) | Ty::NonEmptyArray(el), true) => assignable(el, &want),
            (t, _) => assignable(t, &want),
        };
        if !ok {
            // Point at the exact field when we can.
            if let (Ty::Obj(have) | Ty::ObjLiteral(have), Ty::Obj(need)) = (&v.ty, &want) {
                for (k, (t, _)) in have {
                    match need.get(k) {
                        None => return Err(self.no_field(&want, k, e.span)),
                        Some((nt, _)) if !assignable(t, nt) => {
                            return err(e.span, format!("`{k}` must be {}, not {}", nt.describe(), t.describe()));
                        }
                        _ => {}
                    }
                }
                for (k, (_, optional)) in need {
                    if !optional && !have.contains_key(k) {
                        return err(e.span, format!("missing required field `{k}`"));
                    }
                }
            }
            return err(
                e.span,
                format!("{} doesn't fit \"{table}\" ({})", v.ty.describe(), want.describe()),
            );
        }
        Ok(v.php)
    }
}

/// The host of a source-written HTTPS URL or a built-in URL constructed from literals.
pub(super) fn static_host(e: &Expr, is_builtin_url: impl FnOnce(&Expr) -> bool) -> Option<String> {
    let complete = matches!(e.kind, ExprKind::Str(_));
    let prefix = match &e.kind {
        ExprKind::Str(s) => s.clone(),
        ExprKind::Template(quasis, _) => quasis.first()?.clone(),
        ExprKind::Binary(BinOp::Add, left, _) => {
            let mut left = left;
            while let ExprKind::Binary(BinOp::Add, l, _) = &left.kind {
                left = l;
            }
            match &left.kind {
                ExprKind::Str(s) => s.clone(),
                ExprKind::Template(quasis, _) => quasis.first()?.clone(),
                _ => return None,
            }
        }
        ExprKind::As(inner, _) | ExprKind::NonNull(inner) => return static_host(inner, is_builtin_url),
        ExprKind::New { callee, args, .. } if is_builtin_url(callee) => {
            let literal = |arg: &ArrEl| match arg {
                ArrEl::Item(Expr {
                    kind: ExprKind::Str(s), ..
                }) => Some(s.clone()),
                _ => None,
            };
            let (input, base) = match args.as_slice() {
                [input] => (literal(input)?, None),
                [input, base] => (literal(input)?, Some(url::Url::parse(&literal(base)?).ok()?)),
                _ => return None,
            };
            // Even a literal path can name a different authority (`//other.example/path`).
            let url = url::Url::options().base_url(base.as_ref()).parse(&input).ok()?;
            if url.scheme() != "https" || !url.username().is_empty() || url.password().is_some() {
                return None;
            }
            return Some(
                url.host_str()?
                    .trim_matches(['[', ']'])
                    .trim_end_matches('.')
                    .to_ascii_lowercase(),
            );
        }
        _ => return None,
    };
    let rest = prefix
        .get(..8)
        .filter(|p| p.eq_ignore_ascii_case("https://"))
        .map(|_| &prefix[8..])?;
    let end = rest.find(['/', '?', '#']).or(complete.then_some(rest.len()))?;
    let authority = &rest[..end];
    if authority.is_empty() || authority.contains('@') {
        return None;
    }
    // A bracketed IPv6 literal holds colons of its own; only a port follows the bracket.
    let host = match authority.strip_prefix('[') {
        Some(rest) => rest.split_once(']')?.0,
        None => authority
            .rsplit_once(':')
            .filter(|(_, port)| port.chars().all(|c| c.is_ascii_digit()))
            .map_or(authority, |(h, _)| h),
    };
    // The same normalization `SpacePress\Fetch::target` applies before comparing hosts.
    Some(host.trim_end_matches('.').to_ascii_lowercase())
}

#[cfg(test)]
mod tests {
    use super::{Compiler, static_host};
    use crate::diag::{Diag, Span};
    use crate::ir::{ArrEl, Expr, ExprKind};
    use crate::schema::RouteDependency;

    #[test]
    fn locked_hosts_normalize_like_the_runtime_fetch_check() {
        let host = |url: &str| {
            static_host(
                &Expr {
                    kind: ExprKind::Str(url.to_string()),
                    span: Span::NONE,
                },
                |_| false,
            )
        };
        assert_eq!(
            host("https://[2606:4700:4700::1111]/").as_deref(),
            Some("2606:4700:4700::1111")
        );
        assert_eq!(
            host("https://[2606:4700::1111]:8443/x").as_deref(),
            Some("2606:4700::1111")
        );
        assert_eq!(
            host("https://API.Example.com.:8443/v1").as_deref(),
            Some("api.example.com")
        );
        assert_eq!(host("https://api.example.com").as_deref(), Some("api.example.com"));
        assert_eq!(host("https://user@api.example.com/"), None);
    }

    #[test]
    fn literal_url_constructors_lock_the_resolved_https_host() {
        let expr = |kind| Expr { kind, span: Span::NONE };
        let new_url = |input: ExprKind, base: Option<&str>, builtin: bool| {
            let args = std::iter::once(input)
                .chain(base.map(|s| ExprKind::Str(s.into())))
                .map(|kind| ArrEl::Item(expr(kind)))
                .collect();
            static_host(
                &expr(ExprKind::New {
                    callee: Box::new(expr(ExprKind::Ident("URL".into()))),
                    args,
                    type_args: vec![],
                }),
                |_| builtin,
            )
        };
        let base = Some("https://API.Example.com.:8443/v1/");
        assert_eq!(
            new_url(ExprKind::Str("item".into()), base, true).as_deref(),
            Some("api.example.com")
        );
        assert_eq!(
            new_url(ExprKind::Str("//other.example/a".into()), base, true).as_deref(),
            Some("other.example")
        );
        assert_eq!(
            new_url(ExprKind::Str("http://other.example/a".into()), base, true),
            None
        );
        assert_eq!(new_url(ExprKind::Ident("input".into()), base, true), None);
        assert_eq!(
            new_url(ExprKind::Str("https://other.example/a".into()), None, false),
            None
        );
    }

    #[test]
    fn refused_speculative_build_discards_nested_usage_records() {
        let project = tempfile::tempdir().unwrap();
        let entry = project.path().join("spacepress.config.ts");
        std::fs::write(
            &entry,
            r#"import { defineConfig } from "spacepress"; export default defineConfig({ name: "usage-test" });"#,
        )
        .unwrap();
        let program = crate::loader::load(&entry).unwrap();
        let mut evaluator = crate::eval::Evaluator::new(&program);
        let config = evaluator.run().unwrap();
        let mut extracted = crate::extract::extract(&config, &mut evaluator, Span::NONE, "usage-test").unwrap();
        extracted.schema.app = Some(Default::default());
        let mut compiler = Compiler::new(&extracted.schema, &mut evaluator, &extracted, &program);
        compiler.abilities.personal.insert("app/private".into());
        compiler.current = "root".into();
        compiler.uses("abilities", "app/kept", Span::NONE);
        compiler.calls.entry("root".into()).or_default().insert("kept".into());
        compiler.route_opaque("kept");

        let refused = compiler.attempt::<()>(|this| {
            this.attempt(|nested| {
                nested.uses("abilities", "app/private", Span::NONE);
                nested.route_private();
                nested.route_opaque("discarded");
                nested.route_effects.literal_markup.insert("root".into());
                nested
                    .calls
                    .entry("root".into())
                    .or_default()
                    .insert("discarded".into());
                Ok(())
            })?;
            Err(Diag::new(Span::NONE, "speculative build refused"))
        });
        assert!(refused.is_err());

        compiler
            .attempt(|this| {
                this.uses("abilities", "app/accepted", Span::NONE);
                this.route_opaque("accepted");
                this.calls.entry("root".into()).or_default().insert("accepted".into());
                Ok(())
            })
            .unwrap();
        assert_eq!(compiler.calls["root"], ["kept".into(), "accepted".into()].into());
        assert_eq!(
            compiler.ability_calls["root"],
            ["app/kept".into(), "app/accepted".into()].into()
        );
        assert!(!compiler.personal.contains("root"));
        assert!(!compiler.route_effects.private.contains("root"));
        assert!(!compiler.route_effects.literal_markup.contains("root"));
        assert_eq!(
            compiler.route_effects.dependencies["root"],
            [RouteDependency::opaque("kept"), RouteDependency::opaque("accepted")].into()
        );
    }
}

const FILTER_OPS: &[&str] = &[
    "eq",
    "ne",
    "gt",
    "gte",
    "lt",
    "lte",
    "in",
    "notIn",
    "like",
    "ilike",
    "notLike",
    "notIlike",
    "isNull",
    "isNotNull",
    "has",
    "NOT",
    "OR",
    "AND",
];

fn col_value_ty(c: &crate::schema::Column) -> Ty {
    match c.ty {
        ColType::Json => Ty::Unknown,
        _ => types::col_base(c, &|_| Ty::Unknown, false),
    }
}

fn obj_values_ty(t: Option<&Ty>) -> Ty {
    match t.map(Ty::non_null) {
        Some(Ty::Obj(f) | Ty::ObjLiteral(f)) => Ty::union(f.values().map(|(t, _)| t.clone())),
        Some(Ty::Map(t)) => *t,
        _ => Ty::Unknown,
    }
}

/// `.` binds tighter than `+`/`-`... in PHP 8 they're equal-precedence-ish; parenthesize non-trivial parts.
fn pad(n: usize) -> String {
    "\t".repeat(n)
}

/// The function expression a declaration's whole initializer evaluates to, through type-only
/// wrappers. Evaluating it runs none of its body, so nothing inside can run before the binding
/// holds it. A named function expression is lowered to `(() => { function name() {} return
/// name; })()`, which only declares and returns the function, so it counts too.
fn function_initializer(init: &Expr) -> Option<&Rc<Func>> {
    match &init.kind {
        ExprKind::Func(f) => Some(f),
        ExprKind::As(inner, _) | ExprKind::NonNull(inner) => function_initializer(inner),
        ExprKind::Call { callee, args, .. } if args.is_empty() => {
            let ExprKind::Func(wrapper) = &callee.kind else {
                return None;
            };
            let FnBody::Block(body) = &wrapper.body else {
                return None;
            };
            match (
                wrapper.params.is_empty() && !wrapper.is_async && !wrapper.is_generator,
                body.as_slice(),
            ) {
                (true, [Stmt::Func(f), Stmt::Return(Some(returned), _)]) if matches!((&f.name, &returned.kind), (Some(name), ExprKind::Ident(r)) if name == r) => {
                    Some(f)
                }
                _ => None,
            }
        }
        _ => None,
    }
}

fn require_initialized_local(name: &str, local: &Local, span: Span) -> Result<()> {
    if !local.initialized {
        return err_help(
            span,
            format!("`{name}` is referenced before its lexical declaration"),
            "initialize the lexical binding before reading it or creating a closure that captures it; a closure may capture its own binding only when it is the whole initializer, as in `const f = (n) => f(n - 1)`",
        );
    }
    Ok(())
}

fn php_function_base(name: &str) -> String {
    let safe: String = name
        .chars()
        .map(|c| if c.is_ascii_alphanumeric() || c == '_' { c } else { '_' })
        .collect();
    crate::schema::physical_name(&safe)
}

fn php_local_base(name: &str) -> String {
    if name == "this" {
        return "__sp_this".into();
    }
    let reserved = matches!(
        name,
        "GLOBALS" | "_SERVER" | "_GET" | "_POST" | "_FILES" | "_COOKIE" | "_SESSION" | "_REQUEST" | "_ENV"
    );
    let valid_start = name
        .bytes()
        .next()
        .is_some_and(|b| b.is_ascii_alphabetic() || b == b'_');
    if !reserved && valid_start && name.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'_') {
        let php = crate::schema::physical_name(name);
        if php != "this" {
            return php;
        }
    }
    let encoded = crate::hex(name);
    format!("__sp_local_{encoded}")
}

/// A number literal the compiler wrote (`5`, `-1`, `1.5`, `NAN`): its PHP is exactly the literal its
/// type names. A literal *type* alone proves nothing at run time (`JSON.parse(s) as 0` is typed `0`
/// and may hold null), so only such an operand skips the int/float check.
fn numeric_literal_php(v: &Out) -> bool {
    match v.ty {
        Ty::NumLit(n) | Ty::FreshNumLit(n) => v.php == php_number(n),
        _ => false,
    }
}

/// A plain PHP variable (`$x`, `$__t3`): reading it twice has no effect and gives the same value.
fn is_php_variable(php: &str) -> bool {
    php.strip_prefix('$')
        .is_some_and(|name| !name.is_empty() && name.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'_'))
}

/// Receiver and key must be stable reads: the checked fallback may evaluate them a second time.
fn stable_object_field(receiver: &str, key: &str) -> String {
    format!("({receiver}->p[{key}] ?? \\SpacePress\\Js::dataGet({receiver}, {key}))")
}

fn date_projection(ms: &str, method: &str, span: Span) -> Result<Out> {
    Ok(match method {
        "toISOString" => Out::atom(format!("\\SpacePress\\Js::iso({ms})"), Ty::Str),
        "toJSON" => Out::atom(format!("\\SpacePress\\Js::dateJSON({ms})"), Ty::Str.nullable()),
        "getTime" | "valueOf" => Out::atom(ms, Ty::Num),
        _ => {
            return err_help(
                span,
                format!("`Date.{method}` isn't supported"),
                "use getTime() or toISOString()",
            );
        }
    })
}

/// The PHP of a literal the compiler wrote: a quoted string, `true`/`false`, `null` or undefined.
fn literal_php(v: &Out) -> bool {
    let php = v.php.as_str();
    matches!(php, "true" | "false" | "null" | "\\SpacePress\\JsUndefined::Value")
        || ((php.starts_with('\'') || php.starts_with('"')) && matches!(v.ty, Ty::StrLit(_) | Ty::FreshStrLit(_)))
}

/// Comment text may include source paths or JavaScript identifiers.
fn php_doc_text(text: &str) -> String {
    text.replace("*/", "* /")
        .chars()
        .map(|c| if c.is_control() { ' ' } else { c })
        .collect()
}

fn php_lazy_assignment(target: &str, value: &str) -> String {
    format!(
        "/* phpcs:ignore Squiz.PHP.DisallowMultipleAssignments,WordPress.CodeAnalysis.AssignmentInTernaryCondition,Generic.CodeAnalysis.AssignmentInCondition -- Preserve lazy evaluation and a single operand read. */ {target} = {value}"
    )
}

fn php_function_doc(summary: &str, parameters: &str, returns: &str) -> String {
    let summary = php_doc_text(summary);
    let separator = if parameters.is_empty() { "" } else { " *\n" };
    format!("/**\n * {summary}\n *\n{parameters}{separator} * @return {returns} The compiled return value.\n */\n")
}

fn php_doc_type(t: &Ty, access_filter: bool) -> String {
    match t {
        // Access filters bypass JsObject construction, including declared object return types.
        Ty::Map(_) | Ty::Obj(_) | Ty::ObjLiteral(_) if access_filter => "array".to_string(),
        Ty::Null => "null".to_string(),
        // A TypeScript void function returns the runtime undefined sentinel.
        Ty::Undefined | Ty::Void => "\\SpacePress\\JsUndefined".to_string(),
        Ty::Never => "never".to_string(),
        Ty::Fn(..) => "\\Closure".to_string(),
        Ty::Promise(_) => "\\SpacePress\\JsPromise".to_string(),
        Ty::Union(parts) => {
            let mut types = Vec::new();
            for part in parts {
                for ty in php_doc_type(part, access_filter).split('|') {
                    if ty == "mixed" {
                        return "mixed".to_string();
                    }
                    if !types.iter().any(|seen| seen == ty) {
                        types.push(ty.to_string());
                    }
                }
            }
            types.join("|")
        }
        _ => {
            let hint = php_hint(t);
            if hint.is_empty() { "mixed" } else { hint.trim() }.to_string()
        }
    }
}

fn php_hint(t: &Ty) -> &'static str {
    match t {
        Ty::Instance(..) => "\\SpacePress\\JsObject ",
        Ty::Class(_) => "\\SpacePress\\JsClass ",
        Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_) => "\\SpacePress\\JsObject ",
        Ty::Array(_) | Ty::NonEmptyArray(_) | Ty::Tuple(_) | Ty::ArrayLiteral(_) => "\\SpacePress\\JsArray ",
        t if t.is_nullable() && matches!(t.non_null(), Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_)) => {
            "\\SpacePress\\JsObject|\\SpacePress\\JsUndefined|null "
        }
        t if t.is_nullable()
            && matches!(
                t.non_null(),
                Ty::Array(_) | Ty::NonEmptyArray(_) | Ty::Tuple(_) | Ty::ArrayLiteral(_)
            ) =>
        {
            "\\SpacePress\\JsArray|\\SpacePress\\JsUndefined|null "
        }
        t if t.is_str() => "string ",
        t if t.is_bool() => "bool ",
        Ty::Num | Ty::NumLit(_) | Ty::FreshNumLit(_) => "int|float ",
        _ => "",
    }
}

fn ty_of_data(value: &Value) -> Ty {
    match value {
        Value::Null => Ty::Null,
        Value::Undef => Ty::Undefined,
        Value::Bool(b) => Ty::FreshBoolLit(*b),
        Value::Num(n) => Ty::FreshNumLit(*n),
        Value::Str(s) => Ty::FreshStrLit(s.to_string()),
        Value::Asset(_) => Ty::Str,
        Value::Array(a) => Ty::Array(Box::new(Ty::union(a.borrow().iter().map(ty_of_data)))),
        Value::Object(o) => Ty::Obj(
            o.borrow()
                .iter()
                .map(|(k, v)| (k.clone(), (ty_of_data(v), false)))
                .collect(),
        ),
        _ => unreachable!("validated captured data"),
    }
}

fn inferred_binding_type(t: &Ty, mutable: bool) -> Ty {
    match t {
        Ty::FreshNumLit(_) | Ty::FreshStrLit(_) | Ty::FreshBoolLit(_) if !mutable => t.clone(),
        Ty::Union(ts) => Ty::union(ts.iter().map(|t| inferred_binding_type(t, mutable))),
        _ => widen_fresh_literals(t),
    }
}

fn array_proven_nonempty(ty: &Ty) -> bool {
    match ty {
        Ty::NonEmptyArray(_) => true,
        Ty::Tuple(items) | Ty::ArrayLiteral(items) => !items.is_empty(),
        Ty::Union(parts) => !parts.is_empty() && parts.iter().all(array_proven_nonempty),
        _ => false,
    }
}

fn logical_result_type(op: LogOp, left: &Ty, right: &Ty) -> Ty {
    if op == LogOp::Nullish {
        return Ty::union([left.non_null(), right.clone()]);
    }
    let retain_truthy = op == LogOp::Or;
    let retained = truthiness_part(left, retain_truthy);
    if truthiness_part(left, !retain_truthy) == Ty::Never {
        retained
    } else {
        Ty::union([retained, right.clone()])
    }
}

/// A function value the compiler did not build itself, checked to be a JavaScript function before
/// it is called. The type checker says it is a function, but a type assertion or parsed JSON can
/// make it a string or an array at run time, and PHP would call the PHP function a string names
/// (`"system"`, `"SpacePress\\Db::..."`) with the arguments the program passes.
fn checked_function(f: Out) -> Out {
    Out::atom(format!("\\SpacePress\\Js::callback({})", f.php), f.ty)
}

/// The global `Boolean` read as a value: one shared closure that returns ToBoolean of its
/// first argument (docs/decisions/2026-11-10-boolean-global.md).
fn boolean_function() -> Out {
    Out::atom(
        "\\SpacePress\\Js::booleanFunction()",
        Ty::Fn(vec![Ty::Unknown], Box::new(Ty::Bool)),
    )
}

fn number_is_finite_function() -> Out {
    Out::atom(
        "\\SpacePress\\Js::numberIsFiniteFunction()",
        Ty::Fn(vec![Ty::Unknown], Box::new(Ty::Bool)),
    )
}

fn scalar_typeof_part(t: &Ty, target: &Ty, matches: bool) -> Ty {
    match t {
        Ty::Union(items) => Ty::union(items.iter().map(|t| scalar_typeof_part(t, target, matches))),
        Ty::Unknown | Ty::Dynamic if matches => target.clone(),
        Ty::Unknown | Ty::Dynamic => t.clone(),
        _ => {
            let hit = match target {
                Ty::Num => t.is_num(),
                Ty::Str => t.is_str(),
                Ty::Bool => t.is_bool(),
                _ => unreachable!("scalar typeof target"),
            };
            if hit == matches { t.clone() } else { Ty::Never }
        }
    }
}

fn truthiness_part(t: &Ty, truthy: bool) -> Ty {
    match t {
        Ty::Union(ts) => Ty::union(ts.iter().map(|t| truthiness_part(t, truthy))),
        Ty::Bool => Ty::BoolLit(truthy),
        Ty::Predicate(..) => Ty::BoolLit(truthy),
        Ty::BoolLit(value) | Ty::FreshBoolLit(value) if *value == truthy => t.clone(),
        Ty::BoolLit(_) | Ty::FreshBoolLit(_) => Ty::Never,
        Ty::NumLit(n) | Ty::FreshNumLit(n) if (*n != 0.0 && !n.is_nan()) != truthy => Ty::Never,
        Ty::NumLit(_) | Ty::FreshNumLit(_) => t.clone(),
        Ty::Null | Ty::Undefined | Ty::Void if truthy => Ty::Never,
        Ty::Null | Ty::Undefined | Ty::Void => t.clone(),
        Ty::Str if !truthy => Ty::StrLit(String::new()),
        Ty::StrLit(value) | Ty::FreshStrLit(value) if value.is_empty() == truthy => Ty::Never,
        // `0n` is falsy, so a bigint stays on both branches, like a number.
        Ty::Str | Ty::StrLit(_) | Ty::FreshStrLit(_) | Ty::Num | Ty::BigInt | Ty::Unknown | Ty::Dynamic | Ty::Never => {
            t.clone()
        }
        Ty::Arguments
        | Ty::Array(_)
        | Ty::NonEmptyArray(_)
        | Ty::Instance(..)
        | Ty::Class(_)
        | Ty::Tuple(_)
        | Ty::ArrayLiteral(_)
        | Ty::Obj(_)
        | Ty::ObjLiteral(_)
        | Ty::Map(_)
        | Ty::MapOf(..)
        | Ty::SetOf(_)
        | Ty::Iter(_)
        | Ty::AbortController
        | Ty::AbortSignal
        | Ty::Url
        | Ty::UrlParams
        | Ty::Fn(..)
        | Ty::Rest(_)
        | Ty::Promise(_)
        | Ty::Date
        | Ty::Intl(_)
        | Ty::Regex
        | Ty::Host(_)
        | Ty::Error
        | Ty::Html
        | Ty::Collection(_)
        | Ty::Db(_)
        | Ty::Kind(_, _)
        | Ty::KindRevisions(_, _)
        | Ty::DbGlobal(_, _)
        | Ty::Mail
        | Ty::Connectors
        | Ty::Once
        | Ty::Files
        | Ty::FileBucket(_) => {
            if truthy {
                t.clone()
            } else {
                Ty::Never
            }
        }
    }
}

fn defined_type(ty: &Ty) -> Ty {
    match ty {
        Ty::Union(items) => Ty::union(
            items
                .iter()
                .filter(|item| !matches!(item, Ty::Undefined | Ty::Void))
                .cloned(),
        ),
        Ty::Undefined | Ty::Void => Ty::Never,
        _ => ty.clone(),
    }
}

fn default_binding_type(ty: &Ty, default: &Ty, mutable: bool) -> Ty {
    let present = defined_type(ty);
    if assignable(default, &present) {
        present
    } else {
        Ty::union([present, inferred_binding_type(default, mutable)])
    }
}

fn replacement_parameters(ty: &Ty, pattern: Option<&str>, count: usize) -> Vec<Ty> {
    let mut params = vec![Ty::Str];
    if !ty.is_str() {
        let Some(pattern) = pattern else {
            // A runtime regex can supply any number of captures before the offset.
            params.resize(count.max(1), Ty::Unknown);
            return params;
        };
        let mut chars = pattern.chars().peekable();
        let mut in_class = false;
        while let Some(c) = chars.next() {
            match c {
                '\\' => {
                    chars.next();
                }
                '[' => in_class = true,
                ']' => in_class = false,
                '(' if !in_class => {
                    let mut tail = chars.clone();
                    let captures = tail.next() != Some('?')
                        || (tail.next() == Some('<') && !matches!(tail.next(), Some('=' | '!')));
                    if captures {
                        params.push(Ty::union([Ty::Str, Ty::Undefined]));
                    }
                }
                _ => {}
            }
        }
    }
    params.extend([Ty::Num, Ty::Str]);
    params
}

fn removed_db_api(prop: &str, span: Span) -> Option<Diag> {
    let (replacement, help) = match prop {
        "query" => (
            "use `db.<kind>.list(...)` or `db.<kind>.get(...)` instead",
            "replace `db.query.<kind>.findMany({ where, orderBy })` with `await db.<kind>.list({ where, orderBy })`, and `.findFirst({ where, orderBy })` with `(await db.<kind>.list({ where, orderBy, limit: 1 }))[0]`; `await db.<kind>.get(id)` or `.get({ slug })` looks a row up by id or a unique field",
        ),
        "globals" => (
            "use `db.<global>.get()` or `db.<global>.update(patch)` instead",
            "globals live directly on `db`: use `await db.<global>.get()` / `.update(patch)`",
        ),
        "insert" => (
            "use `db.<kind>.create(data)` instead",
            "replace `db.insert(<kind>).values(data)` with `await db.<kind>.create(data)`",
        ),
        "update" => (
            "use `db.<kind>.update(id, patch)` instead",
            "replace `db.update(<kind>).set(patch)...` with `await db.<kind>.update(id, patch)`",
        ),
        "delete" => (
            "use `db.<kind>.delete(id)` instead",
            "replace `db.delete(<kind>)...` with `await db.<kind>.delete(id)`",
        ),
        _ => return None,
    };
    Some(
        Diag::new(
            span,
            format!("`db.{prop}` was removed in the unified `db` API; {replacement}"),
        )
        .help(help),
    )
}

/// `expected` is what the parameter accepts (with `undefined` when it is optional); `annotated` is
/// its written type, whose shape tells a mistyped `ctx` from a 0.3 input parameter.
fn check_handler_ctx_parameter(given: &Ty, expected: &Ty, annotated: &Ty, span: Span) -> Result<()> {
    let widened = widen_fresh_literals(given);
    if assignable(&widened, expected) {
        return Ok(());
    }
    let declared_is_ctx_subset = matches!(
        (annotated, &widened),
        (Ty::Obj(d), Ty::Obj(g)) if !d.is_empty() && d.keys().all(|k| g.contains_key(k))
    );
    if declared_is_ctx_subset {
        return check_parameter_argument(given, expected, span);
    }
    let shape = annotated.describe();
    err_help(
        span,
        format!(
            "SpacePress 1.0 handlers take `(ctx, input)`: the first parameter receives `ctx`, not {shape}; move input and form fields to the second parameter"
        ),
        format!("write `async (ctx, input: {shape}) => ...` (or `async ({{ db }}, input: {shape}) => ...`)"),
    )
}

fn check_parameter_argument(given: &Ty, declared: &Ty, span: Span) -> Result<()> {
    let given = widen_fresh_literals(given);
    if !assignable(&given, declared) {
        return err_help(
            span,
            format!(
                "this parameter is declared as {}, but it receives {}",
                declared.describe(),
                given.describe()
            ),
            "accept the supplied argument type, or change the values supplied to the function",
        );
    }
    Ok(())
}

fn untyped_this(span: Span) -> Diag {
    Diag::new(
        span,
        "SpacePress code doesn't support `this` without a type in a function that isn't a method of an object literal",
    )
    .code(crate::diag::Code::Unsupported)
    .help(
        "declare it, e.g. `function f(this: { count: number })`, or write the function as a method in the object literal it is called on",
    )
}

fn check_callback_receiver(receiver: &Ty, span: Span) -> Result<()> {
    if check_parameter_argument(&Ty::Undefined, receiver, span).is_ok() {
        return Ok(());
    }
    err_help(
        span,
        format!(
            "this callback is called without a receiver, so `this` is undefined, not {}",
            receiver.describe()
        ),
        "capture the object in a variable or use an arrow function, and read it instead of `this`",
    )
}

fn check_callback_parameters(given: &[Ty], declared: &[Ty], span: Span) -> Result<()> {
    for (i, declared) in declared.iter().enumerate() {
        if let Ty::Rest(container) = declared {
            let Ty::Array(element) = container.as_ref() else {
                return err(span, "rest callback parameters need an array type");
            };
            for given in given.iter().skip(i) {
                check_parameter_argument(given, element, span)?;
            }
            break;
        }
        if given.get(i).is_none() && !accepts_omission(declared) {
            return err_help(
                span,
                format!("this callback never supplies required parameter {}", i + 1),
                "remove the parameter, make it optional, or accept undefined",
            );
        }
        check_parameter_argument(given.get(i).unwrap_or(&Ty::Undefined), declared, span)?;
    }
    Ok(())
}

fn callable_parameters(function: &Func, parameters: &[Ty]) -> Vec<Ty> {
    // A receiver function's `this` is supplied by the call (method, call/apply), not an argument.
    let skip = usize::from(receives_this(function));
    function
        .params
        .iter()
        .zip(parameters)
        .skip(skip)
        .map(|(parameter, ty)| {
            if parameter.rest {
                Ty::Rest(Box::new(ty.clone()))
            } else {
                ty.clone()
            }
        })
        .collect()
}

fn callable_argument(parameters: &[Ty], index: usize) -> Option<Ty> {
    if let Some((rest_index, Ty::Rest(container))) = parameters.iter().enumerate().next_back()
        && index >= rest_index
    {
        return match container.as_ref() {
            Ty::Array(element) | Ty::NonEmptyArray(element) => Some((**element).clone()),
            Ty::Tuple(elements) | Ty::ArrayLiteral(elements) => elements.get(index - rest_index).cloned(),
            _ => None,
        };
    }
    parameters.get(index).cloned()
}

fn accepts_omission(ty: &Ty) -> bool {
    match ty {
        Ty::Unknown | Ty::Dynamic | Ty::Undefined | Ty::Void | Ty::Rest(_) => true,
        Ty::Union(items) => items.iter().any(accepts_omission),
        _ => false,
    }
}

fn parameter_default_suffix(parameters: &[Param], types: &[Ty]) -> &'static str {
    if parameters
        .iter()
        .zip(types)
        .all(|(parameter, ty)| parameter.rest || accepts_omission(ty))
    {
        " = \\SpacePress\\JsUndefined::Value"
    } else {
        ""
    }
}

/// A method that reads a sibling still being inferred needs an annotation to break the cycle.
fn this_cycle_help<'a>(
    d: Diag,
    method: &str,
    function: &Func,
    untyped: impl IntoIterator<Item = &'a str>,
    lookup: impl FnOnce(&str) -> Option<Rc<Func>>,
) -> Diag {
    let Some(missing) = untyped.into_iter().find(|key| {
        function.this_reads.iter().any(|read| read.needs(key)) && d.message.ends_with(&format!("has no field `{key}`"))
    }) else {
        return d;
    };
    let Some(sibling) = lookup(missing) else { return d };
    let reads_field = |f: &Func, key: &str| {
        f.this_reads
            .iter()
            .any(|read| matches!(read, ThisRead::Field(name) if name == key))
    };
    let mut help = if method == missing {
        format!("`{method}` calls itself through `this`; annotate its return type")
    } else if reads_field(function, missing) && reads_field(&sibling, method) {
        format!("`{missing}` and `{method}` call each other through `this`; annotate the return type of `{missing}`")
    } else {
        format!(
            "`{method}` and `{missing}` are part of a cycle through `this`; annotate the return type of `{missing}`"
        )
    };
    if let Some(params) = sibling
        .params
        .iter()
        .skip(usize::from(receives_this(&sibling)))
        .map(|p| crate::diag::source_text(p.span))
        .collect::<Option<Vec<_>>>()
    {
        let _ = write!(help, ", e.g. `{missing}({}): number`", params.join(", "));
    }
    d.help(help)
}

/// Whether an ordinary function takes its receiver as the hidden `this` parameter.
fn receives_this(f: &Func) -> bool {
    f.receives_this
}

/// The inner function of a lowered named function expression: an immediately called
/// parameterless arrow whose body declares one named function and returns it.
fn named_function_expression(e: &Expr) -> Option<&Rc<Func>> {
    let ExprKind::Call { callee, args, .. } = &e.kind else {
        return None;
    };
    let ExprKind::Func(wrapper) = &callee.kind else {
        return None;
    };
    let FnBody::Block(body) = &wrapper.body else {
        return None;
    };
    match (
        args.is_empty() && wrapper.is_arrow && wrapper.params.is_empty(),
        body.as_slice(),
    ) {
        (
            true,
            [
                Stmt::Func(inner),
                Stmt::Return(
                    Some(Expr {
                        kind: ExprKind::Ident(name),
                        ..
                    }),
                    _,
                ),
            ],
        ) if inner.name.as_deref() == Some(name.as_str()) => Some(inner),
        _ => None,
    }
}

fn parameter_input_type(parameter: &Param, ty: Ty) -> Ty {
    if parameter.optional || parameter.default.is_some() {
        Ty::union([ty, Ty::Undefined])
    } else {
        ty
    }
}

/// The type a typed `for await` element settles to under the blocking model: a SpacePress promise is
/// its value, a plain value is itself. `None` for values only the job queue can settle (anything
/// from imported JavaScript, unknown values, builders that were never awaited).
fn awaited_element(t: &Ty) -> Option<Ty> {
    match t {
        Ty::Promise(inner) => awaited_element(inner),
        Ty::Union(items) => items
            .iter()
            .map(awaited_element)
            .collect::<Option<Vec<_>>>()
            .map(Ty::union),
        Ty::Dynamic | Ty::Unknown => None,
        // PromiseResolve adopts an object with a callable (or possibly callable) `then`, so a
        // thenable element binds its settled value in JavaScript; only the job queue can settle it.
        Ty::Obj(_) | Ty::ObjLiteral(_) | Ty::Map(_) if thenable(t) => None,
        // A class instance's `then` may be a method, which its field type doesn't show.
        Ty::Instance(..) | Ty::Class(_) => None,
        other => Some(other.clone()),
    }
}

/// Whether a typed `for await` element can hold a `JsPromise` at runtime and must be awaited.
fn needs_element_await(t: &Ty) -> bool {
    match t {
        Ty::Promise(_) | Ty::Unknown | Ty::Dynamic => true,
        Ty::Union(items) => items.iter().any(needs_element_await),
        _ => false,
    }
}

fn thenable(t: &Ty) -> bool {
    t.field("then").is_some_and(|(then, _)| {
        then.non_null()
            .all(|t| matches!(t, Ty::Fn(..) | Ty::Unknown | Ty::Dynamic))
    })
}

fn strip_fresh_obj(t: &Ty) -> Ty {
    match t {
        Ty::Instance(id, fields) => Ty::Instance(id.clone(), Box::new(strip_fresh_obj(fields))),
        Ty::Obj(f) | Ty::ObjLiteral(f) => Ty::Obj(
            f.iter()
                .map(|(k, (t, o))| (k.clone(), (strip_fresh_obj(t), *o)))
                .collect(),
        ),
        Ty::Array(t) => Ty::Array(Box::new(strip_fresh_obj(t))),
        Ty::NonEmptyArray(t) => Ty::NonEmptyArray(Box::new(strip_fresh_obj(t))),
        Ty::Tuple(ts) => Ty::Tuple(ts.iter().map(strip_fresh_obj).collect()),
        Ty::ArrayLiteral(ts) => Ty::ArrayLiteral(ts.iter().map(strip_fresh_obj).collect()),
        Ty::Rest(t) => Ty::Rest(Box::new(strip_fresh_obj(t))),
        Ty::Union(ts) => Ty::union(ts.iter().map(strip_fresh_obj)),
        Ty::Map(t) => Ty::Map(Box::new(strip_fresh_obj(t))),
        Ty::Fn(params, ret) => Ty::Fn(
            params.iter().map(strip_fresh_obj).collect(),
            Box::new(strip_fresh_obj(ret)),
        ),
        Ty::Promise(t) => Ty::Promise(Box::new(strip_fresh_obj(t))),
        _ => t.clone(),
    }
}

fn widen_fresh_literals(t: &Ty) -> Ty {
    match t {
        Ty::Instance(id, fields) => Ty::Instance(id.clone(), Box::new(widen_fresh_literals(fields))),
        Ty::Class(_) => t.clone(),
        Ty::Predicate(..) => t.clone(),
        Ty::FreshNumLit(_) => Ty::Num,
        Ty::FreshStrLit(_) => Ty::Str,
        Ty::FreshBoolLit(_) => Ty::Bool,
        Ty::ArrayLiteral(ts) => Ty::Array(Box::new(Ty::union(ts.iter().map(widen_fresh_literals)))),
        Ty::Tuple(ts) => Ty::Tuple(ts.iter().map(widen_fresh_literals).collect()),
        Ty::Array(t) => Ty::Array(Box::new(widen_fresh_literals(t))),
        Ty::NonEmptyArray(t) => Ty::NonEmptyArray(Box::new(widen_fresh_literals(t))),
        Ty::Rest(t) => Ty::Rest(Box::new(widen_fresh_literals(t))),
        Ty::Union(ts) => Ty::union(ts.iter().map(widen_fresh_literals)),
        Ty::Obj(f) | Ty::ObjLiteral(f) => Ty::Obj(
            f.iter()
                .map(|(k, (t, o))| (k.clone(), (widen_fresh_literals(t), *o)))
                .collect(),
        ),
        Ty::Map(t) => Ty::Map(Box::new(widen_fresh_literals(t))),
        // Map and Set type arguments are invariant handles; they never carry fresh literals.
        Ty::MapOf(..)
        | Ty::SetOf(_)
        | Ty::Iter(_)
        | Ty::AbortController
        | Ty::AbortSignal
        | Ty::Url
        | Ty::UrlParams => t.clone(),
        Ty::Fn(params, ret) => Ty::Fn(
            params.iter().map(widen_fresh_literals).collect(),
            Box::new(widen_fresh_literals(ret)),
        ),
        Ty::Promise(t) => Ty::Promise(Box::new(widen_fresh_literals(t))),
        Ty::BigInt
        | Ty::Num
        | Ty::NumLit(_)
        | Ty::Str
        | Ty::StrLit(_)
        | Ty::Bool
        | Ty::BoolLit(_)
        | Ty::Null
        | Ty::Undefined
        | Ty::Void
        | Ty::Unknown
        | Ty::Dynamic
        | Ty::Arguments
        | Ty::Never
        | Ty::Date
        | Ty::Intl(_)
        | Ty::Regex
        | Ty::Host(_)
        | Ty::Error
        | Ty::Html
        | Ty::Collection(_)
        | Ty::Db(_)
        | Ty::Kind(_, _)
        | Ty::KindRevisions(_, _)
        | Ty::DbGlobal(_, _)
        | Ty::Mail
        | Ty::Connectors
        | Ty::Once
        | Ty::Files
        | Ty::FileBucket(_) => t.clone(),
    }
}

/// Is a value of type `a` usable where `b` is expected?
/// A protected option named by a literal (or a union of literals) is refused at the call; a name
/// built at runtime meets the same list in `SpacePress\Wp\Guard` (runtime/SpacePress/Wp/guard.json).
fn protected_option_literal(function: &str, access: &str, name: &Ty, span: Span) -> Result<()> {
    let literals: Vec<&str> = match name {
        Ty::StrLit(s) | Ty::FreshStrLit(s) => vec![s.as_str()],
        Ty::Union(parts) => parts
            .iter()
            .filter_map(|t| match t {
                Ty::StrLit(s) | Ty::FreshStrLit(s) => Some(s.as_str()),
                _ => None,
            })
            .collect(),
        _ => Vec::new(),
    };
    for option in literals {
        if let Some((why, readable)) = crate::wordpress::protected_option(option)
            && !(access == "read" && readable)
        {
            let verb = if access == "read" { "read" } else { "change" };
            return Err(Diag::new(span, format!("`{function}` can't {verb} the WordPress option `{option}`: {why}"))
                .code(crate::diag::Code::ProtectedWordPress)
                .help("keep app settings in a global or a table, or under an option name of the app's own; site settings like this one belong to the site's administrator"));
        }
    }
    Ok(())
}

pub fn assignable(a: &Ty, b: &Ty) -> bool {
    if a == b || *b == Ty::Unknown || *b == Ty::Dynamic || *a == Ty::Never {
        return true;
    }
    match (a, b) {
        (Ty::Instance(id, fields), Ty::Instance(other, want)) => {
            (id.id == other.id || id.ancestors.contains(&other.id))
                && match (&**fields, &**want) {
                    (Ty::Obj(have), Ty::Obj(need)) => need.iter().all(|(key, (ty, optional))| {
                        have.get(key).map_or(*optional, |(value, _)| assignable(value, ty))
                    }),
                    _ => false,
                }
        }
        (Ty::Instance(_, fields), Ty::Obj(_) | Ty::ObjLiteral(_)) => assignable(fields, b),
        (Ty::NumLit(_) | Ty::FreshNumLit(_), Ty::Num) => true,
        (Ty::NumLit(x), Ty::FreshNumLit(y)) | (Ty::FreshNumLit(x), Ty::NumLit(y)) => x == y,
        (Ty::StrLit(_) | Ty::FreshStrLit(_), Ty::Str) => true,
        (Ty::BoolLit(_) | Ty::FreshBoolLit(_), Ty::Bool) => true,
        (Ty::Predicate(..), Ty::Bool) => true,
        (Ty::BoolLit(x), Ty::FreshBoolLit(y)) | (Ty::FreshBoolLit(x), Ty::BoolLit(y)) => x == y,
        (Ty::StrLit(x), Ty::FreshStrLit(y)) | (Ty::FreshStrLit(x), Ty::StrLit(y)) => x == y,
        (Ty::Union(xs), _) => xs.iter().all(|x| assignable(x, b)),
        (_, Ty::Union(ys)) => ys.iter().any(|y| assignable(a, y)),
        (Ty::Array(x), Ty::Array(y)) => **x == Ty::Never || assignable(x, y),
        (Ty::NonEmptyArray(x), Ty::Array(y) | Ty::NonEmptyArray(y)) => assignable(x, y),
        (Ty::Tuple(xs) | Ty::ArrayLiteral(xs), Ty::NonEmptyArray(y)) => {
            !xs.is_empty() && xs.iter().all(|x| assignable(x, y))
        }
        (Ty::Tuple(xs) | Ty::ArrayLiteral(xs), Ty::Array(y)) => xs.iter().all(|x| assignable(x, y)),
        (Ty::Tuple(xs) | Ty::ArrayLiteral(xs), Ty::Tuple(ys) | Ty::ArrayLiteral(ys)) => {
            xs.len() == ys.len() && xs.iter().zip(ys).all(|(x, y)| assignable(x, y))
        }
        (Ty::Obj(have), Ty::Obj(need) | Ty::ObjLiteral(need)) => {
            let weak_mismatch = !need.is_empty()
                && need.values().all(|(_, opt)| *opt)
                && !have.is_empty()
                && !have.keys().any(|k| need.contains_key(k));
            !weak_mismatch
                && need.iter().all(|(k, (t, optional))| match have.get(k) {
                    Some((ht, have_optional)) => {
                        (!have_optional || *optional)
                            && assignable(
                                ht,
                                &if *optional {
                                    Ty::union([t.clone(), Ty::Undefined])
                                } else {
                                    t.clone()
                                },
                            )
                    }
                    None => *optional,
                })
        }
        (Ty::ObjLiteral(have), Ty::Obj(need) | Ty::ObjLiteral(need)) => {
            need.iter().all(|(k, (t, optional))| match have.get(k) {
                Some((ht, have_optional)) => {
                    (!have_optional || *optional)
                        && assignable(
                            ht,
                            &if *optional {
                                Ty::union([t.clone(), Ty::Undefined])
                            } else {
                                t.clone()
                            },
                        )
                }
                None => *optional,
            }) && have.keys().all(|k| need.contains_key(k))
        }
        (Ty::Obj(have) | Ty::ObjLiteral(have), Ty::Map(v)) => have.values().all(|(t, _)| assignable(t, v)),
        (Ty::Map(x), Ty::Map(y)) => assignable(x, y),
        (Ty::Rest(x), Ty::Rest(y)) => assignable(x, y),
        (Ty::Promise(x), Ty::Promise(y)) => assignable(x, y),
        // Mutable handles: TypeScript checks these covariantly, which is unsound for writes.
        // SpacePress requires the same element types (ReadonlyMap/ReadonlySet are the same handle).
        (Ty::MapOf(ka, va), Ty::MapOf(kb, vb)) => same_type(ka, kb) && same_type(va, vb),
        (Ty::SetOf(a), Ty::SetOf(b)) => same_type(a, b),
        (Ty::Iter(a), Ty::Iter(b)) => assignable(a, b),
        (Ty::Db(a), Ty::Db(b)) => a.assignable_to(*b),
        (Ty::Kind(ta, ca), Ty::Kind(tb, cb)) => ta == tb && ca.assignable_to(*cb),
        (Ty::DbGlobal(ga, ca), Ty::DbGlobal(gb, cb)) => ga == gb && ca.assignable_to(*cb),
        (Ty::Fn(pa, ra), Ty::Fn(pb, rb)) => {
            pa.len() <= pb.len() && pa.iter().zip(pb).all(|(x, y)| assignable(y, x)) && assignable(ra, rb)
        }
        _ => false,
    }
}

/// URL's writable accessors (`origin` and `searchParams` are read-only).
const URL_SETTERS: &[&str] = &[
    "href", "protocol", "username", "password", "host", "hostname", "port", "pathname", "search", "hash",
];

/// URL's string-valued accessors.
const URL_PROPERTIES: &[&str] = &[
    "href", "origin", "protocol", "username", "password", "host", "hostname", "port", "pathname", "search", "hash",
];

fn same_type(a: &Ty, b: &Ty) -> bool {
    assignable(a, b) && assignable(b, a)
}

pub fn stmt_span(s: &Stmt) -> Span {
    match s {
        Stmt::Decl { span, .. } | Stmt::Return(_, span) | Stmt::Break(_, span) | Stmt::Continue(_, span) => *span,
        Stmt::Expr(e) | Stmt::Throw(e) | Stmt::If(e, ..) | Stmt::While(e, _) | Stmt::DoWhile(_, e) => e.span,
        Stmt::Labeled(_, _, span) => *span,
        Stmt::For { span, .. } | Stmt::ForOf { span, .. } | Stmt::Switch { span, .. } => *span,
        Stmt::Func(f) => f.span,
        _ => Span::NONE,
    }
}

fn ends_with_exit(stmts: &[Stmt]) -> bool {
    matches!(
        stmts.last(),
        Some(Stmt::Return(..) | Stmt::Throw(_) | Stmt::Continue(..) | Stmt::Break(..))
    )
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum JumpKind {
    Loop,
    Switch,
    Block,
}

#[derive(Debug, Clone)]
struct JumpTarget {
    kind: JumpKind,
    labels: Vec<String>,
}

#[derive(Clone, Copy, PartialEq, Eq, Hash)]
enum Completion {
    Normal,
    Return,
    Throw,
    Break,
    /// `break label`: only the labeled statement it names completes normally on it.
    BreakLabel,
    Continue,
}

fn followed_by(mut first: HashSet<Completion>, second: HashSet<Completion>) -> HashSet<Completion> {
    if first.remove(&Completion::Normal) {
        first.extend(second);
    }
    first
}

fn switch_is_exhaustive(ty: &Ty, case_types: &[Ty]) -> bool {
    match ty {
        Ty::Bool => {
            case_types.iter().any(|ty| ty.bool_literal() == Some(true))
                && case_types.iter().any(|ty| ty.bool_literal() == Some(false))
        }
        Ty::BoolLit(value) | Ty::FreshBoolLit(value) => case_types.iter().any(|ty| ty.bool_literal() == Some(*value)),
        Ty::StrLit(value) | Ty::FreshStrLit(value) => case_types
            .iter()
            .any(|ty| matches!(ty, Ty::StrLit(case) | Ty::FreshStrLit(case) if case == value)),
        Ty::NumLit(value) | Ty::FreshNumLit(value) => case_types
            .iter()
            .any(|ty| matches!(ty, Ty::NumLit(case) | Ty::FreshNumLit(case) if case == value)),
        Ty::Null => case_types.contains(&Ty::Null),
        Ty::Union(items) => items.iter().all(|ty| switch_is_exhaustive(ty, case_types)),
        Ty::Never => true,
        _ => false,
    }
}

fn block_completions(
    stmts: &[Stmt],
    diverging: &HashSet<Span>,
    exhaustive_switches: &HashSet<Span>,
) -> HashSet<Completion> {
    stmts.iter().fold(HashSet::from([Completion::Normal]), |flow, stmt| {
        followed_by(flow, stmt_completions(stmt, diverging, exhaustive_switches))
    })
}

fn stmt_completions(
    stmt: &Stmt,
    diverging: &HashSet<Span>,
    exhaustive_switches: &HashSet<Span>,
) -> HashSet<Completion> {
    use Completion::*;
    match stmt {
        Stmt::Expr(expr)
        | Stmt::Decl { init: Some(expr), .. }
        | Stmt::If(expr, ..)
        | Stmt::While(expr, _)
        | Stmt::Switch { disc: expr, .. }
            if diverging.contains(&expr.span) =>
        {
            HashSet::from([Throw])
        }
        Stmt::Return(..) => HashSet::from([Return]),
        Stmt::Throw(_) => HashSet::from([Throw]),
        Stmt::Break(None, _) => HashSet::from([Break]),
        Stmt::Break(Some(_), _) => HashSet::from([BreakLabel]),
        Stmt::Continue(..) => HashSet::from([Continue]),
        Stmt::Block(body) => block_completions(body, diverging, exhaustive_switches),
        Stmt::If(test, yes, no) => {
            let yes = block_completions(yes, diverging, exhaustive_switches);
            let no = no
                .as_deref()
                .map(|body| block_completions(body, diverging, exhaustive_switches))
                .unwrap_or_else(|| HashSet::from([Normal]));
            match test.kind {
                ExprKind::Bool(true) => yes,
                ExprKind::Bool(false) => no,
                _ => yes.union(&no).copied().collect(),
            }
        }
        Stmt::Try {
            block,
            handler,
            finalizer,
            ..
        } => {
            let mut flow = block_completions(block, diverging, exhaustive_switches);
            if let Some(handler) = handler {
                flow.remove(&Throw);
                flow.extend(block_completions(handler, diverging, exhaustive_switches));
            }
            if let Some(finalizer) = finalizer {
                let mut final_flow = block_completions(finalizer, diverging, exhaustive_switches);
                if final_flow.remove(&Normal) {
                    final_flow.extend(flow);
                }
                flow = final_flow;
            }
            flow
        }
        Stmt::Switch { cases, span, .. } => {
            let mut suffix = HashSet::from([Normal]);
            let mut flow = HashSet::new();
            for (_, body) in cases.iter().rev() {
                suffix = followed_by(block_completions(body, diverging, exhaustive_switches), suffix);
                flow.extend(&suffix);
            }
            let breaks = flow.remove(&Break);
            if !(cases.iter().any(|(test, _)| test.is_none()) || exhaustive_switches.contains(span)) || breaks {
                flow.insert(Normal);
            }
            flow
        }
        Stmt::While(test, body)
        | Stmt::For {
            test: Some(test), body, ..
        } => {
            let mut flow = block_completions(body, diverging, exhaustive_switches);
            let breaks = flow.remove(&Break);
            flow.remove(&Continue);
            flow.remove(&Normal);
            if !matches!(test.kind, ExprKind::Bool(true)) || breaks {
                flow.insert(Normal);
            }
            flow
        }
        Stmt::For { test: None, body, .. } => {
            let mut flow = block_completions(body, diverging, exhaustive_switches);
            if flow.remove(&Break) {
                flow.insert(Normal);
            } else {
                flow.remove(&Normal);
            }
            flow.remove(&Continue);
            flow
        }
        Stmt::ForOf { body, .. } => {
            let mut flow = block_completions(body, diverging, exhaustive_switches);
            flow.remove(&Break);
            flow.remove(&Continue);
            flow.insert(Normal);
            flow
        }
        // The test runs only after the body completes normally or continues.
        Stmt::DoWhile(body, test) => {
            let mut flow = block_completions(body, diverging, exhaustive_switches);
            let breaks = flow.remove(&Break);
            let tested = flow.remove(&Normal) | flow.remove(&Continue);
            if tested && diverging.contains(&test.span) {
                flow.insert(Throw);
            }
            if breaks || tested && !matches!(test.kind, ExprKind::Bool(true)) && !diverging.contains(&test.span) {
                flow.insert(Normal);
            }
            flow
        }
        // `break label` completes the labeled statement normally. Labels are not tracked here,
        // so any break in the body is read as one (which only adds reachable paths).
        Stmt::Labeled(_, body, _) => {
            let mut flow = stmt_completions(body, diverging, exhaustive_switches);
            if flow.remove(&BreakLabel) {
                flow.insert(Normal);
            }
            flow
        }
        _ => HashSet::from([Normal]),
    }
}

fn collect_aliases(
    body: &[Stmt],
    module: usize,
    out: &mut HashMap<(usize, String), (Vec<TypeParam>, TyAnn)>,
    duplicates: &mut HashSet<(usize, String)>,
) {
    for s in body {
        match s {
            Stmt::TypeAlias { name, params, ty } => {
                let key = (module, name.clone());
                if out.insert(key.clone(), (params.clone(), ty.clone())).is_some() {
                    duplicates.insert(key);
                }
            }
            Stmt::Exported(inner) => collect_aliases(std::slice::from_ref(inner.as_ref()), module, out, duplicates),
            _ => {}
        }
    }
}

fn paren(s: &str) -> String {
    format!("({s})")
}

fn has_callable_fn(ty: &Ty) -> bool {
    match ty {
        Ty::Fn(..) => true,
        Ty::Union(ts) => ts.iter().any(has_callable_fn),
        _ => false,
    }
}

fn may_be_callable(ty: &Ty) -> bool {
    match ty {
        Ty::Fn(..) | Ty::Dynamic | Ty::Unknown => true,
        Ty::Union(ts) => ts.iter().any(may_be_callable),
        _ => false,
    }
}

fn may_be_thenable_obj(ty: &Ty) -> bool {
    match ty {
        Ty::Obj(fields) | Ty::ObjLiteral(fields) => fields.get("then").is_some_and(|(then, _)| may_be_callable(then)),
        Ty::Map(val) => has_callable_fn(val),
        _ => false,
    }
}

fn settled_result_ty(value: Ty) -> Ty {
    let mut fulfilled = IndexMap::new();
    fulfilled.insert("status".into(), (Ty::StrLit("fulfilled".into()), false));
    fulfilled.insert("value".into(), (value, false));
    let mut rejected = IndexMap::new();
    rejected.insert("status".into(), (Ty::StrLit("rejected".into()), false));
    rejected.insert("reason".into(), (Ty::Unknown, false));
    Ty::union([Ty::Obj(fulfilled), Ty::Obj(rejected)])
}

fn builtin_instance_class(name: &str) -> Option<&'static str> {
    Some(match name {
        "Promise" => "JsPromise",
        "ReadableStream" => "JsReadableStream",
        "WritableStream" => "JsWritableStream",
        "TransformStream" => "JsTransformStream",
        "RegExp" => "RegExp",
        "Map" => "JsMap",
        "Set" => "JsSet",
        "WeakMap" => "JsWeakMap",
        "WeakSet" => "JsWeakSet",
        "Date" => "JsDate",
        "URL" => "JsUrl",
        "URLSearchParams" => "JsUrlSearchParams",
        "AbortController" => "JsAbortController",
        "AbortSignal" => "JsAbortSignal",
        "FormData" => "JsFormData",
        _ => return None,
    })
}

fn check_optional_chain(e: &Expr) -> Result<bool> {
    let (receiver, optional) = match &e.kind {
        ExprKind::Member { obj, optional, .. } | ExprKind::Index { obj, optional, .. } => (obj, *optional),
        ExprKind::Call { callee, optional, .. } => match &callee.kind {
            ExprKind::Member { .. } | ExprKind::Index { .. } => return check_optional_chain(callee),
            _ => (callee, *optional),
        },
        ExprKind::As(inner, _) | ExprKind::NonNull(inner) => return check_optional_chain(inner),
        _ => return Ok(false),
    };
    let short = check_optional_chain(receiver)?;
    if short && !optional {
        return err_help(
            e.span,
            "non-optional continuation of an optional chain isn't supported",
            "guard each nullable step explicitly before continuing the access or call",
        );
    }
    Ok(short || optional)
}

fn pattern_default_effects(pat: &Pat) -> bool {
    match pat {
        Pat::Default(inner, value) => !pure_read(value) || pattern_default_effects(inner),
        Pat::Obj { props, .. } => props.iter().any(|(_, pat)| pattern_default_effects(pat)),
        Pat::Arr { elems, .. } => elems.iter().flatten().any(pattern_default_effects),
        Pat::Id(..) => false,
    }
}

/// Direct PHP comparisons are safe only when evaluating the right side cannot replace the left.
fn pure_read(e: &Expr) -> bool {
    match &e.kind {
        ExprKind::Ident(_)
        | ExprKind::Num(_)
        | ExprKind::Str(_)
        | ExprKind::Bool(_)
        | ExprKind::Null
        | ExprKind::Undefined => true,
        ExprKind::Member { obj, .. } => pure_read(obj),
        ExprKind::Index { obj, index, .. } => pure_read(obj) && pure_read(index),
        ExprKind::NonNull(e) | ExprKind::As(e, _) | ExprKind::Chain(e) => pure_read(e),
        _ => false,
    }
}

/// Numeric literals may have signs and erased type annotations, but no runtime computation.
fn literal_position(e: &Expr) -> bool {
    match &e.kind {
        ExprKind::Num(_) => true,
        ExprKind::As(x, _) | ExprKind::NonNull(x) | ExprKind::Unary(UnOp::Plus | UnOp::Neg, x) => literal_position(x),
        _ => false,
    }
}

/// Text React would escape, escaped the same way (`&`, `<`, `>`, `"`, `'`).
/// The markup of `\\SpacePress\\Html::raw('...')` as the compiler writes it, unquoted; `None` for any
/// other PHP.
fn static_markup(php: &str) -> Option<String> {
    let inner = php.strip_prefix("\\SpacePress\\Html::raw(")?.strip_suffix(')')?;
    unquote_php(inner)
}

/// The value of a PHP string literal `php_str` wrote; `None` for anything else.
fn unquote_php(php: &str) -> Option<String> {
    let mut out = String::new();
    if let Some(body) = php.strip_prefix('\'').and_then(|p| p.strip_suffix('\'')) {
        let mut chars = body.chars();
        while let Some(c) = chars.next() {
            match c {
                '\\' => match chars.next()? {
                    c @ ('\'' | '\\') => out.push(c),
                    _ => return None,
                },
                '\'' => return None,
                c => out.push(c),
            }
        }
        return Some(out);
    }
    let body = php.strip_prefix('"')?.strip_suffix('"')?;
    let mut chars = body.chars();
    while let Some(c) = chars.next() {
        match c {
            '\\' => out.push(match chars.next()? {
                'n' => '\n',
                'r' => '\r',
                c @ ('\\' | '"' | '$') => c,
                _ => return None,
            }),
            '"' | '$' => return None,
            c => out.push(c),
        }
    }
    Some(out)
}

/// Adjacent `Html::raw` children joined into one, so static siblings concatenate at build time.
fn merge_static(parts: Vec<String>) -> Vec<String> {
    let mut out: Vec<String> = Vec::new();
    let mut run: Option<String> = None;
    for part in parts {
        match static_markup(&part) {
            Some(markup) => run.get_or_insert_with(String::new).push_str(&markup),
            None => {
                if let Some(markup) = run.take() {
                    out.push(format!("\\SpacePress\\Html::raw({})", php_str(&markup)));
                }
                out.push(part);
            }
        }
    }
    if let Some(markup) = run {
        out.push(format!("\\SpacePress\\Html::raw({})", php_str(&markup)));
    }
    out
}

fn jsx_escape(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    for c in text.chars() {
        match c {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&#x27;"),
            c => out.push(c),
        }
    }
    out
}

/// `\SpacePress\Html::URL`, for a lowercased attribute name.
fn is_url_attribute(folded: &str) -> bool {
    let name = folded
        .strip_prefix("xlink:")
        .or_else(|| folded.strip_prefix("xlink"))
        .unwrap_or(folded);
    matches!(
        name,
        "href"
            | "src"
            | "action"
            | "formaction"
            | "data"
            | "ping"
            | "poster"
            | "background"
            | "cite"
            | "codebase"
            | "longdesc"
            | "manifest"
            | "srcset"
            | "imagesrcset"
            | "icon"
            | "profile"
            | "usemap"
            | "lowsrc"
            | "dynsrc"
            | "archive"
            | "classid"
    )
}

/// `\SpacePress\Html::safeUrl` at build time, for literal URLs.
fn safe_url(url: &str) -> bool {
    let url: String = url
        .trim_matches(|c: char| c <= ' ')
        .chars()
        .filter(|c| !matches!(c, '\t' | '\n' | '\r'))
        .collect();
    if url.starts_with("//") || url.starts_with("/\\") || url.starts_with('\\') {
        return false;
    }
    match url.find(':') {
        Some(colon) if !url[..colon].contains(['/', '?', '#']) => {
            matches!(url[..colon].to_ascii_lowercase().as_str(), "http" | "https" | "mailto")
        }
        _ => true,
    }
}

/// `\SpacePress\Html::safeDataMediaUrl` at build time: allows base64 media `data:` URIs
/// (such as `?inline` asset imports) strictly on `src` of `img`/`audio`/`video`/`source`.
fn safe_data_media_url(tag: &str, attr: &str, url: &str) -> bool {
    if attr != "src" {
        return false;
    }
    let clean: String = url
        .trim_matches(|c: char| c <= ' ')
        .chars()
        .filter(|c| !matches!(c, '\t' | '\n' | '\r'))
        .collect();
    let rest = if clean
        .as_bytes()
        .get(..5)
        .is_some_and(|p| p.eq_ignore_ascii_case(b"data:"))
    {
        &clean[5..]
    } else {
        return false;
    };
    let Some((header, payload)) = rest.split_once(',') else {
        return false;
    };
    if payload.is_empty()
        || !payload
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'+' | b'/' | b'='))
    {
        return false;
    }
    let lower = header.to_ascii_lowercase();
    let Some(mime) = lower.strip_suffix(";base64") else {
        return false;
    };
    let is_image = matches!(
        mime,
        "image/png"
            | "image/jpeg"
            | "image/jpg"
            | "image/gif"
            | "image/webp"
            | "image/avif"
            | "image/svg+xml"
            | "image/x-icon"
            | "image/vnd.microsoft.icon"
            | "image/bmp"
    );
    let is_audio = matches!(
        mime,
        "audio/mpeg" | "audio/ogg" | "audio/wav" | "audio/webm" | "audio/aac" | "audio/flac"
    );
    let is_video = matches!(mime, "video/mp4" | "video/webm" | "video/ogg");
    match tag {
        "img" => is_image,
        "audio" => is_audio,
        "video" => is_video,
        "source" => is_image || is_audio || is_video,
        _ => false,
    }
}

/// Elements whose content isn't escaped text: they take only literal children.
const RAW_TEXT_TAGS: &[&str] = &[
    "script",
    "style",
    "textarea",
    "title",
    "iframe",
    "noscript",
    "template",
    "xmp",
    "noembed",
    "noframes",
    "plaintext",
    "object",
    "embed",
];

/// `[a-zA-Z_:][a-zA-Z0-9_.:-]*`.
fn valid_attribute_name(name: &str) -> bool {
    let mut chars = name.chars();
    chars
        .next()
        .is_some_and(|c| c.is_ascii_alphabetic() || c == '_' || c == ':')
        && chars.all(|c| c.is_ascii_alphanumeric() || matches!(c, '_' | '.' | ':' | '-'))
}

/// `\SpacePress\Html::styleOf`: a `style` value narrowed to the property names its type declares.
fn style_of(php: &str, ty: &Ty) -> String {
    let names = match ty.non_null() {
        Ty::Obj(fields) | Ty::ObjLiteral(fields) => fields.keys().map(|k| php_str(k)).collect::<Vec<_>>(),
        _ => Vec::new(),
    };
    format!("\\SpacePress\\Html::styleOf({php}, [{}])", names.join(", "))
}

/// SVG elements whose names are camelCase in the specification; they keep their case.
const SVG_CAMEL_TAGS: &[&str] = &[
    "altGlyph",
    "altGlyphDef",
    "altGlyphItem",
    "animateColor",
    "animateMotion",
    "animateTransform",
    "clipPath",
    "feBlend",
    "feColorMatrix",
    "feComponentTransfer",
    "feComposite",
    "feConvolveMatrix",
    "feDiffuseLighting",
    "feDisplacementMap",
    "feDistantLight",
    "feDropShadow",
    "feFlood",
    "feFuncA",
    "feFuncB",
    "feFuncG",
    "feFuncR",
    "feGaussianBlur",
    "feImage",
    "feMerge",
    "feMergeNode",
    "feMorphology",
    "feOffset",
    "fePointLight",
    "feSpecularLighting",
    "feSpotLight",
    "feTile",
    "feTurbulence",
    "foreignObject",
    "glyphRef",
    "linearGradient",
    "radialGradient",
    "textPath",
];

#[cfg(test)]
mod host_secret_tests {
    use super::HOST_SECRETS;

    #[test]
    fn host_secrets_match_the_runtime() {
        let php = include_str!("../runtime/SpacePress/Env.php");
        let list = php
            .split_once("const HOST_SECRETS")
            .and_then(|(_, rest)| rest.split_once('='))
            .and_then(|(_, rest)| rest.split_once(';'))
            .expect("Env::HOST_SECRETS")
            .0;
        let runtime: Vec<&str> = list.split('\'').skip(1).step_by(2).collect();
        assert_eq!(
            runtime, HOST_SECRETS,
            "runtime/SpacePress/Env.php and src/compile.rs disagree"
        );
    }
}

#[cfg(test)]
mod php_layout_tests {
    #[test]
    fn compiled_examples_use_tabs_and_same_line_declaration_braces() {
        let root = std::path::Path::new(env!("CARGO_MANIFEST_DIR"));
        for name in ["pantry", "kitchen-sink", "blog"] {
            let project = root.join("examples").join(name);
            let program = crate::loader::load(&project.join("spacepress.config.ts")).unwrap();
            let built =
                crate::pipeline::build(&project, &program, || Ok(crate::pipeline::Previous::none()), |_| None).unwrap();
            assert_eq!(crate::php_layout::format(&built.functions_php), built.functions_php);
            if name == "blog" {
                assert!(built.functions_php.contains("@return bool|array"));
                assert!(!built.functions_php.contains("@return bool|\\SpacePress\\JsObject"));
            }
            for line in built.functions_php.lines() {
                assert!(
                    !line.starts_with(' ') || line.starts_with(" *"),
                    "{name}: space indentation outside PHPDoc: {line}"
                );
                if line.starts_with("function ") {
                    assert!(line.contains(" {"), "{name}: declaration brace: {line}");
                }
            }
        }
    }
}

#[cfg(test)]
mod php_binding_tests {
    #[test]
    fn source_documentation_does_not_confuse_job_queue_declaration_lookup() {
        let project = tempfile::tempdir().unwrap();
        let entry = project.path().join("function action__probe(.ts");
        std::fs::write(
            &entry,
            r#"import { mutation, defineConfig } from "spacepress";
import { work } from "./sp/work.js";
export const probe = mutation({}, async () => await work());
export default defineConfig({ name: "documentation-queue" });"#,
        )
        .unwrap();
        std::fs::create_dir(project.path().join("sp")).unwrap();
        std::fs::write(
            project.path().join("sp/work.js"),
            "export async function work() { return 42; }",
        )
        .unwrap();
        let program = crate::loader::load(&entry).unwrap();
        let built = crate::pipeline::build(
            project.path(),
            &program,
            || Ok(crate::pipeline::Previous::none()),
            |_| None,
        )
        .unwrap();
        assert!(built.functions_php.contains("callback at `function action__probe(.ts:"));
        assert!(built.functions_php.contains("\nfunction action__probe__root("));
        assert_eq!(built.functions_php.matches("\nfunction action__probe(").count(), 1);
        assert!(built.functions_php.contains("@return \\SpacePress\\JsPromise"));
    }

    #[test]
    fn native_projections_emit_direct_php_and_preserve_fallbacks() {
        let project = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("tests/differential/language");
        let program = crate::loader::load(&project.join("native-projections.ts")).unwrap();
        let built =
            crate::pipeline::build(&project, &program, || Ok(crate::pipeline::Previous::none()), |_| None).unwrap();
        let body = |name: &str| {
            built
                .functions_php
                .split(&format!("function {name}("))
                .nth(1)
                .unwrap()
                .split("\n}\n")
                .next()
                .unwrap()
                .replace(char::is_whitespace, "")
        };
        let prefix = body("date_prefix");
        assert!(
            prefix.contains(r"\substr(\SpacePress\Js::iso(\SpacePress\Js::date($ms)),0,10)"),
            "{prefix}"
        );
        assert!(body("keep_date").contains(r"new\SpacePress\JsDate("));
        assert!(body("ordinary_iso").contains("dynamicCallMethod"));
        assert!(body("fields").contains("->p['name']??\\SpacePress\\Js::dataGet("));
        assert!(body("fields").contains(r"\SpacePress\JsUndefined::Value"));
        for builtin in ["str_contains", "str_starts_with", "str_ends_with"] {
            assert!(body("search").contains(&format!("\\{builtin}($text,$needle)")));
        }
        assert!(body("search_field").contains("Js::stringSearch"));
    }

    #[test]
    fn source_names_and_fallthrough_contracts_survive_php_spelling() {
        let project = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("tests/differential/language");
        let program = crate::loader::load(&project.join("php-names.ts")).unwrap();
        let built =
            crate::pipeline::build(&project, &program, || Ok(crate::pipeline::Previous::none()), |_| None).unwrap();
        let body = |name: &str| {
            built
                .functions_php
                .split(&format!("function {name}("))
                .nth(1)
                .unwrap()
                .split("\n}\n")
                .next()
                .unwrap()
        };
        let bindings = body("bindings");
        let docs = |name: &str| {
            built
                .functions_php
                .split(&format!("function {name}("))
                .next()
                .unwrap()
                .rsplit("/**")
                .next()
                .unwrap()
        };
        assert!(docs("bindings").contains("callback at `php-names.ts:"));
        assert!(docs("bindings").contains("@param int|float $item_id"));
        assert!(docs("bindings").contains("TypeScript parameter `itemId`."));
        assert!(docs("bindings").contains("TypeScript parameter `item_id`."));
        assert!(docs("exits").contains("@throws \\SpacePress\\JsError"));
        assert!(docs("fallthrough").contains("@return string|\\SpacePress\\JsUndefined"));
        assert!(!bindings.contains("$itemId"), "{bindings}");
        assert!(!bindings.contains("$httpStatus"), "{bindings}");
        assert!(!bindings.contains("$HTTPStatus"), "{bindings}");
        assert!(!bindings.contains("$this"), "{bindings}");
        for key in [
            "'itemId'",
            "'item_id'",
            "'httpStatus'",
            "'HTTPStatus'",
            "'THIS'",
            "'GLOBALS'",
            "'_GET'",
        ] {
            assert!(bindings.contains(key), "{key}: {bindings}");
        }
        assert!(built.schema.actions.contains_key("namingBindings"));
        assert!(built.schema.actions.contains_key("namingControlFlow"));
        let mut declarations = std::collections::HashSet::new();
        for name in built
            .functions_php
            .lines()
            .filter_map(|line| line.strip_prefix("function "))
            .map(|rest| rest.split('(').next().unwrap())
        {
            assert!(declarations.insert(name), "duplicate PHP declaration: {name}");
            assert_eq!(name, name.to_ascii_lowercase(), "{name}");
        }
        assert!(declarations.contains("foo_bar"));
        let mut handlers = std::collections::HashSet::new();
        for name in [
            "namingFunctions",
            "namingAsync",
            "naming_async__body",
            "naming_async__root",
        ] {
            let handler = &built.schema.actions[name].handler;
            assert!(declarations.contains(handler.as_str()), "missing {name}: {handler}");
            assert!(handlers.insert(handler), "shared handler for {name}: {handler}");
        }
        assert!(!body("exits").contains("return \\SpacePress\\JsUndefined::Value;"));
        assert!(body("fallthrough").contains("return \\SpacePress\\JsUndefined::Value;"));
    }
}
