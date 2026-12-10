<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @return array<string, array{table: string, columns: array<string, string>}> */
    private function definitions(): array
    {
        return [
            'companies' => [
                'table' => 'Danh sách công ty sở hữu chuỗi nhà hàng',
                'columns' => [
                    'id' => 'Khóa chính tự tăng',
                    'name' => 'Tên công ty',
                    'code' => 'Mã công ty nội bộ (duy nhất, tùy chọn)',
                    'tax_code' => 'Mã số thuế của công ty',
                    'address' => 'Địa chỉ trụ sở công ty',
                    'phone' => 'Số điện thoại liên hệ',
                    'is_active' => 'Trạng thái hoạt động (1: đang hoạt động, 0: tạm dừng)',
                    'created_at' => 'Thời điểm tạo bản ghi',
                    'updated_at' => 'Thời điểm cập nhật gần nhất',
                ],
            ],
            'restaurants' => [
                'table' => 'Danh sách nhà hàng / chi nhánh thuộc từng công ty',
                'columns' => [
                    'id' => 'Khóa chính tự tăng',
                    'company_id' => 'Khóa ngoại tới bảng companies (công ty chủ quản)',
                    'name' => 'Tên nhà hàng / chi nhánh',
                    'code' => 'Mã chi nhánh nội bộ (duy nhất, tùy chọn)',
                    'address' => 'Địa chỉ nhà hàng / chi nhánh',
                    'phone' => 'Số điện thoại nhà hàng',
                    'is_active' => 'Trạng thái hoạt động (1: đang hoạt động, 0: tạm dừng)',
                    'created_at' => 'Thời điểm tạo bản ghi',
                    'updated_at' => 'Thời điểm cập nhật gần nhất',
                ],
            ],
            'suppliers' => [
                'table' => 'Danh sách nhà cung cấp bán hàng/nguyên liệu (tự động nhận diện từ bill Mua vào)',
                'columns' => [
                    'id' => 'Khóa chính tự tăng',
                    'name' => 'Tên chuẩn của nhà cung cấp',
                    'slug' => 'Định danh URL duy nhất của nhà cung cấp',
                    'tax_id' => 'Mã số thuế gốc hiển thị (Steuernummer / USt-ID / MST)',
                    'normalized_tax_id' => 'Mã số thuế chuẩn hóa viết hoa bỏ khoảng trắng để khớp tự động',
                    'address' => 'Địa chỉ nhà cung cấp',
                    'phone' => 'Số điện thoại nhà cung cấp',
                    'notes' => 'Ghi chú nội bộ về nhà cung cấp',
                    'is_auto_created' => 'Đánh dấu do AI tự tạo khi lưu bill (1: tự tạo, 0: thủ công)',
                    'is_active' => 'Trạng thái hoạt động (1: đang hoạt động, 0: tạm dừng)',
                    'created_at' => 'Thời điểm tạo bản ghi',
                    'updated_at' => 'Thời điểm cập nhật gần nhất',
                ],
            ],
            'product_categories' => [
                'table' => 'Danh mục nhóm hàng mua vào / nhóm món ăn bán ra',
                'columns' => [
                    'id' => 'Khóa chính tự tăng',
                    'name' => 'Tên nhóm hàng / nhóm món ăn',
                    'slug' => 'Định danh URL duy nhất của danh mục',
                    'scope' => 'Phạm vi sử dụng (buy: mua vào, sell: bán ra, both: cả hai)',
                    'description' => 'Mô tả chi tiết danh mục',
                    'is_auto_created' => 'Đánh dấu do AI tự tạo khi lưu bill (1: tự tạo, 0: thủ công)',
                    'created_at' => 'Thời điểm tạo bản ghi',
                    'updated_at' => 'Thời điểm cập nhật gần nhất',
                ],
            ],
            'products' => [
                'table' => 'Danh mục mặt hàng / nguyên liệu / món ăn chuẩn hóa',
                'columns' => [
                    'id' => 'Khóa chính tự tăng',
                    'category_id' => 'Khóa ngoại tới bảng product_categories (nhóm hàng)',
                    'name' => 'Tên sản phẩm / món ăn đã chuẩn hóa',
                    'slug' => 'Định danh URL duy nhất của sản phẩm',
                    'default_unit' => 'Đơn vị tính mặc định (pcs, kg, l, pack...)',
                    'default_tax_rate' => 'Thuế suất mặc định (%) của sản phẩm',
                    'is_auto_created' => 'Đánh dấu do AI tự tạo khi lưu bill (1: tự tạo, 0: thủ công)',
                    'created_at' => 'Thời điểm tạo bản ghi',
                    'updated_at' => 'Thời điểm cập nhật gần nhất',
                ],
            ],
            'product_aliases' => [
                'table' => 'Bảng ánh xạ tên viết tắt in trên bill sang sản phẩm chuẩn để chống trùng',
                'columns' => [
                    'id' => 'Khóa chính tự tăng',
                    'product_id' => 'Khóa ngoại tới bảng products (sản phẩm chuẩn)',
                    'raw_name' => 'Tên viết tắt nguyên văn in trên hóa đơn',
                    'normalized_key' => 'Khóa chuẩn hóa không dấu viết thường để tra cứu nhanh',
                    'supplier_name' => 'Tên nhà cung cấp gắn với alias (null nếu dùng chung)',
                    'supplier_key' => 'Khóa nhà cung cấp chuẩn hóa (chuỗi rỗng nếu alias dùng chung)',
                    'created_at' => 'Thời điểm tạo bản ghi',
                    'updated_at' => 'Thời điểm cập nhật gần nhất',
                ],
            ],
            'invoices' => [
                'table' => 'Danh sách hóa đơn / bill mua vào và bán ra của từng nhà hàng',
                'columns' => [
                    'id' => 'Khóa chính tự tăng',
                    'restaurant_id' => 'Khóa ngoại tới bảng restaurants (nhà hàng / chi nhánh phát sinh bill)',
                    'supplier_id' => 'Khóa ngoại tới bảng suppliers (chỉ gắn cho bill Mua vào)',
                    'type' => 'Loại chứng từ (buy: mua vào / nhập hàng, sell: bán ra cho khách)',
                    'is_taxable' => 'Phân loại thuế (1: bill có thuế, 0: bill không thuế)',
                    'status' => 'Trạng thái hóa đơn (draft: nháp không tính báo cáo, confirmed: đã xác nhận)',
                    'supplier_name' => 'Tên nhà cung cấp / cửa hàng nguyên văn trên bill',
                    'supplier_address' => 'Địa chỉ nhà cung cấp / cửa hàng in trên bill',
                    'supplier_tax_id' => 'Mã số thuế người bán in trên bill (Steuernummer / USt-ID)',
                    'receipt_code' => 'Mã định danh bill (Barcode / TSE / số hóa đơn) dùng chống lưu trùng',
                    'issued_at' => 'Ngày giờ phát hành in trên bill (giờ địa phương)',
                    'currency' => 'Mã tiền tệ 3 ký tự ISO (EUR, VND, USD...)',
                    'subtotal_net' => 'Tổng tiền hàng trước thuế (NETTO)',
                    'tax_total' => 'Tổng tiền thuế (MwSt / VAT)',
                    'discount_amount' => 'Tổng giảm giá hoặc giá trị Discount-Ticket / Voucher',
                    'total_amount' => 'Tổng tiền trên bill (SUMME)',
                    'payment_method' => 'Phương thức thanh toán (cash: tiền mặt, card: thẻ, transfer: chuyển khoản)',
                    'notes' => 'Ghi chú nội bộ khi đối soát hóa đơn',
                    'image_path' => 'Đường dẫn file ảnh hóa đơn gốc trong storage local',
                    'image_hash' => 'Mã băm SHA-256 của ảnh gốc để phát hiện upload trùng',
                    'ai_provider' => 'Tên nhà cung cấp AI đã xử lý (chỉ lưu nội bộ để kiểm toán)',
                    'ai_model' => 'Tên model AI đã xử lý (chỉ lưu nội bộ để kiểm toán)',
                    'json_params' => 'JSON mở rộng: raw_text nguyên văn, parsed_payload, tax_breakdown, payment_details (cash_given/change_amount), tse_info (pos_terminal/cashier_code/bon_number), ai_meta',
                    'has_math_warning' => 'Cờ cảnh báo sai lệch số học khi đối soát (1: có lệch, 0: khớp)',
                    'math_warning_note' => 'Nội dung chi tiết cảnh báo sai lệch tiền/thuế',
                    'created_at' => 'Thời điểm tạo bản ghi',
                    'updated_at' => 'Thời điểm cập nhật gần nhất',
                    'deleted_at' => 'Thời điểm xóa mềm (null nếu hóa đơn còn hiệu lực)',
                ],
            ],
            'invoice_items' => [
                'table' => 'Chi tiết từng dòng mặt hàng / món ăn trong hóa đơn',
                'columns' => [
                    'id' => 'Khóa chính tự tăng',
                    'invoice_id' => 'Khóa ngoại tới bảng invoices (hóa đơn chứa dòng hàng)',
                    'product_id' => 'Khóa ngoại tới bảng products (sản phẩm chuẩn hóa)',
                    'raw_name' => 'Tên mặt hàng nguyên văn in trên hóa đơn',
                    'quantity' => 'Số lượng mua/bán',
                    'unit' => 'Đơn vị tính của dòng hàng (pcs, kg, pack...)',
                    'unit_price' => 'Đơn giá (có thể âm với dòng trả vỏ chai Leergut / Pfand)',
                    'tax_code' => 'Ký hiệu thuế in trên bill Đức (A, AW, B, BW...)',
                    'tax_rate' => 'Thuế suất áp dụng (%) của dòng hàng (vd: 7.00, 19.00)',
                    'line_total' => 'Thành tiền của dòng hàng (có thể âm với dòng trả vỏ chai)',
                    'sort_order' => 'Thứ tự xuất hiện của dòng hàng trên hóa đơn gốc',
                    'created_at' => 'Thời điểm tạo bản ghi',
                    'updated_at' => 'Thời điểm cập nhật gần nhất',
                ],
            ],
        ];
    }

    public function up(): void
    {
        $this->applyComments(false);
    }

    public function down(): void
    {
        $this->applyComments(true);
    }

    private function applyComments(bool $clear): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }
        $pdo = DB::connection()->getPdo();

        foreach ($this->definitions() as $table => $spec) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $tableComment = $clear ? '' : $spec['table'];
            DB::statement("ALTER TABLE `{$table}` COMMENT = ".$pdo->quote($tableComment));

            $existing = [];
            foreach (DB::select("SHOW FULL COLUMNS FROM `{$table}`") as $col) {
                $existing[$col->Field] = $col;
            }

            foreach ($spec['columns'] as $column => $comment) {
                if (! isset($existing[$column])) {
                    continue;
                }
                $meta = $existing[$column];
                $parts = ["`{$column}`", $meta->Type];
                if (! empty($meta->Collation)) {
                    $parts[] = "COLLATE {$meta->Collation}";
                }
                $isNullable = strtoupper((string) $meta->Null) === 'YES';
                $parts[] = $isNullable ? 'NULL' : 'NOT NULL';
                if ($meta->Default !== null) {
                    $defaultUpper = strtoupper((string) $meta->Default);
                    $parts[] = 'DEFAULT '.($defaultUpper === 'CURRENT_TIMESTAMP' ? 'CURRENT_TIMESTAMP' : $pdo->quote((string) $meta->Default));
                } elseif ($isNullable && stripos((string) $meta->Extra, 'auto_increment') === false) {
                    $parts[] = 'DEFAULT NULL';
                }
                if (stripos((string) $meta->Extra, 'auto_increment') !== false) {
                    $parts[] = 'AUTO_INCREMENT';
                }
                $parts[] = 'COMMENT '.$pdo->quote($clear ? '' : $comment);

                DB::statement("ALTER TABLE `{$table}` MODIFY COLUMN ".implode(' ', $parts));
            }
        }
    }
};
