/**
 * Module xử lý ảnh hóa đơn phía trình duyệt dùng Scanic (Rust/WASM):
 * tự nhận diện 4 góc bill, xoay ảnh, cắt & làm phẳng phối cảnh và xuất tệp JPEG.
 */

/** Tạo khung 4 góc mặc định thụt lề vào trong theo tỷ lệ (dùng khi ảnh khó nhận diện viền tự động). */
export function defaultCorners(width, height, insetRatio = 0.04) {
  const dx = Math.round(width * insetRatio);
  const dy = Math.round(height * insetRatio);
  return {
    topLeft: { x: dx, y: dy },
    topRight: { x: width - dx, y: dy },
    bottomRight: { x: width - dx, y: height - dy },
    bottomLeft: { x: dx, y: height - dy },
  };
}

/** Tạo tọa độ 4 góc bao trọn toàn bộ khung ảnh. */
export function fullImageCorners(width, height) {
  return {
    topLeft: { x: 0, y: 0 },
    topRight: { x: width, y: 0 },
    bottomRight: { x: width, y: height },
    bottomLeft: { x: 0, y: height },
  };
}

/**
 * Đọc tệp ảnh (File/Blob) lên Canvas 2D và giới hạn cạnh dài tối đa `maxEdge`
 * để thao tác kéo 4 góc mượt mà mà vẫn giữ rõ chữ nhỏ trên hóa đơn.
 */
export async function loadFileToCanvas(file, maxEdge = 2400) {
  const url = URL.createObjectURL(file);
  try {
    // 1. Nạp ảnh từ ObjectURL để đọc kích thước thực (naturalWidth × naturalHeight)
    const img = await new Promise((resolve, reject) => {
      const el = new Image();
      el.onload = () => resolve(el);
      el.onerror = () => reject(new Error('Không đọc được tệp ảnh hóa đơn.'));
      el.src = url;
    });

    // 2. Tính tỷ lệ thu nhỏ giữ cạnh dài tối đa `maxEdge`
    const longest = Math.max(img.naturalWidth, img.naturalHeight);
    const scale = longest > maxEdge ? maxEdge / longest : 1;
    const width = Math.max(1, Math.round(img.naturalWidth * scale));
    const height = Math.max(1, Math.round(img.naturalHeight * scale));

    // 3. Vẽ ảnh lên Canvas 2D với chất lượng làm mịn cao
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    if (!ctx) throw new Error('Trình duyệt không hỗ trợ xử lý ảnh Canvas 2D.');
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(img, 0, 0, width, height);
    return canvas;
  } finally {
    // 4. Luôn giải phóng ObjectURL tạm sau khi vẽ xong
    URL.revokeObjectURL(url);
  }
}

/** Xoay ảnh trên Canvas 90 độ theo chiều kim đồng hồ. */
export function rotateCanvas90(sourceCanvas) {
  const out = document.createElement('canvas');
  out.width = sourceCanvas.height;
  out.height = sourceCanvas.width;
  const ctx = out.getContext('2d', { willReadFrequently: true });
  ctx.translate(out.width / 2, out.height / 2);
  ctx.rotate(Math.PI / 2);
  ctx.drawImage(sourceCanvas, -sourceCanvas.width / 2, -sourceCanvas.height / 2);
  return out;
}

/**
 * Tự động nhận diện 4 góc tờ hóa đơn bằng Scanic (tối ưu tỷ lệ dọc dài cho bill siêu thị),
 * trả về khung mặc định nếu không tìm được viền đủ tin cậy.
 */
