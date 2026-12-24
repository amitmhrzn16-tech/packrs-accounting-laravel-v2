import { chromium } from 'playwright';
const b = await chromium.launch();
for (const [name, width] of [['desk', 1280], ['phone', 390]]) {
  const p = await b.newPage({ viewport: { width, height: 900 } });
  p.on('pageerror', (e) => console.log('PAGE ERROR', e.message));
  p.on('console', (m) => m.type() === 'error' && console.log('CONSOLE', m.text().slice(0, 300)));
  await p.goto('http://localhost:5199/shot.html');
  await p.waitForTimeout(5000);
  console.log(name, 'wider than the screen by', await p.evaluate(() => document.documentElement.scrollWidth - innerWidth));
  await p.screenshot({ path: `${name}.png`, fullPage: true });
}
await b.close();
