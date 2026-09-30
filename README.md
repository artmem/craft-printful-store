# Printful Store

Sell Printful products from Craft with a session cart and PayPal checkout. No Craft Commerce required.

- Syncs Printful products and variants into entries in a section you choose
- Session cart, priced from the product entries on every request
- Checkout: address → Printful shipping quote → PayPal → order sent to Printful
- **Store Orders** section in the control panel, with retry for orders Printful rejected

## Requirements

Craft CMS 5.0+ and PHP 8.2+.

## Installation

The plugin isn’t on the Plugin Store. Add it as a Composer repository — a local path while developing, or its Git repo for deployed sites:

```json
"repositories": [
  { "type": "path", "url": "/path/to/craft-plugins/*", "options": { "symlink": true } }
]
```

```bash
composer require artmem/craft-printful-store:@dev
php craft plugin/install printful-store
```

Installing creates one table, `printfulstore_orders`. The plugin never creates sections or fields.

## Setup

### 1. Content model

Create a section for products, with an entry type that has:

| Field | Type | Default handle |
|---|---|---|
| Printful product ID | Plain Text | `printfulProductID` |
| Variants | JSON | `variants` |
| Thumbnail URL (optional) | Plain Text | `thumbnailUrl` |

Anything else on the entry type (description, images, SEO) is yours — syncing never touches it.

### 2. Environment variables

```dotenv
PRINTFUL_API_KEY=        # Printful private token
PRINTFUL_STORE_ID=       # only needed if the token covers several stores
PRINTFUL_WEBHOOK_TOKEN=  # any long random string, e.g. `openssl rand -hex 24`
PAYPAL_CLIENT_ID=
PAYPAL_SECRET=
```

### 3. Settings

**Settings → Plugins → Printful Store.** Secrets default to the env vars above. Choose the product section and entry type, and check the field handles.

Two settings control real money:

- **Use sandbox** — on by default. Turn off (or point at an env var set to `false`) for live payments.
- **Confirm Printful orders automatically** — off by default. While off, paid orders are created in Printful as *drafts*: nothing is printed or charged until you confirm them in Printful. Turn on once you trust the flow.

### 4. Sync and webhook

```bash
php craft printful-store/sync/all               # sync every product
php craft printful-store/sync/register-webhook  # once per environment
```

After that, Printful’s webhook keeps entries up to date. Products deleted or ignored in Printful are **disabled**, not deleted.

## Console commands

| Command | |
|---|---|
| `printful-store/sync/all` | Sync all products; disable entries whose product is gone |
| `printful-store/sync/product <id>` | Sync one product by Printful sync product ID |
| `printful-store/sync/register-webhook` | Point Printful’s webhook at this site (needs a public HTTPS URL) |

## Templates

The plugin ships no front-end templates. Build them with `craft.printfulStore`:

| | |
|---|---|
| `craft.printfulStore.products()` | Entry query for live products |
| `craft.printfulStore.variants(entry)` | A product’s variants as an array |
| `craft.printfulStore.cart` | `{items, itemCount, subtotal, currency}` — `items` keyed by line key |
| `craft.printfulStore.itemCount` | |
| `craft.printfulStore.payPalClientId` | For the PayPal JS SDK `<script>` |
| `craft.printfulStore.currency` | |
| `craft.printfulStore.lastOrder` | The order just completed in this session (confirmation page) |

Each variant has `id` (sync variant ID — use this in the cart), `variant_id` (catalog ID), `name`, `sku`, `price`, `in_stock`, `preview`, `thumbnail`, and `options` (`{size, color}` parsed from the name). Output variants into `<script>` with `json_encode` and `JSON_HEX_TAG`, since names come from Printful.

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

## How checkout protects the total

- Prices come from the product entries, never the browser.
- Shipping rates are quoted and stored server-side; the browser only sends the chosen rate’s ID. Changing the cart after quoting means quoting again.
- The order is priced and saved when the PayPal order is created. On capture, the captured amount must match — otherwise the order is marked **Needs review** and not sent to Printful.
- Printful orders use `sync_variant_id`, so they print with your store’s designs.
- The webhook URL carries the secret token (Printful’s v1 webhooks aren’t signed), and product data is always re-fetched from the API rather than trusted from the payload.

## Order statuses

| Status | Meaning |
|---|---|
| Awaiting payment | PayPal order created, not yet paid (hidden from the default list) |
| Paid | Captured, about to go to Printful |
| Sent to Printful | Printful accepted it (as a draft unless auto-confirm is on) |
| Printful failed | Paid, but Printful rejected it — fix the cause and **Retry** from the order page |
| Needs review | Captured amount didn’t match the order. Not sent to Printful; check PayPal |

Users need the **Manage store orders** permission to see the Store Orders section.
