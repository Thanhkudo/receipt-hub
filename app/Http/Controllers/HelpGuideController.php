<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\HelpGuideRequest;
use App\Models\HelpGuide;
use App\Services\ActivityLogger;
use Database\Seeders\HelpGuideSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controller cấu hình tài liệu Hướng dẫn sử dụng theo từng đường dẫn URL (`help_guides`).
 * Chỉ tài khoản quản trị toàn hệ thống được truy cập trang cấu hình và tạo/sửa/xóa;
 * mọi tài khoản đã đăng nhập đều xem được hướng dẫn tương ứng URL hiện tại qua nút ở header.
 */
final class HelpGuideController extends Controller
{
    /**
     * Hiển thị màn hình danh sách & cấu hình hướng dẫn sử dụng theo URL.
     */
    public function index(Request $request): Response
    {
        abort_unless($request->user()?->hasPermission('help_guides.manage'), 403);

        $guides = HelpGuide::query()
            ->with(['creator:id,name', 'updater:id,name'])
            ->orderBy('sort_order')
            ->orderBy('url_pattern')
            ->get()
            ->map(fn (HelpGuide $g): array => [
                'id' => $g->id,
                'url_pattern' => $g->url_pattern,
                'page_label' => HelpGuide::labelForPattern($g->url_pattern),
                'title' => $g->title,
                'summary' => $g->summary,
                'content' => $g->content,
                'is_active' => $g->is_active,
                'sort_order' => $g->sort_order,
                'creator' => $g->creator ? ['id' => $g->creator->id, 'name' => $g->creator->name] : null,
                'updater' => $g->updater ? ['id' => $g->updater->id, 'name' => $g->updater->name] : null,
                'created_at' => $g->created_at?->toDateTimeString(),
                'updated_at' => $g->updated_at?->toDateTimeString(),
            ]);

        $suggestedUrls = collect(HelpGuide::PAGE_LABELS)
            ->map(fn (string $label, string $pattern): array => ['pattern' => $pattern, 'label' => $label])
            ->values()
            ->all();

        $configuredPatterns = $guides->pluck('url_pattern')->flip();
        $missingDefaultCount = collect(HelpGuideSeeder::definitions())
            ->filter(fn (array $def): bool => ! $configuredPatterns->has(HelpGuide::normalizeUrlPattern($def['url_pattern'])))
            ->count();

        $rawPrefill = trim((string) $request->query('url', ''));
        $editId = $request->query('edit');

        return Inertia::render('HelpGuides/Index', [
            'guides' => $guides,
            'suggestedUrls' => $suggestedUrls,
            'missingDefaultCount' => $missingDefaultCount,
            'prefillUrl' => $rawPrefill !== '' ? HelpGuide::normalizeUrlPattern($rawPrefill) : '',
            'editId' => is_numeric($editId) ? (int) $editId : null,
        ]);
    }

    /**
     * Tự động bổ sung dữ liệu hướng dẫn mẫu cho mọi màn hình còn thiếu (không ghi đè bài đã chỉnh sửa).
     */
    public function seedMissing(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('help_guides.manage'), 403);

        $createdPatterns = ActivityLogger::withoutLogging(static fn (): array => HelpGuideSeeder::seedMissing());
        $count = count($createdPatterns);

        if ($count > 0) {
            ActivityLogger::log(
                module: 'help_guide',
                action: 'created',
                description: "Tự động bổ sung {$count} hướng dẫn sử dụng cho các trang còn thiếu",
                properties: [
                    'count' => $count,
                    'urls' => $createdPatterns,
                ],
                subjectLabel: "{$count} trang hướng dẫn",
            );

            return back()->with('success', "Đã tự động bổ sung {$count} hướng dẫn cho các trang còn thiếu.");
        }