export async function detectReceiptCorners(sourceCanvas) {
  try {
    // 1. Tải động Scanic và chạy nhận diện 4 góc tối ưu cho bill dọc dài (tỷ lệ tới 6.5:1)
    const { scanDocument } = await import('scanic');
    const result = await scanDocument(sourceCanvas, {
      mode: 'detect',
      maxProcessingDimension: 900,
      maxDocumentAspectRatio: 6.5,
      minDocumentCoverageRatio: 0.08,
      enableDetectionCascade: true,
    });

    // 2. Kiểm tra đủ 4 góc hợp lệ/độ tin cậy rồi kẹp tọa độ nằm gọn trong khung ảnh
    const c = result?.corners;
    const confidence = typeof result?.confidence === 'number' ? result.confidence : 0;
    const plausible = Boolean(
      result?.success
      && c?.topLeft && c?.topRight && c?.bottomRight && c?.bottomLeft
      && (result.isValid !== false || confidence >= 0.32),
    );

    if (plausible) {
      return {
        detected: true,
        confidence,
        corners: clampCorners(c, sourceCanvas.width, sourceCanvas.height),
      };
    }
  } catch {
    // Gracefully fall back to manual inset corners if WASM/detection fails
  }

  // 3. Dự phòng khung thụt lề 5% để người dùng tự kéo chỉnh khi không bắt được viền tự động
  return {
    detected: false,
    confidence: 0,
    corners: defaultCorners(sourceCanvas.width, sourceCanvas.height, 0.05),
  };
}

/** Giới hạn tọa độ 4 góc nằm gọn trong kích thước ảnh [0..width, 0..height]. */
function clampCorners(corners, width, height) {
  const clamp = (pt) => ({
    x: Math.max(0, Math.min(width, Number(pt.x) || 0)),
    y: Math.max(0, Math.min(height, Number(pt.y) || 0)),
  });
  return {
    topLeft: clamp(corners.topLeft),
    topRight: clamp(corners.topRight),
    bottomRight: clamp(corners.bottomRight),
    bottomLeft: clamp(corners.bottomLeft),
  };
}

/**
 * Cắt và làm phẳng phối cảnh vùng hóa đơn theo 4 góc bằng Scanic, sau đó giới hạn cạnh dài tối đa `maxEdge`.
 */
export async function warpReceiptCanvas(sourceCanvas, corners, maxEdge = 2048) {
  // 1. Kẹp tọa độ 4 góc hợp lệ và cắt làm phẳng phối cảnh bằng Scanic
  const { extractDocument } = await import('scanic');
  const clamped = clampCorners(corners, sourceCanvas.width, sourceCanvas.height);
  const result = await extractDocument(sourceCanvas, clamped, { output: 'canvas' });

  if (!result?.success || !result.output) {
    throw new Error('Không thể cắt và làm phẳng vùng đã chọn. Hãy kiểm tra 4 góc không bị chồng chéo.');
  }

  // 2. Giữ nguyên ảnh kết quả nếu cạnh dài đã nhỏ hơn hoặc bằng `maxEdge`
  const raw = result.output;
  const longest = Math.max(raw.width, raw.height);
  if (longest <= maxEdge) {
    return raw;
  }

  // 3. Thu nhỏ ảnh về cạnh dài tối đa `maxEdge` để tối ưu dung lượng gửi lên AI
  const scale = maxEdge / longest;
  const resized = document.createElement('canvas');
  resized.width = Math.max(1, Math.round(raw.width * scale));
  resized.height = Math.max(1, Math.round(raw.height * scale));
  const ctx = resized.getContext('2d', { willReadFrequently: true });
  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = 'high';
  ctx.drawImage(raw, 0, 0, resized.width, resized.height);
  return resized;
}

/** Xuất Canvas hóa đơn đã làm phẳng thành tệp JPEG (File) sẵn sàng gửi lên máy chủ. */
export function canvasToReceiptFile(canvas, originalName = 'bill.jpg', quality = 0.9) {
  return new Promise((resolve, reject) => {
    canvas.toBlob(
      (blob) => {
        if (!blob) {
          reject(new Error('Không xuất được ảnh hóa đơn sau khi làm phẳng.'));
          return;
        }
        const base = (originalName || 'bill').replace(/\.[^.]+$/, '');
        resolve(new File([blob], `${base}-flat.jpg`, { type: 'image/jpeg' }));
      },
      'image/jpeg',
      quality,
    );
  });
}
