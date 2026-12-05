//! Components in Markdown (docs/decisions/2026-11-13-components-in-markdown.md).
//!
//! A server component in `sp/components/` whose file says `export const blocks = ["Callout"]`
//! is one content may use. Each one becomes a dynamic block, `<app>/<kebab-name>`: the editor
//! inserts it, a Markdown file writes it as `<Callout type="warning">…</Callout>`, and the site
//! renders it through the component. Its attributes are the component's props, typed from the
//! component's own annotation; `children` is the block's inner content.
//!
//! A prop is text (or a union of text literals, which becomes an `enum`), a number, a boolean, or a
//! list or object of those, each optional or required. A Markdown tag writes a list or object as a
//! JSON expression: `<Pricing tiers={[{"name":"Pro","price":9}]} />`. Anything else (a function,
//! `ReactNode`, a `Date`) is a build error at the component.
//!
//! Each prop also gets a field: how the editor edits it (`fields`). The editor edits the component's
//! own preview in place, so the field's kind only picks the sidebar control and the empty value of a
//! new list item. A text prop named like a picture (`image`, `logoUrl`, `src`) is `media`, picked from
//! the Media Library; one named like a link (`href`, `ctaUrl`) is `url`.

use crate::diag::{Diag, Span};
use crate::types::Ty;
use serde_json::{Map, Value, json};

/// One block a Markdown page may use.
#[derive(Debug, Clone)]
pub struct Block {
    /// `<app>/<kebab-name>`.
    pub name: String,
    /// The tag a Markdown file writes: the component's export name.
    pub tag: String,
    /// `sp/components/x.tsx#Name`, the key of `schema.components`.
    pub component: String,
    /// The block's attributes, as `register_block_type` takes them.
    pub attributes: Map<String, Value>,
    /// How the editor edits each attribute, by name (see the module comment).
    pub fields: Map<String, Value>,
    /// Props a tag must give.
    pub required: Vec<String>,
    /// Whether the component places `children`: a block with inner content.
    pub children: bool,
    /// If the component is a Tier 3 React 19 island, its island namespace (`<app>/<Export>`).
    pub react_island: Option<String>,
}

/// `Callout` → `callout`, `CodeGroup` → `code-group`.
pub fn kebab(name: &str) -> String {
    let mut out = String::new();
    for (i, c) in name.chars().enumerate() {
        if c.is_ascii_uppercase() {
            if i > 0 {
                out.push('-');
            }
            out.push(c.to_ascii_lowercase());
        } else {
            out.push(c);
        }
    }
    out
}

/// The block for a component, from its compiled props type; an error names the prop a block can't
/// hold.
pub fn block(app: &str, component: &str, props: &Ty, span: Span) -> Result<Block, Diag> {
    let tag = component.rsplit('#').next().unwrap_or(component).to_string();
    let fields = match props {
        Ty::Obj(fields) => fields.clone(),
        _ => Default::default(),
    };
    let mut attributes = Map::new();
    let mut editor = Map::new();
    let mut required = Vec::new();
    let mut children = false;
    for (name, (ty, optional)) in fields {
        if name == "children" {
            children = true;
            continue;
        }
        let (base, nullable) = split_nullable(&ty);
        let (attribute, field) = prop(&name, &[], &base).map_err(|(path, ty)| {
            Diag::new(span, format!("<{tag}>'s prop `{path}` is {}, which a block can't hold", ty.describe())).help(
                "a block's props are text, a choice of text literals, numbers, booleans, and lists and objects of those; pass anything else from the page",
            )
        })?;
        if !optional && !nullable {
            required.push(name.clone());
        }
        attributes.insert(name.clone(), attribute);
        editor.insert(name, field);
    }
    Ok(Block {
        name: format!("{app}/{}", kebab(&tag)),
        tag,
        component: component.to_string(),
        attributes,
        fields: editor,
        required,
        children,
        react_island: None,
    })
}

