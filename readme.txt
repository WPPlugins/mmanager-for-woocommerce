=== m'Manager for WooCommerce ===
Contributors: mmanager
Tags: e-invoicing, invoice, factur-x, e-reporting, vat
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

French e-invoicing compliance for WooCommerce: business invoices through e-invoicing, consumer sales through e-reporting, Factur-X for all.

== Description ==

**Your store compliant with the French e-invoicing reform, from the paid order to the tax authority.**

m'Manager is a French invoicing service built for the e-invoicing reform, available by subscription at [mmanager.fr](https://mmanager.fr/). This plugin connects a WooCommerce store to it: the store sends its orders, refunds and payments, and m'Manager issues the invoices, credit notes and Factur-X, files business invoices through e-invoicing and reports consumer sales through e-reporting. Each order then shows its document's number, its e-invoicing status and its PDF.

= Businesses through e-invoicing, consumers through e-reporting =

* Business buyers recognised by their SIRET, SIREN or French VAT number, each checked (Luhn key, VAT key), in mainland France and the overseas departments. A business billed outside France is recognised by its SIRET, or by its company name with a VAT number.
* Optional SIREN or SIRET field at checkout, in the classic and the block checkout.
* Business invoices filed through e-invoicing, in Factur-X, after a directory check.
* Consumer sales reported to the tax authority through e-reporting.
* A consumer elsewhere in the EU charged the VAT of their country (OSS) gets an invoice that states it.

= Invoices, credit notes and payments =

* Invoice issued as soon as the order is paid or completed, with a single number assigned by m'Manager.
* A credit note for every refund, partial or full, item by item, at exactly the amount given back.
* Payments recorded when they really arrive: confirmed by the payment gateway, or by the shop manager, who ticks "Payment received" or moves the order to Processing by hand. Bank transfer, cheque and card are recorded as such.
* Factur-X for everyone: on the order for the shop manager, on the customer's order page through a signed link that expires, and by email as soon as it is issued.

= Pending documents under control =

* Documents go out through a queue run by Action Scheduler: a sale never waits for m'Manager.
* If m'Manager is unavailable, automatic retries until it is back, with an email to the shop manager after an hour and another once everything has left.
* Each document carries a unique reference, so a retry returns the invoice already issued.
* Alerts on the order when it is cancelled, edited or its buyer changes after its invoice, and when WooCommerce's line-by-line tax rounding leaves a one-cent difference.
* A warning when another plugin numbers invoices, so that each sale keeps one invoice number.
* Sending stops on a copy of the site (staging, clone) until an administrator confirms its address, so a copy never invoices under the store's name.

Compatible with High-Performance Order Storage (HPOS) and the block checkout.

= Requirements =

* An m'Manager subscription and an integration key with the scopes `invoices:write`, `payments:write` and `invoices:read`.
* WooCommerce 9.4 or later, with taxes enabled and set: every invoice line needs its VAT rate.
* Orders in euros.

== External services ==

This plugin connects to **m'Manager**, the invoicing service of the store's company, at the address entered in its settings (for example `https://facture.mmanager.fr`). The service is required: issuing the invoices through it is the plugin's purpose. Nothing is sent before an address and an integration key are entered.

What is sent, and when:

* **When an order is first paid or completed:** the order number, its lines (name, SKU, quantity, price excluding VAT, VAT rate), shipping and fees, and the buyer's billing name, company, address, email and, if given, SIREN or SIRET and VAT number.
* **When a refund is made on an invoiced order:** the refunded lines or amount and the reason entered for the refund, with the same buyer details.
* **When a payment is confirmed** (by the gateway or the shop manager): the amount still due after refunds, its date, means (bank transfer, cheque, card) when known, and transaction reference.
* **When a shop manager or a customer opens a document, or the order screen shows its status:** the document's identifier, to read its PDF or its e-invoicing status.
* **Once an invoice or credit note is issued, if the customer email is enabled:** the document's identifier, to read the PDF attached to that email.
* **When an administrator tests the connection, before a document is sent again, and every few minutes while documents wait during an outage:** a lookup by document reference, to check that m'Manager answers and that the document was not already issued.

Every request carries the store's integration key and goes from the store's server to m'Manager. No data is sent to any other service, and visitors' browsers never contact m'Manager.

m'Manager is operated in France by on'Eric Computing (Eric Claver AKAFFOU, sole proprietorship).

