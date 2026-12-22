// Jednorazowa optymalizacja zdjęć strony w frontend/public/images-kindergarten/ (wynik commitujemy, build go tylko kopiuje):
// - nagłówki: oryginały z frontend/src/assets/images/headers → WebP w kilku szerokościach,
// - banery (start): zmniejszenie w miejscu tych, które przekraczają limit. Nie tworzymy ich z assets/images/start/*.png,
//   bo to starsza wersja obrazów (literówki na szyldzie, ucięty krzyż); obecne banery wgrano jako gotowe WebP.
//
// sharp nie jest zależnością frontendu (node_modules budowane na Windows). Uruchomienie:
//   npm i --prefix <tmp> sharp@0.34
//   SHARP_PATH=<tmp>/node_modules/sharp/lib/index.js node scripts/optimize-images.mjs
// Sprawdzenie: node --test scripts/optimize-images.test.mjs
import { mkdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

export const SEASONS = ['spring', 'summer', 'autumn', 'winter'];
export const HEADERS = ['2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12'];
export const START_WIDTHS = [768, 1280, 1920];
export const HEADER_WIDTHS = [480, 960];

/** Proporcje kadru (szer./wys.) — nagłówek podstrony pokazuje tylko poziomy wycinek. */
const HEADER_ASPECT = 16 / 9;

/** Kadr inny niż środek: 10.jpeg ma cytat zaczynający się u góry. */
const POSITION = { '10': 'north' };

/** Maks. rozmiar pliku dla szerokości (bajty). */
const BUDGETS = {
  start: { 768: 120_000, 1280: 180_000, 1920: 250_000 },
  headers: { 480: 50_000, 960: 100_000 },
};

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', 'frontend');
const SRC = join(ROOT, 'src', 'assets', 'images');
const OUT = join(ROOT, 'public', 'images-kindergarten');

/** Kolejne próby: jakość 78 → 54, potem lekkie rozmycie (bardzo szczegółowe zdjęcia, np. kora w ogródku). */
const ATTEMPTS = [[78, 0], [72, 0], [66, 0], [60, 0], [54, 0], [54, 0.6], [50, 0.8]];

async function encode(sharp, src, out, width, aspect, position, max) {
  const resize = { width, height: Math.round(width / aspect), fit: 'cover', position };
  for (const [quality, blur] of ATTEMPTS) {
    let img = sharp(src).rotate().resize(resize);
    if (blur) img = img.blur(blur);
    await img.webp({ quality, effort: 6, smartSubsample: true }).toFile(out);
    const size = statSync(out).size;
    if (size <= max) return { quality, blur, size };
  }
  throw new Error(`${out}: nie mieści się w ${max} B`);
}

/** Najwyższa jakość mieszcząca się w limicie; plik w limicie zostaje nietknięty (kolejne uruchomienia nic nie zmieniają). */
async function shrink(sharp, file, max) {
  const input = readFileSync(file);
  if (input.length <= max) return null;
  for (let quality = 80; quality >= 50; quality -= 2) {
    const data = await sharp(input).webp({ quality, effort: 6, smartSubsample: true }).toBuffer();
    if (data.length <= max) {
      writeFileSync(file, data);
      return { quality, size: data.length };
    }
  }
  throw new Error(`${file}: nie mieści się w ${max} B`);
}

async function main() {
  const sharp = (await import(process.env.SHARP_PATH ? pathToFileURL(process.env.SHARP_PATH).href : 'sharp')).default;
  for (const season of SEASONS) {
    for (const w of START_WIDTHS) {
      const done = await shrink(sharp, join(OUT, 'start', `${season}-${w}.webp`), BUDGETS.start[w]);
      console.log(`start/${season}-${w}.webp  ${done ? `q${done.quality}  ${Math.round(done.size / 1024)} kB` : 'bez zmian'}`);
    }
  }
  mkdirSync(join(OUT, 'headers'), { recursive: true });
  for (const name of HEADERS) {
    for (const w of HEADER_WIDTHS) {
      const out = join(OUT, 'headers', `${name}-${w}.webp`);
      const { quality, blur, size } = await encode(sharp, join(SRC, 'headers', `${name}.jpeg`), out, w, HEADER_ASPECT, POSITION[name] ?? 'centre', BUDGETS.headers[w]);
      console.log(`headers/${name}-${w}.webp  q${quality}${blur ? ` blur ${blur}` : ''}  ${Math.round(size / 1024)} kB`);
    }
  }
}

if (import.meta.url === pathToFileURL(process.argv[1]).href) await main();
