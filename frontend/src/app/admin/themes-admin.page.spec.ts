import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ConfirmationService, MessageService } from 'primeng/api';
import { providePrimeNG } from 'primeng/config';
import { Dialog } from 'primeng/dialog';
import { decorTheme } from '../theme/decor-catalog';
import { DEFAULT_THEMES } from '../theme/default-themes';
import { ThemeService } from '../theme/theme.service';
import { ThemesAdminPage } from './themes-admin.page';

const special = { id: 't9', key: 'special-mikolajki', name: 'Mikołajki', type: 'special', seasonStart: null, palette: DEFAULT_THEMES[3].palette };
const all = () => [...DEFAULT_THEMES.map((t, i) => ({ ...t, id: `s${i}` })), special];

type Page = {
  settings: { themeMode: string; manualThemeId: string | null };
  saveSettings: () => void;
  openNew: () => void;
  openEdit: (t: unknown) => void;
  draftName: string;
  draftStart: string;
  setColor: (k: string, v: string) => void;
  saveTheme: () => void;
  preview: () => void;
  remove: (t: unknown) => void;
  load: () => void;
  startError: () => string | null;
  decorKey: { (): string | null; set: (k: string | null) => void };
  saveDecor: () => void;
};

function setup(themeService?: object) {
  TestBed.configureTestingModule({
    imports: [ThemesAdminPage],
    providers: [
      provideHttpClient(), provideHttpClientTesting(), providePrimeNG(), MessageService, ConfirmationService,
      ...(themeService ? [{ provide: ThemeService, useValue: themeService }] : []),
    ],
  });
  const f = TestBed.createComponent(ThemesAdminPage);
  f.detectChanges();
  const http = TestBed.inject(HttpTestingController);
  return { f, http, page: f.componentInstance as unknown as Page };
}

function flushInitial(http: HttpTestingController) {
  http.expectOne('/api/admin/themes').flush(all());
  http.expectOne('/api/admin/settings').flush({ themeMode: 'auto', manualThemeId: null });
  http.expectOne('/api/admin/decor').flush({ decorKey: null });
}

