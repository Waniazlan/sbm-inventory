# SBM Inventory

Inventory Management for the SBM phone repair shop suite. Laravel 12 / PHP 8.4, PostgreSQL, React 18 / TypeScript and Vite. This is a separate application from `sbm-main` (launcher) and `sbm-sales` (invoices/payments).

## Open the local application

- Frontend: **http://127.0.0.1:5175**
- API: **http://127.0.0.1:8000**
- Initial local administrator: see the ignored `backend/.review-credentials.json` file. This account has a randomly generated password; no fixed production credentials are shipped.
- Database: local Homebrew PostgreSQL at port `5432`, with separate databases `sbm_inventory` and `sbm_inventory_test`. Set `DB_PORT=5432` in `backend/.env` for this setup; the included Docker setup uses `55441`.

Use persistent PostgreSQL storage for ongoing work. The original development cluster at `/private/tmp/sbm-inventory-pg` on port `55440` used temporary storage and may disappear when temporary files are cleared. The current local setup uses Homebrew PostgreSQL 16 storage at `/opt/homebrew/var/postgresql@16`; the supplied Docker configuration uses PostgreSQL 16 with a persistent volume.

All active users can open **My profile** from the sidebar or header avatar to update their name, password and profile picture. Pictures accept JPG, PNG or WebP up to 5 MB and 4096 × 4096 pixels. Uploads use the private `PROFILE_PICTURE_DISK` (defaults to `rustfs`, using the existing RustFS configuration); authenticated picture routes serve only the signed-in user's picture. Replacing or removing a picture deletes the previous file. Run `php artisan migrate` in `backend` to add the profile picture columns on another installation.

## Workflows

| Screen | Features |
| --- | --- |
| Overview | Live stock counts, batch-cost value, low-stock attention list, recent movements |
| Item catalogue | Automatic SKU and store barcode, printable product/unit stickers, optional individual serial tracking, camera/photo capture and exact lookup, category, supplier, brand, variants, compatible phone models, cost, optional selling price, minimum level, active status |
| Receive stock | Multiple item rows with dropdown selection and add/remove controls; shared supplier/reference; quantity, cost, batch and scanned serials per item |
| Supplier returns | Administrator table with search, supplier/status filters and pagination; popup to add an item return or update Process, Delivered and Rejected status |
| Branch transfers | Administrators send stock to another branch, receive or reject what other branches send, cancel a transfer still in transit, and search the history |
| Movement ledger | Receipts, issues, counts, sales, repair usage, returns and linked reversals; search, date/type/user filters |
| Low-stock watch | Active items at or below minimum, including out-of-stock items |
| Reports | Stock totals, supplier-return status quantities and rejected loss value, stock-in/out trends, category valuation, stock-out reasons and report tables; shared activity dates, independent pagination and full CSV exports |
| Integrations | Accepted external operations and acknowledgements |
| Settings | Categories, phone models, suppliers, staff roles/activation and immutable audit history |

New items receive an automatic SKU such as `PRN-000001` when saved. Leave the barcode blank for an automatic store code such as `SBM-P-00000001`, or use **Generate store barcode** to preview a new one before saving. Existing supplier barcode and QR values remain supported. SKUs stay unchanged when editing; existing SKUs are preserved. Manufacturer/supplier part numbers remain optional manual entries.

When adding an item, use **Find in other branches** first: search by SKU, name or barcode, then select **Use this SKU** when the product already exists there. The new item keeps that SKU and starts with the other branch's name, barcode, category and unit, so both branches see each other's stock. The other branch must confirm the SKU when the item is saved. Without a selection the item gets a new automatic SKU; give each branch its own SKU prefix so new numbers never clash. After saving, administrators can also open the item's details and select **Add to this branch** beside a branch that does not list it. That creates the item there with the same SKU, barcode, name, category, unit, price, warranty and serial tracking, and no stock; costs, suppliers and notes are not sent. Later edits are not copied. To do this for the whole catalogue, open **Branch transfers → Sync items**: it lists the items missing in this branch and in each other branch, then adds them all in both directions after confirmation. It never changes existing items or stock. A product that may already be there under another SKU (same name or barcode), or that was deleted there, is listed for checking instead. All of these use the same `INVENTORY_PEERS` and `INVENTORY_PEER_TOKEN` settings as branch stock, and both branches must run a version with them.

