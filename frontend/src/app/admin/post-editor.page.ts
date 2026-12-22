import { HttpErrorResponse } from '@angular/common/http';
import { Component, computed, DestroyRef, effect, inject, input, signal } from '@angular/core';
import { AbstractControl, FormControl, FormGroup, ReactiveFormsModule, ValidationErrors, Validators } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import { ConfirmationService, MessageService } from 'primeng/api';
import { Button } from 'primeng/button';
import { Checkbox } from 'primeng/checkbox';
import { InputText } from 'primeng/inputtext';
import { MultiSelect } from 'primeng/multiselect';
import { RadioButton } from 'primeng/radiobutton';
import { Textarea } from 'primeng/textarea';
import { AdminApi } from '../core/api/admin-api';
import { PublicApi } from '../core/api/public-api';
import { apiErrorMessage } from '../core/api-error';
import { AuthService } from '../core/auth/auth.service';
import { newId } from '../core/new-id';
import { Group, PostImage, PostInput, Status } from '../core/models';
import { ImageUploaderComponent } from '../shared/images/image-uploader.component';
import { RichTextComponent } from '../shared/rich-text.component';
import { protectUnsaved } from './protect-unsaved';
import { LeaveConfirmable } from './unsaved-changes.guard';

interface PostFormValue { title: string; excerpt: string; body: string; news: boolean; groupIds: string[]; status: Status }

/** Puste opisy zdjęć (alt) są uzupełniane tytułem wpisu, bo zdjęcia mogły zostać dodane przed wpisaniem tytułu. */
export function buildPostInput(v: PostFormValue, images: PostImage[]): PostInput {
  const title = v.title.trim();
  return {
    title,
    excerpt: v.excerpt.trim(),
    body: v.body,
    images: images.map((img) => ({ ...img, alt: img.alt.trim() || title })),
    targets: { news: v.news, groupIds: v.groupIds },
    status: v.status,
  };
}

const requiredTrimmed = (c: AbstractControl): ValidationErrors | null =>
  typeof c.value === 'string' && c.value.trim() === '' ? { required: true } : null;

@Component({
  selector: 'app-post-editor-page',
  imports: [ReactiveFormsModule, RouterLink, Button, Checkbox, InputText, MultiSelect, RadioButton, Textarea, RichTextComponent, ImageUploaderComponent],
  template: `
    <h1>{{ id() || existing() ? 'Edycja wpisu' : 'Nowy wpis' }}</h1>
    @if (loadError(); as msg) {
      <div role="alert" class="error">
        <p>{{ msg }}</p>
        <a routerLink="/admin/wpisy">Wróć do listy wpisów</a>
      </div>
    } @else if (!ready()) {
      <p aria-live="polite">Ładowanie…</p>
    } @else {
    <form [formGroup]="form" (ngSubmit)="save()" class="form">
      <p id="required-hint" class="info">Pola oznaczone * są wymagane</p>
      <label for="title">Tytuł *</label>
      <input pInputText id="title" formControlName="title" maxlength="200" required aria-describedby="required-hint" />

      <label for="excerpt">Zajawka (krótki opis na liście wpisów)</label>
      <textarea pTextarea id="excerpt" formControlName="excerpt" rows="2" maxlength="500"></textarea>

      <app-rich-text label="Treść" [value]="form.controls.body.value" (valueChange)="form.controls.body.setValue($event)" />

      <fieldset>
        <legend>Gdzie pokazać wpis?</legend>
        <p class="info"><i class="pi pi-info-circle" aria-hidden="true"></i> Każdy wpis pojawia się w „Z życia Przedszkola”. Możesz go dodatkowo pokazać:</p>
        <div class="row">
          <p-checkbox inputId="news" formControlName="news" [binary]="true" />
          <label for="news">Pokaż w Aktualnościach</label>
        </div>
        <label for="groups">Pokaż w grupach</label>
        <p-multiselect inputId="groups" formControlName="groupIds" [options]="groups()" optionLabel="name" optionValue="id"
                       placeholder="Wybierz grupy" display="chip" [showToggleAll]="false" />
      </fieldset>

      <fieldset>
        <legend>Zdjęcia</legend>
        <app-image-uploader [(images)]="images" context="posts" [defaultAlt]="form.controls.title.value" (busyChange)="uploading.set($event)" />
      </fieldset>

      <fieldset class="row">
        <legend>Status</legend>
        <span class="opt"><p-radiobutton inputId="st-pub" formControlName="status" value="published" /><label for="st-pub">Opublikowany</label></span>
        <span class="opt"><p-radiobutton inputId="st-draft" formControlName="status" value="draft" /><label for="st-draft">Szkic (niewidoczny na stronie)</label></span>
      </fieldset>

      <div class="buttons">
        <p-button type="submit" label="Zapisz" [loading]="saving()" [disabled]="form.invalid || uploading()" />
        @if (uploading()) { <span role="status">Trwa wysyłanie zdjęć…</span> }
        <a routerLink="/admin/wpisy">Anuluj</a>
        <span class="spacer"></span>
        @if (existing() && auth.isAdmin()) {
          <p-button data-test="delete" label="Usuń wpis" severity="danger" [outlined]="true" (onClick)="remove()" />
        }
      </div>
    </form>
    }
  `,
  styles: `
    .form { display: flex; flex-direction: column; gap: .75rem; max-width: 56rem; }
    fieldset { min-width: 0; border: 1px solid #6b7280; border-radius: .5rem; padding: 1rem; display: flex; flex-direction: column; gap: .5rem; }
    .row { display: flex; gap: .5rem; align-items: center; flex-direction: row; flex-wrap: wrap; }
    .info { margin: 0; }
    .error { margin: 1rem 0; }
    .buttons { display: flex; gap: 1rem; align-items: center; flex-wrap: wrap; }
    .spacer { flex: 1; }
    p-multiselect { width: 100%; }
    .opt { display: inline-flex; gap: .5rem; align-items: center; }
  `,
})
export class PostEditorPage implements LeaveConfirmable {
  private readonly api = inject(AdminApi);
  private readonly publicApi = inject(PublicApi);
  private readonly router = inject(Router);
  private readonly destroyRef = inject(DestroyRef);
  private readonly messages = inject(MessageService);
  private readonly confirm = inject(ConfirmationService);
  protected readonly auth = inject(AuthService);
  readonly id = input<string>();

