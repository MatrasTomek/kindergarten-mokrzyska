import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { providePrimeNG } from 'primeng/config';
import { BackupAdminPage } from './backup-admin.page';

const URL = '/api/admin/backup';
const EMPTY = { lastBackupAt: null, archive: null, nextDueAt: null };
// 5 347 737 B = 5,1 MB (5 347 737 / 1 048 576 ≈ 5,0999)
const FILLED = {
  lastBackupAt: '2026-12-07T03:15:00+01:00',
  archive: { name: 'backup-2026-12-07.tar', sizeBytes: 5347737 },
  nextDueAt: '2026-12-20T15:15:00+01:00',
};
const TIMEOUT_MSG =
  'Nie udało się doczekać końca kopii (limit czasu serwera). Sprawdź za kilka minut e-mail i katalog kopii w FileZilli. '
  + 'Jeśli zdjęć jest dużo, użyj jednorazowego zadania cron z --force '
  + '(instrukcja: docs/deploy.md, rozdział „Kopie zapasowe” → „Jednorazowe zadanie cron z --force”).';

const pad = (n: number) => String(n).padStart(2, '0');
/** Oczekiwany tekst liczony niezależnie od DatePipe, w strefie czasowej przeglądarki (jak na stronie). */
const dateTime = (iso: string) => {
  const d = new Date(iso);
  return `${d.getDate()}.${pad(d.getMonth() + 1)}.${d.getFullYear()} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
};
const dateOnly = (iso: string) => {
  const d = new Date(iso);
  return `${d.getDate()}.${pad(d.getMonth() + 1)}.${d.getFullYear()}`;
};

function setup(status: unknown = FILLED) {
  TestBed.configureTestingModule({
    imports: [BackupAdminPage],
    providers: [provideHttpClient(), provideHttpClientTesting(), providePrimeNG()],
  });
  const f = TestBed.createComponent(BackupAdminPage);
  f.detectChanges();
  const http = TestBed.inject(HttpTestingController);
  if (status) http.expectOne((r) => r.method === 'GET' && r.url === URL).flush(status);
  f.detectChanges();
  const el = f.nativeElement as HTMLElement;
  const runButton = () => el.querySelector('[data-test=run] button') as HTMLButtonElement;
  const text = () => (el.textContent ?? '').replace(/\s+/g, ' ');
  const run = () => {
    runButton().click();
    f.detectChanges();
    return http.expectOne((r) => r.method === 'POST' && r.url === URL);
  };
  /** Odświeżenie stanu (GET), które strona robi po każdym zakończeniu kopii — także po błędzie. */
  const refresh = (s: object = FILLED) => {
    http.expectOne((r) => r.method === 'GET' && r.url === URL).flush(s);
    f.detectChanges();
  };
  return { f, http, el, runButton, text, run, refresh };
}

describe('BackupAdminPage', () => {
  afterEach(() => TestBed.inject(HttpTestingController).verify());

  it('shows status when there has never been a backup', () => {
    const { text, runButton } = setup(EMPTY);
    expect(text()).toContain('Jeszcze nie było kopii');
    expect(text()).toContain('Plik na serwerze: brak (pobrany i usunięty albo jeszcze nie powstał)');
    expect(text()).not.toContain('Następna automatyczna kopia');
    expect(runButton().textContent).toContain('Zrób kopię teraz');
    expect(runButton().disabled).toBe(false);
  });

  it('shows last backup date and time, archive with size in MB and next due date', () => {
    const { text } = setup(FILLED);
    expect(text()).toContain(`Ostatnia kopia: ${dateTime(FILLED.lastBackupAt)}`);
    expect(text()).toContain('Plik na serwerze: backup-2026-12-07.tar (5,1 MB)');
    expect(text()).toContain(`Następna automatyczna kopia: od ${dateOnly(FILLED.nextDueAt)}`);
    expect(text()).not.toContain('Jeszcze nie było kopii');
  });

  it('says the file is gone when the last backup exists but the archive was downloaded and deleted', () => {
    const { text } = setup({ ...FILLED, archive: null });
    expect(text()).toContain(`Ostatnia kopia: ${dateTime(FILLED.lastBackupAt)}`);
    expect(text()).toContain('Plik na serwerze: brak (pobrany i usunięty albo jeszcze nie powstał)');
  });

  it('shows a status load error with retry', () => {
    const { f, http, el, text } = setup(null);
    http.expectOne(URL).flush({ error: { code: 'X', message: 'Błąd serwera' } }, { status: 500, statusText: 'x' });
    f.detectChanges();
    expect(el.querySelector('[role=alert]')?.textContent).toContain('Błąd serwera');
    (el.querySelector('[data-test=retry] button') as HTMLButtonElement).click();
    http.expectOne(URL).flush(EMPTY);
    f.detectChanges();
    expect(el.querySelector('[role=alert]')).toBeNull();
    expect(text()).toContain('Jeszcze nie było kopii');
  });

  it('disables the button and shows progress while the backup runs, ignores double clicks', () => {
    const { f, http, run, runButton, text } = setup();
    const req = run();
    expect(req.request.body).toEqual({});
    expect(runButton().disabled).toBe(true);
    expect(runButton().querySelector('.p-button-loading-icon, [data-pc-section=loadingicon]')).not.toBeNull();
    expect(text()).toContain('Trwa tworzenie kopii… nie zamykaj tej karty. Przy dużej liczbie zdjęć może to potrwać kilka minut.');
    runButton().click();
    f.detectChanges();
    http.expectNone((r) => r.method === 'POST');
    req.flush({ status: 'done', archive: FILLED.archive, files: 12, mailSent: true });
    http.expectOne((r) => r.method === 'GET').flush(FILLED);
  });

  it('on success shows archive name and size, then refreshes the status', () => {
    const { f, http, el, run, runButton, text } = setup(EMPTY);
    run().flush({ status: 'done', archive: { name: 'backup-2026-12-21.tar', sizeBytes: 104857600 }, files: 3, mailSent: true });
    http.expectOne((r) => r.method === 'GET' && r.url === URL).flush({
      lastBackupAt: '2026-12-21T10:15:00+01:00',
      archive: { name: 'backup-2026-12-21.tar', sizeBytes: 104857600 },
      nextDueAt: '2027-01-03T22:15:00+01:00',
    });
    f.detectChanges();
    expect(el.querySelector('[role=status]')?.textContent).toContain('Gotowe: backup-2026-12-21.tar, 100,0 MB. Pobierz plik FileZillą.');
    expect(text()).not.toContain('E-mail z potwierdzeniem nie został wysłany.');
    expect(text()).not.toContain('Trwa tworzenie kopii');
    expect(text()).toContain(`Ostatnia kopia: ${dateTime('2026-12-21T10:15:00+01:00')}`);
    expect(runButton().disabled).toBe(false);
  });

  it('on success without e-mail says the confirmation was not sent', () => {
    const { f, http, text, run } = setup();
    run().flush({ status: 'done', archive: FILLED.archive, files: 3, mailSent: false });
    http.expectOne((r) => r.method === 'GET').flush(FILLED);
    f.detectChanges();
    expect(text()).toContain('Gotowe: backup-2026-12-07.tar, 5,1 MB. Pobierz plik FileZillą. E-mail z potwierdzeniem nie został wysłany.');
  });

  it('409: says a backup is already running, re-enables the button and refreshes the status keeping the message', () => {
    const { f, el, run, runButton, refresh, text } = setup(EMPTY);
    run().flush({ error: { code: 'BACKUP_RUNNING', message: 'Inna kopia jest w trakcie.' } }, { status: 409, statusText: 'Conflict' });
    f.detectChanges();
    expect(el.querySelector('[role=alert]')?.textContent).toContain('Kopia jest już w trakcie – poczekaj kilka minut i odśwież stronę.');
    expect(runButton().disabled).toBe(false);
    refresh(FILLED);
    expect(text()).toContain(`Ostatnia kopia: ${dateTime(FILLED.lastBackupAt)}`);
    expect(el.querySelector('[role=alert]')?.textContent).toContain('Kopia jest już w trakcie – poczekaj kilka minut i odśwież stronę.');
  });

  it('500 BACKUP_FAILED: shows the server message and refreshes the status (a new archive may exist anyway)', () => {
    const { f, el, run, runButton, refresh, text } = setup();
    run().flush({ error: { code: 'BACKUP_FAILED', message: 'Nie udało się usunąć starszego archiwum.' } }, { status: 500, statusText: 'x' });
    f.detectChanges();
    expect(el.querySelector('[role=alert]')?.textContent).toContain('Nie udało się usunąć starszego archiwum.');
    expect(runButton().disabled).toBe(false);
    refresh({ ...FILLED, archive: { name: 'backup-2026-12-21.tar', sizeBytes: 1048576 } });
    expect(text()).toContain('Plik na serwerze: backup-2026-12-21.tar (1,0 MB)');
    expect(el.querySelector('[role=alert]')?.textContent).toContain('Nie udało się usunąć starszego archiwum.');
  });

  it.each([
    ['network error / browser gave up', () => ({ error: new ProgressEvent('error'), opts: { status: 0, statusText: '' } })],
    ['502 from proxy', () => ({ error: '<html>Bad Gateway</html>', opts: { status: 502, statusText: 'Bad Gateway' } })],
    ['503', () => ({ error: '', opts: { status: 503, statusText: 'Service Unavailable' } })],
    ['504 gateway timeout', () => ({ error: '<html>Gateway Timeout</html>', opts: { status: 504, statusText: 'Gateway Timeout' } })],
    // PHP zabity przez max_execution_time hostingu: 500 bez naszego JSON-a z błędem
    ['500 without the API error body (PHP killed by the time limit)', () => ({ error: '<html>Internal Server Error</html>', opts: { status: 500, statusText: 'x' } })],
  ])('%s: tells the owner to check e-mail/FileZilla, mentions cron --force and refreshes the status', (_, make) => {
    const { f, el, run, runButton, refresh, text } = setup(EMPTY);
    const req = run();
    const { error, opts } = make();
    if (error instanceof ProgressEvent) req.error(error, opts);
    else req.flush(error, opts);
    f.detectChanges();
    const alertText = () => (el.querySelector('[role=alert]')?.textContent ?? '').replace(/\s+/g, ' ');
    expect(alertText()).toContain(TIMEOUT_MSG);
    expect(runButton().disabled).toBe(false);
    // Przeglądarka się nie doczekała, ale kopia mogła się skończyć — odświeżony stan to pokaże.
    refresh(FILLED);
    expect(text()).toContain(`Ostatnia kopia: ${dateTime(FILLED.lastBackupAt)}`);
    expect(alertText()).toContain(TIMEOUT_MSG);
  });

  it('other errors (e.g. 403) use the standard API error message', () => {
    const { f, el, run, refresh } = setup();
    run().flush({ error: { code: 'FORBIDDEN', message: 'Brak uprawnień.' } }, { status: 403, statusText: 'Forbidden' });
    f.detectChanges();
    expect(el.querySelector('[role=alert]')?.textContent).toContain('Brak uprawnień.');
    refresh();
  });

  it('a new run clears the previous result message', () => {
    const { f, http, el, run, refresh } = setup();
    run().flush({ error: { code: 'BACKUP_RUNNING', message: 'x' } }, { status: 409, statusText: 'Conflict' });
    f.detectChanges();
    refresh();
    const req = run();
    expect(el.querySelector('[role=alert]')).toBeNull();
    req.flush({ status: 'done', archive: FILLED.archive, files: 1, mailSent: true });
    http.expectOne((r) => r.method === 'GET').flush(FILLED);
  });

  it('the status live region is in the accessibility tree before the first run (not display:none)', () => {
    const { f, el } = setup();
    document.body.appendChild(el);
    const region = el.querySelector('[role=status]') as HTMLElement;
    expect(region).not.toBeNull();
    expect(getComputedStyle(region).display).not.toBe('none');
    f.destroy();
    el.remove();
  });

  it.each([
    ['success', (req: ReturnType<ReturnType<typeof setup>['run']>, http: HttpTestingController) => {
      req.flush({ status: 'done', archive: FILLED.archive, files: 1, mailSent: true });
      http.expectOne((r) => r.method === 'GET').flush(FILLED);
    }],
    ['error', (req: ReturnType<ReturnType<typeof setup>['run']>, http: HttpTestingController) => {
      req.flush({ error: { code: 'BACKUP_RUNNING', message: 'x' } }, { status: 409, statusText: 'Conflict' });
      http.expectOne((r) => r.method === 'GET').flush(FILLED);
    }],
  ])('after %s focus returns to the button (keyboard users keep their place)', async (_, finish) => {
    const { f, http, el, run, runButton } = setup();
    document.body.appendChild(el);
    const req = run();
    // W przeglądarce wyłączony przycisk traci fokus i ląduje on na <body> (jsdom tego nie robi, więc stan startowy jest taki sam).
    expect(document.activeElement).toBe(document.body);
    finish(req, http);
    f.detectChanges();
    await f.whenStable();
    expect(runButton().disabled).toBe(false);
    expect(document.activeElement).toBe(runButton());
    el.remove();
  });

  it('does not steal focus when the user moved elsewhere during the run', async () => {
    const { f, el, run, refresh } = setup();
    document.body.appendChild(el);
    const other = document.body.appendChild(document.createElement('input'));
    const req = run();
    other.focus();
    req.flush({ error: { code: 'BACKUP_RUNNING', message: 'x' } }, { status: 409, statusText: 'Conflict' });
    f.detectChanges();
    refresh();
    await f.whenStable();
    expect(document.activeElement).toBe(other);
    other.remove();
    el.remove();
  });
});
