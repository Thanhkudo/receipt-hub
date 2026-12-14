/**
 * Composable kiểm tra quyền RBAC phía giao diện dựa trên `page.props.auth.permissions` do Inertia chia sẻ.
 * Giúp tự động ẩn/hiện mục menu, thẻ thao tác nhanh và nút thêm/sửa/xóa đúng theo vai trò người dùng.
 */
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

export function usePermissions() {
  const page = usePage();

  const hasGlobalAccess = computed(() => Boolean(page.props.auth?.user?.has_global_access));
  const permissions = computed(() => (Array.isArray(page.props.auth?.permissions) ? page.props.auth.permissions : []));

  /** Kiểm tra người dùng hiện tại có mã quyền cụ thể hay không. */
  function can(code) {
    if (hasGlobalAccess.value) return true;
    return permissions.value.includes(code);
  }

  /** Kiểm tra người dùng hiện tại có ít nhất một mã quyền trong danh sách hay không. */
  function canAny(codes = []) {
    if (hasGlobalAccess.value) return true;
    return codes.some((code) => permissions.value.includes(code));
  }

  return {
    can,
    canAny,
    hasGlobalAccess,
    permissions,
  };
}
