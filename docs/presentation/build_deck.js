/**
 * Script dựng Báo cáo Tiến độ Dự án SocialApp (22 slide, 10 phút)
 * Phong cách: Swiss Academic Monograph (áp dụng frontend-design + canvas-design + pptx).
 * - 0 thẻ bo tròn, 0 bóng đổ, 0 pill ALL-CAPS, bảng chuẩn LaTeX booktabs, ảnh divider tràn lề.
 */

const fs = require("fs");
const path = require("path");
const SKILL_DIR = "C:\\Users\\ADMIN\\.gemini\\config\\skills\\pptx";
const SKILL_MODULES = path.join(SKILL_DIR, "node_modules");
const reqSkill = (name) => require(require.resolve(name, { paths: [SKILL_MODULES] }));

const PptxGenJS = reqSkill("pptxgenjs");
const { applyTheme } = require(path.join(SKILL_DIR, "scripts", "apply_theme.js"));
const { THEME, SLIDES_DATA } = require("./slides_data");

const DIAG_DIR = path.join(__dirname, "diagrams");
const PRIMARY_OUT = path.join(__dirname, "SocialApp_Security_Progress_Editorial_22slides.pptx");
const FALLBACK_OUT = path.join(__dirname, "SocialApp_Security_Progress_v2_22slides.pptx");

function bulletRuns(items, fontSize, color, paraSpaceAfter = 6) {
  return items.map((text, idx) => ({
    text,
    options: {
      bullet: true,
      breakLine: idx < items.length - 1,
      fontSize,
      color,
      paraSpaceAfter,
    },
  }));
}

function addContainedDiagram(slide, manifest, imgName, boxX, boxY, boxW, boxH) {
  const meta = manifest[imgName];
  if (!meta) throw new Error("Missing diagram in manifest: " + imgName);
  const boxRatio = boxW / boxH;
  let drawW, drawH;
  if (meta.ratio >= boxRatio) {
    drawW = boxW;
    drawH = boxW / meta.ratio;
  } else {
    drawH = boxH;
    drawW = boxH * meta.ratio;
  }
  const drawX = boxX + (boxW - drawW) / 2;
  const drawY = boxY + (boxH - drawH) / 2;
  slide.addImage({
    path: path.join(DIAG_DIR, imgName),
    x: drawX,
    y: drawY,
    w: drawW,
    h: drawH,
  });
}

// Bảng chuẩn LaTeX booktabs: chỉ kẻ ngang đậm trên/dưới tiêu đề và đáy, kẻ mảnh giữa dòng, 0 kẻ dọc
function addBooktabsTable(slide, pres, C, rows, x, y, w, colW, rowH, opts = {}) {
  const headerFs = opts.headerFontSize || 10;
  const bodyFs = opts.bodyFontSize || 9.3;
  const monoCol = typeof opts.monoCol === "number" ? opts.monoCol : -1;
  const monoFs = opts.monoFontSize || bodyFs - 0.5;
  const centerCols = opts.centerCols || [];
  const boldCols = opts.boldCols || [0];

  const tblData = rows.map((row, rIdx) =>
    row.map((cell, cIdx) => ({
      text: cell,
      options: {
        bold: rIdx === 0 || boldCols.includes(cIdx),
        fontFace: rIdx > 0 && cIdx === monoCol ? "Courier New" : undefined,
        fontSize: rIdx === 0 ? headerFs : cIdx === monoCol ? monoFs : bodyFs,
        color: rIdx === 0 ? C.accent1 : cIdx === 1 && opts.highlightCol1 ? C.accent1 : C.text1,
        fill: { color: rIdx === 0 ? C.background2 : C.background1 },
        align: centerCols.includes(cIdx) ? "center" : "left",
        valign: "middle",
        margin: opts.margin || [3, 5, 3, 5],
      },
    }))
  );

  slide.addTable(tblData, {
    x,
    y,
    w,
    colW,
    rowH,
    border: { type: "none" },
    autoPage: false,
  });

  let accY = y;
  slide.addShape(pres.ShapeType.line, {
    x,
    y: accY,
    w,
    h: 0,
    line: { color: THEME.colors.accent1, width: 1.4 },
  });
  rowH.forEach((rh, idx) => {
    accY += rh;
    const isMid = idx === 0;
    const isBot = idx === rowH.length - 1;
    slide.addShape(pres.ShapeType.line, {
      x,
      y: accY,
      w,
      h: 0,
      line: {
        color: isMid || isBot ? THEME.colors.accent1 : THEME.colors.accent6,
        width: isMid ? 1.0 : isBot ? 1.4 : 0.5,
      },
    });
  });
}

