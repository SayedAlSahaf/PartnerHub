const assert = require('node:assert/strict');
const {setTimeout: delay} = require('node:timers/promises');
const fs = require('node:fs');
const path = require('node:path');

const base = process.env.PH_TEST_URL;
const debug = process.env.PH_TEST_BROWSER_DEBUG;
const previews = process.env.PH_TEST_PREVIEW_DIR;
assert.match(base ?? '', /^http:\/\/127\.0\.0\.1:\d+$/);
assert.match(debug ?? '', /^http:\/\/127\.0\.0\.1:\d+$/);

async function main() {
  const pages = await (await fetch(debug + '/json/list')).json();
  const socket = new WebSocket(pages.find(page => page.type === 'page').webSocketDebuggerUrl);
  await new Promise((resolve, reject) => {
    socket.addEventListener('open', resolve, {once: true});
    socket.addEventListener('error', reject, {once: true});
  });
  const pending = new Map();
  let seq = 0;
  socket.addEventListener('message', ({data}) => {
    const message = JSON.parse(data);
    if (pending.has(message.id)) {
      pending.get(message.id)(message);
      pending.delete(message.id);
    }
  });
  function call(method, params = {}) {
    return new Promise((resolve, reject) => {
      const id = ++seq;
      const alarm = setTimeout(() => {
        pending.delete(id);
        reject(new Error(method + ' timed out'));
      }, 10000);
      pending.set(id, ({error, result}) => {
        clearTimeout(alarm);
        if (error) reject(new Error(error.message));
        else resolve(result);
      });
      socket.send(JSON.stringify({id, method, params}));
    });
  }
  async function evaluate(expression) {
    const result = await call('Runtime.evaluate', {expression, returnByValue: true});
    if (result.exceptionDetails) throw new Error(result.exceptionDetails.text);
    return result.result.value;
  }
  async function waitFor(expression) {
    for (let i = 0; i < 120; i++) {
      if (await evaluate(expression)) return;
      await delay(100);
    }
    throw new Error('Timed out waiting for ' + expression);
  }
  async function go(page) {
    const url = new URL(page, base).href;
    const result = await call('Page.navigate', {url});
    assert.equal(result.errorText, undefined);
    await waitFor('location.href === ' + JSON.stringify(url) + ' && document.readyState === "complete"');
  }
  try {
    await go('/login.php');
    await evaluate(`
      document.querySelector('[name=email]').value = 'owner@example.test';
      document.querySelector('[name=password]').value = 'LocalFixturePassword!';
      setTimeout(() => document.querySelector('form').requestSubmit(), 0);
    `);
    await waitFor('location.pathname === "/dashboard.php" && document.readyState === "complete"');
    const screens = [
      '/dashboard.php', '/orders.php', '/orders.php?order=1', '/inventory.php',
      '/suppliers.php', '/accounts.php', '/transactions.php', '/transfers.php',
      '/partners.php', '/partner_money.php', '/profit.php', '/staff.php',
      '/integrations.php', '/login.php', '/password.php?forgot=1',
    ];
    for (const width of [1440, 390, 360]) {
      await call('Emulation.setDeviceMetricsOverride', {width, height: 900, deviceScaleFactor: 1, mobile: width < 721});
      const failures = [];
      for (const screen of screens) {
        await go(screen);
        const layout = await evaluate(`({
          width: document.documentElement.scrollWidth,
          viewport: document.documentElement.clientWidth,
          hasHeading: !!document.querySelector('h1,h2,h3'),
          error: /Fatal error|Uncaught |Permission denied/.test(document.body.innerText),
          menu: !!document.querySelector('.navigation > summary svg'),
          workspace: document.body.classList.contains('workspace'),
          overflow: [...document.querySelectorAll('main *, .container *')].filter(element =>
            !element.closest('.table-scroll') && element.getBoundingClientRect().right > innerWidth + 1
          ).slice(0, 3).map(element => element.className),
        })`);
        if (layout.width > layout.viewport || layout.error || !layout.hasHeading) failures.push({screen, ...layout});
        if (layout.workspace) assert.equal(layout.menu, true, screen + ' has a menu icon');
        if (width < 721 && layout.workspace) {
          assert.equal(await evaluate(`
            (() => {
              const drawer = document.querySelector('.navigation');
              const button = drawer.querySelector('summary');
              if (drawer.open || button.offsetHeight < 44) return false;
              button.click();
              const link = drawer.querySelector('.nav-item');
              if (!drawer.open || !link.offsetHeight || !link.querySelector('svg')) return false;
              link.focus();
              link.dispatchEvent(new KeyboardEvent('keydown', {key:'Escape', bubbles:true}));
              return !drawer.open && document.activeElement === button;
            })()
          `), true, screen + ' mobile navigation');
        }
        if (previews && ((width === 1440 && screen === '/dashboard.php') || (width === 390 && screen === '/orders.php'))) {
          const shot = await call('Page.captureScreenshot', {format: 'png'});
          fs.writeFileSync(path.join(previews, 'partnerhub-' + width + '.png'), Buffer.from(shot.data, 'base64'));
        }
      }
      assert.deepEqual(failures, [], width + 'px screen checks');
      console.log('PASS ' + screens.length + ' screens at ' + width + 'px');
    }
  } finally {
    socket.close();
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
