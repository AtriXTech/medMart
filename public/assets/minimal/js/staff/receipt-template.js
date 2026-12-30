/*
  Shared invoice/receipt renderer.
  Included by BOTH pos.blade.php and order-details.blade.php (loaded before
  pos.js / order-details.js) so the invoice layout lives in one place.

  The receipt adapts to the width it is rendered in (58mm roll, 80mm roll,
  A4/A5 sheet, on-screen preview) using CSS container queries.

  Usage:
    const pharmacy = await MedMartReceipt.loadPharmacy();
    const html = MedMartReceipt.render({
      pharmacy,
      invoiceId: sale.id,
      cashierName: MedMartReceipt.getCashierName(),
      customerName: sale.customer_name,     // optional
      date: sale.created_at,
      items: [{ name, qty, rate, amount }, ...],
      subtotal: sale.subtotal,
      discountTotal: sale.discount_total,   // optional, shown only if > 0
      total: sale.total,
      paymentMethod: sale.payment_method,   // optional
      status: sale.status,                  // optional
    });
    receiptContentEl.innerHTML = html;

    // Share the rendered receipt as a PNG (share sheet, or download fallback):
    await MedMartReceipt.share(receiptContentEl, 'receipt-123.png');
*/

window.MedMartReceipt = (function () {
  const DEFAULT_PHARMACY = { name: 'MedMart Pharmacy', address: '', phone: '' };
  const currencyFormatter = new Intl.NumberFormat();
  let pharmacyPromise = null;

  // Injected once. Scales the receipt to the width of whatever it is rendered in
  // (58mm roll, 80mm roll, A4/A5 sheet, on-screen preview).
  function injectStyles() {
    if (document.getElementById('medmart-receipt-styles')) return;
    const style = document.createElement('style');
    style.id = 'medmart-receipt-styles';
    style.textContent = `
      .medmart-receipt-wrap { container-type: inline-size; width: 100%; }
      .medmart-receipt { width: 100%; max-width: 100%; overflow-wrap: anywhere; }
      .medmart-receipt table { table-layout: auto; width: 100%; }

      /* ~80mm thermal paper */
      @container (max-width: 340px) {
        .medmart-receipt h3 { font-size: 15px !important; }
        .medmart-receipt p, .medmart-receipt span, .medmart-receipt strong,
        .medmart-receipt td { font-size: 11.5px !important; }
        .medmart-receipt th { font-size: 10px !important; }
        .medmart-receipt .text-lg { font-size: 14px !important; }
      }

      /* ~58mm thermal paper */
      @container (max-width: 230px) {
        .medmart-receipt h3 { font-size: 13px !important; }
        .medmart-receipt p, .medmart-receipt span, .medmart-receipt strong,
        .medmart-receipt td { font-size: 10px !important; }
        .medmart-receipt th { font-size: 9px !important; }
        .medmart-receipt .text-lg { font-size: 12px !important; }
        /* drop the S/N column to save space */
        .medmart-receipt th:nth-child(1), .medmart-receipt td:nth-child(1) { display: none; }
        .medmart-receipt .flex.justify-between { flex-wrap: wrap; gap: 0 6px; }
      }

      /* wide paper (A4/A5): keep the receipt readable, not stretched */
      @container (min-width: 600px) {
        .medmart-receipt { max-width: 560px; margin: 0 auto; }
      }
    `;
    document.head.appendChild(style);
  }

  function formatCurrency(amount) {
    return '₦' + currencyFormatter.format(Number(amount || 0));
  }

  function formatDate(dateString) {
    if (!dateString) return new Date().toLocaleString();
    const date = new Date(dateString);
    return isNaN(date) ? dateString : date.toLocaleString();
  }

  function humanize(str) {
    return String(str || '').replace(/_/g, ' ');
  }

  // Escapes user/server-supplied text so names containing < > & " ' can't break the receipt markup.
  function esc(value) {
    return String(value ?? '').replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // Fetches /staff/pharmacy-settings once. The promise is cached, so
  // simultaneous callers share one request instead of firing several.
  function loadPharmacy() {
    if (!pharmacyPromise) {
      pharmacyPromise = Api.get('/staff/pharmacy-settings')
        .then(function (data) {
          return {
            name: data.name || DEFAULT_PHARMACY.name,
            address: data.address || '',
            phone: data.phone || '',
          };
        })
        .catch(function (error) {
          console.error('Unable to load pharmacy settings for receipt:', error);
          return DEFAULT_PHARMACY;
        });
    }
    return pharmacyPromise;
  }

  // The logged-in staff member printing/generating this receipt.
  function getCashierName() {
    const user = Api.getUser();
    return (user && (user.name || user.email)) || 'N/A';
  }

  function infoRow(label, value) {
    return `<div class="flex justify-between font-inter text-[13px] font-extrabold text-[#000000]">
          <span class='font-extrabold'>${label}</span><strong class="font-extrabold text-[#000000]">${value}</strong>
        </div>`;
  }

  function render({ pharmacy, invoiceId, cashierName, customerName, date, items, subtotal, discountTotal, total, paymentMethod, status }) {
    injectStyles();
    const ph = pharmacy || DEFAULT_PHARMACY;

    const itemsHtml = (items || []).map(function (item, index) {
      return `<tr class="border-b border-[#EAF1FB] last:border-0">
        <td class="py-2 font-inter text-[13px] font-extrabold text-[#000000]">${index + 1}</td>
        <td class="py-2 font-inter text-[13px] font-extrabold text-[#000000]">${esc(item.name)}</td>
        <td class="py-2 font-inter text-[13px] font-extrabold text-[#000000] text-center">${esc(item.qty)}</td>
        <td class="py-2 font-inter text-[13px] font-extrabold text-[#000000] text-right">${formatCurrency(item.rate)}</td>
        <td class="py-2 font-inter text-[13px] font-extrabold text-[#000000] text-right">${formatCurrency(item.amount)}</td>
      </tr>`;
    }).join('');

    const totalLabel = paymentMethod ? `Total (${esc(humanize(paymentMethod))})` : 'Total';
    const discountValue = Number(discountTotal || 0);

    return `
      <div class="medmart-receipt-wrap">
      <div class="medmart-receipt font-extrabold">
      <div class="text-center mb-4">
        <h3 class="font-manrope font-extrabold text-[18px] text-[#000000]">${esc(ph.name)}</h3>
        ${ph.address ? `<p class="font-inter font-extrabold text-[12px] text-[#000000] mt-1">${esc(ph.address)}</p>` : ''}
        ${ph.phone ? `<p class="font-inter font-extrabold text-[12px] text-[#000000]">Call us on: ${esc(ph.phone)}</p>` : ''}
      </div>

      <div class="space-y-1 mb-4">
        ${infoRow('Invoice ID', '#' + esc(invoiceId))}
        ${customerName ? infoRow('Customer', esc(customerName)) : ''}
        ${infoRow('Cashier', esc(cashierName))}
        ${infoRow('Date', esc(formatDate(date)))}
      </div>

      <hr class="border-t border-dashed border-[#EAF1FB] my-4">

      <table class="w-full">
        <thead>
          <tr class="border-b border-[#EAF1FB]">
            <th class="py-2 text-left font-inter text-[11px] font-extrabold uppercase tracking-wide text-[#000000]">S/N</th>
            <th class="py-2 text-left font-inter text-[11px] font-extrabold uppercase tracking-wide text-[#000000]">Item</th>
            <th class="py-2 text-center font-inter text-[11px] font-extrabold uppercase tracking-wide text-[#000000]">Qty</th>
            <th class="py-2 text-right font-inter text-[11px] font-extrabold uppercase tracking-wide text-[#000000]">Rate</th>
            <th class="py-2 text-right font-inter text-[11px] font-extrabold uppercase tracking-wide text-[#000000]">Amount</th>
          </tr>
        </thead>
        <tbody>${itemsHtml}</tbody>
      </table>

      <div class="mt-4 space-y-1.5 text-right">
        <p class="font-extrabold font-inter text-[13px] text-[#000000]">Subtotal: <strong class="font-extrabold text-[#000000]">${formatCurrency(subtotal)}</strong></p>
        ${discountValue > 0 ? `<p class="font-extrabold font-inter text-[13px] text-[#000000]">Discount: <strong class="font-extrabold text-[#000000]">-${formatCurrency(discountValue)}</strong></p>` : ''}
        <p class="font-manrope text-lg font-extrabold text-[#000000] capitalize">${totalLabel}: ${formatCurrency(total)}</p>
        ${status ? `<p class="font-extrabold font-inter text-[13px] text-[#000000]">Status: <strong class="font-extrabold text-[#000000] capitalize">${esc(humanize(status))}</strong></p>` : ''}
      </div>

      <hr class="border-t border-dashed border-[#000000] my-4">

      <div class="text-center space-y-1">
        <p class="font-extrabold text-[12px] text-[#000000]">Thanks for your patronage. Call again!</p>
        <p class="font-extrabold text-[11px] text-[#000000]">Goods bought in good condition are not returnable.</p>
        <p class="font-extrabold text-[11px] text-[#000000] mt-2">Powered by MedMartweb.com</p>
      </div>
      </div>
      </div>
    `;
  }

  // Loads html2canvas on demand (cached after the first load).
  let html2canvasPromise = null;
  function loadHtml2Canvas() {
    if (window.html2canvas) return Promise.resolve(window.html2canvas);
    if (!html2canvasPromise) {
      html2canvasPromise = new Promise(function (resolve, reject) {
        const s = document.createElement('script');
        s.src = 'https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js';
        s.onload = function () { resolve(window.html2canvas); };
        s.onerror = function () {
          html2canvasPromise = null;
          reject(new Error('Unable to load the image library. Check your connection.'));
        };
        document.head.appendChild(s);
      });
    }
    return html2canvasPromise;
  }

  // Turns the receipt inside contentEl into a PNG and opens the share sheet.
  // Falls back to downloading the image where file sharing isn't supported.
  async function share(contentEl, filename) {
    if (!contentEl || !contentEl.innerHTML.trim()) {
      throw new Error('The receipt is not ready yet.');
    }

    const html2canvas = await loadHtml2Canvas();

    // Render from an off-screen copy, because the print containers are display:none.
    const stage = document.createElement('div');
    stage.style.cssText = 'position:fixed;left:-10000px;top:0;width:420px;padding:24px;background:#fff;';
    stage.innerHTML = contentEl.innerHTML;
    document.body.appendChild(stage);

    let canvas;
    try {
      canvas = await html2canvas(stage, { scale: 2, backgroundColor: '#ffffff', useCORS: true });
    } finally {
      stage.remove();
    }

    const blob = await new Promise(function (resolve) { canvas.toBlob(resolve, 'image/png'); });
    if (!blob) throw new Error('Unable to create the receipt image.');

    const file = new File([blob], filename || 'receipt.png', { type: 'image/png' });

    if (navigator.canShare && navigator.canShare({ files: [file] })) {
      try {
        await navigator.share({ files: [file], title: 'Receipt' });
      } catch (error) {
        if (error.name !== 'AbortError') throw error; // user closing the sheet is not an error
      }
      return;
    }

    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = file.name;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
  }

  // Preload so the share sheet opens right after the tap (browsers require a recent user gesture).
  loadHtml2Canvas().catch(function () {});

  return { loadPharmacy, getCashierName, render, share };
})();