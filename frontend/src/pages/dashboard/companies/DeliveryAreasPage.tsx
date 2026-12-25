import { useEffect, useState, type ReactNode } from 'react';
import { useParams } from 'react-router-dom';
import { ChevronDown, ChevronRight, MapPin, Trash2 } from 'lucide-react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { formatDate } from '@/lib/utils';
import {
  changeLabel, coversAfterPick, placeOptions, yearLine, type AreaYear, type DeliveryArea, type YearFigures,
} from '@/lib/parcelSorting';
import { useCompanyFeatures } from '@/hooks/use-company-features';
import { Chip } from '@/components/dashboard/Chip';
import { FillAreas } from '@/components/dashboard/FillAreas';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

interface Rider {
  id: string;
  name: string;
  position: string | null;
  is_active: boolean;
  is_relief_rider?: boolean;
  areas?: { id: string; name: string }[];
}

const COLUMNS = 'gap-x-4 gap-y-2 md:grid-cols-[1.2fr_2fr_4.5rem_4rem_5.5rem_2fr]';

const count = (n: number) => n.toLocaleString('en-IN');

/** A number under its heading, or beside its name on a phone, where there is no heading. */
function Figure({ label, children }: { label: string; children: ReactNode }) {
  return (
    <span className="tabular-nums md:text-right">
      <span className="mr-2 text-muted-foreground md:hidden">{label}</span>{children}
    </span>
  );
}

