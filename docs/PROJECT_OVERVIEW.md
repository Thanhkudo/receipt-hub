# Tổng quan dự án

## 1. Bài toán

Các doanh nghiệp F&B vận hành nhiều công ty và nhiều chi nhánh/nhà hàng tại các địa điểm khác nhau thường phải nhập tay hàng trăm hóa đơn mua nguyên liệu (*Kassenbon* siêu thị Đức như Marktkauf, EDEKA, Metro... hoặc hóa đơn Việt Nam) và hóa đơn bán hàng. Việc nhập thủ công dễ nhầm số lượng, thuế suất nhiều mức (`7%` / `19%`), thiếu truy vết ảnh gốc và khó tổng hợp chi phí theo từng chi nhánh hay nhóm hàng.

**Receipt Hub** giải quyết bài toán này bằng quy trình khép kín: **Chụp/tải ảnh → Tự làm phẳng 4 góc (Scanic) → Trích xuất cấu trúc bằng Vision AI → Đối soát chéo trực quan → Lưu chuẩn hóa vào MySQL → Báo cáo tài chính đa chiều**, có phân quyền cô lập dữ liệu theo từng công ty và ghi nhận đầy đủ người tạo/cập nhật.

## 2. Phạm vi chức năng đã hoàn thiện

### 2.1. Xác thực, phân quyền & kiểm toán người dùng
- Hỗ trợ đăng nhập (`/login`), đăng ký tài khoản gắn công ty (`/register`), đăng xuất và kiểm soát trạng thái kích hoạt tài khoản (`is_active`).
- Cô lập dữ liệu theo công ty: người dùng thuộc công ty chỉ xem, quét, đối soát, quản lý chi nhánh và xem báo cáo thuộc công ty của mình; khi quét bill hệ thống tự động gắn công ty của user, người dùng chỉ cần chọn chi nhánh.
- Tài khoản quản trị toàn hệ thống có quyền xem liên công ty và quản trị tài khoản nhân viên (`/users`). Mọi thay đổi vai trò (`role`) chỉ được thực hiện trực tiếp trong cơ sở dữ liệu, không mở tạo/sửa vai trò qua giao diện hay HTTP request.
- Tất cả 9 bảng dữ liệu đều lưu vết `created_by` và `updated_by` tự động.

### 2.2. Tổ chức & Nhà cung cấp
- Mô hình phân cấp: **Công ty (`companies`) → Chi nhánh / Nhà hàng (`restaurants`) → Hóa đơn (`invoices`)**. Mọi hóa đơn đều gắn với một chi nhánh cụ thể.
- Tách riêng bảng **Nhà cung cấp (`suppliers`)** cho hóa đơn mua vào (`buy`): tự động khớp theo mã số thuế đã chuẩn hóa (`normalized_tax_id`) hoặc tên/slug; tự tạo nhà cung cấp mới khi người dùng xác nhận lưu hóa đơn `buy`. Hóa đơn bán ra (`sell`) chỉ lưu snapshot tên/địa chỉ khách trên `invoices`, không tạo nhà cung cấp.

### 2.3. Chụp ảnh & Làm phẳng hóa đơn trên trình duyệt
- Hỗ trợ 4 cách đưa ảnh vào: chụp trực tiếp bằng camera WebRTC (có chuyển camera trước/sau), camera gốc điện thoại (fallback khi không có HTTPS), tải file / kéo thả, hoặc dán ảnh trực tiếp bằng `Ctrl+V`.
- Tích hợp **Scanic (Rust/WASM)** để tự động nhận diện 4 góc hóa đơn dọc dài, cho phép kéo chỉnh 4 điểm kèm kính lúp phóng đại 2.2×, xoay 90° và cắt làm phẳng phối cảnh trước khi gửi lên Vision AI.

### 2.4. Trích xuất Vision AI & đặc thù *Kassenbon*
- Hỗ trợ driver **Gemini** (mặc định) và **OpenAI**, có thể mở rộng thêm các nhà cung cấp OCR/Vision khác thông qua `ReceiptVisionProviderInterface`.
- Trích xuất đầy đủ: mã bill, nhà cung cấp (ưu tiên tên cửa hàng ở phần đầu thay vì pháp nhân `Organträger` ở chân bill), ngày giờ địa phương, **mã POS (`Pos`), mã nhân viên (`Bed`), số biên lai (`Bon`)**, danh sách dòng hàng, số lượng, đơn giá, ký hiệu & mức thuế (`A/AW 7%`, `B/BW 19%`), `Discount-Ticket`, tiền khách đưa & tiền thừa.
- Lưu nguyên văn `raw_text` và toàn bộ `parsed_payload` trong `invoices.json_params` để đối chiếu kiểm toán.

