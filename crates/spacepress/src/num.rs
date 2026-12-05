//! JavaScript number formatting, shared by the evaluator (template literals at
//! build time) and the PHP emitter (literals).

/// ECMAScript ToUint32: truncate, then reduce modulo 2^32.
pub fn to_uint32(x: f64) -> u32 {
    if !x.is_finite() || x == 0.0 {
        0
    } else {
        x.trunc().rem_euclid(4294967296.0) as u32
    }
}

pub fn to_int32(x: f64) -> i32 {
    to_uint32(x) as i32
}

/// The binary bitwise and shift operators on two JS numbers (ECMAScript 13.9, 13.12).
pub fn bitwise(op: crate::ir::BinOp, a: f64, b: f64) -> f64 {
    use crate::ir::BinOp;
    let count = to_uint32(b) & 31;
    match op {
        BinOp::BitAnd => f64::from(to_int32(a) & to_int32(b)),
        BinOp::BitOr => f64::from(to_int32(a) | to_int32(b)),
        BinOp::BitXor => f64::from(to_int32(a) ^ to_int32(b)),
        BinOp::Shl => f64::from(to_int32(a).wrapping_shl(count)),
        BinOp::Shr => f64::from(to_int32(a) >> count),
        BinOp::UShr => f64::from(to_uint32(a) >> count),
        _ => unreachable!("not a bitwise operator"),
    }
}

pub fn round(x: f64) -> f64 {
    if !x.is_finite() || x == 0.0 {
        return x;
    }
    if (-0.5..0.0).contains(&x) {
        return -0.0;
    }
    let floor = x.floor();
    if x - floor < 0.5 { floor } else { floor + 1.0 }
}

pub fn transcendental(method: &str, x: f64) -> Option<f64> {
    if x.is_nan() {
        return Some(f64::NAN);
    }
    Some(match method {
        "log" => {
            if x < 0.0 {
                f64::NAN
            } else if x == 0.0 {
                f64::NEG_INFINITY
            } else if x == 1.0 {
                0.0
            } else if x == f64::INFINITY {
                f64::INFINITY
            } else {
                x.ln()
            }
        }
        "exp" => {
            if x == 0.0 {
                1.0
            } else if x == f64::NEG_INFINITY {
                0.0
            } else if x == f64::INFINITY {
                f64::INFINITY
            } else {
                x.exp()
            }
        }
        "log2" => {
            if x < 0.0 {
                f64::NAN
            } else if x == 0.0 {
                f64::NEG_INFINITY
            } else if x == 1.0 {
                0.0
            } else if x == f64::INFINITY {
                f64::INFINITY
            } else {
                x.log2()
            }
        }
        "log10" => {
            if x < 0.0 {
                f64::NAN
            } else if x == 0.0 {
                f64::NEG_INFINITY
            } else if x == 1.0 {
                0.0
            } else if x == f64::INFINITY {
                f64::INFINITY
            } else {
                x.log10()
            }
        }
        "log1p" => {
            if x < -1.0 {
                f64::NAN
            } else if x == -1.0 {
                f64::NEG_INFINITY
            } else if x == 0.0 {
                x
            } else if x == f64::INFINITY {
                f64::INFINITY
            } else {
                x.ln_1p()
            }
        }
        "expm1" => {
            if x == 0.0 {
                x
            } else if x == f64::NEG_INFINITY {
                -1.0
            } else if x == f64::INFINITY {
                f64::INFINITY
            } else {
                x.exp_m1()
            }
        }
        "sin" => {
            if x.is_infinite() {
                f64::NAN
            } else if x == 0.0 {
                x
            } else {
                x.sin()
            }
        }
        "cos" => {
            if x.is_infinite() {
                f64::NAN
            } else if x == 0.0 {
                1.0
            } else {
                x.cos()
            }
        }
        "tan" => {
            if x.is_infinite() {
                f64::NAN
            } else if x == 0.0 {
                x
            } else {
                x.tan()
            }
        }
        "asin" => {
            if !(-1.0..=1.0).contains(&x) {
                f64::NAN
            } else if x == 0.0 {
                x
            } else {
                x.asin()
            }
        }
        "acos" => {
            if !(-1.0..=1.0).contains(&x) {
                f64::NAN
            } else if x == 1.0 {
                0.0
            } else {
                x.acos()
            }
        }
        "atan" => {
            if x == 0.0 {
                x
            } else if x == f64::INFINITY {
                std::f64::consts::FRAC_PI_2
            } else if x == f64::NEG_INFINITY {
                -std::f64::consts::FRAC_PI_2
            } else {
                x.atan()
            }
        }
        "sinh" => {
            if x == 0.0 || x.is_infinite() {
                x
            } else {
                x.sinh()
            }
        }
        "cosh" => {
            if x == 0.0 {
                1.0
            } else if x.is_infinite() {
                f64::INFINITY
            } else {
                x.cosh()
            }
        }
        "tanh" => {
            if x == 0.0 {
                x
            } else if x == f64::INFINITY {
                1.0
            } else if x == f64::NEG_INFINITY {
                -1.0
            } else {
                x.tanh()
            }
        }
        "asinh" => {
            if x == 0.0 || x.is_infinite() {
                x
            } else {
                x.asinh()
            }
        }
        "acosh" => {
            if x < 1.0 {
                f64::NAN
            } else if x == 1.0 {
                0.0
            } else if x == f64::INFINITY {
                f64::INFINITY
            } else {
                x.acosh()
            }
        }
        "atanh" => {
            if !(-1.0..=1.0).contains(&x) {
                f64::NAN
            } else if x == -1.0 {
                f64::NEG_INFINITY
            } else if x == 1.0 {
                f64::INFINITY
            } else if x == 0.0 {
                x
            } else {
                x.atanh()
            }
        }
        "cbrt" => {
            if x == 0.0 || x.is_infinite() {
                x
            } else {
                x.cbrt()
            }
        }
        _ => return None,
    })
}

