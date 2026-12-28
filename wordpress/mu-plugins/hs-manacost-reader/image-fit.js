(() => {
  'use strict';
  const types = new Set(['image/jpeg', 'image/png', 'image/webp']);
  const maxBytes = 4 * 1024 * 1024, maxPixels = 16e6; // The service refuses more, whatever the picture is.

  /**
   * Make a large picture small before the upload: the service keeps a small copy anyway,
   * refuses a phone photo of ten megabytes, and a slow connection does not carry it in time.
   * A picture within `weight` and `edge` goes as it is. `square` cuts the middle to that side.
   * Null means a file over the limit that this browser cannot make smaller.
   */
  window.hsManacostReaderFitImage = async (file, source, { edge, weight, square = 0 }) => {
    try {
      const image = new Image();
      await new Promise((resolve, reject) => { image.onload = resolve; image.onerror = reject; image.src = source; });
      const { naturalWidth: width, naturalHeight: height } = image, longest = Math.max(width, height);
      if (file.size > weight || longest > edge) {
        const canvas = document.createElement('canvas');
        const cutWidth = square ? Math.min(width, height) : width, cutHeight = square ? cutWidth : height;
        const scale = Math.min(1, (square || edge) / Math.max(cutWidth, cutHeight));
        canvas.width = Math.max(1, Math.round(cutWidth * scale)); canvas.height = Math.max(1, Math.round(cutHeight * scale));
        const context = canvas.getContext('2d');
        // A browser that hides its canvas gives noise back: such a photo goes as it is. A shift that nobody sees is fine.
        context.fillStyle = '#123456'; context.fillRect(0, 0, 1, 1);
        const probe = context.getImageData(0, 0, 1, 1).data;
        if ([18, 52, 86, 255].some((value, index) => Math.abs(probe[index] - value) > 8)) throw new Error('canvas_hidden');
        context.clearRect(0, 0, 1, 1);
        context.imageSmoothingQuality = 'high';
        context.drawImage(image, (width - cutWidth) / 2, (height - cutHeight) / 2, cutWidth, cutHeight, 0, 0, canvas.width, canvas.height);
        const encode = type => new Promise(resolve => canvas.toBlob(resolve, type, 0.9));
        let small = await encode('image/webp');
        // Safari has no WebP and gives PNG, ten times heavier for a photo. PNG stays for pictures that may be transparent.
        if (small?.type !== 'image/webp' && (file.type === 'image/jpeg' || small?.size > maxBytes)) small = await encode('image/jpeg');
        if (small && types.has(small.type) && (small.size < file.size || width * height > maxPixels)) return small;
      }
    } catch { /* The service gives its own answer about a file that this browser cannot read. */ }
    return file.size > maxBytes ? null : file;
  };
})();
