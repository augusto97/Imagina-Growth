import { FlaskConical, SquareArrowOutUpRight } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { valueText } from '../actions';
import { useTryApp } from './api';
import { AgentSays, ChatLook } from './ChatLook';
import { Outcome } from './Outcome';
import { ProblemNote } from './ProblemNote';
import { Steps } from './Rich';
import type { AppTest, AskedDraft, GalleryApp, Trouble } from './types';
import { useSamples, ValueFields } from './Values';

/** La prueba de una app de la lista (0.90.0): de verdad, con un cliente de ejemplo, y lo que contestó en palabras. */
export function AppTry({
    app,
    payload,
    print,
    action,
    fields,
    ready,
    onProven,
    onFix,
    onRefused,
}: {
    app: GalleryApp;
    payload: Record<string, unknown>;
    print: string;
    action: string | null;
    fields: readonly AskedDraft[];
    ready: () => boolean;
    onProven: (print: string) => void;
    onFix: (trouble: Trouble) => void;
    onRefused: (error: unknown) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const test = useTryApp(workspace.id);
    const [typed, setTyped] = useState<Record<string, string>>({});
    const { values } = useSamples(fields, typed);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [seen, setSeen] = useState<{ print: string; result: AppTest } | null>(null);
    const now = seen?.print === print ? seen.result : null;

    const run = () => {
        if (!ready()) return;
        setErrors({});
        test.mutate(
            { payload, values, action },
            {
                onSuccess: (result) => {
                    setSeen({ print, result });
                    if (result.ok) onProven(print);
                },
                onError: (e) => {
                    if (isApiError(e, 'validation') && Object.keys(e.fieldErrors).some((path) => path.startsWith('values.'))) setErrors(e.fieldErrors);
                    else onRefused(e);
                },
            },
        );
    };

    return (
        <section className="igr:space-y-3">
            <ValueFields fields={fields} typed={typed} onChange={setTyped} errors={errors} legend={t(app.kind === 'read' ? 'actionGallery.try.asks' : 'actionGallery.note.values')} />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2">
                <Button type="button" variant="outline" loading={test.isPending} onClick={run}>
                    <FlaskConical aria-hidden />
                    {t('actionGallery.try.run')}
                </Button>
                <p className="igr:min-w-0 igr:flex-1 igr:basis-52 igr:text-caption igr:text-muted-foreground">{app.test}</p>
            </div>
            <Outcome of={now}>
                {now === null ? null : now.problem ? (
                    <ProblemNote trouble={now.problem} busy={test.isPending} onFix={() => (now.problem?.fix === 'retry' ? run() : now.problem ? onFix(now.problem) : undefined)} />
                ) : (
                    <Answer app={app} result={now} />
                )}
            </Outcome>
        </section>
    );
}

function Answer({ app, result }: { app: GalleryApp; result: AppTest }) {
    const { t } = useTranslation();
    const values = Object.entries(result.values);
    return (
        <>
            <Callout
                tone={result.found === false ? 'info' : 'success'}
                title={result.found === false ? t('actionGallery.try.notFound', { app: app.app }) : (result.text ?? t('actionGallery.try.ok', { app: app.app }))}
                action={
                    result.open !== null ? (
                        <Button asChild size="sm" variant="outline">
                            <a href={result.open} target="_blank" rel="noopener noreferrer">
                                <SquareArrowOutUpRight aria-hidden />
                                {t('actionGallery.connect.open', { app: app.app })}{' '}
                                <span className="igr:sr-only">{t('guides.ui.opensNewTab')}</span>
                            </a>
                        </Button>
                    ) : undefined
                }
            >
                {result.found === false ? t('actionGallery.try.notFoundBody') : null}
            </Callout>
            {app.kind === 'read' && result.found !== false && values.length > 0 ? (
                <dl className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:text-support">
                    {values.map(([title, value]) => (
                        <div key={title} className="igr:grid igr:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] igr:gap-3 igr:px-3.5 igr:py-2">
                            <dt className="igr:break-words igr:text-muted-foreground">{title}</dt>
                            <dd className="igr:break-words igr:whitespace-pre-line igr:text-foreground">{valueText(value)}</dd>
                        </div>
                    ))}
                </dl>
            ) : null}
            {result.warning !== null ? <Callout tone="warning">{result.warning}</Callout> : null}
            {result.after.length > 0 ? (
                <div className="igr:space-y-3 igr:rounded-xl igr:border igr:bg-card igr:p-4">
                    <h4 className="igr:text-support igr:font-semibold igr:text-foreground">{t('actionGallery.try.after', { app: app.app })}</h4>
                    <Steps steps={result.after.map((text) => ({ text, url: null }))} app={app.app} />
                </div>
            ) : null}
            {result.asks !== null && result.asks !== '' ? (
                <ChatLook label={t('actionGallery.note.asksLabel')}>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.note.asksLabel')}</p>
                    <AgentSays>{result.asks}</AgentSays>
                </ChatLook>
            ) : null}
        </>
    );
}
