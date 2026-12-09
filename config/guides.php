<?php

// The page guides, keyed by route name. A page that has one gets a "?" button in the top right
// corner (ui/account-bar); it opens the guide drawn by <x-module-guide />. The words go through
// __() when drawn; keep the control names the same as the ones on the page.
//
// Write each step as a person would say it out loud: what to do, then why or what happens next.
// Short sentences, no jargon, the page's own button names in the text.
//
// A step: [title, what to do, control, scene, permission needed to see it (optional or null),
// condition (optional)]. A condition ties the step to what is switched on, so the guide never
// explains something the page does not have; "!" means "only while it is off". The names are
// the ones in <x-module-guide />.
// A scene is a small mock of that part of the screen, with sample data:
//   [type, heading, badge, rows, what happens after the control is pressed (or null)]
//   card  rows "left|right"; the control sits under them
//   form  rows "Label|value", filled in one by one; the control submits
//   list  heading = what is typed in the search box, rows "name|status"; badge says where the
//         control is: 'top' (beside the search) or 'row' (on the first row)
//   dish  heading = dish name, rows [price, stock]
//   tabs  heading = the other tabs "A|B", rows = what the chosen tab shows ("left|right")

return [

    'dashboard' => [
        'title' => 'Dashboard',
        'steps' => [
            ['Your day at a glance', 'This is the first page you see. It shows only the cards your account may follow, so what you see depends on your role. Your open orders are one press away.', 'My Orders', ['card', 'My open orders', '1', ['ORD-1042|Pending'], null]],
            ['See if ordering is open', 'The Ready-To-Eat Meal Session card tells you whether ordering is open right now and until what time. Press it to go straight to the menu while it is live.', 'Open the menu', ['card', 'Ready-To-Eat Meal Session', 'Live', ['Open until|12:00', 'Dishes offered|8'], 'Opening the menu']],
            ['Switch between sections', 'Cards are grouped into tabs so each topic stays together. A dot on a tab means something in it needs a look, so check those first.', 'Next tab', ['tabs', 'This tab', null, ['Setup checklist|1 left', 'System health|OK'], null]],
            ['Jump to any page', 'The shortcuts list every page you can use. Press one to go there without opening the side menu.', 'My Orders', ['list', 'Jump to…', 'row', ['Follow what you ordered|', 'Order Menu|'], null]],
        ],
    ],

    'analytics.index' => [
        'title' => 'Analytics',
        'steps' => [
            ['Pick the dates', 'Choose a ready-made range at the top, or type your own From and To dates and apply them. Every chart and number on the page follows the range you pick.', 'Apply', ['form', 'Date range', null, ['From|Nov 1', 'To|Nov 30'], 'Charts updated']],
            ['Choose a section', 'The tabs split the page by subject, such as Sales, Money or Kitchen. Open one tab at a time instead of scrolling through everything.', 'Money', ['tabs', 'Sales|Kitchen', null, ['Collected|₱ 24,150', 'Paid, not completed|₱ 320'], null]],
            ['Read the numbers', 'Where it makes sense a card compares with the period just before, so you can tell if things went up or down. Every chart also has a table with the exact figures.', 'Show as table', ['card', 'Sales', '+12%', ['This period|₱ 25,400', 'Before|₱ 22,680'], null]],
            ['Take it with you', 'Press CSV on a card to download its figures. The file opens in Excel, ready to sort or share.', 'CSV', ['card', 'Dish sales', null, ['Chicken Adobo|142', 'Pancit|97'], 'dish-sales.csv saved'], 'export analytics'],
        ],
    ],

    'menu.index' => [
        'title' => 'Menu',
        'steps' => [
            ['Find a dish', 'Type a name in the search box, sort the list, or open Filter to narrow it by type, price and calories. Everything on the page is what is on sale right now.', 'Filter', ['list', 'adobo', 'top', ['Chicken Adobo|₱ 95', 'Pork Adobo|₱ 105'], null]],
            ['Add it to your cart', 'Press the plus on a dish for each plate you want. The number left updates by itself, so you always see what is still available before someone else takes it.', 'Add to Cart', ['dish', 'Chicken Adobo', null, ['₱ 95.00', '12 left'], 'Added to cart']],
            ['Order a plate without rice', 'On a dish that can be had without rice, choose in your cart how many plates go without it. Those plates have their own price, and the total updates right away.', 'Without rice', ['card', 'Chicken Adobo', '2 plates', ['Without rice|1', 'Each|₱ 80'], null], 'create orders', 'rice'],
            ['Check your cart', 'The round cart button in the lower corner shows how many dishes are waiting. Open it to change a quantity or remove a dish before you order.', 'Cart', ['card', 'Your Order', '2 items', ['2 × Chicken Adobo|₱ 190', '1 × Pancit|₱ 75', 'Total|₱ 265'], null], 'create orders'],
            ['Pick your discount', 'Choose the discount that applies to you. Only one can be used per order. Some need a picture of your ID, which staff check before the price is final.', 'Continue', ['form', 'Do you have a discount?', null, ['Discount|Senior Citizen', 'ID for the discount|my-id.jpg ✓'], null], 'create orders', 'discounts.orders'],
            ['Choose how to pay', 'Pick a payment method. For a bank or e-wallet, scan the QR code or copy the account details, pay the exact total, and type the reference number you got.', 'Continue', ['form', 'Payment', null, ['Payment Method|GCash', 'Reference Number|7731 0042'], null], 'create orders'],
            ['Send your proof', 'Attach a screenshot of the payment. Staff check it before your order is completed, and you are told if it needs fixing.', 'Continue', ['form', 'Proof of Payment', null, ['Screenshot|payment.png ✓'], null], 'create orders', 'online'],
            ['Pay at the counter', 'Cash on Pick up needs nothing from you now. Bring the total when you collect your order and pay at the counter.', 'Continue', ['card', 'Payment', null, ['Payment Method|Cash on Pick up'], null], 'create orders', '!online'],
            ['Place the order', 'Check the dishes and the total one last time, then place the order. Your plates are held for you from that moment, and you can follow the order in My Orders.', 'Place Order', ['card', 'Confirm your order', null, ['2 × Chicken Adobo|₱ 190', '1 × Pancit|₱ 75', 'Total|₱ 265'], 'Order placed'], 'create orders'],
        ],
    ],

    'my-orders.index' => [
        'title' => 'My Orders',
        'steps' => [
            ['Find an order', 'Your orders are listed newest first, ten to a page. Search by order number, dish, payment method or reference, or open Filters to pick a status and dates.', 'Filters', ['list', 'adobo', 'top', ['ORD-1042|Pending', 'ORD-1017|Completed'], null]],
            ['Pre-orders are here too', 'A pre-order carries a Pre-order badge. To see only one kind, open Filters and pick a Type.', 'Filters', ['list', 'adobo', 'top', ['PRE-0007|Pre-order', 'ORD-1042|Pending'], null], 'view my pre-orders'],
            ['Open the details', 'Press an order to see its dishes, the total, how you paid and where it stands. Pending means the kitchen has not finished it yet.', 'Details', ['card', 'ORD-1042', 'Pending', ['2 × Chicken Adobo|₱ 190', '1 × Pancit|₱ 75', 'Total|₱ 265'], null]],
            ['Know when to collect', 'You get a notification when staff announce your order is ready. Go to the counter and show your order number. If you pay in cash, bring the amount shown.', 'Details', ['card', 'ORD-1042', 'Ready to collect', ['Payment|Cash on Pick up', 'To pay|₱ 265'], null]],
            ['Cancel an order', 'Changed your mind? While the order is still pending you can cancel it yourself, and its plates go back on the menu for others. Once it is paid and verified, ask staff.', 'Cancel order', ['card', 'ORD-1042', 'Pending', ['Total|₱ 265'], 'Order cancelled'], null, 'cancel'],
            ['Fix a rejected payment', 'If staff reject your proof, read the reason shown on the order, then send a clearer screenshot or the right reference number. Your plates stay held while you fix it.', 'Send new proof', ['form', 'Payment rejected', null, ['New proof of payment|receipt.png ✓', 'Reference Number|7731 0042'], 'Sent to staff'], null, 'online'],
            ['Or switch to cash', 'Cannot fix the online payment? Drop it and pay at the counter when you collect the order instead.', 'Pay with cash on pickup instead', ['card', 'ORD-1042', 'Payment rejected', ['Total|₱ 265'], 'Now paying in cash'], null, 'online'],
            ['If your discount is not approved', 'The order then costs its full price. Send a clearer picture of your ID and staff look at it again. The price drops once it is approved.', 'Send new ID', ['form', 'Try the discount again', null, ['New ID for the discount|my-id.jpg ✓'], 'Sent to staff'], null, 'discounts.orders'],
        ],
    ],

    'pre-order-menu.index' => [
        'title' => 'Pre-Orders',
        'steps' => [
            ['Check the session', 'Pre-orders are for large quantities, such as trays for an event. Each pre-order session has its own window and a minimum number of plates, shown at the top.', 'Search a dish', ['card', 'Pre-order session', 'Live', ['Open until|17:00', 'Minimum|20 plates'], null]],
            ['Choose your plates', 'Set how many plates of each dish you want. Any mix of dishes counts towards the minimum, and there is no stock limit.', 'One more', ['card', 'Chicken Adobo', '₱ 95', ['Plates|15', 'Pancit|5'], 'Minimum reached']],
            ['Plates without rice', 'For a dish that can be had without rice, say how many of its plates go without it. Those plates have their own price and the total follows.', 'One more without rice', ['card', 'Chicken Adobo', '15 plates', ['Without rice|5', 'Each|₱ 80'], null], 'create pre-orders', 'rice'],
            ['Pick your discount', 'In the checkout choose the discount that applies to you, and attach your ID if it asks for one. Staff check it before the price is final.', 'Review & Pay', ['form', 'Discount', null, ['Discount|Senior Citizen', 'ID for the discount|my-id.jpg ✓'], null], 'create pre-orders', 'discounts.pre_orders'],
            ['Review and pay', 'Check the plates and the total, then choose how to pay. For a bank or e-wallet, attach the proof of payment when it asks.', 'Review & Pay', ['card', 'Your Order', '20 plates', ['15 × Chicken Adobo|₱ 1,425', '5 × Pancit|₱ 375', 'Total|₱ 1,800'], null], 'create pre-orders'],
            ['Place the pre-order', 'Place it and keep the order number. You can follow it afterwards in My Orders.', 'Place Order', ['form', 'Payment', null, ['Payment Method|GCash', 'Reference Number|7731 0042'], 'Pre-order placed'], 'create pre-orders'],
        ],
    ],

    'ready-to-eat-meal-sessions.index' => [
        'title' => 'Ready-To-Eat Meal Sessions',
        'steps' => [
            ['Set when it runs', 'A session is the window in which customers can order. Press Add Session and choose its date, start time and end time. Only one session can be live at a time.', 'Add Session', ['form', 'When', null, ['Session Date|Dec 2', 'Start Time|09:00', 'End Time|12:00'], null], 'create ready-to-eat-meal-sessions'],
            ['Pick the dishes and stock', 'Tick the dishes this session sells and say how many plates of each. Give every ticked dish the same stock in one go, then adjust the ones that differ.', 'Next', ['form', 'Dishes and Stock', null, ['Chicken Adobo|30', 'Pancit|20'], null], 'create ready-to-eat-meal-sessions'],
            ['Review and create', 'Check the date, the hours and the stock once, then create it. Customers are told a new session is open and can order as soon as it is live.', 'Create Ready-To-Eat Meal Session', ['card', 'Review', null, ['Dec 2|09:00 to 12:00', 'Dishes|2', 'Total stock|50'], 'Session created'], 'create ready-to-eat-meal-sessions'],
            ['Add many at once', 'Press Import to add sessions from an Excel file: one row per dish, picked from dropdowns. The file is checked first and only today or later is accepted.', 'Import', ['card', 'Check file', null, ['Sessions to add|5', 'Skipped|0'], 'Sessions imported'], 'create ready-to-eat-meal-sessions'],
            ['Read the status', 'Scheduled has not started yet, Live is selling now and Ended is closed. Use the status filter to see only the ones you need.', 'Status', ['list', 'December', 'top', ['Dec 2|Scheduled', 'Dec 1|Live', 'Nov 30|Ended'], null]],
            ['Look inside', 'Press View on a session to see its stock and every order placed in it, and to act on those orders.', 'View', ['list', 'December', 'row', ['Dec 1|Live', 'Nov 30|Ended'], null]],
        ],
    ],

    'ready-to-eat-meal-sessions.show' => [
        'title' => 'Ready-To-Eat Meal Session',
        'steps' => [
            ['Read the totals', 'The session summary shows: its date and hours, how many orders came in, the items sold and the sales so far.', 'Dishes and Stock', ['card', 'Dec 1', 'Live', ['Orders|34', 'Items Sold|58', 'Sales|₱ 5,230'], null]],
            ['Watch the stock', 'Dishes and Stock shows how many plates are left and how many were sold for each dish. A dish at zero is sold out and cannot be ordered.', 'Dishes and Stock', ['card', 'Stock', null, ['Chicken Adobo|3 left', 'Pancit|Sold out'], null]],
            ['Handle each order', 'Search and filter the orders of this session, then open one to verify its payment, complete it or cancel it.', 'View order', ['list', 'maria', 'row', ['ORD-1042|Pending', 'ORD-1038|Completed'], null]],
            ['Tell customers it is ready', 'One press notifies every waiting order that is paid in cash or already verified. Each order is announced only once, so you cannot notify anyone twice.', 'Ready for Pick up', ['card', 'Waiting orders', '5', ['ORD-1042|Cash', 'ORD-1040|Verified'], 'Customers notified'], 'complete orders'],
            ['Close the window', 'End the session early to stop new orders. Only the person who opened it can do this, and orders already placed are kept.', 'End Session', ['card', 'Dec 1', 'Live', ['Open until|12:00'], 'Session ended'], 'end ready-to-eat-meal-sessions'],
        ],
    ],

    'snack-cart-sessions.index' => [
        'title' => 'Snack Cart Sessions',
        'steps' => [
            ['Open the cart', 'A session is the window in which the snack cart sells. Press Add Session and choose its date, start time and end time. One snack cart session can be live at a time, alongside a meal session.', 'Add Session', ['form', 'When', null, ['Session Date|Dec 2', 'Start Time|09:00', 'End Time|12:00'], null], 'create snack-cart-sessions'],
            ['Load the cart', 'Tick the dishes the cart carries and say how many plates of each. Customers order them from the same menu and cart as the meals.', 'Next', ['form', 'Dishes and Stock', null, ['Siomai|30', 'Lumpia|20'], null], 'create snack-cart-sessions'],
            ['Add many at once', 'Press Import to add sessions from an Excel file: one row per dish, picked from dropdowns. The file is checked first and only today or later is accepted.', 'Import', ['card', 'Check file', null, ['Sessions to add|5', 'Skipped|0'], 'Sessions imported'], 'create snack-cart-sessions'],
            ['Follow the orders', 'A snack cart order is ready as soon as it is placed: the customer collects it any time. Press View to see the orders, check payments and complete them.', 'View', ['list', 'December', 'row', ['Dec 1|Live', 'Nov 30|Ended'], null]],
        ],
    ],

    'snack-cart-sessions.show' => [
        'title' => 'Snack Cart Session',
        'steps' => [
            ['Read the totals', 'The session summary shows: its date and hours, how many orders came in, the items sold and the sales so far.', 'Dishes and Stock', ['card', 'Dec 1', 'Live', ['Orders|34', 'Items Sold|58', 'Sales|₱ 5,230'], null]],
            ['Handle each order', 'Open an order to verify its payment, complete it when it is collected, or cancel it.', 'View order', ['list', 'maria', 'row', ['ORD-1042|Pending', 'ORD-1038|Completed'], null]],
            ['Close the window', 'End the session early to stop new orders. Only the person who opened it can do this, and orders already placed are kept.', 'End Session', ['card', 'Dec 1', 'Live', ['Open until|12:00'], 'Session ended'], 'end snack-cart-sessions'],
        ],
    ],

    'pre-order-sessions.index' => [
        'title' => 'Pre-Order Sessions',
        'steps' => [
            ['Open a pre-order window', 'Give the session a title, its dates and the minimum plates per order. The minimum cannot be lower than the one set in System Configuration.', 'Add Pre-Order Session', ['form', 'Create Pre-Order Session', null, ['Title|Christmas trays', 'Session Date|Dec 15', 'Minimum plates|20'], null], 'create pre-order-sessions'],
            ['Choose the dishes', 'Tick the dishes it offers. There is no stock limit here: the kitchen decides how much it can make.', 'Create Pre-Order Session', ['card', 'Dishes', null, ['Chicken Adobo|✓', 'Pancit|✓'], 'Session created'], 'create pre-order-sessions'],
            ['Read the status', 'Scheduled has not started, Live is open for pre-orders and Ended is closed. Only one pre-order session can be open at a time.', 'Status', ['list', 'December', 'top', ['Christmas trays|Scheduled', 'Year end|Ended'], null]],
            ['Change it later', 'Edits apply to orders placed from then on. Orders that were already placed are kept as they are.', 'Edit', ['list', 'December', 'row', ['Christmas trays|Scheduled'], null], 'edit pre-order-sessions'],
        ],
    ],

    'pre-order-sessions.show' => [
        'title' => 'Pre-Order Session',
        'steps' => [
            ['See the setup', 'The date, the hours, the minimum plates per order and who created the session.', 'Dishes', ['card', 'Christmas trays', 'Live', ['Open until|17:00', 'Minimum|20 plates'], null]],
            ['Check the dishes', 'These are the dishes customers can pre-order, with the price each one has in this session.', 'Dishes', ['card', 'Dishes', null, ['Chicken Adobo|₱ 95', 'Pancit|₱ 75'], null]],
            ['Close the window', 'End the session early to stop new pre-orders. Only the person who opened it can, and pre-orders already placed are kept.', 'End Session', ['card', 'Christmas trays', 'Live', ['Orders|4'], 'Session ended'], 'end pre-order-sessions'],
        ],
    ],

    'orders.index' => [
        'title' => 'Orders',
        'steps' => [
            ['Find an order', 'Type words in the search box, or filter by order status, payment status, method, session or dates. Press a column heading to sort. The table shows one page at a time.', 'Order status', ['list', 'maria', 'top', ['ORD-1042|Pending', 'ORD-1038|Completed'], null]],
            ['Open the details', 'Click an order to see the dishes, who ordered, how they pay, and any proof of payment or discount ID, all in one place.', 'View order', ['list', 'maria', 'row', ['ORD-1042|Pending', 'ORD-1038|Completed'], null]],
            ['Decide a discount', 'An order waiting for an ID check cannot be completed yet. Look at the ID, then approve or reject the discount. Rejecting puts the price back to the full total.', 'Approve Discount', ['card', 'ORD-1042', 'ID needed', ['Senior Citizen|20% off', 'Total|₱ 212'], 'Discount approved'], 'review discounts', 'discounts.orders'],
            ['Announce it is ready', 'Tell the customer their order can be collected. The order stays pending until you complete it, and each order is announced only once.', 'Ready for Pick up', ['card', 'ORD-1042', 'Pending', ['Payment|Cash on Pick up'], 'Customer notified'], 'complete orders'],
            ['Complete the order', 'Complete it when the customer has collected it. Cash is marked as paid at this moment. Bank and e-wallet payments must be verified first.', 'Complete Order', ['card', 'ORD-1042', 'Pending', ['Payment|Cash on Pick up', 'Total|₱ 265'], 'Order completed'], 'complete orders'],
            ['Cancel if needed', 'Cancelling gives the dishes back to the menu. If the payment was already verified, undo that first on the Payments page.', 'Cancel Order', ['card', 'ORD-1042', 'Pending', ['2 × Chicken Adobo|₱ 190'], 'Order cancelled'], 'cancel orders'],
        ],
    ],

    'payments.index' => [
        'title' => 'Payments',
        'steps' => [
            ['Find a payment', 'Filter by status, method, session or dates. Every order has exactly one payment, shown with its order number.', 'Status', ['list', 'gcash', 'top', ['ORD-1042|Pending', 'ORD-1038|Verified'], null]],
            ['Check the proof', 'Open the screenshot and compare the amount and the reference number with what your account really received.', 'Proof', ['list', 'gcash', 'row', ['₱ 265 · 7731 0042|', '₱ 180 · 5520 9911|'], null]],
            ['Verify it', 'Verify only when the money is really in. Cash on Pick up has no verify step: it is marked as paid when you complete the order.', 'Verify Payment', ['card', 'ORD-1042', 'Pending', ['Amount|₱ 265', 'Reference|7731 0042'], 'Payment verified'], 'verify payments'],
            ['Or reject it', 'Write a clear reason, such as an unreadable screenshot or a wrong amount. The customer reads it and can send a new proof or switch to cash.', 'Reject Payment', ['form', 'Reject Payment', null, ['Reason|The screenshot is unreadable'], 'Customer notified'], 'reject payments'],
            ['Browse all proofs', 'The gallery lays the proof pictures side by side, which is faster when you check many at once.', 'Proof of Payment Gallery', ['card', 'Proofs', null, ['This week|18'], null]],
        ],
    ],

    'payments.proofs' => [
        'title' => 'Proof of Payment Gallery',
        'steps' => [
            ['Narrow it down', 'Filter by payment method or dates to see only the proofs you need to check.', 'Payment Method', ['list', 'December', 'top', ['GCash · ₱ 265|', 'Bank · ₱ 540|'], null]],
            ['Look closer', 'Press a picture to enlarge it and read the amount and the reference number.', 'Proof of payment', ['card', 'ORD-1042', 'Pending', ['Amount|₱ 265', 'Reference|7731 0042'], null]],
            ['Go back to decide', 'The gallery is for looking only. Verify or reject a payment on the Payments page.', 'Back to Payments', ['card', 'Proofs', null, ['Shown|1 to 24'], null]],
        ],
    ],

    'dishes.index' => [
        'title' => 'Dish Masterlist',
        'steps' => [
            ['Sync the item list', 'Sync brings the dishes, their names and whether they are active from the company item list. You see what it will add and remove first, and nothing changes until you confirm.', 'Sync', ['card', 'Sync dishes', null, ['To add|12', 'To update|3'], 'Masterlist synced'], 'sync dishes'],
            ['Fill in the details', 'A synced dish needs a price and its dish types before it can be sold. Press Edit on a dish marked Needs details, then add a picture, description and calories. To do many at once, press Bulk edit.', 'Edit', ['form', 'Edit Dish', null, ['Price|95.00', 'Dish Types|Main'], 'Dish updated'], 'edit dishes'],
            ['Ask for a missing dish', 'A dish that is not in the item list is requested here. It is approved by itself when a sync brings an item with the same name.', 'Request Dish', ['form', 'Request Dish', null, ['Dish Name|Chicken Adobo'], 'Dish requested'], 'request dishes'],
            ['See which dishes can be without rice', 'Sync keeps the item list\'s "... Without Rice" items as hidden records and marks the dish they belong to as Can be without rice. How much less a plate costs without rice is set once, in System Configuration under Pricing.', 'Sync', ['card', 'Pancit', 'Can be without rice', ['Price|95.00', 'Without rice|₱ 85.00'], null], 'view dishes'],
            ['Organise by type', 'Types such as Main or Dessert let customers filter the menu. Add, rename or switch them off here.', 'Manage Types', ['card', 'Dish Types', null, ['Main|12', 'Dessert|4'], null], 'view dish-types'],
            ['Fill in many at once', 'Press Import, download your masterlist, type the prices and types in Excel and upload it. It never adds or removes a dish.', 'Import', ['card', 'Import dishes', null, ['Template|dish-masterlist.xlsx', 'Dishes|30 rows'], null], 'edit dishes'],
            ['Check before saving', 'Your file is checked first and every problem is listed with its row number. Nothing is saved until you confirm, so a mistake never half-saves.', 'Confirm import', ['card', 'File checked', 'OK', ['To update|12'], 'Import finished'], 'edit dishes'],
            ['Find and change a dish', 'Search, filter by status or type, then edit a dish. Whether a dish is active is decided by the item list.', 'Edit', ['list', 'adobo', 'row', ['Chicken Adobo|Active', 'Pork Adobo|Inactive'], null], 'edit dishes'],
        ],
    ],

    'payment-methods.index' => [
        'title' => 'Payment Methods',
        'steps' => [
            ['Add a way to pay', 'Enter the method name, the account name and the account number customers should send money to.', 'Add Method', ['form', 'Create Payment Method', null, ['Method Name|GCash', 'Account Name|Cucina Kitchen', 'Account Number|0917-000-0000'], 'Method created'], 'create payment-methods'],
            ['Add the QR code', 'Upload the QR picture. Customers see it at checkout and can scan it instead of typing the number.', 'Update Method', ['form', 'GCash', null, ['QR Code|gcash-qr.png ✓'], 'Saved'], 'edit payment-methods'],
            ['Switch it on or off', 'Only active methods are offered at checkout. Protected methods, such as Cash on Pick up, cannot be changed or removed.', 'Status', ['list', 'All methods', 'top', ['Cash on Pick up|Protected', 'GCash|Active'], null]],
        ],
    ],

    'discounts.index' => [
        'title' => 'Discounts',
        'steps' => [
            ['Discounts are switched off', 'Nothing here is offered to customers yet. Turn discounts on in System Configuration, on the Pricing tab, for orders, pre-orders or both.', 'Pricing', ['tabs', 'Branding|Ordering', null, ['Discounts|Off'], null], null, '!discounts.any'],
            ['Create a discount', 'Give it a name and the percent taken off the order subtotal. Optionally set the dates it is valid.', 'Add Discount', ['form', 'Create Discount', null, ['Discount Name|Senior Citizen', 'Percent off|20'], 'Discount created'], 'create discounts'],
            ['Require an ID or not', 'When an ID is required, the customer uploads it and staff approve it before the price is final. Without that requirement the discount applies at once.', 'Update Discount', ['form', 'Proof of eligibility', null, ['Proof|Required', 'Valid until|Dec 31'], 'Saved'], 'edit discounts'],
            ['What customers see', 'Customers are offered the discounts that are active and in date, one per order. Changing a discount never changes orders that already used it.', 'Status', ['list', 'All discounts', 'top', ['Senior Citizen|Active', 'Holiday promo|Scheduled'], null], null, 'discounts.any'],
        ],
    ],

    'roles.index' => [
        'title' => 'Roles',
        'steps' => [
            ['Create a role', 'Name it after the job, for example Cashier. A role is a bundle of permissions you can give to many people.', 'Add Role', ['form', 'Create Role', null, ['Role Name|Cashier'], null], 'create roles'],
            ['Tick its permissions', 'Choose exactly what its people may do, and nothing more. You can only give access that you have yourself.', 'Create Role', ['card', 'Permissions', null, ['view orders|✓', 'complete orders|✓', 'verify payments|✓'], 'Role created'], 'create roles'],
            ['Review a role', 'See what a role allows and how many users hold it. Protected roles are locked and cannot be changed.', 'View', ['list', 'All roles', 'row', ['Cashier|2 users', 'Customer|140 users'], null]],
        ],
    ],

    'users.index' => [
        'title' => 'Users',
        'steps' => [
            ['Add a user', 'Enter their name, email, company and a password. Employees need an Employee ID unless the company is Guest.', 'Add User', ['form', 'Create User', null, ['First Name|Maria', 'Email|maria@example.com', 'Company|Guest'], null], 'create users'],
            ['Give them a role', 'Pick at least one role. A user without a role cannot open any page that needs a permission.', 'Create User', ['card', 'Select roles', null, ['Customer|✓', 'Cashier|'], 'User created'], 'create users'],
            ['Invite by email', 'Enter an address and pick a role, add another row for each person, then send. Each gets a one-time link to sign up with that role. Unused invites are listed below, to resend or cancel.', 'Invite', ['form', 'Invite People', null, ['Email address|maria@example.com', 'Role|Customer'], 'Invite sent'], 'create users'],
            ['Sync the customer numbers', 'Sync gives each user the customer number of the company customer list that has the same first and last name. You see what it will change first, and nothing changes until you confirm.', 'Sync', ['card', 'Sync users', null, ['To link|12', 'To update|1'], 'Users synced'], 'sync users'],
            ['Find someone', 'Search by name or email, or filter by role to see who holds it.','All roles', ['list', 'maria', 'top', ['Maria Santos|Customer', 'Mario Cruz|Cashier'], null]],
            ['Change an account', 'Edit details, reset a password or change roles. You cannot change your own roles, so nobody can promote themselves.', 'Edit', ['list', 'maria', 'row', ['Maria Santos|Customer'], null], 'edit users'],
        ],
    ],

    'companies.index' => [
        'title' => 'Companies',
        'steps' => [
            ['Add a company', 'People choose their company from this list when they register or edit their profile.', 'Add Company', ['form', 'Create Company', null, ['Company Name|Acme Foods'], 'Company created'], 'create companies'],
            ['Retire a company', 'Switch a company off to stop offering it. The people already in it stay, and nothing is lost.', 'Edit', ['list', 'All companies', 'row', ['Acme Foods|Active'], null], 'edit companies'],
            ['Know what cannot change', 'A company that still has users cannot be deleted. Protected companies, such as Guest, cannot be edited at all.', 'Status', ['list', 'All companies', 'top', ['Guest|Protected', 'Acme Foods|Active'], null]],
        ],
    ],

    'settings.index' => [
        'title' => 'System Configuration',
        'steps' => [
            ['Make it yours', 'Branding sets the app name, the logo and the colour theme. The change shows on every page after you save.', 'Branding', ['tabs', 'Ordering|Pricing', null, ['App name|Cucina', 'Theme|Ink'], null]],
            ['Set the ordering rules', 'Ordering holds the default session times, the pre-order limits and whether customers may cancel their own orders.', 'Ordering', ['tabs', 'Branding|Pricing', null, ['Start Time|09:00', 'Customer cancel|Off'], null]],
            ['Set prices and notices', 'Pricing switches discounts on or off and says how much less a plate costs without rice. Notifications and Public pages have their own tabs, for who is told what and for the help and legal texts.', 'Pricing', ['tabs', 'Notifications|Public pages', null, ['Discounts|On', 'Less without rice|₱ 10'], null]],
            ['Undo a mistake', 'A setting you changed is marked Edited and shows its old value. Press Undo to put just that one back before you save.', 'Undo', ['card', 'App name', 'Edited', ['Was|Cucina', 'Now|Cucina Kitchen'], 'Restored'], 'edit settings'],
            ['Save', 'One button saves the changes of every tab together. If something is wrong, the page opens the tab with the problem and tells you what to fix.', 'Save Configuration', ['card', 'Unsaved changes', '2', ['Theme|Edited', 'Discounts|Edited'], 'Saved'], 'edit settings'],
        ],
    ],

    'audit-logs.index' => [
        'title' => 'Audit Trail',
        'steps' => [
            ['Search the history', 'Filter by person, action, record, type, result or dates to find out who did what and when. Entries cannot be edited or deleted.', 'Search', ['list', 'maria', 'top', ['Maria placed an order|OK', 'Mario verified a payment|OK'], null]],
            ['Open an entry', 'See who did it, from which address and browser, and what changed before and after. A Failed result shows something that was refused.', 'Details', ['list', 'maria', 'row', ['Dish updated|OK', 'Sign in|Failed'], null]],
            ['Export it', 'Download the filtered list as a CSV file to keep, share or check in Excel.', 'Export CSV', ['card', 'Filtered list', null, ['Entries|128'], 'audit-trail.csv saved']],
        ],
    ],

    'audit-logs.show' => [
        'title' => 'Audit entry',
        'steps' => [
            ['Read the entry', 'This is who did it, when, with which result and from which browser.', 'Details', ['card', 'Dish updated', 'OK', ['Person|Mario Cruz', 'When|Dec 1, 10:12'], null]],
            ['Compare the values', 'What changed lists each field with its value before and after. Passwords are never stored in the trail.', 'What changed', ['card', 'Price', null, ['Before|₱ 90', 'After|₱ 95'], null]],
            ['Go back', 'Return to the whole list with your filters still in place.', 'Back to the list', ['card', 'Audit entry', null, ['Result|OK'], null]],
        ],
    ],

    'notifications.index' => [
        'title' => 'Notifications',
        'steps' => [
            ['Read your updates', 'Everything that happens to your orders lands here, newest first. Unread ones are marked so you can spot them. Press one to open the order it is about.', 'Open', ['list', 'Latest', 'row', ['ORD-1042 is ready|Unread', 'Payment verified|'], null]],
            ['Use the bell', 'The bell in the top corner shows how many are unread and the latest few, on every page, so you do not have to come back here.', 'Notifications', ['card', '🔔 Latest', '2', ['ORD-1042 is ready|now', 'Payment verified|5m'], null]],
            ['Also by email', 'The same updates are sent to your account email address, so you still hear about them when you are not on the site.', 'Notifications', ['card', 'New email', null, ['ORD-1042 is ready|now'], null], null, 'email'],
            ['Also in Google Chat', 'Updates can reach you as Google Chat messages once your account is synced. See the Google Chat card on your Profile to set it up.', 'Open order', ['card', 'Google Chat', null, ['ORD-1042 is ready|now'], null], null, 'chat'],
            ['Clear the badge', 'Mark everything as read in one go, and the number on the bell goes away.', 'Mark all as read', ['card', 'Notifications', '2', ['Unread|2'], 'All caught up']],
        ],
    ],

    'profile.edit' => [
        'title' => 'Profile',
        'steps' => [
            ['Keep your details right', 'Update your name, email and company. Staff use these to find your orders, so keep them current.', 'Save', ['form', 'Profile Information', null, ['First Name|Maria', 'Last Name|Santos'], 'Saved']],
            ['Change your password', 'Type your current password, then the new one twice. Use a long one you do not use anywhere else.', 'Save', ['form', 'Update Password', null, ['Current Password|••••••••', 'New Password|••••••••••'], 'Saved']],
            ['Get updates in Google Chat', 'The Google Chat card shows whether you are synced. If not, install the app from the card, and it sends you a welcome message once it works.', 'Install', ['card', 'Google Chat', 'Not synced yet', ['Messages|Off'], 'Synced'], null, 'chat.card'],
            ['Leave only if you mean it', 'Delete Account removes your account for good, and asks you to confirm with your password first.', 'Delete Account', ['card', 'Delete Account', null, ['Confirmation|required'], null]],
        ],
    ],

];