Administrators can change the SKU, product barcode, and unit serial prefixes under **Settings → Labels**. The defaults are `PRN`, `SBM-P`, and `SN`; previews show the resulting formats before saving. Prefixes accept up to 20 letters or numbers with internal hyphens or underscores. Changes apply only to newly generated identifiers, continue the existing number sequences, and preserve existing identifiers, manual barcode/serial values, and receipt retries. For example, changing the serial prefix to `VG` generates `VG-0000000001-12050-7` with the same cost/supplier suffix rules. Run `php artisan migrate` in `backend` to create the saved label settings on another installation.

Administrators can select **Delete** on an item in the catalogue and confirm **Delete item**. Stock, remaining batch quantities, and available serials must all be zero. Deleted items disappear from catalogue searches, stock dropdowns, and integration product lists; their movement, batch-cost, serial, and audit history remains intact and searchable in reports. Existing identifiers stay reserved, and completed stock requests can still be replayed safely. Deletion is recorded in the audit trail. Run `php artisan migrate` in `backend` to add deletion support on another installation.

Start by adding phone models and suppliers in Settings. Create items with compatibility mappings, then record receipts for opening stock. To issue or count a specific item, click its name in the catalogue and choose **Issue or adjust stock**. Repair assignments and parts usage are managed in SBM Tracking, which posts stock deductions and reversals through Inventory's repair integration. The former Repair parts page and manual assignment endpoints have been removed; existing assignments and stock history are retained.

No business sample stock is seeded. Browser checks create explicitly named verification items and immutable history; successful runs reverse their receipts and deactivate those items.

Open **Supplier returns → Add supplier return** and scan the item barcode or individual unit serial using a barcode reader, camera, photo or typed code. A unit serial automatically selects its item and receipt supplier; scan more serials from the same item and supplier to increase the quantity. Duplicate, issued, unknown and mismatched serials are rejected. Tracked items require individual serial labels. Untracked items use their product barcode and allow manual supplier and quantity selection. Complete the reason and status in the popup. **Process** keeps the quantity in on-hand stock and freezes its exact batches and serials from use. Frozen quantities are excluded from available stock, Sales/Tracking validation and normal stock consumption. **Delivered** and **Rejected** both deduct the frozen stock once, retaining its original supplier costs. Creating either final status deducts immediately. Changing between Delivered and Rejected does not deduct twice; reopening either as Process restores and freezes the quantity. Catalogue details show on-hand, frozen and available balances. Item, supplier and quantity remain fixed after creation; use **Update status** in the table for subsequent changes. Returns remain in the audit trail and movement ledger, with request protection against duplicate submissions. Run `php artisan migrate` in `backend` when updating another installation.

Open **Branch transfers → Send stock** to move stock to another branch. Scan unit serials or item barcodes, or select items by hand; tracked items need one serial per unit. Sending deducts the stock immediately and shows the transfer as **In transit**: until it is received, the units are in neither branch's on-hand stock or valuation. The other branch sees it under **Waiting for you to receive** when it opens or refreshes the page (there is no notification), checks the items, and receives the whole transfer or rejects it with a reason. Receiving adds the stock with its original unit cost, part brand, batch label and serials. The supplier is kept when a supplier of the same name exists there. Items match by SKU, then barcode; the receiving administrator can select a different item. A rejection, or cancelling before it is received, puts the original batches and serials back. Transfer movements cannot be reversed in the ledger: send received stock back with a new transfer.

Transfers use the same `INVENTORY_PEERS` and `INVENTORY_PEER_TOKEN` settings as branch stock, and `APP_URL` identifies each branch to the others, so its host must match the address the other branches list. Both branches must run a version with transfers. The receiving branch posts its stock and claims the transfer from the sender in one transaction, so a refused, cancelled or unanswered claim adds no stock and can be retried. **Receiving** means the claim arrived but its confirmation has not; opening the page in the receiving branch settles it.

