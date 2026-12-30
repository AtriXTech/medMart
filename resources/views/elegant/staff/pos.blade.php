<x-layouts.staff title="Point of Sale" active="pos">

    {{-- Error banner — JS toggles this via style.display, unchanged behavior --}}
    <div id="pos-error" style="display: none;"
        class="mb-5 flex items-center gap-2.5 bg-red-50 border border-red-200 text-red-600 rounded-xl px-4 py-3 font-inter text-sm font-medium">
    </div>

    {{-- ================= ADD-TO-CART TOAST ================= --}}
    {{-- Brief, auto-dismissing confirmation shown by showToast() in pos.js.
         Positioned top-center so it never collides with the mobile bottom nav. --}}
    <div id="pos-toast"
        class="fixed top-4 left-1/2 -translate-x-1/2 z-[60] flex items-center gap-2 bg-[#171E26] text-white px-4 py-2.5 rounded-full shadow-lg font-inter text-[13px] font-medium opacity-0 -translate-y-3 pointer-events-none transition-all duration-300">
        <i class="ph-fill ph-check-circle text-[#08AEBC] text-base"></i>
        <span id="pos-toast-message">Added to cart</span>
    </div>

    {{-- Below lg: one panel at a time (Items or Cart), switched by the bottom nav.
         From lg up: side-by-side exactly as before. --}}
    <div id="pos-content" class="flex flex-col lg:flex-row gap-5 lg:gap-6">

        {{-- ================= PRODUCTS ================= --}}
        {{-- pb-24 on mobile keeps the last row clear of the fixed bottom nav;
             lg: resets it. lg:block keeps this visible on large screens even
             when the mobile "hidden" class is toggled on. --}}
        <div id="pos-items-panel" class="flex-1 min-w-0 pb-24 lg:pb-0 lg:block">

            <div class="bg-white rounded-2xl border border-[#EAF1FB] p-4 mb-5">
                <div class="relative">
                    <i
                        class="ph ph-magnifying-glass absolute left-4 top-1/2 -translate-y-1/2 text-[#171E26]/35 text-lg"></i>
                    <input type="text" id="pos-product-search" placeholder="Search products by name or barcode..."
                        class="w-full rounded-xl border border-[#DBEBFB] pl-11 pr-4 py-3 font-inter text-[15px] text-[#171E26] placeholder:text-[#171E26]/35 focus:outline-none focus:ring-2 focus:ring-[#2775E4] focus:border-[#2775E4] transition">
                </div>
            </div>

            <div id="pos-product-grid" class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-4 gap-4">
                {{-- Populated by pos.js --}}
            </div>
        </div>

        {{-- ================= CART / CHECKOUT ================= --}}
        {{-- Mobile (below lg): a normal full-width panel, hidden until the
             Cart tab in the bottom nav is tapped. From lg: up, this is the
             original sticky sidebar. --}}
        <div id="pos-cart-panel" class="hidden lg:block w-full lg:w-[380px] flex-shrink-0">
            <div class="bg-white rounded-2xl border border-[#EAF1FB] p-4 pb-24 lg:p-5 lg:pb-5 lg:sticky lg:top-24">

                <p class="font-manrope font-bold text-[16px] text-[#171E26] mb-3">Current Sale</p>

                <div id="pos-cart-items" class="max-h-[320px] overflow-y-auto sidebar-scroll -mx-1 px-1">
                    {{-- Populated by pos.js --}}
                </div>

                <div class="mt-5 space-y-4">

                    <div>
                        <label for="pos-customer-name"
                            class="block font-inter text-[13px] font-medium text-[#171E26] mb-1.5">Customer Name</label>
                        <input type="text" id="pos-customer-name" placeholder="Walk-in Customer"
                            class="w-full rounded-xl border border-[#DBEBFB] px-3.5 py-2.5 font-inter text-[14px] text-[#171E26] placeholder:text-[#171E26]/35 focus:outline-none focus:ring-2 focus:ring-[#2775E4] focus:border-[#2775E4] transition">
                    </div>

                    <div>
                        <label for="pos-payment-method"
                            class="block font-inter text-[13px] font-medium text-[#171E26] mb-1.5">Payment
                            Method</label>
                        <div class="relative">
                            <select id="pos-payment-method"
                                class="w-full appearance-none rounded-xl border border-[#DBEBFB] px-3.5 py-2.5 pr-10 font-inter text-[14px] text-[#171E26] focus:outline-none focus:ring-2 focus:ring-[#2775E4] focus:border-[#2775E4] transition bg-white">
                                <option value="cash">Cash</option>
                                <option value="pos">POS</option>
                                <option value="transfer">Transfer</option>
                            </select>
                            <i
                                class="ph ph-caret-down absolute right-3.5 top-1/2 -translate-y-1/2 text-[#171E26]/40 pointer-events-none"></i>
                        </div>
                    </div>

                    <div>
                        <label for="pos-discount"
                            class="block font-inter text-[13px] font-medium text-[#171E26] mb-1.5">Discount
                            Amount</label>
                        <input type="number" id="pos-discount" min="0" step="0.01" value="0"
                            class="w-full rounded-xl border border-[#DBEBFB] px-3.5 py-2.5 font-inter text-[14px] text-[#171E26] focus:outline-none focus:ring-2 focus:ring-[#2775E4] focus:border-[#2775E4] transition">
                    </div>

                    <div class="border-t border-[#EAF1FB] pt-4 space-y-2">
                        <div class="flex justify-between font-inter text-[14px] text-[#171E26]/70">
                            <span>Subtotal</span>
                            <strong id="pos-subtotal" class="font-semibold text-[#171E26]">₦0</strong>
                        </div>
                        <div class="flex justify-between font-inter text-[14px] text-[#171E26]/70">
                            <span>Discount</span>
                            <strong id="pos-discount-display" class="font-semibold text-[#171E26]">₦0</strong>
                        </div>
                        <div class="flex justify-between items-center pt-2 border-t border-[#EAF1FB]">
                            <span class="font-inter text-[15px] font-semibold text-[#171E26]">Total</span>
                            <strong id="pos-total"
                                class="font-manrope text-[20px] font-extrabold text-[#2775E4]">₦0</strong>
                        </div>
                    </div>

                    <div class="flex gap-2.5 pt-1">
                        <button type="button" id="pos-clear-cart-btn"
                            class="px-4 py-3 rounded-xl border border-[#DBEBFB] font-inter text-[14px] font-semibold text-[#171E26] hover:bg-[#F7FAFD] transition">
                            Clear
                        </button>
                        <button type="button" id="pos-checkout-btn"
                            class="flex-1 px-4 py-3 rounded-xl bg-gradient-to-r from-[#2775E4] to-[#08AEBC] text-white font-inter text-[14px] font-semibold shadow-sm hover:opacity-95 transition disabled:opacity-60">
                            Complete Sale
                        </button>
                    </div>

                </div>
            </div>
        </div>
    </div>

    {{-- ================= MOBILE BOTTOM NAV (hidden from lg up) ================= --}}
    <nav id="pos-mobile-nav"
        class="lg:hidden fixed bottom-0 left-0 right-0 z-40 grid grid-cols-2 bg-white border-t border-[#EAF1FB] shadow-[0_-6px_24px_rgba(23,30,38,0.08)]"
        style="padding-bottom: env(safe-area-inset-bottom);">
        <button type="button" id="pos-tab-items"
            class="flex flex-col items-center justify-center gap-0.5 py-2.5 font-inter text-[12px] font-semibold text-[#2775E4] transition">
            <i class="ph ph-squares-four text-xl"></i>
            <span>Items</span>
        </button>
        <button type="button" id="pos-tab-cart"
            class="flex flex-col items-center justify-center gap-0.5 py-2.5 font-inter text-[12px] font-semibold text-[#171E26]/50 transition">
            <span class="relative inline-flex">
                <i class="ph ph-shopping-cart-simple text-xl"></i>
                <span id="pos-cart-count" style="display:none"
                    class="absolute -top-1.5 -right-2.5 min-w-[16px] h-4 px-1 rounded-full bg-[#2775E4] text-white text-[10px] font-semibold items-center justify-center">0</span>
            </span>
            <span>Cart</span>
        </button>
    </nav>

    {{-- ================= RECEIPT MODAL ================= --}}
    {{-- Note the id="receipt-printable" wrapper around the actual receipt card —
         the print stylesheet below targets that specifically, so printing only
         outputs the receipt itself, not the dark backdrop or the rest of the app. --}}
    <div id="receipt-modal"
        style="display:none; position:fixed; inset:0; z-index:50; align-items:center; justify-content:center; background-color:rgba(23,30,38,0.4); padding:0 16px;">
        <div id="receipt-printable" class="bg-white rounded-2xl w-full max-w-[500px] max-h-[90vh] overflow-y-auto p-6">
            <div class="flex items-center justify-between mb-5 receipt-no-print">
                <h3 class="font-manrope text-lg font-bold text-[#171E26]">Receipt</h3>
                <button type="button" id="close-receipt-btn" aria-label="Close"
                    class="h-8 w-8 flex items-center justify-center rounded-lg hover:bg-[#F7FAFD] text-[#171E26]/50">
                    <i class="ph ph-x text-xl"></i>
                </button>
            </div>

            <div id="receipt-content">
                {{-- Populated by pos.js --}}
            </div>

            <div class="mt-6 flex items-center justify-center gap-3 receipt-no-print">
                <button type="button" id="print-receipt-btn"
                    class="px-5 py-3 rounded-xl border border-[#DBEBFB] font-inter text-[14px] font-semibold text-[#171E26] hover:bg-[#F7FAFD] transition flex items-center gap-2">
                    <i class="ph ph-printer text-lg"></i> Print Receipt
                </button>
                <button type="button" id="share-receipt-btn"
                    class="px-5 py-3 rounded-xl border border-[#DBEBFB] font-inter text-[14px] font-semibold text-[#171E26] hover:bg-[#F7FAFD] transition flex items-center gap-2">
                    <i class="ph ph-share-network text-lg"></i> Share Receipt
                </button>
                <button type="button" id="new-sale-btn"
                    class="px-6 py-3 rounded-xl bg-gradient-to-r from-[#2775E4] to-[#08AEBC] text-white font-inter text-[14px] font-semibold shadow-sm hover:opacity-95 transition">
                    New Sale
                </button>
            </div>
        </div>
    </div>

    {{-- ================= CUSTOM MODAL (replaces alert/confirm) ================= --}}
    {{-- Generic reusable modal. When opened in "sticky" mode, clicking the
         backdrop does nothing — only the action button closes it.
         FIXED: title/message font sizes changed from text-[17px]/text-[14px]
         to text-[16px]/text-[13px] to exactly match the logout confirm modal
         on /customer/extra (and the other confirm/alert modals across the
         app) — colors themselves are set inline by pos.js's MODAL_STYLES. --}}
    <div id="app-modal"
        style="display:none; position:fixed; inset:0; z-index:70; align-items:center; justify-content:center; background-color:rgba(23,30,38,0.45); padding:0 16px;">
        <div class="bg-white rounded-2xl w-full max-w-[380px] p-6 text-center">
            <div id="app-modal-icon" class="mx-auto mb-4 h-14 w-14 rounded-full flex items-center justify-center">
                <i class="ph ph-warning text-2xl"></i>
            </div>
            <h3 id="app-modal-title" class="font-manrope text-[16px] font-bold text-[#171E26] mb-1.5">Notice</h3>
            <p id="app-modal-message" class="font-inter text-[13px] text-[#171E26]/60 leading-relaxed mb-6"></p>
            <button type="button" id="app-modal-btn"
                class="w-full px-5 py-3 rounded-xl bg-gradient-to-r from-[#2775E4] to-[#08AEBC] text-white font-inter text-[14px] font-semibold shadow-sm hover:opacity-95 transition">
                Got it
            </button>
        </div>
    </div>

    {{-- Print-only receipt: same mechanism as #order-receipt-printable on order details --}}
    <div id="pos-receipt-printable" class="hidden">
        <div id="pos-receipt-print-content"></div>
    </div>
    <style>
        @media print {

            html,
            body {
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
                min-width: 0 !important;
            }

            body * {
                visibility: hidden;
            }

            #receipt-modal {
                display: none !important;
            }

            #pos-receipt-printable,
            #pos-receipt-printable * {
                visibility: visible;
            }

            #pos-receipt-printable {
                display: block !important;
                position: absolute;
                top: 0;
                left: 0;
                right: 0;
                width: 100vw !important;
                max-width: none !important;
                margin: 0 !important;
                padding: 0 !important;
                box-sizing: border-box;
            }

            #pos-receipt-print-content {
                width: 100%;
                max-width: none;
                margin: 0;
                padding: 0;
            }

            #pos-receipt-printable,
            #pos-receipt-printable * {
                -webkit-text-stroke: 0.5px #000;
                color: #000 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            #pos-receipt-printable .border-b,
            #pos-receipt-printable .border-t,
            #pos-receipt-printable hr {
                border-color: #000 !important;
            }
        }
    </style>
    <x-slot:scripts>
        <script src="{{ asset('assets/minimal/js/staff/receipt-template.js') }}"></script>
        <script src="{{ asset('assets/minimal/js/staff/pos.js') }}"></script>
    </x-slot:scripts>
</x-layouts.staff>
