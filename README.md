# Printful Store

Sell Printful products from Craft with a session cart and PayPal checkout. No Craft Commerce required.

- Syncs Printful products and variants into entries in a section you choose
- Session cart, priced from the product entries on every request
- Checkout: address → Printful shipping quote → PayPal → order sent to Printful
- **Store Orders** section in the control panel, with retry for orders Printful rejected

## Requirements

- Craft CMS 5.0+ and PHP 8.2+
- A Printful store on the **Manual order / API** platform (see [Printful store type](#printful-store-type))
- A PayPal REST app (sandbox for testing, live for real payments)

---

## Setting it up in Craft

The plugin never creates sections or fields — you build the content model, then point the plugin at it. Do the steps in order.

### 1. Get your Printful and PayPal credentials

**Printful** — [developers.printful.com/tokens](https://developers.printful.com/tokens) → **Add new token**:

- **Access level:** *A single store* → your Manual order / API store. (An account-level token also works, but then you must set `PRINTFUL_STORE_ID`.)
- **Scopes:** *View and manage orders of the authorized store*, *View store products*, *View and manage store webhooks*. Nothing else is needed.
- Copy the token when it’s shown — Printful never displays it again.

**PayPal** — [developer.paypal.com](https://developer.paypal.com/dashboard/applications/sandbox) → **Apps & Credentials** → *Sandbox* → use *Default Application* or create an app. Copy its **Client ID** and **Secret**. Under **Testing Tools → Sandbox Accounts** you’ll find a *Personal* account to pay with while testing.

### 2. Install the plugin

The plugin isn’t on the Plugin Store. Add its repository to the site’s `composer.json` — a local path while developing, or the Git repo for deployed sites:

```json
"repositories": [
  { "type": "path", "url": "/path/to/craft-plugins/*", "options": { "symlink": true } }
]
```

With DDEV and a path repository, the plugin folder must also be mounted into the container at the **same path** (e.g. `.ddev/docker-compose.mounts.yaml`), or Composer’s symlink won’t resolve.

```bash
composer require artmem/craft-printful-store:@dev
php craft plugin/install printful-store
```

Installing creates one table, `printfulstore_orders`.

### 3. Add environment variables

In `.env` (and on each server):

```dotenv
PRINTFUL_API_KEY=        # the Printful token
PRINTFUL_STORE_ID=       # only for account-level tokens
PRINTFUL_WEBHOOK_TOKEN=  # any long random string: openssl rand -hex 24
PAYPAL_CLIENT_ID=
PAYPAL_SECRET=
```

Use a different webhook token per environment.

### 4. Create the fields

**Settings → Fields → New field**:

| Name | Field type | Handle |
|---|---|---|
| Printful Product ID | Plain Text | `printfulProductID` |
| Variants | JSON | `variants` |
| Thumbnail URL *(optional)* | Plain Text | `thumbnailUrl` |
| Product type *(optional)* | Plain Text | e.g. `productType` — Printful catalog type such as `T-SHIRT`, `STICKER`, `MUG`, `POSTER`, `DRINKWARE` |

You can use other handles — you’ll enter them in the plugin settings. In Craft 5 you can also reuse one Plain Text field and override its handle in the entry type’s field layout; the plugin only cares about the handle on the layout.

### 5. Create the entry type

**Settings → Entry Types → New entry type** — e.g. *Product*, handle `product`.

- Add the fields from step 4 to the field layout, plus anything editors will write themselves (description, extra images, SEO). **Sync only writes the title, product ID, variants, thumbnail and (if set) product type** — everything else is left alone.
- Consider putting the synced fields on their own tab (e.g. *Printful*), since any edits to them are overwritten by the next sync.

### 6. Create the section

**Settings → Sections → New section**:

- **Type:** Channel (or Structure, if you want to order products by hand)
- **Entry types:** the Product entry type
- **URI format:** e.g. `store/{slug}`
- **Template:** e.g. `store/_entry`

### 7. Configure the plugin

**Settings → Plugins → Printful Store**:

- **API token, Store ID, Webhook token, PayPal Client ID and Secret** — leave these as the `$ENV_VAR` references (type `$` to pick one). Plugin settings are saved to project config, which is committed, so never paste the secrets themselves.
- **Product section / Product entry type** — from steps 5–6.
- **Field handles** — match step 4.
- **Use sandbox** — leave **on** until you’re ready to take real payments.
- **Confirm Printful orders automatically** — leave **off** while testing. Paid orders are then created in Printful as *drafts*: nothing is printed or charged until you confirm them in the Printful dashboard.

### 8. Sync the products

```bash
php craft printful-store/sync/all
```

Check the new entries. Each has a title, product ID, and a Variants JSON array (sizes, colours, prices, mockup images). Re-run any time; products removed or ignored in Printful are **disabled**, not deleted.

### 9. Build the store templates and routes

The plugin ships no front-end templates — see [Templates](#templates) for the Twig API and JSON endpoints. A typical site has:

| Template | Page |
|---|---|
| `store/index.twig` | Product listing — `craft.printfulStore.products().all()` |
| `store/_entry.twig` | Product page — option pickers + add to cart |
| `store/cart.twig` | Cart |
| `store/checkout.twig` | Address → shipping rates → PayPal buttons |
| `store/confirmation.twig` | `craft.printfulStore.lastOrder` |

Routes for the pages that aren’t entries go in `config/routes.php`:

```php
return [
    'store' => ['template' => 'store/index'],
    'store/cart' => ['template' => 'store/cart'],
    'store/checkout' => ['template' => 'store/checkout'],
    'store/confirmation' => ['template' => 'store/confirmation'],
];
```

The layout needs `<meta name="csrf-token" content="{{ craft.app.request.csrfToken }}">` (or equivalent) so the JavaScript can send the CSRF token.

### 10. Test a checkout

With sandbox on and auto-confirm off, place an order on the site and pay with the sandbox *Personal* account. Then check:

- **Store Orders** in the CP shows it as *Sent to Printful*
- Printful has a **draft** with the right items, print files, address, and shipping
- The confirmation page shows the order

Delete the test drafts in Printful afterwards.

### 11. Register the webhook (deployed sites only)

The webhook keeps entries in sync when you edit products in Printful. It needs a public HTTPS URL, so do this on each deployed environment:

```bash
php craft printful-store/sync/register-webhook
```

Each Printful store has **one** webhook URL — registering replaces whatever it pointed at before. Webhook syncs run as queue jobs, so make sure the queue runs (Craft runs it on web requests by default; on busy sites use a queue runner or cron).

### 12. Give editors access

**Settings → Users → User Groups →** *Printful Store* → **Manage store orders** lets a group see the Store Orders section. Admins have it already.

### 13. Going live

1. Create a **live** PayPal REST app and put its credentials in the production `.env`.
2. Turn **Use sandbox** off (or set it to an env var that’s `false` in production).
3. Turn **Confirm Printful orders automatically** on — or keep it off and confirm each draft in Printful by hand.
4. Place one real order for a cheap item, shipped to yourself, and follow it through PayPal and Printful.

---

## Console commands

| Command | |
|---|---|
| `printful-store/sync/all` | Sync all products; disable entries whose product is gone |
| `printful-store/sync/product <id>` | Sync one product by Printful sync product ID |
| `printful-store/sync/register-webhook` | Point Printful’s webhook at this site (needs a public HTTPS URL) |

## Templates

Build the store with `craft.printfulStore`:

| | |
|---|---|
| `craft.printfulStore.products()` | Entry query for live products |
| `craft.printfulStore.variants(entry)` | A product’s variants as an array |
| `craft.printfulStore.cart` | `{items, itemCount, subtotal, currency}` — `items` keyed by line key |
| `craft.printfulStore.itemCount` | |
| `craft.printfulStore.payPalClientId` | For the PayPal JS SDK `<script>` |
| `craft.printfulStore.currency` | |
| `craft.printfulStore.lastOrder` | The order just completed in this session (confirmation page) |

Each variant has `id` (sync variant ID — use this in the cart), `variant_id` (catalog ID), `name`, `sku`, `price`, `in_stock`, `preview`, `thumbnail`, `options` (`{size, color}` parsed from the name) and `color_code` (the catalog colour hex, for swatches). Variants are sorted by colour, then size (XS→5XL, smallest dimensions first). Don’t rely on the key order of `options` — MySQL’s JSON columns reorder keys. For images, use `craft.printfulStore.mockup(variant.preview, 480)` and `craft.printfulStore.mockupSrcset(variant.preview)`: resized WebP copies are generated on first request into `web/mockups/` (gitignore that folder), then served as static files. Output variants into `<script>` with `json_encode` and `JSON_HEX_TAG`, since names come from Printful.

### JSON endpoints

All are `POST` with a CSRF token (`X-CSRF-Token` header), except `cart/get`.

| Action | Body | Returns |
|---|---|---|
| `printful-store/cart/get` | — | `{cart, itemCount, subtotal}` |
| `printful-store/cart/add` | `entryId`, `variantId`, `qty` | same |
| `printful-store/cart/update` | `key`, `qty` (0 removes) | same |
| `printful-store/cart/remove` | `key` | same |
| `printful-store/cart/clear` | — | same |
| `printful-store/checkout/shipping-rates` | `name`, `email`, `address1`, `address2`, `city`, `state_code`, `country_code`, `zip`, `phone` | `{rates: [{id, name, rate, currency, minDeliveryDays, maxDeliveryDays}]}` |
| `printful-store/checkout/create-paypal-order` | `shippingRateId` | `{orderId}` — return it from the PayPal SDK’s `createOrder` |
| `printful-store/checkout/capture-paypal-order` | `orderId` | `{reference}` — then go to your confirmation page |

Errors come back as `{success: false, error}` with a message safe to show shoppers.

### PayPal buttons

Call `capture-paypal-order` from **both** `onApprove` and `onCancel`. The PayPal JS SDK sometimes reports an approved payment as cancelled; the endpoint only captures if PayPal confirms the buyer approved, and otherwise returns “Payment was cancelled. You have not been charged.”

```js
paypal.Buttons({
    createOrder: () => post('checkout/create-paypal-order', { shippingRateId }).then((d) => d.orderId),
    onApprove: (data) => capture(data.orderID),
    onCancel: (data) => capture(data.orderID),
}).render('#paypal-button-container');
```

## How checkout protects the total

- Prices come from the product entries, never the browser.
- Shipping rates are quoted and stored server-side; the browser only sends the chosen rate’s ID. Changing the cart after quoting means quoting again.
- The order is priced and saved when the PayPal order is created. On capture, the captured amount must match — otherwise the order is marked **Needs review** and not sent to Printful.
- Printful orders use `sync_variant_id`, so they print with your store’s designs.
- The webhook URL carries the secret as `?key=` (Printful’s v1 webhooks aren’t signed), and product data is always re-fetched from the API rather than trusted from the payload.

## Printful store type

Printful’s API only reads products from a **Manual order / API** store — not one connected to Etsy, Shopify, WooCommerce, etc. If sync fails with *“This API endpoint applies only to Printful stores based on the Manual Order / API platform”*, the token is scoped to the wrong kind of store. In the Printful dashboard, **Stores** shows each store’s platform.

## Order statuses

| Status | Meaning |
|---|---|
| Awaiting payment | PayPal order created, not yet paid (hidden from the default list) |
| Paid | Captured, about to go to Printful |
| Sent to Printful | Printful accepted it (as a draft unless auto-confirm is on) |
| Printful failed | Paid, but Printful rejected it — fix the cause and **Retry** from the order page |
| Needs review | Captured amount didn’t match the order. Not sent to Printful; check PayPal |
