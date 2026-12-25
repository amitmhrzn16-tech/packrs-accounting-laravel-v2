import { cn } from '@/lib/utils';
import { useSidebarCollapsed } from '@/hooks/use-sidebar';

interface MainContentProps {
  children: React.ReactNode;
  className?: string;
}

export function MainContent({ children, className }: MainContentProps) {
  const collapsed = useSidebarCollapsed();

  return (
    <div
      className={cn(
        'flex-1 min-w-0 transition-[margin,padding] duration-300',
        // No left offset on mobile (sidebar is an off-canvas drawer); rail
        // offset only kicks in at lg+.
        collapsed ? 'ml-0 lg:ml-16' : 'ml-0 lg:ml-64',
        className
      )}
    >
      {children}
    </div>
  );
}
