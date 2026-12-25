import { useState } from 'react';
import { Link } from 'react-router-dom';
import { toast } from 'sonner';
import api from '@/lib/api';
import { placesLine, suggestedAreaName, type DeliveryArea, type RiderPlaces } from '@/lib/parcelSorting';
import { Chip } from '@/components/dashboard/Chip';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * A rider's areas, with a line on where they really deliver.
 *
 * Nothing is set until the form is saved, except a new area, which is added to
 * the list at once.
 */
export function DeliveryAreaPicker({ companyId, areas, value, suggestion, onChange, onCreated, relief, onRelief }: {
  companyId?: string;
  areas: DeliveryArea[];
  value: string[];
  suggestion?: RiderPlaces;
  onChange: (ids: string[]) => void;
  onCreated: (area: DeliveryArea) => void;
  relief: boolean;
  onRelief: (relief: boolean) => void;
}) {
  const [name, setName] = useState('');
  const [adding, setAdding] = useState(false);
  const [saving, setSaving] = useState(false);
  const seen = placesLine(suggestion);

  async function create() {
    if (!name.trim()) return;
    try {
      setSaving(true);
      const res = await api.post(`/companies/${companyId}/delivery-areas`, { name: name.trim() });
      onCreated(res.data);
      onChange([...value, res.data.id]);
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
      <Label>Delivery areas</Label>
      {!relief && (
        <>
          <div className="flex flex-wrap gap-1.5">
            {value.length === 0 && <span className="text-sm text-muted-foreground">No area yet</span>}
            {value.map((id) => {
              const areaName = areas.find((a) => a.id === id)?.name ?? '…';
              return (
                <Chip key={id} label={areaName} onRemove={() => onChange(value.filter((v) => v !== id))}>{areaName}</Chip>
              );
            })}
          </div>
          <Combobox
            value=""
            placeholder="Add an area"
            onChange={(id) => id && onChange([...value, id])}
            options={areas.filter((a) => !value.includes(a.id)).map((a) => ({
              value: a.id,
              label: a.riders.length ? `${a.name} (${a.riders.join(', ')})` : a.name,
            }))}
          />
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
              Make a new area
            </Button>
          )}
        </>
      )}
      <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" checked={relief} onChange={(e) => onRelief(e.target.checked)} />
        Relief rider: no area, covers whoever is away
      </label>
      {seen && <p className="text-xs text-muted-foreground">Delivers most: {seen}</p>}
      <p className="text-xs text-muted-foreground">
        Places and covers are on the{' '}
        <Link className="underline" to={`/dashboard/companies/${companyId}/delivery-areas`}>Delivery Areas</Link> page.
      </p>
    </div>
  );
}
