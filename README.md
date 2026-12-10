# Receipt Hub

**Receipt Hub** là hệ thống quản lý và số hóa hóa đơn mua vào (`buy`) và bán ra (`sell`) cho nhiều công ty, mỗi công ty gồm nhiều nhà hàng hoặc chi nhánh. Ứng dụng hỗ trợ chụp ảnh trực tiếp bằng camera, cắt 4 góc và làm phẳng phối cảnh bằng **Scanic (WASM)** ngay trên trình duyệt, dùng **Vision AI** (Gemini / OpenAI) bóc tách hóa đơn siêu thị Đức (*Kassenbon*) và hóa đơn tiếng Việt, đối soát chéo số liệu trước khi lưu và tổng hợp báo cáo tài chính đa chiều.

## Tính năng chính

- **Xác thực, phân quyền theo công ty & truy vết người thao tác:**
  - Đăng nhập, đăng ký tài khoản gắn công ty, khóa/mở khóa tài khoản (`EnsureUserIsActive`).
  - Cô lập dữ liệu theo công ty của người dùng; tài khoản nhân viên chỉ xem/thao tác chi nhánh, hóa đơn và báo cáo thuộc công ty mình.
  - Tài khoản quản trị toàn hệ thống quản lý được toàn bộ công ty và danh sách người dùng (`/users`); vai trò cố định và chỉ thay đổi trực tiếp trong cơ sở dữ liệu.
  - Mọi bảng đều tự động lưu `created_by` và `updated_by` qua trait `TracksUserAudit`.
- **Quét hóa đơn thông minh (`/receipts/scan`):**
  - Chụp trực tiếp bằng camera thiết bị (hỗ trợ chuyển camera trước/sau và dự phòng camera gốc trên di động), tải file, kéo thả hoặc dán nhanh bằng `Ctrl+V`.
  - Tích hợp **Scanic** (`scanner-engine` lazy-load) tự nhận diện 4 góc, kéo chỉnh kèm kính lúp phóng đại 2.2×, xoay 90° và làm phẳng phối cảnh trước khi gửi AI.
  - Tự động gắn công ty của tài khoản đang đăng nhập (người dùng công ty chỉ cần chọn chi nhánh) và tự ghi nhớ thiết lập lần quét gần nhất.
  - Hiển thị thông báo lỗi tiếng Việt rõ ràng cho mọi trường hợp (sai định dạng, quá dung lượng, ảnh hỏng, lỗi kết nối / khóa API).
- **Đối soát & khớp danh mục tự động (`/receipts/review`):**
  - Xem song song ảnh gốc (thu phóng, xoay 90°) / văn bản `raw_text` với biểu mẫu chỉnh sửa.
  - Bóc tách đầy đủ thông tin đặc thù của *Kassenbon*: `Pos` (máy bán hàng), `Bed` (mã nhân viên), `Bon` (số biên lai), nhiều mức thuế `MwSt` (`7%` / `19%`), `Discount-Ticket`, tiền khách đưa & tiền thừa (tự phân loại thanh toán tiền mặt).
  - Tự động khớp **nhà cung cấp** (cho hóa đơn mua vào `buy` theo MST chuẩn hóa / tên), **sản phẩm** qua bảng `product_aliases` và **nhóm hàng**; chỉ ghi bản ghi mới vào DB khi người dùng xác nhận lưu.
  - Cảnh báo hóa đơn có khả năng trùng (SHA-256 ảnh / mã bill) và lệch tiền/thuế/tiền mặt theo thời gian thực.
- **Quản lý hóa đơn, danh mục & báo cáo:**
  - Tra cứu hóa đơn đa bộ lọc (`/invoices`), xem ảnh gốc riêng tư (`private` storage kèm cache header), chuyển trạng thái `draft` / `confirmed`, xóa mềm.
  - Quản lý danh mục: Công ty (`/companies`), Chi nhánh (`/restaurants`), Nhà cung cấp (`/suppliers`), Nhóm hàng (`/categories`), Sản phẩm & Alias (`/products`), Người dùng (`/users`).
  - Dashboard (`/`) và Báo cáo (`/reports`) thống kê SQL trực tiếp theo nhiều đơn vị tiền tệ (không cộng gộp EUR với VND), tách có thuế / không thuế, 7% / 19%, xu hướng thời gian và phân tích theo chi nhánh / danh mục / sản phẩm.

