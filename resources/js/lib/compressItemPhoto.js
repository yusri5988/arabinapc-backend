// Compress one still photo at a time. Keep the original if the browser cannot
// encode it, or if converting it would increase the upload size.
export async function compressItemPhoto(file) {
    if (file.size <= 500000 || !['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) return file;

    let bitmap;
    let canvas;
    try {
        bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        const scale = Math.min(1, 1920 / Math.max(bitmap.width, bitmap.height));
        canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(bitmap.width * scale));
        canvas.height = Math.max(1, Math.round(bitmap.height * scale));
        const context = canvas.getContext('2d');
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.8));
        if (!blob || !blob.size || blob.size >= file.size || blob.type !== 'image/jpeg') return file;
        return new File([blob], file.name.replace(/\.[^.]*$/, '') + '.jpg', {
            type: blob.type, lastModified: file.lastModified,
        });
    } catch {
        return file;
    } finally {
        bitmap?.close();
        if (canvas) canvas.width = canvas.height = 0;
    }
}
