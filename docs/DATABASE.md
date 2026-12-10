# Cơ sở dữ liệu

MySQL `db_receipt_hub` gồm **9 bảng ứng dụng chính** (`users` và 8 bảng nghiệp vụ) cùng các bảng hạ tầng chuẩn của Laravel (`sessions`, `cache`, `jobs`). Toàn bộ bảng và cột ứng dụng đều đã được gắn chú thích `COMMENT` trực tiếp trong MySQL qua các migration `2026_12_08_000002_add_database_table_and_column_comments.php` và `2026_12_08_000003_add_auth_roles_and_audit_columns.php`.

## 1. Truy vết người thao tác (Audit Trail)

Mọi bảng ứng dụng (`users` và cả 8 bảng nghiệp vụ) đều có 2 cột truy vết chuẩn:
- `created_by`: ID người tạo bản ghi (FK nullable tới `users.id`, `nullOnDelete`).
- `updated_by`: ID người cập nhật gần nhất (FK nullable tới `users.id`, `nullOnDelete`).

Hai cột này được tự động gán thông qua trait `App\Models\Concerns\TracksUserAudit` mỗi khi người dùng đã đăng nhập thực hiện tạo hoặc cập nhật bản ghi qua Eloquent.

## 2. Sơ đồ quan hệ (ER Diagram)

```mermaid
erDiagram
  companies ||--o{ users : has_members
  companies ||--o{ restaurants : owns
  restaurants ||--o{ invoices : records
  suppliers o|--o{ invoices : supplies_buy
  product_categories ||--o{ products : groups
  products ||--o{ product_aliases : named_as
  invoices ||--o{ invoice_items : contains
  products o|--o{ invoice_items : resolves_to
  users { bigint id PK bigint company_id FK string name string email UK string role boolean is_active bigint created_by FK bigint updated_by FK }
  companies { bigint id PK string name string code UK string tax_code boolean is_active }
  restaurants { bigint id PK bigint company_id FK string name string code UK string address }
  suppliers { bigint id PK string name string slug UK string tax_id string normalized_tax_id boolean is_auto_created }
  product_categories { bigint id PK string name string slug UK string scope boolean is_auto_created }
  products { bigint id PK bigint category_id FK string name string slug UK decimal default_tax_rate }
  product_aliases { bigint id PK bigint product_id FK string raw_name string normalized_key string supplier_name string supplier_key }
  invoices { bigint id PK bigint restaurant_id FK bigint supplier_id FK string type boolean is_taxable string status datetime issued_at decimal total_amount string image_hash json json_params }
  invoice_items { bigint id PK bigint invoice_id FK bigint product_id FK string raw_name decimal quantity decimal unit_price decimal line_total }
```

## 3. Tổng quan 9 bảng chính

| Bảng | Vai trò | Ràng buộc đáng chú ý |
|---|---|---|
| `users` | Tài khoản đăng nhập (`superadmin` & nhân viên công ty) | `email` unique; `role` (`superadmin`/`user`, index); FK `company_id` nullable (`NULL` cho superadmin); `is_active`; `created_by`/`updated_by` |
| `companies` | Công ty sở hữu chuỗi nhà hàng | `code` unique (nullable); trạng thái hoạt động `is_active` |
| `restaurants` | Nhà hàng / chi nhánh có địa chỉ cụ thể | FK `company_id`; `code` unique (nullable) |
| `suppliers` | Nhà cung cấp bán hàng (chỉ tự tạo/gắn cho bill `buy`) | `slug` unique; `normalized_tax_id` index để khớp tự động theo MST |
| `product_categories` | Nhóm hàng mua vào / nhóm món ăn bán ra | `slug` unique; `scope = buy / sell / both` |
| `products` | Tên mặt hàng / món ăn chuẩn hóa | FK `category_id`; `slug` unique; đơn vị & thuế suất mặc định |
| `product_aliases` | Ánh xạ tên viết tắt trên bill → sản phẩm chuẩn | FK `product_id` cascade; unique `(normalized_key, supplier_key)` |
| `invoices` | Hóa đơn mua vào (`buy`) & bán ra (`sell`) | FK `restaurant_id`, FK `supplier_id` (nullable); `type`, `is_taxable`, `status`; xóa mềm `deleted_at` |
| `invoice_items` | Dòng hàng chi tiết trong hóa đơn | FK `invoice_id` cascade; FK `product_id` nullable và `nullOnDelete` |

> **Thiết kế tách riêng `product_aliases` khỏi `products`:** một sản phẩm chuẩn (ví dụ *Eier Bodenhaltung*) có thể xuất hiện dưới nhiều tên viết tắt khác nhau giữa các siêu thị (*G&G Eier BDH*, *Eier M 10er*, *Trứng gà 10 quả*...). Việc tách bảng giúp đánh chỉ mục duy nhất `(normalized_key, supplier_key)` để tra cứu tức thời và cho phép một sản phẩm sở hữu không giới hạn alias theo từng nhà cung cấp.

