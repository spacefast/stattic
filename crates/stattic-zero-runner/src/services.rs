//! The platform-service broker: Gravatar, spam checking, and mail.
//!
//! One implementation serves both execution tiers. Zero calls it in-process
//! through a host function on the QuickJS context; the Functions relay spawns
//! it as a one-shot executor over stdio, the same shape the DB broker already
//! uses. Neither tier ships a second copy, so a tenant cannot observe a
//! difference in behaviour between them — which is the whole promise of the
//! shared client in `@spacefast/common/contracts/runtime-services`.
//!
//! Nothing here is reachable with a tenant-supplied URL. A frame names a
//! service and an operation; this module owns every upstream it can contact,
//! and [`SERVICE_UPSTREAM_HOSTS`] names them so the runtime's egress allowlist
//! can be built from that list rather than a second copy of it.
//!
//! Identity arrives in the process environment under the `SPACEFAST_` prefix the
//! execution contract reserves, so tenant variables cannot shadow it, and it
//! never crosses back into JavaScript in any form.
//!
//! The platform brokers no third-party service key. Gravatar profiles are public
//! and are read as such. Spam checking spends the SITE's own Akismet key — the
//! one its Jetpack connection provisions — under
//! [`SITE_AKISMET_KEY_ENV`], the name Akismet itself resolves first. A space that
//! has no such key gets a refusal, not a key belonging to somebody else.

use std::cell::RefCell;
use std::io::Read;
use std::sync::OnceLock;
use std::time::Duration;

use serde::Deserialize;
use serde_json::{json, Map, Value};

use stattic_runtime_egress::address_allowed;
use ureq::http::Uri;
use ureq::unversioned::resolver::{DefaultResolver, ResolvedSocketAddrs, Resolver};
use ureq::unversioned::transport::{DefaultConnector, NextTimeout};

use crate::broker::BrokerRefusal;
use crate::execution::ExecutionMode;

/// Every host this module can reach. Exported for the runtime egress allowlist
/// to consume, so the set of upstreams is declared once.
pub const SERVICE_UPSTREAM_HOSTS: &[&str] =
    &["api.gravatar.com", "gravatar.com", "rest.akismet.com"];

const GRAVATAR_PROFILE_BASE: &str = "https://api.gravatar.com/v3/profiles/";
const AKISMET_BASE: &str = "https://rest.akismet.com/1.1/";

/// Akismet asks integrators to identify themselves in this exact shape.
const AKISMET_USER_AGENT: &str = "Spacefast/1.0 | Akismet/1.1";

/// Where a space's Akismet key comes from: the site's own configuration, under
/// the name Akismet resolves before anything else.
///
/// Akismet's `get_api_key()` reads `WPCOM_API_KEY` when it is defined and falls
/// back to the `wordpress_api_key` option otherwise, and on a Jetpack-connected
/// site that option is filled by an `akismet.getAPIKey` call over the site's own
/// Jetpack connection. Both of those live above the WordPress boot line, which
/// this runner serves below — it can reach neither an option row nor Jetpack's
/// XML-RPC client. So it reads the one form that is site configuration rather
/// than site state, and the platform keeps no key of its own to lend.
const SITE_AKISMET_KEY_ENV: &str = "WPCOM_API_KEY";

/// A visitor is waiting behind every one of these calls, on a PHP-FPM worker
/// this space shares. A slow upstream must surface as a refusal quickly rather
/// than hold the slot until the request itself times out.
const SERVICE_HTTP_TIMEOUT: Duration = Duration::from_secs(5);
const EMAIL_HTTP_TIMEOUT: Duration = Duration::from_secs(15);
/// Each send holds two FPM workers: the waiting handler and the mail endpoint.
/// A box has 10 by default, so this leaves room for the endpoint and visitors.
const EMAIL_IN_FLIGHT_MAX: usize = 4;

/// Upstream bodies are small — a profile document or the literal `true`. A
/// larger response means something other than the service we asked for.
const SERVICE_RESPONSE_MAX_BYTES: u64 = 256 * 1024;
const CONTENT_RESPONSE_MAX_BYTES: u64 = 2 * 1024 * 1024;

/// The frame limit. Generous enough for a long comment plus its metadata, and
/// far under what MySQL or the relay would accept.
pub(crate) const SERVICE_FRAME_MAX_BYTES: usize = 1024 * 1024;

thread_local! {
    static SERVICE_GRANT: RefCell<ServiceGrant> = const { RefCell::new(ServiceGrant::NONE) };
    static EXECUTION_MODE: RefCell<Option<ExecutionMode>> = const { RefCell::new(None) };
}

/// Which services this invocation may reach.
///
/// The generated host only installs the clients a version declared, but that is
/// convenience, not the boundary: this check runs inside the broker, on the
/// frame itself, so an ungranted service is refused even if something upstream
/// of it were wrong.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub(crate) struct ServiceGrant {
    pub gravatar: bool,
    pub spam: bool,
    pub email: bool,
    pub content: bool,
    pub storage: bool,
    pub connectors: bool,
}

impl ServiceGrant {
    pub(crate) const NONE: Self = Self {
        gravatar: false,
        spam: false,
        email: false,
        content: false,
        storage: false,
        connectors: false,
    };

    /// Parses the comma-separated wire grant the relay passes to the executor.
    /// Fails closed: an absent or unreadable grant reaches nothing, and so does
    /// a name outside [`WIRE_GRANTS`].
    pub(crate) fn from_wire(raw: &str) -> Self {
        let mut grant = Self::NONE;
        for token in raw.split(',').map(str::trim) {
            if let Some((_, service)) = WIRE_GRANTS.iter().find(|(name, _)| *name == token) {
                grant.permit(service);
            }
        }
        grant
    }

    fn permit(&mut self, service: &str) {
        match service {
            "gravatar" => self.gravatar = true,
            "spam" => self.spam = true,
            "email" => self.email = true,
            "content" => self.content = true,
            "storage" => self.storage = true,
            "connectors" => self.connectors = true,
            _ => {}
        }
    }

    fn permits(self, service: &str) -> bool {
        match service {
            "gravatar" => self.gravatar,
            "spam" => self.spam,
            "email" => self.email,
            "content" => self.content,
            "storage" => self.storage,
            "connectors" => self.connectors,
            _ => false,
        }
    }
}

/// The environment variable the relay hands this executor its grant in.
pub(crate) const SERVICE_BROKER_GRANT_ENV: &str = "SPACEFAST_SERVICE_BROKER_GRANT";

/// Each capability name the wire grant may carry, and the service it admits.
/// The names are the Functions capability vocabulary in
/// packages/common/src/contracts/functions.ts; the storage grant reuses that
/// tier's `storage.read` spelling rather than inventing a second one.
/// `wire_grants_match_the_shared_functions_contract` pins this table to the
/// generated functions-wire.generated.json in both directions.
const WIRE_GRANTS: &[(&str, &str)] = &[
    ("gravatar.profile", "gravatar"),
    ("spam.check", "spam"),
    ("email.send", "email"),
    ("connectors.call", "connectors"),
    ("storage.read", "storage"),
];

pub(crate) fn set_grant(grant: ServiceGrant) {
    SERVICE_GRANT.with(|state| *state.borrow_mut() = grant);
}

pub(crate) fn set_execution_mode(mode: Option<ExecutionMode>) {
    EXECUTION_MODE.with(|state| *state.borrow_mut() = mode);
}

