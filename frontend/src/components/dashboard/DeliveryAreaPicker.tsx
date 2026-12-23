import { useState } from 'react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { coversAfterPick, placesLine, suggestedAreaName, type DeliveryArea, type RiderPlaces } from '@/lib/parcelSorting';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * A rider's one area, with a suggestion from where they really deliver.
 *
 * The suggestion only fills the box in. Nothing is set until the form is saved.
 */
export function DeliveryAreaPicker({ companyId, areas, value, suggestion, onChange, onCreated, relief, onRelief, onUpdated }: {
  companyId?: string;
  areas: DeliveryArea[];
  value: string;
  suggestion?: RiderPlaces;
  onChange: (id: string) => void;
  onCreated: (area: DeliveryArea) => void;
  relief: boolean;
  onRelief: (relief: boolean) => void;
  onUpdated: (area: DeliveryArea) => void;
}) {
  const [name, setName] = useState('');
  const [adding, setAdding] = useState(false);
  const [saving, setSaving] = useState(false);
  const seen = placesLine(suggestion);
  const area = areas.find((a) => a.id === value);

  async function setCover(place: number, id: string) {
    if (!area) return;
    try {
      const res = await api.put(`/companies/${companyId}/delivery-areas/${area.id}`, {
        cover_area_ids: coversAfterPick(area.cover_area_ids, place, id),
      });
      onUpdated(res.data);
      toast.success('Saved');
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to save the cover');
    }
  }

  async function create() {
    if (!name.trim()) return;
    try {
      setSaving(true);
      const res = await api.post(`/companies/${companyId}/delivery-areas`, { name: name.trim() });
      onCreated(res.data);
      onRelief(false);
      onChange(res.data.id);
      setAdding(false);
      setName('');
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to add the area');
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="space-y-2 rounded-md border p-3">
      <Label>Delivery area</Label>
      <Combobox
        value={relief ? 'relief' : value || 'none'}
        onChange={(v) => { onRelief(v === 'relief'); onChange(v === 'none' || v === 'relief' ? '' : v); }}
        options={[
          { value: 'none', label: 'No area' },
          { value: 'relief', label: 'Relief rider: covers whoever is away' },
          ...areas.map((a) => ({
            value: a.id,
            label: a.riders.length ? `${a.name} (${a.riders.join(', ')})` : a.name,
          })),
        ]}
      />
      {seen && <p className="text-xs text-muted-foreground">Delivers most: {seen}</p>}
      {area && !relief && (
        <div className="space-y-1">
          <Label className="text-xs">When nobody is in, parcels go first to</Label>
          {/* One box more than is filled in, up to three. */}
          {Array.from({ length: Math.min(3, area.cover_area_ids.length + 1) }, (_, i) => (
            <Combobox
              key={i}
              value={area.cover_area_ids[i] ?? 'auto'}
              onChange={(id) => setCover(i, id)}
              options={[
                { value: 'auto', label: i === 0 ? 'The nearest areas, worked out from past parcels' : 'Nobody else by hand' },
                ...areas
                  .filter((a) => a.id !== area.id && !area.cover_area_ids.some((c, at) => c === a.id && at !== i))
                  .map((a) => ({ value: a.id, label: a.name })),
              ]}
            />
          ))}
        </div>
      )}
      {adding ? (
        <div className="flex gap-2">
          <Input value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. Suryabinayak, Balkot" />
          <Button type="button" size="sm" onClick={create} disabled={saving || !name.trim()}>Add</Button>
          <Button type="button" size="sm" variant="ghost" onClick={() => setAdding(false)}>Cancel</Button>
        </div>
      ) : (
        <Button
          type="button" size="sm" variant="outline"
          onClick={() => { setName(suggestedAreaName(suggestion)); setAdding(true); }}
        >
          Add a new area
        </Button>
      )}
      <p className="text-xs text-muted-foreground">{relief
        ? 'Takes over a whole area when its rider is on leave.'
        : 'New parcels in this area are sorted to this rider.'}</p>
    </div>
  );
}
