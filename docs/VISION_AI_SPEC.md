# Đặc tả Vision AI & Tiền xử lý ảnh

## 1. Tổng quan pipeline quét hóa đơn

Hệ thống kết hợp **tiền xử lý ảnh ngay trên trình duyệt bằng Scanic (WASM)** với **Vision AI có JSON Schema nghiêm ngặt** ở backend (không sử dụng OCR cổ điển kiểu Tesseract):

1. **Tiền xử lý phía trình duyệt (`resources/js/lib/receiptImageProcessor.js`):**
   - Nạp ảnh chụp/tải lên Canvas (giới hạn cạnh dài 2400px).
   - Dùng **Scanic** (`scanDocument`) tự động nhận diện 4 góc tờ hóa đơn (tối ưu tỷ lệ dọc dài tới `6.5:1` cho *Kassenbon* siêu thị Đức).
   - Người dùng có thể kéo tinh chỉnh 4 góc kèm kính lúp phóng đại 2.2× hoặc xoay 90°, sau đó cắt và làm phẳng phối cảnh (`extractDocument`), thu gọn cạnh dài tối đa 2048px và xuất tệp JPEG (`quality = 0.9`).
2. **Trích xuất phía máy chủ (`app/Services/Vision/`):**
   - `VisionManager` điều phối tới `GeminiVisionReceiptProvider` (mặc định: `gemini-3.5-flash-lite`) hoặc `OpenAiVisionReceiptProvider` (dự phòng: `gpt-4o-mini`) theo `config/vision.php`.
   - Prompt phiên bản **`receipt-v2`** (`ReceiptExtractionPrompt::VERSION`) gửi kèm danh sách danh mục đang có trong DB (lọc theo `scope` tương ứng `buy`/`sell` + `both`) và yêu cầu trả về đúng JSON Schema.

## 2. Cấu trúc JSON đầu ra (`ReceiptExtractionPrompt::schema()`)

```json
{
  "raw_text": "Marktkauf 7302 Wilhelmshaven\nFlutstr. 94\n...",
  "receipt_code": "0010665241026001008060",
  "supplier": {
    "name": "Marktkauf 7302 Wilhelmshaven",
    "address": "Flutstr. 94, 26388 Wilhelmshaven",
    "tax_id": "DE266067317"
  },
  "issued_at": "2026-10-24 14:46:00",
  "currency": "EUR",
  "is_taxable": true,
  "items": [
    {
      "raw_name": "G&G Taschentü",
      "normalized_name": "Taschentücher",
      "category_name": "Đồ gia dụng",
      "category_slug": "do-gia-dung",
      "quantity": "2.000",
      "unit": "pcs",
      "unit_price": "1.65",
      "tax_code": "B",
      "tax_rate": "19.00",
      "line_total": "3.30"
    }
  ],
  "subtotal_net": "60.67",
  "tax_total": "10.27",
  "discount_amount": "5.00",
  "total_amount": "71.14",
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
  }
}
```

### Quy ước kiểu dữ liệu
- Mọi số tiền/số lượng/thuế suất đều là **chuỗi thập phân dùng dấu chấm** (`"4.78"`, `"2.000"`, `"19.00"`), được chuẩn hóa qua `App\Support\Decimal`.
- Giá trị bị che, mờ hoặc không đọc được phải trả về `null` (tuyệt đối không tự bịa số hoặc điền `0`).
- `raw_text` luôn là chuỗi (`string`), giữ nguyên thứ tự dòng, dấu tiếng Đức và dấu tiếng Việt.

## 3. Quy tắc trích xuất chuyên biệt cho *Kassenbon* Đức & bill Việt (`receipt-v2`)

