/**
 * Dữ liệu cấu trúc & Speaker Notes cho Báo cáo Tiến độ Dự án SocialApp (22 slide, 10 phút).
 * Phong cách: Swiss Academic Monograph.
 * Thuật ngữ thống nhất: "cơ chế an toàn" / "cơ chế bảo vệ"; văn phong khách quan, tránh từ ngữ tuyệt đối hóa.
 */

const THEME = {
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

const SLIDES_DATA = {
  meta: {
    deckTitle: "SocialApp — Báo cáo Tiến độ Dự án",
    author: "Nhóm dự án SocialApp",
    subject: "Báo cáo tiến độ dự án",
    footerLeft: "SocialApp",
  },

  // =========================================================================
  // SLIDE 1: TRANG BÌA (COVER_WHITE)
  // =========================================================================
  slide1: {
    runningLabel: "Báo cáo tiến độ dự án",
    title: "Báo cáo Tiến độ Dự án\nSocialApp",
    subtitle:
      "Tổng hợp kết quả phân tích, thiết kế và triển khai phần các cơ chế an toàn trên Android Client, Laravel Backend, Redis và các dịch vụ phụ trợ.",
    academicInfo: "Nhóm thực hiện: [Tên nhóm / 3 Thành viên]   |   Học phần: [Tên môn học]   |   GVHD: [Tên giảng viên]",
    image: "art_cover.png",
    notes:
      "[0:25] Kính chào giảng viên và hội đồng. Nhóm xin trình bày báo cáo tiến độ dự án mạng xã hội SocialApp, tập trung vào phần các cơ chế an toàn đã phân tích, thiết kế và triển khai. Nội dung gồm 4 phần: Phần I Đặt vấn đề chung -> Phần II Cơ sở lý thuyết -> Phần III Phân tích thiết kế và triển khai kèm bảng thông số và sơ đồ luồng -> Phần IV Tổng kết tiến độ và kế hoạch tiếp theo.",
  },

  // =========================================================================
  // PHẦN I: ĐẶT VẤN ĐỀ CHUNG (Slides 2 - 3)
  // =========================================================================
  div1: {
    roman: "I",
    partLabel: "Phần I",
    title: "Đặt vấn đề chung &\nBài toán cần giải quyết",
    subtitle: "Xác định các yêu cầu và nhóm bài toán an toàn trọng tâm cho một nền tảng mạng xã hội di động.",
    image: "art_div1.png",
    items: [
      "I.1   Bối cảnh bài toán an toàn trên ứng dụng mạng xã hội di động (UGC & API)",
      "I.2   Ba nhóm bài toán an toàn cần giải quyết trong phạm vi báo cáo",
    ],
    notes:
      "[0:05] Chuyển sang Phần I: Đặt vấn đề chung và xác định ba nhóm bài toán an toàn trọng tâm cần giải quyết cho nền tảng mạng xã hội di động.",
  },

  slide3_overview: {
    running: "Phần I  —  Đặt vấn đề chung",
    title: "Các bài toán an toàn cần giải quyết trên nền tảng mạng xã hội",
    problemTitle: "Yêu cầu đặt ra vượt ngoài phạm vi HTTPS và đăng nhập mật khẩu cơ bản",
    problemDesc:
      "Với một ứng dụng mạng xã hội di động cho phép người dùng đăng bài, chia sẻ liên kết, tải hình ảnh và nhắn tin thời gian thực qua API, hệ thống cần giải quyết đồng thời 3 nhóm bài toán an toàn dưới đây. Trong giai đoạn tiến độ hiện tại, nhóm tập trung thiết kế và triển khai 9 phần cơ chế an toàn tương ứng.",
    clusters: [
      {
        num: "Bài toán 1",
        title: "Danh tính, Phiên làm việc &\nToàn vẹn yêu cầu API",
        tone: "accent1",
        items: [
          "Hạn chế rủi ro chiếm đoạt tài khoản khi mật khẩu hoặc mã phiên đăng nhập bị lộ.",
          "Đảm bảo chỉ tài khoản đã xác thực danh tính mới được phép tạo nội dung và nhắn tin.",
          "Kiểm chứng mỗi yêu cầu gửi lên máy chủ không bị chỉnh sửa dữ liệu hay phát lại ngoài ý muốn.",
        ],
      },
      {
        num: "Bài toán 2",
        title: "An toàn Nội dung (UGC) &\nQuyền riêng tư hình ảnh",
        tone: "accent2",
        items: [
          "Ngăn liên kết độc hại hoặc chuyển hướng giả mạo trong bài viết ảnh hưởng tới người đọc.",
          "Kiểm soát nội dung vi phạm chính sách và nguy cơ rò rỉ dữ liệu nhạy cảm trước khi xuất bản.",
          "Loại bỏ siêu dữ liệu nhạy cảm (vị trí GPS, thông tin thiết bị) từ ảnh chụp người dùng tải lên.",
        ],
      },
      {
        num: "Bài toán 3",
        title: "Kiểm soát Spam, Tài khoản ảo &\nỔn định tài nguyên hệ thống",
        tone: "accent4",
        items: [
          "Hạn chế hành vi tạo hoặc chuyển đổi nhiều tài khoản ảo trên cùng một thiết bị để spam lặp lại.",
          "Điều tiết lưu lượng khi truy cập tăng đột biến mà vẫn giữ trải nghiệm bình thường cho người dùng hợp lệ.",
        ],
      },
    ],
    notes:
      "[0:45] Ở Phần I, chúng ta xác định các bài toán an toàn cần giải quyết cho một mạng xã hội di động có nội dung người dùng tự tạo (UGC) và giao tiếp API thời gian thực. Kết nối HTTPS và mật khẩu đơn thuần là chưa đủ; hệ thống cần giải quyết 3 bài toán cốt lõi: (1) bảo vệ danh tính, phiên làm việc và tính toàn vẹn của mỗi request API; (2) kiểm soát an toàn liên kết, nội dung đăng tải và quyền riêng tư hình ảnh; (3) hạn chế spam từ tài khoản ảo theo thiết bị và điều tiết tải hệ thống. Báo cáo tiến độ lần này trình bày phần cơ chế an toàn tương ứng đã được thiết kế và triển khai.",
  },

  // =========================================================================
  // PHẦN II: CƠ SỞ LÝ THUYẾT CỦA TỪNG PHÂN HỆ (Slides 4 - 9)
  // =========================================================================
  div2: {
    roman: "II",
    partLabel: "Phần II",
    title: "Cơ sở Lý thuyết\ncủa từng Phân hệ",
    subtitle: "Khái niệm bản chất, cơ chế hoạt động cốt lõi và nguyên tắc an toàn của từng nhóm kỹ thuật.",
    image: "art_div2.png",
    items: [
      "II.1   Xác thực 2 yếu tố (TOTP RFC 6238) & Refresh Token Rotation",
      "II.2   Ký số Request (HMAC-SHA256 RFC 2104) & Cơ chế Anti-Replay",
      "II.3   Bảo vệ Deep Link UGC & Xác thực Email Gate",
      "II.4   Kiểm duyệt Tự động Đa tầng & Xóa Metadata Ảnh (EXIF)",
      "II.5   Device ID Ban, Token Bucket Lua & Adaptive CAPTCHA",
    ],
    notes:
      "[0:05] Chuyển sang Phần II: Cơ sở lý thuyết nền tảng — trình bày bản chất hoạt động, nguy cơ liên quan và nguyên tắc an toàn của từng nhóm kỹ thuật.",
  },

  // SLIDE 5: Lý thuyết 1/5 - 2FA & Token Rotation
  theory1: {
    running: "Phần II  —  Cơ sở lý thuyết",
    title: "Xác thực hai yếu tố và xoay vòng phiên",
    leftTitle: "01  Xác thực hai yếu tố (TOTP RFC 6238 & Recovery)",
    leftStat1: { val: "30s", label: "Chu kỳ bước thời gian theo UTC\n(cửa sổ sai lệch đồng hồ ±1 bước)" },
    leftStat2: { val: "160-bit", label: "Khóa bí mật dùng chung CSPRNG\n(cùng bộ mã khôi phục dùng 1 lần)" },
    leftFormula: "T = floor((UTC − T0)/30) | HMAC-SHA1(K, T) | 31-bit mod 10⁶",
    leftItems: [
      "Bản chất: TOTP (RFC 6238) cho phép hai phía sinh mã 6 số khớp nhau hoàn toàn ngoại tuyến nhờ tính toán tất định trên cùng khóa bí mật và mốc thời gian UTC.",
      "Cơ chế: tính băm lồng HMAC-SHA1 theo chỉ số bước T, rút gọn động (Dynamic Truncation) thành số 31-bit rồi chia lấy dư 10⁶.",
      "Nguyên tắc an toàn: từ chối mã đã dùng (T ≤ T_last) để chống phát lại; tách lưu khóa TOTP (mã hóa 2 chiều để tính lại) với mã khôi phục (băm 1 chiều, dùng 1 lần).",
    ],
    rightTitle: "02  Access Token ngắn hạn & Refresh Token Rotation",
    rightStat1: { val: "Ngắn hạn", label: "Access Token thu hẹp cửa sổ\nrủi ro nếu bị lộ trên đường truyền" },
    rightStat2: { val: "Xoay vòng", label: "Refresh Token dùng 1 lần\ngắn theo chuỗi Token Family" },
    rightFormula: "Reuse Detection: used_at != null  =>  Thu hồi cả Token Family",
    rightItems: [
      "Bản chất: tách phiên làm việc thành Access Token ngắn hạn (gọi API) và Refresh Token dài hạn (chỉ dùng xin cấp lại phiên mà không phải đăng nhập lại).",
      "Cơ chế xoay vòng: mỗi lần làm mới sẽ vô hiệu hóa Refresh Token cũ và phát hành cặp token mới thuộc cùng một chuỗi định danh (Token Family).",
      "Nguyên tắc an toàn: nếu token đã tiêu thụ bị gửi lại (Reuse Detection), thu hồi cả chuỗi phiên; đồng bộ hóa các yêu cầu hết hạn đồng thời để tránh xung đột.",
    ],
    notes:
      "[0:35] Cơ sở lý thuyết nhóm Xác thực & Phiên. Thứ nhất, TOTP theo chuẩn RFC 6238 sinh mã 6 chữ số khớp nhau hoàn toàn ngoại tuyến nhờ tính toán tất định trên khóa bí mật 160-bit và chu kỳ 30 giây, kèm nguyên tắc từ chối mã đã dùng (T <= T_last) và tách mô hình lưu trữ với mã khôi phục. Thứ hai, Access/Refresh Token Rotation thu hẹp cửa sổ rủi ro bằng token ngắn hạn, xoay vòng Refresh Token theo Token Family và dùng Reuse Detection để thu hồi toàn bộ chuỗi nếu phát hiện token cũ bị gửi lại.",
  },

  // SLIDE 6: Lý thuyết 2/5 - HMAC-SHA256 & Anti-Replay
  theory2: {
    running: "Phần II  —  Cơ sở lý thuyết",
    title: "Ký số Request (HMAC-SHA256) và chống phát lại",
    formulaBanner: "Signature = HMAC-SHA256(K_scope, CanonicalString)   |   RFC 2104: SHA256((K' ⊕ opad) || SHA256((K' ⊕ ipad) || M))",
    leftTitle: "Mô hình khóa phân tách hai phạm vi (Dual-Scope Key)",
    scopeRows: [
      ["Tiêu chí", "Phạm vi ứng dụng (Tiền đăng nhập)", "Phạm vi phiên (Đã xác thực)"],
      ["Phạm vi áp dụng", "Các yêu cầu công khai & bước đăng nhập", "Mọi yêu cầu nghiệp vụ sau đăng nhập"],
      ["Nguồn gốc khóa", "Khóa bí mật cấu hình ở mức ứng dụng", "Khóa 256-bit ngẫu nhiên cấp riêng cho phiên"],
      ["Nguyên tắc lưu trữ", "Cô lập trong cấu hình ứng dụng", "Mã hóa hai chiều ở server & kho khóa thiết bị"],
      ["Chống hạ cấp", "Từ chối nếu yêu cầu có phiên xác thực", "Bắt buộc dùng khóa phiên riêng (Anti-Downgrade)"],
    ],
    rightTitle: "Bản chất MAC tầng ứng dụng, Canonical String & Anti-Replay",
    rightItems: [
      "Bản chất: HTTPS/TLS bảo vệ đường truyền nhưng không ngăn sửa đổi dữ liệu qua proxy hay phát lại gói tin; HMAC bổ sung lớp xác thực toàn vẹn cho từng thông điệp tầng ứng dụng.",
      "Cấu trúc băm lồng (RFC 2104): đệm khóa với ipad/opad trong hai vòng SHA-256 nhằm chống tấn công mở rộng độ dài (Length Extension).",
      "Chuẩn hóa thông điệp (Canonical String): ghép cố định phương thức, đường dẫn, tham số RFC 3986, thời gian, Nonce và mã băm nội dung để tránh nhập nhằng ranh giới.",
      "Nguyên tắc chống phát lại: giới hạn cửa sổ lệch thời gian đối xứng, tiêu thụ Nonce duy nhất một lần và chỉ ghi nhận Nonce sau khi chữ ký hợp lệ qua so sánh hằng thời gian.",
    ],
    notes:
      "[0:35] Về ký số request bằng HMAC-SHA256 (RFC 2104): về bản chất, TLS chỉ bảo vệ trên đường truyền chứ không ngăn được chỉnh sửa payload qua proxy trên thiết bị hay hành vi phát lại gói tin. Vì vậy, lớp MAC tầng ứng dụng dùng khóa phân tách hai phạm vi (ứng dụng và phiên), cấu trúc băm lồng chống mở rộng độ dài, chuẩn hóa chuỗi Canonical String để tránh nhập nhằng ranh giới và kết hợp cửa sổ thời gian cùng Nonce dùng một lần.",
  },

  // SLIDE 7: Lý thuyết 3/5 - Deep Link & Email Verification Gate
  theory3: {
    running: "Phần II  —  Cơ sở lý thuyết",
    title: "Kiểm soát Deep Link UGC và cổng xác thực Email",
    leftTitle: "03  Kiểm soát Deep Link trên bài viết (UGC)",
    leftItems: [
      "Bản chất & phân loại trên Android: gồm Custom URI Scheme (không xác thực chủ sở hữu), Web Link (http/https) và Android App Links (xác thực quyền sở hữu tên miền qua assetlinks.json).",
      "4 nguy cơ điển hình trên UGC: URI Scheme Injection (intent://, file://), Deep Link Hijacking, giả mạo tên miền (userinfo, Punycode xn--) và TOCTOU (link rút gọn đổi đích sau khi đăng).",
      "Nguyên tắc lọc đa tầng: chỉ chấp nhận giao thức https:// theo danh sách cho phép, chặn địa chỉ mạng nội bộ và xác minh lại phía máy chủ thay vì chỉ dựa vào giao diện.",
      "Nguyên tắc cô lập khi mở liên kết: bảo vệ tại thời điểm người đọc nhấn vào đường dẫn bằng trình duyệt cô lập và xác nhận tên miền ngoài để hạn chế rủi ro TOCTOU.",
    ],
    rightTitle: "04  Cổng xác thực Email (Email Verification Gate)",
    rightItems: [
      "Bản chất: cơ chế kiểm soát quyền tương tác, yêu cầu tài khoản chứng minh quyền sở hữu địa chỉ email hợp lệ trước khi được phép đăng bài hoặc nhắn tin.",
      "Nguy cơ giải quyết: hạn chế việc dùng kịch bản tự động tạo hàng loạt tài khoản bằng email giả mạo để phát tán spam hoặc liên kết lừa đảo.",
      "Nguyên tắc Server-Enforced & Least-Privilege: áp đặt kiểm soát tập trung phía máy chủ với mã lỗi nhất quán, đồng thời chỉ hiển thị trạng thái xác thực email cho chính chủ tài khoản.",
      "Nguyên tắc cân bằng trải nghiệm & an toàn di động: thay luồng bấm liên kết web truyền thống bằng xác thực mã OTP 6 số có thời hạn ngắn lưu băm, kèm bộ đếm giới hạn số lần nhập sai để chống dò mã.",
    ],
    notes:
      "[0:35] Tiếp theo là cơ sở lý thuyết về kiểm soát liên kết và xác minh tài khoản. Với Deep Link trên Android, việc hiểu rõ 3 loại liên kết và 4 nguy cơ như Scheme Injection, Hijacking, Phishing/Punycode và TOCTOU dẫn tới nguyên tắc: lọc theo allowlist https:// ở máy chủ kết hợp cô lập trình duyệt lúc người đọc mở link. Với Cổng xác thực Email, nguyên tắc cốt lõi là ép buộc kiểm tra tập trung ở tầng máy chủ (Server-Enforced), tiết lộ thông tin tối thiểu (Least-Privilege) và thay luồng bấm link web bằng xác thực OTP 6 số ngắn hạn kèm giới hạn số lần nhập sai.",
  },

  // SLIDE 8: Lý thuyết 4/5 - Kiểm duyệt tự động & EXIF Stripping
  theory4: {
    running: "Phần II  —  Cơ sở lý thuyết",
    title: "Kiểm duyệt nội dung tự động và xóa metadata ảnh",
    leftTitle: "05  Kiểm duyệt nội dung tự động trước khi đăng",
    leftItems: [
      "Bản chất: đường ống kiểm tra tự động thực thi phía máy chủ trước khi xuất bản bài viết, nhằm ngăn người dùng qua mặt bộ lọc ở phía giao diện.",
      "Lọc HTML & Chống lách từ khóa: giữ thẻ định dạng hợp lệ theo allowlist (hạn chế XSS), kết hợp chuẩn hóa Unicode NFKC, loại ký tự rỗng Zero-Width và ký tự đồng hình Homoglyph.",
      "Phát hiện rò rỉ dữ liệu nhạy cảm (PII/DLP): nhận diện và ngăn phát tán thông tin cá nhân/tài chính dựa trên ngữ cảnh, thuật toán kiểm tra số thẻ (Luhn) và mẫu khóa truy cập.",
      "Phân loại AI & Nguyên tắc Fail-safe: chia vùng quyết định theo độ tin cậy từ mô hình phân loại server-to-server; khi dịch vụ AI quá hạn hoặc lỗi, chuyển bài về hàng chờ duyệt thủ công.",
    ],
    rightTitle: "06  Xóa siêu dữ liệu ảnh (EXIF Data Stripping)",
    exifRows: [
      ["Tiêu chí", "Xóa theo từng thẻ", "Decode → Rotate → Re-encode"],
      ["Phạm vi xử lý", "Dễ sót MakerNote, XMP, Thumbnail", "Loại bỏ các khối siêu dữ liệu & ghi chú"],
      ["Hướng hiển thị", "Phụ thuộc thẻ Orientation", "Xoay trực tiếp điểm ảnh trước khi nén lại"],
    ],
    rightItems: [
      "Bản chất rủi ro từ ảnh gốc smartphone: ảnh chụp chứa tọa độ GPS, thông tin thiết bị và ảnh thu nhỏ nhúng (nguy cơ lộ riêng tư), ngoài ra còn có rủi ro giả mạo định dạng tệp và bom giải nén gây tràn bộ nhớ.",
      "Nguyên tắc tối thiểu hóa dữ liệu hai phía: loại bỏ siêu dữ liệu trước khi ảnh rời thiết bị và xác minh lại chữ ký tệp thực (Magic Bytes) cùng giới hạn kích thước tại máy chủ.",
    ],
    notes:
      "[0:35] Với kiểm duyệt tự động trước khi đăng, lý thuyết cốt lõi là thực thi phía máy chủ qua chuỗi bước nối tiếp: làm sạch HTML theo allowlist, chuẩn hóa NFKC/Homoglyph chống lách từ khóa, quét PII/Luhn và phân loại AI có cơ chế Fail-safe chuyển duyệt thủ công khi quá hạn. Với xóa siêu dữ liệu ảnh, cách tiếp cận Decode -> Rotate -> Re-encode giúp loại bỏ đồng loạt các khối EXIF/GPS/MakerNote và giảm thiểu rủi ro bom giải nén.",
  },

  // SLIDE 9: Lý thuyết 5/5 - Device Ban, Token Bucket & Adaptive CAPTCHA
  theory5: {
    running: "Phần II  —  Cơ sở lý thuyết",
    title: "Khóa thiết bị spam, Token Bucket và CAPTCHA thích ứng",
    leftTitle: "07  Khóa định danh thiết bị (Device ID Ban)",
    leftItems: [
      "Bản chất: gán và quản lý định danh ở tầng thiết bị để có thể chặn quyền truy cập của cả thiết bị vi phạm, thay vì chỉ khóa từng tài khoản riêng lẻ.",
      "Nguy cơ giải quyết: hạn chế tình trạng tạo tài khoản mới liên tục trên cùng một máy (Account Hopping / Sybil Attack) và tình trạng phiên cũ vẫn hoạt động sau khi bị khóa.",
      "Nguyên tắc định danh an toàn: kết hợp đặc trưng thiết bị ổn định qua hàm băm một chiều (không gửi thông số phần cứng thô) và bảo vệ định danh trong vùng lưu trữ an toàn.",
      "Nguyên tắc chặn tại cửa ngõ & thu hồi liên đới: kiểm tra trạng thái thiết bị ngay đầu chuỗi xử lý (trước bước xác thực phiên) và thu hồi toàn bộ token đang gắn với thiết bị đó.",
    ],
    rightTitle: "08  Token Bucket & CAPTCHA vô hình thích ứng",
    formula: "T_hiện_tại = min(C, T_cũ + Δt × r)  |  T < 1 => Từ chối + Retry-After",
    rightItems: [
      "Bản chất Token Bucket: mỗi thực thể có một bể sức chứa C và tốc độ nạp r token/giây; yêu cầu chỉ đi qua khi đủ token. Cần thực thi nguyên tử (Atomic) để tránh tranh chấp khi nhiều yêu cầu đến cùng lúc.",
      "Nguyên tắc kiểm tra kép (Dual-Key): áp dụng đồng thời hai bể giới hạn theo cả địa chỉ IP và tài khoản để hạn chế việc đổi proxy hoặc dùng nhiều tài khoản từ một nguồn.",
      "Nguyên tắc CAPTCHA thích ứng & leo thang: không làm phiền người dùng bình thường; chỉ kích hoạt thử thách vô hình khi phát hiện tần suất bất thường và tăng mức hạn chế nếu vi phạm lặp lại.",
    ],
    notes:
      "[0:35] Cuối Phần II là cơ sở lý thuyết kiểm soát thiết bị và điều tiết tải. Device ID Ban khắc phục hạn chế của việc chỉ khóa tài khoản đơn lẻ (Account Hopping) bằng cách băm một chiều định danh thiết bị, chặn tại cửa ngõ trước bước xác thực phiên và thu hồi các token liên đới. Song song, thuật toán Token Bucket vận hành nguyên tử kết hợp kiểm tra kép IP/tài khoản và chỉ kích hoạt CAPTCHA vô hình theo cơ chế thích ứng khi có bất thường.",
  },

  // =========================================================================
  // PHẦN III: PHÂN TÍCH THIẾT KẾ & TRIỂN KHAI (Slides 10 - 19)
  // =========================================================================
  div3: {
    roman: "III",
    partLabel: "Phần III",
    title: "Phân tích Thiết kế &\nTriển khai trên SocialApp",
    subtitle: "Các phần cơ chế an toàn đã thiết kế và tích hợp trên appAndroidDetectOoc & Laravel Backend, kèm bảng thông số và 11 sơ đồ luồng.",
    image: "art_div3.png",
    items: [
      "Nhóm A — 2FA (Hình 1.3 & Bảng 1.1), HMAC-SHA256 (Hình 2.3), Token Rotation, Email Gate",
      "Nhóm B — Deep Link 3 lớp, Kiểm duyệt 4 tầng (Activity & State), EXIF Stripping 2 lớp",
      "Nhóm C — Device ID Ban, Rate Limiting Dual-Key (Bảng ngưỡng) & Adaptive CAPTCHA",
    ],
    notes:
      "[0:05] Chuyển sang Phần III: Phân tích thiết kế và triển khai các cơ chế an toàn trên mã nguồn SocialApp, kèm theo các bảng cấu trúc và 11 sơ đồ luồng từ tài liệu kỹ thuật.",
  },

  // SLIDE 11 (impl1): 2FA
  impl1: {
    running: "Phần III  —  Phân tích thiết kế và triển khai",
    title: "Triển khai 2FA: luồng đăng nhập hai bước và kho Redis",
    diagram: "f1_2fa_login_seq.png",
    diagramCaption: "Hình 1.3 — Luồng đăng nhập 2 bước, tự động rehash Argon2id và dự phòng Recovery Code.",
    tableTitle: "Bảng 1.1 — Cấu trúc Key-Value trên Redis (TwoFactorChallengeStore)",
    redisRows: [
      ["Key Pattern", "Cấu trúc giá trị", "TTL", "Mục đích & Đảm bảo an toàn"],
      [
        "2fa:challenge:\n{token_hash}",
        "JSON { user_id, provider, attempts, ip, user_epoch, issued_at, expires_at }",
        "300s",
        "Chỉ lưu SHA-256 của token; giữ nguyên expires_at; xóa khi dùng hoặc sai 5 lần (429).",
      ],
      [
        "2fa:challenge:lock:\n{token_hash}",
        "Redis distributed lock (owner, timeout 10s, wait 5s)",
        "10s",
        "Tuần tự hóa các request 2fa-verify song song, tránh race condition đếm attempts.",
      ],
      [
        "2fa:user_epoch:\n{user_id}",
        "Số nguyên epoch (mặc định 0 nếu chưa thu hồi)",
        "360s",
        "Thu hồi các challenge còn hạn của user trong O(1) mà không cần quét KEYS *.",
      ],
      [
        "2fa:user_epoch:lock:\n{user_id}",
        "Redis distributed lock (timeout 10s, wait 5s)",
        "10s",
        "Tuần tự hóa đọc/tăng user_epoch giữa create() và revokeForUser() trong cùng 1 giây.",
      ],
    ],
    noteTitle: "Luồng Setup → Confirm (Hình 1.2) và Khôi phục mật khẩu (Hình 1.4)",
    noteItems: [
      "Setup → Confirm: POST /api/2fa/setup kiểm tra current_password, Android render QR bằng ZXing; chỉ set two_factor_confirmed_at và cấp 8 Recovery Codes sau OTP đầu tiên.",
      "Quên mật khẩu: /api/forgot-password trả 200 OK trung tính (hạn chế Account Enumeration), reset token TTL 60p; đổi sang Argon2id xong thu hồi toàn bộ Sanctum token cũ.",
    ],
    notes:
      "[0:33] Slide 11 trình bày Hình 1.3 (luồng đăng nhập 2 bước, rehash Argon2id, khóa FOR UPDATE và dự phòng Recovery Code) cùng Bảng 1.1 cấu trúc 4 key Redis trong TwoFactorChallengeStore giúp tuần tự hóa xác thực và thu hồi challenge O(1) qua user_epoch.",
  },

  // SLIDE 12 (impl2): HMAC-SHA256
  impl2: {
    running: "Phần III  —  Phân tích thiết kế và triển khai",
    title: "Triển khai ký số request HMAC-SHA256 và Clock Sync",
    diagram: "f1_hmac_flow_seq.png",
    diagramCaption: "Hình 2.3 — Luồng ký & xác minh request đầu-cuối kèm tự đồng bộ lệch giờ.",
    sec1Title: "Cây quyết định VerifyHmacSignature (Hình 2.4)",
    sec1Items: [
      "Kiểm tra cấu hình HMAC_ENFORCEMENT (off / optional / enforce), đủ 6 header X-* và Version = v1.",
      "Kiểm tra |now_utc − X-Timestamp| ≤ 300s; nếu quá hạn trả 403 HMAC_TIMESTAMP_EXPIRED kèm server_time.",
      "Bearer token hợp lệ bắt buộc mode = session (Anti-Downgrade); tra cứu signing_key_encrypted từ DB.",
      "Tái tạo Canonical String → kiểm tra hash_equals() trước khi gọi Cache::add(hmac_nonce:scope:nonce, 1, 360s).",
    ],
    sec2Title: "Tích hợp CSDL (Hình 2.1) và Android Client",
    sec2Items: [
      "Bảng personal_access_tokens: thêm cột signing_key_encrypted (Crypt::encryptString) cấp cùng token khi login hoặc 2fa-verify.",
      "Android (HmacSigningInterceptor & HmacClockSync): bảo vệ signing_key bằng AES-256-GCM; khi nhận 403 lệch giờ tự cập nhật clockOffset và ký lại đúng 1 lần.",
    ],
    notes:
      "[0:33] Slide 12 trình bày Hình 2.3 luồng ký và xác minh giữa OkHttp HmacSigningInterceptor và Laravel VerifyHmacSignature. Cây quyết định bên phải luôn xác minh chữ ký qua hash_equals trước khi ghi Nonce TTL 360s vào Cache, đồng thời tách mã 403 khỏi 401 để HmacClockSync hiệu chỉnh đồng hồ và thử lại 1 lần.",
  },

  // SLIDE 13 (impl3): Deep Link 3 lớp
  impl3: {
    running: "Phần III  —  Phân tích thiết kế và triển khai",
    title: "Triển khai kiểm tra và bảo vệ Deep Link (3 lớp)",
    diagram: "f2_deeplink_seq.png",
    diagramCaption: "Sơ đồ tuần tự — Pha 1 kiểm tra trước khi đăng và Pha 2 bảo vệ Runtime chống TOCTOU.",
    blocks: [
      {
        title: "Lớp 1: Client Pre-check (DeepLinkSecurityValidator)",
        items: [
          "Quét thẻ <a href> (editor.html / HtmlBlockAstParser) và URL văn bản thuần tại ComposeActivity trước handleSubmitPost().",
          "Chỉ cho phép https://; chặn custom scheme, userinfo, IP nội bộ RFC1918; cảnh báo Punycode và tên miền rút gọn.",
        ],
      },
      {
        title: "Lớp 2: Backend Enforcement (POST / PUT api/posts)",
        items: [
          "Phân tích DOM HTML, kiểm tra lại allowlist https:// phía máy chủ.",
          "Giải mã tối đa 3 bước redirect với link rút gọn (chặn SSRF) và đối chiếu Safe Browsing; trả HTTP 422 chuẩn ApiErrorParser.",
        ],
      },
      {
        title: "Lớp 3: Client Runtime Guard (PostDetailActivity)",
        items: [
          "Sửa openCustomTab() chỉ mở https:// bằng Chrome Custom Tabs kèm hộp thoại xác nhận tên miền ngoài.",
          "Loại bỏ nhánh fallback Intent.ACTION_VIEW và khóa điều hướng shouldOverrideUrlLoading() trong EditorWebViewPool.",
        ],
      },
    ],
    notes:
      "[0:33] Slide 13 trình bày sơ đồ tuần tự 2 pha bảo vệ Deep Link. Pha 1 kiểm tra ở ComposeActivity qua DeepLinkSecurityValidator và xác thực lại DOM, tối đa 3 bước redirect chống SSRF phía Backend. Pha 2 bảo vệ lúc người đọc mở link bằng Chrome Custom Tabs kèm xác nhận tên miền và bỏ fallback Intent.ACTION_VIEW.",
  },

  // SLIDE 14 (impl4): Kiểm duyệt đa tầng
  impl4: {
    running: "Phần III  —  Phân tích thiết kế và triển khai",
    title: "Triển khai kiểm duyệt tự động bài viết đa tầng",
    diagLeft: "f2_moderation_activity.png",
    diagLeftCaption: "Sơ đồ hoạt động — Đường ống kiểm duyệt 4 tầng và các ngưỡng xử lý.",
    diagTopRight: "f2_moderation_state.png",
    diagTopRightCaption: "Sơ đồ trạng thái — Vòng đời DRAFT → VALIDATING → PUBLISHED / PENDING_REVIEW / REJECTED.",
    implTitle: "Điểm tích hợp trên Android (appAndroidDetectOoc) & Backend (socialappbe → hf.space)",
    implItems: [
      "ComposeActivity: mã hóa prefillBody bằng TextUtils.htmlEncode(); khóa nút gửi khi đang kiểm tra; xử lý 422 (giữ bản nháp) và 202 (chờ duyệt thủ công).",
      "Backend (POST/PUT api/posts): chạy Tầng 0–2 (HTML Sanitize, NFKC/Zero-Width/Homoglyph, PII/Luhn) → gọi Server-to-Server POST /api/v1/moderate (timeout 5s) và ghi Audit Log.",
    ],
    notes:
      "[0:33] Slide 14 ghép 2 sơ đồ gốc của phân hệ kiểm duyệt: bên trái là sơ đồ hoạt động đi từ làm sạch HTML, chuẩn hóa chống lách, kiểm tra PII/Luhn đến gọi dịch vụ AI với 3 ngưỡng quyết định và nhánh Fail-safe; bên phải là sơ đồ trạng thái vòng đời bài viết cùng điểm tích hợp trên ComposeActivity và socialappbe.",
  },

  // SLIDE 15 (impl5): EXIF 2 lớp
  impl5: {
    running: "Phần III  —  Phân tích thiết kế và triển khai",
    title: "Triển khai xóa Metadata ảnh hai lớp (EXIF Stripping)",
    diagram: "f2_exif_seq.png",
    diagramCaption: "Sơ đồ tuần tự — Quy trình làm sạch ảnh 2 lớp (Android ImageSanitizer + Backend Sharp/Imagick).",
    sec1Title: "Lớp 1: Android Client — ImageSanitizer (ComposeActivity & SettingsActivity)",
    sec1Items: [
      "Thay đoạn copy nguyên byte trong processPickedImage() bằng ImageSanitizer.sanitize() cho cả ảnh bài viết, avatar và cover-photo.",
      "Kiểm tra MIME (JPEG/PNG/WebP) & dung lượng ≤ 15MB; decode inJustDecodeBounds chặn ảnh > 50MP để phòng Decompression Bomb.",
      "Đọc ExifInterface.TAG_ORIENTATION (androidx.exifinterface:1.3.7), xoay Matrix, nén JPEG/WebP 88 và xóa tệp tạm trong getCacheDir().",
    ],
    sec2Title: "Lớp 2: Backend Server — Middleware & Xử lý ảnh (socialappbe)",
    sec2Items: [
      "Kiểm tra Magic Bytes (FF D8 FF, 89 50 4E 47, RIFF...WEBP) và siết ngưỡng ≤ 5MB, ≤ 25MP trên cả 3 endpoint image-upload, avatar, cover-photo.",
      "Xoay hướng và loại bỏ siêu dữ liệu bằng Sharp (.rotate()) hoặc Imagick (autoOrient + stripImage), lưu trên Storage/CDN với tên UUID.",
    ],
    notes:
      "[0:33] Slide 15 trình bày sơ đồ tuần tự xóa Metadata ảnh 2 lớp. Phía Android, ImageSanitizer kiểm tra MIME, giới hạn <=15MB và <=50MP, xoay pixel theo TAG_ORIENTATION rồi nén lại và dọn tệp tạm. Phía Backend kiểm tra lại Magic Bytes, giới hạn <=5MB và <=25MP, re-encode qua Sharp/Imagick và lưu bằng tên UUID.",
  },

  // SLIDE 16 (impl6): Access Token & Refresh Token Rotation
  impl6: {
    running: "Phần III  —  Phân tích thiết kế và triển khai",
    title: "Triển khai Access Token ngắn hạn và Refresh Token Rotation",
    diagram: "f3_token_rotation_seq.png",
    diagramCaption: "Sơ đồ tuần tự — Làm mới Access Token, khóa synchronized(refreshLock) và phát hiện Reuse.",
    beTitle: "Backend (SocialApp) — Sanctum 15p, RefreshToken & TokenService",
    beItems: [
      "config/sanctum.php: đặt expiration = 15 phút (ENV), refresh_expiration_days = 14.",
      "Bảng refresh_tokens: lưu family_id (UUID), token_hash (SHA-256), device_id, used_at, revoked_at, replaced_by_id.",
      "TokenService::rotateRefreshToken(): dùng DB::transaction + lockForUpdate(); nếu phát hiện used_at != null, thoát transaction trước khi ném HttpException(401) để giữ lệnh revokeFamily().",
      "Mở route POST /api/auth/refresh (throttle:10,1) và thu hồi family_id khi logout.",
    ],
    andTitle: "Android (appAndroidDetectOoc) — TokenAuthenticator & SessionManager",
    andText:
      "Gỡ bỏ lệnh logout cứng tại AuthInterceptor khi gặp 401; chuyển sang TokenAuthenticator dùng synchronized(refreshLock) và OkHttpClient riêng gọi /api/auth/refresh; SessionManager lưu cặp access_token + refresh_token mã hóa qua KeystoreHelper AES-GCM.",
    notes:
      "[0:33] Slide 16 trình bày sơ đồ tuần tự làm mới Access Token ngắn hạn (15 phút) và phát hiện dùng lại Refresh Token. Android đồng bộ các request 401 song song qua synchronized(refreshLock) trong TokenAuthenticator, còn Backend dùng lockForUpdate() và thoát DB::transaction trước khi ném HttpException(401) để không rollback lệnh revokeFamily().",
  },

  // SLIDE 17 (impl7): Email Verification Gate
  impl7: {
    running: "Phần III  —  Phân tích thiết kế và triển khai",
    title: "Triển khai cổng xác thực Email trước đăng bài & nhắn tin",
    diagram: "f3_email_gate_seq.png",
    diagramCaption: "Sơ đồ tuần tự — Chặn thao tác khi chưa xác thực Email và luồng xác thực OTP 6 số.",
    beTitle: "Backend (SocialApp) — EnsureEmailIsVerified & EmailOtpService",
    beItems: [
      "EnsureEmailIsVerified: trả chuẩn HTTP 403 { code: 'EMAIL_NOT_VERIFIED' }; xóa đoạn kiểm tra trả nhầm HTTP 200 ở PostController::store() và đồng bộ ChatController.",
      "Bọc middleware 'verified' cho routes/api.php (/posts, /image-upload) và toàn bộ routes/realtime.php (/sendmessage, /conversations...).",
      "UserResource chỉ lộ email_verified cho chính chủ; bổ sung POST /api/email/otp/send & /verify lưu băm Hash::make(otp) trên Redis (TTL 240s / 4 phút, tối đa 5 lần nhập sai).",
    ],
    andTitle: "Android (appAndroidDetectOoc) — OTP Dialog, Banner & Chặn tạo bài",
    andItems: [
      "AuthRepository & AuthViewModel: chuyển sendEmailVerification() sang /api/email/otp/send, bổ sung verifyEmailOtp(otp) và cập nhật ngay SessionManager.updateUser().",
      "EmailVerificationBannerView & HomeActivity (fabCreatePost): khôi phục setupObserver() hiển thị banner khi !isEmailVerified(); chặn mở ComposeActivity và cho phép gửi/nhập mã OTP 6 số ngay trong app.",
    ],
    notes:
      "[0:33] Slide 17 trình bày sơ đồ tuần tự cổng xác thực Email đã cập nhật. Cả lớp giao diện Android (HomeActivity, EmailVerificationBannerView, AuthRepository/AuthViewModel) lẫn lớp định tuyến Laravel (middleware verified trên api.php và realtime.php) đều kiểm tra và trả chuẩn 403 EMAIL_NOT_VERIFIED, kết hợp luồng xác thực OTP 6 số lưu băm trên Redis với TTL 240 giây (4 phút) và giới hạn tối đa 5 lần nhập sai.",
  },

  // SLIDE 18 (impl8): Device ID Ban
  impl8: {
    running: "Phần III  —  Phân tích thiết kế và triển khai",
    title: "Triển khai khóa thiết bị spam theo mã Device ID",
    diagram: "f3_device_ban_seq.png",
    diagramCaption: "Sơ đồ tuần tự — Quản trị viên khóa thiết bị, cập nhật Redis Cache và CheckBannedDevice chặn ở cửa ngõ.",
    andTitle: "Android (appAndroidDetectOoc) — DeviceIdProvider & AuthInterceptor",
    andItems: [
      "DeviceIdProvider: kết hợp ANDROID_ID cùng thông số phần cứng (BOARD, BRAND, MODEL, DEVICE), băm một chiều SHA-256 (64-hex) và lưu trong AndroidKeyStore.",
      "AuthInterceptor tự đính kèm header X-Device-Id và X-Device-Name; khi nhận HTTP 403 DEVICE_BANNED tự động gọi handleGlobalUnauthorized().",
      "ErrorResponse / AppError / ApiErrorParser: bổ sung ErrorType.DEVICE_BANNED và trường bannedUntil để hiển thị thời hạn khóa.",
    ],
    beTitle: "Backend (SocialApp) — CheckBannedDevice & DeviceBanService",
    beItems: [
      "Tạo bảng user_devices (lưu vết qua TokenService::issueTokenPair) và banned_devices (admin_manual / auto_spam).",
      "CheckBannedDevice gắn ở đầu nhóm middleware 'api' (trước auth:sanctum), tra cứu Redis key banned_device:{device_id} (<1ms).",
      "DeviceBanService::banDevice(): ghi DB + Redis Cache + thu hồi các RefreshToken & AccessToken gắn device_id; bổ sung 3 API Admin /api/admin/devices/*.",
    ],
    notes:
      "[0:33] Slide 18 trình bày sơ đồ tuần tự khóa thiết bị spam. Khi thiết bị bị khóa qua DeviceBanService, hệ thống ghi vào bảng banned_devices, thu hồi các token đang gắn với device_id và lưu cờ trên Redis. Mọi request tiếp theo kể cả /api/register từ thiết bị đó đều bị CheckBannedDevice từ chối với mã 403 DEVICE_BANNED.",
  },

  // SLIDE 19 (impl9): Rate Limiting & Adaptive CAPTCHA
  impl9: {
    running: "Phần III  —  Phân tích thiết kế và triển khai",
    title: "Triển khai Rate Limiting (Lua) và Adaptive CAPTCHA",
    seqDiagram: "f3_captcha_seq.png",
    seqCaption: "Sơ đồ tuần tự — Kích hoạt và giải CAPTCHA vô hình trên Mobile qua Turnstile Bridge.",
    actDiagram: "f3_dos_activity.png",
    actCaption: "Activity: Đường ống 4 chặng",
    rateTitle: "Bảng ngưỡng giới hạn tốc độ Dual-Key (IP VÀ User ID)",
    rateRows: [
      ["Hành động / Endpoint", "User ID", "IP"],
      ["Đăng bài (POST /api/posts)", "5 bài / phút", "10 bài / phút"],
      ["Bình luận (POST /api/comments)", "20 cmt / phút", "40 cmt / phút"],
      ["Nhắn tin (POST /realtime/sendmessage)", "30 tin / phút", "60 tin / phút"],
      ["Đăng nhập / Đăng ký (/login, /register)", "—", "5 lần / phút"],
    ],
    implTitle: "Các thành phần triển khai (Backend & Android)",
    implItems: [
      "RedisTokenBucketLimiter: chạy Lua script nguyên tử (EVAL) kiểm tra kép tb:{action}:ip và user; trả 429 + Retry-After.",
      "AnomalyDetectorService: burst / ≥2 lần 429 → bật cờ captcha_required (428); ≥10 lần 429 hoặc sai ≥5 lần → Auto-Ban 24h.",
      "VerifyAdaptiveCaptcha & InvisibleCaptchaBottomSheet: mở WebView tải /captcha/turnstile-mobile, nhận token qua @JavascriptInterface.",
    ],
    notes:
      "[0:33] Slide 19 tổng hợp cơ chế điều tiết tải và chặn bot: sơ đồ tuần tự giải Cloudflare Turnstile vô hình qua BottomSheet WebView khi server trả 428 CAPTCHA_REQUIRED, bảng ngưỡng giới hạn kép theo cả IP và User ID, cùng sơ đồ hoạt động 4 chặng kết nối CheckBannedDevice -> VerifyAdaptiveCaptcha -> TokenBucketThrottle -> AnomalyDetector.",
  },

  // =========================================================================
  // PHẦN IV: TỔNG KẾT TIẾN ĐỘ & THẢO LUẬN (Slides 20 - 22)
  // =========================================================================
  div4: {
    roman: "IV",
    partLabel: "Phần IV",
    title: "Tổng kết Tiến độ &\nHướng tiếp theo",
    subtitle: "Hệ thống hóa các phần cơ chế an toàn đã phân tích, thiết kế và các đầu việc tiếp theo của dự án.",
    image: "art_div4.png",
    items: [
      "IV.1   Bảng tổng hợp 9 cơ chế an toàn đã triển khai (Rủi ro mục tiêu, Thông số, Tầng tích hợp)",
      "IV.2   Đánh giá hiện trạng tiến độ & Kế hoạch kiểm thử giai đoạn tiếp theo",
    ],
    notes:
      "[0:05] Chuyển sang Phần IV: Tổng kết tiến độ hiện tại của dự án và trao đổi, nhận góp ý từ giảng viên và hội đồng.",
  },

  matrix: {
    running: "Phần IV  —  Tổng kết tiến độ",
    title: "Bảng tổng hợp các phần cơ chế an toàn đã triển khai",
    tableRows: [
      ["#", "Cơ chế an toàn", "Rủi ro mục tiêu", "Thông số / Cách xử lý chính", "Tầng tích hợp"],
      ["1", "2FA TOTP & Recovery", "Lộ mật khẩu, replay OTP", "160-bit 30s (±1), T_last, 8 mã 60-bit, Redis TTL 300s / Lock 10s / Epoch O(1)", "ZXing, Laravel, Redis"],
      ["2", "Short-lived & Token Rotation", "Token vô thời hạn, race 401", "Access 15p, Refresh 14d, family_id, Reuse Detection, lockForUpdate + synchronized", "TokenAuthenticator, TokenService"],
      ["3", "HMAC-SHA256 Signing", "Sửa payload proxy, replay", "Dual-Scope (app/session AES-GCM), ±300s, Nonce 360s sau hash_equals, ClockSync", "OkHttp, VerifyHmacSignature"],
      ["4", "Email Verification Gate", "Spam tài khoản giả, lỗi 200", "Middleware verified (403 EMAIL_NOT_VERIFIED), OTP 6 số Redis 4p (240s, ≤5 lần sai)", "EnsureEmailIsVerified, Android"],
      ["5", "Bảo vệ Deep Link 3 lớp", "Scheme Injection, TOCTOU", "Allowlist https://, chặn userinfo/RFC1918, resolve ≤3 hops, Chrome Custom Tabs", "Validator, Backend, PostDetail"],
      ["6", "Kiểm duyệt tự động 4 tầng", "XSS, NFKC/Homoglyph, PII", "Sanitize HTML, Luhn/CCCD, AI hf.space 5s (<0.50 / 0.50–0.85 Fail-safe / ≥0.85)", "Compose, socialappbe, AI"],
      ["7", "Xóa EXIF ảnh 2 lớp", "Lộ GPS, spoofing, OOM bomb", "Decode→Rotate→Re-encode; Client ≤15MB/50MP; Server Magic Bytes ≤5MB/25MP", "ImageSanitizer, Sharp/Imagick"],
      ["8", "Device ID Ban", "Lập nhiều tài khoản trên 1 máy", "SHA-256 ANDROID_ID+HW (Keystore), Redis <1ms trước auth:sanctum, thu hồi token", "DeviceIdProvider, CheckBannedDevice"],
      ["9", "Token Bucket & CAPTCHA", "Bot flood, DoS, đổi proxy", "Redis Lua Dual-Key (IP & User), ≥2×429→Turnstile 428, ≥10×429→Auto-Ban 24h", "TokenBucketThrottle, BottomSheet"],
    ],
    notes:
      "[0:25] Slide 21 tổng hợp lại 9 phần cơ chế an toàn trong bảng đối chiếu tiến độ: từ xác thực 2FA, xoay vòng token, ký số request, cổng xác thực email, bảo vệ nội dung/ảnh UGC đến khóa thiết bị và giới hạn tốc độ.",
  },

  closing: {
    partLabel: "Phần IV  —  Tổng kết tiến độ & Thảo luận",
    title: "Tổng kết tiến độ &\nKế hoạch giai đoạn tiếp theo",
    columns: [
      {
        num: "01",
        title: "Các phần an toàn đã triển khai",
        items: [
          "Đã hoàn thành phân tích, thiết kế và xác định điểm tích hợp cho 9 phần cơ chế an toàn ở mức thành phần (Xác thực & API, Nội dung UGC/Media, Kiểm soát Spam/DoS) trong tiến độ chung của dự án.",
          "Các sơ đồ luồng, cấu trúc bảng DB/Redis và điểm gắn kết trên mã nguồn Android/Laravel đã được đặc tả cụ thể.",
        ],
      },
      {
        num: "02",
        title: "Các điểm kỹ thuật cần lưu ý",
        items: [
          "Xử lý tranh chấp đồng thời ở các điểm nhạy cảm: 2fa-verify lock, Concurrent 401 Refresh Lock và Redis Lua Token Bucket.",
          "Đặt kiểm tra phía server cho các luồng quan trọng nhằm hạn chế việc qua mặt kiểm soát từ phía client.",
        ],
      },
      {
        num: "03",
        title: "Kế hoạch giai đoạn tiếp theo",
        items: [
          "Hoàn tất kiểm thử tích hợp đầu-cuối (Android ↔ Laravel ↔ Redis ↔ AI Service) và kịch bản lỗi lệch giờ / AI timeout.",
          "Đo đạc độ trễ xử lý thực tế (overhead của HMAC, Redis Lua, ImageSanitizer) để tinh chỉnh ngưỡng phù hợp.",
        ],
      },
    ],
    footerPrompt: "Cảm ơn Giảng viên và Hội đồng đã lắng nghe — Nhóm rất mong nhận được góp ý & câu hỏi trao đổi (Q&A)",
    notes:
      "[0:18] Tổng kết báo cáo tiến độ: nhóm đã thiết kế và xác định điểm tích hợp cho 9 cơ chế an toàn trên cả Android và Backend; bước tiếp theo sẽ tập trung kiểm thử tích hợp đầu-cuối và đo đạc độ trễ vận hành. Nhóm xin cảm ơn và rất mong nhận được ý kiến góp ý từ Giảng viên và Hội đồng.",
  },
};

module.exports = { THEME, SLIDES_DATA };
