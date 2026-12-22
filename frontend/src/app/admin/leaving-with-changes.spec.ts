import { TestBed } from '@angular/core/testing';
import { Component, input, model, output, signal } from '@angular/core';
import { By } from '@angular/platform-browser';
import { HttpErrorResponse, provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter, Router, withComponentInputBinding } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { ConfirmationService } from 'primeng/api';
import { providePrimeNG } from 'primeng/config';
import { AuthService } from '../core/auth/auth.service';
import { PostImage } from '../core/models';
import { AdminLayoutComponent } from '../layout/admin-layout.component';
import { ImageUploaderComponent } from '../shared/images/image-uploader.component';
import { RichTextComponent } from '../shared/rich-text.component';
import { ADMIN_ROUTES } from './admin.routes';
import { PostEditorPage } from './post-editor.page';
import { unsavedChangesGuard } from './unsaved-changes.guard';

@Component({ selector: 'app-rich-text', template: '' })
class RichTextStub { value = model(''); label = input(''); }
@Component({ selector: 'app-image-uploader', template: '' })
class UploaderStub {
  images = model<PostImage[]>([]); context = input(''); max = input(30); defaultAlt = input('');
  busyChange = output<boolean>();
}
@Component({ template: 'strona' })
class PageStub {}

type Editor = { form: { controls: { title: { setValue: (v: string) => void }; excerpt: { setValue: (v: string) => void } } }; save: () => void; saving: () => boolean };

