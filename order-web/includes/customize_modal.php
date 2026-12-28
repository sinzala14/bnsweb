<?php
/**
 * Shared Meal Customization Modal (Sizes: Small/Medium/Large + Toppings/Add-ons).
 * Requires window.MENU_ITEMS_MAP[itemId] = { id, name, description, price, sizes: [{name, price}], addons: [{name, price}] }
 * and addToCart(menuItemId, itemName, forceSwitch, options).
 */
?>
<style>
  .custom-modal-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.56);
    backdrop-filter: blur(4px);
    -webkit-backdrop-filter: blur(4px);
    display: none;
    align-items: flex-end;
    justify-content: center;
    z-index: 900;
    padding: 12px;
  }
  .custom-modal-backdrop.open { display: flex; }
  @media (min-width: 640px) {
    .custom-modal-backdrop { align-items: center; }
  }
  .custom-modal {
    background: #FFFFFF;
    width: 100%;
    max-width: 460px;
    max-height: 86vh;
    overflow-y: auto;
    border-radius: 22px;
    padding: 20px;
    box-shadow: 0 24px 60px rgba(15, 23, 42, 0.28);
  }
  .custom-modal-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 14px;
  }
  .custom-modal-head h3 {
    margin: 0;
    font-size: 18px;
    color: var(--blue-dark);
  }
  .custom-section-title {
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--muted);
    margin: 14px 0 8px;
  }
  .size-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(110px, 1fr));
    gap: 8px;
  }
  .size-pill {
    border: 1.5px solid var(--line);
    border-radius: 14px;
    padding: 10px 12px;
    cursor: pointer;
    display: flex;
    flex-direction: column;
    gap: 3px;
    transition: all 0.15s ease;
    background: #FFFFFF;
  }
  .size-pill.selected {
    border-color: var(--orange);
    background: #FFF7ED;
    box-shadow: 0 0 0 2px rgba(249, 115, 22, 0.16);
  }
  .size-pill input { display: none; }
  .size-pill-name { font-weight: 700; font-size: 14px; color: var(--blue-dark); }
  .size-pill-price { font-weight: 800; font-size: 13px; color: var(--orange); }
  .addon-list { display: grid; gap: 8px; }
  .addon-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 10px 12px;
    border: 1.5px solid var(--line);
    border-radius: 12px;
    cursor: pointer;
    background: #FFFFFF;
  }
  .addon-item.checked {
    border-color: var(--blue);
    background: #EFF6FF;
  }
  .addon-item-left {
    display: flex;
    align-items: center;
    gap: 10px;
    font-weight: 600;
    font-size: 14px;
    color: var(--ink);
  }
  .addon-item-left input {
    width: 18px;
    height: 18px;
    accent-color: var(--blue);
    margin: 0;
  }
  .addon-item-price {
    font-weight: 700;
    font-size: 13px;
    color: var(--blue-dark);
    white-space: nowrap;
  }
  .custom-modal-footer {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-top: 18px;
    padding-top: 14px;
    border-top: 1px solid var(--line);
  }
</style>

<div class="custom-modal-backdrop" id="customModalBackdrop" onclick="if(event.target===this) closeCustomizeModal()">
  <div class="custom-modal" role="dialog" aria-modal="true" aria-labelledby="customModalTitle">
    <div class="custom-modal-head">
      <div>
        <h3 id="customModalTitle">Customize Meal</h3>
        <div class="subtle" id="customModalDesc" style="margin-top:3px;"></div>
      </div>
      <button type="button" class="icon-btn" onclick="closeCustomizeModal()" aria-label="Close">
        <svg class="ico" viewBox="0 0 24 24"><path d="M18 6L6 18M6 6l12 12"/></svg>
      </button>
    </div>

    <div id="customSizesBlock" style="display:none;">
      <div class="custom-section-title">Choose Size *</div>
      <div class="size-grid" id="customSizesGrid"></div>
    </div>

    <div id="customAddonsBlock" style="display:none;">
      <div class="custom-section-title">Add Toppings / Extras (optional)</div>
      <div class="addon-list" id="customAddonsList"></div>
    </div>

    <div class="custom-modal-footer">
      <div class="qty-ctrl">
        <button type="button" class="qty-btn" onclick="stepCustomQty(-1)">-</button>
        <span id="customQtyVal">1</span>
        <button type="button" class="qty-btn" onclick="stepCustomQty(1)">+</button>
      </div>
      <button type="button" class="btn" style="flex:1;" id="customConfirmBtn" onclick="confirmCustomizeAdd()">
        Add to Cart &middot; K0.00
      </button>
    </div>
  </div>
</div>

