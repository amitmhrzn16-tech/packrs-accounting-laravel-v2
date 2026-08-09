import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { Paperclip, Search, FileText, Image as ImageIcon, ExternalLink, Link2, Loader2 } from 'lucide-react';
import api, { resolveFileUrl } from '@/lib/api';
import { useViewableFile } from '@/hooks/use-viewable-file';
import { formatCurrency, formatDate } from '@/lib/utils';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/dashboard/StatCard';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

interface LibLink {
  entity_type: string | null;
  module: string;
  entity_id: string;
  amount: number | null;
  date: string | null;
  /** Description of the linked record — null when it has none. */
  particulars: string | null;
}

interface LibItem {
  attachment_id: string;
  url: string;
  file_name: string;
  file_type: string | null;
  file_size: number;
  is_image: boolean;
  links: LibLink[];
  link_count: number;
  total_amount: number | null;
  uploaded_at: string | null;
}

interface LibResponse {
  data: LibItem[];
  totals: { unique_files: number; linked_entries: number; total_amount: number };
}

/**
 * Card thumbnail. Its own component so it can hold the decode state a HEIC
 * needs — hooks can't run inside the grid's .map().
 */
function LibraryThumb({ it }: { it: LibItem }) {
  const { url, converting, failed } = useViewableFile(it.url, it.file_type, it.file_name);

  return (
    <a href={url} target="_blank" rel="noopener noreferrer" className="block">
      {converting ? (
        <div className="flex h-40 w-full flex-col items-center justify-center gap-2 bg-muted">
          <Loader2 className="h-6 w-6 animate-spin text-muted-foreground" />
          <span className="text-xs text-muted-foreground">Converting iPhone photo…</span>
        </div>
      ) : failed ? (
        // Falls back to the file icon rather than a broken <img>: the link
        // still downloads the original, which Photos can open.
        <div className="flex h-40 w-full flex-col items-center justify-center gap-2 bg-muted">
          <ImageIcon className="h-10 w-10 text-muted-foreground" />
          <span className="px-2 text-center text-xs text-muted-foreground">
            Preview unavailable — click to download
          </span>
        </div>
      ) : it.is_image ? (
        <img
          src={url}
          alt={it.file_name}
          loading="lazy"
          className="h-40 w-full bg-muted object-cover"
        />
      ) : (
        <div className="flex h-40 w-full items-center justify-center bg-muted">
          <FileText className="h-12 w-12 text-muted-foreground" />
        </div>
      )}
    </a>
  );
}

