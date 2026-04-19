import { Construction } from 'lucide-react';
import { Card, CardContent } from '@/components/ui/card';

interface Props {
  title: string;
}

export default function ComingSoonPage({ title }: Props) {
  return (
    <Card>
      <CardContent className="flex flex-col items-center justify-center py-20 text-center">
        <Construction className="h-12 w-12 text-muted-foreground/60 mb-4" />
        <h2 className="text-xl font-bold mb-1">{title}</h2>
        <p className="text-sm text-muted-foreground">This page is under construction.</p>
      </CardContent>
    </Card>
  );
}
