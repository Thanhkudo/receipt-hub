<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\HelpGuide;
use Illuminate\Database\Seeder;

/**
 * Seeder khởi tạo đầy đủ tài liệu hướng dẫn sử dụng có hình minh họa cho toàn bộ 18 màn hình của Receipt Hub
 * (gồm 2 màn hình Đăng nhập/Đăng ký và 16 màn hình vận hành, báo cáo, danh mục, phân quyền và quản trị).
 * Mỗi hướng dẫn gồm 3 phần chuẩn: Mô tả chung (+ ảnh minh họa), Hướng dẫn thao tác từng bước, và Lưu ý để hoạt động đúng luồng.
 */
class HelpGuideSeeder extends Seeder
{
    /**
     * Tạo hoặc cập nhật bộ hướng dẫn chuẩn cho tất cả URL trong hệ thống (an toàn khi chạy lặp lại).
     */
    public function run(): void
    {
        foreach (self::definitions() as $guide) {
            HelpGuide::query()->updateOrCreate(
                ['url_pattern' => HelpGuide::normalizeUrlPattern($guide['url_pattern'])],
                [
                    'title' => $guide['title'],
                    'summary' => $guide['summary'],
                    'content' => $guide['content'],
                    'is_active' => true,
                    'sort_order' => $guide['sort_order'],
                ],
            );
        }

        HelpGuide::clearCache();
    }

    /**
     * Tự động bổ sung hướng dẫn mặc định chỉ cho những màn hình còn thiếu trong DB (không ghi đè bài đã chỉnh sửa).
     *
     * @return list<string> Danh sách URL vừa được bổ sung.
     */
    public static function seedMissing(): array
    {
        $existing = HelpGuide::query()
            ->pluck('url_pattern')
            ->map(static fn (string $pattern): string => HelpGuide::normalizeUrlPattern($pattern))
            ->flip()
            ->all();

        $created = [];
        foreach (self::definitions() as $guide) {
            $pattern = HelpGuide::normalizeUrlPattern($guide['url_pattern']);
            if (isset($existing[$pattern])) {
                continue;
            }

            HelpGuide::query()->create([
                'url_pattern' => $pattern,
                'title' => $guide['title'],
                'summary' => $guide['summary'],
                'content' => $guide['content'],
                'is_active' => true,
                'sort_order' => $guide['sort_order'],
            ]);

            $created[] = $pattern;
        }

        if ($created !== []) {
            HelpGuide::clearCache();
        }

        return $created;
    }