## Yêu cầu môi trường

- **PHP 8.4** (Laragon) · **Laravel 12** · **MySQL** (`db_receipt_hub`).
- **Node.js 22+** · **npm** · **Composer 2**.
- Virtual host `receipt-hub.test` trỏ vào thư mục `public`.
- *Lưu ý:* Nếu mở ứng dụng trên điện thoại để dùng camera trực tiếp (`getUserMedia`), trình duyệt yêu cầu **HTTPS** (có thể dùng Cloudflare Tunnel / ngrok hoặc HTTPS của Laragon; khi dùng HTTP thường trên điện thoại, nút chụp tự chuyển sang camera gốc của thiết bị).

## Cài đặt nhanh trên Laragon

1. Trong Laragon, chọn **Menu > PHP > Version > PHP 8.4**, bật Apache và MySQL bằng **Start All**.
2. Tạo database MySQL tên `db_receipt_hub`.
3. Mở Terminal tại `E:\laragon\www\receipt-hub` và chạy:

   ```powershell
   composer install
   npm ci
   if (!(Test-Path .env)) { Copy-Item .env.example .env }
   php artisan key:generate
   php artisan migrate
   php artisan db:seed
   npm run build
   ```

   > Nếu máy có nhiều bản PHP (ví dụ biến môi trường đang trỏ vào PHP cũ), hãy gọi trực tiếp đường dẫn PHP 8.4 của Laragon (VD: `E:\laragon\bin\php\php-8.4-nts-Win32-vs17-x64-latest\php.exe`). Nếu đã có `.env`, giữ nguyên `APP_KEY` và cấu hình DB hiện hữu. Seeder sử dụng `firstOrCreate`/`updateOrCreate` nên chạy lại an toàn không tạo trùng.

4. Kiểm tra các biến trong `.env`: `APP_URL=http://receipt-hub.test`, `DB_CONNECTION=mysql`, `DB_DATABASE=db_receipt_hub`, tài khoản/mật khẩu MySQL thực tế, sau đó truy cập <http://receipt-hub.test>.
5. **Dữ liệu mẫu sau `db:seed`:**
   - Công ty mẫu `DEMO-CHAIN` (*Chuỗi nhà hàng mẫu*) gồm 3 chi nhánh (`Berlin Mitte`, `Berlin Kreuzberg`, `Hamburg Altstadt`).
   - Tài khoản quản trị hệ thống mặc định: `admin@receipt-hub.test` / `password` *(nên đổi mật khẩu ngay khi triển khai thực tế)*.

## Cấu hình Vision AI

`.env.example` khai báo sẵn các biến cấu hình Vision AI:

| Biến môi trường | Mặc định | Ý nghĩa |
|---|---|---|
| `VISION_DRIVER` | `gemini` | Driver mặc định: `gemini` hoặc `openai` |
| `VISION_GEMINI_API_KEY` | *(trống)* | API key của Google Gemini |
| `VISION_GEMINI_MODEL` | `gemini-3.5-flash-lite` | Model Gemini dùng để phân tích ảnh bill |
| `VISION_OPENAI_API_KEY` | *(trống)* | API key của OpenAI (phương án dự phòng) |
| `VISION_OPENAI_MODEL` | `gpt-4o-mini` | Model OpenAI dùng khi `VISION_DRIVER=openai` |
| `VISION_TIMEOUT` | `60` | Thời gian chờ tối đa mỗi yêu cầu AI (giây) |
| `VISION_MAX_FILE_MB` | `15` | Giới hạn dung lượng tối đa mỗi ảnh tải lên (MB) |

Khóa thật chỉ lưu trong `.env` cục bộ, tuyệt đối không commit vào Git. Sau khi thay đổi `.env`, chạy `php artisan optimize:clear`.

## Phát triển và kiểm thử

```powershell
# Chạy Vite dev server khi phát triển giao diện
npm run dev

# Build bản production (tự tách chunk scanner-engine, vendor-vue, vendor và lazy route)
npm run build

# Kiểm tra trạng thái migration và toàn bộ bộ test tự động (37 tests, 633 assertions)
php artisan migrate:status
php artisan test
```

