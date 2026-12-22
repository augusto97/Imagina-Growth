import { ChevronDown, LifeBuoy } from 'lucide-react';
import { type ReactNode, useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { GuideBullets, GuideLinks, GuideProblems } from './GuideParts';
import { reveal } from './help';
import { CONNECTION_LINKS, type GuideFocus, hasConnectionGuide, problemList, textList } from './model';

/**
 * «Antes de conectar» en la hoja de cada tarjeta de Conexiones: lo que el cliente necesita tener listo (ser administrador
 * del Business Manager, una cuenta publicitaria con pago, un número que no esté en la app normal de WhatsApp…), el paso
 * a paso corto y lo que suele fallar con su arreglo y el botón al panel donde se hace. Se abre de entrada si la tarjeta
 * todavía no está conectada (`defaultOpen`) y, si algo falla (`failing`, 0.81.0), con lo que suele fallar primero.
 * `focus`: el problema que abre «Ver cómo se arregla».
 * `unofficial` (0.67.0): la nota del WhatsApp no oficial (`unofficialNote`) solo si la plataforma lo ofrece.
 */
export function ConnectionGuide({
    card,
    defaultOpen = false,
    failing = false,
    focus = null,
    unofficial = false,
}: {
    card: string;
    defaultOpen?: boolean;
    failing?: boolean;
    focus?: GuideFocus | null;
    unofficial?: boolean;
}) {
    const { t } = useTranslation();
    const root = useRef<HTMLDetailsElement>(null);
    const list = useRef<HTMLDivElement>(null);
    const target = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (focus === null || root.current === null) return;
        root.current.open = true;
        reveal(target.current ?? list.current);
    }, [focus]);
    if (!hasConnectionGuide(card)) return null;
    const base = `guides.connections.${card}`;
    const need = textList(t(`${base}.need`, { returnObjects: true }));
    const steps = textList(t(`${base}.steps`, { returnObjects: true }));
    const notes = [...textList(t(`${base}.notes`, { returnObjects: true })), ...(unofficial ? textList([t(`${base}.unofficialNote`, { defaultValue: '' })]) : [])];
    const problems = problemList(t(`${base}.problems`, { returnObjects: true }));
    if (need.length === 0 && steps.length === 0 && problems.length === 0) return null;
    const problemsFirst = failing || focus !== null;
    const problemsPart =
        problems.length > 0 ? (
            <div ref={list}>
                <Part title={t('guides.ui.connection.problems')}>
                    <GuideProblems problems={problems} focus={focus?.problem ?? null} focusRef={target} />
                </Part>
            </div>
        ) : null;

    return (
        <details ref={root} open={defaultOpen || failing} className="igr:group igr:rounded-xl igr:border igr:bg-muted/30">
            <summary className="igr:flex igr:cursor-pointer igr:list-none igr:items-center igr:gap-3 igr:rounded-xl igr:p-3 igr:focus-visible:outline-none igr:focus-visible:ring-3 igr:focus-visible:ring-ring/25 igr:[&::-webkit-details-marker]:hidden">
                <LifeBuoy className="igr:size-4 igr:shrink-0 igr:text-primary" aria-hidden />
                <span className="igr:min-w-0 igr:flex-1">
                    <span className="igr:block igr:text-support igr:font-semibold">{t(problemsFirst ? 'guides.ui.connection.titleFailing' : 'guides.ui.connection.title')}</span>
                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(problemsFirst ? 'guides.ui.connection.summaryFailing' : 'guides.ui.connection.summary')}</span>
                </span>
                <ChevronDown className="igr:size-4 igr:shrink-0 igr:text-muted-foreground igr:transition-transform igr:group-open:rotate-180" aria-hidden />
            </summary>
            <div className="igr:space-y-4 igr:border-t igr:p-3">
                {problemsFirst ? problemsPart : null}
                {need.length > 0 ? (
                    <Part title={t('guides.ui.connection.need')}>
                        <GuideBullets items={need} />
                    </Part>
                ) : null}
                {steps.length > 0 ? (
                    <Part title={t('guides.ui.connection.steps')}>
                        <ol className="igr:list-decimal igr:space-y-1 igr:pl-5 igr:text-support igr:text-muted-foreground igr:marker:font-semibold igr:marker:text-primary">
                            {steps.map((s) => (
                                <li key={s}>{s}</li>
                            ))}
                        </ol>
                    </Part>
                ) : null}
                <GuideLinks links={CONNECTION_LINKS[card] ?? []} />
                {notes.length > 0 ? (
                    <Part title={t('guides.ui.connection.notes')}>
                        <GuideBullets items={notes} />
                    </Part>
                ) : null}
                {problemsFirst ? null : problemsPart}
            </div>
        </details>
    );
}

function Part({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="igr:space-y-1.5">
            <h4 className="igr:text-caption igr:font-semibold igr:uppercase igr:tracking-wide igr:text-muted-foreground">{title}</h4>
            {children}
        </div>
    );
}
