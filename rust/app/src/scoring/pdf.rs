use std::fmt::Write as _;

#[derive(Clone, Copy)]
pub enum PaperOrientation {
    Portrait,
    Landscape,
}

impl PaperOrientation {
    const fn width(self) -> f32 {
        match self {
            Self::Portrait => 595.28,
            Self::Landscape => 841.89,
        }
    }

    const fn height(self) -> f32 {
        match self {
            Self::Portrait => 841.89,
            Self::Landscape => 595.28,
        }
    }
}

/// Sanitize UTF-8 strings into WinAnsi-safe Helvetica text & escape PDF literal parens/backslashes.
pub fn sanitize_pdf_text(raw: &str) -> String {
    let normalized = raw
        .replace(['\u{2014}', '\u{2013}'], "-")
        .replace('\u{2265}', ">=")
        .replace('\u{2264}', "<=")
        .replace(['\u{00B7}', '\u{2022}'], "*")
        .replace(['\u{201C}', '\u{201D}'], "\"")
        .replace(['\u{2018}', '\u{2019}'], "'")
        .replace('\u{2192}', "->");

    let mut out = String::with_capacity(normalized.len() + 8);
    for ch in normalized.chars() {
        let code = ch as u32;
        if matches!(ch, '\\' | '(' | ')') {
            out.push('\\');
            out.push(ch);
        } else if (0x20..=0x7E).contains(&code) {
            out.push(ch);
        } else if (0xA0..=0xFF).contains(&code) {
            // Emit valid WinAnsi PDF octal escape instead of raw UTF-8 multibyte bytes
            let _ = write!(&mut out, "\\{:03o}", code);
        } else {
            out.push(' ');
        }
    }
    out
}

pub fn truncate_chars(s: &str, max_chars: usize) -> String {
    if max_chars == 0 {
        return String::new();
    }
    let mut chars = s.chars();
    let collected: String = chars.by_ref().take(max_chars).collect();
    if chars.next().is_some() {
        if max_chars > 2 {
            let trimmed: String = collected.chars().take(max_chars - 2).collect();
            format!("{trimmed}..")
        } else {
            collected
        }
    } else {
        collected
    }
}

pub fn wrap_text(s: &str, max_chars: usize) -> Vec<String> {
    if max_chars == 0 || s.trim().is_empty() {
        return vec!["-".to_string()];
    }
    let mut lines = Vec::new();
    let mut cur = String::new();
    for word in s.split_whitespace() {
        if cur.is_empty() {
            if word.chars().count() > max_chars {
                lines.push(truncate_chars(word, max_chars));
            } else {
                cur.push_str(word);
            }
        } else if cur.chars().count() + 1 + word.chars().count() <= max_chars {
            cur.push(' ');
            cur.push_str(word);
        } else {
            lines.push(cur);
            cur = if word.chars().count() > max_chars {
                truncate_chars(word, max_chars)
            } else {
                word.to_string()
            };
        }
    }
    if !cur.is_empty() {
        lines.push(cur);
    }
    if lines.is_empty() {
        lines.push("-".to_string());
    }
    lines
}

/// Lightweight zero-dependency multi-page A4 `%PDF-1.4` writer.
pub struct PdfBuilder {
    orientation: PaperOrientation,
    margin: f32,
    pages: Vec<String>,
    current: String,
    y: f32,
}

impl PdfBuilder {
    pub fn new(orientation: PaperOrientation) -> Self {
        let h = orientation.height();
        Self {
            orientation,
            margin: 30.0,
            pages: Vec::new(),
            current: String::new(),
            y: h - 30.0,
        }
    }

    pub fn content_width(&self) -> f32 {
        self.orientation.width() - (self.margin * 2.0)
    }

    pub fn new_page(&mut self) {
        if !self.current.is_empty() {
            self.pages.push(std::mem::take(&mut self.current));
        }
        self.y = self.orientation.height() - self.margin;
    }

    pub fn ensure_space(&mut self, needed: f32) {
        if self.y - needed < self.margin + 22.0 {
            self.new_page();
        }
    }

    pub fn advance(&mut self, dy: f32) {
        self.y -= dy;
    }

    pub fn fill_rect(&mut self, x: f32, y_top: f32, w: f32, h: f32, rgb: (f32, f32, f32)) {
        let y_bottom = y_top - h;
        let _ = writeln!(
            &mut self.current,
            "q {:.3} {:.3} {:.3} rg {:.2} {:.2} {:.2} {:.2} re f Q",
            rgb.0, rgb.1, rgb.2, x, y_bottom, w, h
        );
    }

    pub fn stroke_rect(&mut self, x: f32, y_top: f32, w: f32, h: f32, rgb: (f32, f32, f32)) {
        let y_bottom = y_top - h;
        let _ = writeln!(
            &mut self.current,
            "q {:.3} {:.3} {:.3} RG 0.5 w {:.2} {:.2} {:.2} {:.2} re S Q",
            rgb.0, rgb.1, rgb.2, x, y_bottom, w, h
        );
    }

