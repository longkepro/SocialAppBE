/**
 * Bản dựng thử 4 slide đại diện theo phong cách Swiss Academic Monograph:
 * - Kết hợp `frontend-design` + `canvas-design` + `pptx` để lược bỏ hoàn toàn các dấu hiệu "AI-generated".
 * - 0 thẻ bo tròn, 0 bóng đổ, 0 pill badge ALL-CAPS, 0 icon vòng tròn lặp lại, bảng chuẩn LaTeX booktabs.
 */

const fs = require("fs");
const path = require("path");
const SKILL_DIR = "C:\\Users\\ADMIN\\.gemini\\config\\skills\\pptx";
const SKILL_MODULES = path.join(SKILL_DIR, "node_modules");
const reqSkill = (name) => require(require.resolve(name, { paths: [SKILL_MODULES] }));

const PptxGenJS = reqSkill("pptxgenjs");
const { applyTheme } = require(path.join(SKILL_DIR, "scripts", "apply_theme.js"));

const DIAG_DIR = path.join(__dirname, "diagrams");
const OUT_PATH = path.join(__dirname, "SocialApp_Editorial_Preview_4slides.pptx");

const EDITORIAL_THEME = {
  name: "SocialApp Swiss Academic Monograph",
  headFontFace: "Cambria",
  bodyFontFace: "Calibri",
  colors: {
    dk1: "111827", // Charcoal Ink
    lt1: "FFFFFF", // Pure Paper White
    dk2: "5B6778", // Muted Slate
    lt2: "F6F8FA", // Subtle Paper Tint
    accent1: "16324F", // Oxford Prussian Navy
    accent2: "0E6B6B", // Deep Academic Teal
    accent3: "1D4E89", // Secondary Academic Blue
    accent4: "991B1B", // Muted Crimson
    accent5: "92400E", // Muted Ochre
    accent6: "D8DEE6", // Hairline Rule Gray
    hlink: "1D4E89",
    folHlink: "16324F",
  },
};

