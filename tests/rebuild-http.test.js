const {test} = require('node:test');
const assert = require('node:assert/strict');
const net = require('node:net');
const https = require('node:https');
const fs = require('node:fs');
const path = require('node:path');
const {createHmac, randomBytes} = require('node:crypto');

const base = process.env.PH_TEST_URL;
const websiteToken = process.env.PH_TEST_WEBSITE_TOKEN;
const telegramToken = process.env.PH_TEST_TELEGRAM_TOKEN;

function session() {
  let cookie = '';
  return async (path, settings = {}) => {
    const response = await fetch(base + path, {
      ...settings, redirect: 'manual',
      headers: {...settings.headers, ...(cookie ? {cookie} : {})},
    });
    cookie = response.headers.get('set-cookie')?.split(';')[0] ?? cookie;
    return {status: response.status, location: response.headers.get('location'), body: await response.text()};
  };
}

const csrf = html => html.match(/name="csrf" value="([a-f0-9]{64})"/)?.[1];
const form = (token, data) => ({method: 'POST', body: new URLSearchParams({csrf: token, ...data})});

function mockMailer(messages) {
  return net.createServer(socket => {
    socket.write('220 local test SMTP\r\n');
    let pending = '';
    let body = null;
    socket.on('data', chunk => {
      pending += chunk;
      let end;
      while ((end = pending.indexOf('\r\n')) >= 0) {
        const line = pending.slice(0, end);
        pending = pending.slice(end + 2);
        if (body !== null) {
          if (line === '.') {
            messages.push(body.join('\n'));
            body = null;
            socket.write('250 queued\r\n');
          } else body.push(line);
        } else if (line === 'DATA') {
          body = [];
          socket.write('354 send message\r\n');
        } else if (line === 'QUIT') socket.end('221 closed\r\n');
        else socket.write('250 ok\r\n');
      }
    });
  });
}