/// The mode the invocation on this thread is running under, for the brokers
/// that answer differently per mode: the database broker refuses a write under
/// `Action`, and the fetch broker spends a shorter budget under `Write`, where
/// the call is holding an open transaction. `None` outside an invocation.
pub(crate) fn execution_mode() -> Option<ExecutionMode> {
    EXECUTION_MODE.with(|state| *state.borrow())
}

fn grant() -> ServiceGrant {
    SERVICE_GRANT.with(|state| *state.borrow())
}

#[derive(Debug, Deserialize)]
struct ServiceFrame {
    service: String,
    operation: String,
    #[serde(default)]
    payload: Map<String, Value>,
}

/// Per-invocation identity, read once from the environment.
///
/// The blog URL is the space's own canonical origin and is supplied by the
/// runtime, never by the caller: Akismet partitions reputation by it, so a
/// tenant that could name it could spend — or poison — another space's standing.
#[derive(Default)]
struct ServiceConfig {
    connectors_url: Option<String>,
    connectors_token: Option<String>,
    connectors_visitor: Option<String>,
    /// The site's own key, not the platform's. See [`SITE_AKISMET_KEY_ENV`].
    akismet_key: Option<String>,
    blog_url: Option<String>,
    /// The primary sending domain from this Space's trusted route config.
    email_domain: Option<String>,
    invocation_id: String,
    email_url: Option<String>,
    email_grant: Option<String>,
    email_slots_root: Option<String>,
    content_url: Option<String>,
    content_cookie: Option<String>,
    content_authorization: Option<String>,
}

impl ServiceConfig {
    fn from_env() -> Self {
        Self::from_lookup(|name| std::env::var(name).ok())
    }

    /// Split from [`Self::from_env`] so which name carries which value can be
    /// asserted without mutating the process environment out from under every
    /// other test sharing it.
    fn from_lookup(lookup: impl Fn(&str) -> Option<String>) -> Self {
        let value = |name: &str| {
            lookup(name)
                .map(|value| value.trim().to_string())
                .filter(|value| !value.is_empty())
        };
        Self {
            connectors_url: value("SPACEFAST_SERVICE_CONNECTORS_URL"),
            connectors_token: value("SPACEFAST_SERVICE_CONNECTORS_TOKEN"),
            connectors_visitor: value("SPACEFAST_SERVICE_CONNECTORS_VISITOR"),
            akismet_key: value(SITE_AKISMET_KEY_ENV),
            blog_url: value("SPACEFAST_SERVICE_BLOG_URL"),
            email_domain: value("SPACEFAST_SERVICE_EMAIL_DOMAIN")
                .map(|domain| domain.to_ascii_lowercase()),
            invocation_id: value("SPACEFAST_SERVICE_INVOCATION_ID").unwrap_or_default(),
            email_url: value("SPACEFAST_SERVICE_EMAIL_URL"),
            email_grant: value("SPACEFAST_SERVICE_EMAIL_GRANT"),
            email_slots_root: value("SPACEFAST_SERVICE_USAGE_ROOT"),
            content_url: value("SPACEFAST_SERVICE_CONTENT_URL"),
            content_cookie: value("SPACEFAST_SERVICE_CONTENT_COOKIE"),
            content_authorization: value("SPACEFAST_SERVICE_CONTENT_AUTHORIZATION"),
        }
    }
}

/// One frame in, one JSON document out. Refusals are in-band and typed: the
/// caller is tenant code that must be able to branch on a stable code, not read
/// a transport status it never sees.
pub(crate) fn handle_service_frame(raw: &str) -> String {
    match execute_service_frame(raw) {
        Ok(result) => json!({ "ok": true, "result": result }).to_string(),
        Err(error) => error.refusal_json(),
    }
}

fn execute_service_frame(raw: &str) -> Result<Value, BrokerRefusal> {
    if raw.len() > SERVICE_FRAME_MAX_BYTES {
        return Err(BrokerRefusal::new(
            "service_payload_invalid",
            "The service frame is too large.",
        ));
    }
    let frame: ServiceFrame = serde_json::from_str(raw).map_err(|_| {
        BrokerRefusal::new("service_payload_invalid", "The service frame is not valid.")
    })?;
    if !grant().permits(&frame.service) {
        return Err(BrokerRefusal::new(
            "service_capability_denied",
            format!(
                "This version did not declare the {} capability.",
                frame.service
            ),
        ));
    }
    let read_only = execution_mode().is_some_and(|mode| mode == ExecutionMode::Read);
    if read_only
        && matches!(
            (frame.service.as_str(), frame.operation.as_str()),
            ("spam", "report_spam" | "report_ham")
                | ("email", "send")
                // Storage writes leave a mark outside the database, so a read
                // handler — replayable, and re-run for every subscription
                // refresh — is refused one before the transport is consulted.
                | ("storage", "put" | "delete")
        )
    {
        return Err(BrokerRefusal::new(
            "service_read_only",
            "A Zero read handler cannot emit an external effect.",
        ));
    }
    let config = ServiceConfig::from_env();
    match (frame.service.as_str(), frame.operation.as_str()) {
        ("connectors", "call") => connectors_call(&config, &frame.payload, read_only),
        ("gravatar", "profile") => gravatar_profile(&frame.payload),
        ("spam", "check") => spam_check(&config, &frame.payload),
        ("spam", "report_spam") => spam_report(&config, &frame.payload, "submit-spam"),
        ("spam", "report_ham") => spam_report(&config, &frame.payload, "submit-ham"),
        ("email", "send") => email_send(&config, &frame.payload),
        ("content", "query") => Err(content_query_retired()),
        ("storage", "list") => storage_call(&config, "storage.list", &frame.payload),
        ("storage", "get") => storage_call(&config, "storage.get", &frame.payload),
        ("storage", "delete") => storage_call(&config, "storage.delete", &frame.payload),
        ("storage", "put") => Err(storage_put_unsupported()),
        _ => Err(BrokerRefusal::new(
            "service_operation_unknown",
            format!(
                "{}.{} is not a service operation.",
                frame.service, frame.operation
            ),
        )),
    }
}

fn connector_body(config: &ServiceConfig, payload: &Map<String, Value>, read_only: bool) -> Value {
    let mut body = payload.clone();
    body.insert(
        "visitor".into(),
        config
            .connectors_visitor
            .as_deref()
            .and_then(|raw| serde_json::from_str(raw).ok())
            .unwrap_or(Value::Null),
    );
    body.insert(
        "requestId".into(),
        Value::String(config.invocation_id.clone()),
    );
    // The caller surface is the broker's to state, never the frame's: inside a
    // Zero invocation it is a Zero handler, and the one-shot broker the
    // Functions relay spawns serves a worker.
    body.insert(
        "surface".into(),
        Value::String(
            if execution_mode().is_some() {
                "zero"
            } else {
                "function"
            }
            .into(),
        ),
    );
    let name = payload
        .get("handler")
        .and_then(|handler| handler.get("name"))
        .and_then(Value::as_str)
        .unwrap_or("");
    body.insert(
        "handler".into(),
        json!({ "name": name, "mode": if read_only { "read" } else { "write" }, "callIndex": payload.get("handler").and_then(|handler| handler.get("callIndex")).and_then(Value::as_u64).unwrap_or(0) }),
    );
    Value::Object(body)
}

