(function () {
  const barcodeByName = new Map();
  const barcodeById = new Map();

  function indexItems(node) {
    if (!node || typeof node !== 'object') return;
    if (Array.isArray(node)) {
      node.forEach(indexItems);
      return;
    }
    if (typeof node.name === 'string' && typeof node.barcode === 'string' && node.barcode.trim() !== '') {
      barcodeByName.set(node.name.trim(), node.barcode.trim());
      if (node.id !== undefined && node.id !== null) {
        barcodeById.set(String(node.id), node.barcode.trim());
      }
    }
    Object.values(node).forEach(indexItems);
  }

  // Intercept fetch() responses
  const origFetch = window.fetch;
  window.fetch = async function (...args) {
    const res = await origFetch.apply(this, args);
    try {
      const url = typeof args[0] === 'string' ? args[0] : (args[0]?.url || '');
      if (url.includes('/apps/pantry/')) {
        res.clone().json().then(indexItems).catch(() => {});
      }
    } catch (_) {}
    return res;
  };

  // Intercept XMLHttpRequest responses (axios / Nextcloud client)
  const origOpen = XMLHttpRequest.prototype.open;
  const origSend = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.open = function (method, url, ...rest) {
    this._pantryUrl = String(url || '');
    return origOpen.apply(this, [method, url, ...rest]);
  };
  XMLHttpRequest.prototype.send = function (...args) {
    this.addEventListener('load', function () {
      try {
        if (this._pantryUrl && this._pantryUrl.includes('/apps/pantry/')) {
          indexItems(JSON.parse(this.responseText));
        }
      } catch (_) {}
    });
    return origSend.apply(this, args);
  };

  // Watch for item modal opening in the DOM
  function injectBarcodeBadge() {
    const modals = document.querySelectorAll('.modal-container, .oc-dialog, [role="dialog"]');
    modals.forEach((modal) => {
      if (modal.querySelector('.pantry-barcode-badge')) return;

      let matchedBarcode = null;

      // Match by input value or heading text inside the modal
      const inputs = modal.querySelectorAll('input[type="text"], input:not([type])');
      for (const inp of inputs) {
        const val = (inp.value || '').trim();
        if (val && barcodeByName.has(val)) {
          matchedBarcode = barcodeByName.get(val);
          break;
        }
      }

      if (!matchedBarcode) {
        const headings = modal.querySelectorAll('h1, h2, h3, .modal-header__title, .app-sidebar__header');
        for (const h of headings) {
          const txt = (h.textContent || '').trim();
          if (txt && barcodeByName.has(txt)) {
            matchedBarcode = barcodeByName.get(txt);
            break;
          }
        }
      }

      if (!matchedBarcode) return;

      const badge = document.createElement('div');
      badge.className = 'pantry-barcode-badge';
      badge.style.cssText = [
        'display: inline-flex',
        'align-items: center',
        'gap: 6px',
        'margin: 8px 0 12px 0',
        'padding: 4px 10px',
        'border-radius: 6px',
        'font-size: 13px',
        'font-family: monospace',
        'background: var(--color-background-dark, #f0f0f0)',
        'color: var(--color-main-text, #222)',
        'border: 1px solid var(--color-border, #ddd)',
      ].join(';');
      badge.textContent = 'Barcode: ' + matchedBarcode;

      const target =
        modal.querySelector('.modal-container__content, .modal-body, [role="dialog"] > div') || modal;
      target.insertBefore(badge, target.firstChild);
    });
  }

  const observer = new MutationObserver(() => injectBarcodeBadge());
  observer.observe(document.documentElement, { childList: true, subtree: true });
})();
