import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { linkUrl } from './format';

/** Un enlace en un correo (0.96.0): las palabras que se leen y a dónde llevan. */
export default function MailLinkDialog({ words, onAdd, onClose }: { words: string; onAdd: (words: string, url: string) => void; onClose: () => void }) {
    const { t } = useTranslation();
    // Si lo elegido ya es una dirección, va en su sitio.
    const given = /^https?:\/\//iu.test(words.trim()) ? words.trim() : '';
    const [label, setLabel] = useState(given === '' ? words.replace(/\s+/gu, ' ').trim() : '');
    const [url, setUrl] = useState(given);
    const [failed, setFailed] = useState(false);
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:sm:max-w-md" onCloseAutoFocus={(e) => e.preventDefault()}>
                <DialogHeader>
                    <DialogTitle>{t('inboxEmail.link.title')}</DialogTitle>
                    <DialogDescription>{t('inboxEmail.link.help')}</DialogDescription>
                </DialogHeader>
                <form
                    noValidate
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const ready = linkUrl(url);
                        if (ready === null) setFailed(true);
                        else onAdd(label, ready);
                    }}
                >
                    <Field label={t('inboxEmail.link.words')} optional>
                        {(field) => <Input {...field} value={label} maxLength={200} onChange={(e) => setLabel(e.target.value)} placeholder={t('inboxEmail.link.wordsPlaceholder')} />}
                    </Field>
                    <Field label={t('inboxEmail.link.url')} error={failed ? t('inboxEmail.link.bad') : undefined}>
                        {(field) => (
                            <Input
                                {...field}
                                autoFocus
                                inputMode="url"
                                autoCapitalize="none"
                                spellCheck={false}
                                value={url}
                                maxLength={2000}
                                placeholder="https://"
                                onChange={(e) => {
                                    setUrl(e.target.value);
                                    setFailed(false);
                                }}
                            />
                        )}
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={url.trim() === ''}>
                            {t('inboxEmail.link.add')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