// Slide chuyển phần (Section Divider) phong cách Swiss Academic Monograph
function addDivider(pres, C, sectionTitle, data) {
  const s = pres.addSlide({ masterName: "MONOGRAPH_NAVY", sectionTitle });
  s.addNotes(data.notes);

  s.addText(data.roman, {
    x: 0.72,
    y: 0.52,
    w: 2.6,
    h: 1.25,
    fontFace: THEME.headFontFace,
    fontSize: 84,
    bold: true,
    color: C.accent6,
    margin: 0,
    valign: "top",
    isTextBox: true,
  });

  s.addText(data.partLabel, {
    x: 0.75,
    y: 1.88,
    w: 6.2,
    h: 0.28,
    fontSize: 12.5,
    bold: true,
    color: "93C5FD",
    margin: 0,
    isTextBox: true,
  });

  s.addText(data.title, {
    x: 0.75,
    y: 2.22,
    w: 6.3,
    h: 1.15,
    fontFace: THEME.headFontFace,
    fontSize: 31,
    bold: true,
    color: C.background1,
    margin: 0,
    valign: "top",
    isTextBox: true,
  });

  s.addText(data.subtitle, {
    x: 0.75,
    y: 3.45,
    w: 6.25,
    h: 0.55,
    fontSize: 12.8,
    color: C.accent6,
    margin: 0,
    isTextBox: true,
  });

  const startY = data.items.length <= 2 ? 4.45 : 4.18;
  data.items.forEach((line, idx) => {
    const ly = startY + idx * 0.52;
    s.addShape(pres.ShapeType.line, {
      x: 0.75,
      y: ly,
      w: 6.25,
      h: 0,
      line: { color: "2B4C6F", width: 0.6 },
    });
    s.addText(line, {
      x: 0.75,
      y: ly + 0.05,
      w: 6.25,
      h: 0.42,
      fontSize: 11.8,
      color: C.background1,
      margin: 0,
      valign: "middle",
      isTextBox: true,
    });
  });
  s.addShape(pres.ShapeType.line, {
    x: 0.75,
    y: startY + data.items.length * 0.52,
    w: 6.25,
    h: 0,
    line: { color: "2B4C6F", width: 0.6 },
  });

  // Ảnh tràn mép hoàn toàn bên phải (1157x1500)
  s.addImage({
    path: path.join(DIAG_DIR, data.image),
    x: 7.55,
    y: 0,
    w: 5.783,
    h: 7.5,
  });
}

