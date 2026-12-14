=== SMSPlus for WooCommerce ===
Contributors: smsplus, errorwebagency
Tags: woocommerce, sms, parcel reminders, courier tracking, bulgaria
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Requires Plugins: woocommerce
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WooCommerce order updates and parcel pickup reminders by SMS. Preview messages in test mode and track delivery from one dashboard.

== Description ==

The original plugin was developed by [SMSPlus](https://smsplus.bg/). The current version is developed and maintained by [Error Web Agency](https://error.bg/) in collaboration with SMSPlus, which operates the SMS service used by the plugin.

* Send SMS when an order enters a selected WooCommerce status, including supported custom statuses. A separate new-order rule is available.
* Remind customers about parcels awaiting pickup at an office or locker. Use a connected courier, a designated WooCommerce status, or both. Optional repeat reminders and sending hours use the store's time zone.
* Connect Speedy, Econt, BOX NOW and Pigeon Express. Use the Order Inspector to see which shipment data WooCommerce and the connected courier supply.
* Customize messages and preview their SMS segment counts. Bulgarian templates use Latin letters by default. Cyrillic is available in Settings.
* Review simulations, live submissions, delivery status and recorded skips in SMS history.

The plugin includes a Setup Wizard, English and Bulgarian admin text, and support for WooCommerce High-Performance Order Storage (HPOS).

== Installation ==

1. Install the plugin in WordPress and activate WooCommerce. Minimum versions are WordPress 6.4, PHP 8.1 and WooCommerce 8.0.
2. Open **WooCommerce > Settings > SMSPlus for WooCommerce** and start the Setup Wizard.
3. Review the external service terms below. Enter your SMSPlus keys in **Integrations** and select **Test API connection**.
4. Configure the relevant notifications and at least one pickup source if you want reminders. Review templates and test history before enabling live sending.

== Upgrading from 1.0.1 ==

Update the existing plugin in place. The first upgrade imports compatible notification settings, nonempty templates and the configured phone field if new-format settings do not exist. The original options remain in the database. The legacy `{status}` placeholder becomes `{order_status}`. The `{items}` placeholder remains available.

The upgrade starts in test mode. Enter the keys again in Integrations, review the imported rules, and configure pickup reminders separately. A key saved for a different site URL requires re-entry. Older status events are not replayed when live sending is enabled.

== Frequently Asked Questions ==

= Where do I get my API keys? =

Get them from your [SMSPlus account](https://smsplus.bg/) or contact SMSPlus about API access. Integrations has separate fields for the live key and the `sk_test_` key. The connection check verifies the selected key and reports credits without sending an SMS.

= Does activating the plugin send SMS to customers? =

Fresh installations start in test mode with automated order notifications and pickup sources off. A saved test key makes SMSPlus simulate submissions. Without a test key, eligible automatic messages can still appear as local previews. Live sending requires a verified live key and an explicit switch out of test mode.

= Which WooCommerce order statuses support SMS? =

In Notifications, you can enable an SMS for any standard or custom order status registered with WooCommerce, including custom statuses added by other plugins. A notification is triggered when an order enters an enabled status and has a valid phone number. Checkout drafts and trashed orders are excluded. The optional **New order** event is configured separately.

= How does the plugin identify parcels awaiting pickup? =

Enable a connected courier or select the WooCommerce status your store uses for parcels awaiting pickup. When both are enabled, known courier results take priority. The store status can act as a fallback when the courier has no data. If a courier lookup fails, the plugin defers the reminder.

= Do I need a specific courier plugin? =

The plugin can read shipment identifiers already present in WooCommerce order fields, shipping item metadata or order notes. Direct courier checks require access from the selected courier. The plugin does not create shipments or change WooCommerce order statuses.

= Can I edit a template or use Cyrillic? =

Yes. Edit a message in Notifications or Reminders. The editor offers placeholders for that rule. To use Cyrillic in Bulgarian messages, turn off **Write in Latin letters** in Settings.

= What happens if an order has no valid phone number? =

The plugin skips the SMS. Check the phone field configured in Settings and review any recorded skip reason in **Overview > SMS history**.

= Where do I check whether a message arrived? =

Open **Overview > SMS history**. An accepted live submission, confirmed delivery and test simulation have separate statuses. The same screen shows recorded reasons why messages were skipped.

= Which customer data leave the store? =

SMSPlus receives the phone number and rendered message text for API submissions, including simulations. The text may contain customer, order or parcel details from your template. A configured courier receives the identifiers needed for its lookup. See the service disclosures and privacy notice below.

== External services ==

The plugin saves settings and credentials in WordPress. It contacts SMSPlus when you use a configured key and contacts courier APIs when you enable and configure the corresponding integration. Test mode can still use the SMSPlus test API, query enabled couriers, and poll delivery status of previously sent messages.

= SMSPlus =

The SMS service is provided by the operator named in the SMSPlus terms. Requests to `https://api.smsplus.bg` use the selected key in `X-API-Key`. A message submission (`POST /api/sms`) sends the normalized recipient number and rendered text. A delivery check (`GET /api/sms/{id}/status`) sends the gateway message ID. A connection or credit check (`GET /api/credits`) sends the key without customer or order fields.

[API documentation](https://api.smsplus.bg/api-docs) · [Terms of Service](https://smsplus.bg/bg/terms/) · [Privacy Policy](https://smsplus.bg/bg/privacy-policy/) · [GDPR Policy](https://smsplus.bg/bg/gdpr/) · [English terms](https://smsplus.bg/en/terms/) · [English GDPR policy](https://smsplus.bg/en/gdpr/)

= Speedy =

Read-only order lookup, tracking and office hours via `https://api.speedy.bg/v1`. During reminder evaluation or Order Inspector, the plugin sends Speedy credentials, an optional client system ID, and the relevant order reference, parcel ID or office ID.

[API documentation](https://www.speedy.bg/web-api.html) · [Terms](https://www.speedy.bg/en/terms-and-conditions) · [Privacy](https://www.speedy.bg/en/gdpr)

= Econt =

Read-only shipment status and Bulgarian office schedules via `https://ee.econt.com/services` or `https://demo.econt.com/ee/services`. During reminder evaluation or Order Inspector, the plugin sends Basic Auth credentials and the shipment number for tracking, or the country code for the office list.

[API documentation](https://ee.econt.com/services/) · [Terms](https://www.econt.com/econt-express/common-terms) · [Privacy (PDF)](https://static-content.econt.com/cms/pages/documents/privacy_policy/Politika_za_lichnite_danni_en.pdf)

= BOX NOW =

OAuth and read-only parcel status via `https://api-production.boxnow.bg` or `https://api-stage.boxnow.bg`. The plugin sends OAuth client credentials for authentication and a bearer token, optional partner ID, and order reference or parcel ID for tracking during reminder evaluation or Order Inspector.

[API documentation](https://www.boxnow.bg/partner-api) · [Terms](https://www.boxnow.bg/en/terms-of-use-for-shipping-services) · [Privacy](https://www.boxnow.bg/en/personal-data-processing-notice-en)

= Pigeon Express =

Read-only shipment tracking and office schedules via the configured HTTPS API base URL. Defaults are `https://api.pigeonexpress.com/v1` and `https://api-demo.pigeonexpress.com/v1`. During reminder evaluation or Order Inspector, requests send an API key and secret, plus a shipment reference for tracking or pagination values for the office list.

[API documentation](https://api-docs.pigeonexpress.com/) · [Terms](https://pigeonexpress.com/terms) · [Privacy](https://pigeonexpress.com/privacy)

== Privacy Notice ==

SMS history in the site's database can include an order ID, waybill, masked phone number, gateway reference, rendered text and delivery status. Scheduled cleanup removes history records older than 90 days. Separate dispatch records prevent duplicate messages. That interval applies to local SMS history. Consult each service provider for its own retention terms.

Store operators can find suggested privacy language under **Settings > Privacy**. Adapt it to the services and message fields you use. Direct customer data requests through your store's privacy contact. Review each provider agreement for the services you enable, including any data processing terms that apply to your store.

== Screenshots ==

1. Overview with example SMS activity and delivery statistics.
2. Notifications for standard and custom WooCommerce statuses.
3. Parcel pickup sources, timing, and message templates.
4. SMSPlus API and courier integrations.
5. Setup Wizard for configuring the plugin.


== Changelog ==

= 1.1.1 =

* The Overview shows the remaining SMS credits.
* The API connection check uses only the live key.

= 1.1.0 =

* SMS for standard and custom order statuses.
* Pickup reminders, courier integrations, test mode and delivery history.
* New setup and privacy guidance. Upgrades from 1.0.1 start in test mode.


See CHANGELOG.md in the plugin package for earlier releases.
