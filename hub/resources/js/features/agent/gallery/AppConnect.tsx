import { Eye, EyeOff, Wand2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyButton } from '@/components/ui/copy-field';
import { Field } from '@/components/ui/field';
import { BoxFold } from '@/components/ui/fold';
import { Input } from '@/components/ui/input';
import { randomToken } from '@/features/platform/settings-model';
import type { ProblemAt } from './Fill';
import { connects, isSecret, otherHost } from './model';
import { Steps } from './Rich';
import type { AppDraft, AppInput, GalleryApp } from './types';
import { StepTitle } from './Wizard';

/** Lo que recibe cada campo de esa app: lo escrito, lo guardado y cómo cambiarlo. */
export interface ConnectProps {
    app: GalleryApp;
    draft: AppDraft;
    /** Las claves guardadas y cómo terminan. */
    saved: Record<string, string | null>;
    onInput: (key: string, value: string) => void;
    onForget: (key: string, forget: boolean) => void;
    problemAt: ProblemAt;
}

/** Primer paso de una app de la lista (0.90.0): cómo se saca su clave o su dirección allá y dónde se pega aquí. */
export function ConnectStep({ onOther, ...props }: ConnectProps & { /** «Otra app»: se conecta con un enlace. */ onOther: () => void }) {
    const { t } = useTranslation();
    const { app, saved } = props;
    const inputs = app.inputs.filter(connects);
    // Con todo guardado, los pasos se pliegan: quien vuelve casi nunca viene a eso.
    const done = inputs.every((i) => !isSecret(i) || i.key in saved) && Object.keys(saved).length > 0;
    return (
        <>
            <StepTitle title={t('actionGallery.connect.title', { app: app.app })} help={t(done ? 'actionGallery.connect.done' : 'actionGallery.connect.help', { app: app.app })} />
            {app.needs !== null ? <Callout tone="warning">{app.needs}</Callout> : null}
            {app.other !== null ? (
                <Callout
                    tone="neutral"
                    action={
                        <Button type="button" size="sm" variant="outline" onClick={onOther}>
                            {t('actionGallery.connect.other')}
                        </Button>
                    }
                >
                    {app.other}
                </Callout>
            ) : null}
            {done ? (
                <BoxFold label={t('actionGallery.connect.how', { app: app.app })}>
                    <Steps steps={app.steps} app={app.app} />
                </BoxFold>
            ) : (
                <Steps steps={app.steps} app={app.app} />
            )}
            {app.example !== null && app.example !== undefined ? <Example app={app} /> : null}
            <div className="igr:space-y-4 igr:border-t igr:pt-5">
                {inputs.map((input) => (
                    <ConnectInput key={input.key} input={input} {...props} />
                ))}
            </div>
        </>
    );
}

/** Lo que debe contestar, cuando la respuesta se arma allá. */
function Example({ app }: { app: GalleryApp }) {
    const { t } = useTranslation();
    const text = typeof app.example === 'string' ? app.example : JSON.stringify(app.example, null, 2);
    return (
        <div className="igr:space-y-2">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <h4 className="igr:text-support igr:font-semibold igr:text-foreground">{t('actionGallery.connect.example')}</h4>
                <CopyButton value={text} size="sm" variant="ghost">
                    {t('ui.copy.copy')}
                </CopyButton>
            </div>
            <pre className="igr:overflow-x-auto igr:rounded-lg igr:border igr:bg-muted/50 igr:px-3 igr:py-2 igr:font-mono igr:text-caption igr:text-foreground" tabIndex={0} aria-label={t('actionGallery.connect.example')}>
                {text}
            </pre>
            <p className="igr:text-caption igr:text-muted-foreground">{t('actionGallery.connect.exampleHelp')}</p>
        </div>
    );
}

