/**
 * Bộ hàm tiện ích định dạng tiền tệ, số thập phân, ngày giờ và tạo slug tiếng Việt cho giao diện.
 */

/** Định dạng số tiền kèm đơn vị tiền tệ (VD: 33,12 €). */
export const money = (value, currency = 'EUR') => new Intl.NumberFormat('de-DE', {
  style: 'currency', currency: currency || 'EUR', maximumFractionDigits: 2,
}).format(Number(value || 0));

/** Định dạng số theo chuẩn Việt Nam với số chữ số thập phân chỉ định. */
export const number = (value, digits = 0) => new Intl.NumberFormat('vi-VN', {
  minimumFractionDigits: digits, maximumFractionDigits: digits,
}).format(Number(value || 0));

/** Chuyển chuỗi ngày giờ SQL ("YYYY-MM-DD HH:mm:ss") sang đối tượng Date theo giờ địa phương. */
const toDate = (value) => new Date(typeof value === 'string' && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(value) ? value.replace(' ', 'T') : value);

/** Định dạng ngày kèm giờ phút (dd/mm/yyyy HH:mm); trả về "—" nếu rỗng. */
export const date = (value) => value ? new Intl.DateTimeFormat('vi-VN', {
  day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
}).format(toDate(value)) : '—';

/** Định dạng chỉ ngày tháng năm (dd/mm/yyyy); trả về "—" nếu rỗng. */
export const day = (value) => value ? new Intl.DateTimeFormat('vi-VN', {
  day: '2-digit', month: '2-digit', year: 'numeric',
}).format(toDate(value)) : '—';

/** Chuyển chuỗi tiếng Việt có dấu thành slug không dấu viết thường ngăn cách bằng dấu gạch ngang. */
export const slug = (value) => (value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '')
  .replace(/đ/g, 'd').replace(/Đ/g, 'D').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
