import { DatePipe, DOCUMENT } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { afterNextRender, Component, ElementRef, inject, Injector, signal, viewChild } from '@angular/core';
import { Button } from 'primeng/button';
import { AdminApi } from '../core/api/admin-api';
import { apiErrorMessage } from '../core/api-error';
import { BackupRunResult, BackupStatus } from '../core/models';

const RUNNING_MESSAGE = 'Kopia jest już w trakcie – poczekaj kilka minut i odśwież stronę.';
const TIMEOUT_MESSAGE =
  'Nie udało się doczekać końca kopii (limit czasu serwera). Sprawdź za kilka minut e-mail i katalog kopii w FileZilli. '
  + 'Jeśli zdjęć jest dużo, użyj jednorazowego zadania cron z --force '
  + '(instrukcja: docs/deploy.md, rozdział „Kopie zapasowe” → „Jednorazowe zadanie cron z --force”).';
/** Odpowiedzi bramki/serwera, gdy przeglądarka nie doczekała się wyniku (kopia mogła się jednak skończyć). */
const GATEWAY_STATUSES = [0, 502, 503, 504];

/** Rozmiar w MB z jednym miejscem po przecinku: 5347737 → „5,1 MB”. */
export function formatMegabytes(bytes: number): string {
  return `${(bytes / 1048576).toFixed(1).replace('.', ',')} MB`;
}

function successMessage(r: BackupRunResult): string {
  const text = `Gotowe: ${r.archive.name}, ${formatMegabytes(r.archive.sizeBytes)}. Pobierz plik FileZillą.`;
  return r.mailSent ? text : `${text} E-mail z potwierdzeniem nie został wysłany.`;
}

function runErrorMessage(err: unknown): string {
  if (!(err instanceof HttpErrorResponse)) return apiErrorMessage(err);
  if (err.status === 409) return RUNNING_MESSAGE;
  const hasApiMessage = typeof (err.error as { error?: { message?: unknown } } | null)?.error?.message === 'string';
  // 500 bez naszego JSON-a = PHP przerwany przez limit czasu hostingu, a nie błąd zgłoszony przez API.
  if (GATEWAY_STATUSES.includes(err.status) || (err.status === 500 && !hasApiMessage)) return TIMEOUT_MESSAGE;
  return apiErrorMessage(err);
}

@Component({
  selector: 'app-backup-admin-page',
  imports: [DatePipe, Button],
  template: `
    <h1>Kopia zapasowa</h1>
    <p>
      Kopia obejmuje bazę danych i wszystkie przesłane pliki. Automatycznie robi się co 14 dni; przycisk poniżej robi ją od razu.
      Archiwum zostaje na serwerze – pobierz je FileZillą.
    </p>
    @if (loadError(); as msg) {
      <div role="alert" class="error">
        <p>{{ msg }}</p>
        <p-button data-test="retry" label="Spróbuj ponownie" (onClick)="load()" />
      </div>
    } @else if (status(); as s) {
      <section class="card" aria-labelledby="backup-status-heading">
        <h2 id="backup-status-heading" class="sr-only">Stan kopii</h2>
        <ul class="facts">
          <li>
            @if (s.lastBackupAt; as at) {
              Ostatnia kopia: <time [attr.datetime]="at">{{ at | date: 'd.MM.y HH:mm' }}</time>
            } @else {
              Jeszcze nie było kopii
            }
          </li>
          <li>
            @if (s.archive; as a) {
              Plik na serwerze: {{ a.name }} ({{ megabytes(a.sizeBytes) }})
            } @else {
              Plik na serwerze: brak (pobrany i usunięty albo jeszcze nie powstał)
            }
          </li>
          @if (s.nextDueAt; as next) {
            <li>Następna automatyczna kopia: od <time [attr.datetime]="next">{{ next | date: 'd.MM.y' }}</time></li>
          }
        </ul>
        <p-button #runButton data-test="run" label="Zrób kopię teraz" icon="pi pi-save" [loading]="running()" [disabled]="running()" (onClick)="run()" />
      </section>
    } @else {
      <p aria-live="polite">Ładowanie…</p>
    }

    <!-- Region obecny od początku, żeby czytnik ekranu ogłosił postęp i wynik. -->
    <div role="status">
      @if (running()) {
        <p class="progress">Trwa tworzenie kopii… nie zamykaj tej karty. Przy dużej liczbie zdjęć może to potrwać kilka minut.</p>
      } @else if (success(); as msg) {
        <p class="success">{{ msg }}</p>
      }
    </div>
    @if (runError(); as msg) {
      <p role="alert" class="run-error">{{ msg }}</p>
    }
  `,
  styles: `
    .card { margin: 1rem 0; padding: 1rem 1.25rem; border: 1px solid var(--app-primary-200); border-radius: .75rem; background: var(--app-bg); max-width: 48rem; }
    .facts { margin: 0 0 1rem; padding: 0; list-style: none; display: flex; flex-direction: column; gap: .5rem; overflow-wrap: anywhere; }
    .error { margin: 1rem 0; }
    .progress, .success, .run-error { max-width: 48rem; margin: .5rem 0; padding: .75rem 1rem; border-radius: .5rem; overflow-wrap: anywhere; }
    .progress { background: var(--app-primary-50); }
    .success { background: #ecfdf3; color: #14532d; border: 1px solid #86efac; }
    .run-error { background: #fef2f2; color: #7f1d1d; border: 1px solid #fca5a5; }
  `,
})
export class BackupAdminPage {
  private readonly api = inject(AdminApi);
  private readonly doc = inject(DOCUMENT);
  private readonly injector = inject(Injector);
  private readonly runButton = viewChild('runButton', { read: ElementRef<HTMLElement> });
  protected readonly status = signal<BackupStatus | null>(null);
  protected readonly loadError = signal<string | null>(null);
  protected readonly running = signal(false);
  protected readonly success = signal<string | null>(null);
  protected readonly runError = signal<string | null>(null);
  protected readonly megabytes = formatMegabytes;

  constructor() {
    this.load();
  }

  protected load(): void {
    this.loadError.set(null);
    this.api.backupStatus().subscribe({
      next: (s) => this.status.set(s),
      error: (e) => this.loadError.set(apiErrorMessage(e)),
    });
  }

  protected run(): void {
    if (this.running()) return;
    this.running.set(true);
    this.success.set(null);
    this.runError.set(null);
    this.api.runBackup().subscribe({
      next: (r) => {
        this.finishRun();
        this.success.set(successMessage(r));
        this.load();
      },
      error: (e) => {
        this.finishRun();
        this.runError.set(runErrorMessage(e));
        // Stan mógł się zmienić mimo błędu: przeglądarka nie doczekała się końca kopii, inna kopia właśnie się
        // skończyła albo nowe archiwum powstało, choć starszego nie dało się usunąć. load() nie czyści runError.
        this.load();
      },
    });
  }

  /**
   * Wyłączony na czas kopii przycisk traci fokus (ląduje na <body>) — po zakończeniu oddajemy go przyciskowi,
   * żeby użytkownik klawiatury nie zaczynał od początku strony. Nie zabieramy fokusu, jeśli przeszedł gdzie indziej.
   */
  private finishRun(): void {
    this.running.set(false);
    afterNextRender(() => {
      const active = this.doc.activeElement;
      if (active && active !== this.doc.body) return;
      this.runButton()?.nativeElement.querySelector('button')?.focus();
    }, { injector: this.injector });
  }
}
