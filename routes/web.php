<?php

declare(strict_types=1);

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AiCredentialController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HelpGuideController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\ProductAliasController;
use App\Http\Controllers\ProductCategoryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReceiptScanController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RestaurantController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Support\Facades\Route;

/**
 * Định tuyến web của Receipt Hub:
 * - Nhóm `guest`: đăng nhập và đăng ký tài khoản.
 * - Nhóm `auth` + `EnsureUserIsActive`: toàn bộ màn hình vận hành, báo cáo, danh mục và quản trị hệ thống,
 *   kết hợp middleware `permission:...` theo vai trò RBAC.
 */

// Các route dành cho khách chưa đăng nhập
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.submit');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->name('register.submit');
});

// Các route yêu cầu đã đăng nhập và tài khoản đang hoạt động
Route::middleware(['auth', EnsureUserIsActive::class])->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Tổng quan tài chính & báo cáo đa chiều
    Route::get('/', DashboardController::class)->middleware('permission:dashboard.view')->name('home');
    Route::get('/reports', ReportController::class)->middleware('permission:reports.view')->name('reports');

    // Luồng quét hóa đơn, xem trước ảnh tạm, đối soát và xác nhận lưu
    Route::middleware('permission:receipts.scan')->group(function (): void {
        Route::get('/receipts/scan', [ReceiptScanController::class, 'create'])->name('receipts.scan');
        Route::post('/receipts/scan', [ReceiptScanController::class, 'scan'])->name('receipts.scan.submit');
        Route::get('/receipts/review', [ReceiptScanController::class, 'review'])->name('receipts.review');
        Route::get('/receipts/pending-image', [ReceiptScanController::class, 'pendingImage'])->name('receipts.pending-image');
        Route::post('/receipts/confirm', [ReceiptScanController::class, 'confirm'])->name('receipts.confirm');
        Route::delete('/receipts/pending', [ReceiptScanController::class, 'discard'])->name('receipts.discard');
    });

    // Tra cứu, xem chi tiết, tải ảnh gốc, cập nhật và xóa mềm hóa đơn
    Route::middleware('permission:invoices.view')->group(function (): void {
        Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/invoices/{invoice}/image', [InvoiceController::class, 'image'])->name('invoices.image');
    });
    Route::patch('/invoices/{invoice}', [InvoiceController::class, 'update'])->middleware('permission:invoices.update')->name('invoices.update');
    Route::delete('/invoices/{invoice}', [InvoiceController::class, 'destroy'])->middleware('permission:invoices.delete')->name('invoices.destroy');

    // Quản lý công ty & chi nhánh / nhà hàng
    Route::get('/companies', [CompanyController::class, 'index'])->middleware('permission:companies.view')->name('companies.index');
    Route::post('/companies', [CompanyController::class, 'store'])->name('companies.store');
    Route::patch('/companies/{company}', [CompanyController::class, 'update'])->middleware('permission:companies.update')->name('companies.update');
    Route::delete('/companies/{company}', [CompanyController::class, 'destroy'])->name('companies.destroy');

    Route::get('/restaurants', [RestaurantController::class, 'index'])->middleware('permission:restaurants.view')->name('restaurants.index');
    Route::middleware('permission:restaurants.manage')->group(function (): void {
        Route::post('/restaurants', [RestaurantController::class, 'store'])->name('restaurants.store');
        Route::patch('/restaurants/{restaurant}', [RestaurantController::class, 'update'])->name('restaurants.update');
        Route::delete('/restaurants/{restaurant}', [RestaurantController::class, 'destroy'])->name('restaurants.destroy');
    });

    // Quản lý danh mục: nhóm hàng, sản phẩm, tên viết tắt (alias) và nhà cung cấp
    Route::middleware('permission:categories.manage')->group(function (): void {
        Route::get('/categories', [ProductCategoryController::class, 'index'])->name('categories.index');
        Route::post('/categories', [ProductCategoryController::class, 'store'])->name('categories.store');
        Route::patch('/categories/{category}', [ProductCategoryController::class, 'update'])->name('categories.update');
        Route::delete('/categories/{category}', [ProductCategoryController::class, 'destroy'])->name('categories.destroy');
    });

    Route::middleware('permission:products.manage')->group(function (): void {
        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::patch('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::delete('/products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
        Route::post('/products/{product}/aliases', [ProductAliasController::class, 'store'])->name('aliases.store');
        Route::delete('/aliases/{alias}', [ProductAliasController::class, 'destroy'])->name('aliases.destroy');
    });

    Route::get('/suppliers', [SupplierController::class, 'index'])->middleware('permission:suppliers.view')->name('suppliers.index');
    Route::middleware('permission:suppliers.manage')->group(function (): void {
        Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
        Route::patch('/suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
        Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy'])->name('suppliers.destroy');
    });

    // Quản lý vai trò phân quyền, người dùng, hướng dẫn, nhật ký & API AI (kiểm soát theo nhóm quyền Quản trị hệ thống)
    Route::middleware('permission:roles.manage')->group(function (): void {
        Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
        Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
        Route::patch('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
        Route::post('/roles/{role}/duplicate', [RoleController::class, 'duplicate'])->name('roles.duplicate');
        Route::patch('/roles/{role}/toggle', [RoleController::class, 'toggle'])->name('roles.toggle');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
    });

    Route::get('/users', [UserController::class, 'index'])->middleware('permission:users.view')->name('users.index');
    Route::middleware('permission:users.manage')->group(function (): void {
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::patch('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
    });

    Route::get('/help-guides/images/{filename}', [HelpGuideController::class, 'image'])
        ->where('filename', '[A-Za-z0-9._-]+')
        ->name('help-guides.image');
    Route::middleware('permission:help_guides.manage')->group(function (): void {
        Route::get('/help-guides', [HelpGuideController::class, 'index'])->name('help-guides.index');
        Route::post('/help-guides', [HelpGuideController::class, 'store'])->name('help-guides.store');
        Route::post('/help-guides/seed-missing', [HelpGuideController::class, 'seedMissing'])->name('help-guides.seed-missing');
        Route::post('/help-guides/upload-image', [HelpGuideController::class, 'uploadImage'])->name('help-guides.upload-image');
        Route::patch('/help-guides/{helpGuide}', [HelpGuideController::class, 'update'])->name('help-guides.update');
        Route::patch('/help-guides/{helpGuide}/toggle', [HelpGuideController::class, 'toggle'])->name('help-guides.toggle');
        Route::delete('/help-guides/{helpGuide}', [HelpGuideController::class, 'destroy'])->name('help-guides.destroy');
    });

    Route::get('/activity-logs', [ActivityLogController::class, 'index'])->middleware('permission:activity_logs.view')->name('activity-logs.index');
    Route::delete('/activity-logs/prune', [ActivityLogController::class, 'prune'])->middleware('permission:activity_logs.prune')->name('activity-logs.prune');

    Route::middleware('permission:ai_keys.manage')->group(function (): void {
        Route::get('/ai-keys', [AiCredentialController::class, 'index'])->name('ai-keys.index');
        Route::post('/ai-keys', [AiCredentialController::class, 'store'])->name('ai-keys.store');
        Route::patch('/ai-keys/settings', [AiCredentialController::class, 'updateSettings'])->name('ai-keys.settings');
        Route::patch('/ai-keys/{aiCredential}', [AiCredentialController::class, 'update'])->name('ai-keys.update');
        Route::patch('/ai-keys/{aiCredential}/activate', [AiCredentialController::class, 'activate'])->name('ai-keys.activate');
        Route::patch('/ai-keys/{aiCredential}/toggle', [AiCredentialController::class, 'toggle'])->name('ai-keys.toggle');
        Route::post('/ai-keys/{aiCredential}/test', [AiCredentialController::class, 'test'])->name('ai-keys.test');
        Route::delete('/ai-keys/{aiCredential}', [AiCredentialController::class, 'destroy'])->name('ai-keys.destroy');
    });
});
