import { ServiceGlyph } from '@/components/ui/service-mark';
import { cn } from '@/lib/cn';
import type { CalendarProvider } from './types';

/** El logo del calendario de una persona, siempre junto a su nombre escrito (0.84.0). */
export function CalendarGlyph({ provider, className }: { provider: CalendarProvider; className?: string }) {
    return <ServiceGlyph service={provider === 'google' ? 'google_calendar' : 'microsoft'} className={cn('igr:size-4', className)} />;
}