/// One prop (or a field of an object prop, or a list's item) as its attribute schema and its editor
/// field. `path` is where it sits, for the error; `parents` the names of the props around it.
fn prop(path: &str, parents: &[&str], ty: &Ty) -> Result<(Value, Value), (String, Ty)> {
    let name = path.rsplit(['.', '[']).next().unwrap_or(path);
    let label = label(name);
    Ok(match ty {
        Ty::Str => (
            json!({ "type": "string" }),
            json!({ "kind": text_kind(name, parents), "label": label }),
        ),
        Ty::Num | Ty::NumLit(_) | Ty::FreshNumLit(_) => {
            (json!({ "type": "number" }), json!({ "kind": "number", "label": label }))
        }
        Ty::Bool | Ty::BoolLit(_) | Ty::FreshBoolLit(_) => (
            json!({ "type": "boolean" }),
            json!({ "kind": "boolean", "label": label }),
        ),
        Ty::StrLit(s) | Ty::FreshStrLit(s) => (
            json!({ "type": "string", "enum": [s] }),
            json!({ "kind": "choice", "label": label, "options": [s] }),
        ),
        Ty::Union(items) if items.iter().all(|t| matches!(t, Ty::StrLit(_) | Ty::FreshStrLit(_))) => {
            let values: Vec<Value> = items
                .iter()
                .filter_map(|t| t.str_literal().map(|s| Value::String(s.into())))
                .collect();
            (
                json!({ "type": "string", "enum": values }),
                json!({ "kind": "choice", "label": label, "options": values }),
            )
        }
        Ty::Union(items) if ty.is_num() && !items.is_empty() => {
            (json!({ "type": "number" }), json!({ "kind": "number", "label": label }))
        }
        Ty::Union(items) if ty.is_bool() && !items.is_empty() => (
            json!({ "type": "boolean" }),
            json!({ "kind": "boolean", "label": label }),
        ),
        Ty::Array(item) | Ty::NonEmptyArray(item) => {
            let (item, nullable) = split_nullable(item);
            if nullable || matches!(item, Ty::Array(_) | Ty::NonEmptyArray(_)) {
                return Err((path.to_string(), ty.clone()));
            }
            let mut inner = parents.to_vec();
            inner.push(name);
            let (schema, field) = prop(&format!("{path}[]"), &inner, &item)?;
            (
                json!({ "type": "array", "items": schema }),
                json!({ "kind": "list", "label": label, "item": field }),
            )
        }
        Ty::Obj(members) => {
            let mut inner = parents.to_vec();
            inner.push(name);
            let mut properties = Map::new();
            let mut fields = Map::new();
            let mut required = Vec::new();
            for (key, (member, optional)) in members {
                let (base, nullable) = split_nullable(member);
                let (schema, field) = prop(&format!("{path}.{key}"), &inner, &base)?;
                if !optional && !nullable {
                    required.push(Value::String(key.clone()));
                }
                properties.insert(key.clone(), schema);
                fields.insert(key.clone(), field);
            }
            // The attribute schema lists the fields a stored object must have (`Blocks::fits` and core's
            // REST validation check it); an object with none required has no `required`.
            let mut schema = json!({ "type": "object", "properties": properties });
            if !required.is_empty() {
                schema["required"] = Value::Array(required.clone());
            }
            (
                schema,
                json!({ "kind": "object", "label": label, "fields": fields, "required": required }),
            )
        }
        other => return Err((path.to_string(), other.clone())),
    })
}

/// `ctaHref` → `["cta", "href"]`, `image_url` → `["image", "url"]`.
fn words(name: &str) -> Vec<String> {
    let mut out: Vec<String> = Vec::new();
    let mut word = String::new();
    for c in name.chars() {
        if c == '_' || c == '-' || c == '[' || c == ']' || (c.is_ascii_uppercase() && !word.is_empty()) {
            if !word.is_empty() {
                out.push(std::mem::take(&mut word));
            }
            if !c.is_ascii_uppercase() {
                continue;
            }
        }
        word.push(c.to_ascii_lowercase());
    }
    if !word.is_empty() {
        out.push(word);
    }
    out
}

/// `ctaHref` → `Cta href`: the field's label in the sidebar.
fn label(name: &str) -> String {
    let mut out = words(name).join(" ");
    if let Some(first) = out.get_mut(..1) {
        first.make_ascii_uppercase();
    }
    out
}

const MEDIA: &[&str] = &[
    "image",
    "img",
    "photo",
    "picture",
    "avatar",
    "logo",
    "thumbnail",
    "thumb",
    "cover",
    "poster",
    "media",
    "video",
    "src",
];
const LINK: &[&str] = &["href", "url", "link", "uri", "to"];

