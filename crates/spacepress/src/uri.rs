//! URI encoding for Unicode scalar strings, shared by pure configuration evaluation.
pub fn encode(value: &str, component: bool) -> String {
    encode_with(value, |byte| {
        b"!*'()".contains(&byte) || (!component && b";,/?:@&=+$#".contains(&byte))
    })
}

/// Encode one raw path segment using only RFC 3986 unreserved characters.
pub(crate) fn encode_path_segment(value: &str) -> String {
    encode_with(value, |_| false)
}

fn encode_with(value: &str, keep: impl Fn(u8) -> bool) -> String {
    let mut out = String::new();
    for byte in value.bytes() {
        if byte.is_ascii_alphanumeric() || b"-_.~".contains(&byte) || keep(byte) {
            out.push(char::from(byte));
        } else {
            use std::fmt::Write;
            write!(out, "%{byte:02X}").expect("writing to String");
        }
    }
    out
}
