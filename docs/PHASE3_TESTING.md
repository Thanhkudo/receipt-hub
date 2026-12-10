# Hướng dẫn kiểm tra & vận hành trên Laragon

## 1. Chuẩn bị môi trường

1. Trong Laragon, chọn **PHP 8.4**, bật Apache và MySQL (**Start All**), sau đó truy cập `http://receipt-hub.test`.
2. Đảm bảo đã chạy migration và seeder:

   ```powershell
   php artisan migrate
   php artisan db:seed
   npm run build
   ```

   > **Lưu ý khi máy cài nhiều bản PHP:** Nếu lệnh `php -v` hiển thị bản PHP cũ (ví dụ PHP 7.4 của XAMPP), hãy dùng đường dẫn trực tiếp tới PHP 8.4 của Laragon (VD: `E:\laragon\bin\php\php-8.4-nts-Win32-vs17-x64-latest\php.exe`).

3. Cấu hình Vision AI trong `.env`:
   - Đặt `VISION_DRIVER=gemini` và điền `VISION_GEMINI_API_KEY` (hoặc `VISION_DRIVER=openai` và `VISION_OPENAI_API_KEY`).
   - Không đưa khóa API thật vào Git hoặc ảnh chụp màn hình.
   - Sau mỗi lần sửa `.env`, chạy `php artisan optimize:clear`.
4. **Truy cập từ điện thoại (chụp ảnh trực tiếp):**
   - Để mở được modal camera trực tiếp (`getUserMedia`) trên điện thoại, trình duyệt yêu cầu kết nối **HTTPS** (có thể dùng Cloudflare Tunnel, ngrok hoặc SSL nội bộ của Laragon).
   - Nếu truy cập qua IP LAN dạng HTTP thường, nút *Chụp ảnh* trên thiết bị cảm ứng sẽ tự động chuyển sang camera gốc của điện thoại (`capture="environment"`).

## 2. Kịch bản kiểm tra thủ công

### 2.1. Xác thực & phân quyền theo công ty
1. Truy cập `http://receipt-hub.test` → hệ thống tự chuyển hướng về `/login`.
2. Đăng nhập bằng tài khoản quản trị mặc định do `SuperadminSeeder` tạo:
   - Email: `admin@receipt-hub.test`
   - Mật khẩu: `password`
3. Vào mục **Quản trị → Người dùng (`/users`)** để tạo một tài khoản nhân viên gắn với công ty `Chuỗi nhà hàng mẫu` (hoặc đăng xuất rồi tự đăng ký tại `/register`).
4. Đăng nhập lại bằng tài khoản nhân viên đó để xác nhận:
   - Không hiển thị mục **Quản trị → Người dùng** và trả 403 nếu truy cập trực tiếp `/users`.
   - Chỉ xem được chi nhánh, hóa đơn, Dashboard và báo cáo thuộc công ty của mình.
   - Khi mở `/receipts/scan`, không cần chọn lại công ty — hệ thống tự gắn công ty của user và chỉ cần chọn chi nhánh.

### 2.2. Quét hóa đơn, Camera & Cắt 4 góc Scanic (`/receipts/scan`)
1. Thử đưa ảnh bill vào bằng các cách: bấm **Chụp ảnh** (kiểm tra modal camera, đổi camera nếu có nhiều ống kính), **Chọn file**, kéo thả hoặc dán `Ctrl+V`.
2. Kiểm tra báo lỗi tiếng Việt khi chọn sai định dạng (VD: `.pdf`, `.txt`) hoặc vượt quá `VISION_MAX_FILE_MB` (mặc định 15 MB).
3. Kiểm tra modal **Căn 4 góc & làm phẳng (Scanic)**:
   - Xác nhận hệ thống tự bắt 4 góc hoặc hiển thị khung mặc định.
   - Thử kéo từng chấm góc để xem kính lúp phóng đại 2.2×, bấm *Xoay 90°*, *Tự tìm viền*, *Toàn ảnh*, rồi bấm **Cắt & làm phẳng**.
   - Xác nhận nút *Ảnh gốc* có thể khôi phục lại ảnh chưa cắt.
4. Chọn chi nhánh, loại chứng từ (`Mua vào` / `Bán ra`), ngôn ngữ và bấm **Bắt đầu quét hóa đơn**.
   - Tải ảnh mới sẽ thay thế phiên đối soát đang chờ; nếu upload hoặc Vision AI lỗi, bản cũ không bị hiển thị nhầm.