<script>
  let _customItem = null;
  let _customSelectedSize = null;
  let _customSelectedAddons = new Set();
  let _customQty = 1;

  function handleAddClick(menuItemId, fallbackName) {
    const item = (window.MENU_ITEMS_MAP || {})[menuItemId];
    if (item && ((item.sizes && item.sizes.length > 0) || (item.addons && item.addons.length > 0))) {
      openCustomizeModal(item);
      return;
    }
    addToCart(menuItemId, fallbackName || (item ? item.name : 'Item'));
  }

  function openCustomizeModal(item) {
    _customItem = item;
    _customSelectedSize = (item.sizes && item.sizes.length > 0) ? item.sizes[0].name : null;
    _customSelectedAddons = new Set();
    _customQty = 1;

    document.getElementById('customModalTitle').textContent = item.name;
    const descEl = document.getElementById('customModalDesc');
    descEl.textContent = item.description || '';
    descEl.style.display = item.description ? 'block' : 'none';
    document.getElementById('customQtyVal').textContent = '1';

    const sizesBlock = document.getElementById('customSizesBlock');
    const sizesGrid = document.getElementById('customSizesGrid');
    sizesGrid.innerHTML = '';
    if (item.sizes && item.sizes.length > 0) {
      sizesBlock.style.display = 'block';
      item.sizes.forEach((sz, idx) => {
        const lbl = document.createElement('label');
        lbl.className = 'size-pill' + (idx === 0 ? ' selected' : '');
        lbl.innerHTML =
          `<input type="radio" name="custom_size" value="${escapeAttr(sz.name)}" ${idx === 0 ? 'checked' : ''}>` +
          `<span class="size-pill-name">${escapeHtml(sz.name)}</span>` +
          `<span class="size-pill-price">K${Number(sz.price).toFixed(2)}</span>`;
        lbl.addEventListener('click', () => {
          _customSelectedSize = sz.name;
          sizesGrid.querySelectorAll('.size-pill').forEach((el) => el.classList.remove('selected'));
          lbl.classList.add('selected');
          updateCustomPrice();
        });
        sizesGrid.appendChild(lbl);
      });
    } else {
      sizesBlock.style.display = 'none';
    }

    const addonsBlock = document.getElementById('customAddonsBlock');
    const addonsList = document.getElementById('customAddonsList');
    addonsList.innerHTML = '';
    if (item.addons && item.addons.length > 0) {
      addonsBlock.style.display = 'block';
      item.addons.forEach((ad) => {
        const lbl = document.createElement('label');
        lbl.className = 'addon-item';
        const priceTxt = Number(ad.price) > 0 ? `+K${Number(ad.price).toFixed(2)}` : 'Free';
        lbl.innerHTML =
          `<span class="addon-item-left"><input type="checkbox" value="${escapeAttr(ad.name)}"><span>${escapeHtml(ad.name)}</span></span>` +
          `<span class="addon-item-price">${priceTxt}</span>`;
        const cb = lbl.querySelector('input');
        cb.addEventListener('change', () => {
          if (cb.checked) {
            _customSelectedAddons.add(ad.name);
            lbl.classList.add('checked');
          } else {
            _customSelectedAddons.delete(ad.name);
            lbl.classList.remove('checked');
          }
          updateCustomPrice();
        });
        addonsList.appendChild(lbl);
      });
    } else {
      addonsBlock.style.display = 'none';
    }

    updateCustomPrice();
    document.getElementById('customModalBackdrop').classList.add('open');
  }

  function closeCustomizeModal() {
    document.getElementById('customModalBackdrop').classList.remove('open');
  }

  function stepCustomQty(delta) {
    _customQty = Math.max(1, Math.min(25, _customQty + delta));
    document.getElementById('customQtyVal').textContent = String(_customQty);
    updateCustomPrice();
  }

  function updateCustomPrice() {
    if (!_customItem) return;
    let unit = Number(_customItem.price) || 0;
    if (_customSelectedSize && _customItem.sizes) {
      const found = _customItem.sizes.find((s) => s.name === _customSelectedSize);
      if (found) unit = Number(found.price) || 0;
    }
    if (_customItem.addons) {
      _customItem.addons.forEach((ad) => {
        if (_customSelectedAddons.has(ad.name)) {
          unit += Number(ad.price) || 0;
        }
      });
    }
    const total = unit * _customQty;
    document.getElementById('customConfirmBtn').textContent = `Add to Cart · K${total.toFixed(2)}`;
  }

  async function confirmCustomizeAdd() {
    if (!_customItem) return;
    const item = _customItem;
    const opts = {
      qty: _customQty,
      selected_size: _customSelectedSize,
      selected_addons: Array.from(_customSelectedAddons),
    };
    const label = item.name + (_customSelectedSize ? ` (${_customSelectedSize})` : '');
    closeCustomizeModal();
    await addToCart(item.id, label, false, opts);
  }

  function escapeHtml(str) {
    return String(str).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }
  function escapeAttr(str) {
    return escapeHtml(str);
  }
</script>
