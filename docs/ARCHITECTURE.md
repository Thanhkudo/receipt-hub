# Kiến trúc hệ thống

## 1. Công nghệ & thành phần chính

- **Backend:** PHP 8.4, Laravel 12 (HTTP routing, FormRequest validation tiếng Việt, Eloquent ORM, DB transactions, SQL analytics).
- **Frontend:** Inertia.js v2 + Vue 3.5 (`<script setup>`) + Tailwind CSS v4 + Vite 7.
- **Tiền xử lý ảnh phía trình duyệt:** **Scanic 1.8 (Rust/WASM)** dùng để tự nhận diện 4 góc hóa đơn và cắt làm phẳng phối cảnh ngay trên thiết bị người dùng trước khi upload.
- **Cơ sở dữ liệu & Lưu trữ tệp:** MySQL (`db_receipt_hub`, 9 bảng ứng dụng + bảng hạ tầng Laravel). Ảnh hóa đơn lưu tại storage riêng tư (`storage/app/private/receipts`), cơ sở dữ liệu chỉ lưu đường dẫn tương đối (`image_path`) và mã băm SHA-256 (`image_hash`).

## 2. Luồng xử lý tổng thể

```mermaid
flowchart LR
  A[Camera / Upload / Ctrl+V] --> B[Scanic WASM: Cắt 4 góc & làm phẳng]
  B --> C[ReceiptUploadRequest: Validate + tự gắn company_id]
  C --> D[ScanReceiptAction: Hash SHA-256 + kiểm tra MIME]
  D --> E[VisionManager]
  E --> F{Driver}
  F -->|gemini| G[GeminiVisionReceiptProvider]
  F -->|openai| H[OpenAiVisionReceiptProvider]
  G --> I[ParsedReceiptData + raw_text]
  H --> I
  I --> J[ReceiptMathAudit & ReceiptDuplicateDetector]
  J --> K[Review UI: Đối soát ảnh, text, tiền, NCC, sản phẩm]
  K --> L[ApplyReceiptReviewAction + SaveReceiptAction trong DB::transaction]
  L --> M[ResolveSupplierAction + ResolveCategoryAndProductAction]
  M --> N[(MySQL: 9 bảng + Audit created_by/updated_by)]
  N --> O[InvoiceAnalyticsService: SQL GROUP BY]
  O --> P[Dashboard & Báo cáo đa chiều]
```

## 3. Phân tầng & trách nhiệm từng lớp

### 3.1. Tầng HTTP, Middleware & Phân quyền
- **Routes (`routes/web.php`):** chia rõ nhóm `guest` (`/login`, `/register`) và nhóm bảo vệ `['auth', EnsureUserIsActive::class]`.
- **`EnsureUserIsActive`:** tự động đăng xuất và chặn mọi request nếu tài khoản bị khóa (`is_active = false`).
- **`HandleInertiaRequests`:** chia sẻ thông tin đăng nhập tối giản (`id`, `name`, `email`, `has_global_access`, `company_id`, `company_name`) và thông báo flash tới toàn bộ trang Vue; không để lộ tên vai trò nội bộ ra giao diện.
- **Cô lập dữ liệu theo công ty:** các Controller (`DashboardController`, `ReportController`, `ReceiptScanController`, `InvoiceController`, `CompanyController`, `RestaurantController`) và FormRequest (`ReceiptUploadRequest`, `ReportFilterRequest`, `InvoiceFilterRequest`) tự động giới hạn truy vấn theo `company_id` của người dùng đang đăng nhập; chỉ tài khoản có toàn quyền (`User::isSuperadmin()`) mới xem được liên công ty và truy cập `UserController` (`/users`).
- **Controllers:** chỉ điều phối FormRequest, gọi Action/Service và trả Inertia response hoặc file stream; không chứa nghiệp vụ phức tạp.

### 3.2. Tầng DTO & Enum
- **Enums (`app/Enums/`):** `InvoiceType` (`buy`/`sell`), `InvoiceStatus` (`draft`/`confirmed`), `CategoryScope` (`buy`/`sell`/`both`), `UserRole` (`superadmin`/`user`).
- **DTOs (`app/DTOs/`):**
  - `ParsedReceiptData` & `ParsedReceiptItemData`: chuẩn hóa toàn bộ JSON trả về từ Vision AI (số thập phân qua `App\Support\Decimal`, ngày giờ địa phương, `tse_info` gồm `pos_terminal`/`cashier_code`/`bon_number`, `payment_details`, `tax_breakdown`).
  - `ResolvedSupplierData` & `ResolvedReceiptItemData`: đóng gói kết quả khớp sẵn hoặc gợi ý tạo mới NCC / sản phẩm / nhóm hàng.
  - `AnalyticsFilterData`: chuẩn hóa bộ lọc báo cáo (`date_from`, `date_to`, `company_id`, `restaurant_id`, `type`, `is_taxable`).

### 3.3. Tầng Vision AI (`app/Services/Vision/`)
- **`ReceiptVisionProviderInterface`:** hợp đồng chuẩn gồm `analyze(string $imageBytes, string $mimeType, string $prompt): ParsedReceiptData`, `name()` và `model()`.
- **`VisionManager`:** chọn provider theo `config('vision.driver')` (`gemini` hoặc `openai`).
- **`ReceiptExtractionPrompt` (`VERSION = 'receipt-v2'`):** sinh prompt hướng dẫn AI kèm ngữ cảnh danh mục đang có trong DB và cung cấp JSON Schema nghiêm ngặt.
- **`GeminiVisionReceiptProvider` & `OpenAiVisionReceiptProvider`:** gọi HTTP API tương ứng, kiểm tra mã lỗi/timeout và trả thông báo tiếng Việt thân thiện khi gặp lỗi mạng, khóa API, vượt hạn mức hay JSON không hợp lệ. Provider tuyệt đối không ghi DB.

