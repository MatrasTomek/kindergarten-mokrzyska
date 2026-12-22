import { inject } from '@angular/core';
import { CanDeactivateFn, Router } from '@angular/router';

export interface LeaveConfirmable { confirmLeave(): Promise<boolean> }

/** `info` nawigacji po wylogowaniu: o niezapisane zmiany zapytano już przed wylogowaniem. */
export const LEAVE_CONFIRMED = 'leave-confirmed';

/** Pyta o zgodę na opuszczenie strony, gdy są niezapisane zmiany (osobny plik, by nie ładować edytora z trasami). */
export const unsavedChangesGuard: CanDeactivateFn<LeaveConfirmable> = (page) =>
  inject(Router).currentNavigation()?.extras.info === LEAVE_CONFIRMED || page.confirmLeave();