test('private staff, storefront and Telegram requests on the MySQL fixture', {skip: !base}, async () => {
  assert.match(base, /^http:\/\/127\.0\.0\.1:\d+$/);
  assert.ok(websiteToken && telegramToken, 'Use configured fixture API tokens.');
  const messages = [];
  const mailer = mockMailer(messages);
  await new Promise((resolve, reject) => mailer.once('error', reject).listen(12525, '127.0.0.1', resolve));
  try {
    const guest = session();
    assert.equal((await guest('/orders.php')).location, 'login.php');
    const owner = session();
    const login = await owner('/login.php');
    assert.equal((await owner('/login.php', form(csrf(login.body), {
      email: 'owner@example.test', password: 'LocalFixturePassword!',
    }))).location, 'dashboard.php');

    const staff = await owner('/staff.php');
    assert.equal(staff.status, 200);
    const email = 'http-fixture-' + Date.now() + '@example.test';
    const invite = await owner('/staff.php', form(csrf(staff.body), {email, name: 'HTTP Finance', role: 'finance'}));
    assert.match(invite.body, /Invitation sent/);
    assert.equal(messages.length, 1);
    const invitation = messages[0].match(/set=1#([a-f0-9]{64})/)[1];
    const setPassword = await guest('/password.php?set=1');
    assert.equal((await guest('/password.php?set=1', form(csrf(setPassword.body), {
      token: invitation, password: 'HTTPFixturePassword1!',
    }))).location, 'login.php?password=updated');
    assert.match((await guest('/password.php?set=1', form(csrf((await guest('/password.php?set=1')).body), {
      token: invitation, password: 'HTTPFixturePassword2!',
    }))).body, /already been used/);
    const finance = session();
    assert.equal((await finance('/login.php', form(csrf((await finance('/login.php')).body), {
      email, password: 'HTTPFixturePassword1!',
    }))).location, 'dashboard.php');
    assert.equal((await finance('/staff.php')).status, 403);
    assert.equal((await finance('/integrations.php')).status, 403);
    assert.equal((await finance('/integrations.php', form(csrf((await finance('/orders.php')).body), {action: 'test'}))).status, 403);

    const forgot = await guest('/password.php?forgot=1');
    assert.match((await guest('/password.php?forgot=1', form(csrf(forgot.body), {email}))).body, /check your inbox/);
    assert.equal(messages.length, 2);
    const reset = messages[1].match(/set=1#([a-f0-9]{64})/)[1];
    assert.equal((await guest('/password.php?set=1', form(csrf((await guest('/password.php?set=1')).body), {
      token: reset, password: 'HTTPFixturePassword2!',
    }))).location, 'login.php?password=updated');
    assert.equal((await guest('/login.php', form(csrf((await guest('/login.php')).body), {
      email, password: 'HTTPFixturePassword2!',
    }))).location, 'dashboard.php');

    const input = {reference: 'HTTP-' + Date.now(), customer_name: 'Test Customer', phone: '01700000000',
      address: 'Sample address', cod_amount: '500.00', items: [{sku: 'TEST-M', quantity: 1}]};
    const postWebsite = (order, token = websiteToken) => guest('/api/website-orders.php', {
      method: 'POST', headers: {'content-type': 'application/json', authorization: 'Bearer ' + token},
      body: JSON.stringify(order),
    });
    assert.equal((await postWebsite(input, 'wrong')).status, 401);
    const incoming = await postWebsite(input);
    assert.equal(incoming.status, 200);
    const order = JSON.parse(incoming.body);
    assert.deepEqual(JSON.parse((await postWebsite(input)).body), order);
    const rejected = await postWebsite({...input, items: [{sku: 'UNKNOWN', quantity: 1}]});
    assert.equal(rejected.status, 422);
    const attemptId = JSON.parse(rejected.body).attempt_id;
    assert.ok(Number.isInteger(attemptId));
    const history = await owner('/integrations.php');
    assert.match(history.body, /Unmatched SKU/);
    assert.match((await owner('/integrations.php', form(csrf(history.body), {
      action: 'review_import', import_id: attemptId,
    }))).body, /Import marked reviewed/i);
    const detail = await finance('/orders.php?order=' + order.order_id);
    const confirm = () => finance('/orders.php', form(csrf(detail.body), {action: 'confirm', order_id: order.order_id}));
    assert.equal((await confirm()).status, 303);
    assert.match((await confirm()).body, /unavailable for the current order status/);
    assert.equal((await finance('/orders.php', form(csrf(detail.body), {
      action: 'cancel', order_id: order.order_id,
    }))).status, 303);

    const config = await owner('/integrations.php');
    const integration = csrf(config.body);
    assert.match((await owner('/integrations.php', form(integration, {
      action: 'telegram_alias', alias: 'cash', account_id: 1,
    }))).body, /Telegram account alias saved/);
    assert.match((await owner('/integrations.php', form(integration, {
      action: 'telegram_staff', telegram_id: 10001, user_id: 1,
    }))).body, /Telegram approval saved/);
    const update = {update_id: Date.now(), message: {from: {id: 10001}, chat: {id: 10001, type: 'private'}, text: 'income 25 cash'}};
    const postTelegram = (value, token = telegramToken) => guest('/api/telegram.php', {
      method: 'POST', headers: {'content-type': 'application/json', 'X-Telegram-Bot-Api-Secret-Token': token}, body: JSON.stringify(value),
    });
    assert.equal((await postTelegram(update, 'wrong')).status, 401);
    const posted = await postTelegram(update);
    assert.equal(posted.status, 200);
    assert.match(JSON.parse(posted.body).text, /BDT 25.00 in Test cash/);
    assert.equal((await postTelegram(update)).body, posted.body);
    update.update_id++;
    update.message.text = 'expense 10 unknown';
    assert.match(JSON.parse((await postTelegram(update)).body).text, /Which account/);
    assert.match((await owner('/integrations.php')).body, /Which account/);
  } finally {
    await new Promise(resolve => mailer.close(resolve));
  }
});

test('parcel recovery, tracking and a signed webhook retry over simulated HTTPS', {skip: !process.env.PH_TEST_TLS_DIR}, async () => {
  assert.match(base, /^http:\/\/127\.0\.0\.1:\d+$/);
  const dir = process.env.PH_TEST_TLS_DIR;
  const courier = process.env.PH_TEST_COURIER_TOKEN;
  const outbound = process.env.PH_TEST_OUTBOUND_TOKEN;
  const parcel = '99' + Date.now();
  let bookingAttempts = 0;
  let deliveryAttempts = 0;
  let deliveryId;
  let mockError;
  const mock = https.createServer({
    key: fs.readFileSync(path.join(dir, 'key.pem')),
    cert: fs.readFileSync(path.join(dir, 'cert.pem')),
  }, async (req, res) => {
    try {
      let body = '';
      for await (const chunk of req) body += chunk;
      const data = JSON.parse(body);
      if (req.url === '/storefront') {
        const timestamp = req.headers['x-partnerhub-timestamp'];
        assert.equal(req.headers['x-partnerhub-signature'], createHmac('sha256', outbound).update(timestamp + '.' + body).digest('hex'));
        assert.match(data.type, /^(order|inventory)\.changed$/);
        deliveryId ??= data.id;
        assert.equal(data.id, deliveryId);
        deliveryAttempts++;
        res.writeHead(deliveryAttempts === 1 ? 503 : 204).end();
        return;
      }
      assert.equal(data.token, courier);
      if (data.action === 'test' || data.action === 'configure') {
        res.end(JSON.stringify({ok: true}));
      } else if (data.action === 'tracking') {
        assert.equal(data.parcel_id, parcel);
        res.end(JSON.stringify({ok: true, parcel_id: parcel, delivery_status: 'delivered'}));
      } else if (data.status_only) {
        assert.equal(bookingAttempts, 1);
        res.end(JSON.stringify({ok: true, booking_key: data.booking_key, parcel_id: parcel}));
      } else {
        bookingAttempts++;
        assert.equal(bookingAttempts, 1);
        res.destroy();
      }
    } catch (error) {
      mockError = error;
      res.writeHead(500).end();
    }
  });
  await new Promise((resolve, reject) => mock.once('error', reject).listen(18443, '127.0.0.1', resolve));
  try {
    const owner = session();
    assert.equal((await owner('/login.php', form(csrf((await owner('/login.php')).body), {
      email: 'owner@example.test', password: 'LocalFixturePassword!',
    }))).location, 'dashboard.php');
    const integrations = await owner('/integrations.php');
    assert.match((await owner('/integrations.php', form(csrf(integrations.body), {action: 'test'}))).body, /Steadfast accepted/);
    assert.match((await owner('/integrations.php', form(csrf(integrations.body), {
      action: 'configure_steadfast', api_key: 'test-staged-key', secret_key: 'test-staged-secret',
    }))).body, /credentials verified and saved/);

    const orderForm = await owner('/orders.php');
    const create = await owner('/orders.php', form(csrf(orderForm.body), {
      action: 'create', channel: 'social', reference: 'Manual-HTTP-' + Date.now(),
      customer_name: 'Test Customer', phone: '01700000000', address: 'Sample address',
      cod_amount: '500.00', 'sku[]': 'TEST-M', 'quantity[]': 1,
    }));
    assert.equal(create.status, 303);
    const orderUrl = '/' + create.location;
    const orderId = new URLSearchParams(create.location.split('?')[1]).get('order');
    const action = async (name, data = {}) => owner('/orders.php', form(csrf((await owner(orderUrl)).body), {
      action: name, order_id: orderId, ...data,
    }));
    assert.match((await action('book')).body, /booking could not be verified/);
    assert.match((await action('book')).body, /Only a ready order/);
    assert.equal(bookingAttempts, 1);
    assert.equal((await action('check_booking')).status, 303);
    assert.match((await owner(orderUrl)).body, new RegExp(parcel));
    assert.equal((await action('track')).status, 303);
    assert.match((await owner(orderUrl)).body, /delivered/);
    assert.equal((await action('settlement', {
      settlement_reference: 'Mock statement', collected: '450', fees: '20', settled: '420', settled_on: '2025-01-01',
    })).status, 303);
    assert.match((await owner(orderUrl)).body, /Settlement mismatch/);
    const correction = {settlement_reference: 'Mock statement corrected', collected: '500', fees: '20',
      settled: '480', settled_on: '2025-01-01', revision: 1};
    assert.equal((await action('settlement', correction)).status, 303);
    assert.doesNotMatch((await owner(orderUrl)).body, /Settlement mismatch/);
    assert.match((await action('settlement', {...correction, settled: '479'})).body, /The settlement changed/);
    assert.equal((await action('receive_return', {
      return_key: randomBytes(16).toString('hex'), variant_id: 1, quantity: 1, disposition: 'sellable',
    })).status, 303);

    const pending = await owner('/integrations.php');
    const id = pending.body.match(/name="delivery_id" value="(\d+)"/)[1];
    assert.match((await owner('/integrations.php', form(csrf(pending.body), {action: 'send', delivery_id: id}))).body, /HTTP 503/);
    assert.match((await owner('/integrations.php', form(csrf(pending.body), {action: 'send', delivery_id: id}))).body, /Storefront accepted/);
    assert.equal(deliveryAttempts, 2);
    assert.ifError(mockError);
  } finally {
    await new Promise(resolve => mock.close(resolve));
  }
});