/// How a text prop is edited, by its name: `media` (a URL from the Media Library), `url`, or `text`.
fn text_kind(name: &str, parents: &[&str]) -> &'static str {
    let own = words(name);
    let Some(last) = own.last() else { return "text" };
    if MEDIA.contains(&last.as_str()) {
        return "media";
    }
    if LINK.contains(&last.as_str()) {
        // `imageUrl`, or the `url` of an `image: { url, alt }`.
        let around = own[..own.len() - 1]
            .iter()
            .cloned()
            .chain(parents.iter().flat_map(|p| words(p)));
        return if ["url", "src", "uri"].contains(&last.as_str())
            && around.into_iter().any(|w| MEDIA.contains(&w.as_str()))
        {
            "media"
        } else {
            "url"
        };
    }
    "text"
}

/// `T | null | undefined` → (T, true).
fn split_nullable(ty: &Ty) -> (Ty, bool) {
    match ty {
        Ty::Union(items) => {
            let rest: Vec<Ty> = items
                .iter()
                .filter(|t| !matches!(t, Ty::Null | Ty::Undefined))
                .cloned()
                .collect();
            let nullable = rest.len() != items.len();
            let base = if rest.len() == 1 {
                rest[0].clone()
            } else {
                Ty::Union(rest)
            };
            (base, nullable)
        }
        other => (other.clone(), false),
    }
}

