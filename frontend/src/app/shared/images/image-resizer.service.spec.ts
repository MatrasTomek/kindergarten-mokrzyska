import { TestBed } from '@angular/core/testing';
import { UnsupportedImageError } from './image-resize';
import { ImageResizer } from './image-resizer.service';
import { failureReply } from './resize-reply';

class FakeWorker {
  static last: FakeWorker;
  onmessage: ((e: unknown) => void) | null = null;
  onerror: ((e: unknown) => void) | null = null;
  onmessageerror: ((e: unknown) => void) | null = null;
  terminated = false;
  constructor() { FakeWorker.last = this; }
  sent: { id: number }[] = [];
  postMessage(m: { id: number }) { this.sent.push(m); /* never answers */ }
  terminate() { this.terminated = true; }
}

describe('ImageResizer', () => {
  beforeEach(() => {
    vi.stubGlobal('Worker', FakeWorker);
    vi.stubGlobal('OffscreenCanvas', class {});
  });
  afterEach(() => vi.unstubAllGlobals());
  const file = () => new File(['x'], 'a.jpg');

  it('rejects all pending requests with a Polish message when the worker errors', async () => {
    const r = TestBed.inject(ImageResizer);
    const a = r.resize(file());
    const b = r.resize(file());
    FakeWorker.last.onerror!({});
    await expect(a).rejects.toThrow('Nie udało się przetworzyć zdjęcia');
    await expect(b).rejects.toThrow('Nie udało się przetworzyć zdjęcia');
    expect(FakeWorker.last.terminated).toBe(true);
  });

  it('rejects pending requests on destroy', async () => {
    const r = TestBed.inject(ImageResizer);
    const a = r.resize(file());
    r.ngOnDestroy();
    await expect(a).rejects.toThrow('Nie udało się przetworzyć zdjęcia');
  });

  it('an unsupported format reported by the worker is still an UnsupportedImageError (no „Ponów”)', async () => {
    const r = TestBed.inject(ImageResizer);
    const heic = r.resize(file());
    const other = r.resize(file());
    const [a, b] = FakeWorker.last.sent;
    // structuredClone = to, co robi postMessage: klasa błędu ginie.
    FakeWorker.last.onmessage!({ data: structuredClone(failureReply(a.id, new UnsupportedImageError())) });
    FakeWorker.last.onmessage!({ data: structuredClone(failureReply(b.id, new Error('toBlob'))) });
    await expect(heic).rejects.toBeInstanceOf(UnsupportedImageError);
    await expect(other).rejects.toThrow('toBlob');
    await expect(other).rejects.not.toBeInstanceOf(UnsupportedImageError);
  });

  it('falls back to the main thread after a worker failure', async () => {
    const r = TestBed.inject(ImageResizer);
    const first = r.resize(file());
    FakeWorker.last.onerror!({});
    await first.catch(() => undefined);
    const before = FakeWorker.last;
    vi.stubGlobal('createImageBitmap', vi.fn().mockRejectedValue(new DOMException('x', 'InvalidStateError')));
    await expect(r.resize(file())).rejects.toThrow('Nieobsługiwany format');
    expect(FakeWorker.last).toBe(before);
  });
});