Bộ kiểm thử tự động chạy trên SQLite trong bộ nhớ cùng fake Vision provider nên không gọi API ngoài và không ảnh hưởng dữ liệu MySQL.

## Cấu trúc thư mục chính

```text
receipt-hub/
├── app/
│   ├── Actions/Receipts/        # ScanReceipt, ApplyReview, ResolveSupplier, ResolveCategoryAndProduct, SaveReceipt
│   ├── DTOs/                    # ParsedReceiptData, ParsedReceiptItemData, Resolved*, AnalyticsFilterData
│   ├── Enums/                   # InvoiceType, InvoiceStatus, CategoryScope, UserRole
│   ├── Http/
│   │   ├── Controllers/         # 12 controller (Auth, Dashboard, Report, ReceiptScan, Invoice, Catalogs, Users)
│   │   ├── Middleware/          # EnsureUserIsActive, HandleInertiaRequests
│   │   └── Requests/            # FormRequest validate tiếng Việt + tự gắn company_id
│   ├── Models/                  # 9 model chính + Concerns/TracksUserAudit
│   ├── Services/
│   │   ├── Analytics/           # InvoiceAnalyticsService (tổng hợp SQL)
│   │   ├── Receipts/            # ReceiptMathAudit, ReceiptDuplicateDetector
│   │   └── Vision/              # VisionManager, Contracts, Prompts (receipt-v2), Gemini & OpenAI Providers
│   └── Support/                 # Decimal helper chuẩn hóa số thập phân
├── config/vision.php            # Cấu hình Vision AI
├── database/
│   ├── migrations/              # 13 file migration (9 bảng ứng dụng + mô tả cột MySQL + audit)
│   └── seeders/                 # DatabaseSeeder, DemoOrganizationSeeder, SuperadminSeeder
├── resources/js/
│   ├── Components/              # CameraCaptureModal, ReceiptEnhancerModal, FilterBar, TrendChart, CrudDrawer...
│   ├── Layouts/AppLayout.vue    # Khung giao diện sidebar & header
│   ├── Pages/                   # Lazy-loaded Inertia/Vue pages (Auth, Receipts, Invoices, Catalog, Companies, Restaurants, Users, Dashboard, Reports)
│   └── lib/                     # receiptImageProcessor.js (Scanic), format.js
├── routes/web.php               # Toàn bộ tuyến đường web (nhóm guest & auth + EnsureUserIsActive)
├── tests/                       # Feature (Auth, Phase3Web, ReceiptEngine, VisionProvider) & Unit (Decimal, ParsedReceiptData)
└── docs/                        # Bộ tài liệu kỹ thuật chi tiết
```

## Tài liệu dự án

- [Tổng quan dự án](docs/PROJECT_OVERVIEW.md) — Bài toán, phạm vi chức năng và quy tắc nghiệp vụ cốt lõi.
- [Kiến trúc hệ thống](docs/ARCHITECTURE.md) — Luồng dữ liệu end-to-end, trách nhiệm từng lớp, frontend chunking và hướng dẫn thêm OCR/Vision provider mới.
- [Cơ sở dữ liệu](docs/DATABASE.md) — Sơ đồ ER, chi tiết 9 bảng chính, các cột audit và hợp đồng `invoices.json_params`.
- [Đặc tả Vision AI](docs/VISION_AI_SPEC.md) — JSON Schema `receipt-v2`, quy tắc xử lý *Kassenbon* Đức & bill Việt, đối soát toán học và xử lý lỗi.
- [Luồng giao diện](docs/UI_FLOWS.md) — Chi tiết từng màn hình: xác thực, chụp/cắt 4 góc, đối soát, hóa đơn, báo cáo và quản trị.
- [Lộ trình phát triển](docs/ROADMAP.md) — Các giai đoạn đã hoàn thành và định hướng mở rộng sau MVP.
- [Hướng dẫn kiểm tra & vận hành](docs/PHASE3_TESTING.md) — Kịch bản kiểm thử thủ công & tự động trên Laragon.
