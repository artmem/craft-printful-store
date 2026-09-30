# Release Notes for Printful Store

## 1.0.0 - Unreleased
- Initial release, converted from the `printful-store` module built for In Search of Bears.
- Settings page with env-var-backed credentials, product section/entry type, and field handles.
- Orders are saved when the PayPal order is created, and the captured amount is verified before sending to Printful.
- Shipping rates are quoted and kept server-side.
- Printful orders reference sync variants, so they print with the store's files.
- Printful orders are created as drafts unless "Confirm Printful orders automatically" is on.
- Webhook is authenticated with a URL token, and product syncs run in a queue job.
- Product sync pages through the whole catalog, keeps editor content, and disables removed products.
- Store Orders CP section with status filters and retry.
- Webhook token uses the `key` query param (`token` is reserved by Craft and returned 404).
- PayPal orders use `payment_source.paypal.experience_context` instead of the deprecated `application_context`.
- Capturing an order PayPal hasn't approved returns a "cancelled" message, so storefronts can safely call capture from `onCancel`.
- Orders keep the checkout email rather than the PayPal payer's email.
- Optional product type field: sync stores the Printful catalog product type (`T-SHIRT`, `STICKER`, `MUG`, `POSTER`, `DRINKWARE`…), cached per catalog product for a day.
- Variants are sorted by colour, then size (XS→5XL, or smallest dimensions first), and carry the catalog `color_code` for swatches.
- Shipping rate names drop Printful's “(Estimated delivery: …)” suffix; use `minDeliveryDays`/`maxDeliveryDays`.
- Resized mockups: `craft.printfulStore.mockup(url, width)` and `mockupSrcset(url)` return WebP copies at `/mockups/…`, generated on first request from Printful's CDN and then served as static files.
- Shipping quotes validate the address with Printful's cost estimate first, so problems Printful would reject at order time (e.g. state and ZIP don't match) are shown before payment, tied to a field.
- Cart lines for products with no options have an empty `variantName` instead of repeating the product name.
- Checkout errors include a `field` key (e.g. `state_code`) so storefronts can show them beside the field.
