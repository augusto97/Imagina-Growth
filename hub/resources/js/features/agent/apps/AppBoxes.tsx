import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { serverProblems } from '@/lib/forms';
import { toast } from '@/stores/toast';
import { errorMessage } from '../../contacts/errors';
import { type Access, AccessFields, EMPTY_ACCESS } from './AccessFields';
import { type AgentAppDetail, APP_LIMITS } from './apps';
import { isConnected, useDisconnectApp, useUpdateApp } from './appsApi';

/* Lo que se cambia de una app ya conectada (0.90.0): su nombre, su enlace o su clave, y desconectarla. */

export function RenameBox({ app, onClose }: { app: AgentAppDetail; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateApp(workspace.id, app.id);
    const [name, setName] = useState(app.name);
    const [tried, setTried] = useState(false);
    const problems = serverProblems(update.error, ['name'], t('errors.generic'));
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        setTried(true);
        if (name.trim() === '') return;
        update.mutate(
            { name: name.trim() },
            {
                onSuccess: () => {
                    toast.success(t('agentApps.renameBox.saved'));
                    onClose();
                },
            },
        );
    };
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent className="igr:max-w-md">
                <form onSubmit={submit} className="igr:space-y-4" noValidate>
                    <DialogHeader>
                        <DialogTitle>{t('agentApps.renameBox.title')}</DialogTitle>
                        <DialogDescription>{t('agentApps.renameBox.help')}</DialogDescription>
                    </DialogHeader>
                    <Field label={t('agentApps.renameBox.label')} error={tried && name.trim() === '' ? t('agentApps.renameBox.missing') : (problems.field.name ?? problems.general)}>
                        {(field) => <Input {...field} autoFocus value={name} onChange={(e) => setName(e.target.value)} maxLength={APP_LIMITS.name} />}
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={update.isPending}>
                            {t('agentApps.renameBox.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Lo que quede vacío sigue como estaba. En Zapier, Make y Notion el enlace es el mismo para todos: lo que cambia es la clave. */
export function AccessBox({ app, onClose }: { app: AgentAppDetail; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useUpdateApp(workspace.id, app.id);
    const [access, setAccess] = useState<Access>(EMPTY_ACCESS);
    const [tried, setTried] = useState(false);
    const [needsLogin, setNeedsLogin] = useState(false);
    const ownLink = app.service === 'n8n' || app.service === 'other';
    const link = access.link.trim();
    const key = access.key.trim();
    const problems = serverProblems(update.error, [...(ownLink || app.service === 'zapier' ? ['link'] : []), 'key', 'header'], t('errors.generic'));
    const nothing = tried && link === '' && key === '' ? t(ownLink ? 'agentApps.accessBox.nothing' : 'agentApps.fields.missingKey') : undefined;
    const submit = async (e: SyntheticEvent) => {
        e.preventDefault();
        setTried(true);
        if (link === '' && key === '') return;
        try {
            // En Zapier pueden pegar la clave o el enlace completo: el hub sabe cuál es.
            const header = access.header.trim();
            const result = await update.mutateAsync(app.service === 'zapier' ? { service: 'zapier', link: key } : { ...(link !== '' ? { link } : {}), ...(key !== '' ? { key } : {}), ...(header !== '' ? { header } : {}) });
            if (isConnected(result)) {
                toast.success(t('agentApps.accessBox.saved', { name: result.app.name }));
                onClose();
            } else if (result.needs === 'login') {
                setNeedsLogin(true);
            }
        } catch {
            // Lo que pasó lo dice cada campo.
        }
    };
    return (
        <Dialog open onOpenChange={(open) => (open ? undefined : onClose())}>
            <DialogContent className="igr:max-w-md" dirty={link !== '' || key !== ''}>
                <form onSubmit={(e) => void submit(e)} className="igr:space-y-4" noValidate>
                    <DialogHeader>
                        <DialogTitle>{t(ownLink ? 'agentApps.accessBox.title' : 'agentApps.accessBox.titleKey', { name: app.name })}</DialogTitle>
                        <DialogDescription>{t('agentApps.accessBox.help')}</DialogDescription>
                    </DialogHeader>
                    <AccessFields
                        service={app.service}
                        name={ownLink ? null : app.name}
                        access={access}
                        onChange={(patch) => {
                            setAccess({ ...access, ...patch });
                            setTried(false);
                            setNeedsLogin(false);
                            update.reset();
                        }}
                        show={{ link: ownLink, key: true, keyRequired: true, header: ownLink }}
                        errors={{ link: ownLink ? (nothing ?? problems.field.link) : problems.field.link, key: ownLink ? problems.field.key : (nothing ?? problems.field.key), header: problems.field.header }}
                        changing={ownLink}
                    />
                    <FieldError message={needsLogin ? t('agentApps.accessBox.login') : problems.general} />
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={update.isPending}>
                            {t('agentApps.accessBox.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function DisconnectBox({ app, onClose, onDone }: { app: AgentAppDetail; onClose: () => void; onDone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const disconnect = useDisconnectApp(workspace.id, app.id);
    return (
        <ConfirmDialog
            open
            onOpenChange={(open) => (open ? undefined : onClose())}
            tone="danger"
            title={t('agentApps.disconnectBox.title', { name: app.name })}
            description={t('agentApps.disconnectBox.body', { count: app.on + app.changed, name: app.name })}
            confirmLabel={t('agentApps.disconnectBox.confirm')}
            loading={disconnect.isPending}
            onConfirm={() =>
                disconnect.mutate(undefined, {
                    onSuccess: () => {
                        toast.success(t('agentApps.disconnectBox.done', { name: app.name }));
                        onDone();
                    },
                    onError: (error) => toast.error(errorMessage(error, t)),
                })
            }
        />
    );
}