**Reports** shows a status pie chart with quantities and percentages, plus current quantities and record counts for **Processing**, **Delivered** and **Rejected** supplier returns. Rejected quantities are classified as **Loss**, valued using the actual purchase-cost allocations of each return's current stock deduction. Reopening a return removes it from rejected loss totals; changes between final statuses never count an old deduction twice. The supplier-return summary, table and CSV are current snapshots, independent of the activity date range, like current stock and valuation. Reporting a loss does not deduct stock again.

## Barcode flow

Use **Overview → Quick scan**, beside **Receive stock**, for a brief item check with a wireless/USB barcode reader. The popup focuses its barcode field automatically. Scan a label: the item is found automatically after a 300 ms pause in typing, without a button click or Enter suffix. Scanners that send Enter trigger the lookup immediately. Typed or pasted codes work too. The result shows item details and the individual unit's current status, including Sold, In stock, Returned to stock, Used for repair, and supplier returns, with the latest reference and date when recorded. The field clears and remains focused for the next scan. Close with **X** or Escape. Shared product barcodes show aggregate availability; an individual serial label is needed to establish whether that exact physical unit was sold. Lookup only reads inventory records and reflects sales/returns already posted to Inventory.

1. Open **Item catalogue → Add item** (or **Edit** an existing item).
2. Select **Scan barcode**, allow camera access, frame the entire barcode, and hold steady. The camera automatically detects supported linear barcodes and QR codes, captures the encoded value, and stops for review. Aim at one label at a time. Select **Scan again** to restart.
3. Review the decoded value and select **Use barcode**. Complete the item details and **Save item**.
4. To find it later, select **Scan barcode** at the top of the catalogue, let the camera detect the label, then select **Find item**. Scans search all items, including inactive items, regardless of category or stock filters.

The barcode belongs to a catalogue item (all stock of that item), not to each individual physical unit. New items receive a unique store barcode when the barcode is blank; supplied barcode or QR values must be unique. Existing items can be assigned a barcode using **Edit → Generate store barcode**. Values accept 1–500 characters, including spaces, punctuation (such as `-`, `/` and parentheses), and non-English text. Line breaks and control characters are rejected. Leading zeroes, spaces and letter case are retained, duplicates are rejected, and assigned values cannot be cleared. A scan only fills the form; saving the item commits it.

Camera access requires HTTPS or localhost. **Choose barcode photo** and manual entry are available if camera access is unavailable. Photos are decoded locally using ZXing-C++ WebAssembly and are never uploaded or stored. The decoder is bundled with the app and served from the same origin; scanning does not require a CDN. All formats supported by the reader are enabled automatically. Regression-tested formats include QR Code, Data Matrix, Aztec, PDF417, Code 128, Code 39, Code 93, EAN-13, EAN-8, UPC-A, UPC-E, ITF, Codabar, and GS1 DataBar (RSS-14). UPC-A uses its 12-digit representation and basic GS1 DataBar uses its 14-digit GTIN to match the previous scanner. This reads encoded barcode or QR content, not OCR of the printed caption. A QR code may encode a different value from the text printed underneath; review the captured value before assigning it. Decoded URLs remain plain catalogue values and are never opened automatically. Real labels should be checked on the intended phone before rollout.

For a preview label, use [this sample Code 128 barcode](frontend/e2e/fixtures/barcode-0012345678901234.svg), containing `0012345678901234`. For letters and numbers, use [this mixed-case Code 128 barcode](frontend/e2e/fixtures/barcode-code128-00AbC123xyZ.svg), containing `00AbC123xyZ`. Additional [barcode fixtures](frontend/e2e/fixtures/product-barcodes.json) exercise the supported 2D and linear formats. Automated browser tests use real encoded images with a simulated camera and mocked API; they cover decoding, symbols and spaces, confirmation, save, exact lookup, scanning again, cancellation, permission denial, unreadable images, and mobile layout.

