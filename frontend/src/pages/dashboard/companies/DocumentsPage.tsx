import { useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { FileText, Loader2, Printer, Save, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import api, { fetchAllPages } from '@/lib/api';
import { formatDate } from '@/lib/utils';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Badge } from '@/components/ui/badge';
import {
  Select, SelectContent, SelectItem, SelectTrigger, SelectValue,
} from '@/components/ui/select';
import DocumentPrint from '@/components/DocumentPrint';
import { LoadingRows } from '@/components/ui/loading-rows';

interface Field {
  key: string;
  label: string;
  group?: string;
  type?: string;
  options?: string[];
  required?: boolean;
  help?: string;
}

interface Template {
  id: string;
  key: string;
  name: string;
  category?: string | null;
  description?: string | null;
  is_draft: boolean;
  is_own: boolean;
  fields: Field[];
  presets: Record<string, string[]>;
}

interface Issued {
  id: string;
  template_key: string;
  template_name: string;
  title: string;
  subject_name?: string | null;
  created_at: string;
}

interface StaffOption {
  id: string;
  name: string;
  position?: string | null;
}

/**
 * Build a document from a preset.
 *
 * The preview comes from the server rather than being assembled here: it is the
 * same render that gets saved and the same one that prints, so what somebody
 * signs cannot differ from what they read. Three renderers would be three
 * chances for them to disagree.
 */
export default function DocumentsPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can, loading: featuresLoading } = useCompanyFeatures(companyId);
  const canAdd = can('documents', 'add');
  const canDelete = can('documents', 'delete');

  const [templates, setTemplates] = useState<Template[]>([]);
  const [issued, setIssued] = useState<Issued[]>([]);
  const [staffList, setStaffList] = useState<StaffOption[]>([]);
  const [isLoading, setIsLoading] = useState(true);

  const [templateId, setTemplateId] = useState<string>('');
  const [values, setValues] = useState<Record<string, string>>({});
  const [presets, setPresets] = useState<Record<string, string>>({});
  const [staffId, setStaffId] = useState<string>('none');

  const [preview, setPreview] = useState<string>('');
  const [previewing, setPreviewing] = useState(false);
  const [saving, setSaving] = useState(false);
  const [printHtml, setPrintHtml] = useState<string | null>(null);

  const template = useMemo(
    () => templates.find((t) => t.id === templateId) ?? null,
    [templates, templateId]
  );

  /** Fields in the order the template lists them, grouped by their group. */
  const groups = useMemo(() => {
    const out: Array<{ name: string; fields: Field[] }> = [];
    for (const f of template?.fields ?? []) {
      const name = f.group || 'Details';
      const last = out[out.length - 1];
      if (last && last.name === name) last.fields.push(f);
      else out.push({ name, fields: [f] });
    }
    return out;
  }, [template]);

  useEffect(() => {
    if (!companyId || featuresLoading) return;
    loadData();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [companyId, featuresLoading]);

  async function loadData() {
    try {
      setIsLoading(true);
      const [tpl, docs, staff] = await Promise.all([
        api.get(`/companies/${companyId}/documents/templates`),
        fetchAllPages<Issued>(`/companies/${companyId}/documents`).catch(() => [] as Issued[]),
        // Staff sits behind the payroll module; skip rather than eat a 404.
        can('staff', 'view')
          ? fetchAllPages<StaffOption>(`/companies/${companyId}/staff/options`).catch(() => [])
          : Promise.resolve([] as StaffOption[]),
      ]);
      const list: Template[] = tpl.data?.data ?? [];
      setTemplates(list);
      setIssued(docs);
      setStaffList(staff);
      if (list.length > 0 && !templateId) setTemplateId(list[0].id);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not load the document templates');
    } finally {
      setIsLoading(false);
    }
  }

  /** Pull what the payroll already holds rather than typing it again. */
  async function handlePrefill(id: string) {
    setStaffId(id);
    if (id === 'none') return;
    try {
      const res = await api.get(`/companies/${companyId}/documents/prefill/${id}`);
      const d = res.data ?? {};
      setValues((v) => ({ ...v, ...(d.values ?? {}) }));
      // Only where the suggested preset is one this template actually offers.
      const suggested: Record<string, string> = d.suggested_presets ?? {};
      setPresets((p) => {
        const next = { ...p };
        for (const [block, name] of Object.entries(suggested)) {
          if ((template?.presets?.[block] ?? []).includes(name)) next[block] = name;
        }
        return next;
      });
      toast.success('Filled in from the staff record.');
    } catch {
      toast.error('Could not read that staff record');
    }
  }

  async function handlePreview() {
    if (!template) return;
    try {
      setPreviewing(true);
      const res = await api.post(`/companies/${companyId}/documents/preview`, {
        template_id: template.id,
        values,
        presets,
      });
      setPreview(res.data?.body_html ?? '');
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not render the preview');
    } finally {
      setPreviewing(false);
    }
  }

  async function handleSave() {
    if (!template) return;
    try {
      setSaving(true);
      const res = await api.post(`/companies/${companyId}/documents`, {
        template_id: template.id,
        values,
        presets,
        staff_id: staffId !== 'none' ? staffId : undefined,
      });
      toast.success('Document saved.');
      setPrintHtml(res.data?.body_html ?? preview);
      await loadData();
    } catch (err: any) {
      const d = err?.response?.data;
      // The server names the fields rather than refusing vaguely.
      toast.error(d?.message || 'Could not save the document', { duration: 10_000 });
    } finally {
      setSaving(false);
    }
  }

  async function openIssued(id: string) {
    try {
      const res = await api.get(`/companies/${companyId}/documents/${id}`);
      setPrintHtml(res.data?.body_html ?? '');
    } catch {
      toast.error('Could not open that document');
    }
  }

  async function removeIssued(id: string) {
    if (!confirm('Delete this document? The record of what was issued goes with it.')) return;
    try {
      await api.delete(`/companies/${companyId}/documents/${id}`);
      toast.success('Deleted');
      await loadData();
    } catch {
      toast.error('Could not delete');
    }
  }

  function setField(key: string, value: string) {
    setValues((v) => ({ ...v, [key]: value }));
  }

  return (
    <div className="space-y-6">
      {printHtml !== null && (
        <DocumentPrint bodyHtml={printHtml} onClose={() => setPrintHtml(null)} />
      )}

      <div>
        <h1 className="text-2xl font-bold">Documents</h1>
        <p className="text-sm text-muted-foreground">
          Build an agreement or letter from a preset, then print or save it as PDF
        </p>
      </div>

      <Card>
        <CardContent className="flex flex-wrap items-end gap-3 py-4">
          <div className="space-y-1">
            <Label className="text-xs text-muted-foreground">Template</Label>
            <Select
              value={templateId}
              onValueChange={(v) => {
                setTemplateId(v);
                setPreview('');
                setPresets({});
              }}
            >
              <SelectTrigger className="w-72">
                <SelectValue placeholder="Pick a document" />
              </SelectTrigger>
              <SelectContent>
                {templates.map((t) => (
                  <SelectItem key={t.id} value={t.id}>
                    {t.name}
                    {t.category ? ` · ${t.category}` : ''}
                    {t.is_draft ? ' (draft)' : ''}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>

          {staffList.length > 0 && (
            <div className="space-y-1">
              <Label className="text-xs text-muted-foreground">Fill from staff</Label>
              <Select value={staffId} onValueChange={handlePrefill}>
                <SelectTrigger className="w-56">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="none">Type it in myself</SelectItem>
                  {staffList.map((s) => (
                    <SelectItem key={s.id} value={String(s.id)}>
                      {s.name}
                      {s.position ? ` — ${s.position}` : ''}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          )}

          {Object.entries(template?.presets ?? {}).map(([block, options]) => (
            <div key={block} className="space-y-1">
              <Label className="text-xs capitalize text-muted-foreground">{block}</Label>
              <Select
                value={presets[block] ?? 'none'}
                onValueChange={(v) => setPresets((p) => ({ ...p, [block]: v === 'none' ? '' : v }))}
              >
                <SelectTrigger className="w-56">
                  <SelectValue placeholder={`Pick ${block}`} />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="none">— none —</SelectItem>
                  {options.map((o) => (
                    <SelectItem key={o} value={o}>
                      {o}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          ))}
        </CardContent>
      </Card>

      {/* Said plainly, where somebody about to print it will see it. */}
      {template?.is_draft && (
        <Card className="border-amber-400 bg-amber-50/60">
          <CardContent className="py-3 text-sm text-amber-900">
            <span className="font-semibold">This template is a draft.</span> Its wording has not been
            checked against what the recipient accepts — read it through and correct it before
            relying on it.
          </CardContent>
        </Card>
      )}

      {template?.description && (
        <p className="text-sm text-muted-foreground">{template.description}</p>
      )}

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader className="pb-2">
            <CardTitle className="flex items-center gap-2 text-base">
              <FileText className="h-4 w-4" /> Details
            </CardTitle>
          </CardHeader>
          <CardContent className="space-y-5">
            {isLoading ? (
              <LoadingRows />
            ) : !template ? (
              <p className="py-6 text-center text-sm text-muted-foreground">
                No templates are available for this company yet.
              </p>
            ) : (
              groups.map((g) => (
                <div key={g.name} className="space-y-3">
                  <h4 className="text-xs font-medium text-muted-foreground">
                    {g.name}
                  </h4>
                  <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    {g.fields.map((f) => (
                      <div key={f.key} className="space-y-1">
                        <Label className="text-xs">
                          {f.label}
                          {f.required && <span className="ml-0.5 text-red-500">*</span>}
                        </Label>
                        {f.type === 'select' ? (
                          <Select
                            value={values[f.key] ?? ''}
                            onValueChange={(v) => setField(f.key, v)}
                          >
                            <SelectTrigger>
                              <SelectValue placeholder="Choose" />
                            </SelectTrigger>
                            <SelectContent>
                              {(f.options ?? []).map((o) => (
                                <SelectItem key={o} value={o}>
                                  {o}
                                </SelectItem>
                              ))}
                            </SelectContent>
                          </Select>
                        ) : (
                          <Input
                            type={f.type === 'number' ? 'number' : 'text'}
                            value={values[f.key] ?? ''}
                            onChange={(e) => setField(f.key, e.target.value)}
                          />
                        )}
                        {f.help && <p className="text-[11px] text-muted-foreground">{f.help}</p>}
                      </div>
                    ))}
                  </div>
                </div>
              ))
            )}

            {template && (
              <div className="flex flex-wrap gap-2 border-t pt-4">
                <Button variant="outline" onClick={handlePreview} disabled={previewing}>
                  {previewing ? <Loader2 className="mr-2 h-4 w-4 animate-spin" /> : null}
                  Preview
                </Button>
                {canAdd && (
                  <Button onClick={handleSave} disabled={saving}>
                    {saving ? (
                      <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                    ) : (
                      <Save className="mr-2 h-4 w-4" />
                    )}
                    Save &amp; print
                  </Button>
                )}
                <Button
                  variant="outline"
                  onClick={() => setPrintHtml(preview)}
                  disabled={!preview}
                  title="Print without saving a record"
                >
                  <Printer className="mr-2 h-4 w-4" /> Print only
                </Button>
              </div>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader className="pb-2">
            <CardTitle className="text-base">Preview</CardTitle>
          </CardHeader>
          <CardContent>
            {preview ? (
              /* The server's own render, so this is the document and not an
                 approximation of it. */
              <div
                className="doc-preview max-h-[70vh] overflow-auto rounded border bg-white p-6 text-[11px] leading-relaxed text-black"
                dangerouslySetInnerHTML={{ __html: preview }}
              />
            ) : (
              <p className="py-10 text-center text-sm text-muted-foreground">
                Press Preview to see the document. Anything left empty prints as a blank line to
                write on, the way the paper copies do.
              </p>
            )}
          </CardContent>
        </Card>
      </div>

      <Card>
        <CardHeader className="pb-2">
          <CardTitle className="flex items-center gap-2 text-base">
            Issued documents
            <Badge variant="secondary">{issued.length}</Badge>
          </CardTitle>
        </CardHeader>
        <CardContent>
          {issued.length === 0 ? (
            <p className="py-6 text-center text-sm text-muted-foreground">
              Nothing issued yet.
            </p>
          ) : (
            <div className="overflow-x-auto rounded-md border">
              <table className="w-full text-sm">
                <thead>
                  <tr className="border-b bg-muted/40">
                    <th className="px-3 py-2 text-left font-semibold">Document</th>
                    <th className="px-3 py-2 text-left font-semibold">For</th>
                    <th className="px-3 py-2 text-left font-semibold">Issued</th>
                    <th className="px-3 py-2 text-right font-semibold">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {issued.map((d) => (
                    <tr key={d.id} className="border-b last:border-0">
                      <td className="px-3 py-2">{d.template_name}</td>
                      <td className="px-3 py-2 font-medium">{d.subject_name || d.title}</td>
                      <td className="px-3 py-2">{formatDate(d.created_at)}</td>
                      <td className="px-3 py-2 text-right">
                        <Button aria-label="Print" size="sm" variant="ghost" onClick={() => openIssued(d.id)}>
                          <Printer className="h-4 w-4" />
                        </Button>
                        {canDelete && (
                          <Button aria-label="Delete" size="sm" variant="ghost" onClick={() => removeIssued(d.id)}>
                            <Trash2 className="h-4 w-4 text-red-500" />
                          </Button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