    /**
     * Trả về danh sách đầy đủ toàn bộ 18 bộ dữ liệu hướng dẫn mẫu theo màn hình.
     *
     * @return list<array{url_pattern: string, title: string, summary: string, sort_order: int, content: string}>
     */
    public static function definitions(): array
    {
        return [
            [
                'url_pattern' => '/login',
                'title' => 'Hướng dẫn Đăng nhập hệ thống',
                'summary' => 'Cách đăng nhập bằng tài khoản công ty, ghi nhớ phiên làm việc, điều hướng tự động theo vai trò và điền nhanh tài khoản dùng thử.',
                'sort_order' => 5,
                'content' => <<<'MD'
## 1. Mô tả chung
Màn hình **Đăng nhập** là cổng truy cập vào hệ thống Receipt Hub. Mỗi tài khoản sau khi đăng nhập sẽ tự động áp dụng đúng phạm vi **Công ty**, **Vai trò phân quyền** và **Chi nhánh mặc định** để dữ liệu hóa đơn và báo cáo luôn tách biệt an toàn.

![Sơ đồ màn hình đăng nhập, ghi nhớ phiên làm việc và điền nhanh tài khoản dùng thử](/images/guides/login.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Nhập thông tin đăng nhập:** Điền địa chỉ **Email** và **Mật khẩu** được cấp (có thể bấm **Hiện mật khẩu** để kiểm tra tránh gõ nhầm).
2. **Chọn ghi nhớ phiên (tùy chọn):** Tích chọn **Ghi nhớ đăng nhập trên thiết bị này** nếu bạn dùng máy tính hoặc điện thoại cá nhân để không phải nhập lại mỗi lần mở trình duyệt.
3. **Vào hệ thống:** Bấm **Đăng nhập** — hệ thống tự chuyển ngay về trang đầu tiên mà vai trò của bạn có quyền truy cập (thường là **Dashboard**, hoặc **Quét hóa đơn mới** / **Hóa đơn** nếu vai trò chỉ phục vụ nhập liệu).
4. **Trải nghiệm nhanh bằng tài khoản mẫu:** Ở khung **Tài khoản dùng thử**, bấm nút **Điền nhanh** rồi bấm **Đăng nhập** để dùng thử ngay dữ liệu mẫu.
5. **Chưa có tài khoản:** Bấm liên kết **Đăng ký ngay** ở cuối thẻ để tự tạo tài khoản nhân viên gắn công ty và chi nhánh.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Nếu hệ thống báo **Tài khoản này đang bị khóa** hoặc không đủ quyền truy cập do vai trò đang bị tạm dừng, hãy liên hệ quản trị viên để kích hoạt lại tài khoản hoặc vai trò của bạn.

> Mẹo: Không nên bật **Ghi nhớ đăng nhập** khi dùng máy tính công cộng hoặc thiết bị dùng chung nhiều nhân viên; luôn bấm nút **Đăng xuất** sau khi kết thúc ca làm việc.
MD,
            ],
            [
                'url_pattern' => '/register',
                'title' => 'Hướng dẫn Đăng ký tài khoản mới',
                'summary' => 'Tự tạo tài khoản nhân viên gắn với công ty & chi nhánh có sẵn, hoặc khởi tạo ngay công ty mới kèm chi nhánh đầu tiên và vai trò phù hợp.',
                'sort_order' => 8,
                'content' => <<<'MD'
## 1. Mô tả chung
Màn hình **Đăng ký tài khoản** hỗ trợ 2 chế độ linh hoạt: tham gia một **Công ty có sẵn** (kèm chọn **Chi nhánh làm việc**) hoặc **Tạo công ty mới** cùng chi nhánh đầu tiên ngay trong một bước. Hệ thống tự động gán vai trò phân quyền phù hợp với từng chế độ.

![Sơ đồ 3 bước đăng ký tài khoản theo chế độ Công ty có sẵn hoặc Tạo công ty mới](/images/guides/register.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Điền thông tin cá nhân:** Nhập **Họ và tên**, **Email** và đặt **Mật khẩu** (tối thiểu 8 ký tự) kèm **Xác nhận mật khẩu**.
2. **Chọn chế độ Công ty:**
   - **Công ty có sẵn:** Chọn **Công ty** chủ quản trong danh sách, sau đó chọn **Chi nhánh làm việc** của bạn. Tài khoản sẽ tự động được gán vai trò mặc định **Nhân viên nhập bill** tại đúng chi nhánh đã chọn.
   - **Tạo công ty mới:** Nhập **Tên công ty mới**, tùy chọn thêm **Mã nội bộ**, **Mã số thuế** và điền thêm **Chi nhánh đầu tiên** + **Địa chỉ chi nhánh**. Tài khoản sẽ tự động được gán vai trò **Quản lý công ty** cho toàn bộ chi nhánh thuộc công ty mới.
3. **Hoàn tất đăng ký:** Bấm **Đăng ký & vào hệ thống** — tài khoản sẽ được tự động đăng nhập và chuyển thẳng vào hệ thống.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: **Chi nhánh làm việc** bạn chọn lúc đăng ký được lưu làm **chi nhánh mặc định** (tự chọn sẵn khi mở màn hình **Quét hóa đơn mới**) và tự động gắn vào phạm vi chi nhánh được phép truy cập của bạn.

> Lưu ý: Nếu bạn đăng ký vào công ty có sẵn và cần xem thêm **Báo cáo**, **Danh mục** hoặc nhiều chi nhánh khác, hãy nhờ quản trị viên điều chỉnh vai trò và phân công thêm chi nhánh tại màn hình **Quản lý người dùng**.
MD,
            ],
            [
                'url_pattern' => '/',
                'title' => 'Hướng dẫn Tổng quan tài chính (Dashboard)',
                'summary' => 'Nắm nhanh bức tranh dòng tiền bán ra, mua vào, chênh lệch, cơ cấu thuế và các lối tắt vận hành theo đúng phạm vi vai trò.',
                'sort_order' => 10,
                'content' => <<<'MD'
## 1. Mô tả chung
Màn hình **Dashboard** là trung tâm điều hành giúp bạn xem nhanh tổng doanh thu bán ra, tổng chi mua vào, mức chênh lệch, tỷ lệ hóa đơn có thuế và danh sách chứng từ mới nhất trong đúng **phạm vi dữ liệu 3 tầng** của vai trò (*Toàn công ty*, *Chi nhánh được gán*, hoặc *Chỉ hóa đơn tự tạo*).

![Sơ đồ bố cục và 4 khu vực chính trên màn hình Dashboard](/images/guides/dashboard.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Dùng dải thao tác nhanh trên cùng:** Chọn ngay **Quét hóa đơn**, **Hóa đơn**, **Báo cáo** hoặc **Danh mục** mà không cần tìm trong menu (hệ thống tự động ẩn những lối tắt mà vai trò của bạn không có quyền).
2. **Chọn phạm vi thời gian & đơn vị:** Bấm nhanh các thẻ **Hôm nay**, **7 ngày qua**, **Tháng này**, **Tháng trước**, **Năm nay** hoặc chọn Công ty, Chi nhánh, Loại bill, Thuế, Tiền tệ — dữ liệu sẽ tự cập nhật ngay.
3. **Xem chi tiết biểu đồ dòng tiền:** Chuyển qua lại giữa chế độ **Đường** và **Cột**; di chuột (hoặc chạm trên điện thoại) vào từng mốc để xem số tiền **Bán ra**, **Mua vào** và **Chênh lệch**.
4. **Mở nhanh hóa đơn mới nhất:** Ở bảng **Hóa đơn gần đây**, bấm trực tiếp vào bất kỳ dòng nào để mở trang chi tiết chứng từ (khi vai trò có quyền xem hóa đơn).
5. **Nhảy trang siêu nhanh bằng bàn phím:** Nhấn `Ctrl+K` để tìm tên trang được phép truy cập hoặc nhập mã hóa đơn rồi nhấn `Enter`.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: 4 thẻ KPI và biểu đồ chỉ tổng hợp các hóa đơn ở trạng thái **Đã xác nhận** nằm trong phạm vi dữ liệu của bạn. Hóa đơn đang ở trạng thái **Nháp** hoặc đã xóa mềm sẽ không được cộng vào số liệu tài chính.

> Mẹo: Nếu hệ thống có hóa đơn ở nhiều loại tiền tệ khác nhau (VD: `EUR` và `VND`), hãy bấm vào thẻ **Tổng theo tiền tệ** để chuyển góc nhìn riêng cho từng loại tiền, tránh cộng dồn lệch tỷ giá.
MD,
            ],
            [
                'url_pattern' => '/reports',
                'title' => 'Hướng dẫn Báo cáo & Thống kê đa chiều',
                'summary' => 'Phân tích chi phí và doanh thu theo thời gian, chi nhánh, nhà cung cấp, nhóm hàng, sản phẩm và từng mức thuế suất theo đúng phạm vi vai trò.',
                'sort_order' => 20,
                'content' => <<<'MD'
## 1. Mô tả chung
Trang **Báo cáo & thống kê** giúp đối chiếu hiệu quả kinh doanh theo ngày hoặc theo tháng, đồng thời bóc tách số liệu theo 5 chiều: **Chi nhánh**, **Nhà cung cấp**, **Nhóm hàng**, **Sản phẩm** và **Mức thuế**. Toàn bộ số liệu và danh sách chi nhánh đều tự động giới hạn theo phạm vi dữ liệu của vai trò (*Toàn công ty*, *Chi nhánh được gán* hoặc *Chỉ hóa đơn tự tạo*).

![Sơ đồ biểu đồ xu hướng và 5 góc nhìn phân tích đa chiều trên trang Báo cáo](/images/guides/reports.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Thiết lập bộ lọc chung:** Chọn khoảng ngày (hoặc bấm mốc chọn nhanh), Công ty, Chi nhánh, Loại bill, Thuế và Tiền tệ. Toàn bộ biểu đồ và 5 tab bên dưới đều dùng chung một bộ lọc này.
2. **Theo dõi xu hướng:** Ở khối **Xu hướng mua và bán**, chuyển đổi giữa **Theo ngày** / **Theo tháng** và giữa dạng **Đường** / **Cột**.
3. **Khám phá 5 tab phân tích:** Bấm lần lượt các tab **Chi nhánh**, **Nhà cung cấp**, **Nhóm hàng**, **Sản phẩm**, **Theo thuế** (mỗi tab hiển thị sẵn số lượng dòng dữ liệu).
4. **Tìm nhanh trong bảng dài:** Gõ từ khóa vào ô **Lọc nhanh trong bảng** để khoanh vùng ngay một mặt hàng, chi nhánh hoặc nhà cung cấp cụ thể.
5. **Đi sâu về hóa đơn gốc:** Ở tab **Chi nhánh** hoặc **Nhà cung cấp**, bấm trực tiếp vào dòng dữ liệu để nhảy sang danh sách hóa đơn đã lọc sẵn theo đơn vị đó (khi vai trò có quyền xem hóa đơn).

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Số liệu **Tổng bán ra / Mua vào** ở 4 thẻ KPI dùng **Tiền thực trả** (đã trừ voucher/Discount-Ticket sau tổng), còn tab **Nhóm hàng** và **Sản phẩm** tính theo **giá trị dòng hàng trước voucher sau tổng**.

> Mẹo: Nếu thấy cùng một mặt hàng bị tách thành nhiều dòng trong tab **Sản phẩm**, hãy vào trang **Sản phẩm** để gộp tên viết tắt (**Alias**) giúp báo cáo gom chính xác hơn.
MD,
            ],
            [
                'url_pattern' => '/receipts/scan',
                'title' => 'Hướng dẫn Quét hóa đơn mới',
                'summary' => 'Tải ảnh, chụp trực tiếp hoặc dán Ctrl+V để AI tự động trích xuất mặt hàng, thuế, nhà cung cấp và thông tin Pos/Bed/Bon.',
                'sort_order' => 30,
                'content' => <<<'MD'
## 1. Mô tả chung
Màn hình **Quét hóa đơn** là bước đầu tiên trong quy trình 3 bước (**Chụp/Tải ảnh → AI phân tích → Đối soát & Lưu**). Hệ thống hỗ trợ tốt cả hóa đơn siêu thị Đức (*Kassenbon* như Marktkauf, EDEKA, REWE...) lẫn hóa đơn tiếng Việt.

![Quy trình 3 bước đưa ảnh hóa đơn vào, chọn ngữ cảnh và gửi AI phân tích](/images/guides/receipts-scan.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Đưa ảnh hóa đơn vào khung:** Chọn 1 trong 3 cách:
   - Bấm **Chụp ảnh bill** để mở camera (trên điện thoại đặt tờ bill phẳng, đủ sáng, căn thẳng 4 mép).
   - Bấm **Tải ảnh từ máy** hoặc kéo thả tệp `JPG`, `PNG`, `WebP` (tối đa 15 MB) vào vùng quét.
   - Copy ảnh bill rồi nhấn `Ctrl+V` để dán trực tiếp.
2. **Chọn loại chứng từ:** Chọn **Mua vào** (nhập nguyên liệu/chi phí) hoặc **Bán ra** (hóa đơn bán khách).
3. **Kiểm tra Chi nhánh / nhà hàng:** Hệ thống tự lấy sẵn công ty và **tự động chọn sẵn chi nhánh mặc định** của nhân viên đang đăng nhập (có nhãn `✓ Chi nhánh của bạn`). Nếu vai trò giới hạn theo chi nhánh, danh sách chỉ hiển thị đúng các chi nhánh bạn được phân công.
4. **Chọn ngôn ngữ trên bill:** Chọn **Tiếng Đức**, **Tiếng Việt** hoặc **Tự động** rồi bấm **Bắt đầu quét hóa đơn** (hoặc dùng thanh quét nổi ở đáy màn hình trên điện thoại, hay nhấn `Ctrl+Enter` trên máy tính).

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Sau khi quét xong, dữ liệu **chưa được lưu vào cơ sở dữ liệu** mà nằm ở trạng thái chờ đối soát. Bạn bắt buộc phải kiểm tra và bấm **Xác nhận & lưu bill** ở bước tiếp theo (nếu vai trò không có quyền xem danh sách hóa đơn, sau khi lưu xong hệ thống sẽ đưa thẳng về lại màn hình Quét để quét tiếp).

> Lưu ý: Nếu công ty hoặc tài khoản của bạn chưa có chi nhánh đang hoạt động nào được phân công, nút quét sẽ bị khóa — hãy bổ sung tại mục **Chi nhánh** hoặc nhờ quản trị viên phân công chi nhánh tại mục **Người dùng**.

> Mẹo: Bạn có thể quét liên tiếp tối đa **5 hóa đơn chờ đối soát** trong cùng một phiên làm việc mà không bị ghi đè bản cũ. Để chụp trực tiếp bằng camera trên điện thoại, trang web cần truy cập qua kết nối **HTTPS**.
MD,
            ],
            [
                'url_pattern' => '/receipts/review',
                'title' => 'Hướng dẫn Đối soát & Lưu hóa đơn',
                'summary' => 'So sánh song song ảnh gốc với dữ liệu AI bóc tách, giữ nguyên tên gốc trên bill, xử lý voucher Discount-Ticket và xác nhận lưu chính thức.',
                'sort_order' => 40,
                'content' => <<<'MD'
## 1. Mô tả chung
Màn hình **Đối soát hóa đơn** chia làm 2 cột song song: cột trái giữ **Bằng chứng gốc** (ảnh có thu phóng/xoay và text OCR), cột phải cho phép bạn rà soát, sửa sai lệch và xác nhận lưu hóa đơn vào hệ thống.

![Sơ đồ màn hình đối soát song song giữa ảnh hóa đơn gốc và biểu mẫu chỉnh sửa](/images/guides/receipts-review.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Mở và phóng to ảnh gốc:** Dùng các nút `−`, `＋`, **↻ Xoay** để đọc rõ các dòng chữ nhỏ (bấm vào số `%` để đưa về `100%`). Chuyển sang tab **Text gốc** nếu muốn xem nguyên văn chữ AI đọc được.
2. **Kiểm tra thông tin chung:** Đối chiếu **Nhà cung cấp** (với bill Mua vào, có thể chọn NCC có sẵn hoặc để hệ thống tự khớp/tạo mới), **Mã bill**, **Ngày giờ**, **Thuế** và bộ 3 mã **Pos / Bed / Bon**.
3. **Rà soát từng dòng mặt hàng:** Hệ thống giữ nguyên **tên sản phẩm in trên bill** để dễ đối chiếu chứng từ; bấm vào một dòng nếu cần chỉnh **SL / Đơn giá / Thuế % / Thành tiền** hoặc chọn khớp với **Sản phẩm / Nhóm hàng** đã chuẩn hóa. Khi sửa SL hoặc đơn giá, bấm **Tính SL × Đơn giá** để cập nhật nhanh thành tiền.
4. **Kiểm tra tổng kết thanh toán:** Đối chiếu **Tiền trước thuế**, **Tiền thuế**, **Giảm giá**, **Tổng trên bill**, **Tiền khách đưa** và **Tiền thừa**. Nếu tổng bill lệch do gõ nhầm, có thể bấm **Khớp theo dòng hàng**.
5. **Xác nhận lưu:** Khi thanh dính ở cuối màn hình báo **✓ Khớp số liệu**, bấm **Xác nhận & lưu bill →** (hoặc nhấn `Ctrl+Enter`).

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý về Discount-Ticket / Voucher: Nếu phiếu giảm giá nằm **bên dưới dòng SUMME** (trừ vào tiền thực trả nhưng không làm giảm dòng SUMME), hãy chọn vị trí giảm giá là **Sau dòng tổng (voucher trừ thêm)**.

> Lưu ý về hóa đơn trùng: Nếu hệ thống hiện cảnh báo **⚠ Có thể là bill trùng**, nút lưu sẽ tạm khóa cho tới khi bạn mở kiểm tra bill cũ và tích chọn **Tôi đã kiểm tra bill cũ và vẫn muốn lưu bản này**.

> Mẹo: Khi có nhiều bill đang chờ ở dải **Đang chờ đối soát** phía trên, bạn có thể chuyển qua lại từng bill hoặc bấm **Bỏ bản quét** ở góc trên phải để hủy và xóa ảnh tạm của bill hiện tại.
MD,
            ],
            [
                'url_pattern' => '/invoices',
                'title' => 'Hướng dẫn Tra cứu & Quản lý Hóa đơn',
                'summary' => 'Tìm kiếm nhanh hóa đơn theo mã/mặt hàng, dùng thẻ lọc 1 chạm và bộ lọc nâng cao theo đúng phạm vi công ty, chi nhánh hoặc hóa đơn tự tạo.',
                'sort_order' => 50,
                'content' => <<<'MD'
## 1. Mô tả chung
Màn hình **Hóa đơn** lưu trữ toàn bộ chứng từ mua vào và bán ra đã xác nhận (hoặc đang để Nháp) thuộc đúng **phạm vi dữ liệu** của vai trò (*Toàn công ty*, *Chi nhánh được gán* hoặc *Chỉ hóa đơn tự tạo*), hỗ trợ tìm nhanh, lọc đa tiêu chí và mở xem chứng từ gốc tức thì.

![Sơ đồ thanh tìm kiếm, thẻ lọc nhanh 1 chạm và bảng danh sách hóa đơn](/images/guides/invoices-index.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Tìm kiếm nhanh:** Gõ mã bill, số hóa đơn hoặc tên mặt hàng vào ô tìm kiếm trên cùng rồi nhấn `Enter` (hoặc bấm **Tìm kiếm**).
2. **Dùng thẻ lọc 1 chạm:** Bấm trực tiếp các nút pill **Mua vào**, **Bán ra**, **Có thuế**, **Không thuế**, **Đã xác nhận**, **Nháp**, **Hôm nay**, **7 ngày**, **Tháng này** để thu hẹp danh sách ngay lập tức (bấm lại thẻ đang chọn để bỏ lọc).
3. **Mở bộ lọc nâng cao:** Bấm **Lọc nâng cao** để lọc sâu hơn theo **Nhà cung cấp**, **Công ty**, **Chi nhánh** hoặc khoảng **Từ ngày – Đến ngày** tùy ý.
4. **Mở chi tiết chứng từ:** Bấm trực tiếp vào bất kỳ dòng hóa đơn nào trong bảng (hoặc thẻ trên điện thoại) để chuyển sang màn hình xem ảnh gốc và chi tiết mặt hàng.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Những hóa đơn có nhãn vàng **⚠ Lệch tiền** là các bill có chênh lệch giữa tổng dòng hàng và tổng trên bill tại thời điểm lưu — nên mở kiểm tra lại ghi chú đối soát trước khi chốt sổ.

> Mẹo: Cột tiền hiển thị 2 dòng: dòng nhỏ phía trên là **Tổng trên bill (SUMME)**, dòng đậm màu xanh bên dưới là **Tiền thực trả** sau khi trừ voucher/Discount-Ticket. Các nút **Xem báo cáo** và **Quét bill mới** ở góc trên sẽ tự động ẩn/hiện theo quyền vai trò của bạn.
MD,
            ],
            [
                'url_pattern' => '/invoices/*',
                'title' => 'Hướng dẫn Xem chi tiết & Đối soát Hóa đơn',
                'summary' => 'Kiểm tra lại ảnh gốc, text OCR, JSON, bảng mặt hàng, thông tin Pos/Bed/Bon, đổi trạng thái Nháp/Xác nhận hoặc xóa mềm theo quyền.',
                'sort_order' => 55,
                'content' => <<<'MD'
## 1. Mô tả chung
Màn hình **Chi tiết hóa đơn** cho phép kiểm tra lại toàn bộ thông tin đã lưu của một chứng từ cụ thể: tài liệu gốc (Ảnh / Text / JSON), 4 chỉ số tài chính nổi bật, thông tin thanh toán, mã **Pos / Bed / Bon**, danh sách dòng hàng và người tạo/cập nhật.

![Sơ đồ màn hình chi tiết hóa đơn gồm khung xem chứng từ gốc và khu vực quản lý trạng thái](/images/guides/invoices-show.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Xem và đối chiếu tài liệu gốc:** Cột trái hỗ trợ chuyển nhanh giữa **Ảnh** (phóng to 50%–300%, xoay 90°, bấm số `%` để về `100%`), **Text gốc** và **JSON** (có nút **Sao chép** 1 chạm).
2. **Kiểm tra số liệu & thông tin NCC:** Xem 4 thẻ **Trước thuế**, **Thuế · Giảm giá**, **Tổng trên bill**, **Tiền thực trả** cùng phần tiền mặt khách đưa / tiền thừa (nếu có). Với bill Mua vào, bấm **Xem các bill cùng NCC →** để đối chiếu lịch sử giá nhập.
3. **Cập nhật trạng thái & ghi chú** *(khi vai trò có quyền sửa trạng thái hóa đơn)*: Ở khối cuối trang, chọn nhanh 1 chạm **Đã xác nhận** hoặc **Nháp**, bổ sung ghi chú đối soát nội bộ rồi bấm **Lưu thay đổi**. Nếu chỉ có quyền xem, khối này hiển thị dạng chỉ đọc.
4. **Xóa hóa đơn sai** *(khi vai trò có quyền xóa hóa đơn)*: Nếu cần loại bỏ hoàn toàn một chứng từ nhập sai, bấm nút **Xóa bill** ở góc trên phải và xác nhận.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Chuyển hóa đơn sang **Nháp** sẽ tạm thời loại hóa đơn khỏi Dashboard và Báo cáo mà không xóa chứng từ. Chuyển lại **Đã xác nhận** thì số liệu sẽ tự động được tính lại ngay.

> Lưu ý: Nút **Xóa bill** thực hiện **xóa mềm (soft delete)** để loại khỏi danh sách & báo cáo nhưng vẫn bảo toàn vết kiểm toán trong cơ sở dữ liệu. Tài khoản dùng phạm vi **Chỉ hóa đơn tự tạo** chỉ mở xem được các hóa đơn do chính mình tạo.
MD,
            ],
            [
                'url_pattern' => '/companies',
                'title' => 'Hướng dẫn Quản lý Công ty',
                'summary' => 'Quản lý danh sách công ty/pháp nhân làm gốc phân tách dữ liệu chi nhánh, người dùng và hóa đơn.',
                'sort_order' => 60,
                'content' => <<<'MD'
## 1. Mô tả chung
**Công ty** là cấp tổ chức cao nhất trong hệ thống Receipt Hub. Toàn bộ **Chi nhánh**, **Tài khoản nhân viên**, **Hóa đơn**, **Nhật ký** và **Báo cáo** đều được cô lập chặt chẽ theo từng công ty.

![Sơ đồ phân cấp Công ty gắn với Chi nhánh, Nhân viên và Hóa đơn độc lập](/images/guides/companies.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Tra cứu & lọc nhanh:** Dùng ô tìm kiếm (theo tên, mã nội bộ, MST, địa chỉ) và các thẻ lọc **Tất cả / Hoạt động / Tạm dừng**.
2. **Thêm công ty mới** *(dành cho tài khoản quản trị toàn hệ thống)*: Bấm **＋ Thêm công ty**, điền **Tên công ty**, **Mã nội bộ**, **Mã số thuế**, **Địa chỉ**, **Điện thoại** rồi bấm **Tạo công ty**.
3. **Cập nhật thông tin công ty** *(khi vai trò có quyền cập nhật công ty)*: Bấm nút biểu tượng **Sửa** ở cuối dòng để cập nhật thông tin pháp lý hoặc bật/tắt trạng thái hoạt động. Nếu chỉ có quyền xem, nút **Sửa** sẽ được ẩn.
4. **Xem nhanh chi nhánh trực thuộc:** Bấm vào nhãn số **chi nhánh →** trên dòng công ty để mở trang quản lý chi nhánh (khi có quyền xem chi nhánh).

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Tài khoản thuộc công ty chỉ nhìn thấy thông tin của **chính công ty mình trực thuộc**; việc tạo mới hoặc xóa công ty do quản trị toàn hệ thống thực hiện.

> Lưu ý: Không thể xóa một công ty khi vẫn còn **chi nhánh** gắn với công ty đó. Nếu ngừng vận hành, hãy bỏ tích **Đang hoạt động** để chuyển sang **Tạm dừng** thay vì xóa.
MD,
            ],
            [
                'url_pattern' => '/restaurants',
                'title' => 'Hướng dẫn Quản lý Chi nhánh / Nhà hàng',
                'summary' => 'Xem, tạo và quản lý từng địa điểm nhà hàng/chi nhánh phát sinh hóa đơn theo đúng phạm vi vai trò.',
                'sort_order' => 70,
                'content' => <<<'MD'
## 1. Mô tả chung
Mỗi hóa đơn khi quét đều phải gắn với một **Chi nhánh / nhà hàng** cụ thể để hệ thống tổng hợp chính xác chi phí, doanh thu và so sánh hiệu quả từng địa điểm trong Báo cáo. Danh sách hiển thị tự động theo phạm vi dữ liệu của vai trò (*Toàn công ty* hoặc *Chi nhánh được gán*).

![Sơ đồ danh sách chi nhánh, lối tắt xem hóa đơn và ngăn kéo thêm sửa chi nhánh](/images/guides/restaurants.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Tìm kiếm & lọc:** Nhập tên, mã nội bộ hoặc địa chỉ vào ô tìm kiếm nhanh; nếu quản lý nhiều công ty, dùng danh sách chọn **Công ty** để lọc riêng từng chuỗi.
2. **Thêm chi nhánh mới** *(khi vai trò có quyền quản lý chi nhánh)*: Bấm **＋ Thêm chi nhánh**, chọn **Công ty** (tự chọn sẵn nếu tài khoản chỉ thuộc 1 công ty), nhập **Tên chi nhánh**, **Mã nội bộ**, **Địa chỉ**, **Điện thoại** rồi bấm **Tạo chi nhánh**.
3. **Xem hóa đơn của chi nhánh:** Bấm trực tiếp vào nhãn **N bill →** ở cột Hóa đơn để nhảy sang danh sách chứng từ lọc sẵn theo chi nhánh đó (khi có quyền xem hóa đơn).
4. **Sửa hoặc tạm dừng:** Bấm biểu tượng **Sửa** để cập nhật thông tin, hoặc bỏ tích **Đang hoạt động** nếu chi nhánh tạm đóng cửa. Nếu vai trò chỉ có quyền xem chi nhánh, trang sẽ hiển thị ở chế độ chỉ đọc.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Chỉ những chi nhánh ở trạng thái **Đang hoạt động** mới xuất hiện để chọn trên màn hình **Quét hóa đơn mới**. Nếu người tạo thuộc vai trò giới hạn theo chi nhánh, chi nhánh mới tạo sẽ tự động được gán vào danh sách truy cập của người đó.

> Lưu ý: Không thể xóa chi nhánh đã có hóa đơn phát sinh nhằm bảo vệ tính toàn vẹn của báo cáo tài chính — hãy chuyển sang **Tạm dừng** thay vì xóa.
MD,
            ],
            [
                'url_pattern' => '/suppliers',
                'title' => 'Hướng dẫn Quản lý Nhà cung cấp',
                'summary' => 'Chuẩn hóa danh mục nhà cung cấp nguyên liệu/siêu thị được AI tự nhận diện từ hóa đơn Mua vào hoặc tạo thủ công.',
                'sort_order' => 80,
                'content' => <<<'MD'
## 1. Mô tả chung
Trang **Nhà cung cấp** tập trung danh sách các siêu thị, chợ đầu mối và đối tác bán hàng cho chuỗi nhà hàng. Hệ thống có khả năng tự động đối chiếu theo **Tên** và **Mã số thuế** khi bạn quét hóa đơn Mua vào. Số lượng hóa đơn hiển thị theo từng NCC được đếm đúng theo phạm vi dữ liệu của bạn.

![Sơ đồ tự động nhận diện, khớp hoặc tạo mới Nhà cung cấp từ hóa đơn Mua vào](/images/guides/suppliers.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Tìm và lọc nguồn tạo:** Nhập tên, mã số thuế (`USt-ID / Steuernummer / MST`) hoặc địa chỉ rồi nhấn **Tìm**. Dùng các nút **Tất cả / AI tạo / Thủ công** để lọc nhanh các NCC do AI mới tự tạo cần rà soát.
2. **Thêm nhà cung cấp thủ công** *(khi vai trò có quyền quản lý nhà cung cấp)*: Bấm **＋ Thêm nhà cung cấp**, nhập **Tên** (hệ thống tự sinh **Slug**), **Mã số thuế**, **Địa chỉ**, **Điện thoại**, **Ghi chú** và lưu lại.
3. **Chuẩn hóa NCC do AI tạo:** Bấm biểu tượng **Sửa** trên các dòng có nhãn **AI tạo** để bổ sung mã số thuế chính xác hoặc chuẩn hóa tên viết hoa/địa chỉ. Nếu vai trò chỉ có quyền xem, các nút thêm/sửa/xóa sẽ được ẩn.
4. **Tra cứu lịch sử hóa đơn:** Bấm vào nhãn **N bill →** ở cột Hóa đơn để xem toàn bộ bill đã mua từ nhà cung cấp này (khi có quyền xem hóa đơn).

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Nhà cung cấp chỉ được tự động tạo và gắn với các hóa đơn loại **Mua vào** (hóa đơn **Bán ra** không tự tạo bản ghi vào danh mục Nhà cung cấp).

> Mẹo: Điền đầy đủ **Mã số thuế (MST)** giúp lần quét sau dù tên cửa hàng trên bill có bị in tắt hoặc khác vài ký tự, hệ thống vẫn tự khớp đúng một Nhà cung cấp duy nhất, tránh tạo trùng.
MD,
            ],
            [
                'url_pattern' => '/categories',
                'title' => 'Hướng dẫn Quản lý Nhóm hàng / Món ăn',
                'summary' => 'Tổ chức danh mục nhóm nguyên liệu và nhóm món ăn để báo cáo chính xác cơ cấu chi phí và doanh thu.',
                'sort_order' => 90,
                'content' => <<<'MD'
## 1. Mô tả chung
**Nhóm hàng / món ăn** dùng để phân loại các sản phẩm (VD: *Rau củ*, *Thịt & Hải sản*, *Gia vị*, *Đồ uống*, *Vật tư tiêu hao*...) phục vụ biểu đồ tỷ trọng trên trang **Báo cáo**.

![Sơ đồ 3 phạm vi nhóm hàng và cách lọc kiểm soát nhóm do AI tạo hay tạo thủ công](/images/guides/categories.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Lọc & tìm nhóm hàng:** Gõ tên/slug vào ô **Tìm nhanh tên nhóm** hoặc bấm các thẻ **Tất cả / AI tự tạo / Thủ công**.
2. **Tạo nhóm hàng mới:** Bấm **＋ Thêm nhóm**, nhập **Tên nhóm** (Slug tự động tạo), chọn **Phạm vi** (**Mua & bán**, **Mua vào** hoặc **Bán ra**), thêm mô tả nếu cần rồi bấm **Tạo danh mục**.
3. **Rà soát nhóm AI tự tạo:** Định kỳ lọc theo **AI tự tạo**, bấm **Sửa** để đổi tên tiếng Việt rõ ràng và thống nhất cho toàn chuỗi.
4. **Xóa nhóm thừa:** Bấm biểu tượng **Xóa** với những nhóm không còn sử dụng.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Hệ thống **không cho phép xóa** nhóm hàng đang có sản phẩm trực thuộc. Nếu muốn gộp 2 nhóm trùng ý nghĩa, hãy vào trang **Sản phẩm** đổi nhóm của các mặt hàng đó sang nhóm chuẩn trước, sau đó mới xóa nhóm thừa.
MD,
            ],
            [
                'url_pattern' => '/products',
                'title' => 'Hướng dẫn Quản lý Sản phẩm & Tên viết tắt (Alias)',
                'summary' => 'Chuẩn hóa danh mục sản phẩm/món ăn, theo dõi hóa đơn nguồn và ánh xạ các tên viết tắt trên bill để gom báo cáo chính xác.',
                'sort_order' => 100,
                'content' => <<<'MD'
## 1. Mô tả chung
Trên hóa đơn siêu thị, cùng một mặt hàng thường bị in tắt khác nhau (VD: `G&G Paprika M`, `PAPRIKA ROT 500G`...). Trang **Sản phẩm** giúp giữ nguyên tên gốc trên chứng từ, đồng thời gom các cách viết tắt (**Alias**) về **1 sản phẩm chuẩn duy nhất** để theo dõi chính xác tổng lượng mua và đơn giá trung bình.

![Sơ đồ ánh xạ nhiều tên viết tắt trên hóa đơn qua bảng Alias về một Sản phẩm chuẩn](/images/guides/products.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Lọc danh mục:** Chọn **Nhóm hàng**, bấm thẻ nguồn **Tất cả / AI tạo / Thủ công** hoặc nhập từ khóa vào ô **Lọc nhanh trang này** (tìm được theo cả tên sản phẩm lẫn tên Alias).
2. **Thêm sản phẩm chuẩn:** Bấm **＋ Thêm sản phẩm**, chọn **Nhóm hàng**, nhập **Tên sản phẩm**, **Đơn vị** (`pcs`, `kg`, `lít`...) và **Thuế mặc định %** rồi lưu.
3. **Quản lý tên viết tắt (Alias) & theo dõi hóa đơn nguồn:** Bấm trực tiếp vào nhãn **N tên** ở cột Alias (hoặc nút **Sửa**) để mở ngăn kéo bên phải. Với sản phẩm do AI tự tạo, hệ thống hiển thị kèm liên kết **HĐ #...** trỏ thẳng về hóa đơn đầu tiên sinh ra sản phẩm đó (chỉ hiện nếu hóa đơn thuộc phạm vi dữ liệu của bạn). Kéo xuống mục **Tên viết tắt trên bill**, nhập đúng dòng chữ in trên hóa đơn rồi bấm **＋ Thêm alias**.
4. **Xóa alias hoặc sản phẩm không dùng:** Bấm **Xóa** ngay cạnh alias sai hoặc trên dòng sản phẩm chưa phát sinh trong hóa đơn.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Không thể xóa sản phẩm đã xuất hiện trong bất kỳ hóa đơn nào để tránh làm sai lệch dữ liệu lịch sử. Số lần xuất hiện trên dòng bill và liên kết hóa đơn nguồn tự động lọc theo phạm vi công ty / chi nhánh / cá nhân của tài khoản.

> Mẹo: Khi bạn chọn khớp một mặt hàng trong màn hình **Đối soát hóa đơn**, hệ thống cũng tự học và lưu lại Alias mới cho các lần quét sau — càng dùng lâu, độ chính xác càng cao.
MD,
            ],
            [
                'url_pattern' => '/roles',
                'title' => 'Hướng dẫn Cấu hình Vai trò & Phân quyền',
                'summary' => 'Thiết lập ma trận 21 quyền (gồm cả phân hệ Quản trị hệ thống), chọn phạm vi dữ liệu 3 tầng, chọn mã định danh chuẩn, nhân bản và bật/tắt vai trò.',
                'sort_order' => 105,
                'content' => <<<'MD'
## 1. Mô tả chung
Trang **Vai trò & Phân quyền** cho phép định nghĩa quyền thao tác cho mọi vị trí công việc — từ nhân viên vận hành (*Nhân viên nhập bill*, *Quản lý chi nhánh*, *Kế toán đối soát*) tới các vị trí ủy quyền quản trị (*Quản trị công ty*, *Quản trị vận hành*). Mỗi vai trò gồm 2 lớp kiểm soát: **Phạm vi dữ liệu 3 tầng** và **Ma trận 21 quyền thuộc 5 nhóm** (bao gồm nhóm **Quản trị hệ thống**).

![Sơ đồ cấu hình phạm vi dữ liệu 3 tầng, ma trận 21 quyền thuộc 5 nhóm (gồm Quản trị hệ thống) và áp dụng tức thì](/images/guides/roles.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Tạo vai trò mới hoặc nhân bản nhanh:** Bấm **＋ Tạo vai trò**, chọn **Mã định danh vai trò** từ danh sách mẫu chuẩn (tự điền sẵn tên, phạm vi và bộ quyền gợi ý) hoặc để chế độ **Tự động tạo từ tên vai trò** (tránh nhập tay sai mã). Bạn cũng có thể bấm biểu tượng **Nhân bản** trên một vai trò sẵn có để sao chép nhanh.
2. **Chọn phạm vi dữ liệu 3 tầng:**
   - **Toàn công ty:** Xem và thao tác dữ liệu trên mọi chi nhánh thuộc công ty trực thuộc.
   - **Chi nhánh được gán:** Chỉ xem/quét/báo cáo trên đúng các chi nhánh được phân công cho từng tài khoản ở trang **Quản lý người dùng**.
   - **Chỉ hóa đơn tự tạo:** Chỉ thấy các hóa đơn do chính mình tạo trong những chi nhánh được phân công.
3. **Tích chọn ma trận quyền theo 5 nhóm (gồm Quản trị hệ thống):** Tích từng quyền lẻ hoặc dùng nút **Chọn nhóm / Bỏ nhóm**. Riêng nhóm **Quản trị hệ thống** cho phép ủy quyền chi tiết từng màn hình: *Xem/Quản lý người dùng*, *Quản lý vai trò*, *Quản lý API AI*, *Xem/Dọn nhật ký hoạt động* và *Cấu hình hướng dẫn*.
4. **Bật/tắt hoặc xóa vai trò:** Bấm thẳng vào nhãn **Đang bật / Tạm dừng** ở cột Trạng thái để bật hoặc khóa nhanh hiệu lực của vai trò. Với vai trò tùy chỉnh không còn tài khoản nào sử dụng, bấm biểu tượng **Xóa** để dọn gọn.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Mọi thay đổi quyền hoặc phạm vi dữ liệu đều tự động làm mới cache và **có hiệu lực ngay lập tức** — không cần nhân viên đăng xuất hay xóa cache thủ công.

> Lưu ý an toàn khi ủy quyền quản trị: Người được cấp quyền *Quản lý người dùng* hoặc *Xem nhật ký hoạt động* chỉ xem và thao tác được dữ liệu trong **công ty trực thuộc của chính mình**, và không thể tự cấp quyền hay chỉnh sửa vai trò vượt quá những quyền tài khoản của mình đang sở hữu.
MD,
            ],
            [
                'url_pattern' => '/users',
                'title' => 'Hướng dẫn Quản lý Người dùng',
                'summary' => 'Tạo, chỉnh sửa, gán vai trò phân quyền, phân công nhiều chi nhánh, đổi mật khẩu và khóa/mở khóa tài khoản nhân viên theo phạm vi công ty.',
                'sort_order' => 110,
                'content' => <<<'MD'
## 1. Mô tả chung
Trang **Quản lý người dùng** hỗ trợ cả chế độ **chỉ xem** (quyền *Xem danh sách tài khoản*) lẫn **quản lý đầy đủ** (quyền *Thêm, sửa, khóa & xóa tài khoản*). Cho phép cấp tài khoản nhân viên, gán **Vai trò phân quyền**, phân công **danh sách nhiều chi nhánh được phép truy cập**, kiểm soát trạng thái hoạt động và theo dõi dấu vết người tạo/cập nhật.

![Sơ đồ quản lý tài khoản nhân viên, gán vai trò phân quyền và phân công chi nhánh](/images/guides/users.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Tìm kiếm & lọc theo công ty / vai trò:** Gõ họ tên/email vào ô tìm kiếm, chọn **Công ty** (khi quản lý nhiều công ty) hoặc lọc theo **Vai trò** ở góc trên bảng danh sách. Nếu có quyền quản lý phân quyền, bấm **Cấu hình vai trò** ở góc trên phải để mở nhanh `/roles`.
2. **Tạo tài khoản nhân viên mới:** Bấm **＋ Thêm người dùng**, nhập **Họ và tên**, **Email**, chọn **Công ty quản lý**, chọn **Vai trò phân quyền** và **Chi nhánh mặc định** (tự chọn sẵn khi quét bill), đặt **Mật khẩu** (tối thiểu 8 ký tự) rồi bấm **Tạo tài khoản**.
3. **Phân công nhiều chi nhánh (khi vai trò giới hạn theo chi nhánh):** Nếu vai trò đã chọn dùng phạm vi *Chi nhánh được gán* hoặc *Chỉ hóa đơn tự tạo*, khối **Chi nhánh được phép truy cập** sẽ hiện ra ngay bên dưới để bạn tích chọn 1 hoặc nhiều chi nhánh thuộc cùng công ty.
4. **Chỉnh sửa, đặt lại mật khẩu hoặc khóa tạm thời:** Bấm biểu tượng **Sửa** để đổi vai trò, điều chỉnh chi nhánh, đặt lại mật khẩu mới hoặc bỏ tích **Tài khoản đang hoạt động** khi cần khóa quyền đăng nhập.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý: Khi chỉnh sửa thông tin người dùng mà **không muốn đổi mật khẩu**, chỉ cần để trống hai ô **Mật khẩu** và **Xác nhận mật khẩu**.

> Lưu ý phân quyền & cô lập công ty: Quản trị viên được ủy quyền tại một công ty chỉ xem và thao tác nhân sự của **chính công ty mình**, đồng thời không thể gán vai trò hoặc sửa/xóa tài khoản có quyền cao hơn quyền mình sở hữu. Menu bên trái và các nút thao tác của nhân viên sẽ tự động ẩn/hiện ngay theo vai trò đã gán.
MD,
            ],
            [
                'url_pattern' => '/help-guides',
                'title' => 'Hướng dẫn Cấu hình Tài liệu Hướng dẫn theo URL',
                'summary' => 'Tạo, sửa, bổ sung nhanh trang thiếu, ẩn/hiện, xóa và tải ảnh minh họa cho tài liệu hướng dẫn tự động hiển thị trên thanh bên phải ở mỗi màn hình.',
                'sort_order' => 120,
                'content' => <<<'MD'
## 1. Mô tả chung
Module **Hướng dẫn sử dụng theo URL** (kiểm soát theo quyền *Cấu hình tài liệu hướng dẫn theo URL* trong nhóm **Quản trị hệ thống**) cho phép bạn chủ động viết và cập nhật tài liệu hướng dẫn riêng cho từng màn hình. Khi người dùng bấm nút **Hướng dẫn** trên thanh header, sidebar bên phải sẽ đẩy ra và hiển thị đúng nội dung khớp với URL họ đang đứng.

![Sơ đồ cấu hình hướng dẫn theo URL, tải ảnh minh họa và hiển thị tự động trên sidebar bên phải](/images/guides/help-guides.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Tạo hướng dẫn mới hoặc bổ sung nhanh trang thiếu:** Bấm **＋ Thêm hướng dẫn**, chọn tên màn hình tiếng Việt trong danh sách gợi ý (hoặc chọn **Khác** để tự nhập đường dẫn tùy chỉnh như `/invoices/*`). Nếu có trang nào trong 18 màn hình mặc định chưa có bài hướng dẫn, bấm nút **✦ Bổ sung trang còn thiếu** ở góc trên phải để hệ thống tự điền ngay mà không ghi đè bài bạn đã chỉnh sửa.
2. **Soạn nội dung trực quan theo khối hoặc văn bản thuần:** Ở chế độ **Soạn trực quan**, bấm thêm từng khối (**Tiêu đề mục**, **Đoạn văn**, **Các bước 1-2-3**, **Gạch đầu dòng**, **Lưu ý / Mẹo**, **Đường kẻ ngang**), sắp xếp thứ tự bằng nút `↑` `↓`. Có thể chuyển sang tab **Văn bản thuần** bất cứ lúc nào để xem bảng cú pháp đầy đủ và bấm chèn nhanh.
3. **Thêm ảnh minh họa trực quan:** Bấm **＋ Tải ảnh minh họa** (hỗ trợ JPG, PNG, WebP, GIF dưới 5 MB) hoặc **chụp màn hình rồi dán trực tiếp bằng `Ctrl+V`** ngay trong trình soạn thảo — ảnh sẽ tự tải lên và chèn ngay vào bài.
4. **Xem trước song song & lưu:** Cột phải luôn hiển thị **Xem trước trực tiếp** giống hệt thanh sidebar của người dùng (trên màn hình nhỏ chuyển sang tab **Xem trước**), kiểm tra xong bấm **Tạo hướng dẫn / Lưu thay đổi**.
5. **Bật/tắt nhanh hoặc chỉnh sửa từ bất kỳ trang nào:** Bấm thẳng vào nhãn **● Đang bật / Tạm ẩn** trên bảng để ẩn/hiện tức thì; hoặc khi đang xem bất kỳ trang nào khác, mở sidebar **Hướng dẫn** và bấm **Sửa hướng dẫn** để nhảy thẳng vào chỉnh sửa.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý về độ ưu tiên khớp URL: Đường dẫn **khớp chính xác** luôn ưu tiên cao hơn mẫu **wildcard** (VD: `/invoices` sẽ hiển thị hướng dẫn của `/invoices`, còn `/invoices/25` sẽ tự khớp mẫu `/invoices/*`). Khi nhiều mẫu wildcard cùng khớp, hệ thống ưu tiên mẫu cụ thể hơn rồi đến **Thứ tự ưu tiên** số nhỏ hơn.

> Lưu ý: Mọi thay đổi (tạo, sửa, bật/tắt, xóa) đều tự động làm mới bộ nhớ đệm (cache) ngay lập tức — người dùng chỉ cần bấm nút **Hướng dẫn** ở header là thấy nội dung mới nhất.
MD,
            ],
            [
                'url_pattern' => '/activity-logs',
                'title' => 'Hướng dẫn theo dõi Nhật ký Hoạt động Hệ thống',
                'summary' => 'Tra cứu lịch sử đăng nhập, quét hóa đơn AI, thay đổi dữ liệu & phân quyền (Trước → Sau), lọc sự cố cảnh báo/lỗi và dọn nhật ký cũ theo quyền.',
                'sort_order' => 130,
                'content' => <<<'MD'
## 1. Mô tả chung
Màn hình **Nhật ký hoạt động** ghi lại tự động toàn bộ thao tác quan trọng: đăng nhập/đăng xuất/đăng nhập sai, quét hóa đơn AI thành công hay thất bại, lưu/chỉnh sửa/xóa hóa đơn, cập nhật danh mục, cấu hình vai trò phân quyền, quản lý tài khoản, API AI và tài liệu hướng dẫn.

![Sơ đồ theo dõi nhật ký hoạt động, lọc sự cố và đối chiếu thay đổi Trước → Sau](/images/guides/activity-logs.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Xem nhanh tình hình qua 4 thẻ tổng quan:** Bấm trực tiếp vào thẻ **Hoạt động hôm nay**, **Lượt quét AI hôm nay** hoặc **Cảnh báo & Lỗi (7 ngày)** để lọc ngay các sự kiện cần kiểm tra.
2. **Tìm kiếm & lọc 1 chạm:** Nhập tên/email người dùng, mã hóa đơn, mô tả thao tác hoặc địa chỉ IP vào ô tìm kiếm; bấm nhanh các thẻ **Xác thực**, **Quét AI**, **Hóa đơn**, **Danh mục**, **⚠ Cảnh báo & Lỗi** hoặc mốc **Hôm nay / 7 ngày / 30 ngày**.
3. **Lọc sâu theo nhiều tiêu chí:** Bấm **Lọc nâng cao** để chọn cụ thể **Phân hệ** (bao gồm cả *Vai trò phân quyền*, *Cấu hình API AI*), **Hành động**, **Người thực hiện**, **Công ty liên quan** và khoảng **Từ ngày – Đến ngày**.
4. **Xem chi tiết & so sánh thay đổi (Trước → Sau):** Bấm vào bất kỳ dòng nhật ký nào để mở ngăn kéo chi tiết ở bên phải — xem địa chỉ IP, đường dẫn HTTP, bảng so sánh từng trường **Giá trị cũ → Giá trị mới** và sao chép JSON khi cần kiểm tra kỹ thuật.
5. **Dọn nhật ký cũ định kỳ** *(hiện khi vai trò có quyền Dọn dẹp nhật ký hoạt động cũ)*: Bấm nút **Dọn nhật ký cũ** ở góc trên bên phải và chọn mốc giữ lại (30 / 60 / 90 / 180 ngày) để giữ cơ sở dữ liệu gọn nhẹ.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý về bảo mật & phạm vi công ty: Mật khẩu, mã bí mật và khóa API luôn được **tự động che kín** trước khi lưu vào nhật ký. Tài khoản được ủy quyền xem/dọn nhật ký tại một công ty chỉ xem và dọn được đúng nhật ký phát sinh trong **công ty mình trực thuộc**.

> Lưu ý: Bản thân thao tác **Dọn nhật ký cũ** cũng sẽ được ghi lại thành một dòng sự kiện cảnh báo để luôn giữ dấu vết kiểm toán minh bạch.
MD,
            ],
            [
                'url_pattern' => '/ai-keys',
                'title' => 'Hướng dẫn Quản lý API & Key mô hình AI',
                'summary' => 'Thêm, mã hóa AES-256, kiểm tra kết nối, chọn 1 API AI đang sử dụng tại một thời điểm và tùy chọn bật cơ chế dự phòng tự động.',
                'sort_order' => 140,
                'content' => <<<'MD'
## 1. Mô tả chung
Màn hình **Quản lý API & Key AI** (kiểm soát theo quyền *Quản lý API Key & mô hình AI* trong nhóm **Quản trị hệ thống**) cho phép cấu hình và chuyển đổi giữa các nhà cung cấp AI/OCR (**Gemini**, **OpenAI**, **Veryfi**, **Mindee**, **Tabscanner**) trực tiếp trên web mà không cần chỉnh sửa tệp `.env`. Mọi khóa bí mật đều được **mã hóa AES-256** trước khi lưu vào cơ sở dữ liệu.

![Sơ đồ chọn API đang sử dụng, kiểm tra kết nối và bật/tắt dự phòng tự động](/images/guides/ai-keys.svg)

## 2. Hướng dẫn thao tác từng bước
1. **Thêm API Key mới:** Bấm **＋ Thêm API Key**, chọn hãng AI (**Gemini / OpenAI / Veryfi / Mindee / Tabscanner**), đặt **Tên gợi nhớ**, chọn hoặc nhập **Model** rồi dán **API Key** và bấm lưu.
2. **Kiểm tra key trước khi dùng:** Bấm nút **Kiểm tra** trên dòng cấu hình — hệ thống sẽ gửi yêu cầu xác thực nhẹ (không tốn lượt quét hóa đơn) và báo ngay trạng thái kết nối kèm độ trễ (`ms`) hoặc số lượt còn lại.
3. **Chuyển đổi API đang sử dụng (1 chạm):** Bấm nút **Chọn dùng** trên cấu hình mong muốn — toàn bộ lượt quét hóa đơn mới sẽ lập tức chuyển sang API đó (không cần xóa cache thủ công).
4. **Tùy chọn chế độ dự phòng tự động:** Mặc định công tắc **Tự chuyển API dự phòng** đang **Tắt** (chỉ dùng duy nhất 1 API đã chọn để kiểm soát chi phí). Nếu bạn có nhiều key miễn phí muốn xoay vòng khi gặp lỗi quá giới hạn (`429/402/503`), bật công tắc này để hệ thống tự chuyển theo **Thứ tự ưu tiên**.

## 3. Lưu ý để thao tác đúng luồng
> Lưu ý về bảo mật khóa: Hệ thống **không bao giờ hiển thị lại nguyên văn API Key** sau khi lưu (chỉ hiện bản che như `AQ.Ab…3KAw`). Khi chỉnh sửa tên, model hoặc ghi chú mà muốn giữ nguyên khóa cũ, bạn chỉ cần **để trống ô API Key**.

> Lưu ý: Toàn bộ API Key được đọc trực tiếp từ cơ sở dữ liệu — cần luôn có ít nhất **1 cấu hình được chọn làm "Đang sử dụng"** để người dùng có thể quét hóa đơn.
MD,
            ],
        ];
    }
}
