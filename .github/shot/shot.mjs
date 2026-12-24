import { chromium } from 'playwright';
const b = await chromium.launch();
for (const [name, width] of [['desk', 1280], ['phone', 390]]) {
  const p = await b.newPage({ viewport: { width, height: 900 } });
  p.on('pageerror', (e) => console.log('PAGE ERROR', e.message));
  p.on('console', (m) => m.type() === 'error' && console.log('CONSOLE', m.text().slice(0, 300)));
  await p.goto('http://localhost:5199/shot.html');
  await p.waitForTimeout(5000);
  console.log(name, 'wider than the screen by', await p.evaluate(() => document.documentElement.scrollWidth - innerWidth));
  console.log(JSON.stringify(await p.evaluate(() => [...document.querySelectorAll('body *')].filter((e) => e.getBoundingClientRect().right > innerWidth + 1 && !e.closest('.leaflet-container') && !e.closest('svg')).slice(0, 12).map((e) => `${e.tagName} ${String(e.className).slice(0, 60)} ${Math.round(e.getBoundingClientRect().right)} ${e.textContent.slice(0, 30)}`)), null, 1));
  console.log(await p.evaluate(() => document.body.innerText.slice(0, 6000)));
  console.log(JSON.stringify(await p.evaluate(() => [...document.querySelectorAll('.recharts-surface, .leaflet-container')].map((e) => { const r = e.getBoundingClientRect(); return `${Math.round(r.width)}x${Math.round(r.height)} paths ${e.querySelectorAll('path').length}`; }))));
}
await b.close();
