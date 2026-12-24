import type { CampaignChannel, CampaignStatus } from '@/features/campaigns/types';

/* Formas JSON de las aprobaciones (hub/routes/api/approvals.php, docs/diseno/para-la-agencia.md §3). */

export type ApprovalStatus = 'waiting' | 'approved' | 'changes' | 'outdated' | 'expired' | 'cancelled';
/** Por dónde se le pidió; `panel`: quien aprueba en el negocio la aprobó al programarla. */
export type ApprovalChannel = 'app' | 'email' | 'whatsapp' | 'panel';
/** Al aprobarla: que salga sola en su fecha, o avisarle a quien la pidió para que la programe. */
export type OnApprove = 'send' | 'notify';
/** Qué pasó con la campaña aprobada. `held`: algo no la dejó programar. */
export type ApprovalOutcome = 'scheduled' | 'waiting_meta' | 'notified' | 'held' | 'replaced';
/** Qué le toca a quien mira antes de programarla: `ask`, pedirla; `sign`, queda aprobada por esa persona al programarla. */
export type ApprovalNeed = 'ask' | 'sign';

/** Cómo va la aprobación de una campaña (lista, calendario y ficha). */
export interface CampaignApproval {
    id: string;
    request: string | null;
    status: ApprovalStatus;
    who: string;
    channel: ApprovalChannel | null;
    on_approve: OnApprove | null;
    asked_at: string | null;
    due_at: string | null;
    answered_at: string | null;
    comment: string | null;
    /** Qué le falta, en palabras; null si ya está aprobada. */
    message: string | null;
    outcome: ApprovalOutcome | null;
    outcome_note: string | null;
}

export interface TeamPerson {
    id: string;
    name: string;
    email: string;
    role: string;
    agency: boolean;
}

/** Alguien sin cuenta: su nombre y por dónde le llega el enlace. */
export interface GuestPerson {
    name: string;
    channel: 'email' | 'whatsapp';
    contact: string;
}

export interface AskCampaign {
    id: string;
    name: string;
    /** Por qué no se puede pedir todavía. */
    problem: string | null;
    closes_at: string | null;
    dated: boolean;
    reminder: boolean;
    waits_meta: boolean;
}

export interface AskOptions {
    required: boolean;
    can_approve: boolean;
    people: TeamPerson[];
    guests: GuestPerson[];
    /** Con la regla prendida, solo se le puede pedir a estas personas. */
    only_these: boolean;
    can_email: boolean;
    campaigns: AskCampaign[];
}

export type AskTo = { user: string } | GuestPerson;

export interface AskBody {
    campaigns: string[];
    to: AskTo;
    on_approve: OnApprove;
}

export type SeenMessage =
    | { kind: 'email'; subject: string; preheader: string | null; html: string }
    | {
          kind: 'whatsapp';
          header: { type: 'text' | 'image' | 'video' | 'document' | 'location'; value: string } | null;
          text: string;
          footer: string | null;
          buttons: { type: string; text: string; to: string | null }[];
          asks_to_call?: boolean;
      }
    | { kind: 'sms'; text: string; segments?: number };

export interface SeenFact {
    key: 'people' | 'when' | 'cost' | 'coupon' | 'sender' | 'versions';
    label: string;
    value: string;
    notes: string[];
}

/** Lo que alguien vio (o ve) al aprobar una campaña, y qué respondió. */
export interface SeenCopy {
    id: string;
    campaign: { id: string; name: string; status: CampaignStatus } | null;
    title: string;
    channel: CampaignChannel;
    facts: SeenFact[];
    versions: { key: string; weight: number; name: string | null; message: SeenMessage | null }[];
    changes: { label: string; before: string | null; after: string | null }[];
    /** Solo mientras espera: se manda al aprobar, para aprobar exactamente esto. */
    fingerprint: string | null;
    status: ApprovalStatus;
    /** ¿Tiene fecha, o empieza a salir apenas la aprueben? */
    dated: boolean;
    due_at: string | null;
    answered_at: string | null;
    answered_name: string | null;
    answered_from: string | null;
    comment: string | null;
    outcome: ApprovalOutcome | null;
    outcome_note: string | null;
    /** Lo que cambió después de pedirla, de corrido: «el mensaje y cuándo sale». */
    changed: string | null;
    closed_at: string | null;
}

export interface ApprovalShare {
    link: string;
    contact: string | null;
    text: string;
    whatsapp: string | null;
}

export interface ApprovalRequest {
    id: string;
    channel: ApprovalChannel;
    on_approve: OnApprove;
    person: string | null;
    who: string;
    to_me: boolean;
    can_answer: boolean;
    asked_by: string | null;
    asked_at: string | null;
    sent_at: string | null;
    can_email: boolean;
    share: ApprovalShare | null;
    items: SeenCopy[];
}

export type AnswerResult = 'done' | 'already' | 'changed' | 'closed';
export type AnswerBody = { approve: Record<string, string> } | { change: string; seen: string; comment: string };
export type AnswerResponse = ApprovalRequest & { results: Record<string, AnswerResult> };

/** Una vez que se pidió, en la historia de la campaña. */
export interface ApprovalEntry extends Pick<SeenCopy, 'status' | 'due_at' | 'answered_at' | 'answered_name' | 'answered_from' | 'comment' | 'outcome' | 'outcome_note' | 'changed' | 'closed_at'> {
    id: string;
    request: string | null;
    live: boolean;
    channel: ApprovalChannel | null;
    person: string | null;
    asked_by: string | null;
    asked_at: string | null;
}

export type ApprovalProof = SeenCopy & { person: string | null; who: string; asked_at: string | null };

/** «Toda campaña necesita aprobación», y de quién. */
export interface ApprovalRule {
    required: boolean;
    can_manage: boolean;
    can_approve: boolean;
    approvers: string[];
    people: (TeamPerson & { approves: boolean; always: boolean })[];
    guest: GuestPerson | null;
}

export interface ApprovalRuleBody {
    required: boolean;
    users: string[];
    guest: GuestPerson | null;
}