pub fn atan2(y: f64, x: f64) -> f64 {
    if y.is_nan() || x.is_nan() { f64::NAN } else { y.atan2(x) }
}

pub fn hypot(values: &[f64]) -> f64 {
    if values.is_empty() {
        return 0.0;
    }
    let mut max = 0.0_f64;
    let mut has_nan = false;
    for &v in values {
        if v.is_infinite() {
            return f64::INFINITY;
        }
        if v.is_nan() {
            has_nan = true;
        } else {
            max = max.max(v.abs());
        }
    }
    if has_nan {
        return f64::NAN;
    }
    if max == 0.0 {
        return 0.0;
    }
    let sum: f64 = values.iter().map(|&v| (v.abs() / max).powi(2)).sum();
    max * sum.sqrt()
}

pub fn imul(a: f64, b: f64) -> f64 {
    f64::from(to_uint32(a).wrapping_mul(to_uint32(b)) as i32)
}

pub fn clz32(x: f64) -> f64 {
    f64::from(to_uint32(x).leading_zeros())
}

pub fn pow(a: f64, b: f64) -> Option<f64> {
    if b == 0.0 {
        return Some(1.0);
    }
    if a.is_nan() || b.is_nan() || (a.abs() == 1.0 && b.is_infinite()) {
        return Some(f64::NAN);
    }
    if a == 0.0 || a.is_infinite() || b.is_infinite() || (a < 0.0 && b.fract() != 0.0) {
        return Some(a.powf(b));
    }
    if b == 1.0 {
        return Some(a);
    }
    if b == 2.0 {
        return Some(a * a);
    }
    if b == 0.5 {
        return Some(a.sqrt());
    }
    Some(a.powf(b))
}

pub fn min(a: f64, b: f64) -> f64 {
    if a.is_nan() || b.is_nan() {
        return f64::NAN;
    }
    if a == 0.0 && b == 0.0 {
        return if a.is_sign_negative() || b.is_sign_negative() {
            -0.0
        } else {
            0.0
        };
    }
    a.min(b)
}

pub fn max(a: f64, b: f64) -> f64 {
    if a.is_nan() || b.is_nan() {
        return f64::NAN;
    }
    if a == 0.0 && b == 0.0 {
        return if a.is_sign_positive() || b.is_sign_positive() {
            0.0
        } else {
            -0.0
        };
    }
    a.max(b)
}

/// ECMAScript WhiteSpace and LineTerminator (not Unicode's White_Space).
pub fn is_js_whitespace(c: char) -> bool {
    matches!(c, '\u{0009}'..='\u{000d}' | '\u{0020}' | '\u{00a0}' | '\u{1680}' |
        '\u{2000}'..='\u{200a}' | '\u{2028}' | '\u{2029}' | '\u{202f}' |
        '\u{205f}' | '\u{3000}' | '\u{feff}')
}

