function parseOrderText(raw) {
  const text = raw.replace(/[০-৯]/g, digit => String('০১২৩৪৫৬৭৮৯'.indexOf(digit)))
    .replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')
    .replace(/^[ \t]*(?:[✅✔️]+[ \t]*)?confirmed[ \t]*[✅✔️]*[ \t]*$/gimu, '')
    .replace(/^[ \t]*[✅✔️]+[ \t]*/gmu, '');
  const definitions = {
    name: 'customer\\s*name|name|নাম',
    address: 'full\\s*address|address|ঠিকানা',
    district: 'district|জেলা',
    thana: 'thana|upazila|থানা|উপজেলা',
    area: 'area|এলাকা',
    phone: '(?:mobile|phone)(?:\\s*(?:number|no\\.?))?|number|(?:মোবাইল|ফোন)(?:\\s*(?:নাম্বার|নম্বর))?|নাম্বার|নম্বর',
    product: 'products?|items?|প্রোডাক্ট|পণ্য',
    size: 'size|সাইজ',
    quantity: 'qty|quantity|পরিমাণ',
    cod: 'cod(?:\\s*amount)?|total(?:\\s*(?:price|amount))?|টোটাল(?:\\s*প্রাইস)?|মোট(?:\\s*মূল্য)?',
    reference: 'invoice(?:\\s*(?:number|no\\.?))?|reference|ইনভয়েস',
    note: 'notes?|নোট',
  };
  const labels = Object.entries(definitions).map(([key, pattern]) =>
    '(?<' + key + '>' + pattern + ')').join('|');
  // Mid-line labels need punctuation so words in addresses and product names stay intact.
  const pattern = new RegExp('(?:^[ \\t]*|[ \\t;,](?=(?:' + Object.values(definitions).join('|')
    + ')[ \\t]*[:ঃ=.–—-]))(?:' + labels + ')(?:[ \\t]*[:ঃ=.–—-][ \\t]*|[ \\t]+)', 'gimu');
  const matches = [...text.matchAll(pattern)];
  const fields = {};
  const items = [];
  const addressParts = [];
  const sizePattern = /(?:^|\s)(free\s*size|[2-5]xl|x{1,5}l|xs|s|m|l|\d{2})(?=\s|[,;]|$)/i;
  let item = {};
  const finishItem = () => {
    if (item.product || item.size) items.push(item);
    item = {};
  };

  for (const [i, match] of matches.entries()) {
    const key = Object.keys(match.groups).find(label => match.groups[label] !== undefined);
    const value = text.slice(match.index + match[0].length, matches[i + 1]?.index)
      .trim().replace(/[,;]\s*$/, '');
    if (!value) continue;
    if (['address', 'district', 'thana', 'area'].includes(key)) {
      addressParts.push(value);
    } else if (key === 'product') {
      if (item.product) finishItem();
      item.product = value;
    } else if (key === 'size') {
      if (item.size) finishItem();
      const size = value.match(sizePattern);
      item.size = size?.[1] ?? value;
      const tail = size ? value.slice(size.index + size[0].length).trim() : '';
      if (tail && !item.product) item.product = tail;
    } else if (key === 'quantity') {
      const qty = value.match(/^\d+/);
      if (qty) item.quantity = qty[0];
    } else if (key === 'phone') {
      const phone = value.match(/(?:\+?88[\s-]*)?01(?:[\s-]*\d){9}/);
      if (phone) fields.phone = phone[0].replace(/[\s-]/g, '').replace(/^\+?88/, '');
    } else if (key === 'cod') {
      const expression = value.replace(/(\d),(?=\d{3}\b)/g, '$1');
      const terms = expression.match(/\d+(?:\.\d{1,2})?/g) ?? [];
      if (terms.length && (terms.length === 1 || expression.includes('=') || expression.includes('+'))) {
        const amount = expression.includes('=')
          ? Number(terms.at(-1))
          : terms.reduce((total, term) => total + Number(term), 0);
        if (Number.isFinite(amount)) fields.cod_amount = amount.toFixed(2);
      }
    } else {
      fields[key === 'name' ? 'customer_name' : key] = value;
    }
  }
  finishItem();
  if (addressParts.length) fields.address = [...new Set(addressParts)].join(', ');
  return {fields, items};
}

function matchOrderItem(item, catalog) {
  const normalize = value => value.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
  const sizeKey = value => normalize(value).replace(/\s+/g, '').replace(/^([2-5])xl$/, (_, n) => 'x'.repeat(Number(n)) + 'l');
  const query = normalize(item.product ?? '');
  const size = sizeKey(item.size ?? '');
  if (!query) return null;
  const sameProduct = candidate => {
    const words = new Set(normalize(candidate.product + ' ' + candidate.colour).split(' '));
    return normalize(candidate.sku) === query
      || normalize(candidate.product) === query
      || query.split(' ').every(word => words.has(word));
  };
  const matches = catalog.filter(candidate => sameProduct(candidate) && (!size || sizeKey(candidate.size) === size));
  return matches.length === 1 ? matches[0] : null;
}

if (typeof module !== 'undefined') module.exports = {parseOrderText, matchOrderItem};

