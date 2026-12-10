# Lộ trình phát triển

## Phase 1 — Nền tảng *(Hoàn thành)*

- Khởi tạo Laravel 12, PHP 8.4, MySQL (`db_receipt_hub`), Inertia.js v2 + Vue 3.5 + Tailwind CSS v4 + Vite 7.
- Xây dựng 7 bảng nghiệp vụ cốt lõi, model, enum, seeder tổ chức mẫu (`DEMO-CHAIN`) và bộ tài liệu kiến trúc nền tảng.

## Phase 2 — Engine Vision AI & Nghiệp vụ *(Hoàn thành)*

- Xây dựng `config/vision.php`, `VisionManager`, `ReceiptVisionProviderInterface`, adapter **Gemini** và **OpenAI**, prompt + JSON Schema.
- Hoàn thiện pipeline nghiệp vụ: `ScanReceiptAction`, `SaveReceiptAction`, `ResolveCategoryAndProductAction`, `ReceiptMathAudit`, `ReceiptDuplicateDetector`, `InvoiceAnalyticsService`.
- Kiểm thử toàn diện bằng fake provider với bill Marktkauf nhiều thuế suất (`7%` / `19%`), `Discount-Ticket`, `raw_text`, bill không thuế, khớp alias, rollback transaction và thống kê SQL.

## Phase 3 — Giao diện vận hành MVP *(Hoàn thành)*

- Xây dựng đầy đủ các màn hình Inertia/Vue: Dashboard (`/`), Báo cáo (`/reports`), Quét bill (`/receipts/scan`), Đối soát 2 cột (`/receipts/review`), Hóa đơn (`/invoices`), Công ty, Chi nhánh, Nhóm hàng, Sản phẩm và quản lý Alias.

## Phase 4 — Bảo mật, Nghiệp vụ mở rộng, Camera + Scanic & Tối ưu *(Hoàn thành)*

- **Xác thực, phân quyền theo công ty & audit trail:**
  - Đăng nhập (`/login`), đăng ký gắn công ty (`/register`), middleware `EnsureUserIsActive`, quản lý người dùng (`/users`).
  - Cô lập toàn bộ dữ liệu hóa đơn, chi nhánh, Dashboard và báo cáo theo công ty của user; tự động gắn công ty user khi quét bill.
  - Chính sách bảo mật vai trò: chỉ thay đổi quyền `superadmin` trực tiếp trong DB, ẩn hoàn toàn khái niệm vai trò quản trị nội bộ ra khỏi UI và Inertia JSON.
  - Bổ sung cột `created_by` / `updated_by` trên toàn bộ 9 bảng (`TracksUserAudit`) và gắn `COMMENT` mô tả chi tiết cho toàn bộ bảng/cột trong MySQL.
- **Chuẩn hóa nghiệp vụ nhà cung cấp & *Kassenbon*:**
  - Tách riêng bảng `suppliers` + màn hình CRUD (`/suppliers`), tự khớp theo MST chuẩn hóa (`normalized_tax_id`) hoặc tên/slug cho bill mua vào (`buy`), tách bạch với bill bán ra (`sell`).
  - Bổ sung trích xuất, lưu trữ và hiển thị thông tin POS (`Pos`, `Bed`, `Bon`), thanh toán tiền mặt (`cash_given`, `change_amount`) và cải tiến prompt `receipt-v2`.
- **Chụp ảnh trực tiếp & cắt 4 góc làm phẳng (Scanic):**
  - Thiết kế lại giao diện Scanner Studio 2 cột hiện đại, hỗ trợ chụp ảnh trực tiếp (`CameraCaptureModal`), dán `Ctrl+V` và fallback camera gốc trên điện thoại.
  - Tích hợp **Scanic 1.8 (WASM)** trong `ReceiptEnhancerModal` (tự bắt 4 góc bill dọc dài, kéo chỉnh kèm kính lúp 2.2×, xoay 90° và cắt làm phẳng phối cảnh).
- **Tối ưu hiệu năng, thông báo lỗi & tài liệu mã nguồn:**
  - Xóa các tệp dư thừa, áp dụng lazy-load trang Vue + tách chunk Vite (`scanner-engine`, `vendor-vue`, `vendor`), thêm private cache header cho ảnh hóa đơn, tối ưu truy vấn rỗng trên Dashboard/Báo cáo.
  - Chuẩn hóa toàn bộ thông báo lỗi quét/đối soát sang tiếng Việt rõ ràng.
  - Bổ sung chú thích đầy đủ chức năng tệp, hàm và chia nhóm bước cho các hàm xử lý dài trên toàn dự án (đạt 37/37 tests, 633 assertions).

## Giai đoạn tiếp theo — Sau MVP *(Kế hoạch)*

1. **Mở rộng nhà cung cấp OCR / Vision AI:** bổ sung thêm driver cho **Mistral OCR**, **Azure AI Document Intelligence (`prebuilt-receipt`)** hoặc **Mindee / Google Document AI** thông qua `ReceiptVisionProviderInterface` để giảm chi phí hoặc tăng độ ổn định theo nhu cầu thực tế.
2. **Quản lý kho & tồn kho theo chi nhánh:** bổ sung bảng `restaurant_stocks`, `stock_movements`, tự động nhập/xuất tồn kho từ hóa đơn đã xác nhận và cảnh báo định mức tồn tối thiểu.
3. **Quét hàng loạt (Batch Scan) & Dọn ảnh tạm tự động:** nhận nhiều ảnh hóa đơn cùng lúc, đẩy vào Laravel Queue theo dõi tiến độ + retry có kiểm soát; bổ sung lệnh `artisan` định kỳ dọn ảnh tạm bỏ dở trong `storage/app/private/receipts`.
4. **Xuất báo cáo kế toán:** xuất Excel / CSV (và chuẩn DATEV cho thị trường Đức), tách rõ hóa đơn có thuế / không thuế và từng mức thuế `7%` / `19%`.
5. **Kênh nhận bill tự động:** tích hợp Telegram / Zalo bot để nhân viên chi nhánh chụp và gửi thẳng ảnh bill vào hàng chờ đối soát.
