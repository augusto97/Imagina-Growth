import type { SiteCan, SiteDetail, SitePlatform } from '@/api/types';

/* Una web sin el plugin de WordPress (0.95.0, docs/diseno/en-cualquier-web.md): App\Domain\Sites\Http\WebSiteController y Web\WebSiteView. */

/** Cómo se pone el código: pegado en la web o con Google Tag Manager. */
export type WebVia = 'code' | 'tag_manager';

/** Los pasos de una plataforma: `**así**` es un nombre del menú y `` `así` `` lo que se escribe tal cual (`GuideText`). */
export interface WebGuide {
    name: string;
    before: string[];
    steps: string[];
    after: string[];
    /** Por qué suele desaparecer el código ahí. */
    gone: string;
    help: string | null;
    /** ¿Se puede leer lo que la persona respondió en el aviso de cookies de esa plataforma? */
    reads_consent: boolean;
    /** Ahí el código solo entra con Google Tag Manager: no se pregunta dónde se va a pegar. */
    tag_manager: boolean;
}

export interface WebAbilities {
    shop: boolean;
    works: SiteCan[];
    missing: SiteCan[];
    reads_consent: boolean;
}

/** Lo que pasó al comprobar, ya en palabras (`WebCheckText`). */
export interface WebSays {
    tone: 'ok' | 'wait' | 'warning' | 'error';
    title: string;
    text: string | null;
    /** Lo que hay que copiar: la IP que se permite o las direcciones de cada parte de su regla de seguridad. */
    copy: { label: string; value: string }[];
}

export type WebCheckResult =
    | 'works_html'
    | 'works_visit'
    | 'twice'
    | 'also_other'
    | 'inner_only'
    | 'absent'
    | 'other'
    | 'as_text'
    | 'csp'
    | 'tag_manager'
    | 'moved'
    | 'closed'
    | 'password'
    | 'blocked';

export interface WebCheck {
    result: WebCheckResult;
    says: WebSays;
    /** `moved`: a dónde lleva y si se puede sumar. */
    to?: string;
    can_add?: boolean;
    /** `blocked`: qué firewall fue y la IP con la que llegamos. */
    firewall?: string | null;
    ip?: string | null;
}

export type WebLineState = 'pending' | 'off' | 'gone' | 'blocked' | 'ok';

export interface WebOtherAddress {
    id: string;
    address: string;
    /** `pending`: alguien abrió la web desde ahí y falta decir si es del negocio. */
    status: 'pending' | 'allowed';
    first_seen_at: string | null;
    last_seen_at: string | null;
}

/** Lo que una web con la línea de código suma a su detalle (`site.web`). */
export interface WebLine extends WebAbilities {
    code: string;
    via: WebVia;
    guides: Record<string, WebGuide>;
    line: {
        state: WebLineState;
        /** La última visita con el código funcionando, y la última vez que se vio escrito en la página. */
        visit_at: string | null;
        html_seen_at: string | null;
        checked_at: string | null;
        check: WebCheck | null;
    };
    addresses: WebOtherAddress[];
    /** El enlace para quien maneja la web, si está vivo. */
    link: { url: string; expires_at: string } | null;
}

/** Por qué lo que se escribió no es una web donde poner el chat (`WebAddress`). */
export type WebAddressProblem = 'social' | 'marketplace' | 'editor' | 'private' | 'email' | 'incomplete';

/** Por qué no se pudo leer (`WebPage`). */
export type WebReading = 'not_found' | 'unreachable' | 'timeout' | 'too_large' | 'http_error' | 'blocked' | 'password';

/** Lo que se vio en la dirección, antes de conectar nada (`LookAtWeb`). */
export interface WebLook {
    url: string | null;
    address: string | null;
    problem: WebAddressProblem | null;
    where: string | null;
    suggestion: string | null;
    redirected_from: string | null;
    platform: SitePlatform | null;
    reading: WebReading | null;
    firewall: { name: string | null; ip: string | null } | null;
    needs_domain: boolean;
    known: {
        id: string;
        name: string | null;
        address: string;
        install: 'plugin' | 'script';
        platform: SitePlatform;
        status: string;
        removed: boolean;
        /** Tenía el plugin y ya no: puede seguir con el código. */
        can_switch: boolean;
    } | null;
    abilities: Record<SitePlatform, WebAbilities>;
}

/** Qué hizo al conectarla (`ConnectWeb`): nueva, ya estaba, volvió la que se había quitado o pasó del plugin al código. */
export type WebConnected = { site: SiteDetail; what: 'added' | 'known' | 'restored' | 'switched' };
