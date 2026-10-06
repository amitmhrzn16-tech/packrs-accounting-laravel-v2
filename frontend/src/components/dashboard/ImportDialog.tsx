import { useRef, useState } from 'react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';

interface ImportResult {
  created: number;
  /*
   | Rows that corrected somebody already on file rather than adding anybody.
   |
   | Optional, because most importers only ever create. The staff import also
   | sets a leaving date on a matched person, so a file of past leavers is a
   | successful import that creates nobody — and "created: 0" alone was
   | reported back as "Nothing imported".
   */
  updated?: number;
  skipped: number;
  duplicates?: number;
  errors: string[];
  message?: string;
}

interface ImportDialogProps {
  open: boolean;
  onClose: () => void;
  onImported?: () => void;
  title: string;
  description?: string;
  uploadPath: string;
  templatePath: string;
  templateFileName: string;
  expectedColumns: string[];
}

export function ImportDialog({
  open,
  onClose,
  onImported,
  title,
  description,
  uploadPath,
  templatePath,
  templateFileName,
  expectedColumns,
}: ImportDialogProps) {
  const [file, setFile] = useState<File | null>(null);
  const [uploading, setUploading] = useState(false);
  const [result, setResult] = useState<ImportResult | null>(null);
  const inputRef = useRef<HTMLInputElement>(null);

  function reset() {
    setFile(null);
    setResult(null);
    if (inputRef.current) inputRef.current.value = '';
  }

  function handleClose() {
    reset();
    onClose();
  }

  async function downloadTemplate() {
    try {
      const res = await api.get(templatePath, { responseType: 'blob' });
      const url = URL.createObjectURL(res.data);
      const a = document.createElement('a');
      a.href = url;
      a.download = templateFileName;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to download template');
    }
  }

  async function handleUpload() {
    if (!file) {
      toast.error('Pick a file first');
      return;
    }
    const form = new FormData();
    form.append('file', file);
    try {
      setUploading(true);
      const res = await api.post<ImportResult>(uploadPath, form, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });
      setResult(res.data);
      if ((res.data.created ?? 0) > 0 || (res.data.updated ?? 0) > 0) {
        toast.success(res.data.message || `Imported ${res.data.created} rows`);
        onImported?.();
      } else if ((res.data.errors?.length ?? 0) > 0) {
        toast.error('No rows imported — see errors');
      } else {
        toast.warning(res.data.message || 'Nothing imported');
      }
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Import failed');
    } finally {
      setUploading(false);
    }
  }

  return (
    <Dialog open={open} onOpenChange={(v) => !v && handleClose()}>
      <DialogContent className="max-w-xl">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          {description ? <DialogDescription>{description}</DialogDescription> : null}
        </DialogHeader>
        <div className="space-y-4">
          <div className="rounded-md border bg-muted/40 p-3 text-xs">
            <div className="mb-1 font-semibold">Required column header: <code>name</code></div>
            <div>Other columns (optional): {expectedColumns.filter((c) => c !== 'name').map((c) => <code key={c} className="mr-1">{c}</code>)}</div>
            <Button type="button" variant="link" className="h-auto p-0 text-xs" onClick={downloadTemplate}>
              Download CSV template
            </Button>
          </div>
          <input
            ref={inputRef}
            type="file"
            accept=".xlsx,.xls,.csv,text/csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
            onChange={(e) => {
              setResult(null);
              setFile(e.target.files?.[0] ?? null);
            }}
            className="block w-full text-sm file:mr-4 file:rounded-md file:border-0 file:bg-primary file:px-4 file:py-2 file:text-sm file:font-semibold file:text-primary-foreground hover:file:opacity-90"
          />
          {file && (
            <div className="text-xs text-muted-foreground">
              Selected: <span className="font-medium">{file.name}</span> ({Math.round(file.size / 1024)} KB)
            </div>
          )}
          {result && (
            <div className="rounded-md border p-3 text-xs space-y-2">
              <div className="font-semibold">
                Imported {result.created}
                {(result.updated ?? 0) > 0 && <> · Updated {result.updated}</>}
                {' '}· Duplicates {result.duplicates ?? 0} · Skipped {result.skipped}
              </div>
              {result.errors && result.errors.length > 0 && (
                <div>
                  <div className="font-semibold text-red-700 mb-1">Errors:</div>
                  <ul className="list-disc pl-5 space-y-0.5 text-red-700 max-h-48 overflow-y-auto">
                    {result.errors.map((e, i) => <li key={i}>{e}</li>)}
                  </ul>
                </div>
              )}
            </div>
          )}
          <div className="flex justify-end gap-2">
            <Button variant="outline" onClick={handleClose} disabled={uploading}>
              {result ? 'Close' : 'Cancel'}
            </Button>
            <Button onClick={handleUpload} disabled={!file || uploading}>
              {uploading ? 'Uploading…' : 'Import'}
            </Button>
          </div>
        </div>
      </DialogContent>
    </Dialog>
  );
}
