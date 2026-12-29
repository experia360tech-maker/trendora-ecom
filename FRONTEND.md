# Marketplace frontend integration

Use this guide for screen behavior and [API.md](API.md) for the endpoint table and request fields. The Postman files cover the website, vendor portal and admin portal. The API prefix is already included in baseUrl. All paths below are relative to it.

## Start here for the new features

Extract the entire ZIP so the sample, script and Postman files stay together. Ask the backend team for the deployed API origin with these changes and the banner migration applied. The ZIP contains client integration materials only. An older healthy API may still lack the new endpoints.

| Client | First request | What to build |
| --- | --- | --- |
| Storefront | [GET /products](#product-search-and-filters) | Search, sort controls, multi-select filters and paging |
| Storefront | [GET /banners](#homepage-banners) | Mount the included carousel or render your own banners |
| Approved vendor | [GET /vendor/dashboard](#vendor-portal) | Separate cards for low stock and sold out |
| Approved vendor | [POST /vendor/products/import](#vendor-portal) | CSV picker, row errors and pending listings |
| Super admin | [GET /admin/banners](#homepage-banners) | Manage banners and view metrics, or use the supplied admin page |

Public requests need no token. Vendor and admin requests require the correct panel token. Use the helper in [Client setup](#client-setup) for the examples. Do not include private credentials in the storefront or a shared Postman export.

## Service status

Open the backend origin at / for the public status page. It checks the same database connection as GET /api/v1/health and refreshes every minute. Use the JSON endpoint for programmatic checks. Both return HTTP 503 when the database is disconnected.

## First request in Postman

1. Import [the collection](postman/Marketplace.postman_collection.json) and [the environment](postman/Marketplace.postman_environment.json). Select **Marketplace local**. Set baseUrl to your development or staging API, for example `http://127.0.0.1:8000/api/v1`, without a trailing slash. The backend must have all current migrations, including create_banners_table.
2. Send **Public → Health → Health check**. Expect HTTP 200 and database connected. A 503 means the API cannot reach its database.
3. Fill in local credentials from the table. Run the relevant login in **Authentication & profile**. Each login saves its own bearer token in the selected environment. Send **Current user** to check identity. Customer registration also saves a token. Vendor application requires approval before login.
4. Select individual requests. **Do not run the whole collection.** It includes deletes, emails, account blocking, order cancellation and manual refund recording. Use disposable accounts and sample orders. Query parameters are unchecked examples. Enable only those you need.
5. Keep passwords, reset links and tokens local. Share only the blank environment. If you switch servers or accounts, clear old tokens and IDs. Password recovery examples default to customerEmail. Substitute the appropriate email for another panel. Paste the entire signed verification link into signedVerificationUrl without editing it.

| Postman folder | Login panel | User role | Local environment keys |
| --- | --- | --- | --- |
| Website | website | customer | customerEmail, customerPassword, customerToken |
| Vendor | vendor | vendor | vendorEmail, vendorPassword, vendorToken |
| Admin | admin | super_admin | adminEmail, adminPassword, adminToken |

## Client setup

For Trendora, set VITE_API_URL to the HTTPS API origin only in the Vite build environment. The client appends /api/v1. Rebuild and redeploy after changing the origin. Laravel CORS must allow the deployed frontend origin without the repository path or hash. For a free ngrok development tunnel include the warning-skip header on fetch requests, including images. Keep Laravel and ngrok running. Never bundle credentials. The example uses an in-memory token for one panel. Keep tokens separate across panels and clear private cached data on logout, session expiry or account change. For separate origins, allow your frontend origin and Authorization header on the backend. Postman success alone does not establish browser CORS support.

```js
const origin = new URL(import.meta.env.VITE_API_URL).origin;
const base = origin + "/api/v1";
const tunnelHeaders = new URL(origin).hostname.endsWith(".ngrok-free.dev")
  ? { "ngrok-skip-browser-warning": "true" } : {};
let token;

async function api(path, { method = "GET", body, auth = true, file = false } = {}) {
  const headers = { Accept: "application/json", ...tunnelHeaders };
  if (auth && token) headers.Authorization = "Bearer " + token;
  if (body !== undefined && !(body instanceof FormData)) {
    headers["Content-Type"] = "application/json";
    body = JSON.stringify(body);
  }
  const res = await fetch(base + path, { method, headers, body });
  if (res.ok && file) return res.blob();
  const data = res.status === 204 ? null : await res.json().catch(() => null);
  if (!res.ok) {
    if (res.status === 401 && auth) token = undefined;
    throw Object.assign(new Error(data?.message || res.statusText), {
      status: res.status, fields: data?.errors || {}
    });
  }
  return data;
}

async function login(email, password, panel = "website") {
  const session = await api("/auth/login", {
    method: "POST", auth: false, body: { email, password, panel }
  });
  token = session.token;
  return session.user;
}
```

Login returns user and token at the root. GET /auth/me returns the user directly. PUT /profile returns user and message. For logout call POST /auth/logout and clear local session state. Changing a password ends other sessions. Resetting it ends all sessions. Implement /reset-password with email and token from the email link, and /email-verified with status success or invalid. Keep reset links out of logs.

Most detail responses use data. Resource pages use data, links and meta. Direct paginators such as /returns and /admin/customers expose current_page and last_page at the root. Do not assume every response has a data property. Treat prices as decimal strings or numbers and format for display. Use server totals for payment.

## Which identifier to send

| Variable | Source and use |
| --- | --- |
| categoryId, categorySlug | GET /categories returns a nested tree. Use IDs for writes and slugs for public detail. |
| productId, productSlug | GET /products or the selected option in data.variants. Public detail uses the slug. Cart, reviews and wishlist use the selected ID. |
| cartItemId, addressId | data.items[].id from /cart and data[].id from /addresses. |
| orderId | data.id from POST /orders. Use for customer and admin detail and invoices. order_number is for display. |
| vendorOrderId | data.vendor_orders[].id on the parent or data[].id from /vendor/orders. Use for vendor detail/status and the admin vendor-orders segment. |
| orderItemId | data.vendor_orders[].items[].id on order detail. Use for a return. |
| vendorProfileId | data[].id from /admin/vendors. The nested user ID differs. |
| customerId, returnId, reviewId | IDs from the corresponding lists. Inspect the selected row before changing status. |

Postman saves common IDs after creation, including the first vendor part and first line after checkout. For multiple vendors or existing records, set IDs manually from the intended row. A failed request may leave earlier values in the environment.

### Images during ngrok testing

An img element cannot add request headers. Use this helper for tunnel images and call the returned cleanup function when the image changes or unmounts.

```js
async function loadProductPhoto(img, url) {
  if (!url) return () => {};
  if (new URL(url, origin).origin !== origin || !Object.keys(tunnelHeaders).length) {
    img.src = url;
    return () => {};
  }
  const response = await fetch(url, { headers: tunnelHeaders });
  if (!response.ok || !response.headers.get("content-type")?.startsWith("image/")) {
    throw new Error("Photo unavailable");
  }
  const src = URL.createObjectURL(await response.blob());
  img.src = src;
  return () => URL.revokeObjectURL(src);
}
```

## Homepage banners

Open the API origin's /admin/banners with a super-admin account. Use the editor to preview images, set display order, schedule and publish. Use /banners/preview to see the published feed without sending analytics. The backend root remains the status page.

For a storefront, copy [marketplace-banners.js](public/marketplace-banners.js) next to the module that imports it. Add `<div id="homepage-promotions"></div>` to the homepage and run this code after the container mounts. This example uses the existing base variable and a hash router. Remove the element on unmount to stop refreshes. The component sends tracking events itself. Avoid sending duplicate events.

```js
import "./marketplace-banners.js";
const widget = document.createElement("marketplace-banners");
widget.setAttribute("api", base);
widget.setAttribute("store", location.origin + location.pathname + "#");
document.querySelector("#homepage-promotions").replaceChildren(widget);
```

Set store to the storefront URL prefix. The default links use /products/{slug}, /products?category={slug}, /vendors/{id}, /latest-arrivals and /products. Adapt the component's target method to your router or use custom HTTPS links. The component groups hero slides at the first hero position, switches mobile images at 640px, refreshes the feed every minute and removes expired offers. Swiping, previous/next, pause and reduced motion are supported. Impressions count once per banner per mount when at least half visible. The preview attribute suppresses tracking. For custom clients see API.md for fields and event endpoints.

### Managing banners in your own admin client

The browser page /admin/banners is relative to the backend origin. API requests below use the base ending in /api/v1. Load the full list before reordering. The server requires every ID exactly once.

```js
async function createHero(title, desktopFile, mobileFile) {
  const body = new FormData();
  body.set("type", "hero");
  body.set("title", title);
  body.set("target_type", "products");
  body.set("cta", "Shop now");
  body.set("desktop_image", desktopFile);
  if (mobileFile) body.set("mobile_image", mobileFile);
  return (await api("/admin/banners", { method: "POST", body })).data;
}
async function publishBanner(id) {
  return (await api("/admin/banners/" + id + "/status", {
    method: "PATCH", body: { is_active: true }
  })).data;
}
```

Creation defaults to disabled. Preview before calling publishBanner. For replacement images, POST to /admin/banners/{id} with a FormData field named _method set to PATCH. See [banner fields and schedules](API.md#homepage-banners) for target values, timestamps and analytics.

## Product search and filters

Use GET /products. Omit sort to rank a search by relevance or show newest first when browsing. Sort options include relevance, newest, oldest, price_asc, price_desc, name, name_desc, rating, most_reviewed and discount. Use 1 for checked in_stock, new_only or on_sale toggles and omit unchecked toggles. Send min_discount as a percentage, for example 25. Use size and color for structured variants. Products with sizes or colors only in descriptions can still match a text search.

```js
const filters = new URLSearchParams({search: "cotton shirt", in_stock: "1", sort: "price_asc"});
for (const size of ["M", "L"]) filters.append("size[]", size);
filters.append("color[]", "Blue");
const matches = await api("/products?" + filters, { auth: false });
```

Reset page to 1 whenever filters change. Use links.next or links.prev for subsequent pages. Debounce search input and discard stale responses. Show a clear-filters action for an empty result. A 422 response identifies invalid fields. See API.md for accepted ranges.

## Website walkthrough

1. Browse GET /products with search, category slug, vendor_id, min_price, max_price, min_rating and sort. Sort examples include price_asc, price_desc, name and rating. GET /products/{slug} includes visible siblings when grouped. Change the displayed price, images, stock and product ID on option selection.
2. Load /wishlist/ids for heart icons. POST /wishlist/{product}/move-to-cart returns a cart. After login POST /cart/merge once with guest items and show top-level warnings for skipped or reduced quantities. Replace local cart state with the returned data.
3. Add a saved address. PATCH /addresses/{address}/default sets the default. Preview checkout again whenever address, cart or coupon changes.
4. Disable submit during placement. On a timeout check order history before retrying. After success clear the cart cache and navigate to /account/orders/{id}.

```js
async function preview(productId, addressId, couponCode) {
  const cart = await api("/cart/items", {
    method: "POST", body: { product_id: productId, quantity: 1 }
  });
  if (!cart.data.summary.can_checkout) return { issues: cart.data.items };
  return refreshQuote(addressId, couponCode);
}

async function refreshQuote(addressId, couponCode) {
  const params = new URLSearchParams({ address_id: String(addressId) });
  if (couponCode) params.set("coupon_code", couponCode);
  return (await api("/checkout?" + params)).data;
}

async function placeOrder(quote) {
  if (!quote.can_place_order) throw new Error("Check cart and address");
  return (await api("/orders", { method: "POST", body: {
    address_id: quote.address.id, payment_method: "cod", coupon_code: quote.coupon?.code
  }})).data;
}
```

The Postman order example omits coupon_code. If a coupon was previewed, add the same code to the order body. Render tracking per vendor part. Show cancellation only when can_cancel is true. GET /reviews/eligible lists delivered purchases eligible for reviews. Submit product_id and a rating from 1 to 5. Use /reviews/mine to edit or delete.

**Returns** require a paid, delivered order. Submit one full line per request with order_item_id and reason. Display the amount returned by the server. Track requested, approved, rejected and refunded in GET /returns. Rejection is final. For partial refunds the order can still show paid.

**Invoices** require authorization. Fetch the HTML as a blob on a user action, then display a link to open it. Release the URL when the link is removed. Use the browser print dialog for PDF output. Cancelled orders are excluded.

```js
async function attachInvoice(link, orderId, admin = false) {
  const path = (admin ? "/admin" : "") + "/orders/" + orderId + "/invoice";
  const url = URL.createObjectURL(await api(path, { file: true }));
  link.href = url;
  link.target = "_blank";
  link.rel = "noopener";
  return () => URL.revokeObjectURL(url);
}
```

## Latest arrivals and NEW badges

**Storefront.** Fetch GET /latest-arrivals?per_page=8 without authentication for the homepage. Use data[] for the cards, links and meta for a paginated See all page, and duration_days for optional copy. Hide the section when data is empty. Filter by category slug if needed. The list includes sold-out products, so keep the existing in_stock check for cart buttons.

```js
async function latestArrivals(categorySlug, page = 1) {
  const params = new URLSearchParams({ per_page: "8", page: String(page) });
  if (categorySlug) params.set("category", categorySlug);
  return api("/latest-arrivals?" + params, { auth: false });
}

function productBadge(product) {
  return product.is_new === true ? "NEW" : null;
}
```

Use the same boolean on catalog, detail, selected variant and recommendation cards. Let the server decide expiry. A product created exactly 14 days ago has expired under the default setting. Updating or approving it does not refresh its age.

**Admin settings.** Prefill a numeric field from data.duration_days. Accept integers from 1 to 365, handle 422 fields.duration_days and display the saved value. After saving, invalidate cached product lists, detail pages and arrival queries. Refresh on page revisit so expired badges disappear.

```js
async function readArrivalDays() {
  return (await api("/admin/settings/latest-arrivals")).data.duration_days;
}

async function saveArrivalDays(days) {
  return (await api("/admin/settings/latest-arrivals", {
    method: "PUT", body: { duration_days: Number(days) }
  })).data.duration_days;
}
```

In Postman use Public → Latest arrivals and Admin → Latest arrivals. Changing the duration affects every customer. Test with a staging admin account.

## Recently viewed and recommendations

**Product page.** After a successful detail load, use the selected option's actual ID and slug. Record once per intentional page visit or option selection, never on card renders or prefetch. The public related list also works for guests. Keep suggestions independent of product loading and hide empty sections.

```js
async function onProductOpened(product, isCustomer) {
  const slug = encodeURIComponent(product.slug);
  const [related, recorded] = await Promise.allSettled([
    api("/products/" + slug + "/recommendations?limit=6", { auth: false }),
    isCustomer ? api("/recently-viewed", {
      method: "POST", body: { product_id: product.id }
    }) : Promise.resolve()
  ]);
  return {
    related: related.status === "fulfilled" ? related.value.data : [],
    refreshHistory: isCustomer && recorded.status === "fulfilled"
  };
}

async function removeRecent(productId) {
  await api("/recently-viewed/" + productId, { method: "DELETE" });
}

async function clearHistory() {
  await api("/recently-viewed", { method: "DELETE" });
}
```

**Home and account.** For signed-in customers fetch GET /recently-viewed?limit=12 and GET /recommendations?limit=8 independently. Render data[] as product cards using id, slug, name, image, price and in_stock. History can include out-of-stock products. Suggestions only include available stock. Use product IDs for removal. Confirm before clearing all history. Writes return 204, so skip JSON parsing. Refresh both lists after history changes and refresh suggestions after wishlist changes. Clearing history leaves wishlist-based suggestions active.

**Privacy.** Scope cached lists to the signed-in user and clear on logout. Guest history is optional browser-local state. No guest identifiers or automatic history merge are provided. Guests can use related products without signing in.

**Postman.** Set productId and productSlug from the same public product. Try Public → Recommendations, then sign in as Website and open Customer → Recently viewed and Customer → Recommendations. Record A, B, A and verify A appears once ahead of B. Remove A, clear history and check the empty list.

## Vendor portal

- **Dashboard** uses /vendor/dashboard?range=7d. Plot daily_subtotals by date, show delivered_subtotal and customer_refunds separately, and show low_stock and out_of_stock as separate current counts. Low stock excludes sold-out products. These values do not represent payouts.
- **Products** use /vendor/products. Each option is a separate product with the same variant_group, unique SKU, and distinct variant_size or variant_color. Send the group on edits. Use a fresh sku in Postman for each option. New listings require approval.
- **Bulk upload** offers [a CSV template](postman/products.csv). Replace the sample category IDs and SKUs. Append a UTF-8 CSV (up to 100 products, 1 MiB) to FormData under file and POST /vendor/products/import using the vendor token. Let the browser set the multipart boundary. On 201 show data.created and use data.product_ids in row order for images. On 422 display errors.file and row errors such as rows.3.sku (header is row 1). No listings are saved on validation failure. See API.md for columns.
- **Images** use POST /vendor/products/{product}/images. Append each file under images[] to FormData. Let the browser set the multipart boundary. Choose files manually in Postman. Up to five JPEG, PNG or WebP files per upload, 2 MB each. Limit each file to 12 megapixels and 10,000 pixels per side, eight images per product. HTTP 201 returns data[]. Use each url unchanged in an img element, including legacy URLs. Allow the API origin in your image policy. New images are public WebP files up to 1600 pixels on the longest side. No storage keys or Base64 handling are needed. Postman captures imageId for management and imageUuid for Public → Products → Download product WebP. Refresh product detail after changing the primary image or deleting one.
- **Orders** use /vendor/orders/counts for badges and /vendor/orders/{vendorOrderId} for details. Enable only allowed_next_statuses. Confirm, ship with tracking_number and carrier, then mark delivered. Cancellation requires reason and is available before shipment.
- **Reviews** use /vendor/reviews and PUT or DELETE /vendor/reviews/{review}/reply. PUT takes reply up to 1,000 characters.

### Stock alerts and CSV import

Read data.low_stock and data.out_of_stock directly. The backend emails the owning vendor when stock drops into the low range or reaches zero. No browser polling or notification POST is needed for email delivery.

```js
async function importProducts(file) {
  const body = new FormData();
  body.set("file", file);
  try {
    const { data } = await api("/vendor/products/import", { method: "POST", body });
    return { created: data.created, ids: data.product_ids };
  } catch (error) {
    if (error.status !== 422) throw error;
    return { created: 0, errors: error.fields };
  }
}
```

Display field errors using bracket access such as `result.errors["rows.3.sku"]`. The header is row 1. After success, refresh the vendor list. Upload images separately. After a timeout, check existing SKUs before retrying.

## Category controls

Open /admin/categories on the Laravel origin to sign in as a super admin. The page uses the existing bearer API. For a separate panel, load all pages of GET /admin/categories and group by parent_id. PATCH /admin/categories/{category} with only the field being changed, for example {"sort_order":2}, {"is_active":false} or {"is_active":true}. Lower numbers appear first. Use is_active for the switch and is_visible for the storefront status. Hiding a parent preserves each child setting. Refresh the category tree and cached catalog after changes.

## Admin portal

| Screen | Integration |
| --- | --- |
| Banners | [Create, preview and publish](#managing-banners-in-your-own-admin-client). Display impressions, clicks and ctr_percent from the admin response. |
| Dashboard and exports | GET /admin/dashboard and /admin/reports/{sales,products,vendors,customers,coupons,inventory}. Use range=custom with from and to in YYYY-MM-DD, up to 366 days. Inventory is current. JSON reports return data, summary and range. Fetch format=csv as a blob. |
| Vendors and products | Approve or reject pending entries. Send reason on rejection. Use the vendor profile ID for applications. |
| Categories and coupons | Manage /admin/categories and /admin/coupons. Coupon type is percent or fixed. Display server validation for codes and usage limits. |
| Customers | Search /admin/customers with search and is_active=0 or 1. Detail returns data and orders. Confirm before blocking because active tokens are revoked. Reactivation requires a fresh login. |
| Orders and invoices | Use parent ID for payment and invoice. Mark paid after COD collection. For fulfillment select a vendor part and use both IDs. |
| Returns | PATCH /admin/returns/{id} with approved or rejected. After repayment outside the API, record refunded with a unique reference and optional restock. This endpoint records the payment only. |
| Review moderation | PATCH /admin/reviews/{review}/status with published or hidden. Confirm before permanent deletion. |

## Error handling and acceptance checks

- **401** clear the session and request login. **403** show the account, approval or permission message. **404** refresh stale lists. **422** show errors by field and fall back to message, including invalid login. **429** respect Retry-After. For network failures and 5xx, avoid automatic retries of writes.
- Test with separate accounts. Verify a pending vendor cannot enter the portal, two variants retain independent stock, and a second customer cannot open another invoice.
- Complete a COD order, deliver each part, record payment and request one return. Check the refund on the invoice and dashboard. Confirm blocked customers lose access. Use only a disposable test environment.


## Super-admin edits and deletion

Use PUT or PATCH with the changed fields, or DELETE without a body, at `/api/v1/admin/{resource}/{id}`. Send the admin bearer token. Confirm permanent deletion in the panel and display the API message for HTTP 422.

| Resource | Editable fields | Deletion |
| --- | --- | --- |
| products | name, description, category_id, price, compare_at_price, stock, is_active | Soft delete. Order lines remain intact. |
| vendors | business_name, business_phone, address_line, city, state, postal_code, country | Use the vendor profile ID. Requires no orders or current listings. Permanently removes the account, profile and previously soft-deleted listings. |
| customers | first_name, last_name, phone | Requires no orders. Permanently removes the account and dependent data. Use the status endpoint to deactivate instead. |
| orders | ship_name, ship_phone, ship_address_line1, ship_address_line2, ship_landmark, ship_city, ship_state, ship_postal_code, ship_country, notes while all parts are pending | Permanently removes the order and lines only after full cancellation with pending or failed payment, no paid timestamp, returns or remaining coupon usage. |

Account deletion revokes tokens. Keep payment, fulfillment, approval and customer status changes on their dedicated endpoints.