### 2.3. Đối soát & xác nhận lưu (`/receipts/review`)
1. So sánh cột trái (**Ảnh gốc** với zoom/xoay 90° và tab **Text gốc**) với cột phải (biểu mẫu).
2. Kiểm tra các trường đặc thù bill Đức: **Nhà cung cấp**, **Mã số thuế**, **Máy bán hàng — Pos**, **Mã nhân viên — Bed**, **Số biên lai — Bon**, các dòng mặt hàng (bấm mở/thu gọn từng dòng), **Giảm giá / Discount-Ticket**, **Tiền khách đưa** và **Tiền thừa** (nhập cả 2 sẽ tự phân loại *Tiền mặt*).
3. Thử chỉnh số lượng/thành tiền sao cho lệch tổng > `0.02` để kiểm tra cảnh báo đối soát tiền/thuế/tiền mặt theo thời gian thực.
4. Thử chọn sẵn Nhà cung cấp (với bill `Mua vào`), Sản phẩm hoặc Nhóm hàng có sẵn; thử thêm/xóa dòng hàng.
5. Bấm **Xác nhận & lưu bill →**, sau đó thử quét lại cùng một ảnh để kiểm tra cảnh báo **bill trùng** (hiển thị link tới bill cũ và khóa nút Lưu cho tới khi tick xác nhận).

### 2.4. Hóa đơn, Dashboard, Báo cáo & Danh mục
1. Mở chi tiết hóa đơn (`/invoices/{id}`): kiểm tra ảnh gốc, thông tin POS, dòng hàng, Text gốc, JSON chi tiết; thử đổi trạng thái sang **Nháp** (`draft`) để xác nhận Dashboard/Báo cáo không tính hóa đơn nháp.
2. Mở Dashboard (`/`) và Báo cáo (`/reports`): thử lọc theo công ty, chi nhánh, khoảng ngày, loại bill, có/không thuế; kiểm tra từng tab **Chi nhánh**, **Nhóm hàng**, **Sản phẩm**, **Thuế**.
3. Kiểm tra CRUD các danh mục: Công ty (`/companies`), Chi nhánh (`/restaurants`), Nhà cung cấp (`/suppliers` — lọc `is_auto_created`), Nhóm hàng (`/categories`), Sản phẩm (`/products` — thêm/xóa alias trực tiếp trên sản phẩm).

## 3. Kiểm tra tự động

Chạy các lệnh sau từ thư mục gốc dự án (dùng PHP 8.4 của Laragon):

```powershell
# Chạy toàn bộ 37 test (633 assertions) trên SQLite in-memory & fake Vision provider
php artisan test

# Build production kiểm tra Vue SFC, Tailwind v4 và tách chunk Scanic
npm run build

# Kiểm tra danh sách toàn bộ route đã đăng ký
php artisan route:list
```

Bộ kiểm thử tự động hiện gồm 6 file test:
- `tests/Feature/AuthAndAuthorizationTest.php` — đăng nhập, đăng ký, khóa tài khoản, cô lập dữ liệu theo công ty, chặn nâng quyền và ẩn thông tin vai trò nội bộ.
- `tests/Feature/Phase3WebTest.php` — luồng web end-to-end (scan → review → confirm → invoices → reports → CRUD danh mục).
- `tests/Feature/ReceiptEngineTest.php` — matching NCC/sản phẩm/alias, `ReceiptMathAudit`, phát hiện trùng, `Discount-Ticket`, rollback transaction, thống kê SQL.
- `tests/Feature/VisionProviderTest.php` — adapter Gemini/OpenAI, JSON Schema, ánh xạ lỗi HTTP/API sang tiếng Việt.
- `tests/Unit/DecimalTest.php` & `tests/Unit/ParsedReceiptDataTest.php` — chuẩn hóa số thập phân Đức/Việt, ngày giờ địa phương, `Pos/Bed/Bon`, thanh toán tiền mặt.

## 4. Lưu ý vận hành hiện tại

- **Chính sách vai trò quản trị:** không thể tạo tài khoản quản trị toàn hệ thống hay thay đổi cột `users.role` qua UI/API; chỉ thực hiện trực tiếp trong MySQL khi cần.
- **Dọn ảnh tạm bỏ dở:** nếu người dùng quét ảnh xong rồi đóng trình duyệt mà không bấm *Bỏ bản quét* hoặc không quét ảnh mới, ảnh riêng tư trong `storage/app/private/receipts` sẽ còn nằm trên ổ đĩa cho đến khi dọn thủ công hoặc bổ sung tác vụ dọn định kỳ.
- **Triển khai production:** nhớ đặt `APP_ENV=production`, `APP_DEBUG=false`, dùng HTTPS, đổi mật khẩu tài khoản mặc định `admin@receipt-hub.test` và bảo vệ tệp `.env`.
