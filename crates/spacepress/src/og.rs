//! Open Graph cards, rendered with takumi (the `og` feature; native builds only).
//!
//! [`render_default_og_card`] draws the card a site gets when `defineConfig({ meta })` has a title and
//! no Open Graph image: the title, the description and the logo on the style's colors, 1200×630 PNG.
//! [`render_og_node_tree`] renders any takumi node tree, given as JSON (`{ "type": "container",
//! "style": "…", "children": [...] }`), so a host renders its own cards with the same renderer and
//! fonts. Inter (SIL OFL 1.1, `src/og-fonts/`) is bundled; it is the only font the cards use.

use crate::meta::{Image, Resolved as Meta};
use crate::style::Resolved as Style;
use takumi::prelude::{FontResource, FontSource, Fonts, ImageSource, Node, OutputFormat, RenderOptions, Viewport};

type Result<T> = std::result::Result<T, String>;

/// The card's size, the Open Graph image size most sites read.
pub const WIDTH: u32 = 1200;
pub const HEIGHT: u32 = 630;

const INTER_REGULAR: &[u8] = include_bytes!("og-fonts/Inter-Regular.woff2");
const INTER_BOLD: &[u8] = include_bytes!("og-fonts/Inter-Bold.woff2");

fn fonts() -> Result<Fonts> {
    let mut fonts = Fonts::default();
    for bytes in [INTER_REGULAR, INTER_BOLD] {
        fonts
            .register(FontResource::new(FontSource::from_static(bytes)))
            .map_err(|e| format!("the bundled Inter font doesn't load: {e}"))?;
    }
    Ok(fonts)
}

fn css(css: &str) -> Result<takumi::prelude::Style> {
    css.parse()
        .map_err(|e| format!("the card's style `{css}` isn't one takumi reads: {e}"))
}

fn png(node: Node, width: u32, height: u32, images: Vec<(String, Vec<u8>)>) -> Result<Vec<u8>> {
    let fonts = fonts()?;
    let mut sources = std::collections::HashMap::new();
    for (src, bytes) in images {
        let source =
            ImageSource::from_bytes(&bytes).map_err(|e| format!("the card's image `{src}` doesn't decode: {e}"))?;
        sources.insert(std::sync::Arc::<str>::from(src), source);
    }
    let options = RenderOptions::builder()
        .viewport(Viewport::new((width, height)))
        .node(node)
        .fonts(&fonts)
        .images(sources)
        .build();
    let bitmap = takumi::render(options).map_err(|e| format!("the card doesn't render: {e}"))?;
    let mut out = Vec::new();
    takumi::write_image(&bitmap, &mut out, OutputFormat::Png).map_err(|e| format!("the card doesn't encode: {e}"))?;
    Ok(out)
}

/// A color takumi can read: the style's `#hex` value, or a neutral one for other syntaxes.
fn color(value: &str, fallback: &str) -> String {
    if crate::style::luminance(value).is_some() {
        value.to_string()
    } else {
        fallback.to_string()
    }
}

/// The formats the bundled renderer decodes: PNG and SVG. A logo in another format (JPEG, WebP, GIF,
/// AVIF, ICO) is left off the card rather than failing the build.
const DRAWABLE: &[&str] = &[".png", ".svg"];

/// The site's logo as the cards can draw it: an asset in a format the renderer decodes.
fn drawable_logo(meta: &Meta) -> Option<(&str, &[u8])> {
    match &meta.logo {
        Some(Image::Asset { file, bytes }) if DRAWABLE.iter().any(|ext| file.to_ascii_lowercase().ends_with(ext)) => {
            Some((file.as_str(), bytes.as_slice()))
        }
        _ => None,
    }
}