        return back()->with('success', 'Tất cả các trang trong hệ thống đã có đủ hướng dẫn sử dụng.');
    }

    /**
     * Tạo mới một hướng dẫn sử dụng gắn với một đường dẫn URL cụ thể hoặc mẫu wildcard.
     */
    public function store(HelpGuideRequest $request): RedirectResponse
    {
        $data = $request->validated();

        HelpGuide::query()->create([
            'url_pattern' => $data['url_pattern'],
            'title' => $data['title'],
            'summary' => $data['summary'] ?? null,
            'content' => $data['content'],
            'is_active' => (bool) ($data['is_active'] ?? true),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ]);

        return back()->with('success', 'Đã tạo hướng dẫn sử dụng.');
    }

    /**
     * Cập nhật nội dung, URL hoặc trạng thái hiển thị của một hướng dẫn sử dụng hiện có.
     */
    public function update(HelpGuideRequest $request, HelpGuide $helpGuide): RedirectResponse
    {
        $data = $request->validated();

        $helpGuide->update([
            'url_pattern' => $data['url_pattern'],
            'title' => $data['title'],
            'summary' => $data['summary'] ?? null,
            'content' => $data['content'],
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $helpGuide->is_active,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ]);

        return back()->with('success', 'Đã cập nhật hướng dẫn sử dụng.');
    }

    /**
     * Bật hoặc tạm ẩn nhanh một hướng dẫn sử dụng ngay trên bảng danh sách.
     */
    public function toggle(Request $request, HelpGuide $helpGuide): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('help_guides.manage'), 403);

        $helpGuide->update(['is_active' => ! $helpGuide->is_active]);

        return back()->with('success', $helpGuide->is_active ? 'Đã bật hiển thị hướng dẫn.' : 'Đã tạm ẩn hướng dẫn.');
    }

    /**
     * Tải lên ảnh minh họa (JPG, PNG, WebP, GIF tối đa 5 MB) để nhúng trực tiếp vào nội dung hướng dẫn.
     */
    public function uploadImage(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasPermission('help_guides.manage'), 403);

        $validated = $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
        ], [
            'image.required' => 'Vui lòng chọn tệp ảnh minh họa.',
            'image.image' => 'Tệp tải lên phải là định dạng hình ảnh hợp lệ.',
            'image.mimes' => 'Chỉ hỗ trợ ảnh JPG, PNG, WebP hoặc GIF.',
            'image.max' => 'Ảnh minh họa không được vượt quá 5 MB.',
        ]);

        $file = $validated['image'];
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'png');
        if ($ext === 'jpeg') {
            $ext = 'jpg';
        }

        $filename = Str::uuid()->toString().'.'.$ext;
        $file->storeAs('help-guides', $filename, 'local');

        $url = "/help-guides/images/{$filename}";
        $alt = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $cleanAlt = trim((string) preg_replace('/[\[\]\(\)\r\n]+/', ' ', $alt)) ?: 'Ảnh minh họa';

        ActivityLogger::log(
            module: 'help_guide',
            action: 'upload_image',
            description: "Tải ảnh minh họa hướng dẫn: {$cleanAlt}",
            properties: [
                'url' => $url,
                'filename' => $filename,
            ],
            subjectLabel: $cleanAlt,
        );

        return response()->json([
            'url' => $url,
            'alt' => $cleanAlt,
            'markdown' => "![{$cleanAlt}]({$url})",
        ]);
    }

    /**
     * Phục vụ tệp ảnh minh họa hướng dẫn đã tải lên (mọi tài khoản đã đăng nhập đều xem được).
     */
    public function image(string $filename): StreamedResponse
    {
        abort_unless(preg_match('/^[a-zA-Z0-9._-]+$/', $filename) === 1, 404);

        $path = 'help-guides/'.$filename;
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /**
     * Xóa vĩnh viễn một cấu hình hướng dẫn sử dụng.
     */
    public function destroy(Request $request, HelpGuide $helpGuide): RedirectResponse
    {
        abort_unless($request->user()?->hasPermission('help_guides.manage'), 403);

        $helpGuide->delete();

        return back()->with('success', 'Đã xóa hướng dẫn sử dụng.');
    }
}
