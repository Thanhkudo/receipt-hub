# Luồng giao diện người dùng

Toàn bộ giao diện xây dựng bằng Inertia.js v2 + Vue 3.5 + Tailwind CSS v4, hỗ trợ thao tác mượt trên cả máy tính và điện thoại di động. Các trang Vue được tách chunk độc lập (lazy-load) để tối ưu tốc độ tải trang.

## 1. Sơ đồ luồng chính: Đăng nhập → Quét → Đối soát → Lưu

```mermaid
flowchart LR
  L[Đăng nhập / Đăng ký] --> S[Quét bill: Camera / File / Ctrl+V]
  S --> E[Scanic: Căn 4 góc & làm phẳng]
  E --> V[Vision AI trích xuất JSON + raw_text]
  V --> R[Đối soát 2 cột: Ảnh/Text + Form + Cảnh báo]
  R --> C{Cảnh báo trùng hoặc lệch tiền?}
  C -->|Có| F[Kiểm tra, sửa dòng hàng / NCC / số tiền]
  C -->|Không| K[Xác nhận & lưu DB]
  F --> K
  K --> D[Chi tiết hóa đơn & Cập nhật Dashboard/Báo cáo]
```

## 2. Xác thực tài khoản (`/login`, `/register`)

- **`/login`:** đăng nhập bằng email & mật khẩu, có tùy chọn ghi nhớ đăng nhập. Hiển thị lỗi tiếng Việt rõ ràng khi sai thông tin hoặc tài khoản đã bị khóa.
- **`/register`:** tạo tài khoản mới và chọn công ty trực thuộc (danh sách chỉ hiển thị các công ty đang hoạt động). Tài khoản mới tự động mang phạm vi truy cập theo công ty đã chọn.
- **Đăng xuất & thanh điều hướng (`AppLayout.vue`):** hiển thị tên người dùng, phạm vi công ty hiện tại và nút đăng xuất ở cả sidebar và thanh đầu trang; menu **Quản trị → Người dùng** chỉ xuất hiện với tài khoản có toàn quyền hệ thống (`has_global_access`) và không để lộ thuật ngữ vai trò nội bộ trên giao diện.

## 3. Quét hóa đơn mới (`/receipts/scan`)

Giao diện thiết kế dạng **Scanner Studio 2 cột** kèm thanh tiến trình 3 bước (*1. Chụp/Tải ảnh → 2. AI phân tích → 3. Đối soát & Lưu*):

- **Cột trái — Khung ảnh & thu nhận ảnh:**
  - 4 cách đưa ảnh vào: **Chụp ảnh trực tiếp** (`CameraCaptureModal`), **Tải file**, **Kéo thả (Drag & Drop)** và **Dán nhanh `Ctrl+V`**.
  - Kiểm tra ngay phía trình duyệt định dạng (`JPG`/`PNG`/`WebP`), tệp rỗng, ảnh hỏng và giới hạn dung lượng (mặc định 15 MB) kèm cảnh báo tiếng Việt chi tiết.
  - **`CameraCaptureModal.vue`:** mở camera trực tiếp bằng WebRTC ưu tiên camera sau độ phân giải cao, cho phép chuyển ống kính trước/sau, nén cạnh dài tối đa 2048px, xem lại ảnh chụp rồi chọn *Cắt 4 góc & làm phẳng* hoặc *Dùng ảnh thô*. Nếu trình duyệt di động không chạy trên HTTPS, hệ thống tự fallback sang camera gốc (`capture="environment"`).
  - **`ReceiptEnhancerModal.vue`:** tự động mở khi bật tùy chọn *Tự mở cắt 4 góc & làm phẳng* (hoặc bấm nút mở lại bất kỳ lúc nào từ ảnh gốc). Sử dụng **Scanic** để tự bắt 4 góc, hỗ trợ kéo 4 chấm tròn kèm **kính lúp phóng đại 2.2×**, phím mũi tên tinh chỉnh, nút *Xoay 90°*, *Tự tìm viền* và *Toàn ảnh*, sau đó cắt & làm phẳng phối cảnh. Người dùng luôn có nút quay về *Ảnh gốc*.
  - Hiệu ứng tia quét (scan beam) trực quan trong lúc Vision AI đang xử lý.
- **Cột phải — Thiết lập lần quét:**
  - Chọn loại chứng từ (*Mua vào* / *Bán ra*) và ngôn ngữ bill (*Tiếng Đức* / *Tiếng Việt* / *Tự động*).
  - **Tự động nhận công ty:** tài khoản gắn cố định công ty không cần chọn lại công ty (tên công ty hiển thị dạng nhãn gọn ngay cạnh mục Chi nhánh), chỉ cần chọn chi nhánh/nhà hàng. Tài khoản toàn quyền có thêm ô chọn Công ty.
  - Tự lưu lựa chọn gần nhất vào `localStorage` (`company_id`, `restaurant_id`, `type`, `language`, `autoEnhance`).
  - Nút *Tiếp tục bill đang đối soát* xuất hiện ở góc phải khi còn phiên quét chưa lưu.

## 4. Đối soát & xác nhận hóa đơn (`/receipts/review`)

Giao diện 2 cột (cột trái sticky trên màn hình lớn):