/// Convert power-of-two radix digits with one ties-to-even binary64 rounding.
/// Rounding each multiply/add loses low bits before the last digit arrives.
pub fn radix_number(digits: &[u32], radix: u32) -> f64 {
    if !radix.is_power_of_two() {
        return digits.iter().fold(0.0, |n, d| n * radix as f64 + *d as f64);
    }
    let width = radix.trailing_zeros();
    let bits: Vec<_> = digits
        .iter()
        .flat_map(|digit| (0..width).rev().map(move |bit| (digit >> bit) & 1))
        .skip_while(|bit| *bit == 0)
        .collect();
    if bits.len() > 1024 {
        return f64::INFINITY;
    }
    let mut significand = bits.iter().take(53).fold(0u64, |n, bit| (n << 1) | *bit as u64);
    if bits.len() <= 53 {
        return significand as f64;
    }
    if bits[53] == 1 && (significand & 1 == 1 || bits[54..].contains(&1)) {
        significand += 1;
    }
    significand as f64 * 2f64.powi((bits.len() - 53) as i32)
}

/// `Number.prototype.toString()` for any f64.
pub fn js_number_to_string(x: f64) -> String {
    ryu_js::Buffer::new().format(x).to_owned()
}

/// True when `x` is an integer PHP can hold exactly and JS prints without exponent.
pub fn is_safe_int(x: f64) -> bool {
    x.fract() == 0.0 && x.abs() <= 9_007_199_254_740_991.0 && !(x == 0.0 && x.is_sign_negative())
}

/// A PHP literal for a number.
pub fn php_number(x: f64) -> String {
    if x.is_nan() {
        "NAN".into()
    } else if x.is_infinite() {
        if x > 0.0 { "INF".into() } else { "-INF".into() }
    } else if is_safe_int(x) {
        format!("{}", x as i64)
    } else if x == 0.0 {
        "-0.0".into()
    } else {
        let s = format!("{x:?}");
        if s.contains('.') || s.contains('e') {
            s
        } else {
            format!("{s}.0")
        }
    }
}

/// None refuses implementation-dependent large non-binary radix approximations.
pub fn parse_int(s: &str, mut radix: i32) -> Option<f64> {
    let mut t = s.trim_start_matches(is_js_whitespace);
    let mut sign = 1.0;
    if let Some(r) = t.strip_prefix('-') {
        sign = -1.0;
        t = r;
    } else if let Some(r) = t.strip_prefix('+') {
        t = r;
    }
    if (radix == 0 || radix == 16) && (t.starts_with("0x") || t.starts_with("0X")) {
        t = &t[2..];
        radix = 16;
    }
    if radix == 0 {
        radix = 10;
    }
    if !(2..=36).contains(&radix) {
        return Some(f64::NAN);
    }
    let digits: Vec<u32> = t.chars().map_while(|c| c.to_digit(radix as u32)).collect();
    if digits.is_empty() {
        return Some(f64::NAN);
    }
    if radix == 10 {
        return Some(sign * t[..digits.len()].parse::<f64>().unwrap_or(f64::INFINITY));
    }
    let value = sign * radix_number(&digits, radix as u32);
    if !(radix as u32).is_power_of_two() && value.abs() > 9007199254740991.0 {
        None
    } else {
        Some(value)
    }
}

/// Arbitrary-precision signed integer for build-time JavaScript `BigInt` evaluation.
/// Stored in sign-magnitude form with little-endian base-2^32 limbs (`zero` always has `neg = false`, `limbs = []`).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum BigIntDivError {
    DivisionByZero,
    WorkLimitExceeded,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct JsBigInt {
    neg: bool,
    limbs: Vec<u32>,
}

impl JsBigInt {
    pub fn zero() -> Self {
        Self {
            neg: false,
            limbs: Vec::new(),
        }
    }

    pub fn from_i128(v: i128) -> Self {
        if v == 0 {
            return Self::zero();
        }
        let neg = v < 0;
        let mut mag = v.unsigned_abs();
        let mut limbs = Vec::new();
        while mag > 0 {
            limbs.push((mag & 0xFFFF_FFFF) as u32);
            mag >>= 32;
        }
        Self { neg, limbs }
    }

    pub fn from_f64(v: f64) -> Option<Self> {
        if !v.is_finite() || v.fract() != 0.0 {
            return None;
        }
        if v == 0.0 {
            return Some(Self::zero());
        }
        let neg = v < 0.0;
        let bits = v.abs().to_bits();
        let exp = ((bits >> 52) & 0x7FF) as i32 - 1023;
        let mantissa = (bits & ((1u64 << 52) - 1)) | (1u64 << 52);
        let shift = exp - 52;
        let mut out = Self::from_i128(mantissa as i128);
        if shift > 0 {
            out = out.shl_usize(shift as usize);
        } else if shift < 0 {
            out = out.shr_mag((-shift) as usize);
        }
        out.neg = neg && !out.is_zero();
        Some(out)
    }

