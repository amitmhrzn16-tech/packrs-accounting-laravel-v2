import { useState } from 'react';
import { toast } from 'sonner';
import api from '@/lib/api';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';

interface Filled {
  areas: number;
  riders: string[];
  not_set: string[];
}

/** Starts the area list off, once. Shows only while there are no areas, and then what it did. */
export function FillAreas({ companyId, none, onFilled }: { companyId?: string; none: boolean; onFilled: () => void }) {
  const [filled, setFilled] = useState<Filled | null>(null);
  const [saving, setSaving] = useState(false);

  async function fill() {
    try {
      setSaving(true);
      const res = await api.post(`/companies/${companyId}/delivery-areas/starter`);
      setFilled(res.data);
      onFilled();
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Failed to fill in the areas');
    } finally {
      setSaving(false);
    }
  }

  if (!none && !filled) return null;

  return (
    <Card>
      <CardContent className="flex flex-wrap items-center justify-between gap-3 pt-6 text-sm">
        {filled ? (
          <p>
            {filled.areas} areas added, and {filled.riders.length} riders set by where they deliver.
            {filled.not_set.length > 0 && ` Set these yourself: ${filled.not_set.join(', ')}.`}
          </p>
        ) : (
          <>
            <p>There are no areas yet. Start with the 20 your riders delivered in December, then change what is wrong.</p>
            <Button onClick={fill} disabled={saving}>Fill in areas and riders</Button>
          </>
        )}
      </CardContent>
    </Card>
  );
}
