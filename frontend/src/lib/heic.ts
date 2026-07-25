import { toast } from 'sonner';

/**
 * iPhones hand over HEIC/HEIF images, which browsers can't display and the
 * server (GD, no libheif) can't convert. Convert to JPEG in the browser before
 * upload so every stored image is viewable everywhere. The heic2any WASM is
 * imported lazily, so it only loads when someone actually attaches a HEIC.
 */
export function isHeic(file: File): boolean {
  return /image\/hei[cf]/i.test(file.type) || /\.hei[cf]$/i.test(file.name);
}

export async function convertHeicToJpeg(file: File): Promise<File> {
  if (!isHeic(file)) return file;
  try {
    const heic2any = (await import('heic2any')).default;
    const out = await heic2any({ blob: file, toType: 'image/jpeg', quality: 0.9 });
    const blob = Array.isArray(out) ? out[0] : out;
    const base = file.name.replace(/\.hei[cf]$/i, '');
    const newName = `${base || 'image'}.jpg`;
    return new File([blob], newName, { type: 'image/jpeg', lastModified: Date.now() });
  } catch {
    // Conversion failed — keep the original so the attachment isn't lost.
    toast.error(`Couldn't convert ${file.name} to JPEG; attaching original`);
    return file;
  }
}

/** Convert any HEIC/HEIF files in a list to JPEG, leaving others untouched. */
export async function convertHeicList(files: File[]): Promise<File[]> {
  if (!files.some(isHeic)) return files;
  return Promise.all(files.map(convertHeicToJpeg));
}

/** File-picker accept string that includes HEIC alongside pdf + images. */
export const IMAGE_UPLOAD_ACCEPT = '.pdf,.heic,.heif,image/*';
