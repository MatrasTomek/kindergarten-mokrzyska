import { ConfirmationService } from 'primeng/api';
import { focusAfterConfirm } from './focus-after-confirm';

/** Pytanie przed zamknięciem okna edycji z niezapisanymi zmianami; „Zostań” oddaje fokus tam, gdzie był. */
export function confirmDiscard(confirm: ConfirmationService, close: () => void): void {
  const active = document.activeElement;
  confirm.confirm({
    header: 'Niezapisane zmiany',
    message: 'Masz niezapisane zmiany. Zamknąć okno bez zapisywania?',
    acceptLabel: 'Zamknij',
    rejectLabel: 'Zostań',
    acceptButtonProps: { severity: 'danger' },
    accept: close,
    reject: () => focusAfterConfirm(active instanceof HTMLElement && active !== document.body ? active : null),
  });
}
