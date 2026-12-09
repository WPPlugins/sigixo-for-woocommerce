=== Sigixo for WooCommerce ===
Contributors: alainhb2000
Tags: woocommerce, pdf, invoice, packing slip, shipping label
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Generates the receipt, packing slip or label of each order with Sigixo, shows it on the order and attaches it to the customer emails.

== Description ==

Each order is sent once to the Sigixo API, when it is paid or when it is created, in the common order format. The templates and rules of your account generate the document.

* On the order screen, a box shows the status of the document and a "Download document" button. If sending failed or the document is no longer available, it shows the reason and a "Generate now" button.
* Below it, the box lists the on-demand documents of your account, for example a packing slip, each with a "Generate" button: the document is generated for that order on the spot and downloaded, without being stored on the order or delivered to destinations.
* The document is attached to the customer emails you choose: "Processing order", "Completed order" or "Order details".
* If the rule has destinations, the document is delivered through them and is no longer available from the store once the deliveries finish; the email attachment is not guaranteed. With a rule without destinations, the service keeps the file for 24 hours; after that, "Generate now" generates it again.
* Each sending leaves a note on the order. If something fails, the note carries the error code and never order data.
* Compatible with High-Performance Order Storage (HPOS).
* Ready for translation through translate.wordpress.org.

= External service =

The plugin sends the data of each order (customer, addresses, lines and totals) and of the store (name, email and address from the WordPress and WooCommerce settings) to the Sigixo API to generate the document, and downloads the generated file; it sends the same data when you generate an on-demand document from the order. It does not connect to the service until you enter the API URL and the token in the settings. The service does not store the content of orders or documents: they live in memory and in temporary storage that is deleted automatically.

* Terms of use: https://sigixo.com/legal/terms
* Privacy policy: https://sigixo.com/legal/privacy
* Data processing agreement: https://sigixo.com/legal/dpa

== Installation ==

1. Upload the `sigixo-for-woocommerce` folder to `wp-content/plugins` and activate it.
2. In the Sigixo portal, create an API token with the permissions to send documents and view jobs, and a rule with the order template (for example the “Order receipt” model from the gallery), a single output and that token as its origin, without destinations if you want the document in the store and in the emails. That rule decides the document that comes back to the store.
3. Optionally, for documents you generate from the order only when you need them (for example a packing slip), create in the portal more rules with that token as their origin and "On demand" as their use. They appear in the order box, by name, a few minutes after you create them, or right away after saving the plugin settings.
4. In WooCommerce › Settings › Integration › Sigixo, enter the API URL and the token, choose when to generate the document and which emails to attach it to, and save. The plugin tests the connection when saving.

== Frequently Asked Questions ==

= Do I need a Sigixo account? =

Yes. The Sigixo service generates the document with the templates and rules of your account; the plugin needs the API URL and an API token of that account.

= Which order data leaves the store? =

The data the document needs: customer, addresses, lines and totals, plus the store name, email and address. The service does not store it: it lives in memory and in temporary storage that is deleted automatically. Order notes and error messages carry the error code, never order data.

= What happens if sending fails or the document is gone? =

The order box shows the reason and a "Generate now" button, which sends the order again. Each order is generated only once, even if the button is clicked twice or the order is open in two tabs.

= Is it available in other languages? =

The plugin is in English and ready for translation; translations are delivered through translate.wordpress.org.

== Screenshots ==

1. The Sigixo box on the order: document status and "Download document" button.
2. The settings in WooCommerce › Settings › Integration › Sigixo.
3. The "Processing order" email to the customer, with the document attached.
4. The receipt attached to the order, generated with a template of your account.

== Changelog ==

= 0.1.0 =
* First version: sending through the API, status and download on the order, on-demand documents from the order, attachment in the customer emails.
