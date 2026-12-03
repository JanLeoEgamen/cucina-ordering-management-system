/**
 * Menu page: the dishes the running session offers, and the checkout wizard.
 *
 * One self contained script. The only import is the toast
 * (resources/js/ui/toast.js); the session, the payment methods, the copy, the
 * URLs and the dish data all come from the Blade view through `data-*`
 * attributes, so nothing is hard coded here.
 *
 * Checkout is one modal with up to four steps, shown by showStep():
 *
 *   review   the cart: change amounts, take a dish out, see the total
 *   discount pick a discount (or none) and send the ID it needs; a step of its
 *            own, and only while a discount is on offer (see stepList)
 *   payment  cash on pickup, or bank / e-wallet (pick a method, see the QR and
 *            the account, send the reference and the proof)
 *   confirm  the dishes and the payment, then place the order
 *   placed   the receipt
 *
 * The progress bar and the step dots follow the step, so the customer always
 * knows how far along they are.
 */
import { showToast } from '../ui/toast';
import { confirmDiscard, forgetChanges } from '../ui/unsaved-guard';
import { panelIsOpen, setPanel } from '../ui/panel';

const start = () => {
    const root = document.querySelector('#menu-root');

    if (!root) {
        return;
    }

    const sessionId = root.dataset.sessionId ?? '';
    const snackId = root.dataset.snackSessionId ?? '';
    // The running sessions, under the field names the server reads them from.
    const sessionFields = [['ready_to_eat_meal_session_id', sessionId], ['snack_cart_session_id', snackId]]
        .filter(([, id]) => id !== '');
    const orderUrl = root.dataset.orderUrl ?? '';
    const stockUrl = root.dataset.stockUrl ?? '';
    const bankMethods = JSON.parse(root.dataset.methods ?? '[]');
    const cashMethod = JSON.parse(root.dataset.cash ?? 'null');

    // The discounts on offer ([{ id, name, percent, requires_proof }], empty while System Configuration
    // has them off). The server refreshes this list with every refused order (see applyDiscounts).
    let discounts = JSON.parse(root.dataset.discounts ?? '[]');
    const discountOptions = document.querySelector('#discount-options');
    const discountProofWrap = document.querySelector('#discount-proof-wrap');
    const discountProofInput = document.querySelector('#discount-proof');
    const discountProofContent = document.querySelector('#discount-proof-content');
    const discountProofWrapper = document.querySelector('#discount-proof-wrapper');
    const discountProofPreview = document.querySelector('#discount-proof-preview');
    const discountProofInfo = document.querySelector('#discount-proof-info');
    const discountProofRemove = document.querySelector('#discount-proof-remove');
    const discountNote = document.querySelector('#discount-note');
    const discountSummary = document.querySelector('#discount-summary');
    const discountLine = document.querySelector('#checkout-discount-line');
    const stepsNav = document.querySelector('#checkout-steps');

    // The round cart in the lower right corner opens the checkout.
    const openCartButtons = [...document.querySelectorAll('[data-open-cart]')];
    const cartLines = document.querySelector('#cart-lines');
    const cartEmpty = document.querySelector('#cart-empty');
    const checkoutTotal = document.querySelector('#checkout-total');
    const checkoutErrors = document.querySelector('#checkout-errors');
    const stepName = document.querySelector('#checkout-step-name');
    const stepProgress = document.querySelector('#checkout-step-progress');
    const progressFill = document.querySelector('#checkout-progress');
    const progressBar = document.querySelector('#checkout-progress-bar');
    const backButton = document.querySelector('#checkout-back');
    const nextButton = document.querySelector('#checkout-next');
    const bankMethodsHost = document.querySelector('#bank-methods');
    const methodDetails = document.querySelector('#method-details');
    const paymentFields = document.querySelector('#payment-fields');
    const referenceInput = document.querySelector('#checkout-reference');
    const confirmSummary = document.querySelector('#confirm-summary');
    const placedSummary = document.querySelector('#placed-summary');
    const dishModalImage = document.querySelector('#dish-modal-image');
    const dishModalPlaceholder = document.querySelector('#dish-modal-placeholder');
    const dishModalName = document.querySelector('#dish-modal-name');
    const dishModalTypes = document.querySelector('#dish-modal-types');
    const dishModalPrice = document.querySelector('#dish-modal-price');
    const dishModalStock = document.querySelector('#dish-modal-stock');
    const dishModalDescription = document.querySelector('#dish-modal-description');
    const dishModalIngredients = document.querySelector('#dish-modal-ingredients');
    const dishModalCalories = document.querySelector('#dish-modal-calories');
    const dishModalAdd = document.querySelector('#dish-modal-add');
    const dishModalClose = document.querySelector('#dish-modal-close');

    /* The kiosk bar: search, the price and calorie boxes, the dish types. */
    const searchInput = document.querySelector('#menu-search');
    const filterToggle = document.querySelector('#filter-toggle');
    const filterPanel = document.querySelector('#filter-panel');
    const filterCount = document.querySelector('#filter-count');
    const filterClear = document.querySelector('#filter-clear');
    const menuCount = document.querySelector('#menu-count');
    const menuEmpty = document.querySelector('#menu-empty');
    const typeHost = document.querySelector('#menu-types');
    const typeChips = [...document.querySelectorAll('[data-filter-type]')];
    const minPriceInput = document.querySelector('#filter-min-price');
    const maxPriceInput = document.querySelector('#filter-max-price');
    const minCaloriesInput = document.querySelector('#filter-min-calories');
    const maxCaloriesInput = document.querySelector('#filter-max-calories');
    const inStockInput = document.querySelector('#filter-in-stock');
    const inCartInput = document.querySelector('#filter-in-cart');
    const sortToggle = document.querySelector('#sort-toggle');
    const sortPanel = document.querySelector('#sort-panel');
    const sortLabel = document.querySelector('#sort-label');
    const allFilterInputs = [searchInput, minPriceInput, maxPriceInput, minCaloriesInput, maxCaloriesInput, inStockInput, inCartInput];

    /* The kiosk's cart, round in the lower right corner. */
    const cartFab = document.querySelector('#cart-fab');
    const cartBarCount = document.querySelector('#cart-bar-count');

    // The dishes on this page, by ready_to_eat_meal_session_dish_id. The cards and the dish modal
    // both read from here, so opening a dish never costs a request and a card
    // does not have to carry the whole record in its attributes.
    const dishesById = new Map(
        JSON.parse(root.dataset.dishes ?? '[]').map((dish) => [Number(dish.ready_to_eat_meal_session_dish_id), dish]),
    );

    if (!cartLines || !nextButton || !confirmSummary || !placedSummary) {
        console.warn('The menu page is incomplete; nothing was wired.');

        return;
    }

    /* ---- state ----------------------------------------------------------- */

    // ready_to_eat_meal_session_dish_id -> { id, name, price, stock, quantity }
    const lines = new Map();

    let step = 'review';
    let choice = null;        // 'cash' | 'bank'
    let methodId = null;
    let proofFile = null;
    let receipt = null;
    let placing = false;
    let discountId = null;    // the discount the customer picked (a key of `discounts`)
    let discountFile = null;  // the ID picture for it, when it needs one
    let discountPreviewUrl = ''; // the object URL of that picture's preview (revoked when it goes)
    // The session closed while the page was open (the stock refresh saw it).
    let sessionClosed = false;
    // Sent with the order so a retry after a lost answer returns the same receipt
    // instead of placing a second order. It follows the cart: a changed cart is a
    // different order and gets a new key (see orderKeyFor).
    let orderKey = { value: '', fingerprint: '' };

    /* ---- helpers --------------------------------------------------------- */

    const emit = (event, detail) => window.dispatchEvent(new CustomEvent(event, { detail }));

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;',
    }[character]));

    const money = (value) => '₱' + Number(value).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    /* ---- ala carte (a plate without rice, for less) ----------------------- */

    // { enabled, rice_price, dishes: [ready_to_eat_meal_session_dish_id that can go without rice] }. The server judges and
    // prices it; this only shows the customer what to expect, and follows what the server sends back.
    let alaCarte = JSON.parse(root.dataset.alaCarte ?? '{}');

    const ricePrice = () => Number(alaCarte.rice_price ?? 0);

    const canGoWithoutRice = (id) => Boolean(alaCarte.enabled) && (alaCarte.dishes ?? []).includes(Number(id));

    // Cents, not floats. A plate without rice costs the price less the rice, never below 0.
    const cents = (value) => Math.round(value * 100) / 100;

    const lineTotal = (line) => cents(
        line.price * (line.quantity - line.noRice) + Math.max(0, cents(line.price - ricePrice())) * line.noRice,
    );

    // The plates without rice can never be more than the plates, nor outlive the choice.
    const clampNoRice = (line) => {
        line.noRice = canGoWithoutRice(line.id) ? Math.max(0, Math.min(Math.floor(Number(line.noRice) || 0), line.quantity)) : 0;
    };

    // The dishes before any discount.
    const total = () => cents([...lines.values()].reduce((sum, line) => sum + lineTotal(line), 0));

    const pickedDiscount = () => discounts.find((discount) => Number(discount.id) === Number(discountId)) ?? null;

    // What the picked discount takes off, in whole cents like the server (it does the real math;
    // this only shows the customer what to expect).
    const discountAmount = () => {
        const discount = pickedDiscount();

        return discount ? Math.round(total() * Number(discount.percent)) / 100 : 0;
    };

    // What the customer pays: the dishes minus the discount.
    const payable = () => Math.round((total() - discountAmount()) * 100) / 100;

    // 20 -> "20", 12.5 -> "12.5"
    const percentText = (value) => String(Number(value));

    const itemCount = () => [...lines.values()].reduce((sum, line) => sum + line.quantity, 0);

    const pickedMethod = () => bankMethods.find((method) => Number(method.method_id) === Number(methodId)) ?? null;

    const messages = (payload) => {
        if (payload && payload.errors) {
            const list = Object.values(payload.errors).flat().filter(Boolean);

            if (list.length) {
                return list;
            }
        }

        return payload && typeof payload.message === 'string' ? [payload.message] : [];
    };

    const showErrors = (list) => {
        const items = (list ?? []).filter((message) => typeof message === 'string' && message !== '');

        if (!checkoutErrors) {
            return;
        }

        const target = checkoutErrors.querySelector('#checkout-errors-list') ?? checkoutErrors;

        target.innerHTML = items.map((message) => '<div>' + escapeHtml(message) + '</div>').join('');
        checkoutErrors.classList.toggle('hidden', items.length === 0);

        // The message shows ONLY here, in the form: the banner is `sticky top-0` in the
        // checkout's scrolling body (see the view), so it stays on screen wherever the
        // customer has scrolled. It used to be repeated as a toast, which doubled it.
    };

    // The round X on the banner: the customer has read it and wants the fields back.
    checkoutErrors?.querySelector('#checkout-errors-close')?.addEventListener('click', () => showErrors([]));

    // Draw the eye to what is wrong: bring the first one to the middle of the scrolling
    // body and give every one a short shake and a red ring. The SAME effect for every kind of
    // field (the proof zone, the reference, the payment options, the cart), so a customer
    // learns it once. Elements that are not on screen (another step) are skipped.
    const flagFields = (elements) => {
        const shown = [...new Set(elements)].filter((element) => element && element.offsetParent !== null);

        if (shown.length === 0) {
            return;
        }

        shown[0].scrollIntoView({ behavior: 'smooth', block: 'center' });

        for (const element of shown) {
            element.classList.remove('animate-shake');
            void element.offsetWidth;
            element.classList.add('animate-shake', 'ring-2', 'ring-red-400');

            setTimeout(() => element.classList.remove('animate-shake', 'ring-2', 'ring-red-400'), 1600);
        }
    };

    // The fields of the checkout, looked up when needed (the payment options are drawn later).
    const proofField = () => [document.querySelector('#proof-drop-zone')];
    const referenceField = () => [referenceInput];
    const paymentOptions = () => [...document.querySelectorAll('[data-pay-choice], [data-method-id]')];
    const cartRows = () => [...document.querySelectorAll('#cart-lines > *')];

    // The server names the field that is wrong (a 422 with `errors`): flag what that name is.
    const flagServerErrors = (errors) => {
        const fields = [];

        for (const key of Object.keys(errors ?? {})) {
            if (key === 'proof_of_payment') {
                fields.push(...proofField());
            } else if (key === 'reference_number') {
                fields.push(...referenceField());
            } else if (key === 'discount_proof') {
                fields.push(discountProofWrap);
            } else if (key === 'discount_id' || key === 'expected_discount_percent') {
                fields.push(discountOptions);
            } else if (key === 'payment_method_id') {
                fields.push(...paymentOptions());
            } else if (key === 'items' || key.startsWith('items.') || key.startsWith('expected_prices') || key.startsWith('ala_carte') || key === 'expected_rice_price') {
                fields.push(...cartRows());
            }
        }

        flagFields(fields);
    };

    const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

    // "3 items", or "1 item" for one.
    const countLabel = (count) => count + ' ' + (count === 1 ? (root.dataset.itemLabel ?? '') : (root.dataset.itemsLabel ?? ''));

    // An empty field reads better as a dash than as nothing at all.
    const fillText = (element, value) => {
        if (! element) {
            return;
        }

        element.textContent = value === null || value === undefined || value === '' ? '—' : value;
    };

    // A short bump on the cart count: a tap on "Add to Cart" is answered without
    // a toast, which would stack up as the customer picks several dishes.
    const bumpCartCount = () => {
        if (!cartBarCount) {
            return;
        }

        cartBarCount.classList.add('scale-125');
        setTimeout(() => cartBarCount.classList.remove('scale-125'), 180);

        // The whole round cart gives a small bounce too. Taking the class off and
        // putting it back (after a reflow) lets it replay on every tap.
        if (cartFab) {
            cartFab.classList.remove('animate-cart-bump');
            void cartFab.offsetWidth;
            cartFab.classList.add('animate-cart-bump');
        }
    };

    // A small round copy of the dish's photo flies from its card to the cart, so
    // the tap is answered where the eye already is. Skipped for people who asked
    // for less motion, and for anything that cannot be measured.
    const flyToCart = (id) => {
        if (! cartFab || ! ('animate' in Element.prototype) || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        const card = document.querySelector('[data-dish-card="' + id + '"]');
        const photo = card?.querySelector('img') ?? card?.querySelector('[data-dish-view]');
        const target = cartFab.getBoundingClientRect();

        if (! photo || target.width === 0) {
            return;
        }

        const from = photo.getBoundingClientRect();

        if (from.width === 0 || from.height === 0) {
            return;
        }

        const size = 56;
        const startX = from.left + from.width / 2 - size / 2;
        const startY = from.top + from.height / 2 - size / 2;
        const endX = target.left + target.width / 2 - size / 2;
        const endY = target.top + target.height / 2 - size / 2;

        const dot = document.createElement('div');

        dot.setAttribute('aria-hidden', 'true');
        dot.style.cssText = 'position:fixed;left:0;top:0;z-index:95;pointer-events:none;overflow:hidden;border-radius:9999px;'
            + 'width:' + size + 'px;height:' + size + 'px;background:#d0ccc0 center/cover no-repeat;box-shadow:0 10px 28px rgb(23 23 15 / .28);';

        if (photo.tagName === 'IMG' && photo.currentSrc) {
            dot.style.backgroundImage = 'url("' + photo.currentSrc + '")';
        }

        document.body.append(dot);

        const flight = dot.animate([
            { transform: 'translate(' + startX + 'px,' + startY + 'px) scale(1)', opacity: 1 },
            { transform: 'translate(' + ((startX + endX) / 2) + 'px,' + (Math.min(startY, endY) - 70) + 'px) scale(0.8)', opacity: 1, offset: 0.5 },
            { transform: 'translate(' + endX + 'px,' + endY + 'px) scale(0.3)', opacity: 0.5 },
        ], { duration: 650, easing: 'cubic-bezier(0.4, 0, 0.2, 1)' });

        flight.onfinish = () => dot.remove();
        flight.oncancel = () => dot.remove();
    };

    /* ---- the cart lines -------------------------------------------------- */

    // One dish of the order. Two short rows instead of three crowded columns: the dish and its line price on
    // top, and below a hairline the amount (stepper) and Remove. "Without rice" is its own quiet strip.
    const stepButton = 'flex h-9 w-9 items-center justify-center rounded-full border border-gray-200 text-lg leading-none text-gray-500 transition hover:bg-gray-100 disabled:opacity-40 dark:border-gray-600 hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-300 dark:hover:bg-gray-700 dark:hover:text-white';
    const riceButton = 'flex h-7 w-7 items-center justify-center rounded-full border border-gray-200 text-sm leading-none text-gray-500 transition hover:bg-gray-100 disabled:opacity-40 dark:border-gray-600 hover:text-gray-900 focus:outline-none focus:ring-2 focus:ring-indigo-300 dark:hover:bg-gray-700 dark:hover:text-white';

    // The session's kind beside a dish name in the cart, the summary and the dish popup.
    const tagHtml = (tag) => (tag
        ? ` <span class="inline-block whitespace-nowrap rounded-full px-2 py-0.5 align-middle text-[11px] font-semibold ${tag === 'Snack Cart' ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200' : 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200'}">${escapeHtml(tag)}</span>`
        : '');

    const lineTemplate = (line) => {
        // "Beef", or "Beef · ₱165.00 each" once there is more than one at the full price.
        const eachNote = line.quantity > 1 && line.noRice === 0
            ? ` · ${money(line.price)} ${escapeHtml(root.dataset.eachLabel ?? '')}`
            : '';
        const meta = (line.types ? escapeHtml(line.types) : '') + eachNote;

        return `
        <div class="rounded-2xl border border-gray-200 bg-white p-3 sm:p-4 dark:border-gray-700 dark:bg-gray-800/60" data-line-id="${line.id}">
            <div class="flex items-start gap-3">
                <div class="relative flex h-14 w-14 shrink-0 items-center justify-center overflow-hidden rounded-xl bg-gray-100 sm:h-16 sm:w-16 dark:bg-gray-700">
                    <svg class="h-6 w-6 text-gray-400 dark:text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909M3.75 19.5h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Z" />
                    </svg>
                    ${line.image ? `<img src="${escapeHtml(line.image)}" alt="" class="absolute inset-0 h-full w-full object-cover" onerror="this.remove()">` : ''}
                </div>

                <div class="min-w-0 flex-1">
                    <p class="line-clamp-2 text-[15px] font-semibold leading-snug text-gray-900 dark:text-white">${escapeHtml(line.name)}${tagHtml(line.tag)}</p>
                    ${meta ? `<p class="mt-0.5 truncate text-xs text-gray-500 dark:text-gray-400">${meta}</p>` : ''}
                </div>

                <span class="shrink-0 text-base font-bold tabular-nums text-gray-900 dark:text-white">${money(lineTotal(line))}</span>
            </div>

            ${canGoWithoutRice(line.id) ? `
                <div class="mt-3 flex items-center justify-between gap-3 rounded-xl bg-gray-50 px-3 py-2 dark:bg-gray-700/40" data-rice-row>
                    <span class="min-w-0 text-xs text-gray-600 dark:text-gray-300">${escapeHtml(root.dataset.riceLabel ?? '')}
                        <span class="text-gray-400 dark:text-gray-500">(−${money(ricePrice())} ${escapeHtml(root.dataset.eachLabel ?? '')})</span></span>
                    <div class="flex shrink-0 items-center gap-0.5 rounded-full bg-white shadow-sm dark:bg-gray-800">
                        <button type="button" data-rice-step="-1" aria-label="${escapeHtml(root.dataset.riceLessLabel ?? '')}" ${line.noRice < 1 ? 'disabled' : ''}
                                class="${riceButton}">−</button>
                        <span class="w-6 text-center text-xs font-medium tabular-nums text-gray-900 dark:text-white" data-rice-count>${line.noRice}</span>
                        <button type="button" data-rice-step="1" aria-label="${escapeHtml(root.dataset.riceMoreLabel ?? '')}" ${line.noRice >= line.quantity ? 'disabled' : ''}
                                class="${riceButton}">+</button>
                    </div>
                </div>` : ''}

            <div class="mt-3 flex items-center justify-between gap-3 border-t border-gray-100 pt-3 dark:border-gray-700">
                <div class="flex items-center rounded-full bg-white shadow-sm dark:bg-gray-800">
                    <button type="button" data-step="-1" aria-label="${escapeHtml(root.dataset.lessLabel ?? '')}" class="${stepButton}">−</button>

                    <input type="text" inputmode="numeric" data-qty value="${line.quantity}" aria-label="${escapeHtml(root.dataset.qtyLabel ?? '')}"
                           class="w-9 border-0 bg-transparent p-0 text-center text-sm font-medium tabular-nums text-gray-900 focus:outline-none focus:ring-0 dark:text-white">

                    <button type="button" data-step="1" aria-label="${escapeHtml(root.dataset.moreLabel ?? '')}" class="${stepButton}">+</button>
                </div>

                <button type="button" data-remove aria-label="${escapeHtml(root.dataset.removeLabel ?? '')}"
                        class="inline-flex items-center gap-1.5 rounded-full px-3 py-2 text-xs font-medium text-gray-500 transition hover:bg-red-50 hover:text-red-600 focus:outline-none focus:ring-2 focus:ring-red-200 dark:text-gray-400 dark:hover:bg-red-900/30 dark:hover:text-red-400">
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                    </svg>
                    ${escapeHtml(root.dataset.removeLabel ?? '')}
                </button>
            </div>
        </div>`;
    };

    const renderCart = () => {
        const rows = [...lines.values()];
        const empty = rows.length === 0;

        cartLines.innerHTML = rows.map(lineTemplate).join('');
        cartLines.classList.toggle('hidden', empty);
        cartEmpty?.classList.toggle('hidden', ! empty);
        checkoutTotal.textContent = money(payable());
        renderDiscount();

        // The round cart is always visible; only its count changes.
        if (cartBarCount) {
            cartBarCount.textContent = String(itemCount());
        }

        // The round button says what it holds, for anyone not reading the badge.
        cartFab?.setAttribute('aria-label', (root.dataset.cartLabel ?? '') + ', ' + countLabel(itemCount()));

        // Nothing in the cart: the wizard cannot move on.
        if (step === 'review') {
            nextButton.disabled = empty;
        }

        // The cards show what is in the cart (0 until something is added).
        syncCards();

        // "In my cart" is a filter: the grid follows the cart as it changes.
        if (filters.inCart) {
            applyFilters();
        }
    };

    /* ---- the discount ---------------------------------------------------- */

    const discountTileIdle = 'border-gray-200 bg-white hover:border-indigo-300 hover:bg-indigo-50/40 dark:border-gray-600 dark:bg-gray-700/40 dark:hover:border-indigo-500 dark:hover:bg-indigo-900/20';
    const discountTilePicked = 'border-gray-900 bg-gray-50 ring-2 ring-gray-200 dark:border-gray-300 dark:bg-gray-700/60 dark:ring-gray-600';

    // One choice of the discount step: a card with a radio dot. `discount` is null for "No discount".
    const discountTile = (discount, picked) => {
        const value = discount ? Number(discount.id) : '';
        const title = discount ? discount.name : (root.dataset.discountNoneTitle ?? '');
        const saving = discount ? Math.round(total() * Number(discount.percent)) / 100 : 0;

        // The second line: what it asks for, and what it is worth on this cart.
        const detail = discount
            ? `<span class="rounded-full px-2 py-0.5 text-xs font-medium ${discount.requires_proof
                ? 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200'
                : 'bg-gray-100 text-gray-600 dark:bg-gray-600/50 dark:text-gray-300'}">${escapeHtml(discount.requires_proof ? (root.dataset.discountNeedsId ?? '') : (root.dataset.discountNoId ?? ''))}</span>
               <span class="text-xs tabular-nums text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.discountSavingLabel ?? '')} ${money(saving)}</span>`
            : `<span class="text-xs text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.discountNoneNote ?? '')}</span>`;

        return `
            <button type="button" role="radio" aria-checked="${picked ? 'true' : 'false'}" data-discount-choice="${value}"
                    class="flex w-full items-center gap-3 rounded-2xl border p-4 text-left transition focus:outline-none focus:ring-4 focus:ring-indigo-200 dark:focus:ring-indigo-900 ${picked ? discountTilePicked : discountTileIdle}">
                <span class="flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full border ${picked
                    ? 'border-accent bg-accent text-accent-on'
                    : 'border-gray-300 dark:border-gray-500'}">
                    ${picked ? '<svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5" /></svg>' : ''}
                </span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-sm font-semibold text-gray-900 dark:text-white">${escapeHtml(title)}</span>
                    <span class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1">${detail}</span>
                </span>
                ${discount ? `<span class="flex-shrink-0 rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-semibold tabular-nums text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300">${escapeHtml(percentText(discount.percent))}% ${escapeHtml(root.dataset.discountOffLabel ?? '')}</span>` : ''}
            </button>`;
    };

    // The choices, the ID box, the note and the "what it does to your total" panel (the discount
    // step), and the line under the total in the footer. A function declaration, so renderCart
    // (above) can call it.
    function renderDiscount() {
        const discount = pickedDiscount();

        if (discountOptions) {
            // Rebuilt from the list (it can change after a refused order), keeping what is picked and
            // the keyboard focus the customer had on a card.
            const hadFocus = discountOptions.contains(document.activeElement);

            discountOptions.innerHTML = discountTile(null, discount === null)
                + discounts.map((entry) => discountTile(entry, discount !== null && Number(entry.id) === Number(discount.id))).join('');

            if (hadFocus) {
                discountOptions.querySelector('[aria-checked="true"]')?.focus();
            }
        }

        discountProofWrap?.classList.toggle('hidden', !(discount && discount.requires_proof));

        if (discountNote) {
            // Only an ID check needs a warning; "applied right away" is plain from the card.
            const text = discount && discount.requires_proof ? (root.dataset.discountCheckNote ?? '') : '';

            discountNote.textContent = text;
            discountNote.classList.toggle('hidden', text === '');
        }

        if (discountSummary) {
            discountSummary.classList.toggle('hidden', !discount);
            discountSummary.innerHTML = discount ? `
                <dl class="space-y-1.5 px-4 py-3 text-sm">
                    <div class="flex items-center justify-between gap-4">
                        <dt class="text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.subtotalLabel ?? '')}</dt>
                        <dd class="tabular-nums text-gray-900 dark:text-white">${money(total())}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-4">
                        <dt class="min-w-0 truncate text-gray-500 dark:text-gray-400">${escapeHtml(discount.name)} (${escapeHtml(percentText(discount.percent))}%)</dt>
                        <dd class="tabular-nums text-emerald-700 dark:text-emerald-300">−${money(discountAmount())}</dd>
                    </div>
                </dl>
                <div class="flex items-center justify-between border-t border-gray-200 px-4 py-3 dark:border-gray-700">
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-300">${escapeHtml(root.dataset.discountNewTotalLabel ?? '')}</span>
                    <span class="text-base font-semibold tabular-nums text-gray-900 dark:text-white">${money(payable())}</span>
                </div>` : '';
        }

        // The footer: what the discount takes off, under the total.
        if (discountLine) {
            discountLine.textContent = discount ? discount.name + ' −' + money(discountAmount()) : '';
            discountLine.classList.toggle('hidden', !discount);
        }
    }

    // A card was picked (one tap, or the keyboard on the focused card).
    discountOptions?.addEventListener('click', (event) => {
        const tile = event.target.closest('[data-discount-choice]');

        if (!tile) {
            return;
        }

        discountId = tile.dataset.discountChoice === '' ? null : Number(tile.dataset.discountChoice);
        showErrors([]);
        checkoutTotal.textContent = money(payable());
        renderDiscount();
    });

    // Keep the ID picture, its preview and the box that shows it in step.
    const setDiscountFile = (file) => {
        if (discountPreviewUrl) {
            URL.revokeObjectURL(discountPreviewUrl);
            discountPreviewUrl = '';
        }

        // The server judges the file too; this only keeps an obvious mistake from being sent.
        discountFile = file && file.type.startsWith('image/') ? file : null;

        if (!discountFile && discountProofInput) {
            discountProofInput.value = '';
        }

        if (discountFile) {
            discountPreviewUrl = URL.createObjectURL(discountFile);
        }

        if (discountProofPreview) {
            discountProofPreview.src = discountPreviewUrl;
        }

        discountProofWrapper?.classList.toggle('hidden', !discountFile);
        discountProofContent?.classList.toggle('hidden', !!discountFile);

        if (discountProofInfo) {
            discountProofInfo.textContent = discountFile ? discountFile.name : '';
        }
    };

    discountProofInput?.addEventListener('change', () => setDiscountFile(discountProofInput.files?.[0] ?? null));

    // The round X over the preview: it sits above the file input, so it never opens the picker.
    discountProofRemove?.addEventListener('click', (event) => {
        event.preventDefault();
        setDiscountFile(null);
    });

    // The list the server sent (with a refused order): a discount that went away is dropped from
    // the order, and a changed percent is shown. Returns what to tell the customer.
    const applyDiscounts = (list) => {
        if (!Array.isArray(list)) {
            return [];
        }

        const before = pickedDiscount();
        const changes = [];

        discounts = list;

        if (before) {
            const now = pickedDiscount();

            if (!now) {
                discountId = null;
                setDiscountFile(null);
                changes.push(root.dataset.discountGone ?? '');
            } else if (Number(now.percent) !== Number(before.percent)) {
                changes.push((root.dataset.discountChanged ?? '').replace(':discount', now.name).replace(':percent', percentText(now.percent)));
            }
        }

        renderCart();

        return changes;
    };

    // A quantity the customer typed, kept inside what the session still has.
    const setQuantity = (id, quantity) => {
        const line = lines.get(id);

        if (! line) {
            return;
        }

        const wanted = Math.max(1, Math.min(Number(quantity) || 1, line.stock));

        if (Number(quantity) > line.stock) {
            showToast(line.name + ' — ' + line.stock + ' ' + (root.dataset.stockLeft ?? ''), 'warning');
        }

        line.quantity = wanted;
        clampNoRice(line);
        renderCart();
    };

    // How many of a dish's plates go without rice (0 .. its quantity).
    const setNoRice = (id, count) => {
        const line = lines.get(id);

        if (! line) {
            return;
        }

        line.noRice = count;
        clampNoRice(line);
        renderCart();
    };

    // The cart is filled from the menu cards, so the lines are handled by
    // delegation: the rows are replaced on every change.
    cartLines.addEventListener('click', (event) => {
        const row = event.target.closest('[data-line-id]');

        if (! row) {
            return;
        }

        const id = Number(row.dataset.lineId);
        const line = lines.get(id);

        if (! line) {
            return;
        }

        if (event.target.closest('[data-remove]')) {
            lines.delete(id);
            renderCart();

            return;
        }

        const riceButton = event.target.closest('[data-rice-step]');

        if (riceButton) {
            setNoRice(id, line.noRice + Number(riceButton.dataset.riceStep));

            return;
        }

        const stepButton = event.target.closest('[data-step]');

        if (stepButton) {
            setQuantity(id, line.quantity + Number(stepButton.dataset.step));
        }
    });

    cartLines.addEventListener('change', (event) => {
        const input = event.target.closest('[data-qty]');
        const row = input?.closest('[data-line-id]');

        if (input && row) {
            setQuantity(Number(row.dataset.lineId), input.value);
        }
    });

    /* ---- the menu cards -------------------------------------------------- */

    const addLabel = root.dataset.addLabel ?? 'Add to Cart';

    // Stock left of one dish: the label, and whether it can still be ordered.
    const setStock = (card, left) => {
        const id = card.dataset.dishCard;
        const label = card.querySelector('[data-stock-label="' + id + '"]');

        if (label) {
            label.textContent = left > 0 ? left + ' ' + (root.dataset.stockLeft ?? '') : (root.dataset.stockNone ?? '');
            // The dot in front of it: out / low / ok (menu card, data-level).
            label.dataset.level = left < 1 ? 'out' : (left <= 3 ? 'low' : 'ok');
        }

        // The photo goes grey and says "Sold out" (group-data-[sold-out=true] in the view).
        card.dataset.soldOut = left < 1 ? 'true' : 'false';
    };

    /* ---- the quantity on a card is the dish's quantity in the cart -------- */

    // There is no Add to Cart button on a card. The stepper starts at 0, "+"
    // puts one in the cart, "-" takes one out, and the card says "Added to
    // cart" while at least one is in. Anything past what the session has left
    // is refused. A function declaration, so renderCart (above) can call it.
    function syncCards() {
        for (const card of document.querySelectorAll('[data-dish-card]')) {
            const id = Number(card.dataset.dishCard);
            const stock = Number(dishesById.get(id)?.available_stock ?? 0);
            const quantity = lines.get(id)?.quantity ?? 0;
            const inCart = quantity > 0;

            const qty = card.querySelector('[data-card-qty]');
            const less = card.querySelector('[data-card-step="-1"]');
            const more = card.querySelector('[data-card-step="1"]');

            if (qty) {
                qty.textContent = String(quantity);
            }

            if (less) {
                less.disabled = ! inCart;
            }

            if (more) {
                more.disabled = stock < 1 || quantity >= stock;
            }

            // The indicator: a tick and a label, and a ring around the card.
            const badge = card.querySelector('[data-in-cart]');

            badge?.classList.toggle('hidden', ! inCart);
            badge?.classList.toggle('inline-flex', inCart);
            card.classList.toggle('ring-2', inCart);
            card.classList.toggle('ring-gray-900', inCart);
            card.classList.toggle('dark:ring-gray-100', inCart);
        }
    }

    document.addEventListener('click', (event) => {
        const step = event.target.closest('[data-card-step]');

        if (! step || step.disabled) {
            return;
        }

        const card = step.closest('[data-dish-card]');
        const id = Number(card?.dataset.dishCard);
        const line = lines.get(id);

        if (Number(step.dataset.cardStep) > 0) {
            addDish(id, 1);

            return;
        }

        if (! line) {
            return;
        }

        if (line.quantity <= 1) {
            lines.delete(id);
            renderCart();
        } else {
            setQuantity(id, line.quantity - 1);
        }
    });

    // Put a dish in the cart, up to what the session has left. The card's
    // stepper and the dish modal both come through here.
    const addDish = (sessionDishId, quantity = 1) => {
        const id = Number(sessionDishId);
        const dish = dishesById.get(id);
        const stock = Number(dish?.available_stock ?? 0);
        const wanted = Math.max(1, Number(quantity) || 1);

        if (! dish || stock < 1) {
            return;
        }

        const existing = lines.get(id);

        if (existing) {
            setQuantity(id, existing.quantity + wanted);
        } else {
            lines.set(id, {
                id,
                name: dish.dish_name,
                tag: dish.session_tag,
                // Shown under the name on the checkout line.
                types: (dish.dish_types ?? []).map((type) => type.type_name).join(' · '),
                image: dish.image ?? '',
                price: Number(dish.price),
                stock,
                quantity: Math.min(wanted, stock),
                // How many of the plates go without rice (ala carte); the customer sets it in the cart.
                noRice: 0,
            });
        }

        // No toast here on purpose: the cart count and the lines in the checkout
        // already say the dish went in. The count gives a short bump so the tap
        // reads as answered.
        renderCart();
        bumpCartCount();
        flyToCart(id);
    };

    /* ---- the dish modal -------------------------------------------------- */

    // What the customer is looking at: the picture, the price, and what is in it.
    const openDish = (sessionDishId) => {
        const dish = dishesById.get(Number(sessionDishId));

        if (! dish) {
            return;
        }

        const stock = Number(dish.available_stock ?? 0);
        const soldOut = stock < 1;

        if (dishModalImage) {
            // No src at all when the dish has no picture: an empty src makes
            // some browsers ask for the page itself.
            if (dish.image) {
                dishModalImage.src = dish.image;
                dishModalImage.dataset.zoomCaption = dish.dish_name ?? '';
                dishModalImage.classList.remove('hidden');
            } else {
                dishModalImage.removeAttribute('src');
                dishModalImage.classList.add('hidden');
            }
        }

        dishModalPlaceholder?.classList.toggle('hidden', Boolean(dish.image));

        fillText(dishModalName, dish.dish_name);
        dishModalName?.insertAdjacentHTML('beforeend', tagHtml(dish.session_tag));
        fillText(dishModalPrice, money(dish.price));
        fillText(dishModalStock, soldOut ? (root.dataset.stockNone ?? '') : stock + ' ' + (root.dataset.stockLeft ?? ''));
        fillText(dishModalDescription, dish.description);
        fillText(dishModalIngredients, dish.main_ingredients);

        // Calories sit next to the stock, and go away when the dish has none.
        if (dishModalCalories) {
            dishModalCalories.textContent = dish.calories ? dish.calories + ' ' + (root.dataset.kcalLabel ?? '') : '';
            dishModalCalories.classList.toggle('hidden', ! dish.calories);
        }

        if (dishModalTypes) {
            dishModalTypes.innerHTML = (dish.dish_types ?? [])
                .map((type) => '<span class="inline-flex items-center rounded-md border border-gray-200 px-2 py-0.5 text-xs font-medium text-gray-600 dark:border-gray-600 dark:text-gray-300">' + escapeHtml(type.type_name) + '</span>')
                .join('');
        }

        // Ordering from the modal is the same code path as the card's button.
        if (dishModalAdd) {
            dishModalAdd.disabled = soldOut;
            dishModalAdd.textContent = soldOut ? (root.dataset.stockNone ?? '') : addLabel;
            dishModalAdd.dataset.sessionDishId = String(dish.ready_to_eat_meal_session_dish_id);
        }

        emit('open-modal', 'dish-modal');
    };

    // A card opens the dish modal: on click, and on Enter / Space when it has
    // the focus (the card is a role="button", not a real one).
    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-dish-view]');

        if (trigger) {
            openDish(trigger.dataset.dishView);
        }
    });

    document.addEventListener('keydown', (event) => {
        const trigger = event.target.closest('[data-dish-view]');

        if (! trigger || (event.key !== 'Enter' && event.key !== ' ')) {
            return;
        }

        event.preventDefault();
        openDish(trigger.dataset.dishView);
    });

    // Add from the modal, then out of the way.
    dishModalAdd?.addEventListener('click', () => {
        addDish(dishModalAdd.dataset.sessionDishId);
        emit('close-modal', 'dish-modal');
    });

    dishModalClose?.addEventListener('click', () => emit('close-modal', 'dish-modal'));

    /* ---- filters --------------------------------------------------------- */

    // "3 dishes", or "1 dish" for one.
    const dishLabel = (count) => count + ' ' + (count === 1 ? (root.dataset.dishLabel ?? '') : (root.dataset.dishesLabel ?? ''));

    // What the kiosk is narrowed down to. An empty box reads as null: ignored.
    // `types` are the ticked category chips (several can be on; none = every dish).
    const filters = { session: '', types: [], search: '', minPrice: null, maxPrice: null, minCalories: null, maxCalories: null, inStock: false, inCart: false };

    // How the cards are ordered: 'default' is the order the server sent them in.
    let sortKey = 'default';

    const numberOrNull = (input) => {
        const value = String(input?.value ?? '').trim();

        return value === '' ? null : Number(value);
    };

    // The boxes, read back into the state above.
    const readFilters = () => {
        filters.search = (searchInput?.value ?? '').trim().toLowerCase();
        filters.minPrice = numberOrNull(minPriceInput);
        filters.maxPrice = numberOrNull(maxPriceInput);
        filters.minCalories = numberOrNull(minCaloriesInput);
        filters.maxCalories = numberOrNull(maxCaloriesInput);
        filters.inStock = Boolean(inStockInput?.checked);
        filters.inCart = Boolean(inCartInput?.checked);
    };

    // One dish against everything the customer narrowed down to.
    const shows = (dish) => {
        const price = Number(dish.price ?? 0);
        const calories = Number(dish.calories ?? 0);
        // Types are matched by name: the rail groups them that way, so two type
        // rows sharing a name stay one category.
        const types = (dish.dish_types ?? []).map((type) => String(type.type_name));

        if (filters.session !== '' && dish.session_type !== filters.session) {
            return false;
        }

        // A dish shows when it has ANY ticked category.
        if (filters.types.length > 0 && ! filters.types.some((picked) => types.includes(picked))) {
            return false;
        }

        if (filters.search !== '' && ! String(dish.dish_name ?? '').toLowerCase().includes(filters.search)) {
            return false;
        }

        if (filters.minPrice !== null && price < filters.minPrice) {
            return false;
        }

        if (filters.maxPrice !== null && price > filters.maxPrice) {
            return false;
        }

        if (filters.minCalories !== null && calories < filters.minCalories) {
            return false;
        }

        if (filters.maxCalories !== null && calories > filters.maxCalories) {
            return false;
        }

        if (filters.inStock && Number(dish.available_stock ?? 0) < 1) {
            return false;
        }

        if (filters.inCart && ! lines.has(Number(dish.ready_to_eat_meal_session_dish_id))) {
            return false;
        }

        return true;
    };

    // How many filters are doing something, for the badge on the button.
    const activeFilters = () => [filters.minPrice, filters.maxPrice, filters.minCalories, filters.maxCalories]
        .filter((value) => value !== null).length + (filters.inStock ? 1 : 0) + (filters.inCart ? 1 : 0);

    // The cards are hidden rather than taken out: the page already has them all,
    // so narrowing the menu is instant and costs nothing.
    const applyFilters = () => {
        let showing = 0;

        for (const card of document.querySelectorAll('[data-dish-card]')) {
            const dish = dishesById.get(Number(card.dataset.dishCard));
            const visible = dish ? shows(dish) : true;

            card.classList.toggle('hidden', ! visible);
            showing += visible ? 1 : 0;
        }

        const active = activeFilters();

        if (filterCount) {
            filterCount.textContent = String(active);
            filterCount.classList.toggle('hidden', active === 0);
        }

        if (menuCount) {
            menuCount.textContent = dishLabel(showing);
        }

        menuEmpty?.classList.toggle('hidden', showing > 0);
    };

    // The cards keep the order the server gave them; remember it so "Default" can go back.
    const gridCards = [...document.querySelectorAll('[data-dish-card]')];

    gridCards.forEach((card, index) => {
        card.dataset.order = String(index);
    });

    const SORTERS = {
        default: (a, b) => Number(a.card.dataset.order) - Number(b.card.dataset.order),
        'price-asc': (a, b) => Number(a.dish.price) - Number(b.dish.price),
        'price-desc': (a, b) => Number(b.dish.price) - Number(a.dish.price),
        name: (a, b) => String(a.dish.dish_name).localeCompare(String(b.dish.dish_name)),
        // A dish with no calorie figure goes last.
        calories: (a, b) => (Number(a.dish.calories) || Infinity) - (Number(b.dish.calories) || Infinity),
        stock: (a, b) => Number(b.dish.available_stock ?? 0) - Number(a.dish.available_stock ?? 0),
    };

    // Put the cards back in the grid in the chosen order. Moving a node keeps it
    // alive (the clicks are delegated), so nothing else has to be rewired.
    const applySort = () => {
        const host = gridCards[0]?.parentElement;

        if (! host) {
            return;
        }

        const rows = gridCards
            .map((card) => ({ card, dish: dishesById.get(Number(card.dataset.dishCard)) ?? {} }))
            .sort((a, b) => (SORTERS[sortKey] ?? SORTERS.default)(a, b) || SORTERS.default(a, b));

        for (const row of rows) {
            host.append(row.card);
        }
    };

    /* ---- the Sort and Filter dropdowns ---------------------------------- */

    const popovers = [...document.querySelectorAll('[data-popover]')];

    const closePopovers = (except = null) => {
        for (const panel of popovers) {
            if (panel === except) {
                continue;
            }

            setPanel(panel, false);
            document.querySelector('[aria-controls="' + panel.id + '"]')?.setAttribute('aria-expanded', 'false');
        }
    };

    // Only the buttons of THESE dropdowns: the bell and the account menu in the shell have popups
    // too, are not swapped on navigation, and must never get a listener from a page.
    const popoverToggles = popovers
        .map((panel) => document.querySelector('[aria-controls="' + panel.id + '"]'))
        .filter(Boolean);

    for (const toggle of popoverToggles) {
        toggle.addEventListener('click', () => {
            const panel = document.getElementById(toggle.getAttribute('aria-controls'));

            if (! panel) {
                return;
            }

            closePopovers(panel);

            const open = ! panelIsOpen(panel);

            setPanel(panel, open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    // A click anywhere else (or Escape) puts the dropdowns away.
    document.addEventListener('click', (event) => {
        if (! event.target.closest('[data-popover]') && ! popoverToggles.some((toggle) => toggle.contains(event.target))) {
            closePopovers();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closePopovers();
        }
    });

    sortPanel?.addEventListener('click', (event) => {
        const option = event.target.closest('[data-sort]');

        if (! option) {
            return;
        }

        sortKey = option.dataset.sort;

        for (const other of sortPanel.querySelectorAll('[data-sort]')) {
            other.setAttribute('aria-checked', other === option ? 'true' : 'false');
        }

        if (sortLabel) {
            sortLabel.textContent = option.textContent.trim();
        }

        applySort();
        closePopovers();
    });

    // The picked category is filled in, the rest stay outlined.
    const paintChips = () => {
        for (const chip of typeChips) {
            const name = chip.dataset.filterType ?? '';
            // The first chip (no name) is "All": on while no category is ticked.
            const picked = name === '' ? filters.types.length === 0 : filters.types.includes(name);

            chip.className = picked ? (typeHost?.dataset.chipOn ?? '') : (typeHost?.dataset.chipOff ?? '');
            chip.setAttribute('aria-pressed', picked ? 'true' : 'false');
        }
    };

    for (const chip of typeChips) {
        chip.addEventListener('click', () => {
            const name = chip.dataset.filterType ?? '';

            if (name === '') {
                filters.types = [];
            } else {
                // Each category chip is a checkbox: click to add it, click again to drop it.
                filters.types = filters.types.includes(name)
                    ? filters.types.filter((picked) => picked !== name)
                    : [...filters.types, name];
            }

            paintChips();
            applyFilters();
        });
    }

    const sessionTabs = [...root.querySelectorAll('[data-filter-session]')];

    for (const tab of sessionTabs) {
        tab.addEventListener('click', () => {
            filters.session = tab.dataset.filterSession ?? '';
            sessionTabs.forEach((other) => other.setAttribute('aria-pressed', other === tab ? 'true' : 'false'));
            applyFilters();
        });
    }

    for (const input of allFilterInputs) {
        input?.addEventListener('input', () => {
            readFilters();
            applyFilters();
        });
    }

    filterClear?.addEventListener('click', () => {
        for (const input of allFilterInputs) {
            if (input?.type === 'checkbox') {
                input.checked = false;
            } else if (input) {
                input.value = '';
            }
        }

        filters.types = [];
        readFilters();
        paintChips();
        applyFilters();
    });

    /* ---- steps ----------------------------------------------------------- */

    // The steps the bar counts, in order. The discount step is only there while a discount is on offer
    // (the list can shrink after a refused order). The receipt is past all of them.
    const stepList = () => (discounts.length > 0 ? ['review', 'discount', 'payment', 'confirm'] : ['review', 'payment', 'confirm']);

    // The step before this one, skipping the discount step when it is not counted.
    const stepBefore = (from) => {
        const list = stepList();

        return list[Math.max(0, list.indexOf(from) - 1)];
    };

    const stepLabels = {};

    for (const dot of document.querySelectorAll('[data-step-dot]')) {
        stepLabels[dot.dataset.stepDot] = dot.dataset.stepName;
    }

    stepLabels.placed = root.dataset.placedLabel ?? 'Order Placed';

    const showStep = (next) => {
        // No discount on offer (any more): there is no such step, go on to the payment.
        step = next === 'discount' && discounts.length === 0 ? 'payment' : next;

        const list = stepList();

        // 0-based: 'placed' is past the steps the bar counts.
        const currentIndex = step === 'placed' ? list.length : list.indexOf(step);
        const progress = step === 'placed' ? 100 : Math.round(((currentIndex + 1) / list.length) * 100);

        for (const panel of document.querySelectorAll('[data-step-panel]')) {
            panel.classList.toggle('hidden', panel.dataset.stepPanel !== step);
        }

        // Progress bar and dots: what is behind us reads as done.
        if (progressFill) {
            progressFill.style.width = progress + '%';
        }

        if (progressBar) {
            progressBar.setAttribute('aria-valuenow', String(progress));
        }

        if (stepsNav) {
            // Equal columns where every name is printed; on a phone only the current one is, so it gets the room.
            stepsNav.style.gridTemplateColumns = window.matchMedia('(min-width: 640px)').matches
                ? 'repeat(' + list.length + ', minmax(0, 1fr))'
                : list.map((key) => 'minmax(0, ' + (key === step ? '2.6fr' : '1fr') + ')').join(' ');
        }

        for (const dot of document.querySelectorAll('[data-step-dot]')) {
            const key = dot.dataset.stepDot;
            const index = list.indexOf(key);
            const item = dot.closest('li');

            // A step that is not counted (the discount, while none is on offer) leaves the bar.
            item?.classList.toggle('hidden', index === -1);
            item?.classList.toggle('flex', index !== -1);

            if (index === -1) {
                continue;
            }

            // Everything before the current step reads as done; the receipt is
            // past all of them.
            const state = index < currentIndex ? 'done' : (index === currentIndex ? 'active' : 'todo');

            dot.className = 'flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full border text-xs font-semibold ' + (
                state === 'todo'
                    ? 'border-gray-300 bg-white text-gray-400 dark:border-gray-600 dark:bg-gray-700'
                    : 'border-indigo-600 bg-indigo-600 text-white'
            );

            dot.textContent = state === 'done' ? '✓' : String(index + 1);

            const caption = document.querySelector('[data-step-caption="' + key + '"]');

            if (caption) {
                // On a phone only the current step keeps its name (three names do not fit and truncated).
                caption.className = (state === 'active' ? '' : 'hidden sm:block ') + 'truncate text-xs font-medium ' + (
                    state === 'todo' ? 'text-gray-400 dark:text-gray-500' : 'text-indigo-700 dark:text-indigo-300'
                );
            }
        }

        if (stepName) {
            stepName.textContent = stepLabels[step] ?? '';
        }

        if (stepProgress) {
            // "Step 2 of 4" — the receipt is not one of the counted steps.
            stepProgress.textContent = step === 'placed'
                ? (stepLabels.placed ?? '')
                : (root.dataset.stepProgress ?? '').replace(':current', String(currentIndex + 1)).replace(':total', String(list.length));
        }

        // Footer: the labels, and what is possible from here.
        backButton?.classList.toggle('hidden', step === 'placed');

        if (step === 'review') {
            // "Proceed to Payment" goes to the payment; with a discount step in between it is "Continue".
            nextButton.textContent = discounts.length > 0
                ? (root.dataset.nextPayment ?? 'Continue')
                : (root.dataset.nextReview ?? nextButton.textContent);
            nextButton.disabled = lines.size === 0;
        }

        if (step === 'discount') {
            nextButton.textContent = root.dataset.nextReview ?? 'Proceed to Payment';
            nextButton.disabled = false;
        }

        if (step === 'payment') {
            nextButton.textContent = root.dataset.nextPayment ?? 'Continue';
            nextButton.disabled = false;
        }

        if (step === 'confirm') {
            nextButton.textContent = root.dataset.nextConfirm ?? 'Place Order';
            nextButton.disabled = false;
        }

        if (step === 'placed') {
            nextButton.textContent = root.dataset.nextPlaced ?? 'Done';
            nextButton.disabled = false;
        }

        if (backButton) {
            backButton.textContent = step === 'review'
                ? (root.dataset.backMenu ?? 'Back to Menu')
                : (root.dataset.backStep ?? 'Back');
        }

        showErrors([]);
    };

    /* ---- payment: the two choices ---------------------------------------- */

    const choiceButtons = [...document.querySelectorAll('[data-pay-choice]')];
    const choicePanels = [...document.querySelectorAll('[data-pay-panel]')];

    const idleTile = 'border-gray-200 bg-white hover:border-indigo-300 hover:bg-indigo-50/40 dark:border-gray-600 dark:bg-gray-700/40 dark:hover:border-indigo-500 dark:hover:bg-indigo-900/20';
    const pickedTile = 'border-gray-900 bg-gray-50 ring-2 ring-gray-200 dark:border-gray-300 dark:bg-gray-700/60 dark:ring-gray-600';

    const renderChoice = () => {
        for (const button of choiceButtons) {
            const picked = button.dataset.payChoice === choice;

            button.className = 'flex w-full items-start gap-3 rounded-2xl border p-4 text-left transition focus:outline-none focus:ring-4 focus:ring-indigo-200 dark:focus:ring-indigo-900 ' + (picked ? pickedTile : idleTile);

            // A bank / e-wallet method is open: cash steps out of the way too.
            button.classList.toggle('hidden', choice === 'bank');

            const check = button.querySelector('[data-pay-check]');

            if (check) {
                check.classList.toggle('hidden', ! picked);
                check.classList.toggle('flex', picked);
            }
        }

        for (const panel of choicePanels) {
            panel.classList.toggle('hidden', panel.dataset.payPanel !== choice);
        }
    };

    choiceButtons.forEach((button) => {
        button.addEventListener('click', () => {
            choice = button.dataset.payChoice;

            // Cash needs nothing else: no bank method stays ticked.
            methodId = null;

            renderChoice();
            renderMethods();
            showErrors([]);

            // Cash has nothing to fill in, so go straight to the confirmation.
            // (Back returns to this list.)
            if (choice === 'cash') {
                renderConfirm();
                showStep('confirm');
            }
        });
    });

    /* ---- payment: the bank / e-wallet list ------------------------------- */

    const methodTemplate = (method) => {
        const picked = Number(method.method_id) === Number(methodId);
        // One method picked: the others step out of the way, this one spans the row.
        const others = methodId !== null && ! picked;
        const account = [method.account_name, method.account_number].filter(Boolean).join(' · ');

        return `
            <button type="button" data-method-id="${method.method_id}" aria-expanded="${picked ? 'true' : 'false'}"
                    class="flex w-full items-center gap-3 rounded-2xl border px-4 py-3 text-left transition focus:outline-none focus:ring-4 focus:ring-indigo-200 dark:focus:ring-indigo-900 ${picked ? pickedTile + ' sm:col-span-2' : idleTile}${others ? ' hidden' : ''}">
                <span class="flex h-9 w-9 flex-shrink-0 items-center justify-center overflow-hidden rounded-lg bg-white ring-1 ring-gray-200 dark:bg-gray-700 dark:ring-gray-600">
                    ${method.qr_image
                        ? `<img src="${escapeHtml(method.qr_image)}" alt="" class="h-full w-full object-contain p-0.5" onerror="this.remove()">`
                        : '<svg class="h-5 w-5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 1.5H8.25A2.25 2.25 0 0 0 6 3.75v16.5a2.25 2.25 0 0 0 2.25 2.25h7.5A2.25 2.25 0 0 0 18 20.25V3.75a2.25 2.25 0 0 0-2.25-2.25H13.5" /></svg>'}
                </span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-sm font-semibold text-gray-900 dark:text-white">${escapeHtml(method.method_name)}</span>
                    ${account ? `<span class="mt-0.5 block truncate text-xs text-gray-500 dark:text-gray-400">${escapeHtml(account)}</span>` : ''}
                </span>
                ${picked ? `<span class="flex-shrink-0 text-xs font-medium text-indigo-600 dark:text-indigo-400">${escapeHtml(root.dataset.changeLabel ?? '')}</span>` : ''}
                <!-- A chevron, not a radio dot: the row opens its panel below it. -->
                <svg class="h-4 w-4 flex-shrink-0 transition-transform duration-200 ${picked ? 'rotate-90 text-indigo-600 dark:text-indigo-400' : 'text-gray-400'}" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6" /></svg>
            </button>`;
    };

    // The file name a saved QR gets: "gcash-qr.png".
    const qrFileName = (method) => {
        const extension = (String(method.qr_image).split('?')[0].match(/\.(png|jpe?g|gif|webp)$/i) ?? [])[0] ?? '.png';
        const slug = String(method.method_name).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'payment';

        return slug + '-qr' + extension;
    };

    // The panel with the details and the reference / proof inputs is one DOM
    // node that moves under the picked row, so what was typed or uploaded in it
    // survives the list being redrawn.
    const bankPanel = document.querySelector('[data-pay-panel="bank"]');
    const bankPanelHome = bankPanel?.parentElement ?? null;

    const renderMethods = () => {
        if (! bankMethodsHost) {
            return;
        }

        // Park the panel outside the list first: redrawing the list would
        // otherwise throw the panel (and the inputs in it) away.
        if (bankPanel && bankPanelHome) {
            bankPanelHome.append(bankPanel);
        }

        // No bank methods: nothing to list (the view already warns when there is
        // no payment option at all).
        bankMethodsHost.innerHTML = bankMethods.map(methodTemplate).join('');

        // The chosen method, shown in full: where to send the money.
        const method = pickedMethod();

        // Open the panel right under the picked row.
        if (method && bankPanel) {
            bankMethodsHost.querySelector('[data-method-id="' + method.method_id + '"]')?.after(bankPanel);
        }

        if (! methodDetails || ! paymentFields) {
            return;
        }

        methodDetails.classList.toggle('hidden', ! method);
        paymentFields.classList.toggle('hidden', ! method);

        if (! method) {
            return;
        }

        methodDetails.innerHTML = `
            <div class="flex flex-col gap-4 sm:flex-row sm:items-start">
                ${method.qr_image
                    ? `<div class="mx-auto flex-shrink-0 sm:mx-0">
                           <img src="${escapeHtml(method.qr_image)}" alt="${escapeHtml(method.method_name)}" data-zoom data-zoom-caption="${escapeHtml(method.method_name)}" title="${escapeHtml(root.dataset.zoomHint ?? '')}"
                                class="h-40 w-40 cursor-zoom-in rounded-xl bg-white object-contain p-1 ring-1 ring-gray-200 dark:ring-gray-600">
                       </div>`
                    : ''}
                <div class="min-w-0 flex-1">
                    <p class="text-xs text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.scanLabel ?? '')}</p>
                    <dl class="mt-3 space-y-2 text-sm">
                        <div>
                            <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.methodLabel ?? '')}</dt>
                            <dd class="text-gray-900 dark:text-white">${escapeHtml(method.method_name)}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.accountNameLabel ?? '')}</dt>
                            <dd class="text-gray-900 dark:text-white">${escapeHtml(method.account_name || '—')}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.accountNumberLabel ?? '')}</dt>
                            <dd class="tabular-nums text-gray-900 dark:text-white">${escapeHtml(method.account_number || '—')}</dd>
                        </div>
                    </dl>
                </div>
            </div>
            ${method.qr_image
                ? `<a href="${escapeHtml(method.qr_image)}" download="${escapeHtml(qrFileName(method))}"
                      class="mt-4 inline-flex w-full items-center justify-center gap-2 rounded-full border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-100 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600">
                       <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v11m0 0-4-4m4 4 4-4M5 19h14" /></svg>
                       ${escapeHtml(root.dataset.saveQrLabel ?? 'Save QR')}
                   </a>`
                : ''}`;
    };

    bankMethodsHost?.addEventListener('click', (event) => {
        const button = event.target.closest('[data-method-id]');

        if (! button) {
            return;
        }

        const clicked = Number(button.dataset.methodId);

        // Tapping the open method again closes its panel.
        if (clicked === Number(methodId)) {
            methodId = null;
            choice = null;

            renderChoice();
            renderMethods();
            showErrors([]);

            return;
        }

        methodId = clicked;
        choice = 'bank';

        renderChoice();
        renderMethods();
        showErrors([]);

        // Where to send the money is what the customer needs next: bring the
        // details into view instead of leaving them below the fold.
        methodDetails?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    });

    /* ---- payment: the proof of payment ----------------------------------- */

    const setupProofUpload = () => {
        const zone = document.querySelector('#proof-drop-zone');
        const input = document.querySelector('#proof-image');
        const preview = document.querySelector('#proof-image-preview');
        const remove = document.querySelector('#proof-remove-image');
        const uploadContent = document.querySelector('#proof-upload-content');
        const wrapper = document.querySelector('#proof-image-wrapper');
        const info = document.querySelector('#proof-file-info');

        if (! zone || ! input || ! preview) {
            return;
        }

        // The hidden input covers the zone, so clicking the zone already opens
        // the picker; the zone's own handler skips the input and the X.
        zone.addEventListener('click', (event) => {
            if (event.target === input || (remove && remove.contains(event.target))) {
                return;
            }

            input.click();
        });

        const highlight = (on) => {
            zone.classList.toggle('border-indigo-400', on);
            zone.classList.toggle('bg-indigo-50/60', on);
        };

        ['dragenter', 'dragover'].forEach((event) => {
            zone.addEventListener(event, (e) => { e.preventDefault(); e.stopPropagation(); highlight(true); });
        });

        ['dragleave', 'drop'].forEach((event) => {
            zone.addEventListener(event, (e) => { e.preventDefault(); e.stopPropagation(); highlight(false); });
        });

        zone.addEventListener('drop', (e) => {
            const files = e.dataTransfer?.files;

            if (! files?.length) {
                return;
            }

            const transfer = new DataTransfer();
            transfer.items.add(files[0]);
            input.files = transfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });

        const showPreview = (file) => {
            proofFile = file && file.type.startsWith('image/') ? file : null;

            if (! proofFile) {
                preview.src = '';
                preview.classList.add('hidden');
                wrapper?.classList.add('hidden');
                uploadContent?.classList.remove('hidden');
                info && (info.textContent = info.dataset.default ?? '');

                return;
            }

            const reader = new FileReader();
            reader.onload = (event) => {
                preview.src = event.target.result;
                preview.classList.remove('hidden');
                wrapper?.classList.remove('hidden');
                uploadContent?.classList.add('hidden');
                info && (info.textContent = proofFile.name + ' · ' + Math.max(1, Math.round(proofFile.size / 1024)) + ' KB');
            };
            reader.readAsDataURL(proofFile);
        };

        input.addEventListener('change', () => showPreview(input.files?.[0] ?? null));

        remove?.addEventListener('click', () => {
            input.value = '';
            showPreview(null);
        });
    };

    setupProofUpload();

    /* ---- the confirm step, and the receipt ------------------------------- */

    const paymentSummary = () => {
        const method = choice === 'bank' ? pickedMethod() : cashMethod;
        const name = method?.method_name ?? '—';
        const reference = referenceInput?.value.trim() ?? '';

        return `
            <div class="rounded-2xl bg-gray-50 dark:bg-gray-700/40">
                <h5 class="border-b border-gray-200 px-4 py-2 text-sm font-semibold text-gray-900 dark:border-gray-700 dark:text-white">${escapeHtml(root.dataset.methodLabel ?? '')}</h5>
                <dl class="space-y-2 px-4 py-3 text-sm">
                    <div class="flex items-start justify-between gap-4">
                        <dt class="text-gray-500 dark:text-gray-400">${escapeHtml(name)}</dt>
                        <dd class="text-right font-medium text-gray-900 dark:text-white">${money(payable())}</dd>
                    </div>
                    ${reference ? `<div class="flex items-start justify-between gap-4">
                        <dt class="text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.referenceLabel ?? '')}</dt>
                        <dd class="text-right tabular-nums text-gray-900 dark:text-white">${escapeHtml(reference)}</dd>
                    </div>` : ''}
                    ${proofFile ? `<div class="flex items-center justify-between gap-4">
                        <dt class="text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.proofLabel ?? '')}</dt>
                        <dd class="flex items-center gap-2 text-right text-gray-900 dark:text-white">
                            <img src="${proofPreviewSrc()}" alt="" data-zoom data-zoom-caption="${escapeHtml(root.dataset.proofLabel ?? '')}" class="h-10 w-10 cursor-zoom-in rounded-lg object-cover ring-1 ring-gray-200 dark:ring-gray-600">
                            <span class="max-w-[10rem] truncate text-xs">${escapeHtml(proofFile.name)}</span>
                        </dd>
                    </div>` : ''}
                </dl>
            </div>`;
    };

    const proofPreviewSrc = () => document.querySelector('#proof-image-preview')?.getAttribute('src') ?? '';

    const renderConfirm = () => {
        const rows = [...lines.values()];

        // Dishes of both kinds become two orders: say so before it is sent.
        const kinds = new Set([...lines.keys()].map((id) => dishesById.get(id)?.session_type));
        document.querySelector('#checkout-split-note')?.classList.toggle('hidden', kinds.size < 2);

        confirmSummary.innerHTML = `
            <div class="rounded-2xl bg-gray-50 dark:bg-gray-700/40">
                <h5 class="border-b border-gray-200 px-4 py-2 text-sm font-semibold text-gray-900 dark:border-gray-700 dark:text-white">
                    ${escapeHtml(root.dataset.linesLabel ?? '')}
                    <span class="ml-1 font-normal text-gray-500 dark:text-gray-400">${escapeHtml(countLabel(itemCount()))}</span>
                </h5>
                <ul class="divide-y divide-gray-100 dark:divide-gray-700/70">
                    ${rows.map((line) => `
                        <li class="flex items-center justify-between gap-4 px-4 py-2 text-sm">
                            <span class="min-w-0 flex-1 truncate text-gray-800 dark:text-gray-200">
                                <span class="tabular-nums text-gray-500 dark:text-gray-400">${line.quantity}×</span> ${escapeHtml(line.name)}${tagHtml(line.tag)}
                                ${line.noRice > 0 ? `<span class="text-xs text-gray-500 dark:text-gray-400">(${line.noRice} ${escapeHtml(root.dataset.riceNoneLabel ?? '')})</span>` : ''}
                            </span>
                            <span class="tabular-nums text-gray-900 dark:text-white">${money(lineTotal(line))}</span>
                        </li>`).join('')}
                </ul>
                ${pickedDiscount() ? `
                    <div class="space-y-1 border-t border-gray-200 px-4 py-2 text-sm dark:border-gray-700">
                        <div class="flex items-center justify-between gap-4">
                            <span class="text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.subtotalLabel ?? '')}</span>
                            <span class="tabular-nums text-gray-900 dark:text-white">${money(total())}</span>
                        </div>
                        <div class="flex items-center justify-between gap-4">
                            <span class="min-w-0 truncate text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.discountLabel ?? '')}: ${escapeHtml(pickedDiscount().name)} (${escapeHtml(percentText(pickedDiscount().percent))}%)</span>
                            <span class="tabular-nums text-gray-900 dark:text-white">−${money(discountAmount())}</span>
                        </div>
                    </div>` : ''}
                <div class="flex items-center justify-between border-t border-gray-200 px-4 py-3 dark:border-gray-700">
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-300">${escapeHtml(root.dataset.totalLabel ?? 'Total')}</span>
                    <span class="text-base font-semibold tabular-nums text-gray-900 dark:text-white">${money(payable())}</span>
                </div>
            </div>
            ${pickedDiscount()?.requires_proof ? `<p class="rounded-xl bg-amber-50 p-3 text-xs text-amber-800 dark:bg-amber-900/30 dark:text-amber-200">${escapeHtml(root.dataset.discountCheckNote ?? '')}</p>` : ''}
            ${paymentSummary()}`;
    };

    const renderReceipt = () => {
        placedSummary.innerHTML = `
            <div class="py-2 text-center">
                <span class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-green-100 text-green-600 dark:bg-green-900/40 dark:text-green-300">
                    <svg class="h-7 w-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m4.5 12.75 6 6 9-13.5" />
                    </svg>
                </span>
                <h4 class="mt-3 text-lg font-semibold text-gray-900 dark:text-white">${escapeHtml(root.dataset.placedLabel ?? '')}</h4>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">${escapeHtml(countLabel(receipt.items))} · ${money(receipt.total)}</p>

                <dl class="mx-auto mt-4 max-w-sm space-y-2 rounded-2xl bg-gray-50 px-4 py-3 text-left text-sm dark:bg-gray-700/40">
                    <div class="flex items-center justify-between gap-4">
                        <dt class="text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.orderLabel ?? '')}</dt>
                        <dd class="font-medium tabular-nums text-gray-900 dark:text-white">${escapeHtml(receipt.number)}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-4">
                        <dt class="text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.methodLabel ?? '')}</dt>
                        <dd class="text-gray-900 dark:text-white">${escapeHtml(receipt.method)}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-4">
                        <dt class="text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.totalLabel ?? 'Total')}</dt>
                        <dd class="text-gray-900 dark:text-white">${money(receipt.total)}</dd>
                    </div>
                    ${receipt.discountName && receipt.discountAmount > 0 ? `
                    <div class="flex items-center justify-between gap-4">
                        <dt class="text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.discountLabel ?? '')}: ${escapeHtml(receipt.discountName)}</dt>
                        <dd class="text-gray-900 dark:text-white">−${money(receipt.discountAmount)}</dd>
                    </div>` : ''}
                </dl>

                ${receipt.discountStatus === 'pending' ? `<p class="mx-auto mt-3 max-w-sm rounded-xl bg-amber-50 p-3 text-xs text-amber-800 dark:bg-amber-900/30 dark:text-amber-200">${escapeHtml(root.dataset.discountWaitingLabel ?? '')}</p>` : ''}

                ${receipt.snack ? `<p class="mx-auto mt-3 max-w-sm rounded-xl bg-gray-50 p-3 text-sm font-medium text-gray-800 dark:bg-gray-700/40 dark:text-gray-100">${escapeHtml(root.dataset.snackPickup ?? '')}</p>` : ''}

                <p class="mx-auto mt-3 max-w-sm text-xs text-gray-500 dark:text-gray-400">${escapeHtml(root.dataset.verifyingLabel ?? '')}</p>

                ${root.dataset.myOrdersUrl ? `
                    <a href="${escapeHtml(root.dataset.myOrdersUrl)}"
                       class="mt-4 inline-flex items-center justify-center rounded-full border border-gray-200 bg-white px-5 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-100 focus:outline-none focus:ring-4 focus:ring-gray-200 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600">
                        ${escapeHtml(root.dataset.myOrdersLabel ?? '')}
                    </a>` : ''}
            </div>`;
    };

    /* ---- moving between the steps ---------------------------------------- */

    // The stock the server returns (after an order, on a refused order, and on
    // every live refresh), keyed by ready_to_eat_meal_session_dish_id. A dish missing from the map
    // was turned off or left the session: it reads as sold out.
    // Returns what had to change in the customer's cart, so the caller can tell them.
    const applyStock = (stock) => {
        for (const card of document.querySelectorAll('[data-dish-card]')) {
            const id = Number(card.dataset.dishCard);
            const left = Number(stock[id] ?? 0);
            const dish = dishesById.get(id);

            // The dish map is what the modal reads, so it moves with the card.
            if (dish) {
                dish.available_stock = left;
            }

            setStock(card, left);
        }

        // The cart may hold more than is left now. Take the dish out when it sold
        // out, or lower the amount to what remains, and remember each change.
        const changes = [];

        for (const line of [...lines.values()]) {
            const left = Number(stock[line.id] ?? 0);

            line.stock = left;

            if (left < 1) {
                lines.delete(line.id);
                changes.push((root.dataset.stockGone ?? '').replace(':dish', line.name));
            } else if (line.quantity > left) {
                line.quantity = left;
                clampNoRice(line);
                changes.push((root.dataset.stockReduced ?? '').replace(':dish', line.name).replace(':left', String(left)));
            }
        }

        // renderCart() also re-syncs the steppers, so they may not promise more
        // than is left.
        renderCart();

        return changes;
    };

    // The ala carte state the server sent (the live poll sends the switch and the rice price; a refused
    // order also lists the dishes that can go without rice). Takes "no rice" off a line that can no longer
    // have it and warns about a moved rice price. The caller redraws the cart (applyStock does).
    const applyAlaCarte = (next) => {
        if (! next || typeof next !== 'object') {
            return [];
        }

        const before = ricePrice();

        alaCarte = {
            enabled: Boolean(next.enabled),
            rice_price: Number(next.rice_price ?? 0),
            // The poll sends no list of dishes: keep the one the page has.
            dishes: Array.isArray(next.dishes) ? next.dishes.map(Number) : (alaCarte.dishes ?? []),
        };

        const changes = [];

        for (const line of lines.values()) {
            if (line.noRice < 1) {
                continue;
            }

            if (! canGoWithoutRice(line.id)) {
                line.noRice = 0;
                changes.push((root.dataset.riceGone ?? '').replace(':dish', line.name));
            } else if (ricePrice() !== before) {
                changes.push((root.dataset.riceChanged ?? '').replace(':price', money(ricePrice())));
            }
        }

        return [...new Set(changes)];
    };

    // The prices the server sent (live refresh, or a refused order), keyed by
    // ready_to_eat_meal_session_dish_id. A changed price moves the card's pill, the dish data the
    // modal / sort / price filter read, and the cart line. Returns one message per
    // dish that is IN THE CART, so the customer is told before they pay; a dish
    // they are only browsing just shows its new price.
    const applyPrices = (prices) => {
        const changes = [];
        let moved = false;

        for (const [key, value] of Object.entries(prices ?? {})) {
            const id = Number(key);
            const price = Number(value);
            const dish = dishesById.get(id);

            if (! dish || Number.isNaN(price) || Number(dish.price) === price) {
                continue;
            }

            const before = Number(dish.price);

            dish.price = price;
            moved = true;

            const label = document.querySelector('[data-price-label="' + id + '"]');

            if (label) {
                label.textContent = money(price);
            }

            const line = lines.get(id);

            if (line) {
                line.price = price;
                changes.push((root.dataset.priceChanged ?? '')
                    .replace(':dish', line.name)
                    .replace(':price', money(price))
                    .replace(':old', money(before)));
            }
        }

        // The price boxes and the price sort read the dish data.
        if (moved) {
            applyFilters();
            applySort();
        }

        return changes;
    };

    /* ---- live stock ------------------------------------------------------ */

    // The stock moves while the customer browses: other people order, staff
    // cancel. Instead of a stale number that fails at checkout, the menu asks the
    // server for the numbers every few seconds. Plain polling on purpose: one tiny
    // GET, no websocket server to run, works on any hosting.
    const POLL_MS = 1000;
    const liveDot = document.querySelector('#stock-live');
    const liveLabel = liveDot?.querySelector('[data-live-label]');
    let pollTimer = null;
    let polling = false;

    const setLive = (online) => {
        if (! liveDot) {
            return;
        }

        liveDot.dataset.state = online ? 'live' : 'offline';

        if (liveLabel) {
            liveLabel.textContent = online ? (root.dataset.liveLabel ?? '') : (root.dataset.offlineLabel ?? '');
        }
    };

    // Tell the customer what changed in their cart, and walk them back to the
    // cart when they were further along, so they see it before paying.
    const reportCartChanges = (changes) => {
        if (changes.length === 0) {
            return;
        }

        changes.slice(0, 3).forEach((message) => showToast(message, 'warning'));

        if (step === 'discount' || step === 'payment' || step === 'confirm') {
            showStep('review');
        }
    };

    const refreshStock = async () => {
        // Not while an order is in flight (its own answer carries the stock), and
        // not when nobody can see the page.
        if (! stockUrl || ! sessionFields.length || polling || placing || sessionClosed || document.hidden || ! root.isConnected) {
            return;
        }

        polling = true;

        try {
            const response = await fetch(stockUrl + '?' + new URLSearchParams(sessionFields), {
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
                cache: 'no-store',
            });

            if (! response.ok) {
                setLive(false);

                return;
            }

            const payload = await response.json();

            // An order may have been placed while this request was in the air; its
            // answer is newer than ours, so drop this one.
            if (placing) {
                return;
            }

            setLive(true);

            if (payload.live === false) {
                sessionClosed = true;
                setLive(false);
                showToast(root.dataset.sessionEnded ?? '', 'warning');

                return;
            }

            // Prices first: applyStock() redraws the cart, which then shows them.
            const priceChanges = applyPrices(payload.prices);
            // Ala carte before the stock: applyStock() redraws the cart with whatever it changed.
            const riceChanges = applyAlaCarte(payload.ala_carte);

            reportCartChanges([...priceChanges, ...riceChanges, ...applyStock(payload.stock ?? {})]);
        } catch (error) {
            setLive(false);
        } finally {
            polling = false;
        }
    };

    // A chain of timeouts rather than setInterval: the next request is only
    // planned once the last one is done, and a little jitter keeps a room full of
    // customers from asking at the very same second.
    const scheduleRefresh = () => {
        clearTimeout(pollTimer);

        pollTimer = setTimeout(async () => {
            // The person went to another page by soft navigation (ui/soft-nav.js): this menu is
            // gone from the document, so stop asking for its stock.
            if (! root.isConnected) {
                return;
            }

            await refreshStock();

            if (! sessionClosed) {
                scheduleRefresh();
            }
        }, POLL_MS + Math.random() * 300);
    };

    // Coming back to the tab: show the real numbers now, not after the next tick.
    document.addEventListener('visibilitychange', () => {
        if (! document.hidden) {
            refreshStock();
        }
    });

    window.addEventListener('online', refreshStock);

    // One key per distinct cart + payment method; see `orderKey` above.
    const newKey = () => (window.crypto?.randomUUID ? window.crypto.randomUUID() : Date.now().toString(36) + Math.random().toString(36).slice(2));

    const orderKeyFor = (methodIdentifier) => {
        // The price is part of the order: the same cart at another price is another order.
        // Plates without rice (and the rice price) are part of the order too.
        const fingerprint = [...lines.values()].map((line) => line.id + 'x' + line.quantity + '@' + line.price + 'n' + line.noRice).sort().join(',')
            + '|' + ricePrice() + '|' + methodIdentifier
            // Another discount is another order (and another total).
            + '|' + (pickedDiscount() ? pickedDiscount().id + '@' + pickedDiscount().percent : '');

        if (orderKey.fingerprint !== fingerprint) {
            orderKey = { value: newKey(), fingerprint };
        }

        return orderKey.value;
    };

    const placeOrder = async () => {
        if (placing) {
            return;
        }

        const method = choice === 'bank' ? pickedMethod() : cashMethod;

        if (! method) {
            showStep('payment');
            showErrors([choice === 'bank' ? (root.dataset.chooseMethod ?? '') : (root.dataset.noOptions ?? '')]);
            flagFields(paymentOptions());

            return;
        }

        // The stock refresh already saw the session close: say so now instead of
        // sending an order that is certain to be refused.
        if (sessionClosed) {
            showErrors([root.dataset.sessionEnded ?? '']);

            return;
        }

        placing = true;

        // The button says what is happening; showStep() puts the right label
        // back for whichever step we end up on.
        nextButton.disabled = true;
        nextButton.textContent = nextButton.dataset.loadingLabel ?? nextButton.textContent;

        try {
            // The order posts like a form: the lines are the items array, and the
            // proof rides along as a file.
            const data = new FormData();

            data.append('_token', csrfToken());
            sessionFields.forEach(([field, id]) => data.append(field, id));
            data.append('payment_method_id', String(method.method_id));
            data.append('idempotency_key', orderKeyFor(method.method_id));

            if (choice === 'bank' && referenceInput?.value.trim()) {
                data.append('reference_number', referenceInput.value.trim());
            }

            if (proofFile) {
                data.append('proof_of_payment', proofFile);
            }

            // The discount: only its id, the percent the customer saw and the ID picture travel. The
            // server finds the percent itself and does the math; it refuses the order when the percent
            // moved (like it does for a price).
            if (pickedDiscount()) {
                data.append('discount_id', String(pickedDiscount().id));
                data.append('expected_discount_percent', String(pickedDiscount().percent));

                if (pickedDiscount().requires_proof && discountFile) {
                    data.append('discount_proof', discountFile);
                }
            }

            for (const line of lines.values()) {
                data.append('items[' + line.id + ']', String(line.quantity));
                // The price the customer saw (and paid, for a bank order): the server
                // refuses the order when it is not the price any more.
                data.append('expected_prices[' + line.id + ']', String(line.price));

                // The plates without rice, and (below) the rice price the customer saw: the server
                // refuses the order when it is not the price any more.
                if (line.noRice > 0) {
                    data.append('ala_carte[' + line.id + ']', String(line.noRice));
                }
            }

            if ([...lines.values()].some((line) => line.noRice > 0)) {
                data.append('expected_rice_price', String(ricePrice()));
            }

            const response = await fetch(orderUrl, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
                body: data,
            });

            const payload = await response.json().catch(() => ({}));

            if (! response.ok) {
                // The order stays where it is: the customer can fix the cart or
                // the payment and send it again.
                if (payload.stock) {
                    // A dish ran out (or was turned off) while they were checking
                    // out. The answer carries the real numbers: show them, fix the
                    // cart, and go back to it instead of to the payment step.
                    applyPrices(payload.prices);
                    applyAlaCarte(payload.ala_carte);
                    applyStock(payload.stock);
                    // A discount that went away, or whose percent moved, is dealt with too.
                    applyDiscounts(payload.discounts);
                    showStep('review');
                    showErrors(messages(payload));
                    flagFields(cartRows());

                    return;
                }

                // The ID is missing or not a picture: back to the discount step, where the box is.
                if (payload.errors && (payload.errors.discount_proof || payload.errors.discount_id)) {
                    showStep('discount');
                    showErrors(messages(payload));
                    flagServerErrors(payload.errors);

                    return;
                }

                if (response.status === 409) {
                    // The same customer's other request is still being placed
                    // (double tap, second tab): wait for it, do not send again.
                    showErrors(messages(payload));
                    showStep('confirm');

                    return;
                }

                // showStep() clears the banner, so the message comes after it; then the field the
                // server named (the proof, the reference, the payment option) is flagged.
                showStep('payment');
                showErrors(messages(payload));
                flagServerErrors(payload.errors);

                return;
            }

            // Placed: the next order is a new one with a new key.
            orderKey = { value: '', fingerprint: '' };

            receipt = {
                number: payload.order_number ?? '',
                total: Number(payload.total_amount ?? 0),
                items: itemCount(),
                method: method.method_name,
                discountName: payload.discount_name ?? null,
                discountAmount: Number(payload.discount_amount ?? 0),
                discountStatus: payload.discount_status ?? 'none',
                // Read before the cart is emptied below.
                snack: [...lines.keys()].some((id) => dishesById.get(id)?.session_type === 'snack_cart'),
            };

            // Placed: empty the cart, move the stock numbers on, show the receipt.
            lines.clear();
            methodId = null;
            choice = null;
            proofFile = null;
            discountId = null;
            setDiscountFile(null);
            referenceInput && (referenceInput.value = '');

            const input = document.querySelector('#proof-image');
            input && (input.value = '');
            document.querySelector('#proof-image-preview') && (document.querySelector('#proof-image-preview').src = '');
            document.querySelector('#proof-image-wrapper')?.classList.add('hidden');
            document.querySelector('#proof-upload-content')?.classList.remove('hidden');

            renderCart();
            renderChoice();
            renderMethods();
            renderReceipt();
            showStep('placed');
            forgetChanges(backButton);
            applyStock(payload.stock ?? {});

            checkoutTotal.textContent = money(receipt.total);

            // No toast: the receipt on screen is the confirmation, and the
            // order is on the customer's own orders page.
        } catch (error) {
            console.warn('The order could not be sent.', error);
            showErrors([root.dataset.sendFailed ?? '']);
            showStep('payment');
        } finally {
            placing = false;
        }
    };

    nextButton.addEventListener('click', () => {
        showErrors([]);

        if (step === 'review') {
            if (lines.size === 0) {
                showErrors([root.dataset.emptyCart ?? '']);
                flagFields([document.querySelector('#cart-empty')]);

                return;
            }

            // With a discount on offer it has a step of its own, before the payment.
            if (discounts.length > 0) {
                renderDiscount();
                showStep('discount');

                return;
            }

            renderChoice();
            renderMethods();
            showStep('payment');

            return;
        }

        if (step === 'discount') {
            // A discount that needs an ID cannot go on without it.
            if (pickedDiscount()?.requires_proof && !discountFile) {
                showErrors([root.dataset.discountProofRequired ?? '']);
                flagFields([discountProofWrap]);

                return;
            }

            renderChoice();
            renderMethods();
            showStep('payment');

            return;
        }

        if (step === 'payment') {
            if (! choice) {
                showErrors([root.dataset.choosePayment ?? '']);
                flagFields(paymentOptions());

                return;
            }

            if (choice === 'bank' && ! pickedMethod()) {
                showErrors([root.dataset.chooseMethod ?? '']);
                flagFields(paymentOptions());

                return;
            }

            // Anything but cash is paid first, so the proof is required.
            if (choice === 'bank' && ! proofFile) {
                showErrors([root.dataset.proofRequired ?? '']);
                flagFields(proofField());

                return;
            }

            renderConfirm();
            showStep('confirm');

            return;
        }

        if (step === 'confirm') {
            placeOrder();

            return;
        }

        // The receipt: nothing left to do but close.
        emit('close-modal', 'checkout-modal');
    });

    backButton?.addEventListener('click', () => {
        showErrors([]);

        if (step === 'review') {
            confirmDiscard(backButton).then((yes) => yes && emit('close-modal', 'checkout-modal'));

            return;
        }

        if (step === 'discount') {
            showStep('review');

            return;
        }

        if (step === 'payment') {
            // Back over the discount step, when there is one.
            showStep(stepBefore('payment'));

            return;
        }

        showStep('payment');
    });

    /* ---- wiring ---------------------------------------------------------- */

    // The header's Cart button and the kiosk bar both open the checkout.
    for (const button of openCartButtons) {
        button.addEventListener('click', () => {
            showErrors([]);
            renderCart();
            renderChoice();
            renderMethods();
            showStep('review');
            emit('open-modal', 'checkout-modal');
        });
    }

    // The escape key closes the modal through Alpine, so the wizard is reset
    // when it is opened again — nothing to do here but start in a clean state.
    renderCart();
    renderChoice();
    renderMethods();
    showStep('review');
    applyFilters();

    // Last: the page is wired, so the first refresh can safely touch the cards.
    if (stockUrl && sessionFields.length) {
        scheduleRefresh();
    }
};

// Started by resources/js/ui/soft-nav.js on every visit (see <x-page-module>); what start() adds to
// document / window is removed when the page is left.
export default start;