- **Số thập phân & dòng nhân số lượng:** chuyển dấu phẩy Đức `2,39 €` → `"2.39"`; hiểu dòng gộp `1,65 € x 2 = 3,30 B` là `quantity = "2.000"`, `unit_price = "1.65"`, `line_total = "3.30"`. Dòng không có `x N` đặt mặc định `quantity = "1.000"` và `unit_price = line_total`.
- **Làm sạch `raw_name`:** chỉ giữ tên mặt hàng gốc trên bill, loại bỏ các đoạn đơn giá inline, `x N`, thành tiền hoặc mã thuế (`1,65 € x 2`, `4,78 A`). Chuẩn hóa cẩn thận các từ viết tắt Đức (VD: `G&G Eier BDH` → `Eier Bodenhaltung`, `Herz.Eier FLH` → `Eier Freilandhaltung`, `Schlaufentrageta.` → `Schlaufentragetasche`).
- **Tên nhà cung cấp (`supplier.name`):** ưu tiên tên siêu thị/cửa hàng in ở phần đầu bill (VD: `Marktkauf 7302 Wilhelmshaven`) thay vì tên pháp nhân mẹ (`Organträger` như `EDEKA Minden-Hannover`) ở chân bill.
- **Ngày giờ hóa đơn (`issued_at`):** ưu tiên ngày giờ địa phương in ở dòng `Datum Uhrzeit` (`03.12.26 14:46` → `2026-12-03 14:46:00`) thay vì chuỗi timestamp UTC của TSE.
- **Định danh POS & mã bill:**
  - `receipt_code`: ưu tiên mã vạch dài (barcode) in trên bill, sau đó tới TSE / Bon.
  - `tse_info`: tách rõ `pos_terminal` (*Máy bán hàng — Pos*), `cashier_code` (*Mã nhân viên — Bed / Bediener*) và `bon_number` (*Số biên lai — Bon*).
- **Thuế nhiều mức (`MwSt`):** đọc theo bảng chú giải thuế in trên bill (`A`/`AW` thường `7%`, `B`/`BW` thường `19%`), không tự suy đoán nếu bill ghi khác; kiểm tra từng dòng `net + tax = gross` và cộng dồn vào `subtotal_net` và `tax_total`.
- **Giảm giá & Voucher (`Discount-Ticket`):** đưa giá trị `Discount-Ticket` vào `discount_amount` và `payment_details.discount_ticket_amount`, không tạo thành dòng sản phẩm và giữ `total_amount` bằng đúng dòng `SUMME`. Bỏ qua các dòng thông báo tích điểm (như PAYBACK / *rabattfähige Artikel*).
- **Thanh toán (`payment_details.method`):** chuẩn hóa thành `"cash"` (*Bar/Bargeld/Tiền mặt*), `"card"` (*EC/Girocard/Visa/Mastercard/Thẻ*), `"transfer"` (*Überweisung/Chuyển khoản*) hoặc `null`. Khi có cả `cash_given` và `change_amount`, hệ thống tự động nhận diện là `"cash"`.
- **Phân loại nhóm hàng:** ưu tiên tái sử dụng danh mục hiện có phù hợp trong DB; phân loại chính xác mặt hàng phi thực phẩm chịu thuế 7% (như hoa/cây cảnh *Kalanchoe*) thay vì gộp chung vào thực phẩm.

## 4. Xác minh toán học (`ReceiptMathAudit`) & Xử lý lỗi tiếng Việt

Backend không tin tưởng tuyệt đối kết quả AI và luôn chạy kiểm tra 3 phương trình với sai số cho phép **`0.02`**:

1. **Tổng dòng hàng vs Tổng bill:**
   - So sánh `SUM(line_total) - discount_amount` với `total_amount`.
   - Hỗ trợ trường hợp voucher trừ sau `SUMME` (`Discount-Ticket`): khi `discount_amount > 0` và `SUM(line_total)` khớp trực tiếp `total_amount`, coi là hợp lệ và tính số tiền thực thanh toán là `total_amount - discount_amount`.
2. **Tiền trước thuế + Thuế vs Tổng bill:**
   - Kiểm tra `subtotal_net + tax_total` khớp `total_amount` (hoặc khớp `total_amount + discount_amount` nếu thuế tính trên giá sau chiết khấu).
3. **Đối soát tiền mặt (khi có cả tiền khách đưa & tiền thừa):**
   - Kiểm tra `cash_given - |change_amount|` khớp số tiền thực thanh toán.

Nếu bất kỳ phương trình nào lệch quá `0.02`, cờ `has_math_warning = true` và thông báo chi tiết bằng tiếng Việt sẽ hiển thị nổi bật trên trang Review để người dùng kiểm tra lại.

Ngoài ra, cả `GeminiVisionReceiptProvider` và `OpenAiVisionReceiptProvider` đều phân loại lỗi HTTP/kết nối/timeout/JSON hỏng (401/403 sai khóa API, 429 hết hạn mức, 5xx quá tải, timeout mạng...) sang thông báo lỗi **tiếng Việt rõ ràng** trả về thẳng trang Quét hóa đơn.