## 4. Mô tả chi tiết các cột chính

### `users`
- `id`: Khóa chính tự tăng.
- `company_id`: Khóa ngoại tới `companies` (`NULL` đối với tài khoản toàn quyền `superadmin`; bắt buộc với nhân viên công ty `user`).
- `name`, `email`, `password`: Họ tên, email đăng nhập duy nhất và mật khẩu băm (Bcrypt).
- `role`: Vai trò phân quyền (`superadmin` hoặc `user`). **Không cho phép tạo `superadmin` hay sửa cột `role` qua giao diện/HTTP; mọi thay đổi quyền chỉ được thực hiện trực tiếp trong DB** (`role = 'superadmin'` đi kèm `company_id = NULL`).
- `is_active`: Trạng thái hoạt động (`1`: hoạt động, `0`: bị khóa — middleware `EnsureUserIsActive` sẽ lập tức đăng xuất).
- `created_by`, `updated_by`: ID người tạo và cập nhật gần nhất.

### `companies`
- `id`, `name`, `code`: Khóa chính, tên công ty và mã nội bộ duy nhất (tùy chọn).
- `tax_code`, `address`, `phone`: Mã số thuế, địa chỉ trụ sở và điện thoại liên hệ.
- `is_active`: Trạng thái hoạt động (`1`: đang hoạt động, `0`: tạm dừng).

### `restaurants`
- `id`, `company_id`: Khóa chính và công ty chủ quản.
- `name`, `code`, `address`, `phone`, `is_active`: Thông tin nhận diện, địa chỉ và trạng thái của chi nhánh/nhà hàng.

### `suppliers`
- `id`, `name`, `slug`: Khóa chính, tên chuẩn và slug duy nhất của nhà cung cấp.
- `tax_id`, `normalized_tax_id`: Mã số thuế nguyên văn (`Steuernummer` / `USt-ID` / `MST`) và bản chuẩn hóa bỏ khoảng trắng/ký tự phân cách để khớp tự động.
- `address`, `phone`, `notes`: Thông tin liên hệ và ghi chú nội bộ.
- `is_auto_created`, `is_active`: Cờ tự động tạo khi lưu bill mua vào (`buy`) và trạng thái hoạt động.

### `product_categories`
- `id`, `name`, `slug`: Khóa chính, tên nhóm và slug duy nhất.
- `scope`: Phạm vi áp dụng (`buy`, `sell`, `both`).
- `description`, `is_auto_created`: Mô tả & đánh dấu tạo tự động từ đề xuất AI.

### `products`
- `id`, `category_id`: Khóa chính và khóa ngoại tới `product_categories`.
- `name`, `slug`: Tên mặt hàng chuẩn hóa và slug duy nhất.
- `default_unit`, `default_tax_rate`, `is_auto_created`: Đơn vị tính mặc định, thuế suất mặc định (`%`) và cờ tạo tự động.

### `product_aliases`
- `id`, `product_id`: Khóa chính và sản phẩm chuẩn được ánh xạ tới.
- `raw_name`, `normalized_key`: Tên viết tắt nguyên văn trên bill và khóa chuẩn hóa chữ thường không dấu để khớp nhanh.
- `supplier_name`, `supplier_key`: Tên nhà cung cấp gắn kèm (`supplier_key = ''` cho alias dùng chung, khắc phục việc MySQL cho phép nhiều `NULL` trong unique index).

### `invoices`
- `id`, `restaurant_id`, `supplier_id`: Khóa chính, chi nhánh phát sinh hóa đơn và nhà cung cấp (`supplier_id` chỉ gắn cho bill `buy`).
- `type`, `is_taxable`, `status`: Hướng chứng từ (`buy`/`sell`), tình trạng thuế (`1`/`0`), trạng thái (`draft`/`confirmed`).
- `supplier_name`, `supplier_address`, `supplier_tax_id`: Snapshot thông tin người bán / đối tác in trên hóa đơn.
- `receipt_code`, `image_hash`: Mã bill ưu tiên (Barcode / TSE / Bon) và SHA-256 ảnh gốc phục vụ phát hiện trùng.
- `issued_at`, `currency`: Ngày giờ địa phương in trên hóa đơn và mã tiền tệ ISO 3 ký tự (`EUR`, `VND`, `USD`...).
- `subtotal_net`, `tax_total`, `discount_amount`, `total_amount`: Tiền trước thuế, tổng thuế, giảm giá / voucher (`Discount-Ticket`) và tổng `SUMME`.
- `payment_method`, `notes`: Phương thức thanh toán (`cash`/`card`/`transfer`) và ghi chú đối soát.
- `image_path`, `ai_provider`, `ai_model`: Đường dẫn ảnh trên private disk và thông tin driver/model AI nội bộ.
- `json_params`: Cột JSON lưu `raw_text`, `parsed_payload`, `tax_breakdown`, `payment_details`, `tse_info`, `ai_meta`.
- `has_math_warning`, `math_warning_note`: Cờ và ghi chú cảnh báo lệch tiền/thuế/tiền mặt.
- `deleted_at`: Xóa mềm (hóa đơn đã xóa mềm không tính vào báo cáo).