fn connectors_call(
    config: &ServiceConfig,
    payload: &Map<String, Value>,
    read_only: bool,
) -> Result<Value, BrokerRefusal> {
    let unavailable = || {
        BrokerRefusal::new(
            "service_upstream_unavailable",
            "The connector service could not be reached.",
        )
    };
    let (Some(url), Some(token)) = (
        config.connectors_url.as_deref(),
        config.connectors_token.as_deref(),
    ) else {
        return Err(BrokerRefusal::new(
            "service_not_configured",
            "This version has no connector credential.",
        ));
    };
    // Both URL and credential are supplied by PHP; tenant frames cannot choose an upstream.
    let response = connector_agent()
        .post(url)
        .header("content-type", "application/json")
        .header("authorization", &format!("Bearer {token}"))
        .send(
            connector_body(config, payload, read_only)
                .to_string()
                .as_bytes(),
        )
        .map_err(|_| unavailable())?;
    let status = response.status().as_u16();
    let value: Value =
        serde_json::from_str(&read_content_body(response)?).map_err(|_| unavailable())?;
    if status >= 400 {
        let code = match value.get("code").and_then(Value::as_str) {
            Some("connector_write_in_read_handler") => "connector_write_in_read_handler",
            Some("connector_preview_write_not_allowed") => "connector_preview_write_not_allowed",
            Some("connector_visitor_proof_invalid") => "connector_visitor_proof_invalid",
            Some("connector_write_sign_in_required") => "connector_write_sign_in_required",
            _ if status == 403 => "connector_forbidden",
            _ => "service_upstream_unavailable",
        };
        return Err(BrokerRefusal::new(code, "The connector call was refused."));
    }
    Ok(value.get("data").cloned().unwrap_or(value))
}

/* -------------------------------------------------------------------------- */
/* Space content                                                               */
/* -------------------------------------------------------------------------- */

/// The retired batch-query lane.
///
/// `ctx.content.query` sent `spacefast.content.query` to the Space's content
/// endpoint, which answered it out of a compiled content schema. That schema
/// format and the WordPress projection that executed against it were both
/// retired: the engine now serves content models as Abilities. There is
/// nothing left upstream to forward this frame to, so the
/// runner answers it here instead of spending a round trip to collect a generic
/// upstream refusal that names no cause.
///
/// The code is stable and distinct on purpose: a handler that catches it can
/// tell "this Space cannot answer content queries any more" from "the content
/// service is down", and the message names the remedy.
fn content_query_retired() -> BrokerRefusal {
    BrokerRefusal::new(
        "content_query_retired",
        "ctx.content.query is retired. Read content through the Space's WordPress REST API, or move the app to First.",
    )
}

/* -------------------------------------------------------------------------- */
/* Space storage                                                               */
/* -------------------------------------------------------------------------- */

/// Why a handler cannot write bytes.
///
/// Not a stub standing in for work that is nearly done: there is no transport
/// for handler-initiated bytes anywhere in this runtime today, and pretending
/// otherwise would mean a `put` that reports success over a write that never
/// happened. The service frame is synchronous JSON capped at
/// `SERVICE_FRAME_MAX_BYTES`, so it is the wrong shape for object bytes even
/// once a destination exists; a streaming path is its own lane. Reads and the
/// trash below go over the Space content endpoint, which already exists.
///
/// Agents are not blocked by this: `zero/storage-upload` uploads for real
/// inside WordPress, where the media library and its capability checks live.
fn storage_put_unsupported() -> BrokerRefusal {
    BrokerRefusal::new(
        "storage_put_unsupported",
        "Zero handlers cannot upload bytes. Use the zero/storage-upload ability.",
    )
}

/// One storage operation, answered by the Space's own content endpoint.
///
/// The same transport `content_query` uses, and the same authority: the runtime
/// forwards this request's access evidence and the endpoint decides. A handler
/// running without it is refused there rather than here — the endpoint owns
/// that verdict, and this must not shadow it with a guess.
fn storage_call(
    config: &ServiceConfig,
    operation: &str,
    payload: &Map<String, Value>,
) -> Result<Value, BrokerRefusal> {
    let Some(url) = config.content_url.as_deref() else {
        return Err(BrokerRefusal::new(
            "service_not_configured",
            "This runtime has no Space content endpoint.",
        ));
    };
    if !content_url_valid(url) {
        return Err(BrokerRefusal::new(
            "service_not_configured",
            "The Space content endpoint is invalid.",
        ));
    }
    let mut body = payload.clone();
    // Reserved names: the endpoint reads who is asking from the evidence the
    // runtime attached, never from a field tenant code can set.
    for reserved in ["operation", "principal", "managed", "authorization"] {
        body.remove(reserved);
    }
    body.insert(
        "operation".to_string(),
        Value::String(operation.to_string()),
    );
    let encoded = Value::Object(body).to_string();
    if encoded.len() > SERVICE_FRAME_MAX_BYTES {
        return Err(BrokerRefusal::new(
            "service_payload_invalid",
            "The storage request is too large.",
        ));
    }
    let response = content_request(config, url)
        .send(encoded.as_bytes())
        .map_err(|error| match error {
            ureq::Error::StatusCode(status) => BrokerRefusal::new(
                "storage_upstream_refused",
                format!("The Space storage service answered {status}."),
            ),
            _ => BrokerRefusal::new(
                "storage_upstream_unavailable",
                "The Space storage service could not be reached.",
            ),
        })?;
    serde_json::from_str(&read_content_body(response)?).map_err(|_| {
        BrokerRefusal::new(
            "storage_response_invalid",
            "The Space storage service returned an unreadable response.",
        )
    })
}

fn content_request(
    config: &ServiceConfig,
    url: &str,
) -> ureq::RequestBuilder<ureq::typestate::WithBody> {
    let mut request = content_agent()
        .post(url)
        .header("accept", "application/json")
        .header("content-type", "application/json");
    if let Some(cookie) = config.content_cookie.as_deref() {
        request = request.header("cookie", cookie);
    }
    if let Some(authorization) = config.content_authorization.as_deref() {
        request = request.header("x-sf-authorization", authorization);
    }
    request
}

fn content_url_valid(url: &str) -> bool {
    let Some(authority_and_path) = url.strip_prefix("https://") else {
        return false;
    };
    let Some((authority, path)) = authority_and_path.split_once('/') else {
        return false;
    };
    !authority.is_empty() && !authority.contains(['@', '\\']) && path == "__spacefast/content.php"
}

/* -------------------------------------------------------------------------- */
/* Gravatar                                                                    */
/* -------------------------------------------------------------------------- */

/// A Gravatar profile, read straight from Gravatar.
///
/// Unauthenticated on purpose: a profile is a public document, and the only
/// credential that could go on this request would be a platform-held developer
/// token — a key the platform brokers on a space's behalf, which is precisely
/// what this module does not do.
fn gravatar_profile(payload: &Map<String, Value>) -> Result<Value, BrokerRefusal> {
    let hash = required_str(payload, "hash")?;
    // The client hashes; this only proves the frame is a hash, so a malformed
    // one cannot be pasted into a URL path.
    if hash.len() != 64 || !hash.bytes().all(|byte| byte.is_ascii_hexdigit()) {
        return Err(BrokerRefusal::new(
            "service_payload_invalid",
            "A Gravatar identifier must be a SHA-256 hex digest.",
        ));
    }

    let request = agent()
        .get(format!("{GRAVATAR_PROFILE_BASE}{hash}"))
        .header("accept", "application/json");

    let response = match request.call() {
        Ok(response) => response,
        Err(ureq::Error::StatusCode(404)) => return Ok(Value::Null),
        Err(ureq::Error::StatusCode(429)) => {
            return Err(BrokerRefusal::new(
                "service_rate_limited",
                "Gravatar is rate limiting this space.",
            ))
        }
        Err(ureq::Error::StatusCode(status)) => {
            return Err(BrokerRefusal::new(
                "service_upstream_refused",
                format!("Gravatar answered {status}."),
            ))
        }
        Err(_) => {
            return Err(BrokerRefusal::new(
                "service_upstream_unavailable",
                "Gravatar could not be reached.",
            ))
        }
    };

    let document: Value = serde_json::from_str(&read_body(response)?).map_err(|_| {
        BrokerRefusal::new(
            "service_upstream_unavailable",
            "Gravatar returned an unreadable profile.",
        )
    })?;

    // Projected, never passed through: an upstream field addition must not
    // silently become part of this contract.
    Ok(json!({
        "hash": hash,
        "displayName": optional_field(&document, "display_name"),
        "profileUrl": optional_field(&document, "profile_url"),
        "avatarUrl": optional_field(&document, "avatar_url"),
        "location": optional_field(&document, "location"),
        "description": optional_field(&document, "description"),
        "pronouns": optional_field(&document, "pronouns"),
        "verifiedAccounts": verified_accounts(&document),
    }))
}

