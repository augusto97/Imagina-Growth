import { LifeBuoy } from 'lucide-react';
import { type ReactNode, useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { GuideBullets, GuideLinks, GuideProblems } from './GuideParts';
import { reveal } from './help';
import { CONNECTION_LINKS, type GuideFocus, hasConnectionGuide, problemList, textList } from './model';
import { BoxFold } from '@/components/ui/fold';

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
        <BoxFold
            ref={root}
            defaultOpen={defaultOpen || failing}
            icon={LifeBuoy}
            label={t(problemsFirst ? 'guides.ui.connection.titleFailing' : 'guides.ui.connection.title')}
            hint={t(problemsFirst ? 'guides.ui.connection.summaryFailing' : 'guides.ui.connection.summary')}
            bodyClassName="igr:space-y-4"
        >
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
        </BoxFold>
    );
}

function Part({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="igr:space-y-1.5">
            <h3 className="igr:text-caption igr:font-medium igr:text-muted-foreground">{title}</h3>
            {children}
        </div>
    );
}