    pub fn text(&mut self, x: f32, y: f32, size: f32, bold: bool, rgb: (f32, f32, f32), raw: &str) {
        let font = if bold { "F2" } else { "F1" };
        let safe = sanitize_pdf_text(raw);
        let _ = writeln!(
            &mut self.current,
            "BT /{font} {size:.1} Tf {:.3} {:.3} {:.3} rg 1 0 0 1 {x:.2} {y:.2} Tm ({safe}) Tj ET",
            rgb.0, rgb.1, rgb.2
        );
    }

    pub fn draw_header_box(&mut self, company: &str, title: &str, code: &str, meta_lines: &[(&str, &str)]) {
        let x = self.margin;
        let w = self.content_width();
        self.fill_rect(x, self.y, w, 34.0, (0.059, 0.090, 0.165));
        self.text(x + 10.0, self.y - 14.0, 11.0, true, (1.0, 1.0, 1.0), company);
        self.text(
            x + 10.0,
            self.y - 27.0,
            9.0,
            false,
            (0.80, 0.86, 0.96),
            &format!("{title} [{code}]"),
        );
        self.y -= 38.0;

        let box_h = (meta_lines.len() as f32) * 12.0 + 10.0;
        self.fill_rect(x, self.y, w, box_h, (0.973, 0.980, 0.988));
        self.stroke_rect(x, self.y, w, box_h, (0.796, 0.835, 0.882));
        let mut cy = self.y - 12.0;
        let max_chars = if w > 600.0 { 120 } else { 78 };
        for (k, v) in meta_lines {
            self.text(x + 8.0, cy, 7.5, true, (0.20, 0.25, 0.33), &format!("{k}:"));
            self.text(
                x + 122.0,
                cy,
                7.5,
                false,
                (0.20, 0.25, 0.33),
                &truncate_chars(v, max_chars),
            );
            cy -= 12.0;
        }
        self.y -= box_h + 10.0;
    }

    pub fn draw_section_banner(&mut self, title: &str) {
        self.ensure_space(28.0);
        let x = self.margin;
        let w = self.content_width();
        self.fill_rect(x, self.y, w, 17.0, (0.92, 0.94, 0.98));
        self.stroke_rect(x, self.y, w, 17.0, (0.78, 0.83, 0.91));
        self.text(x + 6.0, self.y - 12.0, 8.5, true, (0.12, 0.23, 0.54), title);
        self.y -= 22.0;
    }

    pub fn draw_kv_rows(&mut self, pairs: &[(&str, String)]) {
        let x = self.margin;
        let max_chars = if self.content_width() > 600.0 { 110 } else { 66 };
        for (k, v) in pairs {
            let wrapped = wrap_text(v, max_chars);
            let row_h = (wrapped.len() as f32) * 11.0 + 3.0;
            self.ensure_space(row_h + 2.0);
            self.text(x + 4.0, self.y - 9.0, 8.0, true, (0.25, 0.30, 0.38), k);
            for (li, line) in wrapped.iter().enumerate() {
                self.text(
                    x + 150.0,
                    self.y - 9.0 - (li as f32) * 11.0,
                    8.0,
                    false,
                    (0.06, 0.09, 0.16),
                    line,
                );
            }
            self.y -= row_h;
        }
        self.y -= 4.0;
    }

