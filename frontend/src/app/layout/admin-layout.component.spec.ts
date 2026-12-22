import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, signal } from '@angular/core';
import { Router, provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { providePrimeNG } from 'primeng/config';
import { unsavedChangesGuard } from '../admin/unsaved-changes.guard';
import { AuthService } from '../core/auth/auth.service';
import { AdminLayoutComponent } from './admin-layout.component';

describe('AdminLayoutComponent', () => {
  const logout = vi.fn(() => Promise.resolve());

  function render(isAdmin: boolean) {
    logout.mockClear();
    TestBed.configureTestingModule({
      imports: [AdminLayoutComponent],
      providers: [
        provideRouter([]), providePrimeNG(),
        { provide: AuthService, useValue: { isAdmin: signal(isAdmin), user: signal({ name: 'Ola' }), logout } },
      ],
    });
    const f = TestBed.createComponent(AdminLayoutComponent);
    f.detectChanges();
    return f.nativeElement as HTMLElement;
  }

  it('skip link focuses main', () => {
    const el = render(true);
    const main = el.querySelector('main#main') as HTMLElement;
    expect(main.getAttribute('tabindex')).toBe('-1');
    document.body.appendChild(el);
    (el.querySelector('.skip-link') as HTMLAnchorElement).click();
    expect(document.activeElement).toBe(main);
    el.remove();
  });

  it('admin sees 6 menu items, „Kopia zapasowa” last (after „Użytkownicy”)', () => {
    const links = [...render(true).querySelectorAll('nav a')];
    expect(links.length).toBe(6);
    expect(links[4].textContent).toContain('Użytkownicy');
    expect(links[5].textContent).toContain('Kopia zapasowa');
    expect(links[5].getAttribute('href')).toBe('/admin/kopia');
  });

  it('user sees only Wpisy', () => {
    const links = render(false).querySelectorAll('nav a');
    expect(links.length).toBe(1);
    expect(links[0].textContent).toContain('Wpisy');
  });

  const logoutButton = (el: HTMLElement) =>
    [...el.querySelectorAll('header button')].find((b) => b.textContent?.includes('Wyloguj')) as HTMLButtonElement;

  describe('logout', () => {
    @Component({ template: '<p>strona</p>' })
    class PageStub { confirmLeave = confirmLeave; }
    @Component({ template: '<p>logowanie</p>' })
    class LoginStub {}
    const confirmLeave = vi.fn(() => Promise.resolve(true));

    async function open() {
      logout.mockReset().mockResolvedValue(undefined);
      confirmLeave.mockReset().mockResolvedValue(true);
      TestBed.configureTestingModule({
        providers: [
          provideRouter([
            { path: 'admin/logowanie', component: LoginStub },
            { path: 'admin', component: AdminLayoutComponent, children: [{ path: 'wpisy', component: PageStub, canDeactivate: [unsavedChangesGuard] }] },
          ]),
          providePrimeNG(),
          { provide: AuthService, useValue: { isAdmin: signal(true), user: signal({ name: 'Ola' }), logout } },
        ],
      });
      const harness = await RouterTestingHarness.create('/admin/wpisy');
      const el = harness.routeNativeElement!;
      const click = async () => {
        logoutButton(el).click();
        await new Promise((r) => setTimeout(r));
        harness.detectChanges();
      };
      return { el, click, router: TestBed.inject(Router) };
    }

    it('asks about unsaved changes once, ends the session, then goes to the login page', async () => {
      const { click, router } = await open();
      await click();
      expect(logout).toHaveBeenCalledOnce();
      expect(confirmLeave).toHaveBeenCalledOnce();
      expect(router.url).toBe('/admin/logowanie');
    });

    it('stays logged in when the user chooses „Zostań” in the unsaved-changes dialog', async () => {
      const { click, router } = await open();
      confirmLeave.mockResolvedValue(false);
      await click();
      expect(logout).not.toHaveBeenCalled();
      expect(router.url).toBe('/admin/wpisy');
    });

    it('a failed logout stays in the panel, shows an error and can be tried again', async () => {
      const { el, click, router } = await open();
      logout.mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));
      await click();
      expect(router.url).toBe('/admin/wpisy');
      const toast = document.querySelector('p-toast')!;
      expect(toast.textContent).toContain('Nie udało się wylogować');
      expect(toast.textContent).toContain('Brak połączenia z serwerem');
      expect(logoutButton(el).disabled).toBe(false);
      await click();
      expect(logout).toHaveBeenCalledTimes(2);
      expect(router.url).toBe('/admin/logowanie');
    });
  });

  it('includes the accessibility toolbar, so settings carried over from the public site can be changed', () => {
    const el = render(true);
    const bar = el.querySelector('app-a11y-toolbar');
    expect(bar).not.toBeNull();
    expect(bar!.querySelector('[data-test=contrast]')).not.toBeNull();
  });
});
