// The checkout with Stripe's form in a browser, on the test server, with a pretended Stripe.js. BrowserTest.php starts it.
// Usage: node browser.mjs <server> <cookies as JSON> <file of the pretended Stripe> <folder of Quick Shop>
import {readFileSync, writeFileSync} from 'node:fs';
import {createServer, request as ask} from 'node:http';
import {pathToFileURL} from 'node:url';

const [server, cookies, stripeFile, shop, orderUrl] = process.argv.slice(2);
const {launch} = await import(pathToFileURL(`${shop}/tests/browser/site.mjs`).href);
const check = (what, is, expected) => {
  if (JSON.stringify(is) !== JSON.stringify(expected)) throw new Error(`${what}: ${JSON.stringify(is)} instead of ${JSON.stringify(expected)}`);
};

// What the real script does, as far as the add-on uses it. The form is one input: “ok”, “declined” or nothing.
const script = `window.Stripe = (key, options) => {
  window.seen = {key, locale: options.locale, amounts: [], mounts: (window.seen?.mounts ?? 0)};
  const input = document.createElement('input');
  input.id = 'fake-card';
  input.setAttribute('aria-label', 'Card number');
  return {
    elements: (setUp) => {
      window.seen.setUp = setUp;
      window.seen.amounts.push(setUp.amount);
      return {
        create: () => {
          const heard = {};
          return {on: (name, tell) => { heard[name] = tell; }, mount: (box) => { window.seen.mounts++; box.append(input); setTimeout(() => heard.ready?.(), 50); }};
        },
        update: ({amount}) => window.seen.amounts.push(amount),
        submit: async () => (input.value ? {} : {error: {message: 'Your card number is incomplete.'}}),
      };
    },
    confirmPayment: async ({clientSecret, confirmParams}) => {
      window.seen.secret = clientSecret;
      if (input.value === 'declined') return {error: {message: 'Your card was declined.'}};
      await fetch('https://api.stripe.com/confirm?' + clientSecret.split('_secret')[0], {mode: 'no-cors'});
      window.location.assign(confirmParams.return_url);
      return new Promise(() => {});
    },
  };
};`;

const problems = [];
const log = [];

// The site thinks that it's at its own address. This stands between it and the browser, and changes the address.
let host = '';
const site = 'test.example.test';
const between = createServer((from, to) => {
  const headers = {...from.headers, host: site, 'x-forwarded-proto': 'https', 'accept-encoding': 'identity'};
  if (headers.origin) headers.origin = `https://${site}`;
  from.pipe(ask(server + from.url, {method: from.method, headers}, (answer) => {
    log.push(`${from.method} ${from.url} ${answer.statusCode}`);
    if (answer.statusCode >= 400) problems.push(`${answer.statusCode} ${from.url}`);
    const chunks = [];
    answer.on('data', (chunk) => chunks.push(chunk));
    answer.on('end', () => {
      const change = (text) => text.replaceAll(`https://${site}`, host).replaceAll(`https:\\/\\/${site}`, host.replaceAll('/', '\\/'));
      const sent = {...answer.headers};
      delete sent['content-length'];
      delete sent['transfer-encoding'];
      if (sent.location) sent.location = change(sent.location);
      const body = Buffer.concat(chunks);
      to.writeHead(answer.statusCode, sent);
      to.end(/text|json|javascript/.test(sent['content-type'] ?? '') ? change(body.toString()) : body);
    });
  }));
});
await new Promise((resolve) => { between.listen(0, 'localhost', resolve); });
host = `http://localhost:${between.address().port}`;

const browser = await launch();
const open = async () => {
  const context = await browser.newContext();
  await context.addCookies(Object.entries(JSON.parse(cookies)).map(([name, value]) => ({name, value, url: host})));
  await context.route('https://js.stripe.com/**', (route) => route.fulfill({contentType: 'text/javascript', body: script}));
  await context.route('https://api.stripe.com/**', (route) => {
    const all = JSON.parse(readFileSync(stripeFile, 'utf8'));
    const intent = all.payment_intents[new URL(route.request().url()).search.slice(1)];
    Object.assign(intent, {status: 'succeeded', amount_received: intent.amount, latest_charge: {id: `ch_${intent.id}`, disputed: false}});
    writeFileSync(stripeFile, JSON.stringify(all));
    return route.fulfill({body: ''});
  });
  const page = await context.newPage();
  page.on('console', (message) => log.push(message.text()));
  page.on('pageerror', (error) => problems.push(`script: ${error.message}`));
  return page;
};

try {
  const page = await open();
  const card = page.locator('#fake-card');
  const order = page.locator('[data-qshop-leave]');
  const alert = page.locator('[data-qshop-paynote]');
  // The form has the colour of the shop's button, not of the first one on the page.
  const inColour = async () => check('colour', ...await page.evaluate(() => [window.seen.setUp.appearance.variables.colorPrimary, getComputedStyle(document.querySelector('.qshop-order, form:has([data-qshop-pay]) button')).backgroundColor]));
  const settled = () => page.waitForFunction(() => !document.querySelector('[aria-busy]'));
  if (orderUrl) {
    // The page of an order that was made and not paid.
    await page.goto(orderUrl.replace(`https://${site}`, host));
    await card.waitFor();
    await inColour();
    await card.fill('ok');
    await page.locator('form:has([data-qshop-pay]) button').first().click();
    await page.waitForFunction(() => !document.querySelector('[data-qshop-pay]'));
    check('paid order', new URL(page.url()).pathname, '/order');
  } else {
    await page.goto(`${host}/checkout`);
    await card.waitFor();
    await inColour();
    check('amount', await page.evaluate(() => window.seen.amounts), [4990]);
    await card.fill('declined');

    // The rest of the page changes; the form stays, with what's in it, and hears of the new amount.
    await page.getByLabel('Parcel').check();
    await page.waitForFunction(() => window.seen.amounts.length > 1);
    await settled();
    check('new amount', await page.evaluate(() => window.seen.amounts.at(-1)), 5480);
    check('card kept', await card.inputValue(), 'declined');

    // Nothing is ordered while the form isn't filled in.
    await card.fill('');
    await order.click();
    await alert.getByText('incomplete').waitFor();
    check('no payment yet', Object.keys(JSON.parse(readFileSync(stripeFile, 'utf8')).payment_intents).length, 0);

    // What the shop finds is shown where it always is, and the form stays.
    await card.fill('declined');
    await settled();
    await page.getByLabel('Email').fill('');
    await order.click();
    await page.locator('[data-qshop-part=problems] a').first().waitFor();
    await settled();
    check('card kept again', await card.inputValue(), 'declined');
    await page.getByLabel('Email').fill('ada@example.com');

    await order.click();
    await alert.getByText('declined').waitFor();
    await settled();
    check('still there', new URL(page.url()).pathname, '/checkout');
    await card.fill('ok');
    await order.click();
    await page.waitForURL(/\/order\?/);
    const all = JSON.parse(readFileSync(stripeFile, 'utf8'));
    check('one payment', Object.values(all.payment_intents).map((intent) => [intent.status, intent.amount]), [['succeeded', 5480]]);
    check('mounted once', await page.evaluate(() => document.querySelectorAll('#fake-card').length), 0);
  }
  check('problems', problems, []);
  console.log('ok');
} catch (error) {
  console.log(error.message, problems, log.slice(-14));
  process.exitCode = 1;
} finally {
  await browser.close();
  between.close();
  between.closeAllConnections();
}