export default function DeliveryAreasPage() {
  const { companyId } = useParams<{ companyId: string }>();
  const { can } = useCompanyFeatures(companyId);
  const canEdit = can('staff', 'edit');

  const [year, setYear] = useState<YearFigures | null>(null);
  const [areas, setAreas] = useState<DeliveryArea[]>([]);
  const [riders, setRiders] = useState<Rider[]>([]);
  const [open, setOpen] = useState<string | null>(null);
  const [name, setName] = useState('');
  const [saving, setSaving] = useState(false);

  useEffect(() => { load(); }, [companyId]);

  async function load() {
    try {
      const [y, a, all] = await Promise.all([
        api.get(`/companies/${companyId}/delivery-areas/year`),
        api.get(`/companies/${companyId}/delivery-areas`),
        everyRider(),
      ]);
      setYear(y.data);
      setAreas(a.data.data);
      setRiders(all);
    } catch {
      toast.error('Failed to load the delivery areas');
    }
  }

  async function everyRider(): Promise<Rider[]> {
    const all: Rider[] = [];
    for (let page = 1; ; page += 1) {
      const { data } = await api.get(`/companies/${companyId}/staff`, { params: { per_page: 100, page } });
      all.push(...data.data);
      if (page >= Number(data.last_page ?? 1)) break;
    }
    return all.filter((s) => (s.position ?? '').toLowerCase().includes('rider'));
  }

  /** Every change is saved at once, then read back, so the counts move with it. */
  async function save(request: () => Promise<unknown>, failed: string) {
    try {
      setSaving(true);
      await request();
      await load();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || failed);
    } finally {
      setSaving(false);
    }
  }

  const putArea = (id: string, change: object) =>
    save(() => api.put(`/companies/${companyId}/delivery-areas/${id}`, change), 'Failed to save the area');

  const putRider = (rider: Rider, areaIds: string[]) =>
    save(() => api.put(`/companies/${companyId}/staff/${rider.id}`, { area_ids: areaIds, is_relief_rider: false }),
      'Failed to save the rider');

  function addRider(area: AreaYear, riderId: string) {
    const rider = riders.find((r) => r.id === riderId);
    if (rider) putRider(rider, [...(rider.areas ?? []).map((a) => a.id), area.id]);
  }

  function removeRider(area: AreaYear, riderId: string) {
    const rider = riders.find((r) => r.id === riderId);
    if (rider) putRider(rider, (rider.areas ?? []).map((a) => a.id).filter((id) => id !== area.id));
  }

  function removeArea(area: AreaYear) {
    if (!window.confirm(`Remove ${area.name}? Its ${area.places.length} places and its riders are left without an area.`)) return;
    setOpen(null);
    save(() => api.delete(`/companies/${companyId}/delivery-areas/${area.id}`), 'Failed to remove the area');
  }

  function addArea() {
    const wanted = name.trim();
    if (!wanted) return;
    setName('');
    save(() => api.post(`/companies/${companyId}/delivery-areas`, { name: wanted }), 'Failed to add the area');
  }

  const addPlace = (areaId: string, place: string) => {
    const area = areas.find((a) => a.id === areaId);
    if (area && place.trim()) putArea(areaId, { places: [...area.places, place.trim()] });
  };

  if (!year) return <div className="space-y-2">{[1, 2, 3].map((i) => <div key={i} className="h-12 animate-pulse rounded bg-muted" />)}</div>;

  const biggest = Math.max(1, ...year.areas.map((a) => a.parcels));
  const areaOptions = year.areas.map((a) => ({ value: a.id, label: a.name }));

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold">Delivery Areas</h1>
          <p className="text-sm text-muted-foreground">{yearLine(year)}</p>
          {year.from && year.to && (
            <p className="text-xs text-muted-foreground">Booked {formatDate(year.from)} to {formatDate(year.to)}, inside the valley.</p>
          )}
          {year.count_note && <p className="text-xs text-destructive">Last try: {year.count_note}</p>}
        </div>
        {canEdit && (year.counting || year.days < year.of_days) && (
          <Button variant="outline" disabled={saving}
            onClick={() => save(() => api.put(`/companies/${companyId}/delivery-areas/year`, { counting: !year.counting }), 'Failed to save')}>
            {year.counting ? 'Stop counting' : 'Count the last year'}
          </Button>
        )}
      </div>

      {canEdit && <FillAreas companyId={companyId} none={year.areas.length === 0} onFilled={load} />}

      <Card>
        <CardHeader><CardTitle className="flex items-center gap-2 text-base"><MapPin className="h-4 w-4" /> Areas</CardTitle></CardHeader>
        <CardContent className="space-y-4">
          {year.areas.length > 0 && (
            <div className="text-sm">
              <div className={`${COLUMNS} hidden border-b pb-2 font-medium text-muted-foreground md:grid`}>
                <span>Area</span>
                <span>Parcels in the year</span>
                <span className="text-right">A day now</span>
                <span className="text-right" title="The last 90 days beside the 90 before">Change</span>
                <span className="text-right">Average Rs</span>
                <span>Riders</span>
              </div>
              {year.areas.map((a) => (
                <div key={a.id} className="border-b">
                  <div className={`${COLUMNS} grid items-center py-2`}>
                    <button type="button" className="flex items-center gap-1 text-left font-medium" aria-expanded={open === a.id}
                      onClick={() => setOpen(open === a.id ? null : a.id)}>
                      {open === a.id ? <ChevronDown className="h-4 w-4 shrink-0" /> : <ChevronRight className="h-4 w-4 shrink-0" />}
                      {a.name}
                    </button>
                    <div className="flex items-center gap-2">
                      <div className="h-2 flex-1 rounded bg-muted">
                        <div className="h-2 rounded bg-primary" style={{ width: `${(a.parcels / biggest) * 100}%` }} />
                      </div>
                      <span className="w-24 text-right tabular-nums">
                        {count(a.parcels)}{a.share !== null && <span className="text-muted-foreground"> · {Math.round(a.share * 100)}%</span>}
                      </span>
                    </div>
                    <Figure label="A day now">{a.per_day === null ? '' : Math.round(a.per_day)}</Figure>
                    <Figure label="Change">{changeLabel(a.change)}</Figure>
                    <Figure label="Average Rs">{a.average_amount === null ? '' : count(a.average_amount)}</Figure>
                    <div className="flex flex-wrap gap-1.5">
                      {a.riders.length === 0 && <span className="text-muted-foreground">Nobody</span>}
                      {a.riders.map((r) => (
                        <Chip key={r.id} label={`${r.name} from ${a.name}`} onRemove={canEdit && !saving ? () => removeRider(a, r.id) : undefined}>{r.name}</Chip>
                      ))}
                    </div>
                  </div>
                  {open === a.id && (
                    <div className="mb-3 rounded-md bg-muted/30 p-4">
                      <AreaEditor
                        area={a} year={year} areas={areas} canEdit={canEdit} saving={saving}
                        riders={riders.filter((r) => !a.riders.some((x) => x.id === r.id))}
                        onRider={(id) => addRider(a, id)}
                        onPlace={(place) => addPlace(a.id, place)}
                        onSave={(change) => putArea(a.id, change)}
                        onRemove={() => removeArea(a)}
                      />
                    </div>
                  )}
                </div>
              ))}
            </div>
          )}
          {canEdit && (
            <div className="flex max-w-md gap-2">
              <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="New area, e.g. Tokha, Dhapasi"
                onKeyDown={(e) => e.key === 'Enter' && addArea()} />
              <Button variant="outline" onClick={addArea} disabled={saving || !name.trim()}>Add area</Button>
            </div>
          )}
        </CardContent>
      </Card>

      {year.days > 0 && (
        <Card>
          <CardHeader><CardTitle className="text-base">Places in no area</CardTitle></CardHeader>
          <CardContent className="space-y-3 text-sm">
            {year.loose.length === 0 && <p className="text-muted-foreground">Every place has an area.</p>}
            {year.loose.map((p) => (
              <div key={p.place} className="flex flex-wrap items-center gap-3">
                <span className="w-40 font-medium">{p.place}</span>
                <span className="w-20 text-right tabular-nums">{count(p.parcels)}</span>
                {canEdit && (
                  <div className="w-64">
                    <Combobox value="" placeholder="Choose its area" options={areaOptions} onChange={(id) => addPlace(id, p.place)} />
                  </div>
                )}
              </div>
            ))}
            <p className="text-muted-foreground">
              {count(year.only_the_city)} parcels say only the city, such as Lalitpur or Bhaktapur, and {count(year.unknown)} name no place we know.
            </p>
          </CardContent>
        </Card>
      )}
    </div>
  );
}

