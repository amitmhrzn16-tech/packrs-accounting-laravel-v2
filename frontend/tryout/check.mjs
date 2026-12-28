import { chromium } from 'playwright-core';
import { mkdirSync, writeFileSync } from 'fs';
mkdirSync('shots', { recursive: true });
const out = []; const errors = [];
const browser = await chromium.launch({ channel: 'chrome' });
async function run(width, height, touch) {
  const page = await (await browser.newContext({ viewport: { width, height }, hasTouch: touch, isMobile: touch })).newPage();
  page.setDefaultTimeout(6000);
  page.on('pageerror', (e) => errors.push(`${width}: ${e}`)); page.on('console', (m) => m.type() === 'error' && errors.push(`${width}: ${m.text()}`));
  const ok = async (name, f) => { try { const r = await f(); if (r === false) throw new Error('not so'); out.push(`PASS ${width} ${name}`); } catch (e) { out.push(`FAIL ${width} ${name}: ${String(e).split('\n')[0]}`); await page.screenshot({ path: `shots/fail-${width}-${out.length}.png`, fullPage: true }); } };
  const shot = (n) => page.screenshot({ path: `shots/${width}-${n}.png`, fullPage: true });
  const go = async (t) => { if (width < 1024) await page.getByRole('tab', { name: t === 'DMS' ? /^DMS/ : t, exact: t !== 'DMS' }).click(); };
  const rider = page.getByLabel("Rider's phone"), office = page.getByRole('region', { name: 'Office' }), dms = page.getByRole('region', { name: 'DMS' });
  const card = (v, slot) => rider.locator('[data-card-content]').filter({ hasText: v }).filter({ hasText: slot ?? '' });
  const row = (v, slot) => office.locator('.grid').filter({ has: page.locator('p.font-medium', { hasText: v }) }).filter({ hasText: slot ?? '' }).first();
  const fits = () => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);
  await page.goto('http://127.0.0.1:8123/index.html');
  await ok('opens with Asha\'s two shops', async () => { await card('Sample Shoes').waitFor(); return (await rider.locator('[data-card-content]').count()) === 2; });
  await shot('1-rider');
  await ok('Picked up waits for a number', () => card('Sample Shoes').getByRole('button', { name: 'Picked up', exact: true }).isDisabled());
  await ok('rider saves 4 inside, 2 outside', async () => {
    await card('Sample Shoes').getByLabel('Inside valley').fill('4'); await card('Sample Shoes').getByLabel('Outside valley').fill('2');
    await card('Sample Shoes').getByRole('button', { name: 'Picked up', exact: true }).click(); await page.getByText('Saved').first().waitFor();
    await rider.getByText('1 of 2 still to pick up today.').waitFor();
  });
  await ok('office sees it, with a Check button', async () => { await go('Office'); await row('Sample Shoes').getByText('4 inside, 2 outside the valley').waitFor(); await row('Sample Shoes').getByRole('button', { name: 'Check' }).waitFor(); });
  await ok('nothing for the DMS before the check', async () => (await dms.locator('[data-dms]').count()) === 0);
  await ok('rider corrects it to 5', async () => { await go('Rider'); await card('Sample Shoes').getByLabel('Inside valley').fill('5'); await card('Sample Shoes').getByRole('button', { name: 'Picked up', exact: true }).click(); await go('Office'); await row('Sample Shoes').getByText('5 inside, 2 outside the valley').waitFor(); });
  await ok('a minus number is refused', async () => { await go('Rider'); await card('Sample Shoes').getByLabel('Inside valley').fill('-1'); await card('Sample Shoes').getByRole('button', { name: 'Picked up', exact: true }).click(); await page.getByText('must be between 0 and 999').waitFor(); await card('Sample Shoes').getByLabel('Inside valley').fill('5'); });
  await ok('could not pick up, with a note', async () => { await card('Test Toys').getByLabel('Note').fill('shop was closed'); await card('Test Toys').getByRole('button', { name: 'Could not pick up' }).click(); await card('Test Toys').getByText('Not picked up').waitFor(); await go('Office'); await row('Test Toys').getByText('shop was closed').waitFor(); });
  await ok('no Check on one that was not picked up', async () => (await row('Test Toys').getByRole('button', { name: 'Check' }).count()) === 0);
  await ok('office checks it', async () => { await row('Sample Shoes').getByRole('button', { name: 'Check' }).click(); await row('Sample Shoes').getByText('Checked by Sample Admin').waitFor(); });
  await ok('office row says ready for the DMS', () => row('Sample Shoes').getByText('Practice: ready for the DMS').waitFor());
  await shot('2-office');
  await ok('it locks for the rider', async () => { await go('Rider'); await card('Sample Shoes').getByText('Checked by the office: 5 inside, 2 outside the valley.').waitFor(); return (await card('Sample Shoes').locator('input,button').count()) === 0; });
  await shot('3-locked');
  await ok('DMS shows shop, rider and counts', async () => { await go('DMS'); const t = await dms.locator('[data-dms]').innerText(); return /Sample Shoes/.test(t) && /morning, Asha/i.test(t) && /5 inside, 2 outside/.test(t) && /Would be written/.test(t); });
  await shot('4-dms');
  await ok('Asha away: only open pickups move', async () => {
    await page.getByRole('button', { name: 'Start again' }).click(); await page.getByRole('button', { name: 'Mark Asha away' }).click();
    await go('Office'); await office.getByText('Away: Asha.').waitFor();
    await row('Sample Shoes').getByText('Backup for this vendor, because Asha is away').waitFor(); await row('Test Toys').getByText('Backup for this vendor, because Asha is away').waitFor();
  });
  await shot('5-away-office');
  await ok('the backup Bina has it, Asha has none', async () => { await go('Rider'); await rider.getByText('No pickups for you yet today').waitFor(); await rider.getByRole('button', { name: 'Bina' }).click(); await card('Sample Shoes').waitFor(); });
  await shot('6-away-bina');
  await ok('a finished pickup stays with who did it', async () => {
    await page.getByRole('button', { name: 'Start again' }).click(); await card('Sample Shoes').getByLabel('Inside valley').fill('3'); await card('Sample Shoes').getByRole('button', { name: 'Picked up', exact: true }).click();
    await card('Sample Shoes').getByText('Picked up', { exact: true }).first().waitFor(); await page.getByRole('button', { name: 'Mark Asha away' }).click(); await card('Sample Shoes').waitFor(); return (await card('Test Toys').count()) === 0;
  });
  await ok('vendor says yes on their link, office picks the rider', async () => {
    await rider.getByRole('button', { name: 'A vendor' }).click(); await rider.getByRole('button', { name: 'Yes, morning' }).click(); await rider.getByText('Your answer:').waitFor(); await shot('7-vendor');
    await go('Office'); await row('Demo Bags').getByText('No rider is set for this vendor or its area').waitFor();
    await row('Demo Bags').getByRole('textbox').click(); await office.getByText('Chet', { exact: true }).last().click(); await row('Demo Bags').getByText('Picked by Sample Admin').waitFor();
    await go('Rider'); await rider.getByRole('button', { name: 'Chet' }).click(); await card('Demo Bags').waitFor();
  });
  await ok('office answers for a vendor', async () => { await go('Office'); await office.locator('.grid').filter({ hasText: 'Pretend Plants' }).filter({ hasText: 'Read it' }).getByRole('button', { name: 'Afternoon' }).click(); await office.getByText('Pickup rider for South side').waitFor(); });
  await ok('riders and backups tab', async () => { await office.getByRole('tab', { name: 'Riders and backups' }).click(); await office.getByText('Paste a list').waitFor(); await shot('8-setup'); });
  await ok('settings tab: write to the DMS list', async () => {
    await office.getByRole('tab', { name: 'Settings' }).click(); await office.getByText('Pickups are on').waitFor(); await shot('9-settings');
    await office.getByLabel('First message').waitFor(); const f = office.locator('div.space-y-1').filter({ hasText: 'Vendor Pickup in the DMS' }).last().getByRole('textbox'); await f.click(); await office.getByText('Write each checked pickup into the DMS').click();
    await office.getByRole('button', { name: 'Save' }).click(); await office.getByRole('tab', { name: 'The day' }).click(); await row('Sample Shoes').getByRole('button', { name: 'Check' }).click(); await row('Sample Shoes').getByText('In the DMS').waitFor(); await go('DMS'); await dms.getByText('Written', { exact: true }).waitFor();
  });
  for (const t of ['Rider', 'Office', 'DMS']) await ok(`${t} fits the width`, async () => { await go(t); return fits(); });
  await shot('10-end');
}
await run(1280, 900, false); await run(390, 844, true); await run(768, 1000, true);
out.push(...[...new Set(errors)].map((e) => `ERROR ${e}`));
writeFileSync('shots/result.txt', out.join('\n')); console.log(out.join('\n'));
await browser.close();