/// The default card for a site: its title (and description) on the style's background, with its
/// logo when the logo is an image file in the build. A 1200×630 PNG.
pub fn render_default_og_card(meta: &Meta, style: &Style) -> Result<Vec<u8>> {
    let colors = if style.appearance == crate::style::Appearance::Dark {
        &style.dark
    } else {
        &style.light
    };
    let background = color(&colors["background"], "#ffffff");
    let foreground = color(&colors["foreground"], "#0a0a0a");
    let muted = color(&colors["muted-foreground"], "#525252");
    let primary = color(&colors["primary"], "#171717");
    let title = meta.title.clone().unwrap_or_default();
    let mut children = Vec::new();
    let mut images = Vec::new();
    if let Some((_, bytes)) = drawable_logo(meta) {
        images.push(("logo".to_string(), bytes.to_vec()));
        children.push(Node::image("logo").with_style(css(
            "height: 96px; width: auto; align-self: flex-start; margin-bottom: 48px;",
        )?));
    }
    // Long titles step down so a card stays two or three lines.
    let size = match title.chars().count() {
        0..=28 => 88,
        29..=56 => 72,
        _ => 56,
    };
    children.push(Node::text(title).with_style(css(&format!(
        "font-size: {size}px; font-weight: 700; line-height: 1.1; letter-spacing: -0.02em; color: {foreground};"
    ))?));
    if let Some(description) = &meta.description {
        children.push(Node::text(description.clone()).with_style(css(&format!(
            "font-size: 34px; line-height: 1.35; margin-top: 28px; color: {muted};"
        ))?));
    }
    let card = Node::container(children).with_style(css(&format!(
        "display: flex; flex-direction: column; justify-content: center; width: 100%; height: 100%; \
         padding: 80px 96px; background-color: {background}; border-bottom: 16px solid {primary}; font-family: Inter;"
    ))?);
    png(card, WIDTH, HEIGHT, images)
}

/// Renders a takumi node tree given as JSON to a PNG of `width`×`height`, with the bundled fonts.
/// `images` are the bytes of each `src` the tree names.
pub fn render_og_node_tree(
    tree: &serde_json::Value,
    width: u32,
    height: u32,
    images: Vec<(String, Vec<u8>)>,
) -> Result<Vec<u8>> {
    let node: Node = serde_json::from_value(tree.clone()).map_err(|e| format!("this isn't a takumi node tree: {e}"))?;
    png(node, width, height, images)
}

/// Where a project's own card is read from, in order: `opengraph-image.tsx` at the root, then in the
/// app directory (`{dir}` is `sp`).
pub const OG_SOURCES: &[&str] = &["opengraph-image.tsx", "{dir}/app/opengraph-image.tsx"];

/// `opengraph-image.tsx`'s card as a takumi node tree. The file's default export returns JSX made of
/// `<div>`, `<span>`, `<p>`, `<h1>`…`<h6>` and `<img>` with `style={{ … }}` objects, text, and these
/// values: `meta.title`, `meta.description`, `meta.logo`, and `style.colors.<role>`, `style.radius`,
/// `style.fonts.<slot>` (the function's parameters may be named anything; the first is meta, the second
/// style). Anything else is a build error that names it: the card is drawn at build time, with no
/// JavaScript runtime.
pub fn opengraph_tree(source: &str, meta: &Meta, style: &Style) -> Result<serde_json::Value> {
    use oxc_allocator::Allocator;
    use oxc_ast::ast as a;
    let allocator = Allocator::default();
    let parsed = oxc_parser::Parser::new(&allocator, source, oxc_span::SourceType::tsx()).parse();
    if let Some(error) = parsed.diagnostics.first() {
        return Err(format!("opengraph-image.tsx doesn't parse: {error}"));
    }
    let mut function = None;
    for statement in &parsed.program.body {
        if let a::Statement::ExportDefaultDeclaration(export) = statement {
            function = match &export.declaration {
                a::ExportDefaultDeclarationKind::FunctionDeclaration(f) => Some(Callable::Function(f)),
                a::ExportDefaultDeclarationKind::ArrowFunctionExpression(f) => Some(Callable::Arrow(f)),
                _ => None,
            };
        }
    }
    let Some(function) = function else {
        return Err("opengraph-image.tsx needs `export default function Image() { return <div>…</div> }`".into());
    };
    let params: Vec<String> = function
        .params()
        .items
        .iter()
        .map(|p| match &p.pattern {
            a::BindingPattern::BindingIdentifier(id) => id.name.to_string(),
            _ => String::new(),
        })
        .collect();
    let colors = if style.appearance == crate::style::Appearance::Dark {
        &style.dark
    } else {
        &style.light
    };
    let scope = Scope {
        meta,
        style,
        colors,
        meta_name: params.first().cloned(),
        style_name: params.get(1).cloned(),
    };
    let body = function
        .returned()
        .ok_or("opengraph-image.tsx's function must return JSX directly")?;
    let a::Expression::JSXElement(element) = body.get_inner_expression() else {
        return Err("opengraph-image.tsx's function must return one JSX element".into());
    };
    scope.element(element)
}

