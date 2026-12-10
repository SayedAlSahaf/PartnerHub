const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync(require.resolve('../scripts/steadfast-bridge.gs'), 'utf8');
const token = 'test-bridge-token-for-simulated-responses';
const booking = {
  booking_key: 'PH-ORDER-12', invoice: 'PH-ORDER-12', recipient_name: 'Test Customer',
  recipient_phone: '01700000000', recipient_address: 'Sample address', cod_amount: '500.00',
};

function bridge(fetcher) {
  const store = new Map([
    ['PH_PARCEL_BRIDGE_TOKEN', token],
    ['STEADFAST_API_URL', 'https://portal.packzy.com/api/v1/create_order'],
    ['STEADFAST_API_KEY', 'test-api-key'],
    ['STEADFAST_SECRET_KEY', 'test-secret-key'],
  ]);
  const properties = {
    getProperty: key => store.get(key),
    setProperty: (key, value) => store.set(key, value),
    setProperties: pairs => Object.entries(pairs).forEach(([key, value]) => store.set(key, value)),
  };
  const vmContext = vm.createContext({
    PropertiesService: {getScriptProperties: () => properties},
    LockService: {getScriptLock: () => ({waitLock() {}, releaseLock() {}})},
    UrlFetchApp: {fetch: fetcher},
    ContentService: {createTextOutput: output => ({setMimeType: () => output}), MimeType: {JSON: 'json'}},
  });
  vm.runInContext(source, vmContext);
  return payload => JSON.parse(vmContext.doPost({postData: {contents: JSON.stringify({token, ...payload})}}));
}

const response = data => ({getResponseCode: () => 200, getContentText: () => JSON.stringify(data)});

test('successful booking is cached and recovery returns the same parcel', () => {
  let calls = 0;
  const send = bridge((url, request) => {
    calls++;
    assert.match(url, /\/create_order$/);
    assert.equal(JSON.parse(request.payload).invoice, booking.invoice);
    return response({status: 200, consignment: {consignment_id: 1234}});
  });
  const first = send(booking);
  assert.equal(first.parcel_id, '1234');
  assert.deepEqual(send(booking), first);
  assert.deepEqual(send({...booking, status_only: true}), first);
  assert.equal(calls, 1);
});

test('timeout keeps marker and prevents a second create-order request', () => {
  let calls = 0;
  const send = bridge(() => { calls++; throw new Error('Simulated timeout'); });
  assert.equal(send(booking).code, 'check_courier');
  assert.equal(send({...booking, status_only: true}).code, 'check_courier');
  assert.equal(send(booking).code, 'check_courier');
  assert.equal(calls, 1);
});

test('owner credential validation and tracking use read-only courier endpoints', () => {
  const send = bridge((url, request) => {
    assert.equal(request.method, 'get');
    if (url.endsWith('/get_balance')) {
      return response({status: request.headers['Api-Key'] === 'invalid' ? 401 : 200, current_balance: 900});
    }
    assert.match(url, /\/status_by_cid\/1234$/);
    assert.equal(request.headers['Api-Key'], 'new-key');
    return response({status: 200, delivery_status: 'delivered'});
  });
  assert.deepEqual(send({action: 'test'}), {ok: true});
  assert.deepEqual(send({action: 'configure', api_key: 'invalid', secret_key: 'invalid'}), {ok: false});
  assert.deepEqual(send({action: 'configure', api_key: 'new-key', secret_key: 'new-secret'}), {ok: true});
  assert.deepEqual(send({action: 'tracking', parcel_id: '1234'}), {ok: true, parcel_id: '1234', delivery_status: 'delivered'});
});