const orderForm = typeof document !== 'undefined' && document.querySelector('.order-form');
if (orderForm) {
  const catalog = JSON.parse(document.querySelector('#order-catalog').textContent);
  const rows = document.querySelector('#order-item-rows');
  const template = document.querySelector('#order-item-template');
  const sameVariantGroup = (left, right) => left.product === right.product && left.colour === right.colour;
  const groups = catalog.filter((item, i) => catalog.findIndex(other => sameVariantGroup(item, other)) === i);
  function addRow(sku = '', quantity = '1', hint = '') {
    const row = template.content.firstElementChild.cloneNode(true);
    const product = row.querySelector('.order-product');
    const size = row.querySelector('.order-size');
    for (const [index, sample] of groups.entries()) {
      product.add(new Option(sample.product + ' / ' + sample.colour, index));
    }
    function fillSizes(preferred = '') {
      size.replaceChildren(new Option('Select size', ''));
      const group = product.value !== '' && groups[Number(product.value)];
      if (group) for (const item of catalog.filter(v => sameVariantGroup(v, group))) {
        size.add(new Option(item.size + ' (' + item.available + ' available)', item.sku));
      }
      size.value = preferred;
      if (size.selectedIndex < 0) size.value = '';
    }
    const selected = catalog.find(item => item.sku === sku);
    if (selected) product.value = groups.findIndex(item => sameVariantGroup(item, selected));
    fillSizes(sku);
    product.addEventListener('change', () => fillSizes());
    row.querySelector('[name="quantity[]"]').value = quantity;
    row.querySelector('.order-item-hint').textContent = hint;
    row.querySelector('.remove-order-item').addEventListener('click', () => {
      row.remove();
      if (!rows.children.length) addRow();
    });
    rows.append(row);
  }
  const previous = JSON.parse(document.querySelector('#order-previous-items').textContent);
  if (previous.length) previous.forEach(item => addRow(item.sku, item.quantity));
  else addRow();
  document.querySelector('#add-order-item').addEventListener('click', () => addRow());
  document.querySelector('#apply-order-text').addEventListener('click', () => {
    const parsed = parseOrderText(document.querySelector('#order-paste').value);
    const message = document.querySelector('#order-paste-status');
    const draft=readOrder(document.querySelector('#order-paste').value,groups.map(v=>v.product+' '+v.colour));
    if(draft.error){message.textContent=draft.error;return}
    for(const [k,v] of Object.entries({phone:draft.phone,customer_name:draft.name,address:draft.address,cod_amount:draft.cod})){
      if(v!=='' && (!parsed.fields[k] || k==='cod_amount'))parsed.fields[k]=v;
      orderForm.elements.namedItem(k).value='';
    }
    if(!parsed.items.length || (!parsed.items.some(i=>matchOrderItem(i,catalog)) && draft.items.some(i=>i.product)))
      parsed.items=draft.items.map(i=>({product:i.product||i.hint,size:i.size,quantity:i.qty}));
    for (const [name, value] of Object.entries(parsed.fields)) orderForm.elements.namedItem(name).value = value;
    let unmatched = 0;
    if (parsed.items.length) {
      rows.replaceChildren();
      for (const item of parsed.items) {
        const variant = matchOrderItem(item, catalog);
        if (!variant) unmatched++;
        addRow(variant?.sku, item.quantity ?? '1',
          variant ? '' : 'Select a matching variant for: ' + [item.product, item.size].filter(Boolean).join(' / '));
      }
    }
    message.textContent = unmatched ? 'Customer details filled where found. Select the highlighted product variants.'
      : Object.keys(parsed.fields).length || parsed.items.length ? 'Order details filled. Review before saving.'
      : 'No order fields found. Paste a message or fill in the order below.';
  });
}

if (typeof document !== 'undefined') {
  const courierActions = {
    book: 'Booking parcel…',
    check_booking: 'Checking booking…',
    track: 'Fetching tracking…',
  };
  let pending = null;
  document.addEventListener('submit', event => {
    if (pending) {
      event.preventDefault();
      return;
    }
    const button = event.submitter;
    const message = button?.name === 'action' && courierActions[button.value];
    if (!message) return;
    pending = {button, text: button.textContent};
    button.textContent = message;
    button.setAttribute('aria-disabled', 'true');
    document.querySelector('#courier-progress').textContent = message;
  });
  window.addEventListener('pageshow', () => {
    if (!pending) return;
    pending.button.textContent = pending.text;
    pending.button.removeAttribute('aria-disabled');
    document.querySelector('#courier-progress').textContent = '';
    pending = null;
  });
}

const mobile=typeof document!=='undefined' && document.querySelector('.order-form [name=phone]');
if(mobile){
 const hint=document.createElement('a');mobile.after(hint);
 let ticket=0;
 async function check(){
  const n=++ticket;hint.textContent='';hint.removeAttribute('href');
  if(mobile.value.length<11)return;
  try{
   const res=await fetch('customers.php?lookup=1',{method:'POST',body:new URLSearchParams({phone:mobile.value,csrf:mobile.form.elements.csrf.value})});
   const c=await res.json();
   if(n===ticket&&c){hint.href='customers.php?id='+c.id;hint.target='_blank';hint.textContent=c.customer_name+' · '+c.placed+' previous orders · View history ↗'}
  }catch{}
 }
 mobile.addEventListener('change',check);
 document.querySelector('#apply-order-text').addEventListener('click',check);
}
