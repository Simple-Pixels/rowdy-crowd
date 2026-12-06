# Customiser

`[rowdy_crowd_customiser]`: a four step wizard (Glassware, Design, Details, Review) for custom printed drinkware, with a live canvas preview.

**Status: working end to end on staging** (wizard, cart, checkout, approval screen, emails). Still to do before launch: real shipping and payment checks, SMTP for email, the final print fee and prices, and white variations for three glasses (see "Known limits").

## What it does

- Five glass types. Only the wine tumbler and champagne flute come in White as well as Clear; the others are clear only. Quantities are entered per colour, with the current price each beside the colour. "See bulk pricing" opens the tier table.
- The preview switches colour with two swatches. From the design step, anything not in the order is faded and offers to be added (back to step 1): a whole glass type, or the other colour of a type that is only ordered in one ("Your Wine Tumbler order is clear only. Would you like to add white too?", which focuses that colour's quantity). A second button, "No, preview clear", goes back to the colour that is in the order. Not shown when sending new artwork.
- The minimum order and price tier apply per glass type (both colours added together).
- One design is printed on every glass, scaled to that glass's print box, in a fixed centred position.
- Design: upload a PDF, PNG, JPG or SVG, or type up to 3 lines (60 characters) in one of 48 Google Fonts (searchable list; a font is only downloaded when it is picked). One print colour from swatches, or a custom colour behind the last swatch: a colour picker plus CMYK fields that stay in step (the picker's RGB is converted to CMYK; previewed as an on-screen approximation). Design size slider, 70% to 125%.
- Artwork is flattened to one solid colour: shades of one colour are fine, and the background is knocked out (white, or the colour in the picture's corners, so a JPG of white lettering on black works). A logo with **more than one colour is accepted, not blocked**: the preview shows it as one colour, the customer is told we will recreate it in their chosen colour, and the design is flagged (`multi_colour`) for staff: a badge in Print approvals, a warning on the design, a line in the team email and an "Artwork note" on the order item. Uploads are still blocked if too small, blank, over the size limit, or (SVG) containing embedded pictures.
- White print on white glass is blocked.
- **Print on both sides** is a switch on the design step (no preview change). It adds its own line, "Double-sided printing": the print cost of each glass times the multiplier setting (default 1.5, so the back adds half as much again). The print cost is the printed price less the blank price at the same quantity, or the print fee for glass types without a printed list. Staff see "Double-sided" in the list, on the design and in the order item ("Printing: Both sides").
- Event date is required and must meet the minimum lead time (Next stays disabled, with a contact link). It also warns inside the longer warning window.
- **Pricing.** Where a variation has a printed price list (print included, as on the live site) the customiser uses it and adds no fee. Otherwise it uses the blank price plus the print fee as its own line. Tiers are counted per glass type (colours combined). Over the quote limit, the button becomes "Request a quote" and links to the Contact page.

## Settings

WooCommerce → Customiser (option `rowdy_crowd_customiser`), also linked from Print approvals. Three sections: pricing and ordering, artwork, emails. The form carries a `_form` marker: saves from code without it only change the keys given, so a partial `update_option` can't switch emails off.

| Setting | Default |
| --- | --- |
| Print fee ($, ex GST) | 1.00 (**placeholder**; only for glass types without a printed price list) |
| Double-sided printing costs | 1.5 times the print cost (**assumption** from the old quoting rule) |
| Fee charged | Per glass |
| Quote above (per glass type) | 2520 |
| Minimum lead time (days) | 3 |
| Lead time warning (days) | 14 |
| Minimum artwork size (px, longest side) | 700 |
| Maximum file size (MB) | 25 (the server's post_max_size is the real limit, see below) |
| Admin notifications go to | One or more addresses, comma separated; blank uses the site admin email |
| Email on/off switches | All on. Six switches: team (order needs approval, new artwork sent) and customer (artwork received, approved, changes requested, new artwork received) |
| Customer email wording | Blank uses the default. Opening paragraph of each of the four customer emails |

## Glassware and prices

Defined in `Catalogue::definitions()` (filter `rowdy_crowd_customiser_glasses`): product ID, variation ID per colour, photo and print box.

**Prices come from the product variations**, edited in WooCommerce under each variation:

- **Printed quantity price tiers** (this module, `_rc_print_tiers`): the whole price of a printed glass, ex GST. One per line, `minimum|price`, for example `50|5.98`. An optional last line such as `2520|quote` sets where quoting starts for that glass (otherwise the Quote above setting applies). The first line is the minimum order.
- **Quantity price tiers** (the site's bulk pricing, `_rc_tiers`): blank prices, used with the print fee when there is no printed list.

Loaded so far from the live site copy: wine tumbler clear and white, gin balloon, tiny taster. **The champagne flute and beer schooner use DUMMY prices** (a copy of the wine tumbler list, marked with a `# DUMMY` first line in the variation's box) until the real lists are supplied.

The product and variation IDs are those of the AU staging site. The gin balloon, beer schooner and tiny taster are clear only (the beer schooner's two WooCommerce variations, Classic and Tumbler, both map to the one clear variation).

Photos are in `assets/glasses/` (1000 × 1000 WebP, white background). A colour with no photo of its own can borrow another colour's and be marked `placeholder` in the code (the mockup then shows "Sorry, we don't have a mockup for this one yet."); none do now. A colour can have its own print `box` when its photo's glass sits differently (the clear champagne flute does).

Other filters: `rowdy_crowd_customiser_print_colours`, `rowdy_crowd_customiser_fonts`.

## Files

```
class-module.php        Entry point (needs WooCommerce)
class-catalogue.php     Glassware, price tiers, print colours, fonts
class-settings.php      WooCommerce → Customiser
class-shortcode.php     Shortcode, assets, script config and strings
templates/customiser.php
assets/artwork.js       Upload and message checks; produces the one-colour mask
assets/customiser.js    Wizard and canvas preview
assets/customiser.css
assets/glasses/
```

## External dependencies

- PDF.js 4.10.38 from cdnjs, loaded only when someone uploads a PDF. Keep it at 4.2.67 or later (earlier releases can run script from a crafted PDF).
- Google Fonts for the message fonts.

## Opening from a range page

The bulk buy box on each range page (the site's `[rc_bulk_buy]`, in its mu-plugin) has **Add to cart** and **Add your own design**. The second links to the customiser page with the chosen glass, colour and quantity: `/custom-printing/?glass=wine-tumbler&colour=white&qty=120` (glass keys are the ones in `Catalogue`; the link updates as the style or quantity changes). The wizard reads those and opens on the **design step** with that glass in the order, but is otherwise the normal customiser: all four steps stay in the bar, **Back** goes to the glassware step (prefilled with the quantity from the range page), and the "add it to your order?" prompts send the customer there too. Without the query string the wizard starts on the glassware step as before.

The **+** and **-** buttons on a quantity move in round steps: 10 under 200, 50 from 200, 100 from 1,000 (snapping to multiples, for example 50, 60, 70 ... 200, 250 ... 1,000, 1,100). From zero or below the minimum, + jumps to the minimum.

## How an order flows

1. **Wizard** (`customiser.js`) checks everything in the browser, then POSTs to `POST /wp-json/rowdy-crowd/v1/customiser/orders` and sends the customer straight to checkout (the response carries `checkout_url`).
2. **Intake** (`class-intake.php`) validates it all again on the server: glass lines against the catalogue, minimum per glass type, quote threshold, colour and size, event date (minimum lead time), the approval tick box, and every file (see below). Prices are never taken from the browser.
3. **Designs** (`class-designs.php`) stores a design as a private post type `rc_design`: lines, parameters, revisions, history. Status starts as `draft`.
4. **Cart** (`class-cart.php`) adds one cart line per glass and colour, carrying the design ID. Prices are set from the glass type's combined quantity (after the bulk pricing mu-plugin), the print fee is a taxable cart fee, quantity can't be edited in the cart, and the mockup replaces the product photo in the cart and checkout blocks.
5. **Orders** (`class-orders.php`) copies the design details onto the order line (visible in emails and the dashboard). When the order reaches Processing or Completed (paid), the design moves to `awaiting_approval` and the emails go out. Cancelled or refunded orders cancel designs still waiting.
6. **Approvals** (`class-approvals.php`): **Print approvals** in the dashboard (needs `manage_woocommerce`, with a bubble for the waiting count). Staff see mockups, the print file (download, plus a preview in the print colour), colour, size, order, event date, notes and history, then **Approve** or **Request changes** (a message is required). A "Custom print artwork" box on the order screen links to the design.
7. **Emails** (`class-emails.php`), sent through the WooCommerce mailer: customer gets "we have your artwork", "approved" and "we need a change" (with a link), and "we have your updated artwork"; admin gets "needs approval" and "updated artwork". Admin emails go to the setting above.
8. **Changes requested**: the email links to `/update-artwork/?design=ID&key=TOKEN` (page 1814 on staging, shortcode `[rowdy_crowd_artwork_update]`). The wizard opens on the design step only, glasses fixed, with the staff message shown. `POST /customiser/revisions` stores a new revision and sets the design back to awaiting approval. The key is the design's token. That page is never cached.

**One custom design at a time.** The printer takes one design at a time, so a cart that already holds a custom design can't start another. On load the wizard asks `GET /customiser/cart`; if a design is there, an overlay (inert page behind it) offers **Continue to checkout** or **Remove from cart and start again** (`DELETE /customiser/cart`, which removes only the custom lines). `POST /customiser/orders` also refuses with a 409 when the cart already holds a design, so the rule holds without the overlay. There is no way to edit a design in the cart: remove it and start again. In the review step each line has a **Remove** link; removing a line that leaves a glass type under its minimum, or nothing, sends the customer back to the glassware step with the reason.

Designs that never reach an order are deleted after 30 days (daily cron `rowdy_crowd_customiser_cleanup`).

## Files and security

- Files are sent as **base64 text, not file uploads**. Kinsta's Cloudflare WAF blocked requests containing ordinary PNG data at random (a "Sorry, you have been blocked" page), while the same data as text passes. Costs a third more bandwidth.
- Checks on the server: PNG (real PNG, minimum size, pixel limit), PDF (header, no JavaScript, Launch, EmbeddedFile or OpenAction), SVG (plain shapes only: no scripts, pictures, links, entities, external urls; styles allowed). Preview and mockup PNGs are re-encoded with GD to drop hidden data. The browser's colour check is a convenience only.
- **Originals and print previews** go to `ROWDY_CROWD_PRIVATE_DIR` if set, else `<site>/private/rowdy-crowd-designs`, else `uploads/rowdy-crowd-private`. **On Kinsta PHP is not allowed to use `private`** (open_basedir), so files land in uploads behind a 128-bit random folder name: unguessable, but anyone with the exact link could open it. Staff downloads go through an authenticated handler (nonce and capability, forced download for SVG, `nosniff`, CSP sandbox).
- **Mockups** are public by design (cart, checkout, emails), in `uploads/rowdy-crowd-designs/<token>/`.
- The REST endpoints are public (customers are guests, the page is cached, so no nonce can be relied on), limited to 40 requests per visitor per hour, and nothing reaches staff until an order is paid.
- Maximum file size is the smaller of the setting and about three quarters of PHP's `post_max_size` less 2 MB (previews). At 8 MB that is about 4 MB.

## Known limits

- The colour and resolution checks run in the browser only. The server checks file type, safety and PNG size, but does not re-check the colour count.
- Only page 1 of a PDF is used. Resolution inside a PDF is not checked, so a PDF wrapping a small picture can pass.
- Prices are shown in AUD, ex GST. Currency switching (including how the print fee converts) and hiding the customiser from US visitors are not handled.
- Gin balloon, beer schooner and tiny taster are clear only, so there is nothing to switch and no white variation is needed.
- The Print approvals screen shows the font name only (staff recreate text from it); fonts come from Google, so the font itself is not stored with the order.
- Order status stays Processing while artwork is checked; the design has its own status. Nothing is sent to the printer or Cin7 yet.
- One customiser per page.

## Still to do

Customer view of artwork status in My Account, printer notification on approval, Cin7 and Klaviyo, US visibility, multi-currency checks, and reminders if a customer doesn't answer a changes request.
