<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Receipts\ApplyReceiptReviewAction;
use App\Actions\Receipts\ResolveSupplierAction;
use App\Actions\Receipts\SaveReceiptAction;
use App\Actions\Receipts\ScanReceiptAction;
use App\DTOs\ParsedReceiptData;
use App\Enums\InvoiceType;
use App\Http\Requests\ReceiptConfirmRequest;
use App\Http\Requests\ReceiptUploadRequest;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Restaurant;
use App\Models\Supplier;
use App\Services\ActivityLogger;
use App\Services\Receipts\PendingScanStore;
use App\Services\Receipts\ReceiptMathAudit;
use App\Services\Vision\AiCredentialResolver;
use App\Services\Vision\VisionManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controller điều phối trọn luồng Quét hóa đơn AI -> Xem ảnh tạm -> Đối soát (Review) -> Xác nhận lưu DB / Hủy bản quét.
 * Hỗ trợ nhiều người dùng và nhiều tab quét song song thông qua `PendingScanStore` theo `scan_id`.
 */
final class ReceiptScanController extends Controller
{
    public function __construct(
        private PendingScanStore $pendingStore,
    ) {}

    /**
     * Hiển thị màn hình Quét hóa đơn kèm danh sách công ty/chi nhánh thuộc quyền người dùng,
     * trạng thái cấu hình AI và danh sách bản quét đang chờ đối soát trong phiên hiện tại.
     */
    public function create(Request $request, VisionManager $visionManager): Response
    {
        $user = $request->user();
        $scopedCompanyId = $user?->effectiveCompanyId();
        $allowedRestaurantIds = $user?->allowedRestaurantIds();
        $this->pendingStore->ensureSessionToken($request);
        $pendingScans = $this->pendingStore->summaries($request);

        return Inertia::render('Receipts/Scan', [
            'companies' => Company::query()
                ->where('is_active', true)
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('id', $scopedCompanyId))
                ->orderBy('name')->get(['id', 'name']),
            'restaurants' => Restaurant::query()
                ->where('is_active', true)
                ->when($scopedCompanyId !== null, fn ($q) => $q->where('company_id', $scopedCompanyId))
                ->when($allowedRestaurantIds !== null, fn ($q) => $allowedRestaurantIds === [] ? $q->whereRaw('1 = 0') : $q->whereIn('id', $allowedRestaurantIds))
                ->orderBy('name')->get(['id', 'company_id', 'name', 'address']),
            'vision' => ['configured' => $visionManager->isConfigured(), 'maxFileMb' => config('vision.max_file_mb')],
            'hasPending' => $pendingScans !== [],
            'pendingScans' => $pendingScans,
            'maxPendingScans' => PendingScanStore::MAX_PENDING_SCANS,
        ]);
    }

    /**
     * Lưu ảnh hóa đơn vào kho private, gọi ScanReceiptAction phân tích AI và lưu kết quả tạm theo `scan_id` riêng;
     * tự dọn ảnh tạm và trả lỗi tiếng Việt rõ ràng nếu quét thất bại mà không ảnh hưởng các tab đang đối soát khác.
     */
    public function scan(ReceiptUploadRequest $request, ScanReceiptAction $action, AiCredentialResolver $credentialResolver): RedirectResponse
    {
        // 1. Kiểm tra quyền truy cập chi nhánh và lưu ảnh gốc vào vùng lưu trữ riêng tư (local private)
        $data = $request->validated();
        $restaurant = Restaurant::query()->findOrFail((int) $data['restaurant_id']);
        abort_unless($request->user()?->canAccessRestaurant($restaurant), 403);
        $activeProvider = $credentialResolver->resolveDbCandidates()[0]->provider ?? null;

        $path = $request->file('image')->store('receipts', 'local');
        if (! is_string($path)) {
            throw new RuntimeException('Không lưu được ảnh hóa đơn.');
        }

        // 2. Gọi Vision AI phân tích ảnh; tự xóa ảnh tạm vừa tải và trả lỗi tiếng Việt rõ ràng nếu thất bại
        try {
            $scan = $action->execute(Storage::disk('local')->path($path), (int) $data['restaurant_id'], InvoiceType::from($data['type']), $data['language'] ?? null);
        } catch (ValidationException $exception) {
            $this->pendingStore->safeDeleteImage($path);
            throw $exception;
        } catch (RuntimeException $exception) {
            $this->pendingStore->safeDeleteImage($path);
            ActivityLogger::log(
                module: 'receipt',
                action: 'scan_failed',
                description: "Quét hóa đơn thất bại tại {$restaurant->name}",
                subject: $restaurant,
                properties: array_filter([
                    'type' => $data['type'],
                    'provider' => $activeProvider,
                    'error' => $exception->getMessage(),
                ], static fn (mixed $v): bool => $v !== null && $v !== ''),
                level: 'warning',
                companyId: $restaurant->company_id,
                subjectLabel: $restaurant->name,
            );

            return back()->withErrors(['image' => $exception->getMessage()]);
        } catch (InvalidArgumentException|JsonException $exception) {
            $this->pendingStore->safeDeleteImage($path);
            Log::warning('Receipt scan parsing failed', ['error' => $exception->getMessage()]);
            ActivityLogger::log(
                module: 'receipt',
                action: 'scan_failed',
                description: "Quét hóa đơn lỗi bóc tách dữ liệu tại {$restaurant->name}",
                subject: $restaurant,
                properties: array_filter([
                    'type' => $data['type'],
                    'provider' => $activeProvider,
                    'error' => $exception->getMessage(),
                ], static fn (mixed $v): bool => $v !== null && $v !== ''),
                level: 'warning',
                companyId: $restaurant->company_id,
                subjectLabel: $restaurant->name,
            );

            $message = str_contains($exception->getMessage(), 'Unknown Vision driver')
                ? 'Cấu hình dịch vụ AI chưa hợp lệ. Vui lòng liên hệ quản trị viên.'
                : 'Không thể bóc tách dữ liệu từ ảnh hóa đơn này (ảnh có thể bị mờ, thiếu nét hoặc không phải hóa đơn). Vui lòng chụp lại ảnh rõ hơn rồi thử lại.';

            return back()->withErrors(['image' => $message]);
        } catch (\Throwable $exception) {
            $this->pendingStore->safeDeleteImage($path);
            Log::error('Unexpected error while scanning receipt', ['error' => $exception->getMessage()]);
            ActivityLogger::log(
                module: 'receipt',
                action: 'scan_failed',
                description: "Lỗi hệ thống khi quét hóa đơn tại {$restaurant->name}",
                subject: $restaurant,
                properties: array_filter([
                    'type' => $data['type'],
                    'provider' => $activeProvider,
                    'error' => $exception->getMessage(),
                ], static fn (mixed $v): bool => $v !== null && $v !== ''),
                level: 'error',
                companyId: $restaurant->company_id,
                subjectLabel: $restaurant->name,
            );

            return back()->withErrors(['image' => 'Đã xảy ra sự cố khi xử lý ảnh hóa đơn. Vui lòng thử quét lại sau ít giây.']);
        }

        // 3. Lưu bản quét tạm theo scan_id độc lập (tự dọn bản quá giới hạn), ghi nhận log và chuyển sang Đối soát kèm ?scan=...
        $record = $this->pendingStore->put($request, [
            'scan' => $scan,
            'image_path' => $path,
            'restaurant_id' => (int) $data['restaurant_id'],
            'type' => $data['type'],
        ]);

        $receiptDto = $scan['receipt'] ?? null;
        ActivityLogger::log(
            module: 'receipt',
            action: 'scan_success',
            description: "Quét hóa đơn thành công tại {$restaurant->name}",
            subject: $restaurant,
            properties: array_filter([
                'scan_id' => $record['scan_id'],
                'type' => $data['type'],
                'provider' => $scan['ai_provider'] ?? $activeProvider,
                'model' => $scan['ai_model'] ?? null,
                'items_count' => $receiptDto instanceof ParsedReceiptData ? count($receiptDto->items) : null,
                'total_amount' => $receiptDto instanceof ParsedReceiptData ? $receiptDto->totalAmount : null,
                'currency' => $receiptDto instanceof ParsedReceiptData ? $receiptDto->currency : null,
                'supplier_name' => $receiptDto instanceof ParsedReceiptData ? $receiptDto->supplierName : null,
                'is_duplicate' => (bool) ($scan['is_duplicate'] ?? false),
            ], static fn (mixed $v): bool => $v !== null && $v !== ''),
            companyId: $restaurant->company_id,
            subjectLabel: $restaurant->name,
        );

        return redirect()->route('receipts.review', ['scan' => $record['scan_id']]);
    }

    /**
     * Hiển thị màn hình Đối soát cho bản quét theo `?scan={scan_id}` (hoặc bản mới nhất trong phiên),
     * kiểm tra quyền sở hữu và làm mới cảnh báo tiền/NCC.
     */
    public function review(Request $request, ReceiptMathAudit $math, ResolveSupplierAction $supplierResolver): Response|RedirectResponse
    {
        // 1. Tìm đúng bản quét theo ?scan=... (hoặc bản mới nhất nếu không truyền tham số)
        $requestedScanId = is_string($request->query('scan')) ? $request->query('scan') : null;
        $pending = $this->pendingStore->find($request, $requestedScanId);
        if (! is_array($pending)) {
            if ($requestedScanId !== null && $this->pendingStore->all($request) !== []) {
                return redirect()->route('receipts.review');
            }

            return redirect()->route('receipts.scan');
        }
        $restaurant = $this->authorizePendingRestaurant($request, $pending, withCompany: true);

        // 2. Làm mới kết quả kiểm toán tiền, đối chiếu NCC (chỉ bill Mua) và ẩn thông tin provider/model nội bộ
        $scan = $pending['scan'];
        $isBuy = ($pending['type'] ?? null) === InvoiceType::Buy->value;
        if ($scan['receipt'] instanceof ParsedReceiptData) {
            $scan['math_audit'] = $math->check($scan['receipt']);
            if ($isBuy && ! isset($scan['supplier'])) {
                $scan['supplier'] = $supplierResolver->resolve(
                    $scan['receipt']->selectedSupplierId,
                    $scan['receipt']->supplierName,
                    $scan['receipt']->supplierAddress,
                    $scan['receipt']->supplierTaxId,
                    false,
                );
            } elseif (! $isBuy) {
                $scan['supplier'] = null;
            }
        }
        unset($scan['ai_provider'], $scan['ai_model']);

        // 3. Trả dữ liệu sang trang Đối soát kèm danh sách các bản chờ khác (nếu mở nhiều tab) và danh mục chọn nhanh
        return Inertia::render('Receipts/Review', [
            'scanId' => $pending['scan_id'],
            'scan' => $scan,
            'restaurant' => $restaurant,
            'type' => $pending['type'],
            'pendingScans' => $this->pendingStore->summaries($request),
            'categories' => ProductCategory::query()->orderBy('name')->get(['id', 'name', 'slug', 'scope']),
            'products' => Product::query()->orderBy('name')->get(['id', 'category_id', 'name', 'slug']),
            'suppliers' => $isBuy ? Supplier::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'tax_id', 'address']) : [],
        ]);
    }

    /**
     * Trả về ảnh gốc của bản quét tạm đang đối soát (xác thực đúng `scan_id`, chủ phiên và quyền chi nhánh).
     */
    public function pendingImage(Request $request): StreamedResponse
    {
        $requestedId = $request->query('scan');
        abort_unless(is_string($requestedId) && $requestedId !== '', 404);

        $pending = $this->pendingStore->find($request, $requestedId);
        abort_unless(is_array($pending), 404);

        $this->authorizePendingRestaurant($request, $pending);
        $path = $pending['image_path'] ?? null;
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Áp dụng dữ liệu người dùng đã chỉnh sửa ở màn hình Review, lưu hóa đơn chính thức vào DB
     * và chỉ xóa đúng bản quét tạm của `scan_id` đó (giữ nguyên các tab khác).
     */
    public function confirm(ReceiptConfirmRequest $request, ApplyReceiptReviewAction $reviewAction, SaveReceiptAction $saveAction): RedirectResponse
    {
        // 1. Khóa theo đúng scan_id để chống người dùng bấm Lưu đúp 2 lần liên tiếp cùng mili-giây
        $data = $request->validated();

        return $this->pendingStore->withScanLock($data['scan_id'], function () use ($request, $data, $reviewAction, $saveAction): RedirectResponse {
            // 2. Tra cứu chính xác bản quét theo scan_id gửi lên, xác thực quyền sở hữu & quyền chi nhánh
            $pending = $this->pendingStore->find($request, $data['scan_id']);
            if (! is_array($pending)) {
                if ($this->pendingStore->all($request) !== []) {
                    return redirect()->route('receipts.review')->withErrors(['scan_id' => 'Bản quét này không còn tồn tại hoặc đã được lưu/hủy. Hãy mở lại trang đối soát mới nhất.']);
                }

                return redirect()->route('receipts.scan')->withErrors(['image' => 'Phiên đối soát đã hết hạn hoặc đã được xử lý trước đó. Vui lòng quét lại hóa đơn.']);
            }
            $this->authorizePendingRestaurant($request, $pending);

            // 3. Ghép chỉnh sửa người dùng vào DTO, lưu chính thức vào DB rồi dọn đúng phiên scan_id vừa lưu
            $scan = $pending['scan'];
            $scan['receipt'] = $reviewAction->execute($scan['receipt'], $data);
            $invoice = $saveAction->execute(
                $scan, $pending['restaurant_id'], InvoiceType::from($pending['type']), $pending['image_path'],
                $request->boolean('is_taxable'), $request->boolean('allow_duplicate'),
            );
            $this->pendingStore->forget($request, $data['scan_id'], false);

            if ($request->user()?->hasPermission('invoices.view')) {
                return redirect()->route('invoices.show', $invoice)->with('success', 'Đã lưu hóa đơn và danh mục.');
            }

            return redirect()->route('receipts.scan')->with('success', 'Đã lưu hóa đơn và danh mục.');
        });
    }

    /**
     * Hủy đúng bản quét có `scan_id` được yêu cầu, xóa ảnh tạm tương ứng khỏi ổ đĩa
     * và giữ nguyên các bản quét tạm khác đang mở trong phiên.
     */
    public function discard(Request $request): RedirectResponse
    {
        $scanId = $request->input('scan_id');
        if (! is_string($scanId) || $scanId === '') {
            return redirect()->route('receipts.review')->withErrors(['scan_id' => 'Không xác định được bản quét cần hủy.']);
        }

        $pending = $this->pendingStore->find($request, $scanId);
        if (! is_array($pending)) {
            if ($this->pendingStore->all($request) !== []) {
                return redirect()->route('receipts.review')->withErrors(['scan_id' => 'Bản quét đã thay đổi hoặc đã được xử lý trước đó. Hãy mở lại trang đối soát mới nhất.']);
            }

            return redirect()->route('receipts.scan');
        }
        $restaurant = $this->authorizePendingRestaurant($request, $pending, allowMissing: true);

        $this->pendingStore->forget($request, $scanId, true);

        ActivityLogger::log(
            module: 'receipt',
            action: 'discard_scan',
            description: $restaurant !== null
                ? "Hủy bản quét chờ đối soát tại {$restaurant->name}"
                : 'Hủy bản quét chờ đối soát',
            subject: $restaurant,
            properties: array_filter([
                'scan_id' => $scanId,
                'type' => $pending['type'] ?? null,
            ]),
            companyId: $restaurant?->company_id,
            subjectLabel: $restaurant?->name ?? $scanId,
        );

        return redirect()->route('receipts.scan');
    }

    /**
     * Xác thực chủ sở hữu phiên quét tạm và quyền truy cập chi nhánh tương ứng.
     *
     * @param  array<string, mixed>  $pending
     */
    private function authorizePendingRestaurant(Request $request, array $pending, bool $withCompany = false, bool $allowMissing = false): ?Restaurant
    {
        if (isset($pending['user_id']) && (int) $pending['user_id'] !== $request->user()?->id) {
            abort(403);
        }

        $query = Restaurant::query();
        if ($withCompany) {
            $query->with('company:id,name');
        }
        $restaurant = $query->find($pending['restaurant_id'] ?? 0);

        if ($restaurant === null) {
            if ($allowMissing) {
                return null;
            }
            abort($withCompany ? 404 : 403);
        }

        abort_unless($request->user()?->canAccessRestaurant($restaurant), 403);

        return $restaurant;
    }
}
