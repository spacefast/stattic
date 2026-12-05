//! `"spacepress/ui"` and `"@spacepress/ui"` compiled in Server TSX:
//! zero-React interactive UI primitives (`Tabs`, `Disclosure`, `Modal`, `CopyButton`, `ThemeToggle`)
//! that emit SSR HTML + `@wordpress/interactivity` directives via `\SpacePress\Render\Ui`.
use super::*;

impl Compiler<'_, '_> {
    /// The `"spacepress/ui"` / `"@spacepress/ui"` export an identifier names, if it does.
    pub(super) fn ui_builtin(&mut self, e: &Expr) -> Result<Option<&'static str>> {
        let ExprKind::Ident(n) = &e.kind else { return Ok(None) };
        Ok(match self.resolve(n, e.span)? {
            Resolved::Value(Value::Builtin(Builtin::Ui(name)), _) => Some(name),
            _ => None,
        })
    }

    /// Compiles a built-in UI primitive JSX element (`<Tabs>`, `<Disclosure>`, `<Modal>`,
    /// `<CopyButton>`, `<ThemeToggle>`) to its `\SpacePress\Render\Ui::*` PHP call.
    pub(super) fn ui_component(&mut self, name: &str, props: &Expr, span: Span) -> Result<Out> {
        let ExprKind::Object(fields) = &props.kind else {
            unreachable!("lowering builds a props object literal")
        };
        let mut named: Vec<(&str, &Expr)> = Vec::new();
        for p in fields {
            match p {
                Prop::KV(PropKey::Static(k), v) => named.push((k.as_str(), v)),
                Prop::Spread(x) => {
                    return err_help(
                        x.span,
                        format!("`<{name}>` takes no spread props"),
                        "write each prop out explicitly",
                    );
                }
                _ => return err(span, format!("`<{name}>` takes named props")),
            }
        }
        let allowed: &[&str] = match name {
            "Tabs" => &["items", "defaultTab", "label", "id", "className"],
            "Disclosure" => &["summary", "defaultOpen", "id", "className", "children"],
            "Modal" => &[
                "trigger",
                "title",
                "defaultOpen",
                "closeLabel",
                "id",
                "className",
                "children",
            ],
            "CopyButton" => &["text", "label", "copiedLabel", "timeout", "id", "className", "children"],
            "ThemeToggle" => &[
                "defaultTheme",
                "storageKey",
                "lightLabel",
                "darkLabel",
                "label",
                "id",
                "className",
            ],
            _ => unreachable!("unknown UI builtin `{name}`"),
        };
        for &(k, v) in &named {
            if !allowed.contains(&k) {
                let mut d = Diag::new(v.span, format!("`<{name}>` has no `{k}` prop"));
                if let Some(s) = suggest(k, allowed.iter().copied()) {
                    d = d.help(format!("did you mean `{s}`?"));
                } else {
                    d = d.help(format!("supported props: {}", allowed.join(", ")));
                }
                return Err(d);
            }
        }

        let get = |k: &str| named.iter().find(|(n, _)| *n == k).map(|(_, v)| *v);
        let opt_str = Ty::union([Ty::Str, Ty::Null, Ty::Undefined]);
        let opt_bool = Ty::union([Ty::Bool, Ty::Null, Ty::Undefined]);
        let opt_num = Ty::union([Ty::Num, Ty::Null, Ty::Undefined]);

        let compile_opt = |this: &mut Self, k: &str, want: Option<&Ty>| -> Result<String> {
            match get(k) {
                None => Ok("null".into()),
                Some(v) => {
                    let out = this.expr(v)?;
                    let out = this.finish_value(out, v.span)?;
                    if let Some(w) = want
                        && !assignable(&out.ty, w)
                    {
                        return err(
                            v.span,
                            format!("`<{name} {k}>` takes {}, not {}", w.describe(), out.ty.describe()),
                        );
                    }
                    Ok(out.php)
                }
            }
        };

        let mut php_entries = Vec::new();
        match name {
            "Tabs" => {
                let Some(items_expr) = get("items") else {
                    return err_help(
                        span,
                        "`<Tabs>` needs `items`",
                        "write `<Tabs items={[{ id: \"a\", label: \"Tab A\", content: <p>...</p> }]} />`",
                    );
                };
                let items = self.expr(items_expr)?;
                let items = self.finish_value(items, items_expr.span)?;
                php_entries.push(format!("'items' => {}", items.php));
                for k in ["defaultTab", "label", "id", "className"] {
                    let val = compile_opt(self, k, Some(&opt_str))?;
                    if val != "null" {
                        php_entries.push(format!("{} => {val}", php_str(k)));
                    }
                }
                Ok(Out::atom(
                    format!("\\SpacePress\\Render\\Ui::tabs([{}])", php_entries.join(", ")),
                    Ty::Html,
                ))
            }
            "Disclosure" => {
                let Some(summary_expr) = get("summary") else {
                    return err_help(
                        span,
                        "`<Disclosure>` needs `summary`",
                        "write `<Disclosure summary=\"More info\"><p>Details</p></Disclosure>`",
                    );
                };
                let summary = self.expr(summary_expr)?;
                let summary = self.finish_value(summary, summary_expr.span)?;
                php_entries.push(format!("'summary' => {}", summary.php));
                let default_open = compile_opt(self, "defaultOpen", Some(&opt_bool))?;
                if default_open != "null" {
                    php_entries.push(format!("'defaultOpen' => {default_open}"));
                }
                for k in ["id", "className"] {
                    let val = compile_opt(self, k, Some(&opt_str))?;
                    if val != "null" {
                        php_entries.push(format!("{} => {val}", php_str(k)));
                    }
                }
                let children = compile_opt(self, "children", None)?;
                if children != "null" {
                    php_entries.push(format!("'children' => {children}"));
                }
                Ok(Out::atom(
                    format!("\\SpacePress\\Render\\Ui::disclosure([{}])", php_entries.join(", ")),
                    Ty::Html,
                ))
            }
            "Modal" => {
                let Some(trigger_expr) = get("trigger") else {
                    return err_help(
                        span,
                        "`<Modal>` needs `trigger`",
                        "write `<Modal trigger=\"Open\" title=\"Details\"><p>Body</p></Modal>`",
                    );
                };
                let trigger = self.expr(trigger_expr)?;
                let trigger = self.finish_value(trigger, trigger_expr.span)?;
                php_entries.push(format!("'trigger' => {}", trigger.php));
                let default_open = compile_opt(self, "defaultOpen", Some(&opt_bool))?;
                if default_open != "null" {
                    php_entries.push(format!("'defaultOpen' => {default_open}"));
                }
                for k in ["title", "closeLabel", "id", "className"] {
                    let val = compile_opt(self, k, Some(&opt_str))?;
                    if val != "null" {
                        php_entries.push(format!("{} => {val}", php_str(k)));
                    }
                }
                let children = compile_opt(self, "children", None)?;
                if children != "null" {
                    php_entries.push(format!("'children' => {children}"));
                }
                Ok(Out::atom(
                    format!("\\SpacePress\\Render\\Ui::modal([{}])", php_entries.join(", ")),
                    Ty::Html,
                ))
            }
            "CopyButton" => {
                let Some(text_expr) = get("text") else {
                    return err_help(
                        span,
                        "`<CopyButton>` needs `text`",
                        "write `<CopyButton text=\"npm install spacepress\" />`",
                    );
                };
                let text = self.expr(text_expr)?;
                let text = self.finish_value(text, text_expr.span)?;
                if !assignable(&text.ty, &Ty::Str) {
                    return err(
                        text_expr.span,
                        format!("`<CopyButton text>` takes string, not {}", text.ty.describe()),
                    );
                }
                php_entries.push(format!("'text' => {}", text.php));
                for k in ["label", "copiedLabel", "id", "className"] {
                    let val = compile_opt(self, k, Some(&opt_str))?;
                    if val != "null" {
                        php_entries.push(format!("{} => {val}", php_str(k)));
                    }
                }
                let timeout = compile_opt(self, "timeout", Some(&opt_num))?;
                if timeout != "null" {
                    php_entries.push(format!("'timeout' => {timeout}"));
                }
                let children = compile_opt(self, "children", None)?;
                if children != "null" {
                    php_entries.push(format!("'children' => {children}"));
                }
                Ok(Out::atom(
                    format!("\\SpacePress\\Render\\Ui::copyButton([{}])", php_entries.join(", ")),
                    Ty::Html,
                ))
            }
            "ThemeToggle" => {
                for k in [
                    "defaultTheme",
                    "storageKey",
                    "lightLabel",
                    "darkLabel",
                    "label",
                    "id",
                    "className",
                ] {
                    let val = compile_opt(self, k, Some(&opt_str))?;
                    if val != "null" {
                        php_entries.push(format!("{} => {val}", php_str(k)));
                    }
                }
                Ok(Out::atom(
                    format!("\\SpacePress\\Render\\Ui::themeToggle([{}])", php_entries.join(", ")),
                    Ty::Html,
                ))
            }
            _ => unreachable!("unknown UI builtin `{name}`"),
        }
    }
}