Existing installations must run `cd backend && php artisan migrate` to widen the barcode column and update its format constraint before saving barcode or QR values containing punctuation or more than 100 characters.

## Product stickers and individual unit serials

A product barcode identifies the type of part: all iPhone LCDs of the same catalogue item share it. A unit serial identifies one physical LCD. Enable **Track individual serial numbers** when adding or editing the product. Tracking cannot later be disabled. Enabling it for an existing product generates serials for its current stock (up to 1,000 units); historical receipt notes are preserved and are not converted into unit records.

1. Receive stock. Enter one custom serial per physical unit, one per line, or leave Serial details blank to generate unique serials in the format `SN-<10-digit sequence>-<cost in sen>-<supplier ID>`. The sequence has at least 10 digits; hyphens separate the sequence, cost and supplier ID. For example, sequence `0000000001`, cost RM120.50 (`12050` sen), and supplier ID `7` produce `SN-0000000001-12050-7`. Missing supplier IDs use `0`. Existing serials and supplied custom serials are preserved. Enabling tracking on existing stock uses each remaining batch’s original cost and supplier. If any serials are supplied, their count must match the received quantity. Serial numbers are unique across this inventory installation, preserve case and leading zeroes, and accept up to 120 printable characters. Leading/trailing whitespace is trimmed.
2. Open **Item catalogue → Labels & serials**. Choose **Product barcode** for identical product stickers, or **Individual unit serials** to select specific units. Search and filter units by in-stock/issued status; selections can span pages (up to 100 stickers per print job).
3. The default stock is **50 × 30 mm for the Xprinter XP-460B (203 DPI)**. Measure one peel-off sticker, excluding gaps: width across the roll, length along the feed. Other presets and **Custom size** support different stock; a strip containing several stickers is not one page. In the XP-460B driver, create/select a paper size matching the loaded labels (width 50 mm, feed length 30 mm for the default), use rotation 0° and 100% / actual size, zero margins, and disable auto-rotation and browser headers/footers. For gap labels, select gap media and calibrate the loaded roll in the driver. Printing opens a separate label document with exactly one sticker per page; leave the system print dialog at one copy because the document already includes the chosen number of stickers. Save as PDF is also supported. Barcodes retain their quiet zones and use whole 203 DPI printer dots, with a minimum of two dots per module. Short ASCII identifiers use Code 128; long, Unicode, or overly wide linear codes use QR to fit the sticker. On landscape stock such as the default 50 × 30 mm, QR codes sit beside the text and use the available label height for easier scanning. Store codes such as `SBM-P-00000001` preserve the exact value for catalogue lookup. An error asks for larger stock when the code cannot fit clearly. Unit stickers encode the serial and also show the product barcode as text.
4. For tracked stock issues, repair usage, or a downward physical-count adjustment, enter the exact serials leaving stock in **Unit serial numbers**. An upward count generates new serials when blank. Reversals restore the same units; later movements must be reversed first. Receipts/count increases support up to 1,000 tracked units per line.

Both the catalogue search and exact barcode scan can find a product by a unit serial. Posted movement records retain the serials used. External sales/repair clients must send `items[].serials` as one serial per line for tracked products. Sales returns must identify units from the original sale. Product API responses include `barcode` and `serial_tracking`; serials can be read through authenticated `GET /api/v1/items/{id}/units` with `state=available|issued`, `search`, and pagination. Existing clients that only send quantities can continue handling untracked products.

Run `cd backend && php artisan migrate` before using this feature on another installation. Sticker appearance and encoded values are checked in browser/PDF tests; a physical printer and scanner should be checked with the intended sticker stock.

## Business rules