    /// Draw a paginated table with relative column widths summing roughly to `1.0`.
    pub fn draw_table(&mut self, headers: &[&str], weights: &[f32], rows: &[Vec<String>]) {
        let total_w: f32 = weights.iter().sum::<f32>().max(0.001);
        let content_w = self.content_width();
        let col_widths: Vec<f32> = weights.iter().map(|w| (w / total_w) * content_w).collect();

        let render_header = |pdf: &mut Self| {
            pdf.ensure_space(24.0);
            let mut cx = pdf.margin;
            pdf.fill_rect(cx, pdf.y, content_w, 18.0, (0.059, 0.090, 0.165));
            for (idx, h) in headers.iter().enumerate() {
                let cw = col_widths[idx];
                let max_ch = ((cw - 6.0) / 4.2).max(4.0) as usize;
                pdf.text(
                    cx + 3.0,
                    pdf.y - 12.0,
                    7.2,
                    true,
                    (1.0, 1.0, 1.0),
                    &truncate_chars(h, max_ch),
                );
                cx += cw;
            }
            pdf.y -= 18.0;
        };

        render_header(self);
        if rows.is_empty() {
            self.ensure_space(18.0);
            self.stroke_rect(self.margin, self.y, content_w, 16.0, (0.88, 0.90, 0.93));
            self.text(
                self.margin + 6.0,
                self.y - 11.0,
                7.5,
                false,
                (0.45, 0.50, 0.58),
                "Belum ada baris data untuk filter / periode ini.",
            );
            self.y -= 20.0;
            return;
        }

        for (r_idx, row) in rows.iter().enumerate() {
            let mut wrapped_cols: Vec<Vec<String>> = Vec::with_capacity(headers.len());
            let mut max_lines = 1usize;
            for (c_idx, cw) in col_widths.iter().enumerate() {
                let val = row.get(c_idx).map(String::as_str).unwrap_or("-");
                let max_ch = ((cw - 6.0) / 4.0).max(4.0) as usize;
                let lines = wrap_text(val, max_ch);
                max_lines = max_lines.max(lines.len().min(3));
                wrapped_cols.push(lines);
            }
            let row_h = (max_lines as f32) * 9.5 + 5.5;
            if self.y - row_h < self.margin + 22.0 {
                self.new_page();
                render_header(self);
            }

            let bg = if r_idx % 2 == 1 {
                (0.975, 0.982, 0.992)
            } else {
                (1.0, 1.0, 1.0)
            };
            self.fill_rect(self.margin, self.y, content_w, row_h, bg);
            self.stroke_rect(self.margin, self.y, content_w, row_h, (0.88, 0.90, 0.93));

            let mut cx = self.margin;
            for (c_idx, lines) in wrapped_cols.iter().enumerate() {
                for (li, line) in lines.iter().take(3).enumerate() {
                    self.text(
                        cx + 3.0,
                        self.y - 10.0 - (li as f32) * 9.5,
                        7.0,
                        false,
                        (0.08, 0.11, 0.18),
                        line,
                    );
                }
                cx += col_widths[c_idx];
            }
            self.y -= row_h;
        }
        self.y -= 8.0;
    }

    pub fn finish(mut self, footer_label: &str) -> Vec<u8> {
        if !self.current.is_empty() || self.pages.is_empty() {
            self.pages.push(std::mem::take(&mut self.current));
        }
        let page_count = self.pages.len();
        let w = self.orientation.width();
        let h = self.orientation.height();

        for (idx, stream) in self.pages.iter_mut().enumerate() {
            let safe_footer = sanitize_pdf_text(&format!(
                "{footer_label}   |   Halaman {} / {page_count}   |   THE SYSTEM MEASURES. DATA PROVES. MANAGEMENT DECIDES.",
                idx + 1
            ));
            let _ = writeln!(
                stream,
                "BT /F1 7.0 Tf 0.400 0.450 0.530 rg 1 0 0 1 {:.2} 16.00 Tm ({safe_footer}) Tj ET",
                self.margin
            );
        }

        // Objects:
        // 1: Catalog, 2: Pages, 3: Font F1, 4: Font F2
        // 5 + 2*i: Page object i, 6 + 2*i: Content stream i
        let mut objects: Vec<(usize, Vec<u8>)> = Vec::new();
        let page_refs: Vec<String> = (0..page_count).map(|i| format!("{} 0 R", 5 + i * 2)).collect();
        objects.push((1, b"<< /Type /Catalog /Pages 2 0 R >>".to_vec()));
        objects.push((
            2,
            format!("<< /Type /Pages /Kids [{}] /Count {page_count} >>", page_refs.join(" ")).into_bytes(),
        ));
        objects.push((
            3,
            b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>".to_vec(),
        ));
        objects.push((
            4,
            b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>".to_vec(),
        ));

        for (i, stream) in self.pages.into_iter().enumerate() {
            let page_id = 5 + i * 2;
            let content_id = 6 + i * 2;
            let page_obj = format!(
                "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 {w:.2} {h:.2}] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {content_id} 0 R >>"
            );
            let s_bytes = stream.into_bytes();
            let mut content_obj = format!("<< /Length {} >>\nstream\n", s_bytes.len()).into_bytes();
            content_obj.extend_from_slice(&s_bytes);
            content_obj.extend_from_slice(b"\nendstream");
            objects.push((page_id, page_obj.into_bytes()));
            objects.push((content_id, content_obj));
        }

        let mut pdf = Vec::new();
        pdf.extend_from_slice(b"%PDF-1.4\n%\xE2\xE3\xCF\xD3\n");
        let mut offsets = vec![0usize; objects.len() + 1];

        for (id, body) in &objects {
            offsets[*id] = pdf.len();
            pdf.extend_from_slice(format!("{id} 0 obj\n").as_bytes());
            pdf.extend_from_slice(body);
            pdf.extend_from_slice(b"\nendobj\n");
        }

        let xref_pos = pdf.len();
        let total_objs = objects.len() + 1;
        pdf.extend_from_slice(format!("xref\n0 {total_objs}\n0000000000 65535 f \n").as_bytes());
        for off in offsets.iter().skip(1) {
            pdf.extend_from_slice(format!("{off:010} 00000 n \n").as_bytes());
        }
        pdf.extend_from_slice(
            format!("trailer\n<< /Size {total_objs} /Root 1 0 R >>\nstartxref\n{xref_pos}\n%%EOF\n").as_bytes(),
        );
        pdf
    }
}