enum Callable<'a, 'b> {
    Function(&'b oxc_ast::ast::Function<'a>),
    Arrow(&'b oxc_ast::ast::ArrowFunctionExpression<'a>),
}

impl<'a, 'b> Callable<'a, 'b> {
    fn params(&self) -> &'b oxc_ast::ast::FormalParameters<'a> {
        match self {
            Callable::Function(f) => &f.params,
            Callable::Arrow(f) => &f.params,
        }
    }

    fn returned(&self) -> Option<&'b oxc_ast::ast::Expression<'a>> {
        use oxc_ast::ast as a;
        let body = match self {
            Callable::Function(f) => f.body.as_ref()?,
            Callable::Arrow(f) => match &f.body {
                a::ArrowFunctionBody::FunctionBody(body) => body,
                other => return other.as_expression(),
            },
        };
        body.statements.iter().find_map(|s| match s {
            a::Statement::ReturnStatement(r) => r.argument.as_ref(),
            _ => None,
        })
    }
}

struct Scope<'s> {
    meta: &'s Meta,
    style: &'s Style,
    colors: &'s crate::style::Colors,
    meta_name: Option<String>,
    style_name: Option<String>,
}

impl Scope<'_> {
    fn element(&self, element: &oxc_ast::ast::JSXElement<'_>) -> Result<serde_json::Value> {
        use oxc_ast::ast as a;
        let a::JSXElementName::Identifier(name) = &element.opening_element.name else {
            return Err("opengraph-image.tsx can use HTML elements only (`<div>`, `<span>`, `<img>`, …)".into());
        };
        let tag = name.name.as_str();
        let mut style = None;
        let mut src = None;
        for attribute in &element.opening_element.attributes {
            let a::JSXAttributeItem::Attribute(attribute) = attribute else {
                return Err("opengraph-image.tsx can't spread attributes".into());
            };
            let a::JSXAttributeName::Identifier(key) = &attribute.name else {
                continue;
            };
            match (key.name.as_str(), &attribute.value) {
                ("style", Some(a::JSXAttributeValue::ExpressionContainer(c))) => {
                    let Some(a::Expression::ObjectExpression(object)) = c.expression.as_expression() else {
                        return Err("opengraph-image.tsx: `style` must be an object literal, `style={{ … }}`".into());
                    };
                    style = Some(self.style_object(object)?);
                }
                ("src", Some(a::JSXAttributeValue::StringLiteral(s))) => {
                    src = Some(serde_json::Value::String(
                        s.value.as_str().unwrap_or_default().to_string(),
                    ))
                }
                ("src", Some(a::JSXAttributeValue::ExpressionContainer(c))) => {
                    src = Some(self.value(c.expression.as_expression().ok_or("an empty `src`")?)?)
                }
                ("alt" | "key" | "width" | "height" | "tw", _) => {}
                (other, _) => {
                    return Err(format!(
                        "opengraph-image.tsx: `{other}` isn't an attribute a card uses; use `style`"
                    ));
                }
            }
        }
        let mut node = serde_json::Map::new();
        if let Some(style) = style {
            node.insert("style".into(), style);
        }
        if tag == "img" {
            node.insert("type".into(), "image".into());
            node.insert("src".into(), src.ok_or("opengraph-image.tsx: `<img>` needs a `src`")?);
            return Ok(serde_json::Value::Object(node));
        }
        if !matches!(
            tag,
            "div" | "span" | "p" | "h1" | "h2" | "h3" | "h4" | "h5" | "h6" | "section" | "header" | "footer" | "main"
        ) {
            return Err(format!(
                "opengraph-image.tsx can't draw `<{tag}>`; use div, span, p, h1–h6 or img"
            ));
        }
        let mut children = Vec::new();
        let mut text = String::new();
        let flush = |text: &mut String, children: &mut Vec<serde_json::Value>| {
            let collapsed = text.split_whitespace().collect::<Vec<_>>().join(" ");
            if !collapsed.is_empty() {
                children.push(serde_json::json!({ "type": "text", "text": collapsed }));
            }
            text.clear();
        };
        for child in &element.children {
            match child {
                a::JSXChild::Text(t) => text.push_str(t.value.as_str()),
                a::JSXChild::ExpressionContainer(c) => match c.expression.as_expression() {
                    None => {}
                    Some(e) => match self.value(e)? {
                        serde_json::Value::String(s) => text.push_str(&s),
                        serde_json::Value::Null => {}
                        other => text.push_str(&other.to_string()),
                    },
                },
                a::JSXChild::Element(e) => {
                    flush(&mut text, &mut children);
                    children.push(self.element(e)?);
                }
                _ => return Err("opengraph-image.tsx can't use fragments or spread children".into()),
            }
        }
        flush(&mut text, &mut children);
        // An element holding only text is a text node with the element's style.
        if children.len() == 1 && children[0]["type"] == "text" && tag != "div" {
            let mut only = children.remove(0);
            if let Some(style) = node.remove("style") {
                only["style"] = style;
            }
            return Ok(only);
        }
        node.insert("type".into(), "container".into());
        node.insert("children".into(), serde_json::Value::Array(children));
        Ok(serde_json::Value::Object(node))
    }

    fn style_object(&self, object: &oxc_ast::ast::ObjectExpression<'_>) -> Result<serde_json::Value> {
        use oxc_ast::ast as a;
        let mut out = serde_json::Map::new();
        for property in &object.properties {
            let a::ObjectPropertyKind::ObjectProperty(p) = property else {
                return Err("opengraph-image.tsx: a `style` object can't spread".into());
            };
            let Some(key) = p.key.literal_name().and_then(|n| n.as_str().map(str::to_string)) else {
                return Err("opengraph-image.tsx: `style` keys must be names".into());
            };
            out.insert(key, self.value(&p.value)?);
        }
        Ok(serde_json::Value::Object(out))
    }

    /// A literal, a template with values, or one of the card's values.
    fn value(&self, expression: &oxc_ast::ast::Expression<'_>) -> Result<serde_json::Value> {
        use oxc_ast::ast as a;
        Ok(match expression.get_inner_expression() {
            a::Expression::StringLiteral(s) => s.value.as_str().unwrap_or_default().to_string().into(),
            a::Expression::NumericLiteral(n) => serde_json::json!(n.value),
            a::Expression::TemplateLiteral(t) => {
                let mut out = String::new();
                for (i, quasi) in t.quasis.iter().enumerate() {
                    out.push_str(
                        quasi
                            .value
                            .cooked
                            .and_then(|c| c.as_str())
                            .unwrap_or(quasi.value.raw.as_str()),
                    );
                    if let Some(e) = t.expressions.get(i) {
                        match self.value(e)? {
                            serde_json::Value::String(s) => out.push_str(&s),
                            other => out.push_str(&other.to_string()),
                        }
                    }
                }
                out.into()
            }
            a::Expression::LogicalExpression(l)
                if l.operator == oxc_syntax::operator::LogicalOperator::Coalesce
                    || l.operator == oxc_syntax::operator::LogicalOperator::Or =>
            {
                match self.value(&l.left)? {
                    serde_json::Value::Null => self.value(&l.right)?,
                    serde_json::Value::String(s) if s.is_empty() => self.value(&l.right)?,
                    left => left,
                }
            }
            other => {
                let path = member_path(other).ok_or_else(|| {
                    format!(
                        "opengraph-image.tsx: the card is drawn at build time, so a value must be a literal or `{}.title`, `{}.colors.primary`, …",
                        self.meta_name.as_deref().unwrap_or("meta"),
                        self.style_name.as_deref().unwrap_or("style")
                    )
                })?;
                self.lookup(&path)?
            }
        })
    }

    fn lookup(&self, path: &[String]) -> Result<serde_json::Value> {
        let root = path.first().map(String::as_str);
        let rest: Vec<&str> = path.iter().skip(1).map(String::as_str).collect();
        if root.is_some() && root == self.meta_name.as_deref() {
            return Ok(match rest.as_slice() {
                ["title"] => self.meta.title.clone().into(),
                ["description"] => self.meta.description.clone().into(),
                ["logo"] => match (&self.meta.logo, drawable_logo(self.meta)) {
                    (_, Some((file, _))) => format!("asset:{file}").into(),
                    (None, None) => serde_json::Value::Null,
                    (Some(_), None) => {
                        return Err(
                            "opengraph-image.tsx: the card can draw meta.logo only when it is a PNG or SVG file in the project, not a URL, a file in public/, or another format".into(),
                        );
                    }
                },
                _ => {
                    return Err(format!(
                        "opengraph-image.tsx: meta has `title`, `description`, `logo`, not `{}`",
                        rest.join(".")
                    ));
                }
            });
        }
        if root.is_some() && root == self.style_name.as_deref() {
            return Ok(match rest.as_slice() {
                ["colors", role] => {
                    let token = crate::style::COLOR_TOKENS
                        .iter()
                        .find(|t| crate::style::color_key(t) == *role);
                    match token {
                        Some(t) => self.colors[*t].clone().into(),
                        None => return Err(format!("opengraph-image.tsx: style.colors has no `{role}`")),
                    }
                }
                ["radius"] => self.style.radius.clone().into(),
                ["fonts", "sans"] => self.style.sans.clone().into(),
                ["fonts", "heading"] => self.style.heading.clone().into(),
                ["fonts", "mono"] => self.style.mono.clone().into(),
                _ => {
                    return Err(format!(
                        "opengraph-image.tsx: style has `colors.<role>`, `radius`, `fonts.<slot>`, not `{}`",
                        rest.join(".")
                    ));
                }
            });
        }
        Err(format!(
            "opengraph-image.tsx can't read `{}` at build time",
            path.join(".")
        ))
    }
}

