import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { computed, inject, Injectable, signal } from '@angular/core';
import { finalize, firstValueFrom, map, Observable, shareReplay, tap } from 'rxjs';
import { API } from '../config';
import { AuthUser, LoginResponse } from '../models';

/** Serwer jednoznacznie odrzucił sesję; brak sieci i 5xx nic o niej nie mówią. */
export const isUnauthorized = (e: unknown): boolean => e instanceof HttpErrorResponse && e.status === 401;

@Injectable({ providedIn: 'root' })
export class AuthService {
  private readonly http = inject(HttpClient);
  private token: string | null = null;
  private refreshInFlight: Observable<string> | null = null;
  readonly user = signal<AuthUser | null>(null);
  readonly isAdmin = computed(() => this.user()?.role === 'admin');

  accessToken(): string | null {
    return this.token;
  }

  async login(email: string, password: string): Promise<AuthUser> {
    const res = await firstValueFrom(this.http.post<LoginResponse>(`${API}/auth/login`, { email, password }));
    this.setSession(res);
    return res.user;
  }

  /** Jedno żądanie /auth/refresh współdzielone przez wszystkie równoległe wywołania. */
  refresh(): Observable<string> {
    this.refreshInFlight ??= this.http.post<LoginResponse>(`${API}/auth/refresh`, {}).pipe(
      tap((res) => this.setSession(res)),
      map((res) => res.accessToken),
      finalize(() => (this.refreshInFlight = null)),
      shareReplay(1),
    );
    return this.refreshInFlight;
  }

  /** false = brak sesji (401); inny błąd (sieć, 5xx) jest przekazywany dalej. */
  async ensureSession(): Promise<boolean> {
    if (this.token) return true;
    try {
      await firstValueFrom(this.refresh());
      return true;
    } catch (e) {
      if (isUnauthorized(e)) return false;
      throw e;
    }
  }

  /** Błąd inny niż 401 = sesja na serwerze (ciasteczko) nadal działa, więc nie udajemy wylogowania. */
  async logout(): Promise<void> {
    try {
      await firstValueFrom(this.http.post(`${API}/auth/logout`, {}));
    } catch (e) {
      if (!isUnauthorized(e)) throw e;
    }
    this.clear();
  }

  clear(): void {
    this.token = null;
    this.user.set(null);
  }

  private setSession(res: LoginResponse): void {
    this.token = res.accessToken;
    this.user.set(res.user);
  }
}
