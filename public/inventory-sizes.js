const colours = document.querySelector('#stock-colours');
if (colours) {
  const colourTemplate = colours.firstElementChild.cloneNode(true);
  const sizeTemplate = colourTemplate.querySelector('.stock-size-row').cloneNode(true);
  const addColour = document.querySelector('#add-stock-colour');
  const total = document.querySelector('#stock-total');
  let nextIndex = colours.children.length;

  function newSize(index, size = '') {
    const row = sizeTemplate.cloneNode(true);
    for (const input of row.querySelectorAll('input')) {
      const field = input.name.split('[')[0];
      input.name = field + '[' + index + '][]';
      input.value = field === 'size' ? size : input.type === 'number' ? '0' : '';
    }
    return row;
  }

  function refreshTotals() {
    const sizeCount = colours.querySelectorAll('.stock-size-row').length;
    let count = 0;
    for (const group of colours.children) {
      let units = 0;
      for (const input of group.querySelectorAll('input[name^="opening["]')) {
        if (input.validity.valid) units += Number(input.value);
      }
      group.querySelector('output').textContent = units + ' units in this colour';
      group.querySelector('[data-remove-colour]').disabled = colours.children.length === 1;
      group.querySelector('[data-add-size]').disabled = sizeCount >= 40;
      const sizeRows = group.querySelectorAll('[data-remove-size]');
      for (const button of sizeRows) button.disabled = sizeRows.length === 1;
      count += units;
    }
    addColour.disabled = colours.children.length >= 20 || sizeCount + 3 > 40;
    total.textContent = count + ' units across all colours';
  }

  addColour.addEventListener('click', () => {
    const group = colourTemplate.cloneNode(true);
    const input = group.querySelector('input[name^="colour["]');
    const index = nextIndex++;
    input.name = 'colour[' + index + ']';
    input.value = '';
    group.querySelector('.stock-size-rows').replaceChildren(...['M', 'L', 'XL'].map(size => newSize(index, size)));
    colours.append(group);
    refreshTotals();
    input.focus();
  });

  colours.addEventListener('click', event => {
    const button = event.target.closest('button');
    const group = button?.closest('.stock-colour');
    if (!group) return;
    if (button.matches('[data-remove-colour]') && colours.children.length > 1) {
      group.remove();
      addColour.focus();
    } else if (button.matches('[data-remove-size]') && group.querySelectorAll('.stock-size-row').length > 1) {
      button.closest('.stock-size-row').remove();
      group.querySelector('[data-add-size]').focus();
    } else if (button.matches('[data-add-size]') && colours.querySelectorAll('.stock-size-row').length < 40) {
      const index = group.querySelector('input[name^="colour["]').name.split('[')[1].split(']')[0];
      const row = newSize(index);
      group.querySelector('.stock-size-rows').append(row);
      row.querySelector('input').focus();
    }
    refreshTotals();
  });

  colours.addEventListener('input', refreshTotals);
  refreshTotals();
}

const stockSearch = document.querySelector('#stock-search');
if (stockSearch) {
  const stockFilter = document.querySelector('#stock-filter');
  const products = document.querySelectorAll('[data-stock-product]');
  const emptyState = document.querySelector('#stock-no-match');
  function filterProducts() {
    const query = stockSearch.value.trim().toLocaleLowerCase();
    let visible = 0;
    for (const product of products) {
      const matchesName = product.dataset.stockProduct.toLocaleLowerCase().includes(query);
      const matchesStock = !stockFilter.value || product.querySelector('[data-stock-status="' + stockFilter.value + '"]');
      product.hidden = !(matchesName && matchesStock);
      if (!product.hidden) visible++;
    }
    emptyState.hidden = visible > 0;
  }
  stockSearch.addEventListener('input', filterProducts);
  stockFilter.addEventListener('change', filterProducts);
}

