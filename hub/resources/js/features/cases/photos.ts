import type { CaseLimits } from './types';

/*
 * Una foto del celular pesa 4 o 5 MB: antes de subirla se achica (0.91.0), igual que en la página pública de los casos
 * (`resources/views/cases/_script.blade.php`). También pasa a JPG las que el navegador sabe leer y la app no recibe (HEIC de un iPhone).
 */

const SIDE = 1800;
/** Por debajo de esto no vale la pena. */
const LIGHT = 400 * 1024;

export async function lighter(file: File, limits: Pick<CaseLimits, 'types'>): Promise<File> {
    const readable = limits.types.includes(file.type);
    if (!file.type.startsWith('image/') || (readable && file.size <= LIGHT) || typeof createImageBitmap !== 'function') return file;
    try {
        const bitmap = await createImageBitmap(file);
        const scale = Math.min(1, SIDE / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);
        const ink = canvas.getContext('2d');
        if (ink === null) return file;
        // Un PNG con transparencia quedaría en negro.
        ink.fillStyle = '#fff';
        ink.fillRect(0, 0, canvas.width, canvas.height);
        ink.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close();
        const blob = await new Promise<Blob | null>((done) => canvas.toBlob(done, 'image/jpeg', 0.85));
        if (blob === null || (readable && blob.size >= file.size)) return file;
        return new File([blob], `${file.name.replace(/\.\w{1,5}$/, '')}.jpg`, { type: 'image/jpeg', lastModified: file.lastModified });
    } catch {
        // Este navegador no la sabe leer: si es de las que recibe la app, sube como está.
        return file;
    }
}

/** Lo que ofrece el selector de archivos: las fotos en cualquier formato (se pasan a JPG) y los PDF. */
export const ACCEPT = 'image/*,application/pdf';