- The movement ledger owns stock. A cached item balance is updated in the same database transaction. Catalogue edits cannot overwrite quantity.
- Positive whole-unit quantities only; pieces, sets and packs are supported. No negative stock or reservations.
- PostgreSQL item locks prevent concurrent over-issue. An entire external request succeeds or rolls back together.
- Posted movements and audit entries cannot be updated/deleted, enforced by database triggers. Corrections create linked reversals or reasoned count adjustments.
- Administrators manage catalogue, staff, receipts, manual issues, counts and reversals. Technicians can view availability and their own movement history; repair parts usage is recorded in SBM Tracking. Technicians cannot post manual stock movements or read item costs or valuation reports. Repair usage remains searchable in the movement ledger and repair reports.
- Money uses integer MYR sen. Valuation is **the sum of remaining batch quantity × original intake cost**. Supplier and purchase cost are entered in Receive stock. Product forms contain catalogue details and selling price; later receipts and catalogue edits never reprice existing batches or change selling prices. The receiving form requires an explicit unit cost; zero is a valid cost.
- UTC storage; display and report date boundaries use `SHOP_TIMEZONE` (Asia/Kuala_Lumpur by default).
- One inventory location per installation; stock moves between installations only through Branch transfers. Portal branch selection is not an inventory permission or tenant boundary.
- Each intake line creates a separate cost batch, even when product, supplier or batch label repeats. Serial details on products without serial tracking remain annotations. For products with **Track individual serial numbers** enabled, serial details register individual physical units. In Receive stock, add items with **+ Add item** and remove rows with the minus control. Supplier and source reference apply to the whole receipt. The ledger reason defaults automatically to "Stock received from supplier"; each item has its own quantity, cost, batch and serial details. All rows post together as one operation, and a failed row rolls back the entire receipt. **Scan serial** reads a barcode or QR code using the camera or a photo. Confirm each scan to append it on a new line in Serial details; duplicate scans in the same receipt and values exceeding the 130,000-character limit per item are rejected. Manual entry remains available.

## Batch costs and suppliers

Add or edit an item to set its optional **Warranty duration (days)**. Enter a whole number of days, use `0` for no warranty, or leave it blank when unspecified. The saved duration appears in the item details popup.

Click a product name in the catalogue to open its details and see each supplier’s received part brands and their current remaining quantities, combined across batches of the same supplier and brand. Stock with no recorded supplier is shown separately. The breakdown refreshes each time the details open and excludes exhausted stock. Create or edit a product using catalogue details and selling price. Choose the actual supplier in **Receive stock** and enter a purchase cost and optional **Part brand** on each item row. Supplier, intake cost and part brand are entered during receiving rather than in the product form. Each receipt keeps its own part brand in the immutable movement ledger and movement CSV exports; later deliveries do not overwrite earlier brands or the legacy product brand.

Quantity-only issues, sales, repair usage and stock count losses consume FIFO batches in posting order. A backdated receipt does not change already posted allocations. Scanned units consume their own batch, even when a newer unit is selected. Mixed-cost movements retain exact integer totals in the movement ledger and CSV reports; their single unit cost is blank rather than a rounded average. Positive count adjustments create a new batch using the supplied cost or current default.

Accepted sales returns restore original sale allocations and costs (the original serial’s batch for tracked units). Partial untracked returns restore the original sale’s batch allocations in order. Reversals compensate the exact original allocations. A receipt or return cannot be reversed while its batch lacks the required units; reverse subsequent usage first. All batch and serial changes share the stock ledger transaction, locks and idempotency protection.

The migration reconstructs historical batches from original receipt costs, serial history, FIFO issues, returns and reversals without modifying posted movements. Opening quantities without receipt history are explicitly labelled **Opening stock · standard cost used**, using the standard cost at migration time. Historical data that cannot be reconciled stops the migration transaction for review. Run `php artisan inventory:reconcile` to check stock, batch quantities, allocation quantities and serialized balances together. Existing historical `movements.unit_cost` snapshots remain unchanged; movement responses/reports show allocated batch unit costs and exact `total_cost` values. Legacy product supplier/cost fields remain in storage and the API for compatibility, but are omitted by product forms so edits preserve existing values. New items use the database defaults (no supplier and zero legacy cost). Older API receipts can still omit cost and use that legacy value; the current receiving form requires the actual cost.