/** One area opened up: its riders, its places, its covers and its name. */
function AreaEditor({ area, year, areas, riders, canEdit, saving, onRider, onPlace, onSave, onRemove }: {
  area: AreaYear;
  year: YearFigures;
  areas: DeliveryArea[];
  riders: Rider[];
  canEdit: boolean;
  saving: boolean;
  onRider: (id: string) => void;
  onPlace: (place: string) => void;
  onSave: (change: object) => void;
  onRemove: () => void;
}) {
  const [name, setName] = useState(area.name);
  const [place, setPlace] = useState('');
  const covers = areas.find((a) => a.id === area.id)?.cover_area_ids ?? [];
  const names = area.places.map((p) => p.place);

  return (
    <div className="space-y-4">
      {canEdit && (
        <div className="max-w-sm space-y-1">
          <Label>Add a rider</Label>
          <Combobox value="" placeholder="Choose a rider" onChange={(id) => id && !saving && onRider(id)}
            options={riders.map((r) => ({
              value: r.id,
              label: r.is_relief_rider ? `${r.name} (relief now)`
                : r.areas?.length ? `${r.name} (also ${r.areas.map((a) => a.name).join(', ')})` : r.name,
            }))} />
        </div>
      )}

      <div className="space-y-2">
        <Label>Places, with their parcels in the year</Label>
        <div className="flex flex-wrap gap-1.5">
          {area.places.length === 0 && <span className="text-sm text-muted-foreground">None yet</span>}
          {area.places.map((p) => (
            <Chip key={p.place} label={p.place}
              onRemove={canEdit && !saving ? () => onSave({ places: names.filter((n) => n !== p.place) }) : undefined}>
              {p.place} <span className="tabular-nums text-muted-foreground">{count(p.parcels)}</span>
            </Chip>
          ))}
        </div>
        {canEdit && (
          <div className="flex flex-wrap gap-2">
            <div className="w-72">
              <Combobox value="" placeholder="Choose a place" onChange={(v) => v && !saving && onPlace(v)} options={placeOptions(year, area.id)} />
            </div>
            <Input className="w-48" value={place} onChange={(e) => setPlace(e.target.value)} placeholder="Or type a new place" />
            <Button variant="outline" disabled={saving || !place.trim()} onClick={() => { onPlace(place); setPlace(''); }}>Add place</Button>
            <p className="basis-full text-xs text-muted-foreground">A place typed here for the first time is counted from tonight on.</p>
          </div>
        )}
      </div>

      {canEdit && (
        <div className="max-w-sm space-y-1">
          <Label>When its riders are away, parcels go first to</Label>
          {/* One box more than is filled in, up to three. */}
          {Array.from({ length: Math.min(3, covers.length + 1) }, (_, i) => (
            <Combobox
              key={i} value={covers[i] ?? 'auto'}
              onChange={(id) => id !== (covers[i] ?? 'auto') && onSave({ cover_area_ids: coversAfterPick(covers, i, id) })}
              options={[
                { value: 'auto', label: i === 0 ? 'The nearest areas, worked out from past parcels' : 'Nobody else by hand' },
                ...areas
                  .filter((a) => a.id !== area.id && !covers.some((c, at) => c === a.id && at !== i))
                  .map((a) => ({ value: a.id, label: a.name })),
              ]}
            />
          ))}
        </div>
      )}

      {canEdit && (
        <div className="flex flex-wrap items-center gap-2">
          <Input className="w-72" value={name} onChange={(e) => setName(e.target.value)} aria-label="Name of the area" />
          <Button variant="outline" disabled={saving || !name.trim() || name.trim() === area.name} onClick={() => onSave({ name: name.trim() })}>Rename</Button>
          <Button variant="ghost" className="text-destructive" disabled={saving} onClick={onRemove}>
            <Trash2 className="mr-2 h-4 w-4" /> Remove this area
          </Button>
        </div>
      )}
    </div>
  );
}
