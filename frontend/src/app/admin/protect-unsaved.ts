import { isPlatformBrowser } from '@angular/common';
import { DestroyRef, inject, PLATFORM_ID } from '@angular/core';
import { take } from 'rxjs';
import { ConfirmationService } from 'primeng/api';
import { focusAfterConfirm } from '../shared/focus-after-confirm';

/**
 * Chroni niezapisane zmiany strony: ostrzeżenie przeglądarki przy odświeżeniu i zamknięciu karty oraz `confirmLeave`
 * dla strażnika tras i wylogowania. Wywołać w kontekście wstrzykiwania (pole komponentu).
 */
export function protectUnsaved(isDirty: () => boolean): () => Promise<boolean> {
  const confirm = inject(ConfirmationService);
  if (isPlatformBrowser(inject(PLATFORM_ID))) {
    const onUnload = (e: BeforeUnloadEvent) => {
      if (!isDirty()) return;
      e.preventDefault();
      e.returnValue = '';
    };
    window.addEventListener('beforeunload', onUnload);
    inject(DestroyRef).onDestroy(() => window.removeEventListener('beforeunload', onUnload));
  }

  /** Otwarte pytanie: „Wstecz” w trakcie pytania o wylogowanie czeka na tę samą odpowiedź, zamiast otwierać drugie. */
  let pending: Promise<boolean> | null = null;
  return () => {
    if (pending) return pending;
    if (!isDirty()) return Promise.resolve(true);
    pending = askToLeave(confirm).finally(() => (pending = null));
    return pending;
  };
}

function askToLeave(confirm: ConfirmationService): Promise<boolean> {
  const active = document.activeElement;
  return new Promise((resolve) => {
    confirm.confirm({
      header: 'Niezapisane zmiany',
      message: 'Masz niezapisane zmiany. Opuścić stronę?',
      acceptLabel: 'Opuść',
      rejectLabel: 'Zostań',
      acceptButtonProps: { severity: 'danger' },
      accept: () => resolve(true),
      reject: () => {
        focusAfterConfirm(active instanceof HTMLElement && active !== document.body ? active : null);
        resolve(false);
      },
    });
    // PrimeNG podmienia pytanie na nowe bez accept/reject; bez tego czekalibyśmy na odpowiedź w nieskończoność.
    confirm.requireConfirmation$.pipe(take(1)).subscribe(() => resolve(false));
  });
}
