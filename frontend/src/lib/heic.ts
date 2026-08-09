import { toast } from 'sonner';

/**
 * iPhones hand over HEIC/HEIF images, which browsers can't display and the
 * server (GD, no libheif) can't convert. Everything here turns them into JPEG
 * in the browser — on the way in (upload) and on the way out (viewing files
 * that were stored before that worked).
 *
 * Decoding is done by `heic-to`, which vendors libheif 1.19. The previous
 * decoder, heic2any 0.0.4, bundled a libheif old enough to reject every HDR
 * photo a recent iPhone takes: those are 10-bit HEVC (ftyp brand `heix`, with
 * `tmap`/`MiHB` gain-map brands alongside) and it failed them with
 * ERR_LIBHEIF format not supported. Every HEIC sitting unconverted in storage
 * is one of those.
 */
export function isHeic(file: File): boolean {
  return /image\/hei[cf]/i.test(file.type) || /\.hei[cf]$/i.test(file.name);
}

/**
 * The decoder, loaded lazily — it carries a WASM build of libheif and has no
 * business being in the initial bundle when most sessions never open a HEIC.
 */
async function decodeToJpegBlob(blob: Blob): Promise<Blob> {
  const { heicTo } = await import('heic-to');

  return heicTo({ blob, type: 'image/jpeg', quality: 0.9 });
}

export async function convertHeicToJpeg(file: File): Promise<File> {
  if (!isHeic(file)) return file;
  try {
    const out = await decodeToJpegBlob(file);
    const base = file.name.replace(/\.hei[cf]$/i, '');
    return new File([out], `${base || 'image'}.jpg`, {
      type: 'image/jpeg',
      lastModified: Date.now(),
    });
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

// ---------------------------------------------------------------- viewing

/**
 * Is this *stored* attachment a HEIC? Converting on upload only helps files
 * uploaded after that worked — anything already in storage, plus anything
 * whose conversion failed and was attached as-is, is still HEIC and still
 * unviewable.
 */
export function isHeicAttachment(fileType?: string | null, fileName?: string | null): boolean {
  return /image\/hei[cf]/i.test(fileType ?? '') || /\.hei[cf]$/i.test(fileName ?? '');
}

/**
 * Source URL → a promise of a displayable blob: URL. Cached for the life of
 * the page: the same photo is often attached to several entries (one file in
 * this vault is linked to five), and decoding it once per card is wasteful.
 *
 * Object URLs are deliberately never revoked. They live as long as the
 * document, which is exactly the window over which a cached entry can still be
 * handed out — revoking on component unmount would break every other card
 * still showing the same file.
 */
const converted = new Map<string, Promise<string>>();

// Decoding is WASM and pegs a core. Two at a time keeps a page with a dozen of
// them from locking up the tab on a mid-range phone.
const MAX_CONCURRENT = 2;
let active = 0;
const queue: Array<() => void> = [];

function acquire(): Promise<void> {
  if (active < MAX_CONCURRENT) {
    active++;
    return Promise.resolve();
  }
  return new Promise((resolve) => queue.push(() => { active++; resolve(); }));
}

function release(): void {
  active--;
  queue.shift()?.();
}

/**
 * Fetch a stored HEIC and hand back a JPEG blob: URL the browser can render.
 *
 * Rejects rather than falling back to the source URL — the caller decides what
 * a failure looks like, and silently returning a URL that shows nothing is
 * worse than saying the preview is unavailable.
 */
export function toViewableUrl(src: string): Promise<string> {
  const cached = converted.get(src);
  if (cached) return cached;

  const task = (async () => {
    await acquire();
    try {
      // The signed download URL needs no session, but credentials are included
      // so this also works against the cookie SPA's same-origin /api/files.
      const res = await fetch(src, { credentials: 'include' });
      if (!res.ok) throw new Error(`HTTP ${res.status}`);

      return URL.createObjectURL(await decodeToJpegBlob(await res.blob()));
    } finally {
      release();
    }
  })();

  // A failed conversion must not be cached as a permanent failure — a retry on
  // the next render (or after the network recovers) should be allowed to work.
  task.catch(() => converted.delete(src));
  converted.set(src, task);

  return task;
}
