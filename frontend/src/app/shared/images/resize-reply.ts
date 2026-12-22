import { UnsupportedImageError } from './image-resize';

/** Odpowiedź workera. postMessage gubi klasę błędu, dlatego nieobsługiwany format idzie jako osobna flaga. */
export type ResizeReply =
  | { id: number; ok: true; image: Blob; thumb: Blob }
  | { id: number; ok: false; error: string; unsupported: boolean };
type FailureReply = Extract<ResizeReply, { ok: false }>;

export function failureReply(id: number, e: unknown): FailureReply {
  return { id, ok: false, error: e instanceof Error ? e.message : 'Błąd przetwarzania zdjęcia', unsupported: e instanceof UnsupportedImageError };
}

export function errorFromReply(reply: FailureReply): Error {
  return reply.unsupported ? new UnsupportedImageError() : new Error(reply.error);
}