describe('ThemesAdminPage', () => {
  it('saves manual theme selection', () => {
    const { http, page } = setup();
    flushInitial(http);
    page.settings = { themeMode: 'manual', manualThemeId: 't9' };
    page.saveSettings();
    const req = http.expectOne((r) => r.method === 'PUT' && r.url === '/api/admin/settings');
    expect(req.request.body).toEqual({ themeMode: 'manual', manualThemeId: 't9' });
  });

  it('shows alert with retry when themes fail to load', () => {
    const { f, http, page } = setup();
    http.expectOne('/api/admin/themes').flush({ error: { message: 'Błąd serwera' } }, { status: 500, statusText: 'x' });
    f.detectChanges();
    expect(f.nativeElement.querySelector('[role=alert]')).toBeTruthy();
    f.nativeElement.querySelector('[data-test=retry] button').click();
    http.expectOne('/api/admin/themes').flush(all());
    const live = http.match('/api/admin/settings').filter((r) => !r.cancelled);
    expect(live.length).toBe(1);
    live[0].flush({ themeMode: 'auto', manualThemeId: null });
    http.match('/api/admin/decor').filter((r) => !r.cancelled).forEach((r) => r.flush({ decorKey: null }));
    f.detectChanges();
    expect(f.nativeElement.querySelector('[role=alert]')).toBeNull();
    expect(f.nativeElement.textContent).toContain('Mikołajki');
  });

  it('offers delete only for special themes; h1 is focusable', () => {
    const { f, http } = setup();
    flushInitial(http);
    f.detectChanges();
    const labels = Array.from(f.nativeElement.querySelectorAll('button')).map((b) => (b as HTMLElement).getAttribute('aria-label'));
    expect(labels).toContain('Usuń Mikołajki');
    expect(labels).not.toContain('Usuń Wiosna');
    expect(f.nativeElement.querySelector('h1').getAttribute('tabindex')).toBe('-1');
  });

  it('creates a special theme with chosen colours', () => {
    const { http, page } = setup();
    flushInitial(http);
    page.openNew();
    page.draftName = '  Dzień Babci ';
    page.setColor('700', '#112233');
    page.saveTheme();
    page.saveTheme(); // guard: no second request
    const req = http.expectOne((r) => r.method === 'POST' && r.url === '/api/admin/themes');
    expect(req.request.body.name).toBe('Dzień Babci');
    expect(req.request.body.palette['700']).toBe('#112233');
    expect(req.request.body.seasonStart).toBeUndefined();
  });

  it('rejects impossible season start dates before sending', () => {
    const { http, page } = setup();
    flushInitial(http);
    page.openEdit({ ...all()[0] });
    for (const bad of ['02-30', '13-01', '3-21', '']) {
      page.draftStart = bad;
      expect(page.startError()).toBeTruthy();
      page.saveTheme();
    }
    http.expectNone((r) => r.method === 'PUT');
    page.draftStart = '03-21';
    expect(page.startError()).toBeNull();
    page.saveTheme();
    const req = http.expectOne((r) => r.method === 'PUT' && r.url === '/api/admin/themes/s0');
    expect(req.request.body.seasonStart).toBe('03-21');
  });

  it('shows contrast warnings for a light button colour', () => {
    const { f, http, page } = setup();
    flushInitial(http);
    page.openNew();
    page.setColor('700', '#facc15');
    f.detectChanges();
    expect(document.body.textContent).toContain('Przyciski');
  });

  it('previews and restores the active theme on leaving the page', () => {
    const ts = { apply: vi.fn(), load: vi.fn().mockResolvedValue(undefined) };
    const { f, http, page } = setup(ts);
    flushInitial(http);
    page.openNew();
    page.preview();
    expect(ts.apply).toHaveBeenCalledTimes(1);
    f.destroy();
    expect(ts.load).toHaveBeenCalledTimes(1);
  });

  it('does not reload theme on leave when no preview was used', () => {
    const ts = { apply: vi.fn(), load: vi.fn().mockResolvedValue(undefined) };
    const { f, http } = setup(ts);
    flushInitial(http);
    f.destroy();
    expect(ts.load).not.toHaveBeenCalled();
  });

  it('after deleting a theme reloads list, settings and applied theme', () => {
    const ts = { apply: vi.fn(), load: vi.fn().mockResolvedValue(undefined) };
    const { http, page } = setup(ts);
    flushInitial(http);
    const confirm = TestBed.inject(ConfirmationService);
    let accept: () => void = () => undefined;
    confirm.requireConfirmation$.subscribe((c) => (accept = c!.accept! as () => void));
    page.remove(special);
    accept();
    http.expectOne((r) => r.method === 'DELETE' && r.url === '/api/admin/themes/t9').flush(null);
    http.expectOne('/api/admin/themes').flush(all().slice(0, 4));
    http.expectOne('/api/admin/settings').flush({ themeMode: 'auto', manualThemeId: null });
    http.expectOne('/api/admin/decor').flush({ decorKey: null });
    expect(ts.load).toHaveBeenCalled();
  });

  it('invalid hex: field error, save blocked, valid value clears it', () => {
    const { f, http, page } = setup();
    flushInitial(http);
    page.openEdit(special);
    f.detectChanges();
    const save = () => [...document.querySelectorAll('form[data-test=theme-form] button')].find((b) => b.textContent?.includes('Zapisz')) as HTMLButtonElement;
    const hex = () => document.querySelector('form[data-test=theme-form] input[aria-label="Odcień 700 – kod #rrggbb"]') as HTMLInputElement;
    page.setColor('700', '#12');
    f.detectChanges();
    expect(hex().getAttribute('aria-invalid')).toBe('true');
    expect(document.getElementById(hex().getAttribute('aria-describedby')!)!.textContent).toContain('#rrggbb');
    expect(save().disabled).toBe(true);
    page.saveTheme();
    http.expectNone((r) => r.method === 'PUT');
    page.setColor('700', '#112233');
    f.detectChanges();
    expect(hex().getAttribute('aria-invalid')).toBeNull();
    expect(save().disabled).toBe(false);
    page.saveTheme();
    expect(http.expectOne((r) => r.method === 'PUT').request.body.palette['700']).toBe('#112233');
  });

  it('an invalid hex from a previous dialog does not leak into the next one', () => {
    const { f, http, page } = setup();
    flushInitial(http);
    page.openEdit(special);
    page.setColor('700', 'zle');
    page.openNew();
    f.detectChanges();
    expect(document.querySelector('form[data-test=theme-form] [aria-invalid=true]')).toBeNull();
  });

  it('always reloads the active theme after saving, also without a preview', () => {
    const ts = { apply: vi.fn(), load: vi.fn().mockResolvedValue(undefined) };
    const { http, page } = setup(ts);
    flushInitial(http);
    page.openEdit(special);
    page.saveTheme();
    http.expectOne((r) => r.method === 'PUT').flush(special);
    expect(ts.load).toHaveBeenCalledTimes(1);
  });

  describe('holiday decor', () => {
    const puts = (http: HttpTestingController, url: string) => http.match((r) => r.method === 'PUT' && r.url === url);

    it('saves decor without touching palette settings', () => {
      const { http, page } = setup();
      flushInitial(http);
      page.decorKey.set('easter');
      page.saveDecor();
      const [req] = puts(http, '/api/admin/decor');
      expect(req.request.body).toEqual({ decorKey: 'easter' });
      expect(puts(http, '/api/admin/settings').length).toBe(0);
    });

    it('saving palette settings does not send decor', () => {
      const { http, page } = setup();
      flushInitial(http);
      page.saveSettings();
      expect(puts(http, '/api/admin/settings').length).toBe(1);
      expect(puts(http, '/api/admin/decor').length).toBe(0);
    });

    it('shows "Brak" in the select when no holiday theme is active', () => {
      const { f, http } = setup();
      flushInitial(http);
      f.detectChanges();
      const boxes = Array.from(f.nativeElement.querySelectorAll('fieldset')) as HTMLElement[];
      const select = boxes.find((fs) => fs.textContent!.includes('Motyw świąteczny'))!.querySelector('p-select')!;
      expect(select.textContent!.trim()).toContain('Brak');
    });

    it('allows clearing to Brak', () => {
      const { http, page } = setup();
      http.expectOne('/api/admin/themes').flush(all());
      http.expectOne('/api/admin/settings').flush({ themeMode: 'auto', manualThemeId: null });
      http.expectOne('/api/admin/decor').flush({ decorKey: 'easter' });
      expect(page.decorKey()).toBe('easter');
      page.decorKey.set(null);
      page.saveDecor();
      expect(puts(http, '/api/admin/decor')[0].request.body).toEqual({ decorKey: null });
    });

    it('shows thumbnails of the selected set only', () => {
      const { f, http, page } = setup();
      flushInitial(http);
      f.detectChanges();
      expect(f.nativeElement.querySelector('.decor-preview')).toBeNull();
      page.decorKey.set('easter');
      f.detectChanges();
      const srcs = Array.from(f.nativeElement.querySelectorAll('.decor-preview img')).map((i) => (i as HTMLImageElement).getAttribute('src'));
      expect(srcs).toEqual(decorTheme('easter')!.images);
    });

    it('reloads the public theme after saving and reports success', () => {
      const ts = { apply: vi.fn(), load: vi.fn().mockResolvedValue(undefined) };
      const { http, page } = setup(ts);
      flushInitial(http);
      const add = vi.spyOn(TestBed.inject(MessageService), 'add');
      page.decorKey.set('christmas');
      page.saveDecor();
      puts(http, '/api/admin/decor')[0].flush({ decorKey: 'christmas' });
      expect(add).toHaveBeenCalledWith(expect.objectContaining({ severity: 'success', summary: 'Zapisano motyw świąteczny' }));
      expect(ts.load).toHaveBeenCalled();
    });

    it('shows error toast on save failure', () => {
      const { http, page } = setup();
      flushInitial(http);
      const add = vi.spyOn(TestBed.inject(MessageService), 'add');
      page.decorKey.set('easter');
      page.saveDecor();
      puts(http, '/api/admin/decor')[0].flush({ error: { message: 'Wybierz istniejący motyw świąteczny.' } }, { status: 400, statusText: 'x' });
      expect(add).toHaveBeenCalledWith(expect.objectContaining({ severity: 'error' }));
    });
  });

  function loaded() {
    const ctx = setup();
    flushInitial(ctx.http);
    return ctx;
  }

  describe('closing the dialog (X, Esc, Anuluj)', () => {
    const dialogOf = (f: ReturnType<typeof setup>['f']) => f.debugElement.query(By.directive(Dialog)).componentInstance as Dialog;
    /** X i Esc w PrimeNG: close() najpierw samo chowa okno, potem emituje visibleChange. */
    function pressX(f: ReturnType<typeof setup>['f']) {
      dialogOf(f).close(new Event('click'));
      f.detectChanges();
    }

    it('clean form closes at once, without a question', () => {
      const { f, page } = loaded();
      const confirm = vi.spyOn(TestBed.inject(ConfirmationService), 'confirm');
      page.openEdit(special);
      f.detectChanges();
      pressX(f);
      expect(confirm).not.toHaveBeenCalled();
      expect(dialogOf(f).visible).toBe(false);
    });

    it('leaving the page (Back, reload) asks only when the open dialog has unsaved edits', async () => {
      const { page } = loaded();
      const leave = () => (page as unknown as { confirmLeave: () => Promise<boolean> }).confirmLeave();
      const reloadBlocked = () => !window.dispatchEvent(new Event('beforeunload', { cancelable: true }));
      const service = TestBed.inject(ConfirmationService);
      const confirm = vi.spyOn(service, 'confirm').mockImplementation((c) => { c.reject?.(); return service; });
      page.openEdit(special);
      expect(await leave()).toBe(true);
      expect(reloadBlocked()).toBe(false);
      page.draftName = 'Inna nazwa';
      expect(await leave()).toBe(false);
      expect(confirm).toHaveBeenCalledOnce();
      expect(reloadBlocked()).toBe(true);
    });

    describe('unsaved choice on the page itself', () => {
      type WithLeave = { confirmLeave: () => Promise<boolean>; dialog: () => boolean };
      const leave = (page: Page) => (page as unknown as WithLeave).confirmLeave();
      const rejecting = () => {
        const service = TestBed.inject(ConfirmationService);
        return vi.spyOn(service, 'confirm').mockImplementation((c) => { c.reject?.(); return service; });
      };
      const put = (http: HttpTestingController, url: string) => http.expectOne((r) => r.method === 'PUT' && r.url === url);

      it('asks before leaving after changing the active theme, until it is saved', async () => {
        const { http, page } = loaded();
        rejecting();
        expect(await leave(page)).toBe(true);
        page.settings.themeMode = 'manual';
        page.settings.manualThemeId = 't9';
        expect(await leave(page)).toBe(false);
        page.saveSettings();
        put(http, '/api/admin/settings').flush({ themeMode: 'manual', manualThemeId: 't9' });
        expect(await leave(page)).toBe(true);
      });

      it('asks before leaving after changing the decorations, until they are saved', async () => {
        const { http, page } = loaded();
        rejecting();
        page.decorKey.set('easter');
        expect(await leave(page)).toBe(false);
        page.saveDecor();
        put(http, '/api/admin/decor').flush({ decorKey: 'easter' });
        expect(await leave(page)).toBe(true);
      });

      it('a theme picked but switched back to automatic is not a change', async () => {
        const { page } = loaded();
        page.settings.manualThemeId = 't9';
        expect(await leave(page)).toBe(true);
      });

      it('a choice changed while the previous one is being saved stays and is still unsaved', async () => {
        const { http, page } = loaded();
        rejecting();
        page.settings = { themeMode: 'manual', manualThemeId: 't9' };
        page.saveSettings();
        page.settings = { themeMode: 'manual', manualThemeId: 's1' };
        put(http, '/api/admin/settings').flush({ themeMode: 'manual', manualThemeId: 't9' });
        expect(page.settings.manualThemeId).toBe('s1');
        page.decorKey.set('easter');
        page.saveDecor();
        page.decorKey.set('christmas');
        put(http, '/api/admin/decor').flush({ decorKey: 'easter' });
        expect(page.decorKey()).toBe('christmas');
        expect(await leave(page)).toBe(false);
      });

      it('saving a theme in the dialog keeps the choice and does not ask about it when closing the dialog', async () => {
        const { f, http, page } = loaded();
        const confirm = rejecting();
        page.settings = { themeMode: 'manual', manualThemeId: 't9' };
        page.decorKey.set('easter');
        page.openEdit(special);
        f.detectChanges();
        pressX(f);
        expect(confirm).not.toHaveBeenCalled();
        page.openEdit(special);
        page.saveTheme();
        put(http, '/api/admin/themes/t9').flush(special);
        flushInitial(http);
        expect(page.settings).toEqual({ themeMode: 'manual', manualThemeId: 't9' });
        expect(page.decorKey()).toBe('easter');
        expect(await leave(page)).toBe(false);
      });

      it('a list requested before the choice was saved does not bring the old choice back', () => {
        const { http, page } = loaded();
        page.load();
        const old = ['themes', 'settings', 'decor'].map((p) => http.expectOne(`/api/admin/${p}`));
        page.settings = { themeMode: 'manual', manualThemeId: 't9' };
        page.saveSettings();
        put(http, '/api/admin/settings').flush({ themeMode: 'manual', manualThemeId: 't9' });
        old[0].flush(all());
        old[1].flush({ themeMode: 'auto', manualThemeId: null });
        old[2].flush({ decorKey: null });
        expect(page.settings).toEqual({ themeMode: 'manual', manualThemeId: 't9' });
        http.expectOne('/api/admin/themes').flush(all());
        http.expectOne('/api/admin/settings').flush({ themeMode: 'manual', manualThemeId: 't9' });
        http.expectOne('/api/admin/decor').flush({ decorKey: null });
        expect(page.settings).toEqual({ themeMode: 'manual', manualThemeId: 't9' });
      });

      it('an unsaved choice of a theme that was then deleted is dropped', async () => {
        const { http, page } = loaded();
        page.settings = { themeMode: 'manual', manualThemeId: 't9' };
        page.load();
        http.expectOne('/api/admin/themes').flush(all().filter((t) => t.id !== 't9'));
        http.expectOne('/api/admin/settings').flush({ themeMode: 'auto', manualThemeId: null });
        http.expectOne('/api/admin/decor').flush({ decorKey: null });
        expect(page.settings).toEqual({ themeMode: 'auto', manualThemeId: null });
        expect(await leave(page)).toBe(true);
      });
    });

    it('unsaved edits: asks, stays open until „Zamknij” is chosen', () => {
      const { f, page } = loaded();
      const confirm = vi.spyOn(TestBed.inject(ConfirmationService), 'confirm');
      page.openEdit(special);
      page.draftName = 'Inna nazwa';
      f.detectChanges();
      pressX(f);
      expect(confirm).toHaveBeenCalledOnce();
      expect(confirm.mock.calls[0][0].message).toContain('Masz niezapisane zmiany');
      expect(dialogOf(f).visible).toBe(true);
      confirm.mock.calls[0][0].accept!();
      f.detectChanges();
      expect(dialogOf(f).visible).toBe(false);
    });

    it('cannot be closed or replaced by another one while saving; the response closes its own dialog', () => {
      const { f, http, page } = loaded();
      const confirm = vi.spyOn(TestBed.inject(ConfirmationService), 'confirm');
      page.openEdit(special);
      page.draftName = 'Inna nazwa';
      f.detectChanges();
      page.saveTheme();
      pressX(f);
      expect(dialogOf(f).visible).toBe(true);
      expect(confirm).not.toHaveBeenCalled();
      page.openEdit({ ...special, id: 't8' });
      const req = http.expectOne((r) => r.method === 'PUT');
      expect(req.request.url).toBe('/api/admin/themes/t9');
      expect((page as unknown as { editing: { id: string } }).editing.id).toBe(special.id);
      req.flush(special);
      f.detectChanges();
      expect(dialogOf(f).visible).toBe(false);
    });
  });
});
