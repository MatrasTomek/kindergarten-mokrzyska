import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Location } from '@angular/common';
import { provideRouter, Router } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { providePrimeNG } from 'primeng/config';
import { authGuard } from '../core/auth/guards';
import { LoginPage } from './login.page';

describe('LoginPage', () => {
  it('shows a server failure passed by authGuard and keeps the requested address for a reload', async () => {
    TestBed.configureTestingModule({
      providers: [
        provideRouter([
          { path: 'admin/logowanie', component: LoginPage },
          { path: 'admin/wpisy', component: LoginPage, canActivate: [authGuard] },
        ]),
        provideHttpClient(), provideHttpClientTesting(), providePrimeNG(),
      ],
    });
    const harness = await RouterTestingHarness.create();
    const done = TestBed.inject(Router).navigateByUrl('/admin/wpisy');
    await new Promise((r) => setTimeout(r));
    TestBed.inject(HttpTestingController).expectOne('/api/auth/refresh').flush(null, { status: 503, statusText: 'x' });
    await done;
    harness.detectChanges();
    expect(TestBed.inject(Router).url).toBe('/admin/logowanie');
    expect(harness.routeNativeElement!.querySelector('[role=alert]')!.textContent).toContain('Wystąpił błąd. Spróbuj ponownie.');
    expect(TestBed.inject(Location).path()).not.toContain('logowanie');
  });
});