- **Cột trái — Bằng chứng gốc:** chuyển đổi qua lại giữa tab **Ảnh gốc** (thu phóng 50%–300%, xoay 90°) và tab **Text gốc** (`raw_text` nguyên văn AI đọc được).
- **Cột phải — Biểu mẫu chỉnh sửa & đối soát:**
  - **Cảnh báo thông minh:** thanh cảnh báo **bill trùng** (dẫn link thẳng tới bill cũ, bắt buộc tick xác nhận *vẫn muốn lưu* trước khi mở khóa nút Lưu), thanh cảnh báo **đối soát tiền/thuế/tiền mặt theo thời gian thực** và khung gom lỗi validate (tự động mở rộng những dòng hàng bị lỗi).
  - **Thông tin hóa đơn:** chọn nhanh nhà cung cấp có sẵn (chỉ hiển thị với bill *Mua vào*) kèm badge *Đã khớp NCC* / *Nhà cung cấp mới*; chỉnh tên, địa chỉ, mã số thuế, mã bill, ngày giờ, phương thức thanh toán, checkbox *Bill có thuế*, và nhóm 3 trường POS đặc thù (**Máy bán hàng — Pos**, **Mã nhân viên — Bed**, **Số biên lai — Bon**).
  - **Mặt hàng / món ăn:** danh sách dạng accordion thu gọn gọn gàng (bấm từng dòng hoặc *Mở tất cả* để sửa chi tiết), hiển thị badge *Mới* / *Lỗi*, cho phép chọn nhanh sản phẩm hoặc nhóm hàng có sẵn, thêm dòng mới hoặc xóa dòng.
  - **Tổng kết thanh toán:** chỉnh tiền trước thuế, thuế, giảm giá, tổng `SUMME`, **tiền thanh toán (khách đưa)** và **tiền thừa (trả lại)**. Khi nhập cả tiền khách đưa & tiền thừa, hệ thống tự động phân loại phương thức thanh toán là *Tiền mặt* và tính số tiền thực trả theo thời gian thực.
  - Nút **Bỏ bản quét** (xóa ảnh tạm & hủy phiên) và **Xác nhận & lưu bill →**.

## 5. Quản lý hóa đơn (`/invoices`, `/invoices/{id}`)

- **Danh sách (`/invoices`):** lọc theo công ty (nếu có toàn quyền), chi nhánh, loại (`buy`/`sell`), thuế, nhà cung cấp, khoảng ngày và từ khóa tìm kiếm; phân trang gọn gàng, hiển thị rõ trạng thái `confirmed` / `draft` và cảnh báo toán học (nếu có).
- **Chi tiết (`/invoices/{id}`):** hiển thị ảnh chứng từ gốc (tải riêng tư kèm cache), thông tin POS (`Pos / Bed / Bon`), nhà cung cấp, bảng dòng hàng, bảng tổng kết tiền/thuế, tab **Text gốc** và **JSON chi tiết**, cho phép chuyển trạng thái `Nháp` / `Đã xác nhận`, cập nhật ghi chú hoặc xóa mềm hóa đơn.

## 6. Dashboard (`/`) & Báo cáo (`/reports`)

- **Dashboard (`/`):** hiển thị KPI theo từng đơn vị tiền tệ (`Tổng mua`, `Tổng bán`, `Chênh lệch sell - buy`, `Số bill`, `Tỷ lệ có thuế`), bộ lọc nhanh (`FilterBar`), biểu đồ xu hướng (`TrendChart`) và danh sách hóa đơn gần nhất.
- **Báo cáo (`/reports`):** dùng chung một bộ lọc toàn cục (`date_from`, `date_to`, `company_id`, `restaurant_id`, `type`, `is_taxable`) cho 4 góc nhìn phân tích: **Chi nhánh**, **Nhóm hàng**, **Sản phẩm**, và **Thuế (có thuế/không thuế & từng mức thuế suất)**; hiển thị trạng thái trống rõ ràng khi chưa có dữ liệu.

## 7. Danh mục & Quản trị người dùng

- **Công ty (`/companies`):** xem/quản lý công ty (tài khoản công ty chỉ xem được công ty mình; tài khoản toàn quyền tạo/sửa/xóa công ty).
- **Chi nhánh (`/restaurants`):** CRUD nhà hàng/chi nhánh gắn theo công ty được phép truy cập.
- **Nhà cung cấp (`/suppliers`):** tìm kiếm, lọc `is_auto_created` để kế toán rà soát các NCC AI tự tạo từ hóa đơn mua vào, thêm/sửa/xóa NCC.
- **Nhóm hàng (`/categories`) & Sản phẩm (`/products`):** CRUD danh mục/sản phẩm, lọc mục `is_auto_created`, quản lý trực tiếp danh sách tên viết tắt (**alias**) ngay trên từng sản phẩm.
- **Quản lý người dùng (`/users`):** chỉ hiển thị cho tài khoản có toàn quyền hệ thống; hỗ trợ tìm kiếm theo tên/email, lọc theo công ty, xem thống kê tài khoản hoạt động/đã khóa, thêm/sửa/khóa/xóa tài khoản nhân viên công ty (không hiển thị tài khoản toàn quyền trong danh sách).
