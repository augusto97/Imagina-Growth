import { Download, Volume2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { isApiError } from '@/lib/api';
import { type SettingsSection, type VoiceInfo, type VoiceState, useVoiceInstall, useVoiceTest } from './settings-api';

/*
 * Plataforma → Ajustes → IA → «Voz del agente» (0.24.0, docs/diseno/voz.md §2): el estado de las voces con el motor
 * guardado, «Descargar» las de este servidor que faltan y «Probar la voz» con el audio a la vista. Va dentro del
 * formulario de la sección: botones `type="button"`, nunca un <form> anidado.
 */

const TONES: Record<VoiceState, 'success' | 'info' | 'warning' | 'destructive' | 'secondary'> = {
    ready: 'success',
    loading: 'info',
    idle: 'secondary',
    failed: 'destructive',
    off: 'secondary',
    missing: 'warning',
    down: 'warning',
    incomplete: 'warning',
};

/** ¿Se puede pedir la descarga de esta voz? Solo en este servidor y si no está lista ni bajando. */
export function canInstall(engine: string, voice: VoiceInfo): boolean {
    return engine === 'local' && (voice.state === 'idle' || voice.state === 'failed');
}

/** Megas de una voz, sin decimales («63 MB»); 0 si el servicio no lo dijo. */
export function voiceMegabytes(size: number): number {
    return size > 0 ? Math.max(1, Math.round(size / 1_000_000)) : 0;
}

export function VoicePanel({ section, dirty }: { section: SettingsSection; dirty: boolean }) {
    const { t } = useTranslation();
    const catalog = section.info.voice;
    const install = useVoiceInstall();
    const test = useVoiceTest();
    const [voice, setVoice] = useState('');
    const [installed, setInstalled] = useState<Record<string, 'ok' | 'failed'>>({});
    const [result, setResult] = useState<{ ok: true; url: string; voice: string } | { ok: false; message: string; detail?: string } | null>(null);
    const urlRef = useRef<string | null>(null);

    // El audio de la prueba vive en la memoria del navegador: se suelta al cambiarlo o al salir.
    useEffect(
        () => () => {
            if (urlRef.current) URL.revokeObjectURL(urlRef.current);
        },
        [],
    );

    if (!catalog) return null;
    const voices = catalog.voices;

    const run = () => {
        setResult(null);
        test.mutate(voice !== '' ? { voice } : {}, {
            onSuccess: (blob) => {
                if (urlRef.current) URL.revokeObjectURL(urlRef.current);
                const url = URL.createObjectURL(blob);
                urlRef.current = url;
                const picked = voice !== '' ? voice : catalog.default;
                setResult({ ok: true, url, voice: voices.find((v) => v.key === picked)?.name ?? picked });
            },
            onError: (err) => {
                const body = isApiError(err) && err.body && typeof err.body === 'object' ? (err.body as { message?: string; detail?: string }) : null;
                setResult({ ok: false, message: body?.message ?? (isApiError(err) ? err.message : t('errors.title')), detail: body?.detail });
            },
        });
    };

    const startInstall = (key: string) => {
        install.mutate(key, {
            onSuccess: () => setInstalled((s) => ({ ...s, [key]: 'ok' })),
            onError: () => setInstalled((s) => ({ ...s, [key]: 'failed' })),
        });
    };

    return (
        <div className="igr:space-y-3 igr:rounded-lg igr:border igr:bg-muted/40 igr:p-3" data-testid="voice-panel">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <p className="igr:text-[13px] igr:font-medium">{t('platformSettings.ai.voice.title')}</p>
                <Badge variant="outline">{t(`platformSettings.ai.voice.engine.${catalog.engine}`, { defaultValue: catalog.engine })}</Badge>
                <Badge variant={TONES[catalog.state]}>{t(`platformSettings.ai.voice.state.${catalog.state}`)}</Badge>
            </div>
            <p className="igr:text-xs igr:text-muted-foreground">{t('platformSettings.ai.voice.help')}</p>
            {catalog.error ? <p className="igr:break-all igr:font-mono igr:text-xs igr:text-muted-foreground">{catalog.error}</p> : null}

            {voices.length > 0 ? (
                <ul className="igr:divide-y igr:rounded-md igr:border igr:bg-card">
                    {voices.map((v) => {
                        const mb = voiceMegabytes(v.size);
                        return (
                            <li key={v.key} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:px-3 igr:py-2">
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:text-sm igr:font-medium">
                                        {v.name}
                                        {v.key === catalog.default ? <span className="igr:ml-2 igr:text-xs igr:font-normal igr:text-muted-foreground">{t('platformSettings.ai.voice.default')}</span> : null}
                                    </p>
                                    <p className="igr:text-xs igr:text-muted-foreground">
                                        {[
                                            v.accent ? t(`platformSettings.ai.voice.accent.${v.accent}`, { defaultValue: v.accent }) : null,
                                            v.gender ? t(`platformSettings.ai.voice.gender.${v.gender}`, { defaultValue: v.gender }) : null,
                                            mb > 0 ? t('platformSettings.ai.voice.size', { size: mb }) : null,
                                            v.license?.data ? t('platformSettings.ai.voice.license', { license: v.license.data }) : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                    {installed[v.key] ? (
                                        <p className={installed[v.key] === 'ok' ? 'igr:text-xs igr:text-info' : 'igr:text-xs igr:text-destructive'}>
                                            {t(installed[v.key] === 'ok' ? 'platformSettings.ai.voice.installing' : 'platformSettings.ai.voice.installFailed')}
                                        </p>
                                    ) : null}
                                </div>
                                <Badge variant={TONES[v.state]}>{t(`platformSettings.ai.voice.state.${v.state}`)}</Badge>
                                {canInstall(catalog.engine, v) && installed[v.key] !== 'ok' ? (
                                    <Button type="button" size="sm" variant="outline" loading={install.isPending && install.variables === v.key} onClick={() => startInstall(v.key)}>
                                        <Download />
                                        {t('platformSettings.ai.voice.install')}
                                    </Button>
                                ) : null}
                            </li>
                        );
                    })}
                </ul>
            ) : catalog.engine !== 'off' ? (
                <p className="igr:text-xs igr:text-muted-foreground">{t('platformSettings.ai.voice.none')}</p>
            ) : null}

            {catalog.engine !== 'off' ? (
                <div className="igr:flex igr:flex-wrap igr:items-end igr:gap-2">
                    <div className="igr:min-w-0 igr:flex-1 igr:basis-56 igr:space-y-1.5">
                        <Label htmlFor="ps-voice-test">{t('platformSettings.ai.voice.test.label')}</Label>
                        <Select id="ps-voice-test" value={voice} onChange={(e) => setVoice(e.target.value)}>
                            <option value="">{t('platformSettings.ai.voice.test.default')}</option>
                            {voices.map((v) => (
                                <option key={v.key} value={v.key}>
                                    {v.name}
                                </option>
                            ))}
                        </Select>
                    </div>
                    <Button type="button" variant="outline" className="igr:h-9" loading={test.isPending} onClick={run}>
                        <Volume2 />
                        {t('platformSettings.ai.voice.test.run')}
                    </Button>
                </div>
            ) : null}
            {dirty && catalog.engine !== 'off' ? <p className="igr:text-xs igr:text-warning">{t('platformSettings.ai.voice.test.unsaved')}</p> : null}
            {result?.ok ? (
                <div className="igr:space-y-1">
                    <p className="igr:text-xs igr:text-success">{t('platformSettings.ai.voice.test.ok', { voice: result.voice })}</p>
                    <audio controls autoPlay src={result.url} className="igr:h-10 igr:w-full igr:max-w-sm" aria-label={t('platformSettings.ai.voice.test.run')} />
                </div>
            ) : null}
            {result && !result.ok ? (
                <Callout tone="danger" title={t('platformSettings.ai.voice.test.failTitle')}>
                    <p>{result.message}</p>
                    {result.detail ? (
                        <details className="igr:mt-1 igr:text-xs">
                            <summary className="igr:cursor-pointer igr:text-muted-foreground">{t('platformSettings.ai.voice.test.detail')}</summary>
                            <p className="igr:mt-1 igr:break-all igr:font-mono">{result.detail}</p>
                        </details>
                    ) : null}
                </Callout>
            ) : null}
        </div>
    );
}
