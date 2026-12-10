<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $auditedTables = [
        'companies',
        'restaurants',
        'suppliers',
        'product_categories',
        'products',
        'product_aliases',
        'invoices',
        'invoice_items',
    ];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('company_id')->nullable()->after('id')
                ->constrained('companies')->nullOnDelete();
            $table->string('role', 20)->default('user')->after('email')->index();
            $table->boolean('is_active')->default(true)->after('remember_token');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
        });

        foreach ($this->auditedTables as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        $this->addMysqlComments();
    }

    public function down(): void
    {
        foreach (array_reverse($this->auditedTables) as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('updated_by');
                $table->dropConstrainedForeignId('created_by');
            });
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('updated_by');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn('is_active');
            $table->dropIndex(['role']);
            $table->dropColumn('role');
            $table->dropConstrainedForeignId('company_id');
        });
    }

    private function addMysqlComments(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $pdo = DB::connection()->getPdo();

        DB::statement('ALTER TABLE `users` COMMENT = '.$pdo->quote('Danh sách tài khoản người dùng (superadmin và nhân viên theo công ty)'));

        $userComments = [
            'id' => 'Khóa chính tự tăng',
            'company_id' => 'Khóa ngoại tới bảng companies (null với superadmin xem toàn hệ thống)',
            'name' => 'Họ tên người dùng',
            'email' => 'Email đăng nhập (duy nhất)',
            'role' => 'Vai trò phân quyền (superadmin: quản trị tối cao, user: người dùng theo công ty)',
            'email_verified_at' => 'Thời điểm xác thực email',
            'password' => 'Mật khẩu đã mã hóa',
            'remember_token' => 'Token ghi nhớ đăng nhập',
            'is_active' => 'Trạng thái kích hoạt tài khoản (1: hoạt động, 0: bị khóa)',
            'created_by' => 'ID người tạo bản ghi (FK tới users.id)',
            'updated_by' => 'ID người cập nhật gần nhất (FK tới users.id)',
            'created_at' => 'Thời điểm tạo bản ghi',
            'updated_at' => 'Thời điểm cập nhật gần nhất',
        ];
        $this->applyColumnComments('users', $userComments);

        foreach ($this->auditedTables as $tableName) {
            $this->applyColumnComments($tableName, [
                'created_by' => 'ID người tạo bản ghi (FK tới users.id)',
                'updated_by' => 'ID người cập nhật gần nhất (FK tới users.id)',
            ]);
        }
    }

    /** @param array<string, string> $comments */
    private function applyColumnComments(string $table, array $comments): void
    {
        $pdo = DB::connection()->getPdo();
        $existing = [];
        foreach (DB::select("SHOW FULL COLUMNS FROM `{$table}`") as $col) {
            $existing[$col->Field] = $col;
        }
        foreach ($comments as $column => $comment) {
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
            $parts[] = 'COMMENT '.$pdo->quote($comment);

            DB::statement("ALTER TABLE `{$table}` MODIFY COLUMN ".implode(' ', $parts));
        }
    }
};