fn optional_field(document: &Value, name: &str) -> Value {
    match document.get(name) {
        Some(Value::String(value)) if !value.is_empty() => Value::String(value.clone()),
        _ => Value::Null,
    }
}

fn verified_accounts(document: &Value) -> Value {
    let Some(Value::Array(entries)) = document.get("verified_accounts") else {
        return Value::Array(Vec::new());
    };
    Value::Array(
        entries
            .iter()
            .filter_map(|entry| {
                let service = entry.get("service_type")?.as_str()?;
                let url = entry.get("url")?.as_str()?;
                Some(json!({
                    "service": service,
                    "url": url,
                    "label": optional_field(entry, "service_label"),
                }))
            })
            .collect(),
    )
}

/* -------------------------------------------------------------------------- */
/* Spam                                                                        */
/* -------------------------------------------------------------------------- */

fn spam_check(
    config: &ServiceConfig,
    payload: &Map<String, Value>,
) -> Result<Value, BrokerRefusal> {
    let response = akismet_call(config, payload, "comment-check")?;
    let discard = response
        .headers()
        .get("x-akismet-pro-tip")
        .and_then(|value| value.to_str().ok())
        .is_some_and(|value| value.eq_ignore_ascii_case("discard"));
    let body = read_body(response)?;
    let verdict = body.trim();
    // Akismet answers with the literal words. Anything else means the call was
    // malformed or the key was refused, and guessing "not spam" there would
    // silently disable the check.
    match verdict {
        "true" => Ok(json!({ "spam": true, "discard": discard })),
        "false" => Ok(json!({ "spam": false, "discard": false })),
        _ => Err(BrokerRefusal::new(
            "service_upstream_refused",
            "The spam service returned an unexpected verdict.",
        )),
    }
}

fn spam_report(
    config: &ServiceConfig,
    payload: &Map<String, Value>,
    endpoint: &str,
) -> Result<Value, BrokerRefusal> {
    akismet_call(config, payload, endpoint)?;
    Ok(Value::Null)
}

fn akismet_call(
    config: &ServiceConfig,
    payload: &Map<String, Value>,
    endpoint: &str,
) -> Result<ureq::http::Response<ureq::Body>, BrokerRefusal> {
    let Some(key) = &config.akismet_key else {
        return Err(BrokerRefusal::new(
            "service_not_configured",
            "This site has no Akismet key, so spam checking is unavailable. Its Jetpack connection provisions one.",
        ));
    };
    let Some(blog) = &config.blog_url else {
        return Err(BrokerRefusal::new(
            "service_not_configured",
            "This space has no canonical origin to check against.",
        ));
    };

    let mut form: Vec<(String, String)> = vec![
        // The site's own key, travelling as a request parameter against the
        // bare API host — the same shape Akismet's own client uses, which is
        // what keeps this reachable from a single declared upstream rather than
        // a per-key subdomain no allowlist could name.
        ("api_key".to_string(), key.clone()),
        // Runtime-owned, never from the payload: it is the reputation
        // partition, and a caller that could set it could spend another
        // space's standing.
        ("blog".to_string(), blog.clone()),
        ("blog_charset".to_string(), "UTF-8".to_string()),
        (
            "comment_content".to_string(),
            required_str(payload, "content")?.to_string(),
        ),
        (
            "user_ip".to_string(),
            required_str(payload, "userIp")?.to_string(),
        ),
    ];
    for (field, param) in [
        ("userAgent", "user_agent"),
        ("referrer", "referrer"),
        ("permalink", "permalink"),
        ("type", "comment_type"),
        ("authorName", "comment_author"),
        ("authorEmail", "comment_author_email"),
        ("authorUrl", "comment_author_url"),
        ("authorRole", "user_role"),
        ("createdAt", "comment_date_gmt"),
    ] {
        if let Some(Value::String(value)) = payload.get(field) {
            if !value.is_empty() {
                form.push((param.to_string(), value.clone()));
            }
        }
    }
    if let Some(Value::Array(languages)) = payload.get("languages") {
        let joined = languages
            .iter()
            .filter_map(Value::as_str)
            .collect::<Vec<_>>()
            .join(",");
        if !joined.is_empty() {
            form.push(("blog_lang".to_string(), joined));
        }
    }

    let pairs = form
        .iter()
        .map(|(name, value)| (name.as_str(), value.as_str()));
    agent()
        .post(format!("{AKISMET_BASE}{endpoint}"))
        .header("user-agent", AKISMET_USER_AGENT)
        .send_form(pairs)
        .map_err(|error| match error {
            ureq::Error::StatusCode(status) => BrokerRefusal::new(
                "service_upstream_refused",
                format!("The spam service answered {status}."),
            ),
            _ => BrokerRefusal::new(
                "service_upstream_unavailable",
                "The spam service could not be reached.",
            ),
        })
}

/* -------------------------------------------------------------------------- */
/* Email                                                                       */
/* -------------------------------------------------------------------------- */

/// Attempt one send through the site's WordPress mail transport.
fn email_send(
    config: &ServiceConfig,
    payload: &Map<String, Value>,
) -> Result<Value, BrokerRefusal> {
    let Some(domain) = config.email_domain.as_deref() else {
        return Err(BrokerRefusal::new(
            "service_not_configured",
            "Email can't send yet. It needs the Transactional email beta and a custom primary domain with verified DKIM. The Space's Domains page, or GET /v1/spaces/{spaceId}/email, says which step is left.",
        ));
    };
    let from = payload
        .get("from")
        .and_then(|value| value.get("email"))
        .and_then(Value::as_str)
        .unwrap_or_default();
    if !email_sender_matches(from, domain) {
        return Err(BrokerRefusal::new(
            "email_sender_unverified",
            format!("The From address must use this Space's primary domain: {domain}."),
        ));
    }
    let (Some(url), Some(grant), Some(slots_root)) = (
        config.email_url.as_deref(),
        config.email_grant.as_deref(),
        config.email_slots_root.as_deref(),
    ) else {
        return Err(BrokerRefusal::new(
            "service_not_configured",
            "The site mail transport is not configured.",
        ));
    };
    if !email_url_valid(url) {
        return Err(BrokerRefusal::new(
            "service_not_configured",
            "The site mail transport is not configured.",
        ));
    }
    // Held until this function returns; the OS releases it if the runner dies.
    let _slot = email_slot(slots_root).ok_or_else(|| {
        BrokerRefusal::new(
            "service_upstream_unavailable",
            "The mail transport is busy. Try again shortly.",
        )
    })?;
    let encoded = Value::Object(payload.clone()).to_string();
    let response = email_agent()
        .post(url)
        .header("content-type", "application/json")
        .header("x-sf-mail-grant", grant)
        .send(encoded.as_bytes())
        .map_err(|error| {
            match error {
                ureq::Error::StatusCode(status) => {
                    eprintln!("space mail endpoint answered status={status}");
                }
                _ => eprintln!("space mail endpoint could not be reached"),
            }
            email_transport_unavailable()
        })?;
    let body = read_body(response).map_err(|_| {
        eprintln!("space mail endpoint body could not be read");
        email_transport_unavailable()
    })?;
    let receipt: EmailReceipt = serde_json::from_str(&body).map_err(|_| {
        eprintln!("space mail endpoint body was not a receipt");
        email_transport_unavailable()
    })?;
    Ok(Value::Bool(receipt.accepted))
}