    pub fn parse_literal(raw: &str) -> Option<Self> {
        let s = raw.strip_suffix('n').unwrap_or(raw).replace('_', "");
        Self::parse_str(&s)
    }

    pub fn parse_str(raw: &str) -> Option<Self> {
        let s = raw.trim_matches(is_js_whitespace);
        if s.is_empty() {
            return Some(Self::zero());
        }
        let (neg, rest) = if let Some(r) = s.strip_prefix('-') {
            (true, r)
        } else if let Some(r) = s.strip_prefix('+') {
            (false, r)
        } else {
            (false, s)
        };
        let (radix, digits) = if !neg && !s.starts_with('+') {
            if let Some(d) = rest.strip_prefix("0x").or_else(|| rest.strip_prefix("0X")) {
                (16u32, d)
            } else if let Some(d) = rest.strip_prefix("0o").or_else(|| rest.strip_prefix("0O")) {
                (8u32, d)
            } else if let Some(d) = rest.strip_prefix("0b").or_else(|| rest.strip_prefix("0B")) {
                (2u32, d)
            } else {
                (10u32, rest)
            }
        } else {
            (10u32, rest)
        };
        if digits.is_empty() {
            return None;
        }
        let mut acc = Self::zero();
        for ch in digits.chars() {
            let d = ch.to_digit(radix)?;
            acc.mul_add_small(radix, d);
        }
        acc.neg = neg && !acc.is_zero();
        Some(acc)
    }

    pub fn is_zero(&self) -> bool {
        self.limbs.is_empty()
    }

    pub fn is_negative(&self) -> bool {
        self.neg && !self.limbs.is_empty()
    }

    fn normalize(&mut self) {
        while self.limbs.last() == Some(&0) {
            self.limbs.pop();
        }
        if self.limbs.is_empty() {
            self.neg = false;
        }
    }

    fn mul_add_small(&mut self, mul: u32, add: u32) {
        let mut carry = add as u64;
        for limb in &mut self.limbs {
            let cur = (*limb as u64) * (mul as u64) + carry;
            *limb = (cur & 0xFFFF_FFFF) as u32;
            carry = cur >> 32;
        }
        if carry > 0 {
            self.limbs.push(carry as u32);
        }
        self.normalize();
    }

    fn div_rem_small(&self, div: u32) -> (Self, u32) {
        let mut q = vec![0u32; self.limbs.len()];
        let mut rem = 0u64;
        for i in (0..self.limbs.len()).rev() {
            let cur = (rem << 32) | (self.limbs[i] as u64);
            q[i] = (cur / div as u64) as u32;
            rem = cur % div as u64;
        }
        let mut out = Self { neg: false, limbs: q };
        out.normalize();
        (out, rem as u32)
    }

    pub fn to_radix(&self, radix: u32) -> String {
        if self.is_zero() {
            return "0".into();
        }
        let mut cur = Self {
            neg: false,
            limbs: self.limbs.clone(),
        };
        let mut digits = Vec::new();
        while !cur.is_zero() {
            let (q, r) = cur.div_rem_small(radix);
            digits.push(char::from_digit(r, radix).expect("valid digit"));
            cur = q;
        }
        if self.neg {
            digits.push('-');
        }
        digits.into_iter().rev().collect()
    }

    pub fn to_f64(&self) -> f64 {
        if self.is_zero() {
            return 0.0;
        }
        let mut acc = 0.0_f64;
        for &limb in self.limbs.iter().rev() {
            acc = acc * 4294967296.0 + (limb as f64);
        }
        if self.neg { -acc } else { acc }
    }

    pub fn to_usize(&self) -> Option<usize> {
        if self.neg || self.limbs.len() > 2 {
            return None;
        }
        let mut out = 0u64;
        for &limb in self.limbs.iter().rev() {
            out = (out << 32) | (limb as u64);
        }
        usize::try_from(out).ok()
    }

    pub fn neg(&self) -> Self {
        if self.is_zero() {
            Self::zero()
        } else {
            Self {
                neg: !self.neg,
                limbs: self.limbs.clone(),
            }
        }
    }

    fn cmp_mag(a: &[u32], b: &[u32]) -> std::cmp::Ordering {
        a.len().cmp(&b.len()).then_with(|| {
            for i in (0..a.len()).rev() {
                match a[i].cmp(&b[i]) {
                    std::cmp::Ordering::Equal => continue,
                    ord => return ord,
                }
            }
            std::cmp::Ordering::Equal
        })
    }