/** Prawdziwy layout (okno pytań PrimeNG), router ze strażnikiem i edytor wpisu. */
describe('leaving the panel page with unsaved changes', () => {
  const logout = vi.fn();
  let harness: RouterTestingHarness;
  let http: HttpTestingController;
  let router: Router;

  async function settle(ms = 30) {
    await new Promise((r) => setTimeout(r, ms));
    harness.detectChanges();
    await new Promise((r) => setTimeout(r, 0));
  }
  const buttons = (label: string) => [...document.querySelectorAll('button')].filter((b) => b.textContent?.trim() === label);
  async function click(label: string) {
    const b = buttons(label).at(-1)!;
    b.focus();
    b.click();
    await settle();
  }
  const uploader = () => harness.fixture.debugElement.query(By.directive(UploaderStub)).componentInstance as UploaderStub;
  const question = () => document.querySelector('.p-confirmdialog');

  let editor: Editor;
  beforeEach(async () => {
    logout.mockReset().mockResolvedValue(undefined);
    TestBed.configureTestingModule({
      providers: [
        provideRouter([
          { path: 'admin/logowanie', component: PageStub },
          { path: 'admin', component: AdminLayoutComponent, children: [
            { path: 'wpisy', component: PageStub },
            { path: 'wpisy/nowy', component: PostEditorPage, canDeactivate: [unsavedChangesGuard] },
          ] },
        ], withComponentInputBinding()),
        provideHttpClient(), provideHttpClientTesting(), providePrimeNG(),
        { provide: AuthService, useValue: { isAdmin: signal(true), user: signal({ name: 'Ola' }), logout } },
      ],
    }).overrideComponent(PostEditorPage, {
      remove: { imports: [RichTextComponent, ImageUploaderComponent] },
      add: { imports: [RichTextStub, UploaderStub] },
    });
    harness = await RouterTestingHarness.create('/admin/wpisy');
    await harness.navigateByUrl('/admin/wpisy/nowy');
    document.body.appendChild(harness.fixture.nativeElement);
    http = TestBed.inject(HttpTestingController);
    router = TestBed.inject(Router);
    editor = harness.fixture.debugElement.query(By.directive(PostEditorPage)).componentInstance as Editor;
  });
  afterEach(() => harness.fixture.nativeElement.remove());

  it('new post, photos added during the POST, „Zostań”: Zapisz works again and updates the created post', async () => {
    editor.form.controls.title.setValue('Bal');
    editor.save();
    uploader().busyChange.emit(true);
    http.expectOne((r) => r.method === 'POST' && r.url === '/api/admin/posts').flush({ id: 'n1', version: 1 });
    await settle();
    await click('Zostań');
    uploader().busyChange.emit(false);
    await settle();
    expect(router.url).toBe('/admin/wpisy/nowy');
    expect(buttons('Zapisz')[0].disabled).toBe(false);

    editor.form.controls.title.setValue('Bal 2');
    editor.save();
    const put = http.expectOne((r) => r.method === 'PUT');
    expect(put.request.url).toBe('/api/admin/posts/n1');
    expect(put.request.body).toMatchObject({ title: 'Bal 2', version: 1 });
    http.expectNone((r) => r.method === 'POST' && r.url === '/api/admin/posts');
    put.flush({ id: 'n1', version: 2 });
    await settle();
    expect(router.url).toBe('/admin/wpisy');
  });

  it('new post, text typed during the POST is asked about, not dropped', async () => {
    editor.form.controls.title.setValue('Bal');
    editor.save();
    editor.form.controls.excerpt.setValue('dopisane');
    http.expectOne((r) => r.method === 'POST' && r.url === '/api/admin/posts').flush({ id: 'n1', version: 1 });
    await settle();
    expect(router.url).toBe('/admin/wpisy/nowy');
    expect(question()?.textContent).toContain('Masz niezapisane zmiany');
  });

  it('a save finished after leaving the editor does not move the user from the page they are on now', async () => {
    editor.form.controls.title.setValue('Bal');
    editor.save();
    const leaving = router.navigateByUrl('/admin/logowanie');
    await settle();
    await click('Opuść');
    expect(await leaving).toBe(true);
    http.expectOne((r) => r.method === 'POST' && r.url === '/api/admin/posts').flush({ id: 'n1', version: 1 });
    await settle();
    expect(router.url).toBe('/admin/logowanie');
  });

  it('new post, response lost: saving again sends the same id, so the server does not create a second post', async () => {
    const post = () => http.expectOne((r) => r.method === 'POST' && r.url === '/api/admin/posts');
    editor.form.controls.title.setValue('Bal');
    editor.save();
    const first = post();
    expect(first.request.body.id).toMatch(/^[0-9a-f]{24}$/);
    first.error(new ProgressEvent('error'));
    editor.form.controls.title.setValue('Bal karnawałowy');
    editor.save();
    const second = post();
    expect(second.request.body.id).toBe(first.request.body.id);
    expect([first.request.body.attempt, second.request.body.attempt]).toEqual([1, 2]);
    second.flush({ id: second.request.body.id, version: 2 });
    await settle();
    expect(router.url).toBe('/admin/wpisy');

    await harness.navigateByUrl('/admin/wpisy/nowy');
    const next = harness.fixture.debugElement.query(By.directive(PostEditorPage)).componentInstance as Editor;
    next.form.controls.title.setValue('Inny');
    next.save();
    expect(post().request.body.id).not.toBe(first.request.body.id);
  });

  it('Back pressed while the logout question is open: one question, and Wyloguj works after „Zostań”', async () => {
    editor.form.controls.title.setValue('x');
    let asked = 0;
    harness.fixture.debugElement.query(By.directive(AdminLayoutComponent)).injector.get(ConfirmationService).requireConfirmation$.subscribe(() => asked++);
    await click('Wyloguj');
    const back = router.navigateByUrl('/admin/wpisy'); // Wstecz trafia do tego samego strażnika
    await settle();
    await click('Zostań');
    expect(await back).toBe(false);
    expect(asked).toBe(1);
    expect(logout).not.toHaveBeenCalled();
    await settle(400);

    await click('Wyloguj');
    await click('Opuść');
    expect(logout).toHaveBeenCalledOnce();
    expect(router.url).toBe('/admin/logowanie');
  });

  it('a question replaced by another one counts as „Zostań” instead of waiting forever', async () => {
    editor.form.controls.title.setValue('x');
    const leave = router.navigateByUrl('/admin/wpisy');
    await settle();
    harness.fixture.debugElement.query(By.directive(AdminLayoutComponent)).injector.get(ConfirmationService).confirm({ message: 'Inne pytanie' });
    const result = await Promise.race([leave, new Promise((r) => setTimeout(() => r('czeka'), 200))]);
    expect(result).toBe(false);
  });

  it('focus returns to Wyloguj after „Zostań”', async () => {
    editor.form.controls.title.setValue('x');
    await click('Wyloguj');
    await click('Zostań');
    await settle(400);
    expect(question()).toBeNull();
    expect(document.activeElement).toBe(buttons('Wyloguj')[0]);
  });

  it('focus returns to Wyloguj after a failed logout', async () => {
    editor.form.controls.title.setValue('x');
    logout.mockImplementation(() => new Promise((_, reject) => setTimeout(() => reject(new HttpErrorResponse({ status: 503 })), 60)));
    await click('Wyloguj');
    await click('Opuść');
    await settle(400);
    expect(router.url).toBe('/admin/wpisy/nowy');
    expect(document.activeElement).toBe(buttons('Wyloguj')[0]);
  });
});

describe('admin routes', () => {
  it('every page with an edit form asks about unsaved changes', () => {
    const children = ADMIN_ROUTES[1].children!;
    const all = [...children, ...children.flatMap((r) => r.children ?? [])];
    for (const path of ['wpisy/nowy', 'wpisy/:id', 'tresci', 'grupy', 'motywy', 'uzytkownicy']) {
      expect(all.find((r) => r.path === path)?.canDeactivate, path).toEqual([unsavedChangesGuard]);
    }
  });
});
