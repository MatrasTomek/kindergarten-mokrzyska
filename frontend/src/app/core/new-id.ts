/**
 * Identyfikator nowego wpisu lub treści (format ObjectId: czas + losowe bajty). Nadaje go formularz, a nie serwer:
 * ponowione „Zapisz” po zgubionej odpowiedzi ma to samo `id`, więc serwer nie tworzy drugiego elementu.
 */
export function newId(): string {
  const time = Math.floor(Date.now() / 1000).toString(16).padStart(8, '0');
  return time + Array.from(crypto.getRandomValues(new Uint8Array(8)), (b) => b.toString(16).padStart(2, '0')).join('');
}
