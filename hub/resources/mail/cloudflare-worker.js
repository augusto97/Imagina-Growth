// Entrega a Imagina Growth cada correo que llega a Cloudflare, firmado con el secreto de Plataforma → Ajustes → Correo que entra.
// En Settings → Variables and Secrets: IGR_URL (la dirección) e IGR_SECRET (el secreto), las dos como «Secret».
const worker = {
    async email(message, env) {
        const body = await new Response(message.raw).arrayBuffer();
        const text = new TextEncoder();
        const hex = (bytes) => [...new Uint8Array(bytes)].map((b) => b.toString(16).padStart(2, '0')).join('');
        const time = String(Math.floor(Date.now() / 1000));
        const digest = hex(await crypto.subtle.digest('SHA-256', body));
        const key = await crypto.subtle.importKey('raw', text.encode(env.IGR_SECRET), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
        const signature = hex(await crypto.subtle.sign('HMAC', key, text.encode(`${time}.${message.to}.${digest}`)));
        const answer = await fetch(env.IGR_URL, {
            method: 'POST',
            headers: { 'Content-Type': 'message/rfc822', 'X-IGR-Recipient': message.to, 'X-IGR-Timestamp': time, 'X-IGR-Signature': signature },
            body,
        });
        // Si quedó guardado, no hay nada más que hacer: no lo reenvíes a otra parte desde aquí. Si no, el error le pide a quien lo mandó que
        // lo intente más tarde, y así no se pierde.
        if (!answer.ok) throw new Error(`Imagina Growth respondió ${answer.status}`);
    },
};

export default worker;