/// The `blocks` entry of `schema.php`.
pub fn schema_php(blocks: &[Block]) -> String {
    use crate::compile::{php_json, php_str};
    let mut out = String::from("    ],\n    'blocks' => [\n");
    for b in blocks {
        let react_island = b
            .react_island
            .as_ref()
            .map(|ns| format!(", 'reactIsland' => {}", php_str(ns)))
            .unwrap_or_default();
        out.push_str(&format!(
            "        {} => ['tag' => {}, 'component' => {}, 'attributes' => {}, 'fields' => {}, 'required' => {}, 'children' => {}{react_island}],\n",
            php_str(&b.name),
            php_str(&b.tag),
            php_str(&b.component),
            php_json(&Value::Object(b.attributes.clone())),
            php_json(&Value::Object(b.fields.clone())),
            php_json(&json!(b.required)),
            b.children
        ));
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;
    use indexmap::IndexMap;

    fn obj(fields: &[(&str, Ty, bool)]) -> Ty {
        Ty::Obj(
            fields
                .iter()
                .map(|(k, t, o)| (k.to_string(), (t.clone(), *o)))
                .collect::<IndexMap<_, _>>(),
        )
    }

    fn span() -> Span {
        Span {
            file: 0,
            start: 0,
            end: 0,
        }
    }

    fn lits(values: &[&str]) -> Ty {
        Ty::Union(values.iter().map(|v| Ty::StrLit(v.to_string())).collect())
    }

    #[test]
    fn a_tag_is_its_kebab_case_block_name() {
        assert_eq!(kebab("Callout"), "callout");
        assert_eq!(kebab("CodeGroup"), "code-group");
    }

    #[test]
    fn plain_props_are_fields_by_type_and_name() {
        let props = obj(&[
            ("title", Ty::Str, false),
            ("image", Ty::Str, true),
            ("logoUrl", Ty::Str, true),
            ("imageAlt", Ty::Str, true),
            ("ctaHref", Ty::Str, true),
            ("ctaLabel", Ty::Str, true),
            ("count", Ty::Num, true),
            ("dark", Ty::Bool, true),
            ("variant", lits(&["light", "dark"]), false),
            ("note", Ty::Union(vec![Ty::Str, Ty::Null]), false),
            ("children", Ty::Html, true),
        ]);
        let b = block("acme", "sp/components/hero.tsx#Hero", &props, span()).unwrap();
        assert_eq!(b.name, "acme/hero");
        assert!(b.children);
        assert_eq!(b.required, ["title", "variant"]);
        let kinds: Vec<(&str, &str)> = b
            .fields
            .iter()
            .map(|(k, f)| (k.as_str(), f["kind"].as_str().unwrap()))
            .collect();
        assert_eq!(
            kinds,
            [
                ("title", "text"),
                ("image", "media"),
                ("logoUrl", "media"),
                ("imageAlt", "text"),
                ("ctaHref", "url"),
                ("ctaLabel", "text"),
                ("count", "number"),
                ("dark", "boolean"),
                ("variant", "choice"),
                ("note", "text"),
            ]
        );
        assert_eq!(b.fields["ctaHref"]["label"], "Cta href");
        assert_eq!(b.fields["variant"]["options"], json!(["light", "dark"]));
        assert_eq!(
            b.attributes["variant"],
            json!({ "type": "string", "enum": ["light", "dark"] })
        );
        assert_eq!(b.attributes["count"], json!({ "type": "number" }));
    }

    #[test]
    fn lists_and_objects_are_repeaters_and_groups() {
        let tier = obj(&[
            ("name", Ty::Str, false),
            ("price", Ty::Num, false),
            ("features", Ty::Array(Box::new(Ty::Str)), true),
            ("featured", Ty::Bool, true),
        ]);
        let props = obj(&[
            ("tiers", Ty::Array(Box::new(tier)), false),
            ("cta", obj(&[("label", Ty::Str, false), ("href", Ty::Str, false)]), true),
            ("image", obj(&[("url", Ty::Str, false), ("alt", Ty::Str, true)]), true),
        ]);
        let b = block("acme", "sp/components/pricing.tsx#Pricing", &props, span()).unwrap();
        assert_eq!(
            b.attributes["tiers"],
            json!({ "type": "array", "items": { "type": "object", "properties": {
                "name": { "type": "string" },
                "price": { "type": "number" },
                "features": { "type": "array", "items": { "type": "string" } },
                "featured": { "type": "boolean" },
            }, "required": ["name", "price"] } })
        );
        // An object with nothing required has no `required` in its schema.
        assert!(b.attributes["image"].get("required").is_some());
        let optional = obj(&[("settings", obj(&[("dense", Ty::Bool, true)]), true)]);
        let o = block("acme", "sp/components/x.tsx#X", &optional, span()).unwrap();
        assert!(
            o.attributes["settings"].get("required").is_none(),
            "{}",
            o.attributes["settings"]
        );
        let tiers = &b.fields["tiers"];
        assert_eq!(tiers["kind"], "list");
        assert_eq!(tiers["item"]["kind"], "object");
        assert_eq!(tiers["item"]["required"], json!(["name", "price"]));
        assert_eq!(tiers["item"]["fields"]["features"]["kind"], "list");
        assert_eq!(tiers["item"]["fields"]["features"]["item"]["kind"], "text");
        assert_eq!(b.fields["cta"]["fields"]["href"]["kind"], "url");
        assert_eq!(b.fields["cta"]["fields"]["label"]["kind"], "text");
        // The `url` of an `image` object is a picture, its `alt` text.
        assert_eq!(b.fields["image"]["fields"]["url"]["kind"], "media");
        assert_eq!(b.fields["image"]["fields"]["alt"]["kind"], "text");
    }

    #[test]
    fn a_prop_a_block_cannot_hold_is_named_with_its_path() {
        for (props, message) in [
            (
                obj(&[("onClick", Ty::Fn(vec![], Box::new(Ty::Void)), false)]),
                "prop `onClick` is a function",
            ),
            (obj(&[("icon", Ty::Html, false)]), "prop `icon` is JSX.Element"),
            (
                obj(&[("items", Ty::Array(Box::new(obj(&[("at", Ty::Date, false)]))), false)]),
                "prop `items[].at` is Date",
            ),
            (
                obj(&[("grid", Ty::Array(Box::new(Ty::Array(Box::new(Ty::Num)))), false)]),
                "prop `grid` is number[][]",
            ),
        ] {
            let err = block("acme", "sp/components/c.tsx#Card", &props, span()).unwrap_err();
            assert!(err.message.contains(message), "{message}: {}", err.message);
            assert!(err.message.contains("which a block can't hold"), "{}", err.message);
        }
    }

    #[test]
    fn schema_php_carries_the_fields() {
        let b = block(
            "acme",
            "sp/components/c.tsx#Card",
            &obj(&[("title", Ty::Str, false)]),
            span(),
        )
        .unwrap();
        let php = schema_php(&[b]);
        assert!(
            php.contains("'acme/card' => ['tag' => 'Card', 'component' => 'sp/components/c.tsx#Card', 'attributes' => ['title' => ['type' => 'string']], 'fields' => ['title' => ['kind' => 'text', 'label' => 'Title']], 'required' => ['title'], 'children' => false],"),
            "{php}"
        );
    }

    #[test]
    fn labels_and_words_split_camel_and_snake_case() {
        assert_eq!(words("ctaHref"), ["cta", "href"]);
        assert_eq!(words("image_url"), ["image", "url"]);
        assert_eq!(label("backgroundImage"), "Background image");
        assert_eq!(text_kind("backgroundImage", &[]), "media");
        assert_eq!(text_kind("url", &["logo"]), "media");
        assert_eq!(text_kind("url", &["cta"]), "url");
        assert_eq!(text_kind("linkText", &[]), "text");
    }
}
