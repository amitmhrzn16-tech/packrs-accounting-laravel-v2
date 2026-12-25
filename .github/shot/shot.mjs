import { chromium } from 'playwright';
const b = await chromium.launch();
for (const [name, width] of [['desk', 1280], ['phone', 390]]) {
  const p = await b.newPage({ viewport: { width, height: 900 } });
  p.on('pageerror', (e) => console.log('PAGE ERROR', e.message));
  p.on('console', (m) => m.type() === 'error' && console.log('CONSOLE', m.text().slice(0, 300)));
  await p.goto('http://localhost:5199/shot.html');
  await p.waitForSelector('.leaflet-tooltip', { state: 'attached' });
  await p.locator('.leaflet-container').scrollIntoViewIfNeeded();
  await p.waitForTimeout(3000);
  const labels = () => p.evaluate(() => [...document.querySelectorAll('.leaflet-tooltip')].map((e) => { const r = e.getBoundingClientRect(); return `${e.textContent} ${e.style.visibility || 'shown'} ${Math.round(r.left)},${Math.round(r.top)} ${Math.round(r.width)}x${Math.round(r.height)}`; }));
  console.log(name, 'wider than the screen by', await p.evaluate(() => document.documentElement.scrollWidth - innerWidth));
  console.log('LABELS', JSON.stringify(await labels(), null, 1));
  const pic = async (n) => { const j = (await p.locator('.leaflet-container').locator('..').screenshot({ type: 'jpeg', quality: 45 })).toString('base64'); for (let i = 0; i < j.length; i += 4000) console.log(`PIC ${name}-${n} ${j.slice(i, i + 4000)}`); };
  await pic('start');
  await p.click('.leaflet-control-zoom-in'); await p.waitForTimeout(700);
  await p.click('.leaflet-control-zoom-in'); await p.waitForTimeout(1500);
  console.log('ZOOMED', JSON.stringify(await labels(), null, 1));
  await p.click('.leaflet-control-zoom-out'); await p.waitForTimeout(700);
  await p.click('.leaflet-control-zoom-out'); await p.waitForTimeout(700);
  const circles = p.locator('.leaflet-container path.leaflet-interactive');
  await circles.nth(0).click({ force: true }); await p.waitForTimeout(700);
  console.log('POPUP', await p.locator('.leaflet-popup-content').innerText());
  await pic('popup');
  await p.getByRole('button', { name: '5 PM' }).click(); await p.waitForTimeout(700);
  console.log('5 PM', JSON.stringify(await labels()));
}
await b.close();
