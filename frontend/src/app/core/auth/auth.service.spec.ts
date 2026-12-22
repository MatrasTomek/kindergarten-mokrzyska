import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { AuthService } from './auth.service';

describe('AuthService', () => {
  let auth: AuthService;
  let ctrl: HttpTestingController;

  beforeEach(async () => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    auth = TestBed.inject(AuthService);
    ctrl = TestBed.inject(HttpTestingController);
    const p = auth.login('a@b.pl', 'x');
    ctrl.expectOne('/api/auth/login').flush({ accessToken: 't', user: { id: '1', email: 'a@b.pl', name: 'A', role: 'admin' } });
    await p;
  });

  it.each([204, 401])('logout answered with %i ends the session', async (status) => {
    const p = auth.logout();
    ctrl.expectOne('/api/auth/logout').flush(null, { status, statusText: 'x' });
    await p;
    expect(auth.user()).toBeNull();
    expect(auth.accessToken()).toBeNull();
  });

  it('logout failing with 5xx keeps the session and reports the error', async () => {
    const p = auth.logout();
    ctrl.expectOne('/api/auth/logout').flush(null, { status: 503, statusText: 'x' });
    await expect(p).rejects.toMatchObject({ status: 503 });
    expect(auth.user()).not.toBeNull();
    expect(auth.accessToken()).toBe('t');
  });

  it('logout failing with a network error keeps the session and reports the error', async () => {
    const p = auth.logout();
    ctrl.expectOne('/api/auth/logout').error(new ProgressEvent('error'));
    await expect(p).rejects.toMatchObject({ status: 0 });
    expect(auth.user()).not.toBeNull();
  });

  it('ensureSession: 401 means no session, other failures are passed on', async () => {
    auth.clear();
    const none = auth.ensureSession();
    ctrl.expectOne('/api/auth/refresh').flush(null, { status: 401, statusText: 'x' });
    expect(await none).toBe(false);
    const down = auth.ensureSession();
    ctrl.expectOne('/api/auth/refresh').flush(null, { status: 503, statusText: 'x' });
    await expect(down).rejects.toMatchObject({ status: 503 });
  });
});
