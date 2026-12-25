=== Building Explorer – Interactive Floor Plans & Apartment Selector ===
Contributors: buildingexplorer
Tags: real estate, floor plan, apartments, interactive map, property
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let buyers find their own apartment – from the estate to the unit card. Interactive buildings, floor plans and live availability for developers.

== Description ==

Building Explorer turns your renders and floor plans into a clickable apartment selector. Buyers click an estate, a building and a floor, see which units are available, filter the list and open the unit card – without clicking through page after page.

Everything is drawn on your own images in the built-in outline editor and stored on your own site. You need no page builder and no jQuery: a block and a shortcode work with any theme. Videos, 360° tours and the optional Freemius opt-in use outside services – only when you choose them (see “External services”).

**Live demo:** [getbuildingexplorer.com](https://getbuildingexplorer.com/)

= Interactive plan =

* Estate › buildings › floors › units, each level on its own image (aerial view, elevation, floor plan)
* Outline editor with snapping, zoom and copying outlines between similar floors
* Live availability on hover: status colours, counters per building and floor
* Lock buildings that are not on sale yet, add a short note shown on the plan
* Setup wizard: the estate, buildings and floors in a few minutes

= Units =

* Apartments, commercial units, parking spaces, garages and storage rooms
* Statuses with your own labels and colours (available, reserved, sold, hidden…)
* Area, rooms, price, price per m², floor, exposure, balcony / terrace / garden, completion date
* Floor plan, gallery, PDF unit card, video and 360° tour (loaded only after a click)
* Garages and storage rooms linked to an apartment, with a package price
* Finish standards with an estimated price, sales advisors with contact details

= Unit list =

* Table under the plan or on its own page, with sorting and pagination
* Filters: type, building, floor, rooms, area and price ranges, features, exposure, completion date, status, promotions
* Filters are kept in the address – a search can be shared
* Unit window and unit page with all the details and an enquiry button

= Prices you can trust =

* Promotional prices with the lowest price from the last 30 days
* Public price history of every unit (optional)
* Prices of sold units can be hidden

= Data =

* Import and export of the price list (CSV / Excel), in batches – hundreds of units at once
* Enquiry form from Contact Form 7 or another form plugin (a ready form in one click)

= Look =

* 7 built-in templates inspired by typical developer sites – a starting point for your own look
* Your own colours of the plan, the unit list and the unit card, changed on a live preview
* Your choice of list filters, columns, sorting and pagination, and of the plan navigation and legend
* Plan highlight settings: opacity, outlines, colour by status or by availability
* Templates can be overridden in your theme, CSS variables, hooks and filters

= Building Explorer Pro =

Pro adds sales and automation tools: synchronization of prices and statuses (from a file, a URL or VOX CRM, every day), tiles view of the list, favourites and comparison, estate management and several looks saved under your own names. Pro is a separate plugin, available at [getbuildingexplorer.com/pro](https://getbuildingexplorer.com/pro/). Everything in this free plugin works fully, without a licence key and without limits on estates, buildings, units or time.

== Installation ==

1. Install the plugin from Plugins › Add New (search for “Building Explorer”) or upload the zip file, then activate it.
2. Click “Start” – the wizard creates the estate, the buildings and the floors.
3. Add the images (aerial view, elevations, floor plans) and draw the outlines in the editor.
4. Add the units (one by one or from a CSV / Excel price list).
5. Insert the “Building Explorer” block (or the `[building_explorer id="…"]` shortcode) on any page.

== Frequently Asked Questions ==

= Does it work with my theme? =

Yes. It is a regular block and shortcode with its own lightweight styles. It does not need a page builder or jQuery, and every template can be overridden in your theme.

= Do the floor plans need a special format? =

No. Any image works – a render, a photo or an export from a PDF. You draw the outlines on top of it in the built-in editor.

= Is there a limit on units or buildings? =

No. One import file can have up to 2,000 rows (2 MB), so that the import also works on small servers – a longer price list is imported as several files.

= Can I import my price list? =

Yes. Export a sample file, fill it in Excel or Google Sheets and import it back. Existing units are updated, new ones are created; nothing is saved before you confirm the preview.

= Does it load anything from other websites? =

Only if you use such a function. Videos and 360° tours that you add are loaded from their service after a visitor clicks them. Usage data goes to Freemius only if you agree to it after activation. See “External services” below.

= How do I get support? =

Free version: the support forum on WordPress.org. Pro: [getbuildingexplorer.com/support](https://getbuildingexplorer.com/support/).

== Screenshots ==

1. Interactive plan of an estate with live availability.
2. Floor plan with units coloured by status.
3. Unit list with filters under the plan.
4. Unit window: floor plan, gallery, price and the enquiry button.
5. Outline editor – drawing buildings on the aerial photo.
6. Outline editor – units on a floor plan.
7. Unit form in the admin.
8. Built-in templates.

== External services ==

Plans, units, prices and enquiries stay on your site. The plugin can use the external services below – each one only after the action described.

= Freemius =

The plugin includes the Freemius SDK: usage statistics and notices (only if the site administrator agrees on the opt-in screen) and the page with the prices of the Pro plugin (loaded from Freemius only when the administrator opens it). No function of this plugin depends on it. If you skip the opt-in, no data is sent. When you agree, Freemius receives the site address, the WordPress, PHP and plugin versions, the administrator’s name and e-mail address. [Terms of Service](https://freemius.com/terms/), [Privacy Policy](https://freemius.com/privacy/).

= Videos and 360° tours (YouTube, Vimeo, Matterport, Kuula, 3D Estate) =

When you add a video or a virtual tour link to an estate, building or unit, the plugin shows a button. Only after a visitor clicks it, the player is loaded from the service (and the service receives the visitor’s IP address and browser data, like any embedded content). YouTube videos use the privacy-enhanced youtube-nocookie.com domain.

* YouTube: [Terms](https://www.youtube.com/t/terms), [Privacy Policy](https://policies.google.com/privacy)
* Vimeo: [Terms](https://vimeo.com/terms), [Privacy Policy](https://vimeo.com/privacy)
* Matterport: [Terms](https://matterport.com/terms-of-use), [Privacy Policy](https://matterport.com/legal/privacy-policy)
* Kuula: [Terms](https://kuula.co/page/terms), [Privacy Policy](https://kuula.co/page/privacy)
* 3D Estate: [Privacy Policy](https://3destate.pl/polityka-prywatnosci/)
* Other tour services only if the site administrator adds them in the settings – their own terms apply.

= Links =

Links to getbuildingexplorer.com (information about Pro, support) and WhatsApp (wa.me, contact link of a sales advisor, if you fill in the number) are plain links – nothing is loaded until someone clicks them. An optional “Building Explorer” credit link on the plan is off by default.

== Third-party libraries ==

* [noUiSlider](https://refreshless.com/nouislider/) 15.8.1 – range sliders in the unit list filters. MIT License, (c) Léon Gersen. Unminified source and licence: `assets/vendor/nouislider/`.
* [Freemius WordPress SDK](https://github.com/Freemius/wordpress-sdk) – opt-in usage data and the page with the prices of the Pro plugin. GPL v3.

== Changelog ==

= 1.0.0 =
* First public release.