export default function AttachmentsLibraryPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const [loading, setLoading] = useState(true);
  const [items, setItems] = useState<LibItem[]>([]);
  const [totals, setTotals] = useState<LibResponse['totals']>({ unique_files: 0, linked_entries: 0, total_amount: 0 });
  const [search, setSearch] = useState('');
  const [moduleFilter, setModuleFilter] = useState('all');
  const [startDate, setStartDate] = useState('');
  const [endDate, setEndDate] = useState('');

  useEffect(() => {
    if (!companyId) return;
    let cancelled = false;
    (async () => {
      try {
        setLoading(true);
        const params: Record<string, string> = {};
        if (startDate) params.start_date = startDate;
        if (endDate) params.end_date = endDate;
        const res = await api.get<LibResponse>(`/companies/${companyId}/attachments/library`, { params });
        if (cancelled) return;
        setItems(res.data?.data ?? []);
        setTotals(res.data?.totals ?? { unique_files: 0, linked_entries: 0, total_amount: 0 });
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [companyId, startDate, endDate]);

  const modules = useMemo(() => {
    const set = new Set<string>();
    for (const it of items) for (const l of it.links) set.add(l.module);
    return Array.from(set).sort();
  }, [items]);

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase();
    return items.filter((it) => {
      if (moduleFilter !== 'all' && !it.links.some((l) => l.module === moduleFilter)) return false;
      if (!q) return true;
      return (
        it.file_name.toLowerCase().includes(q) ||
        it.links.some((l) => l.module.toLowerCase().includes(q)) ||
        // Searching the particulars is the point of showing them — a file
        // named IMG_4821.jpg is only findable by what it's attached to.
        it.links.some((l) => (l.particulars ?? '').toLowerCase().includes(q))
      );
    });
  }, [items, search, moduleFilter]);

  return (
    <div className="space-y-6">
      <div>
        <h1 className="flex items-center gap-2 text-2xl font-bold">
          <Paperclip className="h-6 w-6 text-primary" /> Attachments
        </h1>
        <p className="text-sm text-muted-foreground">
          Every uploaded file across modules. Identical images are shown once, with all the
          records they're attached to and the total amount linked.
        </p>
      </div>

      <div className="grid grid-cols-3 gap-4">
        <StatCard title="Unique files" value={String(totals.unique_files)} icon={<Paperclip className="h-4 w-4 text-primary" />} />
        <StatCard title="Linked entries" value={String(totals.linked_entries)} icon={<Link2 className="h-4 w-4 text-blue-500" />} />
        <StatCard title="Total amount linked" value={formatCurrency(totals.total_amount)} icon={<FileText className="h-4 w-4 text-emerald-500" />} />
      </div>

      <Card>
        <CardContent className="pt-6">
          <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
            <div className="relative md:col-span-2">
              <Search className="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-muted-foreground" />
              <Input
                className="pl-9"
                placeholder="Search by file name, module or particulars..."
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
            </div>
            <Select value={moduleFilter} onValueChange={setModuleFilter}>
              <SelectTrigger>
                <SelectValue placeholder="Module..." />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">All modules</SelectItem>
                {modules.map((m) => (
                  <SelectItem key={m} value={m}>{m}</SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>

          {/* Date range — by upload date */}
          <div className="mt-3 flex flex-wrap items-center gap-2">
            <span className="text-sm font-medium text-muted-foreground">Uploaded</span>
            <Input
              type="date"
              className="h-9 w-auto"
              value={startDate}
              max={endDate || undefined}
              onChange={(e) => setStartDate(e.target.value)}
            />
            <span className="text-sm text-muted-foreground">to</span>
            <Input
              type="date"
              className="h-9 w-auto"
              value={endDate}
              min={startDate || undefined}
              onChange={(e) => setEndDate(e.target.value)}
            />
            {(startDate || endDate) && (
              <Button
                type="button"
                variant="ghost"
                size="sm"
                onClick={() => {
                  setStartDate('');
                  setEndDate('');
                }}
              >
                Clear
              </Button>
            )}
          </div>
        </CardContent>
      </Card>

      {loading ? (
        <div className="grid grid-cols-2 gap-4 md:grid-cols-3 lg:grid-cols-4">
          {[1, 2, 3, 4].map((i) => <div key={i} className="h-56 rounded-lg bg-muted animate-pulse" />)}
        </div>
      ) : filtered.length === 0 ? (
        <Card>
          <CardContent className="py-12 text-center text-sm text-muted-foreground">
            No attachments found.
          </CardContent>
        </Card>
      ) : (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {filtered.map((it) => (
            <Card key={it.attachment_id} className="overflow-hidden">
              <LibraryThumb it={it} />
              <CardContent className="space-y-2 p-3">
                <div className="flex items-start justify-between gap-2">
                  <div className="flex min-w-0 items-center gap-1.5">
                    {it.is_image ? (
                      <ImageIcon className="h-4 w-4 shrink-0 text-blue-500" />
                    ) : (
                      <FileText className="h-4 w-4 shrink-0 text-muted-foreground" />
                    )}
                    <span className="truncate text-sm font-medium" title={it.file_name}>{it.file_name}</span>
                  </div>
                  <a
                    href={resolveFileUrl(it.url)}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="shrink-0 text-muted-foreground hover:text-primary"
                    title="Open"
                  >
                    <ExternalLink className="h-3.5 w-3.5" />
                  </a>
                </div>

                <div className="flex flex-wrap items-center gap-1.5 text-xs">
                  <Badge variant="secondary">
                    {it.link_count} {it.link_count === 1 ? 'entry' : 'entries'}
                  </Badge>
                  {it.total_amount != null && (
                    <Badge variant="outline" className="tabular-nums">
                      {formatCurrency(it.total_amount)} linked
                    </Badge>
                  )}
                </div>

                <ul className="space-y-1 border-t pt-2 text-xs">
                  {it.links.map((l, i) => (
                    <li key={i} className="flex items-start justify-between gap-2">
                      <span className="min-w-0">
                        <span className="block truncate">
                          <span className="font-medium">{l.module}</span>
                          {l.date && <span className="ml-1 text-muted-foreground">· {formatDate(l.date)}</span>}
                        </span>
                        {/* The particulars are what tell two same-day entries
                            for the same amount apart, so they get their own
                            line rather than being appended to a row that was
                            already truncating. */}
                        {l.particulars && (
                          <span className="block truncate text-muted-foreground" title={l.particulars}>
                            {l.particulars}
                          </span>
                        )}
                      </span>
                      {l.amount != null && (
                        <span className="shrink-0 tabular-nums text-muted-foreground">{formatCurrency(l.amount)}</span>
                      )}
                    </li>
                  ))}
                </ul>
              </CardContent>
            </Card>
          ))}
        </div>
      )}
    </div>
  );
}
