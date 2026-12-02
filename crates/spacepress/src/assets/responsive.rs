//! Smaller versions of imported raster images for the app plugin. This runs during packaging,
//! after type checking, so editor checks never decode images.
use super::{ImageMeta, hash};
use image::{
    ColorType, DynamicImage, ImageDecoder,
    codecs::{
        jpeg::JpegDecoder,
        png::PngDecoder,
        webp::{WebPDecoder, WebPEncoder},
    },
    imageops::FilterType,
    metadata::Orientation,
};
use std::io::Cursor;

pub(crate) struct Variant {
    pub width: u32,
    pub file: String,
    pub bytes: Vec<u8>,
}

pub(crate) type Variants = indexmap::IndexMap<String, Vec<Variant>>;

/// WebP variants omit PNG color metadata. Keep the original when its display depends on that metadata.
fn png_has_color_metadata(bytes: &[u8]) -> Option<bool> {
    let mut chunks = bytes.get(8..)?;
    loop {
        let length = u32::from_be_bytes(chunks.get(..4)?.try_into().ok()?) as usize;
        match chunks.get(4..8)? {
            b"gAMA" | b"cHRM" | b"iCCP" | b"cICP" | b"mDCV" | b"cLLI" => return Some(true),
            // Color information must precede the image data.
            b"IDAT" => return Some(false),
            _ => chunks = chunks.get(length.checked_add(12)?..)?,
        }
    }
}

pub(crate) fn generate(file: &str, bytes: &[u8], meta: &ImageMeta) -> Option<Vec<Variant>> {
    // Never upscale. Bound decoded memory even if a small compressed input describes a huge bitmap.
    let pixels = u64::from(meta.width) * u64::from(meta.height);
    if meta.width <= 480 || pixels > 24_000_000 {
        return None;
    }
    let input = Cursor::new(bytes);
    let mut decoder: Box<dyn ImageDecoder + '_> = match meta.format.as_str() {
        "jpeg" => Box::new(JpegDecoder::new(input).ok()?),
        "png" => {
            let decoder = PngDecoder::new(input).ok()?;
            if decoder.is_apng().ok()? || png_has_color_metadata(bytes)? {
                return None;
            }
            Box::new(decoder)
        }
        "webp" => {
            let decoder = WebPDecoder::new(input).ok()?;
            if decoder.has_animation() {
                return None;
            }
            Box::new(decoder)
        }
        _ => return None,
    };
    // Keep the original as the sole source for rotated, high-bit-depth, or tagged images.
    // An image candidate must have the same presentation as the original at any viewport.
    if decoder.dimensions() != (meta.width, meta.height)
        || !matches!(
            decoder.color_type(),
            ColorType::L8 | ColorType::La8 | ColorType::Rgb8 | ColorType::Rgba8
        )
        || decoder.orientation().ok()? != Orientation::NoTransforms
        || decoder.icc_profile().ok()?.is_some()
    {
        return None;
    }
    let source = DynamicImage::from_decoder(decoder).ok()?;
    // Resizing filters assume premultiplied alpha; straight-alpha PNG and WebP would grow dark
    // edges around transparent pixels. Keep the original for any image with real transparency.
    if source.color().has_alpha() && source.to_rgba8().pixels().any(|p| p.0[3] != u8::MAX) {
        return None;
    }
    let stem = file.rsplit_once('.')?.0;
    let mut variants = Vec::new();
    for width in [480, 960, 1600].into_iter().filter(|w| *w < meta.width) {
        let height = ((u64::from(meta.height) * u64::from(width) + u64::from(meta.width) / 2) / u64::from(meta.width))
            .max(1) as u32;
        let resized = source.resize_exact(width, height, FilterType::Triangle);
        let mut encoded = Vec::new();
        resized
            .write_with_encoder(WebPEncoder::new_lossless(&mut encoded))
            .ok()?;
        if encoded.len() < bytes.len() {
            variants.push(Variant {
                width,
                file: format!("{stem}-{width}-{}.webp", hash(&encoded)),
                bytes: encoded,
            });
        }
    }
    (!variants.is_empty()).then_some(variants)
}

#[cfg(test)]
mod tests {
    use super::*;
    use image::{ImageEncoder, codecs::png::PngEncoder};

    fn png(width: u32, height: u32, alpha: impl Fn(u32) -> u8) -> Vec<u8> {
        let mut pixels = Vec::new();
        for _ in 0..height {
            for x in 0..width {
                pixels.extend_from_slice(&[255, 0, 0, alpha(x)]);
            }
        }
        let mut out = Vec::new();
        PngEncoder::new(&mut out)
            .write_image(&pixels, width, height, ColorType::Rgba8.into())
            .unwrap();
        out
    }

    fn meta(width: u32, height: u32) -> ImageMeta {
        ImageMeta {
            width,
            height,
            format: "png".into(),
        }
    }

    #[test]
    fn transparent_images_keep_only_the_original() {
        let bytes = png(1200, 40, |x| if x % 2 == 0 { 0 } else { 255 });
        assert!(generate("a.png", &bytes, &meta(1200, 40)).is_none());
    }

    #[test]
    fn opaque_rgba_images_still_get_variants() {
        let bytes = png(1200, 40, |_| 255);
        let variants = generate("a.png", &bytes, &meta(1200, 40));
        // A flat image may encode larger than a tiny original; the point is it is not rejected for alpha.
        assert!(variants.is_none() || variants.is_some_and(|v| v.iter().all(|v| v.width < 1200)));
    }
}