/// One of the box's send slots, or None when none can be held. Lock files because
/// each handler runs in its own runner process. The mail endpoint writes quota to
/// this same storage, so a box that cannot open a slot could not send anyway.
fn email_slot(root: &str) -> Option<std::fs::File> {
    let directory = std::path::Path::new(root).join("runtime");
    std::fs::create_dir_all(&directory).ok()?;
    (0..EMAIL_IN_FLIGHT_MAX).find_map(|slot| {
        let file = std::fs::OpenOptions::new()
            .create(true)
            .truncate(false)
            .write(true)
            .open(directory.join(format!("space-mail-slot-{slot}.lock")))
            .ok()?;
        file.try_lock().ok()?;
        Some(file)
    })
}

#[derive(Deserialize)]
struct EmailReceipt {
    accepted: bool,
}

fn email_transport_unavailable() -> BrokerRefusal {
    BrokerRefusal::new(
        "service_upstream_unavailable",
        "The mail transport could not be invoked.",
    )
}

/// Longer than the platform services because a send boots WordPress, and no
/// redirects because the grant must not follow one.
fn email_agent() -> &'static ureq::Agent {
    static AGENT: OnceLock<ureq::Agent> = OnceLock::new();
    AGENT.get_or_init(|| {
        ureq::Agent::new_with_config(
            ureq::config::Config::builder()
                .timeout_global(Some(EMAIL_HTTP_TIMEOUT))
                .max_redirects(0)
                .build(),
        )
    })
}

/// HTTPS everywhere; plain HTTP only to loopback, where the runtime tests serve.
fn email_url_valid(url: &str) -> bool {
    let path = "/__spacefast/mail.php";
    let authority = match (
        url.strip_prefix("https://"),
        url.strip_prefix("http://127.0.0.1:"),
    ) {
        (Some(rest), _) => rest.strip_suffix(path),
        (_, Some(rest)) => rest
            .strip_suffix(path)
            .filter(|port| port.chars().all(|c| c.is_ascii_digit())),
        _ => None,
    };
    authority.is_some_and(|value| !value.is_empty() && !value.contains(['@', '\\', '/', '?', '#']))
}

fn email_sender_matches(address: &str, expected_domain: &str) -> bool {
    let Some((local, domain)) = address.split_once('@') else {
        return false;
    };
    domain.eq_ignore_ascii_case(expected_domain)
        && !local.is_empty()
        && local.len() <= 64
        && local.split('.').all(|atom| {
            !atom.is_empty()
                && atom.bytes().all(|byte| {
                    byte.is_ascii_alphanumeric() || b"!#$%&'*+-/=?^_`{|}~".contains(&byte)
                })
        })
}

/* -------------------------------------------------------------------------- */
/* Shared plumbing                                                             */
/* -------------------------------------------------------------------------- */

/// One agent for the whole process. `ureq::get`/`ureq::post` build a use-once
/// agent per call, which rebuilds the rustls config — a full copy of the webpki
/// root store — on every connect and throws the connection pool away. An
/// invocation that checks spam and resolves a few profiles would pay a fresh
/// handshake each time, with a visitor waiting.
fn agent() -> &'static ureq::Agent {
    static AGENT: OnceLock<ureq::Agent> = OnceLock::new();
    AGENT.get_or_init(|| {
        ureq::Agent::new_with_config(
            ureq::config::Config::builder()
                .timeout_global(Some(SERVICE_HTTP_TIMEOUT))
                .build(),
        )
    })
}

/// The Space content endpoint's own agent. The URL names the visitor's host,
/// whose DNS a custom-domain owner controls, and the request carries the
/// visitor's access evidence. So it follows no redirect, speaks only HTTPS,
/// skips any proxy, and connects to no address the runtime egress policy
/// denies (loopback, link-local, private and other infrastructure ranges).
fn content_agent() -> &'static ureq::Agent {
    static AGENT: OnceLock<ureq::Agent> = OnceLock::new();
    AGENT.get_or_init(|| {
        let config = ureq::Agent::config_builder()
            .timeout_global(Some(SERVICE_HTTP_TIMEOUT))
            .https_only(true)
            .max_redirects(0)
            .proxy(None)
            .build();
        ureq::Agent::with_parts(config, DefaultConnector::default(), PublicAddressResolver)
    })
}

/// Resolves through the system resolver, then refuses the whole answer when any
/// address is one the runtime egress policy denies, so a mixed answer cannot
/// fall through to the denied address.
#[derive(Debug)]
struct PublicAddressResolver;

impl Resolver for PublicAddressResolver {
    fn resolve(
        &self,
        uri: &Uri,
        config: &ureq::config::Config,
        timeout: NextTimeout,
    ) -> Result<ResolvedSocketAddrs, ureq::Error> {
        let resolved = DefaultResolver::default().resolve(uri, config, timeout)?;
        if resolved.is_empty()
            || resolved
                .iter()
                .any(|address| !address_allowed(address.ip()))
        {
            return Err(ureq::Error::HostNotFound);
        }
        Ok(resolved)
    }
}

/// The connector call's own agent, shared the same way: a longer budget than
/// the platform services, no redirects (the credential must not follow one),
/// and error statuses returned as responses so their `code` can be read.
fn connector_agent() -> &'static ureq::Agent {
    static AGENT: OnceLock<ureq::Agent> = OnceLock::new();
    AGENT.get_or_init(|| {
        ureq::Agent::new_with_config(
            ureq::config::Config::builder()
                .timeout_global(Some(Duration::from_secs(27)))
                .http_status_as_error(false)
                .max_redirects(0)
                .build(),
        )
    })
}

fn required_str<'a>(
    payload: &'a Map<String, Value>,
    field: &str,
) -> Result<&'a str, BrokerRefusal> {
    payload
        .get(field)
        .and_then(Value::as_str)
        .filter(|value| !value.is_empty())
        .ok_or_else(|| {
            BrokerRefusal::new(
                "service_payload_invalid",
                format!("The {field} field is required."),
            )
        })
}

fn read_body(response: ureq::http::Response<ureq::Body>) -> Result<String, BrokerRefusal> {
    read_body_bounded(
        response.into_body().into_reader(),
        SERVICE_RESPONSE_MAX_BYTES,
        "service_response_too_large",
        "The service response exceeded its size limit.",
    )
}

fn read_content_body(response: ureq::http::Response<ureq::Body>) -> Result<String, BrokerRefusal> {
    read_body_bounded(
        response.into_body().into_reader(),
        CONTENT_RESPONSE_MAX_BYTES,
        "content_response_too_large",
        "The Space content response exceeded the Zero service limit.",
    )
}