    fn add_mag(a: &[u32], b: &[u32]) -> Vec<u32> {
        let len = a.len().max(b.len());
        let mut out = Vec::with_capacity(len + 1);
        let mut carry = 0u64;
        for i in 0..len {
            let sum = (*a.get(i).unwrap_or(&0) as u64) + (*b.get(i).unwrap_or(&0) as u64) + carry;
            out.push((sum & 0xFFFF_FFFF) as u32);
            carry = sum >> 32;
        }
        if carry > 0 {
            out.push(carry as u32);
        }
        out
    }

    /// Requires |a| >= |b|.
    fn sub_mag(a: &[u32], b: &[u32]) -> Vec<u32> {
        let mut out = Vec::with_capacity(a.len());
        let mut borrow = 0i64;
        for i in 0..a.len() {
            let diff = (*a.get(i).unwrap_or(&0) as i64) - (*b.get(i).unwrap_or(&0) as i64) - borrow;
            if diff < 0 {
                out.push((diff + (1i64 << 32)) as u32);
                borrow = 1;
            } else {
                out.push(diff as u32);
                borrow = 0;
            }
        }
        while out.last() == Some(&0) {
            out.pop();
        }
        out
    }

    pub fn add(&self, other: &Self) -> Self {
        if self.neg == other.neg {
            let mut out = Self {
                neg: self.neg,
                limbs: Self::add_mag(&self.limbs, &other.limbs),
            };
            out.normalize();
            out
        } else {
            match Self::cmp_mag(&self.limbs, &other.limbs) {
                std::cmp::Ordering::Equal => Self::zero(),
                std::cmp::Ordering::Greater => {
                    let mut out = Self {
                        neg: self.neg,
                        limbs: Self::sub_mag(&self.limbs, &other.limbs),
                    };
                    out.normalize();
                    out
                }
                std::cmp::Ordering::Less => {
                    let mut out = Self {
                        neg: other.neg,
                        limbs: Self::sub_mag(&other.limbs, &self.limbs),
                    };
                    out.normalize();
                    out
                }
            }
        }
    }

    pub fn sub(&self, other: &Self) -> Self {
        self.add(&other.neg())
    }

    pub fn mul(&self, other: &Self) -> Self {
        if self.is_zero() || other.is_zero() {
            return Self::zero();
        }
        let mut out = vec![0u32; self.limbs.len() + other.limbs.len()];
        for (i, &a) in self.limbs.iter().enumerate() {
            let mut carry = 0u64;
            for (j, &b) in other.limbs.iter().enumerate() {
                let cur = (a as u64) * (b as u64) + (out[i + j] as u64) + carry;
                out[i + j] = (cur & 0xFFFF_FFFF) as u32;
                carry = cur >> 32;
            }
            out[i + other.limbs.len()] = carry as u32;
        }
        let mut res = Self {
            neg: self.neg != other.neg,
            limbs: out,
        };
        res.normalize();
        res
    }

    fn bit_len_mag(limbs: &[u32]) -> usize {
        match limbs.last() {
            None => 0,
            Some(&top) => (limbs.len() - 1) * 32 + (32 - top.leading_zeros() as usize),
        }
    }

    fn shl_usize(&self, bits: usize) -> Self {
        if self.is_zero() || bits == 0 {
            return self.clone();
        }
        let word_shift = bits / 32;
        let bit_shift = bits % 32;
        let mut out = vec![0u32; word_shift + self.limbs.len() + 1];
        let mut carry = 0u32;
        for (i, &limb) in self.limbs.iter().enumerate() {
            if bit_shift == 0 {
                out[i + word_shift] = limb;
            } else {
                out[i + word_shift] = (limb << bit_shift) | carry;
                carry = limb >> (32 - bit_shift);
            }
        }
        if carry > 0 {
            out[word_shift + self.limbs.len()] = carry;
        }
        let mut res = Self {
            neg: self.neg,
            limbs: out,
        };
        res.normalize();
        res
    }

    fn shr_mag(&self, bits: usize) -> Self {
        let word_shift = bits / 32;
        if word_shift >= self.limbs.len() {
            return Self::zero();
        }
        let bit_shift = bits % 32;
        let len = self.limbs.len() - word_shift;
        let mut out = vec![0u32; len];
        for (i, slot) in out.iter_mut().enumerate() {
            let lo = self.limbs[i + word_shift];
            let hi = if bit_shift == 0 {
                0
            } else {
                *self.limbs.get(i + word_shift + 1).unwrap_or(&0) << (32 - bit_shift)
            };
            *slot = (lo >> bit_shift) | hi;
        }
        let mut res = Self {
            neg: self.neg,
            limbs: out,
        };
        res.normalize();
        res
    }