async function main() {
  const manifest = JSON.parse(fs.readFileSync(path.join(DIAG_DIR, "manifest.json"), "utf8"));

  const pres = new PptxGenJS();
  pres.layout = "LAYOUT_WIDE"; // 13.333" x 7.5"
  pres.theme = {
    headFontFace: THEME.headFontFace,
    bodyFontFace: THEME.bodyFontFace,
  };
  pres.title = SLIDES_DATA.meta.deckTitle;
  pres.author = SLIDES_DATA.meta.author;
  pres.subject = SLIDES_DATA.meta.subject;

  const C = pres.SchemeColor;

  pres.defineSlideMaster({
    title: "COVER_WHITE",
    background: { color: C.background1 },
  });

  pres.defineSlideMaster({
    title: "MONOGRAPH_NAVY",
    background: { color: C.accent1 },
    slideNumber: {
      x: 6.75,
      y: 7.04,
      w: 0.55,
      h: 0.26,
      fontSize: 10,
      color: C.accent6,
      align: "right",
    },
  });

  pres.defineSlideMaster({
    title: "MONOGRAPH_LIGHT",
    background: { color: C.background1 },
    margin: [0.45, 0.6, 0.45, 0.6],
    objects: [
      {
        placeholder: {
          options: {
            name: "running",
            type: "body",
            x: 0.6,
            y: 0.34,
            w: 10.0,
            h: 0.26,
            fontSize: 10.5,
            bold: false,
            color: C.text2,
            align: "left",
            margin: 0,
            valign: "middle",
          },
          text: "Phần / Mục",
        },
      },
      {
        placeholder: {
          options: {
            name: "title",
            type: "title",
            x: 0.6,
            y: 0.62,
            w: 12.13,
            h: 0.54,
            fontSize: 26,
            bold: true,
            color: C.text1,
            align: "left",
            margin: 0,
            valign: "middle",
          },
          text: "Tiêu đề Slide",
        },
      },
      {
        line: {
          x: 0.6,
          y: 7.04,
          w: 12.13,
          h: 0,
          line: { color: THEME.colors.accent6, width: 0.75 },
        },
      },
      {
        text: {
          text: SLIDES_DATA.meta.footerLeft,
          options: {
            x: 0.6,
            y: 7.1,
            w: 9.8,
            h: 0.26,
            fontSize: 9.5,
            color: C.text2,
            margin: 0,
            isTextBox: true,
          },
        },
      },
    ],
    slideNumber: {
      x: 12.1,
      y: 7.1,
      w: 0.63,
      h: 0.26,
      fontSize: 9.5,
      color: C.text2,
      align: "right",
    },
  });

  // =========================================================================
  // SLIDE 1: TRANG BÌA (COVER_WHITE)
  // =========================================================================
  const SEC_0 = "00 Mở đầu";
  pres.addSection({ title: SEC_0 });
  {
    const d = SLIDES_DATA.slide1;
    const s = pres.addSlide({ masterName: "COVER_WHITE", sectionTitle: SEC_0 });
    s.addNotes(d.notes);

    s.addText(d.runningLabel, {
      x: 0.7,
      y: 0.72,
      w: 7.2,
      h: 0.3,
      fontSize: 11.5,
      color: C.accent2,
      bold: true,
      margin: 0,
      isTextBox: true,
    });

    s.addText(d.title, {
      x: 0.7,
      y: 1.65,
      w: 7.35,
      h: 1.85,
      fontFace: THEME.headFontFace,
      fontSize: 42,
      bold: true,
      color: C.text1,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addText(d.subtitle, {
      x: 0.7,
      y: 3.85,
      w: 7.25,
      h: 0.95,
      fontSize: 15,
      color: C.text2,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 0.7,
      y: 6.32,
      w: 7.25,
      h: 0,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });
    s.addText(d.academicInfo, {
      x: 0.7,
      y: 6.48,
      w: 7.25,
      h: 0.35,
      fontSize: 11,
      color: C.text2,
      margin: 0,
      isTextBox: true,
    });

    s.addImage({
      path: path.join(DIAG_DIR, d.image),
      x: 8.35,
      y: 0,
      w: 4.983,
      h: 7.5,
    });
  }

  // =========================================================================
  // PHẦN I: ĐẶT VẤN ĐỀ CHUNG (Slides 2 - 3)
  // =========================================================================
  const SEC_1 = "Phần I: Đặt vấn đề chung";
  pres.addSection({ title: SEC_1 });
  addDivider(pres, C, SEC_1, SLIDES_DATA.div1);

  // SLIDE 3: ĐẶT VẤN ĐỀ & 3 CỘT MỞ
  {
    const d = SLIDES_DATA.slide3_overview;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_1 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    // Vùng đặt vấn đề nền giấy nhẹ (không bo tròn, không viền hộp)
    s.addShape(pres.ShapeType.rect, {
      x: 0.6,
      y: 1.32,
      w: 12.13,
      h: 1.24,
      fill: { color: C.background2 },
      line: { color: C.background2, width: 0 },
    });
    s.addText(d.problemTitle, {
      x: 0.82,
      y: 1.42,
      w: 11.7,
      h: 0.3,
      fontSize: 13.5,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(d.problemDesc, {
      x: 0.82,
      y: 1.76,
      w: 11.7,
      h: 0.72,
      fontSize: 11.8,
      color: C.text1,
      margin: 0,
      isTextBox: true,
    });

    // 3 cột mở ngăn bởi 2 đường kẻ dọc mảnh
    s.addShape(pres.ShapeType.line, {
      x: 4.54,
      y: 2.84,
      w: 0,
      h: 3.92,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });
    s.addShape(pres.ShapeType.line, {
      x: 8.79,
      y: 2.84,
      w: 0,
      h: 3.92,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    const colXs = [0.6, 4.78, 9.03];
    const colW = 3.7;
    d.clusters.forEach((cl, i) => {
      const cx = colXs[i];
      const tone = C[cl.tone];
      s.addText(cl.num, {
        x: cx,
        y: 2.82,
        w: colW,
        h: 0.26,
        fontSize: 10.5,
        bold: true,
        color: tone,
        margin: 0,
        isTextBox: true,
      });
      s.addText(cl.title, {
        x: cx,
        y: 3.1,
        w: colW,
        h: 0.56,
        fontSize: 14,
        bold: true,
        color: C.text1,
        margin: 0,
        valign: "top",
        isTextBox: true,
      });
      s.addText(bulletRuns(cl.items, 11.6, C.text1, 10), {
        x: cx,
        y: 3.74,
        w: colW,
        h: 3.05,
        margin: 0,
        valign: "top",
        isTextBox: true,
      });
    });
  }

  // =========================================================================
  // PHẦN II: CƠ SỞ LÝ THUYẾT (Slides 4 - 9)
  // =========================================================================
  const SEC_2 = "Phần II: Cơ sở Lý thuyết";
  pres.addSection({ title: SEC_2 });
  addDivider(pres, C, SEC_2, SLIDES_DATA.div2);

  // SLIDE 5 (theory1): 2FA & Token Rotation (giống mẫu Slide 3 đã duyệt)
  {
    const d = SLIDES_DATA.theory1;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_2 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    s.addShape(pres.ShapeType.line, {
      x: 6.66,
      y: 1.4,
      w: 0,
      h: 5.35,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    // Trái
    s.addText(d.leftTitle, {
      x: 0.6,
      y: 1.38,
      w: 5.75,
      h: 0.36,
      fontSize: 15,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(d.leftStat1.val, {
      x: 0.6,
      y: 1.86,
      w: 2.6,
      h: 0.56,
      fontFace: THEME.headFontFace,
      fontSize: 30,
      bold: true,
      color: C.accent2,
      margin: 0,
      isTextBox: true,
    });
    s.addText(d.leftStat1.label, {
      x: 0.6,
      y: 2.44,
      w: 2.7,
      h: 0.45,
      fontSize: 10.5,
      color: C.text2,
      margin: 0,
      isTextBox: true,
    });
    s.addText(d.leftStat2.val, {
      x: 3.55,
      y: 1.86,
      w: 2.8,
      h: 0.56,
      fontFace: THEME.headFontFace,
      fontSize: 30,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(d.leftStat2.label, {
      x: 3.55,
      y: 2.44,
      w: 2.8,
      h: 0.45,
      fontSize: 10.5,
      color: C.text2,
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.rect, {
      x: 0.6,
      y: 3.08,
      w: 5.72,
      h: 0.58,
      fill: { color: C.background2 },
      line: { color: C.background2, width: 0 },
    });
    s.addText(d.leftFormula, {
      x: 0.72,
      y: 3.08,
      w: 5.48,
      h: 0.58,
      fontFace: "Courier New",
      fontSize: 9.6,
      bold: true,
      color: C.accent1,
      margin: 0,
      valign: "middle",
      isTextBox: true,
    });
    s.addText(bulletRuns(d.leftItems, 11.8, C.text1, 9), {
      x: 0.6,
      y: 3.84,
      w: 5.72,
      h: 2.95,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    // Phải
    s.addText(d.rightTitle, {
      x: 7.0,
      y: 1.38,
      w: 5.73,
      h: 0.36,
      fontSize: 15,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(d.rightStat1.val, {
      x: 7.0,
      y: 1.86,
      w: 2.6,
      h: 0.56,
      fontFace: THEME.headFontFace,
      fontSize: 30,
      bold: true,
      color: C.accent2,
      margin: 0,
      isTextBox: true,
    });
    s.addText(d.rightStat1.label, {
      x: 7.0,
      y: 2.44,
      w: 2.75,
      h: 0.45,
      fontSize: 10.5,
      color: C.text2,
      margin: 0,
      isTextBox: true,
    });
    s.addText(d.rightStat2.val, {
      x: 9.95,
      y: 1.86,
      w: 2.75,
      h: 0.56,
      fontFace: THEME.headFontFace,
      fontSize: 30,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(d.rightStat2.label, {
      x: 9.95,
      y: 2.44,
      w: 2.78,
      h: 0.45,
      fontSize: 10.5,
      color: C.text2,
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.rect, {
      x: 7.0,
      y: 3.08,
      w: 5.73,
      h: 0.58,
      fill: { color: C.background2 },
      line: { color: C.background2, width: 0 },
    });
    s.addText(d.rightFormula, {
      x: 7.12,
      y: 3.08,
      w: 5.49,
      h: 0.58,
      fontFace: "Courier New",
      fontSize: 9.8,
      bold: true,
      color: C.accent4,
      margin: 0,
      valign: "middle",
      isTextBox: true,
    });
    s.addText(bulletRuns(d.rightItems, 11.8, C.text1, 9), {
      x: 7.0,
      y: 3.84,
      w: 5.73,
      h: 2.95,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // SLIDE 6 (theory2): HMAC-SHA256 (dải công thức trên + bảng so sánh booktabs trái + 4 bước phải)
  {
    const d = SLIDES_DATA.theory2;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_2 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    s.addShape(pres.ShapeType.rect, {
      x: 0.6,
      y: 1.32,
      w: 12.13,
      h: 0.56,
      fill: { color: C.background2 },
      line: { color: C.background2, width: 0 },
    });
    s.addText(d.formulaBanner, {
      x: 0.78,
      y: 1.32,
      w: 11.77,
      h: 0.56,
      fontFace: "Courier New",
      fontSize: 10.5,
      bold: true,
      color: C.accent1,
      align: "center",
      valign: "middle",
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 6.66,
      y: 2.12,
      w: 0,
      h: 4.65,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    s.addText(d.leftTitle, {
      x: 0.6,
      y: 2.12,
      w: 5.78,
      h: 0.34,
      fontSize: 14,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    addBooktabsTable(s, pres, C, d.scopeRows, 0.6, 2.58, 5.78, [1.22, 2.22, 2.34], [0.42, 0.72, 0.72, 0.72, 0.72], {
      headerFontSize: 9.8,
      bodyFontSize: 9.4,
    });

    s.addText(d.rightTitle, {
      x: 6.95,
      y: 2.12,
      w: 5.78,
      h: 0.34,
      fontSize: 14,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.rightItems, 11.6, C.text1, 9), {
      x: 6.95,
      y: 2.58,
      w: 5.78,
      h: 4.2,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // SLIDE 7 (theory3): Deep Link & Email Gate (2 cột mở ngăn bởi đường kẻ mảnh)
  {
    const d = SLIDES_DATA.theory3;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_2 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    s.addShape(pres.ShapeType.line, {
      x: 6.66,
      y: 1.4,
      w: 0,
      h: 5.35,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    s.addText(d.leftTitle, {
      x: 0.6,
      y: 1.38,
      w: 5.75,
      h: 0.36,
      fontSize: 15,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.leftItems, 11.8, C.text1, 11), {
      x: 0.6,
      y: 1.9,
      w: 5.75,
      h: 4.85,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addText(d.rightTitle, {
      x: 7.0,
      y: 1.38,
      w: 5.73,
      h: 0.36,
      fontSize: 15,
      bold: true,
      color: C.accent2,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.rightItems, 11.8, C.text1, 11), {
      x: 7.0,
      y: 1.9,
      w: 5.73,
      h: 4.85,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // SLIDE 8 (theory4): Kiểm duyệt & EXIF (trái bullets, phải bảng booktabs + bullets)
  {
    const d = SLIDES_DATA.theory4;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_2 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    s.addShape(pres.ShapeType.line, {
      x: 6.66,
      y: 1.4,
      w: 0,
      h: 5.35,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    s.addText(d.leftTitle, {
      x: 0.6,
      y: 1.38,
      w: 5.75,
      h: 0.36,
      fontSize: 15,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.leftItems, 11.8, C.text1, 11), {
      x: 0.6,
      y: 1.9,
      w: 5.75,
      h: 4.85,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addText(d.rightTitle, {
      x: 7.0,
      y: 1.38,
      w: 5.73,
      h: 0.36,
      fontSize: 15,
      bold: true,
      color: C.accent2,
      margin: 0,
      isTextBox: true,
    });
    addBooktabsTable(s, pres, C, d.exifRows, 7.0, 1.9, 5.73, [1.28, 2.05, 2.4], [0.4, 0.72, 0.72], {
      headerFontSize: 9.8,
      bodyFontSize: 9.5,
    });
    s.addText(bulletRuns(d.rightItems, 11.8, C.text1, 10), {
      x: 7.0,
      y: 4.02,
      w: 5.73,
      h: 2.75,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // SLIDE 9 (theory5): Device Ban & Token Bucket (trái bullets, phải công thức + bullets)
  {
    const d = SLIDES_DATA.theory5;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_2 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    s.addShape(pres.ShapeType.line, {
      x: 6.66,
      y: 1.4,
      w: 0,
      h: 5.35,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    s.addText(d.leftTitle, {
      x: 0.6,
      y: 1.38,
      w: 5.75,
      h: 0.36,
      fontSize: 15,
      bold: true,
      color: C.accent4,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.leftItems, 11.8, C.text1, 11), {
      x: 0.6,
      y: 1.9,
      w: 5.75,
      h: 4.85,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addText(d.rightTitle, {
      x: 7.0,
      y: 1.38,
      w: 5.73,
      h: 0.36,
      fontSize: 15,
      bold: true,
      color: C.accent3,
      margin: 0,
      isTextBox: true,
    });
    s.addShape(pres.ShapeType.rect, {
      x: 7.0,
      y: 1.9,
      w: 5.73,
      h: 0.58,
      fill: { color: C.background2 },
      line: { color: C.background2, width: 0 },
    });
    s.addText(d.formula, {
      x: 7.12,
      y: 1.9,
      w: 5.49,
      h: 0.58,
      fontFace: "Courier New",
      fontSize: 9.1,
      bold: true,
      color: C.accent1,
      margin: 0,
      valign: "middle",
      isTextBox: true,
    });
    s.addText(bulletRuns(d.rightItems, 11.8, C.text1, 10), {
      x: 7.0,
      y: 2.7,
      w: 5.73,
      h: 4.05,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // =========================================================================
  // PHẦN III: PHÂN TÍCH THIẾT KẾ & TRIỂN KHAI (Slides 10 - 19)
  // =========================================================================
  const SEC_3 = "Phần III: Thiết kế & Triển khai";
  pres.addSection({ title: SEC_3 });
  addDivider(pres, C, SEC_3, SLIDES_DATA.div3);

  // SLIDE 11 (impl1): 2FA (Hình 1.3 + Bảng 1.1 Booktabs + ghi chú)
  {
    const d = SLIDES_DATA.impl1;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_3 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    addContainedDiagram(s, manifest, d.diagram, 0.55, 1.3, 4.95, 5.18);
    s.addText(d.diagramCaption, {
      x: 0.55,
      y: 6.52,
      w: 4.95,
      h: 0.4,
      fontSize: 9.5,
      italic: true,
      color: C.text2,
      align: "center",
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 5.7,
      y: 1.36,
      w: 0,
      h: 5.45,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    s.addText(d.tableTitle, {
      x: 5.95,
      y: 1.34,
      w: 6.78,
      h: 0.3,
      fontSize: 12.5,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    addBooktabsTable(s, pres, C, d.redisRows, 5.95, 1.72, 6.78, [1.62, 2.08, 0.56, 2.52], [0.36, 0.74, 0.62, 0.62, 0.62], {
      headerFontSize: 10,
      bodyFontSize: 9.4,
      monoCol: 0,
      monoFontSize: 8.8,
      centerCols: [2],
    });

    s.addText(d.noteTitle, {
      x: 5.95,
      y: 4.92,
      w: 6.78,
      h: 0.32,
      fontSize: 12.5,
      bold: true,
      color: C.accent2,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.noteItems, 11, C.text1, 7), {
      x: 5.95,
      y: 5.3,
      w: 6.78,
      h: 1.5,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // SLIDE 12 (impl2): HMAC-SHA256 (Hình 2.3 + 2 khối mở bên phải)
  {
    const d = SLIDES_DATA.impl2;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_3 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    addContainedDiagram(s, manifest, d.diagram, 0.55, 1.3, 7.4, 5.18);
    s.addText(d.diagramCaption, {
      x: 0.55,
      y: 6.52,
      w: 7.4,
      h: 0.38,
      fontSize: 9.5,
      italic: true,
      color: C.text2,
      align: "center",
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 8.15,
      y: 1.36,
      w: 0,
      h: 5.45,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    s.addText(d.sec1Title, {
      x: 8.4,
      y: 1.34,
      w: 4.33,
      h: 0.34,
      fontSize: 12.8,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.sec1Items, 10.8, C.text1, 6), {
      x: 8.4,
      y: 1.74,
      w: 4.33,
      h: 2.75,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 8.4,
      y: 4.62,
      w: 4.33,
      h: 0,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });
    s.addText(d.sec2Title, {
      x: 8.4,
      y: 4.78,
      w: 4.33,
      h: 0.32,
      fontSize: 12.5,
      bold: true,
      color: C.accent2,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.sec2Items, 10.8, C.text1, 6), {
      x: 8.4,
      y: 5.16,
      w: 4.33,
      h: 1.68,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // SLIDE 13 (impl3): Deep Link (Sequence trái + 3 khối mở ngăn hairline phải)
  {
    const d = SLIDES_DATA.impl3;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_3 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    addContainedDiagram(s, manifest, d.diagram, 0.55, 1.3, 5.65, 5.18);
    s.addText(d.diagramCaption, {
      x: 0.55,
      y: 6.52,
      w: 5.65,
      h: 0.4,
      fontSize: 9.5,
      italic: true,
      color: C.text2,
      align: "center",
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 6.4,
      y: 1.36,
      w: 0,
      h: 5.45,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    d.blocks.forEach((blk, i) => {
      const by = 1.34 + i * 1.88;
      if (i > 0) {
        s.addShape(pres.ShapeType.line, {
          x: 6.65,
          y: by - 0.14,
          w: 6.08,
          h: 0,
          line: { color: THEME.colors.accent6, width: 0.65 },
        });
      }
      s.addText(blk.title, {
        x: 6.65,
        y: by,
        w: 6.08,
        h: 0.32,
        fontSize: 12.8,
        bold: true,
        color: i === 2 ? C.accent2 : C.accent1,
        margin: 0,
        isTextBox: true,
      });
      s.addText(bulletRuns(blk.items, 11.2, C.text1, 5), {
        x: 6.65,
        y: by + 0.38,
        w: 6.08,
        h: 1.32,
        margin: 0,
        valign: "top",
        isTextBox: true,
      });
    });
  }

  // SLIDE 14 (impl4): Kiểm duyệt 4 tầng (Activity trái + State trên-phải + tích hợp dưới-phải)
  {
    const d = SLIDES_DATA.impl4;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_3 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    addContainedDiagram(s, manifest, d.diagLeft, 0.55, 1.3, 4.55, 5.18);
    s.addText(d.diagLeftCaption, {
      x: 0.55,
      y: 6.52,
      w: 4.55,
      h: 0.4,
      fontSize: 9.5,
      italic: true,
      color: C.text2,
      align: "center",
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 5.3,
      y: 1.36,
      w: 0,
      h: 5.45,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    addContainedDiagram(s, manifest, d.diagTopRight, 5.55, 1.3, 7.18, 3.25);
    s.addText(d.diagTopRightCaption, {
      x: 5.55,
      y: 4.58,
      w: 7.18,
      h: 0.28,
      fontSize: 9.5,
      italic: true,
      color: C.text2,
      align: "center",
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 5.55,
      y: 4.96,
      w: 7.18,
      h: 0,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });
    s.addText(d.implTitle, {
      x: 5.55,
      y: 5.1,
      w: 7.18,
      h: 0.3,
      fontSize: 12.2,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.implItems, 11, C.text1, 6), {
      x: 5.55,
      y: 5.46,
      w: 7.18,
      h: 1.4,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // SLIDE 15 (impl5): EXIF 2 lớp (Sequence trái + 2 khối mở phải)
  {
    const d = SLIDES_DATA.impl5;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_3 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    addContainedDiagram(s, manifest, d.diagram, 0.55, 1.3, 5.45, 5.18);
    s.addText(d.diagramCaption, {
      x: 0.55,
      y: 6.52,
      w: 5.45,
      h: 0.4,
      fontSize: 9.5,
      italic: true,
      color: C.text2,
      align: "center",
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 6.2,
      y: 1.36,
      w: 0,
      h: 5.45,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    s.addText(d.sec1Title, {
      x: 6.45,
      y: 1.36,
      w: 6.28,
      h: 0.34,
      fontSize: 13,
      bold: true,
      color: C.accent3,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.sec1Items, 11.4, C.text1, 7), {
      x: 6.45,
      y: 1.8,
      w: 6.28,
      h: 2.35,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 6.45,
      y: 4.3,
      w: 6.28,
      h: 0,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });
    s.addText(d.sec2Title, {
      x: 6.45,
      y: 4.46,
      w: 6.28,
      h: 0.34,
      fontSize: 13,
      bold: true,
      color: C.accent2,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.sec2Items, 11.4, C.text1, 7), {
      x: 6.45,
      y: 4.9,
      w: 6.28,
      h: 1.9,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // SLIDE 16 (impl6): Token Rotation (Sequence trên-trái + BE phải + dải Android nền nhẹ dưới)
  {
    const d = SLIDES_DATA.impl6;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_3 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    addContainedDiagram(s, manifest, d.diagram, 0.55, 1.3, 7.55, 3.88);
    s.addText(d.diagramCaption, {
      x: 0.55,
      y: 5.2,
      w: 7.55,
      h: 0.28,
      fontSize: 9.5,
      italic: true,
      color: C.text2,
      align: "center",
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 8.3,
      y: 1.34,
      w: 0,
      h: 4.15,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    s.addText(d.beTitle, {
      x: 8.55,
      y: 1.34,
      w: 4.18,
      h: 0.42,
      fontSize: 12.5,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.beItems, 10.8, C.text1, 6), {
      x: 8.55,
      y: 1.84,
      w: 4.18,
      h: 3.65,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.rect, {
      x: 0.6,
      y: 5.66,
      w: 12.13,
      h: 1.2,
      fill: { color: C.background2 },
      line: { color: C.background2, width: 0 },
    });
    s.addText(d.andTitle, {
      x: 0.8,
      y: 5.76,
      w: 11.73,
      h: 0.28,
      fontSize: 12,
      bold: true,
      color: C.accent3,
      margin: 0,
      isTextBox: true,
    });
    s.addText(d.andText, {
      x: 0.8,
      y: 6.08,
      w: 11.73,
      h: 0.7,
      fontSize: 11.4,
      color: C.text1,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // SLIDE 17 (impl7): Email Gate (Sequence trái + BE/Android phải)
  {
    const d = SLIDES_DATA.impl7;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_3 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    addContainedDiagram(s, manifest, d.diagram, 0.55, 1.3, 7.4, 5.18);
    s.addText(d.diagramCaption, {
      x: 0.55,
      y: 6.52,
      w: 7.4,
      h: 0.38,
      fontSize: 9.5,
      italic: true,
      color: C.text2,
      align: "center",
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 8.15,
      y: 1.36,
      w: 0,
      h: 5.45,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    s.addText(d.beTitle, {
      x: 8.4,
      y: 1.34,
      w: 4.33,
      h: 0.4,
      fontSize: 12.2,
      bold: true,
      color: C.accent2,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.beItems, 10.6, C.text1, 6), {
      x: 8.4,
      y: 1.8,
      w: 4.33,
      h: 2.55,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 8.4,
      y: 4.48,
      w: 4.33,
      h: 0,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });
    s.addText(d.andTitle, {
      x: 8.4,
      y: 4.64,
      w: 4.33,
      h: 0.36,
      fontSize: 12.2,
      bold: true,
      color: C.accent3,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.andItems, 10.6, C.text1, 6), {
      x: 8.4,
      y: 5.06,
      w: 4.33,
      h: 1.75,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // SLIDE 18 (impl8): Device Ban (Sequence ngang trên + 2 cột mở dưới)
  {
    const d = SLIDES_DATA.impl8;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_3 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    addContainedDiagram(s, manifest, d.diagram, 0.6, 1.28, 12.13, 2.95);
    s.addText(d.diagramCaption, {
      x: 0.6,
      y: 4.26,
      w: 12.13,
      h: 0.28,
      fontSize: 9.5,
      italic: true,
      color: C.text2,
      align: "center",
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 0.6,
      y: 4.62,
      w: 12.13,
      h: 0,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });
    s.addShape(pres.ShapeType.line, {
      x: 6.66,
      y: 4.76,
      w: 0,
      h: 2.1,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    s.addText(d.andTitle, {
      x: 0.6,
      y: 4.76,
      w: 5.8,
      h: 0.32,
      fontSize: 12.5,
      bold: true,
      color: C.accent3,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.andItems, 10.6, C.text1, 5), {
      x: 0.6,
      y: 5.14,
      w: 5.8,
      h: 1.75,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addText(d.beTitle, {
      x: 6.95,
      y: 4.76,
      w: 5.78,
      h: 0.32,
      fontSize: 12.5,
      bold: true,
      color: C.accent4,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.beItems, 10.6, C.text1, 5), {
      x: 6.95,
      y: 5.14,
      w: 5.78,
      h: 1.75,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // SLIDE 19 (impl9): Rate Limiting & CAPTCHA (Sequence + Bảng Booktabs + Activity + Ghi chú)
  {
    const d = SLIDES_DATA.impl9;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_3 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    addContainedDiagram(s, manifest, d.seqDiagram, 0.55, 1.28, 7.25, 3.05);
    s.addText(d.seqCaption, {
      x: 0.55,
      y: 4.35,
      w: 7.25,
      h: 0.28,
      fontSize: 9.5,
      italic: true,
      color: C.text2,
      align: "center",
      margin: 0,
      isTextBox: true,
    });

    s.addText(d.rateTitle, {
      x: 0.6,
      y: 4.7,
      w: 7.2,
      h: 0.28,
      fontSize: 11.5,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    addBooktabsTable(s, pres, C, d.rateRows, 0.6, 5.0, 7.2, [3.6, 1.8, 1.8], [0.34, 0.37, 0.37, 0.37, 0.37], {
      headerFontSize: 10,
      bodyFontSize: 9.8,
      centerCols: [1, 2],
      boldCols: [1, 2],
    });

    s.addShape(pres.ShapeType.line, {
      x: 7.98,
      y: 1.32,
      w: 0,
      h: 5.52,
      line: { color: THEME.colors.accent6, width: 0.75 },
    });

    addContainedDiagram(s, manifest, d.actDiagram, 8.12, 1.28, 1.98, 5.22);
    s.addText(d.actCaption, {
      x: 8.12,
      y: 6.52,
      w: 1.98,
      h: 0.34,
      fontSize: 9,
      italic: true,
      color: C.text2,
      align: "center",
      margin: 0,
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 10.22,
      y: 1.32,
      w: 0,
      h: 5.52,
      line: { color: THEME.colors.accent6, width: 0.6 },
    });

    s.addText(d.implTitle, {
      x: 10.36,
      y: 1.34,
      w: 2.38,
      h: 0.48,
      fontSize: 12,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText(bulletRuns(d.implItems, 10.3, C.text1, 9), {
      x: 10.36,
      y: 1.94,
      w: 2.38,
      h: 4.85,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });
  }

  // =========================================================================
  // PHẦN IV: TỔNG KẾT TIẾN ĐỘ & THẢO LUẬN (Slides 20 - 22)
  // =========================================================================
  const SEC_4 = "Phần IV: Tổng kết tiến độ & Q&A";
  pres.addSection({ title: SEC_4 });
  addDivider(pres, C, SEC_4, SLIDES_DATA.div4);

  // SLIDE 21: MA TRẬN TỔNG HỢP (LaTeX Booktabs)
  {
    const d = SLIDES_DATA.matrix;
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_4 });
    s.addNotes(d.notes);
    s.addText(d.running, { placeholder: "running" });
    s.addText(d.title, { placeholder: "title" });

    addBooktabsTable(
      s,
      pres,
      C,
      d.tableRows,
      0.6,
      1.3,
      12.13,
      [0.42, 2.28, 2.38, 4.75, 2.3],
      [0.38, 0.56, 0.56, 0.56, 0.56, 0.56, 0.56, 0.56, 0.56, 0.56],
      {
        headerFontSize: 10.2,
        bodyFontSize: 9.5,
        centerCols: [0],
        boldCols: [0, 1],
        highlightCol1: true,
        margin: [2, 5, 2, 5],
      }
    );
  }

  // SLIDE 22: KẾT LUẬN TIẾN ĐỘ & Q&A (MONOGRAPH_NAVY — 3 cột mở)
  {
    const d = SLIDES_DATA.closing;
    const s = pres.addSlide({ masterName: "MONOGRAPH_NAVY", sectionTitle: SEC_4 });
    s.addNotes(d.notes);

    s.addText(d.partLabel, {
      x: 0.75,
      y: 0.68,
      w: 8.5,
      h: 0.28,
      fontSize: 12,
      bold: true,
      color: "93C5FD",
      margin: 0,
      isTextBox: true,
    });
    s.addText(d.title, {
      x: 0.75,
      y: 1.04,
      w: 11.8,
      h: 1.25,
      fontFace: THEME.headFontFace,
      fontSize: 36,
      bold: true,
      color: C.background1,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addShape(pres.ShapeType.line, {
      x: 0.75,
      y: 2.52,
      w: 11.83,
      h: 0,
      line: { color: "2B4C6F", width: 0.8 },
    });

    s.addShape(pres.ShapeType.line, {
      x: 4.58,
      y: 2.75,
      w: 0,
      h: 3.1,
      line: { color: "2B4C6F", width: 0.75 },
    });
    s.addShape(pres.ShapeType.line, {
      x: 8.72,
      y: 2.75,
      w: 0,
      h: 3.1,
      line: { color: "2B4C6F", width: 0.75 },
    });

    const cXs = [0.75, 4.82, 8.96];
    const cW = 3.62;
    d.columns.forEach((col, i) => {
      const cx = cXs[i];
      s.addText(col.num, {
        x: cx,
        y: 2.72,
        w: cW,
        h: 0.45,
        fontFace: THEME.headFontFace,
        fontSize: 26,
        bold: true,
        color: "93C5FD",
        margin: 0,
        isTextBox: true,
      });
      s.addText(col.title, {
        x: cx,
        y: 3.24,
        w: cW,
        h: 0.36,
        fontSize: 14.5,
        bold: true,
        color: C.background1,
        margin: 0,
        isTextBox: true,
      });
      s.addText(bulletRuns(col.items, 11.8, C.accent6, 9), {
        x: cx,
        y: 3.74,
        w: cW,
        h: 2.15,
        margin: 0,
        valign: "top",
        isTextBox: true,
      });
    });

    s.addShape(pres.ShapeType.line, {
      x: 0.75,
      y: 6.18,
      w: 11.83,
      h: 0,
      line: { color: "2B4C6F", width: 0.8 },
    });
    s.addText(d.footerPrompt, {
      x: 0.75,
      y: 6.32,
      w: 11.83,
      h: 0.44,
      fontSize: 13.5,
      bold: true,
      color: "93C5FD",
      margin: 0,
      valign: "middle",
      isTextBox: true,
    });
  }

  let finalOut = PRIMARY_OUT;
  try {
    await pres.writeFile({ fileName: PRIMARY_OUT });
  } catch (err) {
    if (err && (err.code === "EBUSY" || String(err.message).includes("EBUSY"))) {
      console.warn("PRIMARY_LOCKED_FALLBACK:", PRIMARY_OUT);
      finalOut = FALLBACK_OUT;
      await pres.writeFile({ fileName: FALLBACK_OUT });
    } else {
      throw err;
    }
  }
  await applyTheme(finalOut, THEME);
  console.log("BUILT_FILE:" + finalOut);
}

main().catch((err) => {
  console.error("BUILD_FAILED:", err);
  process.exit(1);
});