Administrators can select **Edit** on a supplier/brand row in the product details popup to correct its brand and on-hand quantity. A reason is required. Brand corrections are stored on the affected batches with an audit entry; original posted receipts, serials, supplier IDs and costs stay intact. Quantity reductions consume FIFO only within the selected supplier/brand group. Increases create a new adjustment batch at the latest remaining intake cost in that group, shown in the editor before saving. Serialized reductions require the exact missing serials; increases generate new serials. Optimistic stock tokens reject stale forms, and request keys make retries idempotent. The catalogue and popup refresh after a save. Technicians retain read-only supplier availability without cost or edit metadata.

## Installation

Requirements: PHP 8.4 with PDO PostgreSQL, mbstring, XML, ctype, curl; Composer 2; Node 24 recommended (22.14+ supported); PostgreSQL 14+.

The repository's `.tool-versions` selects Node 24.13.0 when using asdf. Install that version with `asdf install nodejs 24.13.0` if it is not already available.

```sh
cd backend
mkdir -p bootstrap/cache storage/framework/{cache/data,sessions,views} storage/logs
composer install
cp .env.example .env
# Set DB_HOST/PORT/DATABASE/USERNAME/PASSWORD for your PostgreSQL installation.
php artisan key:generate
php artisan migrate --seed
php artisan sbm:create-admin you@yourshop.com
bash ../scripts/serve-backend.sh
```

In another terminal:

```sh
cd frontend
npm ci
npm run dev
```

Create `sbm_inventory` and a separate `sbm_inventory_test` database before migrating/testing. Seeders only create component categories. The administrator command prompts for a password of at least 12 characters. Staff accounts are managed in Settings.

For the current Homebrew development setup, start PostgreSQL before starting the backend:

```sh
brew services start postgresql@16
```

Pulling code and starting Vite do not start PostgreSQL or restore database data. If the backend reports `connection refused`, check the server and the `DB_HOST`/`DB_PORT` values in `backend/.env`, then run `php artisan config:clear` from `backend`. The example environment and PHPUnit configuration default to port `5432` for Homebrew. When using Docker, set `DB_PORT=55441` in `backend/.env` and run tests with `DB_PORT=55441 php artisan test`.

Only if the original temporary cluster is still complete (including `PG_VERSION`, configuration, and database files), it can be restarted with:

```sh
pg_ctl -D /private/tmp/sbm-inventory-pg -l /private/tmp/sbm-inventory-pg.log -o '-p 55440 -h 127.0.0.1 -k /private/tmp' start
```

The development cluster uses local trust authentication and listens only on loopback. Do not expose it externally.

## Integration status

The Inventory endpoints are implemented and tested, but **the current sbm-sales adapter is not compatible without changes**. Its existing invoice-creation stock-out lacks payment confirmation, actor and sale-line references. Inventory deliberately rejects that older payload.

[Integration contract](docs/integration-contracts.md) describes request bodies, tokens, idempotency, return rules, pagination and the exact Sales changes needed. Neither Sales nor the portal was modified. No real Repair Tracking service was available to test.

For the portal, set the Inventory application's URL to `http://127.0.0.1:5175` in the appropriate branch settings. Administrator SSO is available through SmartBusinessManager; see [SSO setup](docs/sso.md).

## Verification

```sh
# backend; dedicated sbm_inventory_test database only
php artisan test
vendor/bin/pint --test
composer validate --strict
php artisan inventory:reconcile
# frontend
npm run build
npm test
```

Browser tests require both servers, installed Chrome (override `SBM_CHROME_PATH`), and the ignored local review credentials. Create these only on a local development database with `php scripts/create-review-user.php` from the project root. Browser tests create development ledger entries; they never erase history.

See [verification evidence](docs/verification.md) and [deployment / backup instructions](docs/deployment.md).

## Native production setup

Deployment files for `inventory.vgadget.my` are prepared under `deploy/` and `scripts/install-production.sh`. See [deployment instructions](docs/deployment.md). Dependencies and frontend build are installed; activation requires running the installer with sudo.

## Central administrator sign-in

SmartBusinessManager administrator SSO is implemented with OpenID Connect. See [configuration, account linking, hosting and logout](docs/sso.md). Existing local password login remains available.