  protected readonly form = new FormGroup({
    title: new FormControl('', { nonNullable: true, validators: [requiredTrimmed, Validators.maxLength(200)] }),
    excerpt: new FormControl('', { nonNullable: true }),
    body: new FormControl('', { nonNullable: true }),
    news: new FormControl(false, { nonNullable: true }),
    groupIds: new FormControl<string[]>([], { nonNullable: true }),
    status: new FormControl<Status>('published', { nonNullable: true }),
  });
  protected readonly images = signal<PostImage[]>([]);
  protected readonly groups = signal<Group[]>([]);
  protected readonly saving = signal(false);
  protected readonly uploading = signal(false);
  protected readonly loadError = signal<string | null>(null);
  /** Id wpisu, którego treść jest w formularzu (nowy wpis: undefined); null = trwa wczytywanie albo się nie udało. */
  private readonly loadedId = signal<string | null | undefined>(undefined);
  /** Bez tego zapis pustego formularza przed końcem wczytywania skasowałby treść wpisu. */
  protected readonly ready = computed(() => this.loadedId() === this.id());
  /** Wpis na serwerze: wczytany albo właśnie utworzony. Jest = kolejny zapis to PUT, a nie drugi taki sam wpis. */
  protected readonly existing = signal<{ id: string; version: number } | null>(null);
  private readonly newId = newId();
  private attempt = 0;
  private baseline = '';
  readonly confirmLeave = protectUnsaved(() => this.isDirty());

  constructor() {
    this.publicApi.groups().subscribe((g) => this.groups.set(g));
    this.baseline = this.snapshot();
    effect((onCleanup) => {
      const id = this.id();
      if (!id) return;
      this.loadError.set(null);
      this.loadedId.set(null);
      this.existing.set(null);
      // Odpowiedź dla poprzedniego :id jest anulowana, gdy id się zmieni.
      const sub = this.api.post(id).subscribe({
        next: (p) => {
          this.form.setValue({ title: p.title, excerpt: p.excerpt, body: p.body, news: p.targets.news, groupIds: p.targets.groupIds, status: p.status });
          this.images.set(p.images);
          this.existing.set({ id, version: p.version });
          this.baseline = this.snapshot();
          this.loadedId.set(id);
        },
        error: (e) => this.loadError.set(apiErrorMessage(e)),
      });
      onCleanup(() => sub.unsubscribe());
    });
  }

  private snapshot(): string {
    return JSON.stringify([this.form.getRawValue(), this.images()]);
  }

  private isDirty(): boolean {
    return this.uploading() || this.snapshot() !== this.baseline;
  }

  protected save(): void {
    if (!this.ready() || this.form.invalid || this.uploading() || this.saving()) return;
    const input = buildPostInput(this.form.getRawValue(), this.images());
    const existing = this.existing();
    const sent = this.snapshot();
    this.saving.set(true);
    (existing ? this.api.updatePost(existing.id, { ...input, version: existing.version }) : this.api.createPost({ id: this.newId, attempt: ++this.attempt, ...input })).subscribe({
      next: (saved) => {
        // Zmiany z czasu zapisywania są nadal niezapisane: strażnik zapyta, a po „Zostań” można zapisać ponownie.
        this.existing.set({ id: saved.id, version: saved.version });
        this.baseline = sent;
        this.saving.set(false);
        this.messages.add({ severity: 'success', summary: 'Wpis zapisany' });
        // Użytkownik wyszedł, zanim zapis się skończył: nie przenosimy go z innej strony.
        if (!this.destroyRef.destroyed) void this.router.navigate(['/admin/wpisy']);
      },
      error: (e) => {
        this.saving.set(false);
        // Konflikt edycji: wpisany tekst zostaje w formularzu, a komunikat czeka, aż użytkownik go zamknie.
        const conflict = e instanceof HttpErrorResponse && e.status === 409;
        this.messages.add({ severity: 'error', summary: apiErrorMessage(e), ...(conflict ? { sticky: true } : { life: 8000 }) });
      },
    });
  }

  protected remove(): void {
    const id = this.existing()?.id;
    if (!id) return;
    this.confirm.confirm({
      header: 'Usunąć wpis?',
      message: 'Wpis i jego zdjęcia zostaną trwale usunięte.',
      acceptLabel: 'Usuń',
      rejectLabel: 'Anuluj',
      acceptButtonProps: { severity: 'danger' },
      accept: () => this.api.deletePost(id).subscribe({
        next: () => {
          this.uploading.set(false);
          this.baseline = this.snapshot();
          void this.router.navigate(['/admin/wpisy']);
        },
        error: (e) => this.messages.add({ severity: 'error', summary: apiErrorMessage(e) }),
      }),
    });
  }
}
