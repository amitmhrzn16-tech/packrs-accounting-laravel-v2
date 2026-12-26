import { Copy, Download } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { isTokenMode } from '@/lib/api';
import { backupCodesText } from '@/lib/twoFactor';

/** The ten codes, on screen this once: the server keeps only their hashes. */
export default function BackupCodes({ codes, email }: { codes: string[]; email: string }) {
  function download() {
    const url = URL.createObjectURL(new Blob([backupCodesText(codes, email, new Date())], { type: 'text/plain' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = 'packrs-accounting-backup-codes.txt';
    link.click();
    URL.revokeObjectURL(url);
  }

  return (
    <div className="space-y-4">
      <p className="text-sm">
        Save these now. They are not shown again. If you lose your phone, each one signs you in once.
      </p>
      <ul className="grid grid-cols-2 gap-x-6 gap-y-2 rounded-md border bg-muted px-4 py-3 text-center font-mono text-sm">
        {codes.map((code) => (
          <li key={code}>{code}</li>
        ))}
      </ul>
      <div className="flex flex-wrap gap-2">
        <Button
          type="button"
          variant="outline"
          onClick={() =>
            navigator.clipboard
              .writeText(codes.join('\n'))
              .then(() => toast.success('Backup codes copied'))
              .catch(() => toast.error('Could not copy. Select the codes and copy them by hand.'))
          }
        >
          <Copy className="mr-2 h-4 w-4" /> Copy
        </Button>
        {/* The phone app's window cannot save a file, so it offers only the copy. */}
        {!isTokenMode && (
          <Button type="button" variant="outline" onClick={download}>
            <Download className="mr-2 h-4 w-4" /> Download
          </Button>
        )}
      </div>
    </div>
  );
}
