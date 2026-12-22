import { inject } from '@angular/core';
import { CanActivateFn, RedirectCommand, Router } from '@angular/router';
import { apiErrorMessage } from '../api-error';
import { AuthService } from './auth.service';

/** Powód pokazania logowania zamiast panelu, przekazywany w `info` nawigacji (czyta go LoginPage). */
export interface LoginInfo { loginError: string }

export const authGuard: CanActivateFn = async () => {
  const auth = inject(AuthService);
  const router = inject(Router);
  const login = router.createUrlTree(['/admin/logowanie']);
  try {
    return (await auth.ensureSession()) ? true : login;
  } catch (e) {
    // Awaria, a nie brak sesji: adres w pasku zostaje, więc odświeżenie strony spróbuje ponownie bez logowania.
    const info: LoginInfo = { loginError: apiErrorMessage(e) };
    return new RedirectCommand(login, { skipLocationChange: true, info });
  }
};

export const adminGuard: CanActivateFn = () =>
  inject(AuthService).isAdmin() ? true : inject(Router).createUrlTree(['/admin/wpisy']);
