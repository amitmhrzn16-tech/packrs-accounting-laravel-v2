// Generates the Packrs source artwork for @capacitor/assets.
// Brand mark: a white "P" (drawn with primitives — no font dependency) on an
// indigo-600 → violet-700 gradient, matching the web AuthLayout logo.
import sharp from 'sharp';
import { mkdirSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

const OUT = resolve(dirname(fileURLToPath(import.meta.url)), '..', 'assets');
mkdirSync(OUT, { recursive: true });

const INDIGO = '#4f46e5';
const VIOLET = '#6d28d9';

// White "P" as a mask: stem + bowl, with the counter punched out.
const pMask = (s) => `
  <mask id="p">
    <rect width="${s}" height="${s}" fill="black"/>
    <rect x="${s * 0.31}" y="${s * 0.23}" width="${s * 0.15}" height="${s * 0.54}" rx="${s * 0.025}" fill="white"/>
    <circle cx="${s * 0.51}" cy="${s * 0.40}" r="${s * 0.205}" fill="white"/>
    <circle cx="${s * 0.55}" cy="${s * 0.40}" r="${s * 0.095}" fill="black"/>
  </mask>`;

const gradientDef = `
  <linearGradient id="g" x1="0" y1="0" x2="1" y2="1">
    <stop offset="0" stop-color="${INDIGO}"/>
    <stop offset="1" stop-color="${VIOLET}"/>
  </linearGradient>`;

const svgBuf = (s) => Buffer.from(s);

// Full-bleed gradient (adaptive icon background layer).
const iconBackground = (s = 1024) => svgBuf(
  `<svg xmlns="http://www.w3.org/2000/svg" width="${s}" height="${s}"><defs>${gradientDef}</defs><rect width="${s}" height="${s}" fill="url(#g)"/></svg>`,
);

// White P on transparent (adaptive icon foreground layer).
const iconForeground = (s = 1024) => svgBuf(
  `<svg xmlns="http://www.w3.org/2000/svg" width="${s}" height="${s}"><defs>${pMask(s)}</defs><rect width="${s}" height="${s}" fill="white" mask="url(#p)"/></svg>`,
);

// Composed rounded icon (legacy / round / store) — gradient + P, counter reveals gradient.
const iconOnly = (s = 1024) => svgBuf(
  `<svg xmlns="http://www.w3.org/2000/svg" width="${s}" height="${s}"><defs>${gradientDef}${pMask(s)}</defs>` +
  `<rect width="${s}" height="${s}" rx="${s * 0.22}" fill="url(#g)"/>` +
  `<rect width="${s}" height="${s}" fill="white" mask="url(#p)"/></svg>`,
);

// Splash: centered mark on a solid background.
const splash = (bg, s = 2732, mark = 760) => {
  const o = (s - mark) / 2;
  return svgBuf(
    `<svg xmlns="http://www.w3.org/2000/svg" width="${s}" height="${s}">` +
    `<defs>${gradientDef}${pMask(mark)}</defs>` +
    `<rect width="${s}" height="${s}" fill="${bg}"/>` +
    `<g transform="translate(${o},${o})">` +
    `<rect width="${mark}" height="${mark}" rx="${mark * 0.22}" fill="url(#g)"/>` +
    `<rect width="${mark}" height="${mark}" fill="white" mask="url(#p)"/></g></svg>`,
  );
};

const png = (buf, file) => sharp(buf, { density: 384 }).png().toFile(resolve(OUT, file));

await Promise.all([
  png(iconBackground(), 'icon-background.png'),
  png(iconForeground(), 'icon-foreground.png'),
  png(iconOnly(), 'icon-only.png'),
  png(iconOnly(), 'icon.png'),
  png(splash('#ffffff'), 'splash.png'),
  png(splash('#0f172a'), 'splash-dark.png'),
]);

console.log('Generated source assets in', OUT);
