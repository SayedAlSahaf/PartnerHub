const {test} = require('node:test');
const assert = require('node:assert/strict');
const {parseOrderText, matchOrderItem} = require('../public/order-paste');

test('preserves label-like words inside an address and product name', () => {
  const order = parseOrderText([
    'Name: Amina',
    'Address: House 7, Mobile Tower Road',
    'Phone: 01700000000',
    'Product: Free Size Cap',
    'Quantity: 2',
    'COD: 1,200 + 80 = 1,280',
    '✅ Confirmed',
  ].join('\n'));

  assert.deepEqual(order.fields, {
    customer_name: 'Amina', address: 'House 7, Mobile Tower Road',
    phone: '01700000000', cod_amount: '1280.00',
  });
  assert.deepEqual(order.items, [{product: 'Free Size Cap', quantity: '2'}]);
  const variant = {sku: 'CAP-BLACK', product: 'Free Size Cap', colour: 'Black', size: 'Free Size'};
  assert.equal(matchOrderItem(order.items[0], [variant]), variant);
});

test('accepts bare Bangla line labels and punctuated inline labels', () => {
  const order = parseOrderText([
    '✅ নাম আমিনা',
    'ঠিকানা: বাড়ি ৭, এলাকা: ধানমন্ডি, জেলা: ঢাকা',
    'মোবাইল: +৮৮০১৭০০০০০০০০',
    'পণ্য: Polo Black, সাইজ: XL, পরিমাণ: ২',
    'মোট: ১২০০ + ৮০',
  ].join('\r\n'));

  assert.deepEqual(order.fields, {
    customer_name: 'আমিনা', address: 'বাড়ি 7, ধানমন্ডি, ঢাকা',
    phone: '01700000000', cod_amount: '1280.00',
  });
  assert.deepEqual(order.items, [{product: 'Polo Black', size: 'XL', quantity: '2'}]);
});