    pub fn div_rem(&self, other: &Self) -> Result<(Self, Self), BigIntDivError> {
        const MAX_DIV_LIMB_OPS: usize = 2_000_000;
        if other.is_zero() {
            return Err(BigIntDivError::DivisionByZero);
        }
        if self.is_zero() {
            return Ok((Self::zero(), Self::zero()));
        }
        if Self::cmp_mag(&self.limbs, &other.limbs) == std::cmp::Ordering::Less {
            return Ok((Self::zero(), self.clone()));
        }

        let u = &self.limbs;
        let v = &other.limbs;
        let n = v.len();

        let (q_limbs, r_limbs) = if n == 1 {
            let d = v[0] as u64;
            let mut q = vec![0u32; u.len()];
            let mut rem = 0u64;
            for i in (0..u.len()).rev() {
                let cur = (rem << 32) | (u[i] as u64);
                q[i] = (cur / d) as u32;
                rem = cur % d;
            }
            let r = if rem == 0 { Vec::new() } else { vec![rem as u32] };
            (q, r)
        } else {
            let m = u.len() - n;
            if (m + 1).saturating_mul(n) > MAX_DIV_LIMB_OPS {
                return Err(BigIntDivError::WorkLimitExceeded);
            }
            // Knuth Algorithm D (TAOCP Vol. 2, §4.3.1) in base 2^32.
            const BASE: u128 = 1u128 << 32;
            let s = v[n - 1].leading_zeros();
            let mut vn = vec![0u32; n];
            let mut un = vec![0u32; m + n + 1];
            if s == 0 {
                vn.copy_from_slice(v);
                un[..m + n].copy_from_slice(u);
            } else {
                for i in (1..n).rev() {
                    vn[i] = (v[i] << s) | (v[i - 1] >> (32 - s));
                }
                vn[0] = v[0] << s;
                un[m + n] = u[m + n - 1] >> (32 - s);
                for i in (1..m + n).rev() {
                    un[i] = (u[i] << s) | (u[i - 1] >> (32 - s));
                }
                un[0] = u[0] << s;
            }

            let mut q = vec![0u32; m + 1];
            let vn1 = vn[n - 1] as u128;
            let vn2 = vn[n - 2] as u128;

            for j in (0..=m).rev() {
                let num = ((un[j + n] as u128) << 32) | (un[j + n - 1] as u128);
                let mut qhat = num / vn1;
                let mut rhat = num % vn1;
                while qhat >= BASE || qhat * vn2 > (rhat << 32) + (un[j + n - 2] as u128) {
                    qhat -= 1;
                    rhat += vn1;
                    if rhat >= BASE {
                        break;
                    }
                }
                let mut borrow: i128 = 0;
                for i in 0..n {
                    let p = qhat * (vn[i] as u128);
                    let t = (un[j + i] as i128) - (p & 0xFFFF_FFFF) as i128 - borrow;
                    un[j + i] = t as u32;
                    borrow = (p >> 32) as i128 - (t >> 32);
                }
                let t = (un[j + n] as i128) - borrow;
                un[j + n] = t as u32;

                q[j] = qhat as u32;
                if t < 0 {
                    q[j] -= 1;
                    let mut carry: u64 = 0;
                    for i in 0..n {
                        let sum = (un[j + i] as u64) + (vn[i] as u64) + carry;
                        un[j + i] = sum as u32;
                        carry = sum >> 32;
                    }
                    un[j + n] = un[j + n].wrapping_add(carry as u32);
                }
            }

            let mut r = vec![0u32; n];
            if s == 0 {
                r.copy_from_slice(&un[..n]);
            } else {
                for i in 0..n - 1 {
                    r[i] = (un[i] >> s) | (un[i + 1] << (32 - s));
                }
                r[n - 1] = un[n - 1] >> s;
            }
            (q, r)
        };

        let mut q = Self {
            neg: self.neg != other.neg,
            limbs: q_limbs,
        };
        q.normalize();
        let mut r = Self {
            neg: self.neg,
            limbs: r_limbs,
        };
        r.normalize();
        Ok((q, r))
    }