* Service: [mmanager.fr](https://mmanager.fr/)
* Terms of service: [mmanager.fr/cgv.html](https://mmanager.fr/cgv.html)
* Privacy policy: [mmanager.fr/confidentialite.html](https://mmanager.fr/confidentialite.html)

== Installation ==

1. In m'Manager: Settings → Account → Integrations, create a key with the three scopes `invoices:write`, `payments:write` and `invoices:read`.
2. Install and activate the plugin. WooCommerce must be active.
3. WooCommerce → m'Manager: enter the address of m'Manager and the key, then "Save and test the connection".
4. Turn off any other invoice numbering (the plugin screen warns about the active plugins it knows).
5. Check that WooCommerce taxes are enabled and set.

The SIREN field appears at checkout as soon as the plugin is active. Orders paid before the connection is set up wait in the queue and leave once it is.

The key can also be defined in `wp-config.php`, outside the database. The address is then defined there too, so that the key can only go where the site owner decided:

`define( 'MMANAGER_WC_API_KEY', 'mmi_…' );`
`define( 'MMANAGER_WC_URL', 'https://facture.mmanager.fr' );`

Only administrators can change the connection settings. Shop managers see the documents and can send them again.

== Frequently Asked Questions ==

= Which orders are invoiced? =

Those first paid or completed after the plugin is activated: an order paid online is invoiced when it moves to Processing, a download or an order completed directly when it moves to Completed. Orders that were never paid (cancelled, failed, on hold, refunded) are not invoiced. Orders paid before the plugin was installed are not sent, even when they are completed afterwards.

= Why was a payment not recorded? =

Because nobody confirmed that the money arrived. WooCommerce counts an order as paid as soon as it is completed, even when the bank transfer is still awaited. m'Manager keeps payments in a register declared to the tax authority, so the plugin only sends a payment confirmed by the gateway or by the shop manager. Tick "Payment received" on the order once the money is there, or move it to Processing by hand. Cash on delivery is recorded when the order is completed.

= What happens when m'Manager cannot be reached? =

The document waits in the queue and is retried after 1, 2, 4… minutes, then every six hours, for as long as the outage lasts. The plugin checks every few minutes whether m'Manager answers again and sends everything as soon as it does, each document once. The shop manager is emailed after an hour of waiting, then once everything has left (both emails under WooCommerce → Settings → Emails). Only a refusal puts a document in error, with the reason and a Retry button: invalid data or a missing VAT rate, a key refused, or an address that is not m'Manager's.

= Can an invoice be changed after it is issued? =

An issued invoice is final. If an order is edited after its invoice, the order screen shows the difference; a refund corrects it with a credit note.

= Several stores invoice in the same m'Manager company. =

Each store draws its own identifier when the plugin is installed, and it is part of every document reference, so their documents never mix. It can be changed in the plugin screen until the first document is recorded.

= I copied my site to a staging server. =

The copy keeps the key and the store identifier, and would invoice orders under the store's name. The plugin notices that the site address changed and stops sending there. On the copy, give it its own key and store identifier, or none. If the store itself moved, confirm the new address in the plugin screen and sending resumes.

= Does uninstalling delete my invoices? =

Invoices live in m'Manager and stay there. Uninstalling removes the plugin's settings, its queue and the SIREN prefill kept on customer accounts. The SIREN stored on each order and the payment details recorded on it stay, as part of the order's billing record.

== Screenshots ==

1. The settings screen: m'Manager address, integration key, store identifier and connection test.
2. An order with its invoice: number, e-invoicing status and Factur-X download.
3. The optional SIREN or SIRET field in the block checkout.
4. The customer's order page with the Factur-X invoice.
5. Pending documents listed with their reason, and the Retry button.

== Changelog ==

= 1.0.0 =
* First release.
* Invoices, credit notes and payments through the m'Manager integration API, e-invoicing for businesses and e-reporting for consumers.
* SIREN or SIRET field in the classic and the block checkout, with checked identifiers.
* Factur-X on the order, on the customer's order page and by email.
* Unlimited retries through an m'Manager outage, with two emails to the shop manager.
* OSS country for EU consumers, alerts on orders changed after their invoice and on one-cent rounding differences, warning about other invoice numbering plugins.

== Upgrade Notice ==

= 1.0.0 =
First release.
