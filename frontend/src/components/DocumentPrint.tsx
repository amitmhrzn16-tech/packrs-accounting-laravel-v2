import { useEffect } from 'react';

/**
 * A generated document on paper.
 *
 * A4 portrait with real margins, because these are agreements that get signed,
 * filed, and occasionally shown to a labour officer. No PDF library: the
 * browser's own print dialog writes the PDF, as the expense voucher, the NCM
 * settlement and the COD report already do — and it is also what renders the
 * Devanagari half of a bilingual clause without a font to install on the server.
 *
 * The body arrives as HTML rendered by the server, which is the same string that
 * was previewed and the same one stored against the issued document. One
 * renderer, so a signed copy cannot differ from what was on screen.
 */
export default function DocumentPrint({
  bodyHtml,
  onClose,
  autoPrint = true,
}: {
  bodyHtml: string;
  onClose: () => void;
  autoPrint?: boolean;
}) {
  useEffect(() => {
    if (!autoPrint) return;
    const t = setTimeout(() => window.print(), 150);
    const done = () => onClose();
    window.addEventListener('afterprint', done);
    return () => {
      clearTimeout(t);
      window.removeEventListener('afterprint', done);
    };
  }, [autoPrint, onClose]);

  return (
    <div className="fixed inset-0 z-50 overflow-auto bg-white p-6 print:p-0">
      <style>{`
        @page { size: A4 portrait; margin: 18mm 16mm; }
        @media print {
          body * { visibility: hidden; }
          .doc-print, .doc-print * { visibility: visible; }
          .doc-print { position: absolute; inset: 0; }
          .no-print { display: none !important; }
        }
        .doc-print {
          /* The Devanagari faces sit at the end of the base stack, not only on
             .np: a section heading reads "1. Appointment & Designation
             (नियुक्ति र पद)" and the Nepali half of it is not in a .np element.
             Font fallback picks them up per character, so a serif heading keeps
             its serif Latin and gets real Devanagari glyphs rather than tofu. */
          font-family: "Times New Roman", Georgia, "Kalimati", "Mangal",
                       "Noto Serif Devanagari", "Noto Sans Devanagari", "Nirmala UI", serif;
          font-size: 10.5pt;
          line-height: 1.5;
          color: #000;
        }
        /* The Nepali half of each clause. A Devanagari stack first, so the
           script renders with its own typeface where one is installed rather
           than falling back to tofu. */
        .doc-print .np {
          font-family: "Kalimati", "Preeti", "Mangal", "Noto Sans Devanagari",
                       "Nirmala UI", sans-serif;
          font-size: 10pt;
          line-height: 1.6;
        }
        .doc-print .doc-company { font-size: 15pt; font-weight: bold; text-align: center; margin: 0; }
        .doc-print .doc-letterhead { text-align: center; font-size: 9pt; margin: 1pt 0; }
        .doc-print .doc-title {
          font-size: 12pt; font-weight: bold; text-align: center;
          margin: 14pt 0 10pt; padding-bottom: 4pt; border-bottom: 1.5pt solid #000;
        }
        .doc-print .doc-meta { font-size: 9.5pt; margin: 8pt 0; }
        .doc-print h3.doc-section { font-size: 11pt; margin: 12pt 0 4pt; }
        .doc-print h4.doc-section { font-size: 10pt; margin: 10pt 0 2pt; letter-spacing: .4pt; }
        .doc-print p { margin: 4pt 0; text-align: justify; }
        .doc-print ul.doc-duties { margin: 4pt 0 4pt 16pt; padding: 0; }
        .doc-print ul.doc-duties li { margin-bottom: 5pt; }
        .doc-print .doc-sign { margin-top: 14pt; }
        .doc-print .doc-enclosure { margin-top: 12pt; font-size: 9pt; font-style: italic; }
        /* A clause should not be split across a page break mid-sentence, and a
           signature block separated from what it signs is worse than a short
           page. */
        .doc-print h3, .doc-print h4 { break-after: avoid; page-break-after: avoid; }
        .doc-print p, .doc-print li { break-inside: avoid; page-break-inside: avoid; }
      `}</style>

      <div className="no-print mx-auto mb-4 flex max-w-[190mm] justify-end gap-2">
        <button className="rounded border px-3 py-1 text-sm" onClick={() => window.print()}>
          Print / Save as PDF
        </button>
        <button className="rounded border px-3 py-1 text-sm" onClick={onClose}>
          Close
        </button>
      </div>

      {/* The server rendered and escaped every value that went into this. */}
      <div
        className="doc-print mx-auto max-w-[190mm]"
        dangerouslySetInnerHTML={{ __html: bodyHtml }}
      />
    </div>
  );
}
