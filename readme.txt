=== Japan Delivery Scheduler for WooCommerce ===
Contributors: pnhkanri
Tags: woocommerce, delivery date, delivery time, japan, shipping
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Shipping-holiday calendar and preferred delivery date/time (お届け希望日・時間帯) selection for Japanese WooCommerce stores.

== Description ==

Japan Delivery Scheduler lets you manage the days your store does not ship on a calendar, and offers customers a preferred delivery date (お届け希望日) and time slot (お届け希望時間帯) at checkout. The earliest date a customer can choose is calculated from your shipping schedule, so customers never pick a date you cannot meet.

= Shipping holiday calendar =

* Click days on a calendar to mark shipping holidays (発送休業日); click again to remove them. Select as many days as you like and move between months without losing your changes.
* Turn weekdays on or off to make them weekly shipping holidays (Saturday and Sunday are on by default).
* Cancel a single holiday — for example ship on one Saturday — without touching the weekly setting.
* Import Japanese national holidays (祝日) from a CSV file such as the one published by the Cabinet Office (内閣府). They are marked 祝 on the calendar, kept apart from your own holidays, and become shipping holidays only when you turn on the "National holidays" switch. Shift_JIS and UTF-8 files are accepted. An import replaces the holidays from today on (you are asked to confirm first) while past ones are kept. The settings page shows the date of the last import, so you do not forget to import next year's holidays.
* View three months back and one year ahead. Past days are read-only and your data is kept for as long as you like.

= Delivery date calculation =

* Orders placed before the cut-off time (14:00 by default) ship the same day; later orders ship from the next shipping day.
* Shipping holidays, closed weekdays and (when the switch is on) national holidays are skipped when finding the ship date.
* The earliest delivery date is the ship date plus your transit days (4 by default, counted as calendar days). Customers choose from a configurable number of days (14 by default).
* The list refreshes itself at the cut-off time and at midnight, and the date is checked again on the server when the order is placed.

= Checkout and orders =

* Works with both the Checkout block and the classic (shortcode) checkout. In the Checkout block the field is placed before the order notes automatically; you can also move it in the editor.
* Optional delivery time slots, editable to match your carrier (the five Yamato Transport slots are set up by default).
* The fields are hidden for orders that do not need shipping and when the customer chooses local pickup.
* Optional "required" setting for the date and for the time slot.
* Choose how customers see the date from nine formats, such as 1月1日（金） (the default), 2027年1月1日（金） or 2027/01/01. Shop screens and emails to the shop always show the full date with the year and weekday.
* The preferred delivery date and time appear on the order confirmation page, in My account, in order emails and in a column of the orders list. Shop managers can change them on the order screen; every change is recorded as an order note.
* Compatible with High-Performance Order Storage (HPOS).

The plugin does not connect to any external service.

== Installation ==

1. Install and activate WooCommerce (9.9 or later).
2. Upload the plugin folder to `/wp-content/plugins/` or install it from the Plugins screen, then activate it.
3. Open WooCommerce → Shipping Holidays (お届け希望日時設定) to set up your calendar, cut-off time and transit days.
4. Check Settings → General → Timezone. The cut-off time and delivery dates are calculated in the site time zone, so set it to the time zone you ship from (Tokyo for stores in Japan).

== Frequently Asked Questions ==

= Can I use it together with Japanized for WooCommerce? =

Yes. Turn off the delivery date and/or time settings in Japanized for WooCommerce for the parts this plugin handles; otherwise checkout shows two fields for the same thing. The settings page shows a warning when both are on. You can, for example, keep Japanized's other features and let this plugin handle delivery dates and times.

= Where are the delivery date and time stored? =

On the order, in the meta keys `_jpds_delivery_date` (Y-m-d), `_jpds_delivery_time` (time slot id) and `_jpds_delivery_time_label` (the time slot label as the customer saw it). Tools that export orders (for example to a carrier's shipping-label service) can read these keys. Orders created with Japanized for WooCommerce keep their own meta keys.

= Where do I get the national holiday CSV? =

The Cabinet Office publishes the official list at https://www8.cao.go.jp/chosei/shukujitsu/gaiyou.html (syukujitsu.csv). Download it and import it on the settings page, then turn on the "National holidays" switch if you do not ship on holidays. It is usually updated with the following year's holidays every February. The plugin never downloads anything by itself.

= The delivery date field does not show in the classic checkout. =

The field is printed on the `woocommerce_before_order_notes` hook. Some themes replace the checkout template and remove this hook; ask your theme author to keep it. The field is also hidden when the cart needs no shipping or local pickup is selected.

= Why are the dates one day off? =

The cut-off time and the dates use the site time zone. Set Settings → General → Timezone to the time zone you ship from (Tokyo for stores in Japan). When your store address is in Japan and the time zone is not Japan time, the settings page shows a warning.

= Can I use it outside Japan? =

Yes. Everything is calculated in the site time zone, so a 14:00 cut-off means 14:00 wherever your store is. Import your own country's holidays from a CSV file (one date per line, Y/n/j or Y-m-d, with an optional name), and change the date format and time slot labels to suit your store.

= What happens to my data when I delete the plugin? =

Deleting the plugin from the Plugins screen removes its calendar, holidays and settings. Delivery dates and times saved on orders are always kept. Deactivating the plugin removes nothing.

== Screenshots ==

1. Shipping holiday calendar with weekly closed weekdays, individual holidays, national holidays and a cancelled holiday.
2. Delivery date, time slot and CSV import settings.
3. Preferred delivery date and time fields in the Checkout block.
4. Delivery Schedule box on the order screen.

== Changelog ==

= 1.0.0 =
* Initial release: shipping holiday calendar, weekly closed weekdays, national holidays with CSV import, delivery date and time slot selection for the Checkout block and the classic checkout, order screen editing, order list column, confirmation page and email display, Japanese translation.