### 3.4. Tầng Nghiệp vụ (`app/Actions/Receipts/` & `app/Services/Receipts/`)
- **`ScanReceiptAction`:** kiểm tra file ảnh, tính SHA-256, gọi Vision provider, chạy `ReceiptMathAudit` + `ReceiptDuplicateDetector`, đối chiếu sẵn gợi ý NCC (`ResolveSupplierAction` dạng preview cho `buy`) và sản phẩm (`ResolveCategoryAndProductAction` dạng preview). Không ghi vào DB.
- **`ApplyReceiptReviewAction`:** trộn dữ liệu người dùng đã chỉnh sửa ở trang Review với dữ liệu quét gốc (`raw_text`, `parsed_payload`, `tse_info`, `tax_breakdown`, `ai_meta`) trước khi lưu.
- **`SaveReceiptAction`:** thực thi toàn bộ việc lưu trong một `DB::transaction()`: kiểm tra chống trùng, tạo/khớp nhà cung cấp (chỉ với `buy`), tạo/khớp nhóm hàng + sản phẩm + alias, tạo `invoices` cùng `invoice_items`, chạy lại `ReceiptMathAudit`. Nếu có bất kỳ lỗi nào, rollback toàn bộ.
- **`ReceiptMathAudit`:** kiểm tra 3 phương trình tài chính (tổng dòng hàng vs tổng bill có xét `Discount-Ticket`, `net + tax` vs tổng bill, `cash_given - |change_amount|` vs số tiền thực thanh toán) với sai số cho phép `0.02`.
- **`ReceiptDuplicateDetector`:** phát hiện hóa đơn trùng theo `image_hash` hoặc theo `(restaurant_id, receipt_code)` kết hợp ngày phát hành / tổng tiền.

### 3.5. Tầng Thống kê (`app/Services/Analytics/InvoiceAnalyticsService`)
- Thực hiện toàn bộ tổng hợp (`SUM`, `COUNT`, `GROUP BY`) trực tiếp bằng SQL, không tải danh sách hóa đơn vào PHP.
- Tự động bỏ qua các truy vấn tổng hợp phụ khi phạm vi lọc chưa có hóa đơn `confirmed` nào nhằm tối ưu tốc độ phản hồi trang Dashboard và Báo cáo.

### 3.6. Kiến trúc Frontend (`resources/js/`)
- **Code-splitting theo trang:** `resources/js/app.js` dùng `import.meta.glob('./Pages/**/*.vue')` dạng lazy-load; mỗi trang chỉ tải đúng chunk cần thiết.
- **Tách bundle tối ưu (`vite.config.js`):**
  - `scanner-engine`: chứa riêng thư viện `scanic` (chỉ được tải động khi người dùng mở modal cắt 4 góc `ReceiptEnhancerModal`).
  - `vendor-vue`: tách riêng runtime Vue (`vue`, `@vue/*`).
  - `vendor`: Inertia và các phụ thuộc dùng chung còn lại.
- **Modal tải bất đồng bộ:** `CameraCaptureModal.vue` và `ReceiptEnhancerModal.vue` dùng `defineAsyncComponent` trong `Scan.vue` để không làm nặng thời gian tải ban đầu.
- **Module xử lý ảnh (`resources/js/lib/receiptImageProcessor.js`):** gói gọn thao tác nạp ảnh lên Canvas (tối đa 2400px), xoay 90°, gọi Scanic nhận diện 4 góc (`detectReceiptCorners`), làm phẳng phối cảnh (`warpReceiptCanvas`, giới hạn 2048px) và xuất tệp JPEG (`canvasToReceiptFile`).

## 4. Hướng dẫn thêm Vision / OCR Provider mới

Để tích hợp thêm nhà cung cấp OCR hoặc Vision AI mới (như **Mistral OCR**, **Azure AI Document Intelligence**, **Google Document AI**, **Mindee**, v.v.):

1. Tạo class mới trong `app/Services/Vision/Providers/` triển khai `ReceiptVisionProviderInterface`.
2. Gọi API nhà cung cấp và ánh xạ kết quả về `ParsedReceiptData::fromPayload(...)` (bảo đảm giữ nguyên `raw_text`, số thập phân dạng chuỗi và thông tin `ai_meta`).
3. Khai báo cấu hình khóa/model trong `config/vision.php` và `.env.example`.
4. Đăng ký thêm nhánh `match` trong `app/Services/Vision/VisionManager.php`.
5. Bổ sung kiểm thử bằng `Http::fake()` trong `tests/Feature/VisionProviderTest.php`.

## 5. An toàn dữ liệu & tối ưu vận hành

- **Ảnh riêng tư:** tệp ảnh hóa đơn lưu ở `storage/app/private/receipts` với tên ngẫu nhiên, chỉ phục vụ qua `ReceiptScanController::pendingImage()` hoặc `InvoiceController::image()` sau khi kiểm tra đăng nhập và quyền truy cập công ty. Ảnh hóa đơn đã lưu trả kèm header `Cache-Control: private, max-age=86400` để trình duyệt cache cục bộ.
- **Kiểm soát phiên quét:** mỗi lần quét mới gắn một `scan_id` lưu trong session và dọn ảnh tạm của phiên trước đó nếu người dùng quét lại hoặc hủy bỏ.
- **Bảo mật cấu hình:** không ghi khóa API hay nội dung ảnh vào log; tắt `APP_DEBUG=false` khi triển khai production; không cho phép nâng quyền `superadmin` qua giao diện hay API.