function bulletRuns(items, fontSize, color, paraSpaceAfter = 7) {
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
  if (!meta) throw new Error("Missing diagram: " + imgName);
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

async function main() {
  const manifest = JSON.parse(fs.readFileSync(path.join(DIAG_DIR, "manifest.json"), "utf8"));

  const pres = new PptxGenJS();
  pres.layout = "LAYOUT_WIDE"; // 13.333" x 7.5"
  pres.theme = {
    headFontFace: EDITORIAL_THEME.headFontFace,
    bodyFontFace: EDITORIAL_THEME.bodyFontFace,
  };
  pres.title = "SocialApp - Editorial Monograph Preview";
  pres.author = "Nhóm dự án SocialApp";
  pres.subject = "Bản thử nghiệm 4 slide phong cách học thuật biên tập";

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
            w: 9.5,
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
            fontSize: 27,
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
          line: { color: EDITORIAL_THEME.colors.accent6, width: 0.75 },
        },
      },
      {
        text: {
          text: "SocialApp Security Architecture   |   Báo cáo đồ án bảo mật",
          options: {
            x: 0.6,
            y: 7.1,
            w: 9.5,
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
  // SLIDE 1: TRANG BÌA (Editorial Monograph Cover)
  // =========================================================================
  const SEC_1 = "01 Bìa mẫu";
  pres.addSection({ title: SEC_1 });
  {
    const s = pres.addSlide({ masterName: "COVER_WHITE", sectionTitle: SEC_1 });
    s.addNotes("[0:25] Trang bìa mẫu theo phong cách học thuật biên tập (Swiss Academic Monograph).");

    // Running label thường (Sentence case, không pill, không ALL-CAPS)
    s.addText("Báo cáo đồ án bảo mật  /  Thời lượng 10 phút", {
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

    // Tiêu đề chính Cambria cỡ lớn
    s.addText("Kiến trúc Bảo mật Đa tầng\ncho Hệ thống Mạng xã hội\nSocialApp", {
      x: 0.7,
      y: 1.32,
      w: 7.35,
      h: 2.3,
      fontFace: THEME_SAFE_HEAD(),
      fontSize: 38,
      bold: true,
      color: C.text1,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    // Phụ đề 1 câu
    s.addText(
      "Phòng thủ khép kín 9 lớp từ xác thực phiên, toàn vẹn API đến bảo vệ nội dung UGC, ảnh EXIF và điều tiết tải chống DoS.",
      {
        x: 0.7,
        y: 3.75,
        w: 7.25,
        h: 0.68,
        fontSize: 14.5,
        color: C.text2,
        margin: 0,
        valign: "top",
        isTextBox: true,
      }
    );

    // Đường kẻ ngang mảnh tách khối Stack (không hộp, không bóng đổ)
    s.addShape(pres.ShapeType.line, {
      x: 0.7,
      y: 4.75,
      w: 7.25,
      h: 0,
      line: { color: EDITORIAL_THEME.colors.accent6, width: 0.9 },
    });

    const stackCols = [
      { k: "Client", v: "Android\nKeystore • OkHttp" },
      { k: "Backend", v: "Laravel API\nSanctum • HMAC" },
      { k: "Cache", v: "Redis\nLock • Lua Bucket" },
      { k: "Dịch vụ ngoài", v: "AI & Turnstile\nhf.space • Captcha" },
    ];
    stackCols.forEach((col, i) => {
      const cx = 0.7 + i * 1.85;
      s.addText(col.k, {
        x: cx,
        y: 4.96,
        w: 1.72,
        h: 0.26,
        fontSize: 10.5,
        bold: true,
        color: C.accent1,
        margin: 0,
        isTextBox: true,
      });
      s.addText(col.v, {
        x: cx,
        y: 5.26,
        w: 1.72,
        h: 0.65,
        fontSize: 11,
        color: C.text2,
        margin: 0,
        valign: "top",
        isTextBox: true,
      });
    });

    // Đường kẻ đáy mảnh + thông tin học thuật
    s.addShape(pres.ShapeType.line, {
      x: 0.7,
      y: 6.32,
      w: 7.25,
      h: 0,
      line: { color: EDITORIAL_THEME.colors.accent6, width: 0.75 },
    });
    s.addText("Nhóm thực hiện: [Tên nhóm / 3 Thành viên]   |   Học phần: [Tên môn học]   |   GVHD: [Tên giảng viên]", {
      x: 0.7,
      y: 6.48,
      w: 7.25,
      h: 0.35,
      fontSize: 11,
      color: C.text2,
      margin: 0,
      isTextBox: true,
    });

    // Ảnh tràn mép hoàn toàn bên phải (full-bleed, không viền)
    s.addImage({
      path: path.join(DIAG_DIR, "editorial_cover_right.png"),
      x: 8.35,
      y: 0,
      w: 4.983,
      h: 7.5,
    });
  }

  // =========================================================================
  // SLIDE 2: SLIDE CHUYỂN PHẦN (Section Divider — Phần II)
  // =========================================================================
  const SEC_2 = "02 Chuyển phần II mẫu";
  pres.addSection({ title: SEC_2 });
  {
    const s = pres.addSlide({ masterName: "MONOGRAPH_NAVY", sectionTitle: SEC_2 });
    s.addNotes("[0:05] Slide chuyển phần II mẫu theo phong cách học thuật với chữ số La Mã lớn và mục lục kẻ mảnh.");

    // Chữ số La Mã điêu khắc cỡ lớn
    s.addText("II", {
      x: 0.72,
      y: 0.52,
      w: 2.4,
      h: 1.25,
      fontFace: THEME_SAFE_HEAD(),
      fontSize: 84,
      bold: true,
      color: C.accent6,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addText("Phần II", {
      x: 0.75,
      y: 1.88,
      w: 6.2,
      h: 0.28,
      fontSize: 12.5,
      bold: true,
      color: "5EEAD4",
      margin: 0,
      isTextBox: true,
    });

    s.addText("Cơ sở Lý thuyết\ncủa từng Phân hệ Bảo mật", {
      x: 0.75,
      y: 2.22,
      w: 6.3,
      h: 1.15,
      fontFace: THEME_SAFE_HEAD(),
      fontSize: 31,
      bold: true,
      color: C.background1,
      margin: 0,
      valign: "top",
      isTextBox: true,
    });

    s.addText("Nguyên lý mật mã học, kiểm soát truy cập, chuẩn hóa nội dung và điều tiết tải.", {
      x: 0.75,
      y: 3.45,
      w: 6.2,
      h: 0.45,
      fontSize: 13,
      color: C.accent6,
      margin: 0,
      isTextBox: true,
    });

    // Mục lục sách chuyên khảo (không đóng khung hộp — chỉ dùng các đường kẻ mảnh 0.5pt)
    const tocItems = [
      "II.1   Xác thực hai yếu tố (TOTP RFC 6238) & Refresh Token Rotation",
      "II.2   Ký số Request (HMAC-SHA256 RFC 2104) & Cơ chế Anti-Replay",
      "II.3   Bảo vệ Deep Link UGC & Xác thực Email Gate",
      "II.4   Kiểm duyệt Tự động Đa tầng & Xóa Metadata Ảnh (EXIF)",
      "II.5   Device ID Ban, Token Bucket Lua & Adaptive CAPTCHA",
    ];
    tocItems.forEach((line, idx) => {
      const ly = 4.18 + idx * 0.52;
      s.addShape(pres.ShapeType.line, {
        x: 0.75,
        y: ly,
        w: 6.25,
        h: 0,
        line: { color: "2B4C6F", width: 0.6 },
      });
      s.addText(line, {
        x: 0.75,
        y: ly + 0.06,
        w: 6.25,
        h: 0.4,
        fontSize: 12,
        color: C.background1,
        margin: 0,
        valign: "middle",
        isTextBox: true,
      });
    });
    s.addShape(pres.ShapeType.line, {
      x: 0.75,
      y: 4.18 + tocItems.length * 0.52,
      w: 6.25,
      h: 0,
      line: { color: "2B4C6F", width: 0.6 },
    });

    // Ảnh tràn mép bên phải hoàn toàn (không viền, không hộp)
    s.addImage({
      path: path.join(DIAG_DIR, "editorial_div2_right.png"),
      x: 7.55,
      y: 0,
      w: 5.783,
      h: 7.5,
    });
  }

  // =========================================================================
  // SLIDE 3: CƠ SỞ LÝ THUYẾT (Zero Cards — Open Grid + Hairline + Stat Anchor)
  // =========================================================================
  const SEC_3 = "03 Lý thuyết mẫu";
  pres.addSection({ title: SEC_3 });
  {
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_3 });
    s.addNotes("[0:35] Slide Lý thuyết mẫu: bỏ hoàn toàn thẻ bo tròn, dùng lưới 2 cột mở với đường kẻ dọc mảnh, số liệu neo cỡ lớn và vùng công thức nền giấy nhẹ.");
    s.addText("Phần II  /  Cơ sở lý thuyết (1/5)", { placeholder: "running" });
    s.addText("Xác thực hai yếu tố và xoay vòng phiên", { placeholder: "title" });

    // Đường kẻ dọc mảnh phân 2 cột tại x = 6.66"
    s.addShape(pres.ShapeType.line, {
      x: 6.66,
      y: 1.4,
      w: 0,
      h: 5.35,
      line: { color: EDITORIAL_THEME.colors.accent6, width: 0.75 },
    });

    // --- CỘT TRÁI: 2FA ---
    s.addText("01  Xác thực hai yếu tố (TOTP RFC 6238 & Recovery)", {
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

    // Hai thông số neo không đóng khung
    s.addText("30s", {
      x: 0.6,
      y: 1.86,
      w: 2.6,
      h: 0.56,
      fontFace: THEME_SAFE_HEAD(),
      fontSize: 34,
      bold: true,
      color: C.accent2,
      margin: 0,
      isTextBox: true,
    });
    s.addText("Chu kỳ sinh mã TOTP theo UTC\n(cửa sổ lệch giờ cho phép ±1 bước)", {
      x: 0.6,
      y: 2.44,
      w: 2.7,
      h: 0.45,
      fontSize: 10.5,
      color: C.text2,
      margin: 0,
      isTextBox: true,
    });

    s.addText("60-bit", {
      x: 3.55,
      y: 1.86,
      w: 2.8,
      h: 0.56,
      fontFace: THEME_SAFE_HEAD(),
      fontSize: 34,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText("Entropy cho mỗi Recovery Code\n(8 mã × 12 ký tự bảng 32 ký tự)", {
      x: 3.55,
      y: 2.44,
      w: 2.8,
      h: 0.45,
      fontSize: 10.5,
      color: C.text2,
      margin: 0,
      isTextBox: true,
    });

    // Dải công thức nền giấy nhẹ (hình chữ nhật sắc nét, không bo tròn, không viền)
    s.addShape(pres.ShapeType.rect, {
      x: 0.6,
      y: 3.08,
      w: 5.72,
      h: 0.62,
      fill: { color: C.background2 },
      line: { color: C.background2, width: 0 },
    });
    s.addText("T = floor((UTC − T0)/30) | HMAC-SHA1(K, T) | 31-bit mod 10⁶", {
      x: 0.72,
      y: 3.08,
      w: 5.48,
      h: 0.62,
      fontFace: "Courier New",
      fontSize: 9.6,
      bold: true,
      color: C.accent1,
      margin: 0,
      valign: "middle",
      isTextBox: true,
    });

    s.addText(
      bulletRuns(
        [
          "Khóa bí mật 160-bit CSPRNG mã hóa Base32, truyền một lần qua mã QR (otpauth://); băm lồng HMAC-SHA1 giữ tính PRF và chống mở rộng độ dài.",
          "Xác minh hằng thời gian (constant-time) và lưu mốc T_last để từ chối mọi mã có T ≤ T_last nhằm triệt tiêu Replay Attack.",
          "Khóa TOTP mã hóa hai chiều để máy chủ tính lại; ngược lại Recovery Codes băm một chiều Argon2id/bcrypt và xóa vĩnh viễn sau một lần dùng.",
        ],
        12,
        C.text1,
        10
      ),
      {
        x: 0.6,
        y: 3.9,
        w: 5.72,
        h: 2.85,
        margin: 0,
        valign: "top",
        isTextBox: true,
      }
    );

    // --- CỘT PHẢI: TOKEN ROTATION ---
    s.addText("02  Access Token ngắn hạn & Refresh Token Rotation", {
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

    s.addText("15 phút", {
      x: 7.0,
      y: 1.86,
      w: 2.6,
      h: 0.56,
      fontFace: THEME_SAFE_HEAD(),
      fontSize: 34,
      bold: true,
      color: C.accent2,
      margin: 0,
      isTextBox: true,
    });
    s.addText("TTL Access Token (900 giây)\nthay cho Sanctum expiration => null", {
      x: 7.0,
      y: 2.44,
      w: 2.75,
      h: 0.45,
      fontSize: 10.5,
      color: C.text2,
      margin: 0,
      isTextBox: true,
    });

    s.addText("14 ngày", {
      x: 9.95,
      y: 1.86,
      w: 2.75,
      h: 0.56,
      fontFace: THEME_SAFE_HEAD(),
      fontSize: 34,
      bold: true,
      color: C.accent1,
      margin: 0,
      isTextBox: true,
    });
    s.addText("TTL tối đa Refresh Token xoay vòng\nmã hóa AES-GCM trong AndroidKeyStore", {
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
      h: 0.62,
      fill: { color: C.background2 },
      line: { color: C.background2, width: 0 },
    });
    s.addText("used_at != null   =>   revokeFamily(family_id) + HTTP 401", {
      x: 7.12,
      y: 3.08,
      w: 5.49,
      h: 0.62,
      fontFace: "Courier New",
      fontSize: 10.2,
      bold: true,
      color: C.accent4,
      margin: 0,
      valign: "middle",
      isTextBox: true,
    });

    s.addText(
      bulletRuns(
        [
          "Khắc phục 3 nguy cơ: lộ token vĩnh viễn, đánh cắp Refresh Token dùng lại âm thầm, và Concurrent 401 Race Condition khi nhiều API hết hạn cùng lúc.",
          "Mỗi lần làm mới đánh dấu used_at trên token cũ và phát hành cặp (access_token, refresh_token) mới thuộc cùng chuỗi family_id.",
          "Reuse Detection: nếu token đã dùng lại bị gửi lên, hệ thống thu hồi toàn bộ family_id; chống race bằng lockForUpdate() và synchronized(refreshLock).",
        ],
        12,
        C.text1,
        10
      ),
      {
        x: 7.0,
        y: 3.9,
        w: 5.73,
        h: 2.85,
        margin: 0,
        valign: "top",
        isTextBox: true,
      }
    );
  }

  // =========================================================================
  // SLIDE 4: THIẾT KẾ & TRIỂN KHAI (Sơ đồ gốc sạch + Bảng chuẩn Booktabs)
  // =========================================================================
  const SEC_4 = "04 Thiết kế & Triển khai mẫu";
  pres.addSection({ title: SEC_4 });
  {
    const s = pres.addSlide({ masterName: "MONOGRAPH_LIGHT", sectionTitle: SEC_4 });
    s.addNotes("[0:35] Slide Thiết kế & Triển khai mẫu: giữ nguyên Hình 1.3 và Bảng 1.1 từ tài liệu kỹ thuật, loại bỏ khung bo tròn/bóng đổ và trình bày bảng theo chuẩn LaTeX booktabs.");
    s.addText("Phần III  /  Phân tích thiết kế và triển khai (1/9)", { placeholder: "running" });
    s.addText("Triển khai 2FA: luồng đăng nhập hai bước và kho Redis", { placeholder: "title" });

    // Trái: Sơ đồ gốc đặt trực tiếp trên nền trắng (không khung viền thừa)
    addContainedDiagram(s, manifest, "f1_2fa_login_seq.png", 0.55, 1.3, 4.95, 5.18);
    s.addText("Hình 1.3 — Luồng đăng nhập hai bước, rehash Argon2id và dự phòng Recovery Code.", {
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

    // Đường kẻ dọc mảnh phân chia sơ đồ và bảng thông số
    s.addShape(pres.ShapeType.line, {
      x: 5.7,
      y: 1.36,
      w: 0,
      h: 5.45,
      line: { color: EDITORIAL_THEME.colors.accent6, width: 0.75 },
    });

    // Phải trên: Tiêu đề bảng + Bảng chuẩn LaTeX Booktabs (chỉ kẻ ngang, 0 kẻ dọc)
    s.addText("Bảng 1.1 — Cấu trúc Key-Value trên Redis (TwoFactorChallengeStore)", {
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

    const redisRows = [
      ["Key Pattern", "Cấu trúc giá trị", "TTL", "Mục đích & Đảm bảo an toàn"],
      [
        "2fa:challenge:\n{token_hash}",
        "JSON { user_id, provider, attempts, ip, user_epoch, issued_at, expires_at }",
        "300s",
        "Chỉ lưu SHA-256; giữ nguyên expires_at; xóa ngay khi dùng hoặc chạm 5 lần sai (429).",
      ],
      [
        "2fa:challenge:lock:\n{token_hash}",
        "Redis distributed lock (owner, timeout 10s, wait 5s)",
        "10s",
        "Tuần tự hóa các request 2fa-verify song song, chống race condition đếm attempts.",
      ],
      [
        "2fa:user_epoch:\n{user_id}",
        "Số nguyên epoch (mặc định 0 nếu chưa thu hồi)",
        "360s",
        "Thu hồi toàn bộ challenge còn hạn của user trong O(1) mà không phải quét KEYS *.",
      ],
      [
        "2fa:user_epoch:lock:\n{user_id}",
        "Redis distributed lock (timeout 10s, wait 5s)",
        "10s",
        "Tuần tự hóa thao tác đọc/tăng user_epoch giữa create() và revokeForUser().",
      ],
    ];

    const rowH = [0.36, 0.74, 0.62, 0.62, 0.62];
    const tblY = 1.72;
    const tblW = 6.78;
    const tblData = redisRows.map((row, rIdx) =>
      row.map((cell, cIdx) => ({
        text: cell,
        options: {
          bold: rIdx === 0 || cIdx === 0,
          fontFace: cIdx === 0 && rIdx > 0 ? "Courier New" : undefined,
          fontSize: rIdx === 0 ? 10 : cIdx === 0 ? 8.8 : 9.4,
          color: rIdx === 0 ? C.accent1 : C.text1,
          fill: { color: rIdx === 0 ? C.background2 : C.background1 },
          align: cIdx === 2 ? "center" : "left",
          valign: "middle",
          margin: [3, 5, 3, 5],
        },
      }))
    );

    s.addTable(tblData, {
      x: 5.95,
      y: tblY,
      w: tblW,
      colW: [1.62, 2.08, 0.56, 2.52],
      rowH,
      border: { type: "none" },
      autoPage: false,
    });

    // Các đường kẻ ngang Booktabs (top rule, midrule, faint row dividers, bottom rule)
    let accY = tblY;
    s.addShape(pres.ShapeType.line, {
      x: 5.95,
      y: accY,
      w: tblW,
      h: 0,
      line: { color: EDITORIAL_THEME.colors.accent1, width: 1.4 },
    });
    rowH.forEach((rh, idx) => {
      accY += rh;
      const isMid = idx === 0;
      const isBot = idx === rowH.length - 1;
      s.addShape(pres.ShapeType.line, {
        x: 5.95,
        y: accY,
        w: tblW,
        h: 0,
        line: {
          color: isMid || isBot ? EDITORIAL_THEME.colors.accent1 : EDITORIAL_THEME.colors.accent6,
          width: isMid ? 1.0 : isBot ? 1.4 : 0.5,
        },
      });
    });

    // Phải dưới: Ghi chú mở (không hộp, không viền bo tròn)
    s.addText("Luồng Setup → Confirm (Hình 1.2) và Khôi phục mật khẩu (Hình 1.4)", {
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
    s.addText(
      bulletRuns(
        [
          "Setup → Confirm: POST /api/2fa/setup kiểm tra current_password, Android render QR bằng ZXing; chỉ set two_factor_confirmed_at & cấp 8 Recovery Codes sau OTP đầu tiên.",
          "Quên mật khẩu: /api/forgot-password trả 200 OK trung tính (chống Account Enumeration), reset token TTL 60p; cập nhật Argon2id xong thu hồi 100% Sanctum token cũ.",
        ],
        11,
        C.text1,
        7
      ),
      {
        x: 5.95,
        y: 5.3,
        w: 6.78,
        h: 1.5,
        margin: 0,
        valign: "top",
        isTextBox: true,
      }
    );
  }

  await pres.writeFile({ fileName: OUT_PATH });
  await applyTheme(OUT_PATH, EDITORIAL_THEME);
  console.log("EDITORIAL_PREVIEW_OK:" + OUT_PATH);
}

function THEME_SAFE_HEAD() {
  return EDITORIAL_THEME.headFontFace;
}

main().catch((err) => {
  console.error("BUILD_FAILED:", err);
  process.exit(1);
});