### `invoice_items`
- `id`, `invoice_id`, `product_id`: Khóa chính, hóa đơn cha và sản phẩm chuẩn hóa.
- `raw_name`: Tên mặt hàng nguyên văn trên bill (đã tách bỏ giá/số lượng inline).
- `quantity`, `unit`: Số lượng (`DECIMAL(10,3)`) và đơn vị tính.
- `unit_price`, `line_total`: Đơn giá và thành tiền (`DECIMAL(12,2)`, cho phép âm đối với dòng trả vỏ chai `Leergut`/`Pfand`).
- `tax_code`, `tax_rate`: Ký hiệu thuế (`A`/`AW`/`B`/`BW`) và thuế suất (`%`, `DECIMAL(5,2)`).
- `sort_order`: Thứ tự xuất hiện dòng hàng trên hóa đơn gốc.

## 5. Kiểu số, Index & Migrations

- **Kiểu số chính xác:** `quantity` dùng `DECIMAL(10,3)`; các cột tiền tệ dùng `DECIMAL(12,2)`; thuế suất dùng `DECIMAL(5,2)`.
- **Các index quan trọng trên `invoices`:**
  - `(restaurant_id, type, is_taxable, issued_at)` tối ưu lọc Dashboard và Báo cáo.
  - `(supplier_id, status, issued_at)` tối ưu thống kê theo nhà cung cấp.
  - `(restaurant_id, receipt_code)` và `image_hash` tối ưu phát hiện hóa đơn trùng.
  - `issued_at`, `status` hỗ trợ sắp xếp và lọc nhanh danh sách hóa đơn.
- **Thứ tự 13 migration trong `database/migrations/`:**
  1. `0001_01_01_000000` – `0001_01_01_000002`: bảng chuẩn Laravel (`users`, `sessions`, `cache`, `jobs`).
  2. `2026_12_07_000001` – `2026_12_07_000007`: 7 bảng nghiệp vụ lõi (`companies`, `restaurants`, `product_categories`, `products`, `product_aliases`, `invoices`, `invoice_items`).
  3. `2026_12_08_000001`: tạo bảng `suppliers` và bổ sung khóa ngoại `invoices.supplier_id`.
  4. `2026_12_08_000002`: bổ sung chú thích (`COMMENT`) tiếng Việt cho toàn bộ bảng và cột trong MySQL.
  5. `2026_12_08_000003`: bổ sung `company_id`, `role`, `is_active` trên `users` và cột audit `created_by`, `updated_by` trên toàn bộ 9 bảng.

## 6. Hợp đồng dữ liệu `invoices.json_params`

Model `Invoice` cast `json_params` thành `array` với cấu trúc chuẩn:

```json
{
  "raw_text": "Nguyên văn từng dòng trên bill, giữ đúng thứ tự và dấu câu",
  "parsed_payload": {},
  "tax_breakdown": [
    { "code": "A", "rate": "7.00", "net": "8.84", "tax": "0.62", "gross": "9.46" },
    { "code": "B", "rate": "19.00", "net": "51.83", "tax": "9.65", "gross": "61.68" }
  ],
  "payment_details": {
    "method": "cash",
    "cash_given": "70.00",
    "change_amount": "-3.86",
    "discount_ticket_amount": "5.00"
  },
  "tse_info": {
    "barcode": "0010665241026001008060",
    "tse_transaction_number": "5325767",
    "pos_terminal": "001",
    "cashier_code": "036",
    "bon_number": "8060"
  },
  "ai_meta": {
    "provider": "gemini",
    "model": "gemini-3.5-flash-lite",
    "prompt_version": "receipt-v2",
    "scanned_at": "2026-12-09T09:00:00Z"
  }
}
```

`raw_text` luôn được bảo toàn nguyên bản sau khi quét; chỉnh sửa ở trang Review chỉ cập nhật các trường dữ liệu chuẩn hóa và metadata liên quan (như `pos_terminal`, `cashier_code`, `bon_number`, `payment_details`), tuyệt đối không ghi đè `raw_text`.