function ConnectInput({ input, app, draft, saved, onInput, onForget, problemAt }: ConnectProps & { input: AppInput }) {
    const { t } = useTranslation();
    const [changing, setChanging] = useState(false);
    const value = draft.inputs[input.key] ?? '';
    const problem = problemAt(`inputs.${input.key}`);
    const gone = draft.forget.includes(input.key);
    const kept = isSecret(input) && input.key in saved && !gone;
    // Dos claves que van juntas se cambian juntas: al escribir una, se pide la otra.
    const together = input.type === 'secret' && app.inputs.some((i) => i.type === 'secret' && (draft.inputs[i.key] ?? '') !== '');

    if (kept && !changing && !together && value === '' && problem === undefined) {
        const end = saved[input.key] ?? null;
        return (
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-x-3 igr:gap-y-1.5">
                <div className="igr:min-w-0">
                    <p className="igr:text-support igr:font-medium igr:text-foreground">{input.label}</p>
                    <p className="igr:text-support igr:text-muted-foreground">{end === null ? t('actionGallery.connect.saved') : t('actionGallery.connect.savedEnd', { end })}</p>
                </div>
                <div className="igr:flex igr:gap-2">
                    <Button type="button" size="sm" variant="outline" onClick={() => setChanging(true)}>
                        {t('actionGallery.connect.change')}{' '}
                        <span className="igr:sr-only">{input.label}</span>
                    </Button>
                    {input.optional ? (
                        <Button type="button" size="sm" variant="ghost" onClick={() => onForget(input.key, true)}>
                            {t('actionGallery.connect.remove')}{' '}
                            <span className="igr:sr-only">{input.label}</span>
                        </Button>
                    ) : null}
                </div>
            </div>
        );
    }

    const change = (now: string) => {
        if (gone) onForget(input.key, false);
        onInput(input.key, now);
    };
    const other = otherHost(input, value);
    return (
        <div className="igr:space-y-2">
            <Field label={input.label} hint={input.help ?? undefined} error={problem} optional={input.optional}>
                {(a) =>
                    input.type === 'secret' ? (
                        <SecretInput field={a} input={input} value={value} onChange={change} autoFocus={changing} />
                    ) : (
                        <Input
                            {...a}
                            value={value}
                            autoFocus={changing}
                            autoComplete="off"
                            autoCapitalize="none"
                            spellCheck={false}
                            inputMode={input.type === 'address' ? 'url' : 'text'}
                            placeholder={input.placeholder ?? undefined}
                            onChange={(e) => change(e.target.value)}
                        />
                    )
                }
            </Field>
            {kept && changing ? (
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    onClick={() => {
                        onInput(input.key, '');
                        setChanging(false);
                    }}
                >
                    {t('actionGallery.connect.keep')}
                </Button>
            ) : null}
            {other !== null ? <Callout tone="warning">{t('actionGallery.connect.otherHost', { host: other, app: app.app, usual: input.host })}</Callout> : null}
        </div>
    );
}

/** Una clave: tapada mientras no se pida verla y, si la inventa la persona, con una hecha y su botón de copiar. */
function SecretInput({ field, input, value, onChange, autoFocus }: { field: { id: string }; input: AppInput; value: string; onChange: (value: string) => void; autoFocus: boolean }) {
    const { t } = useTranslation();
    const [visible, setVisible] = useState(false);
    const look = t(visible ? 'actionGallery.connect.hide' : 'actionGallery.connect.show');
    return (
        <div className="igr:flex igr:flex-wrap igr:gap-2">
            <Input
                {...field}
                type={visible ? 'text' : 'password'}
                autoFocus={autoFocus}
                autoComplete="new-password"
                autoCapitalize="none"
                spellCheck={false}
                className="igr:min-w-0 igr:flex-1 igr:basis-48"
                value={value}
                placeholder={input.placeholder ?? undefined}
                onChange={(e) => onChange(e.target.value)}
            />
            <Button type="button" variant="outline" size="icon" aria-label={look} title={look} aria-pressed={visible} onClick={() => setVisible((v) => !v)}>
                {visible ? <EyeOff aria-hidden /> : <Eye aria-hidden />}
            </Button>
            {input.generate ? (
                value === '' ? (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => {
                            onChange(randomToken());
                            setVisible(true);
                        }}
                    >
                        <Wand2 aria-hidden />
                        {t('actionGallery.connect.make')}
                    </Button>
                ) : (
                    <CopyButton value={value}>{t('ui.copy.copy')}</CopyButton>
                )
            ) : null}
        </div>
    );
}
