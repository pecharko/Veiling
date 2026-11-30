(() => {
  'use strict';

  // Decoder license and corresponding source: heic-to-1.6.7.LICENSE.html
  const decoderUrl = new URL('heic-to-1.6.7.js', document.currentScript.src);
  const extensions = new Map([
    ['image/jpeg', 'jpg'], ['image/png', 'png'], ['image/webp', 'webp'],
  ]);
  const isHeif = file => /\.(heic|heif)$/i.test(file.name) || /^image\/(heic|heif)(-sequence)?$/i.test(file.type);
  const maxUploadBytes = 16 * 1024 * 1024;
  const validAdminPhoto = file => file.size > 0 && file.size <= maxUploadBytes &&
    (extensions.has(file.type) || isHeif(file) ||
      ((!file.type || file.type === 'application/octet-stream') && /\.(jpe?g|png|webp)$/i.test(file.name)));
  const uploadName = (stem, blob) => stem + '.' + extensions.get(blob.type);

  async function optimize(file, maxBytes) {
    if (isHeif(file) && file.size > maxUploadBytes) throw new Error('HEIC- en HEIF-foto’s mogen maximaal 16 MB groot zijn.');
    const url = URL.createObjectURL(file);
    const image = new Image();
    let bitmap;
    const canvas = document.createElement('canvas');
    try {
      image.src = url;
      try {
        await image.decode();
      } catch (error) {
        if (!isHeif(file)) throw error;
        const { heicTo } = await import(decoderUrl.href);
        bitmap = await heicTo({ blob: file, type: 'bitmap' });
      }
      const width = bitmap ? bitmap.width : image.naturalWidth;
      const height = bitmap ? bitmap.height : image.naturalHeight;
      if (isHeif(file) && width * height > 48000000) throw new Error('De foto mag maximaal 48 megapixel groot zijn.');
      const scale = Math.min(1, 1800 / Math.max(width, height));
      canvas.width = Math.max(1, Math.round(width * scale));
      canvas.height = Math.max(1, Math.round(height * scale));
      canvas.getContext('2d').drawImage(bitmap || image, 0, 0, canvas.width, canvas.height);
      // Unsupported canvas encoders may return PNG. The server also accepts
      // PNG and JPEG and still stores the validated image as WebP.
      for (const type of ['image/webp', 'image/jpeg']) {
        for (const quality of [.88, .75, .6, .45]) {
          const blob = await new Promise(resolve => canvas.toBlob(resolve, type, quality));
          if (blob?.size > 0 && blob.size <= maxBytes && extensions.has(blob.type)) return blob;
          if (blob?.type !== type) break;
        }
      }
      throw new Error('Foto niet verwerkt.');
    } finally {
      bitmap?.close();
      URL.revokeObjectURL(url);
      canvas.width = canvas.height = 1;
    }
  }

  async function convertHeif(file) {
    const blob = await optimize(file, 16 * 1024 * 1024);
    const name = uploadName(file.name.replace(/\.[^.]+$/, ''), blob);
    return new File([blob], name, { type: blob.type, lastModified: file.lastModified });
  }

  function replaceSelectedFile(input, file) {
    const transfer = new DataTransfer();
    transfer.items.add(file);
    input.files = transfer.files;
  }

  window.photoUpload = { maxUploadBytes, isHeif, validAdminPhoto, optimize, convertHeif, replaceSelectedFile, uploadName };
})();