fn read_body_bounded(
    reader: impl Read,
    max_bytes: u64,
    too_large_code: &'static str,
    too_large_message: &'static str,
) -> Result<String, BrokerRefusal> {
    let mut body = Vec::new();
    reader
        .take(max_bytes + 1)
        .read_to_end(&mut body)
        .map_err(|_| {
            BrokerRefusal::new(
                "service_upstream_unavailable",
                "The service response could not be read.",
            )
        })?;
    if body.len() as u64 > max_bytes {
        return Err(BrokerRefusal::new(too_large_code, too_large_message));
    }
    String::from_utf8(body).map_err(|_| {
        BrokerRefusal::new(
            "service_upstream_unavailable",
            "The service response could not be read.",
        )
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    fn frame(service: &str, operation: &str, payload: Value) -> String {
        set_execution_mode(None);
        set_grant(ServiceGrant {
            gravatar: true,
            spam: true,
            email: true,
            content: true,
            storage: true,
            connectors: true,
        });
        handle_service_frame(
            &json!({ "service": service, "operation": operation, "payload": payload }).to_string(),
        )
    }

    fn refusal(raw: &str) -> (String, String) {
        let value: Value = serde_json::from_str(raw).expect("a JSON refusal");
        assert_eq!(value["ok"], Value::Bool(false), "expected a refusal: {raw}");
        (
            value["code"].as_str().unwrap_or_default().to_string(),
            value["message"].as_str().unwrap_or_default().to_string(),
        )
    }

    #[test]
    fn unknown_operations_are_refused_by_name() {
        let (code, message) = refusal(&frame("spam", "delete_everything", json!({})));
        assert_eq!(code, "service_operation_unknown");
        assert!(message.contains("spam.delete_everything"));
        // A service that does not exist cannot be granted either, and the grant
        // is checked first — so it never reaches the operation table at all.
        let (code, _) = refusal(&frame("sms", "send", json!({})));
        assert_eq!(code, "service_capability_denied");
    }

    /// Answers one request with `response` and hands back what it received.
    fn email_endpoint(response: &'static str) -> (String, std::thread::JoinHandle<String>) {
        use std::io::Write;
        let listener = std::net::TcpListener::bind("127.0.0.1:0").expect("bind");
        let url = format!(
            "http://127.0.0.1:{}/__spacefast/mail.php",
            listener.local_addr().expect("address").port()
        );
        let handle = std::thread::spawn(move || {
            let (mut stream, _) = listener.accept().expect("accept");
            stream
                .set_read_timeout(Some(Duration::from_secs(5)))
                .expect("read timeout");
            let mut received = Vec::new();
            let mut chunk = [0_u8; 4096];
            loop {
                let read = stream.read(&mut chunk).expect("read");
                assert_ne!(
                    read, 0,
                    "the broker closed before sending the whole request"
                );
                received.extend_from_slice(&chunk[..read]);
                let text = String::from_utf8_lossy(&received);
                if let Some((head, body)) = text.split_once("\r\n\r\n") {
                    let length = head
                        .lines()
                        .find_map(|line| {
                            line.to_ascii_lowercase()
                                .strip_prefix("content-length: ")
                                .map(|value| value.parse::<usize>().expect("length"))
                        })
                        .unwrap_or(0);
                    if body.len() >= length {
                        break;
                    }
                }
            }
            stream.write_all(response.as_bytes()).expect("write");
            String::from_utf8_lossy(&received).into_owned()
        });
        (url, handle)
    }

    fn email_attempt(url: String) -> Result<Value, BrokerRefusal> {
        let config = ServiceConfig {
            email_domain: Some("example.com".to_string()),
            email_url: Some(url),
            email_grant: Some("signed-grant".to_string()),
            email_slots_root: Some(
                tempfile::tempdir()
                    .expect("temp dir")
                    .keep()
                    .to_str()
                    .expect("utf-8")
                    .to_string(),
            ),
            ..ServiceConfig::from_env()
        };
        let payload = json!({ "from": { "email": "hello@example.com" }, "subject": "Hi" });
        email_send(&config, payload.as_object().expect("object"))
    }

    #[test]
    fn email_sends_the_grant_and_returns_the_transport_result() {
        let (url, endpoint) = email_endpoint(
            "HTTP/1.1 200 OK\r\ncontent-length: 18\r\nconnection: close\r\n\r\n{\"accepted\":false} ",
        );
        assert_eq!(email_attempt(url).expect("receipt"), Value::Bool(false));
        let received = endpoint.join().expect("endpoint");
        assert!(received.starts_with("POST /__spacefast/mail.php "));
        assert!(received
            .to_ascii_lowercase()
            .contains("x-sf-mail-grant: signed-grant"));
        assert!(received.contains("\"subject\":\"Hi\""));
    }

    #[test]
    fn email_reports_a_failed_or_unreadable_endpoint_as_unavailable() {
        for response in [
            "HTTP/1.1 502 Bad Gateway\r\ncontent-length: 0\r\nconnection: close\r\n\r\n",
            "HTTP/1.1 200 OK\r\ncontent-length: 15\r\nconnection: close\r\n\r\n<h1>Error</h1> \n",
            "HTTP/1.1 302 Found\r\nlocation: https://elsewhere.example/\r\ncontent-length: 0\r\nconnection: close\r\n\r\n",
        ] {
            let (url, endpoint) = email_endpoint(response);
            let refusal = email_attempt(url).expect_err("refused");
            let (code, _) = super::tests::refusal(&refusal.refusal_json());
            assert_eq!(code, "service_upstream_unavailable", "{response}");
            endpoint.join().expect("endpoint");
        }
        let refused = email_attempt("http://127.0.0.1:1/__spacefast/mail.php".to_string())
            .expect_err("unreachable");
        let (code, _) = super::tests::refusal(&refused.refusal_json());
        assert_eq!(code, "service_upstream_unavailable");
    }

    #[test]
    fn email_refuses_without_calling_the_endpoint_when_every_slot_is_busy() {
        let root = tempfile::tempdir().expect("temp dir");
        let root_path = root.path().to_str().expect("utf-8").to_string();
        let held: Vec<_> = (0..EMAIL_IN_FLIGHT_MAX)
            .map(|_| email_slot(&root_path).expect("free slot"))
            .collect();
        assert!(email_slot(&root_path).is_none());
        let config = ServiceConfig {
            email_domain: Some("example.com".to_string()),
            // Nothing listens here, so reaching it would report a different message.
            email_url: Some("http://127.0.0.1:1/__spacefast/mail.php".to_string()),
            email_grant: Some("signed-grant".to_string()),
            email_slots_root: Some(root_path.clone()),
            ..ServiceConfig::from_env()
        };
        let payload = json!({ "from": { "email": "hello@example.com" }, "subject": "Hi" });
        let refusal = email_send(&config, payload.as_object().expect("object")).expect_err("busy");
        let (code, message) = super::tests::refusal(&refusal.refusal_json());
        assert_eq!(code, "service_upstream_unavailable");
        assert!(message.contains("busy"), "{message}");
        drop(held);
        assert!(email_slot(&root_path).is_some());
        assert!(email_slot("/dev/null/not-a-directory").is_none());
    }

    #[test]
    fn email_only_posts_to_the_mail_endpoint_over_a_safe_transport() {
        assert!(email_url_valid("https://box.example/__spacefast/mail.php"));
        assert!(email_url_valid(
            "http://127.0.0.1:8080/__spacefast/mail.php"
        ));
        for url in [
            "http://box.example/__spacefast/mail.php",
            "https://box.example/elsewhere.php",
            "https://user@box.example/__spacefast/mail.php",
            "https:///__spacefast/mail.php",
            "http://127.0.0.1:80/x/__spacefast/mail.php",
        ] {
            assert!(!email_url_valid(url), "{url}");
        }
    }

    #[test]
    fn email_senders_use_only_the_primary_domain() {
        assert!(email_sender_matches(
            "orders+receipt@EXAMPLE.COM",
            "example.com"
        ));
        assert!(email_sender_matches(
            "other.sender@example.com",
            "example.com"
        ));
        for address in [
            "sender@sub.example.com",
            "sender@example.com.attacker.test",
            "sender@other.test",
            "sender@other.test@example.com",
            "sender@example.com\r\nBcc: victim@example.com",
            "@example.com",
            "sender..name@example.com",
        ] {
            assert!(
                !email_sender_matches(address, "example.com"),
                "accepted {address}"
            );
        }
    }

    /// The batch-query lane is gone from the engine, and a frozen capsule still
    /// calls it. It gets a code of its own rather than an upstream refusal that
    /// names no cause, and it never spends a round trip to learn that.
    #[test]
    fn the_retired_content_query_lane_refuses_by_name() {
        let (code, message) = refusal(&frame(
            "content",
            "query",
            json!({ "queries": { "posts": { "collection": "posts" } } }),
        ));
        assert_eq!(code, "content_query_retired");
        assert!(message.contains("WordPress REST API"), "{message}");
    }

    #[test]
    fn malformed_frames_are_refused_before_any_upstream() {
        let (code, _) = refusal(&handle_service_frame("not json"));
        assert_eq!(code, "service_payload_invalid");
        let oversized = "x".repeat(SERVICE_FRAME_MAX_BYTES + 1);
        let (code, _) = refusal(&handle_service_frame(&oversized));
        assert_eq!(code, "service_payload_invalid");
    }

    #[test]
    fn oversized_content_responses_are_refused_without_parsing_truncated_json() {
        let error = read_body_bounded(
            std::io::Cursor::new(vec![b'x'; 5]),
            4,
            "content_response_too_large",
            "too large",
        )
        .expect_err("the fifth byte must cross the limit");
        let (code, message) = refusal(&error.refusal_json());
        assert_eq!(code, "content_response_too_large");
        assert_eq!(message, "too large");
    }

    #[test]
    fn a_gravatar_identifier_must_be_a_digest() {
        // Anything that is not a digest would otherwise be pasted into a URL
        // path, so this is refused before the request is built.
        for identifier in ["../../admin", "", &"z".repeat(64), "abc"] {
            let (code, _) = refusal(&frame("gravatar", "profile", json!({ "hash": identifier })));
            assert_eq!(code, "service_payload_invalid", "for {identifier}");
        }
    }

    #[test]
    fn spam_spends_the_sites_own_key_and_refuses_before_calling_without_one() {
        // The key is the site's, under the name Akismet resolves. The name the
        // platform used to broker one under carries nothing now: a value there
        // leaves spam unconfigured rather than lending a key to a space.
        let brokered = ServiceConfig::from_lookup(|name| {
            (name == "SPACEFAST_SERVICE_AKISMET_KEY").then(|| "brokered-key".to_string())
        });
        assert_eq!(brokered.akismet_key, None);
        let site_owned = ServiceConfig::from_lookup(|name| {
            (name == SITE_AKISMET_KEY_ENV).then(|| "  site-key  ".to_string())
        });
        assert_eq!(site_owned.akismet_key.as_deref(), Some("site-key"));

        // No site key is set in the test environment, so this proves the order:
        // configuration is checked before any network work.
        let (code, _) = refusal(&frame(
            "spam",
            "check",
            json!({ "content": "hi", "userIp": "203.0.113.9" }),
        ));
        assert_eq!(code, "service_not_configured");

        set_execution_mode(Some(ExecutionMode::Read));
        let (code, _) = refusal(&handle_service_frame(
            &json!({
                "service": "spam",
                "operation": "report_spam",
                "payload": { "content": "hi", "userIp": "203.0.113.9" }
            })
            .to_string(),
        ));
        assert_eq!(code, "service_read_only");
        set_execution_mode(None);
    }

    #[test]
    fn storage_never_reports_a_write_it_cannot_perform() {
        // `put` is refused by name in every mode, ahead of any transport
        // question: there is no path for handler-initiated bytes, so the one
        // thing this must never do is answer `ok`.
        let (code, message) = refusal(&frame(
            "storage",
            "put",
            json!({ "filename": "a.txt", "contentBase64": "aGk=" }),
        ));
        assert_eq!(code, "storage_put_unsupported");
        // The refusal points at the surface that does upload for real.
        assert!(message.contains("zero/storage-upload"), "{message}");

        // Trashing a file is an effect outside the database, so a replayable
        // read handler is refused it before the endpoint is consulted — while
        // listing stays available and gets as far as the transport check.
        // Dispatched directly rather than through `frame()`, which resets the
        // execution mode as part of its per-call setup.
        set_execution_mode(Some(ExecutionMode::Read));
        let (code, _) = refusal(&handle_service_frame(
            &json!({ "service": "storage", "operation": "delete", "payload": { "id": 7 } })
                .to_string(),
        ));
        assert_eq!(code, "service_read_only");
        let (code, _) = refusal(&handle_service_frame(
            &json!({ "service": "storage", "operation": "list", "payload": {} }).to_string(),
        ));
        assert_eq!(code, "service_not_configured");
        set_execution_mode(None);

        // And an ungranted storage call never reaches any of that.
        set_grant(ServiceGrant::NONE);
        let (code, _) = refusal(&handle_service_frame(
            &json!({ "service": "storage", "operation": "list", "payload": {} }).to_string(),
        ));
        assert_eq!(code, "service_capability_denied");
    }

    #[test]
    fn email_requires_a_primary_domain() {
        // Sender authority is checked before invoking the transport.
        let (code, _) = refusal(&frame("email", "send", json!({ "subject": "Hi" })));
        assert_eq!(code, "service_not_configured");
    }

    #[test]
    fn an_undeclared_service_is_refused_by_the_broker_itself() {
        set_grant(ServiceGrant {
            gravatar: true,
            spam: false,
            email: false,
            storage: false,
            connectors: false,
            content: false,
        });
        let (code, message) = refusal(&handle_service_frame(
            &json!({ "service": "spam", "operation": "check", "payload": {} }).to_string(),
        ));
        assert_eq!(code, "service_capability_denied");
        assert!(message.contains("spam"));
        // And the granted one still gets past the gate to its own validation.
        let (code, _) = refusal(&handle_service_frame(
            &json!({ "service": "gravatar", "operation": "profile", "payload": {} }).to_string(),
        ));
        assert_eq!(code, "service_payload_invalid");
    }

    #[test]
    fn connector_calls_forward_runtime_identity_and_authoritative_read_mode() {
        use std::io::Write;
        let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        let url = format!(
            "http://{}/v1/runtime/connectors/calls",
            listener.local_addr().unwrap()
        );
        let server = std::thread::spawn(move || {
            let (mut stream, _) = listener.accept().unwrap();
            stream
                .set_read_timeout(Some(Duration::from_secs(5)))
                .unwrap();
            let mut request = Vec::new();
            let mut chunk = [0; 4096];
            loop {
                let count = stream.read(&mut chunk).unwrap();
                assert_ne!(count, 0);
                request.extend_from_slice(&chunk[..count]);
                if let Some(end) = request.windows(4).position(|window| window == b"\r\n\r\n") {
                    let headers = String::from_utf8_lossy(&request[..end]).to_ascii_lowercase();
                    let length: usize = headers
                        .lines()
                        .find_map(|line| line.strip_prefix("content-length:"))
                        .unwrap()
                        .trim()
                        .parse()
                        .unwrap();
                    if request.len() >= end + 4 + length {
                        break;
                    }
                }
            }
            let answer = r#"{"data":{"state":{"code":"approval_pending","message":"Waiting for approval.","runId":"run_test"}}}"#;
            write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{}", answer.len(), answer).unwrap();
            String::from_utf8(request).unwrap()
        });
        let config = ServiceConfig {
            connectors_url: Some(url),
            connectors_token: Some("version-test-token".into()),
            connectors_visitor: Some(r#"{"subject":"visitor:alice"}"#.into()),
            invocation_id: "request_test".into(),
            ..Default::default()
        };
        let payload = json!({"role":"tracker", "tool":"issues.create", "args":{"title":"New"}, "visitor":{"subject":"forged"}, "requestId":"forged", "surface":"page", "handler":{"name":"issues", "mode":"write"}});
        let answer = connectors_call(&config, payload.as_object().unwrap(), true).unwrap();
        assert_eq!(answer["state"]["code"], "approval_pending");
        let request = server.join().unwrap();
        assert!(request
            .to_ascii_lowercase()
            .contains("authorization: bearer version-test-token"));
        let body: Value = serde_json::from_str(request.split_once("\r\n\r\n").unwrap().1).unwrap();
        assert_eq!(
            body,
            json!({"role":"tracker", "tool":"issues.create", "args":{"title":"New"}, "visitor":{"subject":"visitor:alice"}, "requestId":"request_test", "surface":"function", "handler":{"name":"issues", "mode":"read", "callIndex":0}})
        );
    }

    #[test]
    fn wire_grants_match_the_shared_functions_contract() {
        let contract: Value = serde_json::from_str(include_str!(concat!(
            env!("CARGO_MANIFEST_DIR"),
            "/../../packages/common/src/contracts/functions-wire.generated.json"
        )))
        .expect("the generated Functions wire contract must be valid JSON");
        assert_eq!(
            contract["serviceBrokerGrantEnv"].as_str(),
            Some(SERVICE_BROKER_GRANT_ENV)
        );
        let lane = |name: &str| -> Vec<String> {
            contract["brokers"][name]
                .as_array()
                .unwrap_or_else(|| panic!("the {name} broker lane must be listed"))
                .iter()
                .map(|capability| capability.as_str().unwrap().to_string())
                .collect()
        };

        // Every capability the relay's services lane can forward admits the
        // service before its dot, and nothing else.
        for capability in lane("services") {
            let service = capability.split('.').next().unwrap();
            let grant = ServiceGrant::from_wire(&capability);
            assert!(grant.permits(service), "{capability} must admit {service}");
            let mut only = ServiceGrant::NONE;
            only.permit(service);
            assert_eq!(grant, only, "{capability} must admit only {service}");
        }

        // And every spelling this broker reads is one the contract names.
        let vocabulary: Vec<String> = contract["brokers"]
            .as_object()
            .unwrap()
            .keys()
            .flat_map(|name| lane(name))
            .collect();
        for (name, _) in WIRE_GRANTS {
            assert!(
                vocabulary.iter().any(|capability| capability == name),
                "{name} is not a Functions capability"
            );
        }
    }

    #[test]
    fn an_empty_wire_grant_reaches_nothing() {
        assert_eq!(ServiceGrant::from_wire(""), ServiceGrant::NONE);
        assert_eq!(ServiceGrant::from_wire("db.read,log"), ServiceGrant::NONE);
        assert_eq!(
            ServiceGrant::from_wire("spam.check, email.send"),
            ServiceGrant {
                gravatar: false,
                spam: true,
                email: true,
                content: false,
                storage: false,
                connectors: false,
            }
        );
    }

    #[test]
    fn content_urls_are_runtime_owned_https_entrypoints() {
        assert!(content_url_valid(
            "https://space.example/__spacefast/content.php"
        ));
        for url in [
            "http://space.example/__spacefast/content.php",
            "https://space.example/__spacefast/content.php?target=other",
            "https://user@space.example/__spacefast/content.php",
            "https://space.example/wp-json/wp/v2/posts",
        ] {
            assert!(!content_url_valid(url), "accepted {url}");
        }
    }

    #[test]
    fn content_requests_forward_runtime_owned_access_evidence() {
        let config = ServiceConfig {
            connectors_url: None,
            connectors_token: None,
            connectors_visitor: None,
            akismet_key: None,
            blog_url: None,
            email_domain: None,
            invocation_id: String::new(),
            email_url: None,
            email_grant: None,
            email_slots_root: None,
            content_url: None,
            content_cookie: Some("__Host-spacefast_session=session".to_string()),
            content_authorization: Some("Bearer sfa_access_token".to_string()),
        };
        let request = content_request(&config, "https://space.example/__spacefast/content.php");
        let headers = request
            .headers_ref()
            .expect("valid content request headers");
        assert_eq!(headers["cookie"], "__Host-spacefast_session=session");
        assert_eq!(headers["x-sf-authorization"], "Bearer sfa_access_token");
    }

    #[test]
    fn storage_calls_never_connect_to_denied_addresses() {
        let listener =
            std::net::TcpListener::bind("127.0.0.1:0").expect("bind a loopback listener");
        listener
            .set_nonblocking(true)
            .expect("non-blocking listener");
        let port = listener.local_addr().expect("listener address").port();
        for authority in [
            format!("127.0.0.1:{port}"),
            format!("localhost:{port}"),
            "169.254.169.254".to_string(),
            "10.0.0.1".to_string(),
            "[::1]".to_string(),
        ] {
            let url = format!("https://{authority}/__spacefast/content.php");
            // Only the loopback listener can observe a connection, so refuse
            // each address at the resolver itself, before any connect could
            // time out into the same refusal code.
            let resolved = PublicAddressResolver.resolve(
                &url.parse::<Uri>().expect("a valid content URL"),
                content_agent().config(),
                NextTimeout {
                    after: SERVICE_HTTP_TIMEOUT.into(),
                    ..NextTimeout::default()
                },
            );
            assert!(
                matches!(resolved, Err(ureq::Error::HostNotFound)),
                "{url} resolved to {resolved:?}"
            );
            let config = ServiceConfig::from_lookup(|name| match name {
                "SPACEFAST_SERVICE_CONTENT_URL" => Some(url.clone()),
                "SPACEFAST_SERVICE_CONTENT_AUTHORIZATION" => {
                    Some("Bearer sfa_access_token".to_string())
                }
                _ => None,
            });
            let refusal = storage_call(&config, "get", &Map::new())
                .expect_err("a denied address must be refused");
            assert_eq!(refusal.code, "storage_upstream_unavailable", "{url}");
        }
        match listener.accept() {
            Err(error) if error.kind() == std::io::ErrorKind::WouldBlock => {}
            Ok(_) => panic!("the content request reached a loopback listener"),
            Err(error) => panic!("listener failed: {error}"),
        }
    }

    #[test]
    fn content_requests_follow_no_redirect_and_stay_on_https() {
        let config = content_agent().config();
        assert_eq!(config.max_redirects(), 0);
        assert!(config.https_only());
    }

    #[test]
    fn every_upstream_is_a_declared_host() {
        for base in [GRAVATAR_PROFILE_BASE, AKISMET_BASE] {
            let host = base
                .strip_prefix("https://")
                .and_then(|rest| rest.split('/').next())
                .expect("an https base URL");
            assert!(
                SERVICE_UPSTREAM_HOSTS.contains(&host),
                "{host} is not a declared upstream"
            );
        }
    }
}
