import { ArrowRight, FileText } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import type { WebLook } from './types';

interface Props {
    value: string;
    onChange: (value: string) => void;
    onLook: (address: string) => void;
    looking: boolean;
    /** Lo que se vio, si no es una web donde poner el chat. */
    look: WebLook | null;
    /** Un fallo del servidor. */
    error: string | undefined;
    onNone: (() => void) | undefined;
    title: 'h2' | 'h3';
}

/**
 * Lo primero, y a veces lo único, que escribe el dueño: su dirección, como la tenga a mano. Lo que está mal escrito se dice en el campo; su página
 * en una red o en una tienda ajena no es un error suyo: se le dice por qué no sirve y qué sí.
 */
export function AddressStep({ value, onChange, onLook, looking, look, error, onNone, title: Title }: Props) {
    const { t } = useTranslation();
    const problem = look?.problem ?? null;
    const elsewhere = problem === 'social' || problem === 'marketplace' ? (look?.where ?? '') : null;
    const guess = look?.suggestion ?? null;
    return (
        <form
            noValidate
            className="igr:space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                onLook(value);
            }}
        >
            <Title className="igr:text-section igr:font-semibold" data-step-title>
                {t('anyWeb.address.title')}
            </Title>
            <Field
                label={t('anyWeb.address.label')}
                hint={t('anyWeb.address.hint')}
                error={error ?? (problem !== null && elsewhere === null ? t(`anyWeb.address.problem.${problem}`, { where: look?.where ?? '' }) : undefined)}
            >
                {(field) => (
                    <Input
                        {...field}
                        value={value}
                        onChange={(e) => onChange(e.target.value)}
                        placeholder={t('anyWeb.address.placeholder')}
                        inputMode="url"
                        autoComplete="url"
                        autoCapitalize="none"
                        autoCorrect="off"
                        spellCheck={false}
                        maxLength={2048}
                    />
                )}
            </Field>
            {guess !== null ? (
                <Button type="button" variant="outline" size="sm" onClick={() => onLook(guess)}>
                    {t('anyWeb.address.useGuess', { address: guess })}
                </Button>
            ) : null}
            {elsewhere !== null ? (
                <Callout
                    tone="warning"
                    title={t('anyWeb.address.elsewhere.title', { where: elsewhere })}
                    action={
                        onNone ? (
                            <Button type="button" size="sm" variant="outline" onClick={onNone}>
                                <FileText aria-hidden />
                                {t('anyWeb.address.contact')}
                            </Button>
                        ) : undefined
                    }
                >
                    {t('anyWeb.address.elsewhere.body')}
                </Callout>
            ) : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <Button type="submit" loading={looking}>
                    {t(looking ? 'anyWeb.address.looking' : 'anyWeb.address.submit')}
                    {looking ? null : <ArrowRight aria-hidden />}
                </Button>
                {onNone && elsewhere === null ? (
                    <Button type="button" variant="ghost" onClick={onNone}>
                        {t('anyWeb.address.none')}
                    </Button>
                ) : null}
            </div>
        </form>
    );
}