    pub fn pow(&self, exp: &Self) -> Option<Self> {
        if exp.neg {
            return None;
        }
        if exp.is_zero() {
            return Some(Self::from_i128(1));
        }
        if self.is_zero() {
            return Some(Self::zero());
        }
        if self.limbs.as_slice() == [1] {
            return Some(if self.neg && (exp.limbs[0] & 1) == 1 {
                Self::from_i128(-1)
            } else {
                Self::from_i128(1)
            });
        }
        let mut e = exp.to_usize()?;
        let base_bits = Self::bit_len_mag(&self.limbs);
        if base_bits.saturating_sub(1).saturating_mul(e) > 1_000_000 {
            return None;
        }
        let mut base = self.clone();
        let mut acc = Self::from_i128(1);
        while e > 0 {
            if e & 1 == 1 {
                acc = acc.mul(&base);
            }
            e >>= 1;
            if e > 0 {
                base = base.mul(&base);
            }
        }
        Some(acc)
    }

    pub fn bit_not(&self) -> Self {
        // ~x === -(x + 1)
        self.add(&Self::from_i128(1)).neg()
    }

    fn to_twos_complement(&self, len: usize) -> Vec<u32> {
        let mut out = vec![0u32; len];
        if !self.neg {
            for (i, &l) in self.limbs.iter().take(len).enumerate() {
                out[i] = l;
            }
            return out;
        }
        let mut carry = 1u64;
        for (i, slot) in out.iter_mut().enumerate() {
            let inv = !(*self.limbs.get(i).unwrap_or(&0)) as u64;
            let sum = inv + carry;
            *slot = (sum & 0xFFFF_FFFF) as u32;
            carry = sum >> 32;
        }
        out
    }

    fn from_twos_complement(mut words: Vec<u32>, neg: bool) -> Self {
        if !neg {
            let mut out = Self {
                neg: false,
                limbs: words,
            };
            out.normalize();
            return out;
        }
        let mut carry = 1u64;
        for w in &mut words {
            let sum = (!*w as u64) + carry;
            *w = (sum & 0xFFFF_FFFF) as u32;
            carry = sum >> 32;
        }
        let mut out = Self {
            neg: true,
            limbs: words,
        };
        out.normalize();
        out
    }

    pub fn bit_and(&self, other: &Self) -> Self {
        let len = self.limbs.len().max(other.limbs.len()) + 1;
        let a = self.to_twos_complement(len);
        let b = other.to_twos_complement(len);
        let res = a.iter().zip(&b).map(|(x, y)| x & y).collect();
        Self::from_twos_complement(res, self.neg && other.neg)
    }

    pub fn bit_or(&self, other: &Self) -> Self {
        let len = self.limbs.len().max(other.limbs.len()) + 1;
        let a = self.to_twos_complement(len);
        let b = other.to_twos_complement(len);
        let res = a.iter().zip(&b).map(|(x, y)| x | y).collect();
        Self::from_twos_complement(res, self.neg || other.neg)
    }

    pub fn bit_xor(&self, other: &Self) -> Self {
        let len = self.limbs.len().max(other.limbs.len()) + 1;
        let a = self.to_twos_complement(len);
        let b = other.to_twos_complement(len);
        let res = a.iter().zip(&b).map(|(x, y)| x ^ y).collect();
        Self::from_twos_complement(res, self.neg ^ other.neg)
    }

    pub fn shl(&self, rhs: &Self) -> Option<Self> {
        if rhs.neg {
            return self.shr(&rhs.neg());
        }
        let bits = rhs.to_usize()?;
        if bits > 1_000_000 {
            return None;
        }
        Some(self.shl_usize(bits))
    }

    pub fn shr(&self, rhs: &Self) -> Option<Self> {
        if rhs.neg {
            return self.shl(&rhs.neg());
        }
        let bits = rhs.to_usize()?;
        if !self.neg {
            return Some(self.shr_mag(bits));
        }
        // Floor division by 2^bits: -((-self - 1) >> bits) - 1
        let minus_one = self.neg().sub(&Self::from_i128(1));
        Some(minus_one.shr_mag(bits).add(&Self::from_i128(1)).neg())
    }

    pub fn as_uint_n(bits: usize, val: &Self) -> Option<Self> {
        if bits == 0 {
            return Some(Self::zero());
        }
        if !val.neg && bits >= Self::bit_len_mag(&val.limbs) {
            return Some(val.clone());
        }
        if bits > 1_000_000 {
            return None;
        }
        let words = bits.div_ceil(32);
        let mut tc = val.to_twos_complement(words);
        let rem = bits % 32;
        if rem != 0 {
            tc[words - 1] &= (1u32 << rem) - 1;
        }
        let mut out = Self { neg: false, limbs: tc };
        out.normalize();
        Some(out)
    }

