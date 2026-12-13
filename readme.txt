=== WINZ Loyalty for WooCommerce ===
Contributors: winzloyalty
Tags: loyalty, points, rewards, coupons, stamps
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 8.9
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Points, stamps and coupons from WINZ for your online store: one card for your shop and your website.

== Description ==

WINZ is a loyalty program for shops in Iraq. With this plugin your online orders earn on the same WINZ card your customers use at your counter.

* **Connect once.** Paste your store key from the WINZ dashboard.
* **Points when the order arrives.** Orders reach WINZ as pending; points and stamps are added when you mark the order Completed (or when it is paid, if you prefer). Cancelled orders earn nothing; refunds take the points off.
* **Only with the customer's OK.** At checkout customers see "Collect WINZ points with this order". Nobody is sent to WINZ without ticking it (or using a WINZ coupon).
* **WINZ coupons at checkout.** Customers type the code in the normal coupon box, or tap "Use on this order" on their card.
* **The "My card" button** on every page shows the customer's points, stamps and coupons.

Works with the classic checkout and the checkout block. Ready for translation.

The plugin is free. The WINZ subscription is paid to WINZ.

== External services ==

This plugin connects to WINZ (https://winzloyalty.com), the loyalty service the store subscribes to.

* api.winzloyalty.com: when a customer ticks "Collect WINZ points" or uses a WINZ coupon, the order (billing phone number, products, prices, status) is sent, and coupon codes typed at checkout are checked. Changes to that order's status (completed, cancelled, refunded) are sent too.
* go.winzloyalty.com: the "My card" button loads widget.js and shows the customer's card in a panel.

Terms: https://winzloyalty.com/terms · Privacy: https://winzloyalty.com/privacy

== Installation ==

1. Install and activate the plugin (WooCommerce must be active).
2. In your WINZ dashboard open **Shop → Store connection** and press **Make the store key** (your shop type must be "Online store" or "Counter + online store"). Copy the key.
3. In WordPress go to **WINZ**, paste the key and press **Save and test the connection**.

== Frequently Asked Questions ==

= When does a customer get points? =
When the order is Completed (default: right for cash on delivery), or when it is Processing if you choose "When it is paid".

= What if an order is cancelled? =
No points, and a WINZ coupon used for it goes back to the customer.

= How is a WINZ coupon kept from being used twice? =
WINZ holds the coupon for the order while it is being placed. If WINZ says the coupon cannot be used (already used, expired, another customer's), or cannot be reached, the order is not placed and the customer sees why. A hold for an order that is never placed or paid lapses after 15 minutes.

= Is delivery included in points? =
No. Products only.

== Screenshots ==

1. The WINZ settings page: paste your store key, choose when customers get their points, and what customers see.
2. Checkout: customers tick "Collect WINZ points with this order". The "My card" button shows their points, stamps and coupons.
3. In the WINZ dashboard, one button makes your store key; then you see your store connected, with this week's orders.

== Changelog ==

= 1.0.0 =
* First version: orders, coupons, the "My card" button, the consent box.
