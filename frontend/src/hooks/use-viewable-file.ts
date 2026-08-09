import { useEffect, useState } from 'react';
import { resolveFileUrl } from '@/lib/api';
import { isHeicAttachment, toViewableUrl } from '@/lib/heic';

interface ViewableFile {
  /** URL to render or link to — the original unless a conversion was needed. */
  url: string;
  /** A HEIC is being decoded right now. */
  converting: boolean;
  /** The file is a HEIC the browser couldn't decode. */
  failed: boolean;
}

/**
 * The URL a browser can actually display for a stored attachment.
 *
 * iPhone photos land as HEIC, which no browser renders and the server (GD, no
 * libheif) can't transcode. Uploads have been converted client-side for a
 * while, but files stored before that — and any whose conversion failed and
 * were attached as-is — are still HEIC. This decodes them on the way out, so
 * "unviewable attachment" stops depending on when the file was uploaded.
 *
 * Non-HEIC files short-circuit: no fetch, no state churn, just the URL.
 */
export function useViewableFile(
  rawUrl?: string | null,
  fileType?: string | null,
  fileName?: string | null,
): ViewableFile {
  const src = resolveFileUrl(rawUrl);
  const needsConversion = !!src && isHeicAttachment(fileType, fileName);

  const [url, setUrl] = useState(src);
  const [converting, setConverting] = useState(needsConversion);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    if (!needsConversion) {
      setUrl(src);
      setConverting(false);
      setFailed(false);
      return;
    }

    let cancelled = false;
    setConverting(true);
    setFailed(false);

    toViewableUrl(src)
      .then((blobUrl) => {
        if (cancelled) return;
        setUrl(blobUrl);
        setConverting(false);
      })
      .catch(() => {
        if (cancelled) return;
        // Keep pointing at the original: downloading a HEIC someone can open in
        // Photos beats a dead link.
        setUrl(src);
        setConverting(false);
        setFailed(true);
      });

    return () => {
      cancelled = true;
    };
  }, [src, needsConversion]);

  return { url, converting, failed };
}
