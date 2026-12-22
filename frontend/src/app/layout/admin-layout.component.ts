import { DOCUMENT } from '@angular/common';
import { Component, inject, viewChild } from '@angular/core';
import { Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { ConfirmationService, MessageService } from 'primeng/api';
import { Button } from 'primeng/button';
import { ConfirmDialog } from 'primeng/confirmdialog';
import { Toast } from 'primeng/toast';
import { A11yToolbarComponent } from '../a11y/a11y-toolbar.component';
import { LEAVE_CONFIRMED, LeaveConfirmable } from '../admin/unsaved-changes.guard';
import { apiErrorMessage } from '../core/api-error';
import { AuthService } from '../core/auth/auth.service';
import { focusAfterConfirm } from '../shared/focus-after-confirm';

@Component({
  selector: 'app-admin-layout',
  imports: [RouterOutlet, RouterLink, RouterLinkActive, Button, Toast, ConfirmDialog, A11yToolbarComponent],
  providers: [MessageService, ConfirmationService],
  template: `
    <a class="skip-link" href="#main" (click)="skipToMain($event)">Przejdź do treści</a>
    <!-- Ustawienia z części publicznej (localStorage + skrypt pre-paint) obowiązują i tutaj — muszą dać się zmienić. -->
    <app-a11y-toolbar />
    <header class="top">
      <a routerLink="/" class="home">← Strona</a>
      <strong class="title">Panel administracyjny</strong>
      <span class="spacer"></span>
      <span class="user">{{ auth.user()?.name }}</span>
      <p-button label="Wyloguj" severity="secondary" size="small" (onClick)="logout($event)" />
    </header>
    <div class="body">
      <nav aria-label="Menu panelu">
        <a routerLink="/admin/wpisy" routerLinkActive="active">Wpisy</a>
        @if (auth.isAdmin()) {
          <a routerLink="/admin/grupy" routerLinkActive="active">Grupy</a>
          <a routerLink="/admin/tresci" routerLinkActive="active">Treści podstron</a>
          <a routerLink="/admin/motywy" routerLinkActive="active">Motywy</a>
          <a routerLink="/admin/uzytkownicy" routerLinkActive="active">Użytkownicy</a>
          <a routerLink="/admin/kopia" routerLinkActive="active">Kopia zapasowa</a>
        }
      </nav>
      <main id="main" tabindex="-1"><router-outlet /></main>
    </div>
    <p-toast />
    <p-confirmdialog />
  `,
  styles: `
    .top { display: flex; flex-wrap: wrap; gap: .5rem 1rem; align-items: center; padding: .75rem 1rem; background: var(--app-primary-900); color: #fff; }
    .top a { color: #fff; white-space: nowrap; }
    .spacer { flex: 1; }
    .user { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .body { display: grid; grid-template-columns: 14rem minmax(0, 1fr); min-height: calc(100vh - 3.5rem); }
    nav { display: flex; flex-direction: column; gap: .25rem; padding: 1rem; background: var(--app-primary-50); }
    nav a { padding: .5rem .75rem; border-radius: .5rem; color: var(--app-text); text-decoration: none; }
    nav a.active { background: var(--app-primary-200); font-weight: 700; }
    main { padding: 1.5rem; min-width: 0; outline: none; }
    @media (max-width: 48rem) {
      .body { grid-template-columns: minmax(0, 1fr); }
      nav { flex-direction: row; flex-wrap: wrap; padding: .5rem 1rem; }
      nav a { padding: .375rem .625rem; }
      main { padding: 1rem; }
    }
    @media (max-width: 40rem) {
      .top { padding: .5rem 1rem; }
      /* Tytuł w osobnej linii, pod nim „← Strona” … użytkownik + Wyloguj. */
      .title { order: -1; flex-basis: 100%; }
      .spacer { display: none; }
      /* Długie imię i nazwisko przycina się wielokropkiem zamiast spychać „Wyloguj” do kolejnej linii. */
      .user { flex: 1 1 0; text-align: right; }
    }
  `,
})
export class AdminLayoutComponent {
  protected readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  private readonly doc = inject(DOCUMENT);
  private readonly messages = inject(MessageService);
  private readonly outlet = viewChild.required(RouterOutlet);
  private loggingOut = false;

  /** href="#main" z <base href="/"> nawigowałby na stronę główną — przenosimy fokus ręcznie. */
  protected skipToMain(event: Event): void {
    event.preventDefault();
    this.doc.getElementById('main')?.focus();
  }

  /**
   * Najpierw pytamy o niezapisane zmiany („Zostań” = nadal zalogowany), potem kończymy sesję, a stronę opuszczamy
   * dopiero po udanym wylogowaniu: przy awarii zostają panel, wpisany tekst i przycisk do ponownej próby.
   */
  protected async logout(event: Event): Promise<void> {
    // Bez atrybutu disabled: wyłączony przycisk gubi fokus, a drugie kliknięcie i tak zatrzymuje `loggingOut`.
    const button = (event.target as HTMLElement).closest('button');
    if (!(await this.confirmLeave())) {
      focusAfterConfirm(button);
      return;
    }
    if (this.loggingOut) return;
    this.loggingOut = true;
    try {
      await this.auth.logout();
      await this.router.navigate(['/admin/logowanie'], { info: LEAVE_CONFIRMED });
    } catch (e) {
      this.messages.add({ severity: 'error', summary: 'Nie udało się wylogować', detail: apiErrorMessage(e), life: 10_000 });
      focusAfterConfirm(button);
    } finally {
      this.loggingOut = false;
    }
  }

  private confirmLeave(): Promise<boolean> {
    const outlet = this.outlet();
    const page = outlet.isActivated ? (outlet.component as Partial<LeaveConfirmable>) : null;
    return page?.confirmLeave?.() ?? Promise.resolve(true);
  }
}