    pub fn as_int_n(bits: usize, val: &Self) -> Option<Self> {
        if bits == 0 {
            return Some(Self::zero());
        }
        if bits > Self::bit_len_mag(&val.limbs) {
            return Some(val.clone());
        }
        let u = Self::as_uint_n(bits, val)?;
        let sign_word = (bits - 1) / 32;
        let sign_bit = (bits - 1) % 32;
        let is_neg = u.limbs.get(sign_word).is_some_and(|w| (w >> sign_bit) & 1 != 0);
        if !is_neg {
            return Some(u);
        }
        let modulus = Self::from_i128(1).shl_usize(bits);
        Some(u.sub(&modulus))
    }
}

impl std::cmp::Ord for JsBigInt {
    fn cmp(&self, other: &Self) -> std::cmp::Ordering {
        match (self.neg, other.neg) {
            (true, false) => std::cmp::Ordering::Less,
            (false, true) => std::cmp::Ordering::Greater,
            (false, false) => Self::cmp_mag(&self.limbs, &other.limbs),
            (true, true) => Self::cmp_mag(&other.limbs, &self.limbs),
        }
    }
}

impl std::cmp::PartialOrd for JsBigInt {
    fn partial_cmp(&self, other: &Self) -> Option<std::cmp::Ordering> {
        Some(self.cmp(other))
    }
}

impl std::fmt::Display for JsBigInt {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(&self.to_radix(10))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn matches_javascript() {
        let cases = [
            (0.1 + 0.2, "0.30000000000000004"),
            (1e21, "1e+21"),
            (1e20, "100000000000000000000"),
            (1e-7, "1e-7"),
            (0.000001, "0.000001"),
            (-0.0, "0"),
            (123.456, "123.456"),
            (5e-324, "5e-324"),
            (1.5e300, "1.5e+300"),
            (-42.0, "-42"),
        ];
        for (x, want) in cases {
            assert_eq!(js_number_to_string(x), want, "{x:?}");
        }
    }

    #[test]
    fn bigint_to_usize_rejects_overflowing_high_limbs() {
        let huge = JsBigInt::from_i128(1)
            .shl(&JsBigInt::from_i128(128))
            .unwrap()
            .add(&JsBigInt::from_i128(1));
        assert_eq!(huge.to_usize(), None);
        assert_eq!(JsBigInt::from_i128(2).pow(&huge), None);
        assert_eq!(
            JsBigInt::from_i128(2).pow(&JsBigInt::from_i128(10)),
            Some(JsBigInt::from_i128(1024))
        );
    }

    #[test]
    fn bigint_div_rem_matches_truncation_and_bounds_excessive_work() {
        // Multi-limb exact division and signed remainder truncation toward zero.
        let a = JsBigInt::parse_str("1234567890123456789012345678901234567890").unwrap();
        let b = JsBigInt::parse_str("98765432109876543210987654321").unwrap();
        let (q, r) = a.div_rem(&b).unwrap();
        assert_eq!(q.mul(&b).add(&r), a);
        assert_eq!(q.to_string(), "12499999886");
        assert_eq!(r.to_string(), "9259259400925925941327160484");

        // Negative dividend/divisor sign rules.
        let (qn, rn) = a.neg().div_rem(&b).unwrap();
        assert_eq!(qn, q.neg());
        assert_eq!(rn, r.neg());
        let (qpn, rpn) = a.div_rem(&b.neg()).unwrap();
        assert_eq!(qpn, q.neg());
        assert_eq!(rpn, r);
        let (qnn, rnn) = a.neg().div_rem(&b.neg()).unwrap();
        assert_eq!(qnn, q);
        assert_eq!(rnn, r.neg());

        // Single-limb divisor fast path.
        let (qs, rs) = a.div_rem(&JsBigInt::from_i128(97)).unwrap();
        assert_eq!(qs.mul(&JsBigInt::from_i128(97)).add(&rs), a);

        // Division by zero.
        assert_eq!(a.div_rem(&JsBigInt::zero()), Err(BigIntDivError::DivisionByZero));

        // Million-bit dividend / half-million-bit divisor hits the work limit instead of hanging.
        let million = JsBigInt::from_i128(1).shl(&JsBigInt::from_i128(1_000_000)).unwrap();
        let half_million = JsBigInt::from_i128(1)
            .shl(&JsBigInt::from_i128(500_000))
            .unwrap()
            .add(&JsBigInt::from_i128(3));
        assert_eq!(million.div_rem(&half_million), Err(BigIntDivError::WorkLimitExceeded));
    }
}
