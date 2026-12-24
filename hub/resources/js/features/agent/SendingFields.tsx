import { Paperclip, Send } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/cn';
import { type Sending, WHEN_EXAMPLES } from './sending';

/** «Se puede mandar»: en la lista se ve de un vistazo cuáles le pueden llegar a un cliente. */
export function SentBadge() {
    const { t } = useTranslation();
    return (
        <Badge variant="brand">
            <Send className="igr:size-3" aria-hidden />
            {t('agent.knowledge.sending.badge')}
        </Badge>
    );
}

/** «Mandó: Lista de precios 2027.pdf» en el detalle de una respuesta, y «Mandaría…» en «Pruébalo», donde no sale nada. */
export function FilesLine({ files, className }: { files: { name: string; status?: string }[]; className?: string }) {
    const { t } = useTranslation();
    const lines = (['sent', 'pending', 'failed'] as const)
        .map((group) => ({ group, names: files.filter((f) => (f.status === 'skipped' ? 'failed' : (f.status ?? 'pending')) === group).map((f) => f.name) }))
        .filter((line) => line.names.length > 0);
    return lines.map((line) => (
        <span key={line.group} className={cn('igr:flex igr:items-start igr:gap-1 igr:text-caption igr:text-muted-foreground', className)}>
            <Paperclip className="igr:mt-px igr:size-3 igr:shrink-0" aria-hidden />
            <span className="igr:min-w-0 igr:break-words">{t(`agent.knowledge.sending.line.${line.group}`, { list: line.names.join(', ') })}</span>
        </span>
    ));
}

/** En la ficha del archivo (0.87.0): si el agente lo puede mandar, cuándo y con qué nombre le llega. Apagado hasta que alguien lo marque. */
export function SendingFields({ value, onChange, allowed, sentAs, errors }: { value: Sending; onChange: (value: Sending) => void; allowed: boolean; sentAs: string; errors: Record<string, string> }) {
    const { t } = useTranslation();
    if (!allowed) {
        return <p className="igr:border-t igr:pt-4 igr:text-support igr:text-pretty igr:text-muted-foreground">{t(value.on ? 'agent.knowledge.sending.noLonger' : 'agent.knowledge.sending.onlyPdf')}</p>;
    }
    return (
        <div className="igr:space-y-4 igr:border-t igr:pt-4">
            <div>
                <Switch id="kb-sendable" checked={value.on} onCheckedChange={(on) => onChange({ ...value, on })} label={t('agent.knowledge.sending.switch')} description={t('agent.knowledge.sending.warning')} />
                <FieldError message={errors.sendable} htmlFor="kb-sendable" className="igr:mt-1.5" />
            </div>
            {value.on ? (
                <>
                    <div>
                        <Label htmlFor="kb-send-when">{t('agent.knowledge.sending.when')}</Label>
                        <Input
                            id="kb-send-when"
                            className="igr:mt-1.5"
                            maxLength={200}
                            value={value.when}
                            placeholder={t('agent.knowledge.sending.whenPlaceholder')}
                            onChange={(e) => onChange({ ...value, when: e.target.value })}
                        />
                        <FieldError message={errors.send_when} htmlFor="kb-send-when" />
                        {value.when.trim() === '' ? (
                            <div role="group" aria-label={t('agent.knowledge.sending.examples')} className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-1.5">
                                {WHEN_EXAMPLES.map((key) => (
                                    <Button
                                        key={key}
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        className="igr:h-auto igr:min-h-7 igr:rounded-full igr:py-1 igr:text-left igr:whitespace-normal igr:pointer-coarse:min-h-10"
                                        onClick={() => {
                                            onChange({ ...value, when: t(`agent.knowledge.sending.whenExamples.${key}`) });
                                            // El ejemplo se va al elegirlo: se sigue en el campo, para ajustarlo.
                                            document.getElementById('kb-send-when')?.focus();
                                        }}
                                    >
                                        {t(`agent.knowledge.sending.whenExamples.${key}`)}
                                    </Button>
                                ))}
                            </div>
                        ) : null}
                    </div>
                    <div>
                        <Label htmlFor="kb-send-name">{t('agent.knowledge.sending.name')}</Label>
                        <Input
                            id="kb-send-name"
                            className="igr:mt-1.5"
                            maxLength={80}
                            value={value.name}
                            placeholder={t('agent.knowledge.sending.namePlaceholder')}
                            aria-describedby="kb-send-name-help"
                            onChange={(e) => onChange({ ...value, name: e.target.value })}
                        />
                        <p id="kb-send-name-help" className="igr:mt-1.5 igr:text-caption igr:break-words igr:text-muted-foreground">
                            {sentAs === '' ? t('agent.knowledge.sending.nameHelp') : t('agent.knowledge.sending.arrivesAs', { name: sentAs })}
                        </p>
                        <FieldError message={errors.send_name} htmlFor="kb-send-name" />
                    </div>
                </>
            ) : null}
        </div>
    );
}
