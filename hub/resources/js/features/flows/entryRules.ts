import type { FlowEntry } from './types';

/** Después de estos días, lo que quedó a medias ya no viene al caso y se propone terminar. */
const STALE_MS = 2 * 86_400_000;

export function isStale(entry: FlowEntry): boolean {
    return entry.waiting?.since != null && Date.now() - Date.parse(entry.waiting.since) > STALE_MS;
}