### 2.5. Đối soát chéo & Chuẩn hóa danh mục
- Màn hình Review hiển thị song song ảnh gốc (thu phóng, xoay 90°), `raw_text` và biểu mẫu chỉnh sửa.
- Tự động đối soát chéo theo thời gian thực: tổng dòng hàng vs tổng bill, `tiền trước thuế + thuế` vs tổng bill (hỗ trợ cả `Discount-Ticket` trừ sau `SUMME`), và `tiền khách đưa − tiền thừa` vs số tiền thực thanh toán.
- Phát hiện nguy cơ hóa đơn trùng theo SHA-256 của ảnh gốc hoặc bộ `(restaurant_id, receipt_code)` kèm ngày/tổng tiền và dẫn link trực tiếp tới hóa đơn cũ.
- Khớp tên trên bill qua **Alias (`product_aliases`) → Sản phẩm (`products`) → Nhóm hàng (`product_categories`)**. Mục mới (`is_auto_created = true`) chỉ được tạo khi người dùng bấm xác nhận lưu, không tự ghi khi mới quét.

### 2.6. Quản lý hóa đơn, Dashboard & Báo cáo
- Phân loại hóa đơn theo 2 chiều độc lập: hướng chứng từ (`buy` / `sell`) và tình trạng thuế (`is_taxable = true/false`).
- Danh sách hóa đơn lọc theo công ty, chi nhánh, loại, thuế, nhà cung cấp, khoảng ngày, từ khóa; hỗ trợ đổi trạng thái `draft` / `confirmed` và xóa mềm (`deleted_at`).
- Dashboard (`/`) và Báo cáo (`/reports`) thống kê tổng mua, tổng bán, chênh lệch `sell - buy`, số bill, tỷ lệ có thuế, xu hướng theo thời gian và phân rã theo 4 góc nhìn: Chi nhánh, Nhóm hàng, Sản phẩm, Thuế (tách có thuế / không thuế và các mức thuế suất).

## 3. Quy tắc dữ liệu cốt lõi

- **Độ chính xác tiền tệ:** mọi khoản tiền và số lượng dùng kiểu `DECIMAL` (`DECIMAL(12,2)` và `DECIMAL(10,3)`), tuyệt đối không dùng `FLOAT`.
- **Phạm vi báo cáo:** Dashboard và báo cáo chỉ tổng hợp hóa đơn có `status = confirmed` và chưa bị xóa mềm (`deleted_at IS NULL`).
- **Đa tiền tệ:** khi có nhiều loại tiền (`EUR`, `VND`, `USD`...), hệ thống nhóm và hiển thị tổng riêng từng loại tiền, mặc định ưu tiên loại tiền của hóa đơn mới nhất, không cộng gộp giữa các đơn vị tiền khác nhau.
- **Thuế suất minh bạch:** tỷ lệ thuế chỉ lấy từ chú giải trên bill hoặc xác nhận của người dùng tại Review; không tự áp đồng loạt một mức thuế cho hóa đơn có nhiều mức thuế suất.
- **Tính toàn vẹn văn bản gốc:** `invoices.json_params.raw_text` là bằng chứng đối chiếu nguyên bản; thao tác sửa ở bước Review chỉ thay đổi dữ liệu chuẩn hóa, không ghi đè `raw_text`.
- **Bảo vệ ảnh chứng từ:** ảnh gốc lưu trên disk `local` riêng tư (`storage/app/private/receipts`), phục vụ qua route có xác thực và kiểm tra quyền sở hữu công ty.

## 4. Ranh giới giai đoạn

Hệ thống đã hoàn thiện đầy đủ phạm vi MVP mở rộng (Phase 1 → Phase 4: nền tảng, Vision engine, giao diện, xác thực/phân quyền theo công ty, quản lý nhà cung cấp, chụp ảnh + cắt 4 góc Scanic và tối ưu hiệu năng). Các tính năng mở rộng như quản lý tồn kho theo chi nhánh, quét hàng loạt qua Queue, xuất sổ kế toán Excel/DATEV và tích hợp thêm API OCR chuyên biệt được định nghĩa tại [ROADMAP.md](ROADMAP.md).