fn member_path(expression: &oxc_ast::ast::Expression<'_>) -> Option<Vec<String>> {
    use oxc_ast::ast as a;
    match expression {
        a::Expression::Identifier(id) => Some(vec![id.name.to_string()]),
        a::Expression::StaticMemberExpression(m) => {
            let mut path = member_path(m.object.get_inner_expression())?;
            path.push(m.property.name.to_string());
            Some(path)
        }
        a::Expression::ChainExpression(c) => match &c.expression {
            a::ChainElement::StaticMemberExpression(m) => {
                let mut path = member_path(m.object.get_inner_expression())?;
                path.push(m.property.name.to_string());
                Some(path)
            }
            _ => None,
        },
        _ => None,
    }
}

/// The card a build ships for the site, if it ships one: the project's `opengraph-image.tsx` drawn
/// with its meta and style, else the default card when `meta` has a title and no Open Graph image.
/// `read` returns a project file's source by its project-relative path.
pub fn card(meta: &Meta, style: &Style, dir: &str, read: impl Fn(&str) -> Option<String>) -> Result<Option<Vec<u8>>> {
    for candidate in OG_SOURCES {
        let rel = if dir == "." {
            candidate.replace("{dir}/", "").replace("{dir}", ".")
        } else {
            candidate.replace("{dir}", dir)
        };
        if let Some(source) = read(&rel) {
            let tree = opengraph_tree(&source, meta, style).map_err(|e| e.replacen("opengraph-image.tsx", &rel, 1))?;
            let images = drawable_logo(meta)
                .map(|(file, bytes)| vec![(format!("asset:{file}"), bytes.to_vec())])
                .unwrap_or_default();
            return render_og_node_tree(&tree, WIDTH, HEIGHT, images).map(Some);
        }
    }
    if meta.og_image.is_some() || meta.title.is_none() {
        return Ok(None);
    }
    render_default_og_card(meta, style).map(Some)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn size(png: &[u8]) -> (u32, u32) {
        assert_eq!(&png[..8], b"\x89PNG\r\n\x1a\n");
        let word = |at: usize| u32::from_be_bytes(png[at..at + 4].try_into().unwrap());
        (word(16), word(20))
    }

    #[test]
    fn the_default_card_is_a_1200_by_630_png_in_the_style_colors() {
        let meta = Meta {
            title: Some("The Kitchen Sink".into()),
            description: Some("Every SpacePress feature in one site.".into()),
            ..Meta::default()
        };
        let style = crate::style::Config::default().resolve();
        let card = render_default_og_card(&meta, &style).unwrap();
        assert_eq!(size(&card), (WIDTH, HEIGHT));
        assert!(card.len() > 4000, "the card holds text: {} bytes", card.len());
        let blank = render_default_og_card(
            &Meta {
                title: Some(String::new()),
                ..Meta::default()
            },
            &style,
        )
        .unwrap();
        assert_ne!(card, blank, "the title is drawn");
        let dark = crate::style::Config {
            appearance: crate::style::Appearance::Dark,
            ..Default::default()
        }
        .resolve();
        assert_ne!(
            card,
            render_default_og_card(&meta, &dark).unwrap(),
            "the colors come from the style"
        );
    }

    #[test]
    fn a_logo_is_drawn_on_the_card() {
        let svg = br##"<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10" width="10" height="10"><rect width="10" height="10" fill="#b4532a"/></svg>"##;
        let style = crate::style::Config::default().resolve();
        let plain = Meta {
            title: Some("Hi".into()),
            ..Meta::default()
        };
        let logo = Meta {
            logo: Some(Image::Asset {
                file: "meta-logo-0.svg".into(),
                bytes: svg.to_vec(),
            }),
            ..plain.clone()
        };
        assert_ne!(
            render_default_og_card(&plain, &style).unwrap(),
            render_default_og_card(&logo, &style).unwrap()
        );
    }

    fn kitchen() -> (Meta, Style) {
        let meta = Meta {
            title: Some("Kitchen".into()),
            description: Some("Recipes".into()),
            ..Meta::default()
        };
        (meta, crate::style::Config::default().resolve())
    }

    #[test]
    fn opengraph_image_tsx_becomes_a_node_tree_with_the_sites_values() {
        let (meta, style) = kitchen();
        let source = r#"
            import type { PublicMeta, StyleConfig } from "spacepress";
            export default function Image(site: PublicMeta, look: StyleConfig) {
              return (
                <div style={{ display: "flex", width: "100%", height: "100%", backgroundColor: look.colors.primary, padding: 64 }}>
                  <h1 style={{ fontSize: 80, color: look.colors.primaryForeground }}>{site.title}</h1>
                  <p>{`${site.description} · ${site.title}`}</p>
                  <span>{site.logo ?? "no logo"}</span>
                </div>
              );
            }
        "#;
        let tree = opengraph_tree(source, &meta, &style).unwrap();
        assert_eq!(tree["type"], "container");
        assert_eq!(tree["style"]["backgroundColor"], "#171717");
        assert_eq!(tree["style"]["padding"], 64.0);
        assert_eq!(
            tree["children"][0],
            serde_json::json!({ "type": "text", "text": "Kitchen", "style": { "fontSize": 80.0, "color": "#fafafa" } })
        );
        assert_eq!(tree["children"][1]["text"], "Recipes · Kitchen");
        assert_eq!(tree["children"][2]["text"], "no logo");
        let arrow = opengraph_tree("export default (m) => <div>{m.title}</div>;", &meta, &style).unwrap();
        assert_eq!(arrow["children"][0]["text"], "Kitchen");
        let png = card(&meta, &style, "sp", |p| {
            (p == "sp/app/opengraph-image.tsx").then(|| source.to_string())
        })
        .unwrap()
        .unwrap();
        assert_eq!(size(&png), (WIDTH, HEIGHT));
    }

    #[test]
    fn opengraph_image_tsx_refuses_what_it_cannot_draw_at_build_time() {
        let (meta, style) = kitchen();
        for (source, says) in [
            ("export const x = 1;", "needs `export default function"),
            ("export default function I() { return <Logo /> }", "HTML elements only"),
            (
                "export default function I() { return <video /> }",
                "can't draw `<video>`",
            ),
            (
                "export default function I(m) { return <div>{fetch(m.title)}</div> }",
                "drawn at build time",
            ),
            (
                "export default function I(m) { return <div>{m.author}</div> }",
                "meta has `title`",
            ),
            (
                "export default function I(m, s) { return <div style={{ color: s.colors.brand }} /> }",
                "style.colors has no `brand`",
            ),
            (
                "export default function I() { return <div onClick={1} /> }",
                "`onClick` isn't an attribute",
            ),
            (
                "export default function I() { return <div style={x} /> }",
                "must be an object literal",
            ),
            (
                "export default function I() { return <div {...p} /> }",
                "can't spread attributes",
            ),
            ("export default function I() { return <img /> }", "needs a `src`"),
            ("export default function I() { return <div>", "doesn't parse"),
        ] {
            let error = opengraph_tree(source, &meta, &style).unwrap_err();
            assert!(error.contains(says), "{source}: {error}");
        }
    }

    #[test]
    fn a_card_is_drawn_only_when_the_site_has_a_title_and_no_image() {
        let (meta, style) = kitchen();
        assert!(card(&meta, &style, "sp", |_| None).unwrap().is_some());
        let untitled = Meta {
            title: None,
            ..meta.clone()
        };
        assert!(card(&untitled, &style, "sp", |_| None).unwrap().is_none());
        let imaged = Meta {
            og_image: Some(Image::Public("/og.png".into())),
            ..meta
        };
        assert!(card(&imaged, &style, "sp", |_| None).unwrap().is_none());
    }

    #[test]
    fn a_logo_the_renderer_cannot_decode_is_left_off_the_card() {
        let (meta, style) = kitchen();
        for file in [
            "meta-logo-0.jpg",
            "meta-logo-0.webp",
            "meta-logo-0.gif",
            "meta-logo-0.avif",
            "meta-logo-0.ico",
        ] {
            let logo = Meta {
                logo: Some(Image::Asset {
                    file: file.into(),
                    bytes: b"not decodable here".to_vec(),
                }),
                ..meta.clone()
            };
            assert_eq!(
                size(&render_default_og_card(&logo, &style).unwrap()),
                (WIDTH, HEIGHT),
                "{file}"
            );
            // An opengraph-image.tsx that doesn't draw the logo still renders.
            let png = card(&logo, &style, "sp", |p| {
                (p == "opengraph-image.tsx").then(|| "export default (m) => <div>{m.title}</div>;".into())
            });
            assert!(png.unwrap().is_some(), "{file}");
        }
        // Drawing a logo the card can't decode, or one that isn't a project file, names why.
        for logo in [
            Image::Asset {
                file: "meta-logo-0.jpg".into(),
                bytes: Vec::new(),
            },
            Image::Url("https://cdn.example.com/logo.svg".into()),
            Image::Public("/logo.svg".into()),
        ] {
            let meta = Meta {
                logo: Some(logo),
                ..meta.clone()
            };
            let error = opengraph_tree("export default (m) => <img src={m.logo} />;", &meta, &style).unwrap_err();
            assert!(
                error.contains("only when it is a PNG or SVG file in the project"),
                "{error}"
            );
        }
    }

    #[test]
    fn a_node_tree_renders_from_json() {
        let tree = serde_json::json!({
            "type": "container",
            "style": { "width": "100%", "height": "100%", "backgroundColor": "#0f766e" },
            "children": [{ "type": "text", "text": "Docs" }]
        });
        let png = render_og_node_tree(&tree, 600, 315, Vec::new()).unwrap();
        assert_eq!(size(&png), (600, 315));
        let error = render_og_node_tree(&serde_json::json!({ "type": "video" }), 10, 10, Vec::new()).unwrap_err();
        assert!(error.contains("isn't a takumi node tree"), "{error}");
    }
}
