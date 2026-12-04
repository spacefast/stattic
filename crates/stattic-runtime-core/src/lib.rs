// Native-only modules: everything that touches the filesystem or the native
// Zero runner (QuickJS/rlimit) is compiled out of the wasm32-wasip1 build.
// The wasm surface is the pure prepare/transform dispatch in `prepare_abi`.
#[cfg(not(target_family = "wasm"))]
mod catalog_scan;
#[cfg(not(target_family = "wasm"))]
mod cookie_writes;
#[cfg(not(target_family = "wasm"))]
mod decompression;
mod hash;
#[cfg(not(target_family = "wasm"))]
pub mod hygiene;
#[cfg(not(target_family = "wasm"))]
mod io;
pub mod legacy_zero;
#[cfg(not(target_family = "wasm"))]
mod metadata;
mod model;
#[cfg(not(target_family = "wasm"))]
mod route_inventory;
#[cfg(not(target_family = "wasm"))]
mod site_finalize;

pub mod access;
pub mod artifacts;
#[cfg(not(target_family = "wasm"))]
pub mod catalog;
pub mod config;
pub mod content;
pub mod csp;
pub mod egress;
pub mod finalize;
pub mod policy;
pub mod prepare;
pub mod prepare_abi;
pub mod protocol;
#[cfg(not(target_family = "wasm"))]
pub(crate) mod responses;
pub mod routing;
pub mod secret_scan;
mod serving_paths;
mod spacepress_config;
#[cfg(not(target_family = "wasm"))]
pub mod storage;
pub mod transforms;
#[cfg(not(target_family = "wasm"))]
pub mod uploads_mirror;
// Version-root artifacts: filesystem-native, reached only from the native
// finalizer, and now naming the catalog file the native catalog module owns.
#[cfg(not(target_family = "wasm"))]
pub mod version_files;

#[cfg(not(target_family = "wasm"))]
pub use catalog::{read_version_catalog, CatalogDelta, CatalogDigests, FileCatalog};
pub use finalize::FinalizeError;
pub use hash::stable_json_sha256;
#[cfg(not(target_family = "wasm"))]
pub use io::{
    read_site_finalize_input, site_finalize_error_envelope, write_site_finalize_error,
    write_site_finalize_output,
};
pub use model::*;
#[cfg(not(target_family = "wasm"))]
pub use site_finalize::finalize_site;

#[cfg(not(target_family = "wasm"))]
mod zero_v2;

#[cfg(not(target_family = "wasm"))]
mod spacepress;
#[cfg(not(target_family = "wasm"))]
pub use spacepress::recompile as spacepress_recompile;
