# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.1] - 2026-12-14

### Added
- The Overview shows the remaining SMS credits of the live account at the top. In test mode it explains that credits and delivery data are real only with the live API key.

### Fixed
- The API connection check uses only the live key. A test key has no credit balance, so SMSPlus answered HTTP 401; the test key is verified with a simulated Test SMS instead.

## [1.1.0] - 2026-12-12

### Added
- Order notifications for standard and custom WooCommerce statuses and an optional new-order event.
- Parcel pickup reminders using courier tracking or a store status, with optional repeat reminders.
- A guided setup, delivery and simulation history, and suggested WordPress privacy policy text.

### Changed
- Separate SMSPlus live and test credentials and require explicit activation of live sending.
- Import compatible notification settings from 1.0.1 and start the upgrade in test mode.
- Credit the original and current developers and document the data shared with SMSPlus and enabled couriers.


## [1.1.0-rc.8] - 2026-12-12

### Added
- Suggested store privacy policy text through the WordPress Privacy Policy Guide.

### Changed
- Credit SMSPlus for the original plugin and Error Web Agency for current development and maintenance.
- Summarize the public changelog and document the data shared with SMSPlus and enabled couriers.

## [1.1.0-rc.7] - 2026-12-12

### Fixed
- Align the compact SMS history actions with the section title using the shared header inset.

## [1.1.0-rc.6] - 2026-12-12

### Changed
- Center control labels in the V5 admin buttons and align the SMS history actions with the filters.
- Use Bulgarian SMS templates in Latin script by default, with Cyrillic available in Settings. Preserve custom template text when switching scripts.

## [1.1.0-rc.5] - 2026-12-12

### Changed
- Follow the approved V5 composition across the admin and Setup Wizard, including side-by-side API and test SMS cards, paired settings, a four-KPI overview, and template and courier dialogs.
- Establish the approved V5 HTML and shared styles as the standard for subsequent admin work.

## [1.1.0-rc.4] - 2026-12-12

### Added
- Five-step Setup Wizard for new installations, with an option to skip and reopen it later.

### Changed
- V5 administration layout with a light sidebar, independent courier configuration dialogs and an Overview driven by history records for the selected period.
- Both pickup sources start disabled on new installations. Existing source selection and settings are preserved.
- An administrator must verify live API access before switching off test mode.

## [1.1.0-rc.3] - 2026-12-11

### Fixed
- Restore the exact original SMSPlus for WooCommerce display name.

## [1.1.0-rc.2] - 2026-12-11

### Fixed
- Ignore legacy SMSPlus keys and credentials copied from another site.
- Accept valid credit balances returned as numeric strings and show specific gateway connection errors.

## [1.1.0-rc.1] - 2026-12-11

### Added
- Import settings from SMSPlus for WooCommerce 1.0.1 on an in-place upgrade, with test mode enabled.
- Preserve the notification recipient field and support the legacy order-items placeholder.

### Changed
- Restore the original smsplus-for-woocommerce plugin folder, entry point and translation domain.

## [0.1.0-rc.21] - 2026-12-11

### Changed
- Rename the plugin to SMSPlus for WooCommerce and align the plugin folder, entry point and text domain with sms-plus-for-woocommerce.

## [0.1.0-rc.20] - 2026-12-11

### Changed
- Add official terms of use and privacy policy links for SMSPlus, Speedy, Econt, BOX NOW and Pigeon Express.

## [0.1.0-rc.19] - 2026-12-11

### Fixed
- Use the WordPress translation registry and complete the bundled Bulgarian catalog.
- Document the safety of prepared SQL with variable-length filter clauses.
- Update the tested WordPress series to 7.2.

## [0.1.0-rc.18] - 2026-12-11

### Added
- SMSPlus connection and credit balance check in Connections.
- Dashboard action to clear test history without deleting live logs or dispatch claims.

### Changed
- Submit gateway simulations using a separate SMSPlus test key.
- Clarify the roles of Error Web Agency and SMSPlus, and link directly to Connections from the Plugins screen.

## [0.1.0-rc.17] - 2026-12-07

### Added
- Setup steps bar above the section tabs: SMSPlus connection, couriers, pickup reminder, status notifications (optional), test period and going live, each with its state and a link; it collapses when every step is done.
- Pickup section summary "What will happen", written from the saved settings.

### Changed
- The pickup section is five numbered cards (how a waiting parcel is detected, when to send, message text, repeat reminders, switch on) with consistent padding. Repeat reminders are collapsible rows, the working days and closed dates show only while skipping non-working days is on, and the main switch moved to the last step. Field names and saving are unchanged.

## [0.1.0-rc.16] - 2026-12-07

### Fixed
- Dashboard: the action buttons beside the period links wrap and no longer overflow the card on narrower screens.

### Changed
- Order check: the metadata key lists are removed, and a waybill without a courier in the order data reads "courier not stated in the order" instead of "unknown courier".

## [0.1.0-rc.15] - 2026-12-07

### Added
- Skip non-working days for Pickup Reminders (owner decision 2026-12-07), off by default. For a parcel in an office only pickup days count toward the threshold and the repeat intervals, and no pickup reminder is sent or recorded on a closed day. A locker counts every day. Bulgarian public holidays (Orthodox Easter and Labour Code art. 154(2) transfers included) and owner-defined closed dates always close an office; otherwise the courier's office schedule decides (Speedy `location/office`, Econt `getOffices`, Pigeon `offices`, cached 24 hours, failures 1 hour), and the local working weekdays (default Monday to Friday) are the fallback. `{days_waiting}` keeps calendar days. Order Status Notifications are unchanged.
- Couriers report the pickup point type (office or locker) and id where their tracking data allows it; BOX NOW is always a locker.
- The order check shows the pickup point, the source of the working hours and whether today is a pickup day.

### Known limitations
- The Speedy office id is read from tracking operation 134 (`geoPUDOId` or `officeURL`); this mapping is not yet verified on live data. Without it Speedy parcels use the local working days and holidays.

## [0.1.0-rc.14] - 2026-12-07

### Added
- Repeat Pickup Reminders (owner decision 2026-12-07): up to two steps after the first reminder, off by default, each with its own text and days. A step follows only a previous reminder that reached the customer (`pending`, `sent` or `delivered` with a message ID; in Dry-Run a test row), counts its days from that SMS, stops when the parcel no longer qualifies, and is claimed once per parcel and step (`repeat:2`, `repeat:3`).
- Dashboard: period (today, 7, 30, 90 days), totals, a server-rendered SVG chart by day, messages by type, reasons for messages that were not sent, plain-language status pills and a status guide. The period also limits the history.

### Changed
- Live history rows keep the message text, length, encoding and SMS count, like Dry-Run rows.
- In Dry-Run an existing test row of a step is kept instead of being rewritten on every check, so repeat timing can be tested.
- History status filters: delivered, sent awaiting confirmation, failed, not confirmed, not sent and test.

## [0.1.0-rc.13] - 2026-12-04

### Fixed
- History filter and pagination on a live store: WooCommerce matches `wc-settings-prevent-change-event` on an ancestor of the changed field, so the class now sits on the filter, search, test SMS and order inspector containers; Apply, Enter and page links also clear WooCommerce's leave-page warning before opening the read-only results, which otherwise silently cancelled the navigation.

## [0.1.0-rc.12] - 2026-12-04

### Added
- A display-only `waybill` column in the history table (schema 8). Order Status Notifications record the order's single waybill there, so the history shows it; dispatch identity (`tracking_number` empty for notifications) is unchanged.

### Fixed
- History filter: Apply and Enter build the filter URL in JavaScript and never submit the WooCommerce settings form.
- Search, filter, test SMS and order inspector fields carry `wc-settings-prevent-change-event`, so WooCommerce no longer marks the page as changed and asks to leave it; opening panels and menus never marks it either.
- The Pickup Reminder example filled placeholders with nothing because the preview data was only sent for the removed `messages` section.
- The notifications badge and the Edit, Close and Configure buttons use the translated strings.
- The notifications note no longer claims that all notifications are off.
- An expanded courier card no longer stretches its neighbour.

## [0.1.0-rc.11] - 2026-12-04

### Added
- History filters on the Dashboard: search by order number (also `#123`), status, and message kind (Pickup Reminder, any or one Order Status Notification), with a record count and first/previous/next/last pagination that keeps the filters.
- Notification list tools: search by status name, All/On/Off filter with counts, switch all on or off, and groups for standard and custom statuses.
- One accessible "Insert field" menu per message, offering only the placeholders valid for that message.
- A save bar with an unsaved-changes indicator and a warning before leaving a section with unsaved changes.

### Changed
- Settings are split into five sections: `pickup` (default; the old `messages` link opens it), `notifications`, `connections`, `dashboard` and `advanced`. Each section saves only its own fields.
- Notifications show as compact rows with a one-line preview and SMS count; the editor opens inline for one status at a time. A switched-off notification keeps its text.
- The Pickup Reminder card uses two columns (settings and message). Couriers show as cards with a switch and a Configure area.
- Plain cards: no coloured accent borders and no shadows except keyboard focus rings.

### Removed
- The "How to start" card and the per-message rows of placeholder buttons.

## [0.1.0-rc.10] - 2026-12-04

### Added
- Bulgarian store-owner guide `docs/USER-GUIDE.bg.md`, shipped in the plugin package.

### Changed
- Every on/off setting is an accessible switch (`role="switch"`, native checkbox, CSS only, no external library): test mode, Pickup Reminder and its sources, each Order Status Notification, courier connection, Latin letters, and the excluded statuses, which replace the multi-select; always-excluded statuses show as locked switches and are not posted.
- Higher-contrast test-mode and live-sending banners (WCAG AA for the switch on the amber banner), pill status badges, WordPress button classes for all actions with a danger style for clearing records, and visible keyboard focus.

### Fixed
- Bulgarian translations: the Speedy sandbox notice names the "Работна" option, and test-mode messages no longer say "Dry-Run".

## [0.1.0-rc.9] - 2026-12-04

### Added
- Shadow mode: Dry-Run history rows store the rendered message text, its length, encoding (GSM-7 or UCS-2) and SMS segment count. The text stays in the store database and follows the 90-day log retention.
- A Shadow report on the Dashboard: Dry-Run messages from the last 7 days by day and message kind, with the number of SMS segments.
- Dry-Run records skipped Pickup Reminders with the reason `courier_unknown` (a connected courier returned no state) or `no_phone`.
- The setting `live_since`, stamped when Dry-Run is switched off.

### Changed
- After Dry-Run is switched off, Order Status Notifications follow only status changes after `live_since`, so changes from the test period are never sent late.
- The phone check for Pickup Reminders runs after the courier check, so that a qualifying order without a phone is reported.
- Database schema version 7: four nullable message columns in the history table.

## [0.1.0-rc.8] - 2026-12-04

### Added
- Order Status Notifications: one SMS when an order enters an owner-chosen store status, including custom statuses, or when a new order is placed. Each has its own message and is off by default. Only store statuses count, never the courier.
- The `{order_status}` placeholder.
- The Pickup Reminder can use an owner-chosen store status for orders the courier has no data for, such as orders without a waybill or with a courier the plugin does not check (for example A1 Post). The setting `pickup_use_store_status` is off by default.
- A warning when the official SMSPlus for WooCommerce plugin is also active.

### Changed
- The settings page has three sections: Messages, Connections and Dashboard. Test mode is a large switch at the top. Advanced settings are collapsed.
- The courier check for Pickup Reminders can be switched off with `pickup_use_courier` (on by default). With both sources on, the courier wins; a courier disagreement sends nothing and an unavailable courier defers the order.
- The dashboard history shows the message type and the reason instead of the shipment state.
- Database schema version 6: the status events table records whether a row is a real status change.

### Removed
- Per-courier SMS rules by shipment state. Existing dispatch reservations are kept, so no SMS is repeated.

## [0.1.0-rc.7] - 2026-12-04

### Added
- A read-only Status mismatches report on the dashboard lists orders whose pickup status disagrees with the courier, or that have no waybill. The plugin never changes these orders.
- The plugin table `{prefix}ewa_smsplus_status_events` records when an order enters a status. It is dropped on uninstall.

### Changed
- With a connected courier, a Pickup Reminder requires a courier-verified awaiting-pickup state. A missing waybill, an ambiguous order or an unavailable courier API sends nothing.
- The setting `store_pickup_status` replaces `aging_anchor` and `wc_anchor_status`. It is empty by default and applies only to stores without courier access. Upgraded sites start with it empty, so a store without courier access sends no Pickup Reminders until the owner chooses a status.
- Status change times are no longer written to order metadata. Existing `_ewa_smsplus_status_changed_at` values are left untouched and are not read.
- Database schema version 5.

### Removed
- The order creation date and the shipped-status age no longer start the waiting time.

## [0.1.0-rc.6] - 2026-12-03

### Fixed
- A cancelled shipment returned by the courier order-reference search no longer masks a replacement waybill stored on the order.

### Changed
- The order inspector previews the courier status through the same resolution the reminder processor uses.

## [0.1.0-rc.5] - 2026-12-03

### Added
- Declare the tested WordPress version in `readme.txt`.

### Fixed
- Exclude the development-only `.pcpignore` file from the installation package (Plugin Check `hidden_files`).

## [0.1.0-rc.4] - 2026-12-03

### Added
- Add a switch for standard reminders and keep courier-state rules independently configurable.

### Changed
- Explain courier setup prerequisites and restrict options that require a configured courier.

## [0.1.0-rc.3] - 2026-12-03

### Added
- Opt-in courier-state SMS rules with independent delays, message templates, and durable deduplication per shipment state.

### Changed
- Show setup fields only when their courier or controlling option is active.

## [0.1.0-rc.2] - 2026-12-02

### Added
- Field-level setup help and standard WordPress translation catalogs for Bulgarian.

### Changed
- Use English as the source language and place EWA SMS Plus at the end of WooCommerce Settings.

## [0.1.0-rc.1] - 2026-12-02

### Added
- Read-only shipment checks for Speedy, Econt, BOX NOW and Pigeon Express, plus WooCommerce tracking discovery.
- Scheduled SMS reminders, delivery-status polling and history cleanup, with Dry-Run and configurable local sending hours.
- Bulgarian WooCommerce dashboard, masked gateway and courier settings, test SMS, order diagnostics and live template preview.

### Changed
- Persist dispatch reservations separately from history and acquire each confirmed rate-limit retry atomically.
- Limit the dashboard to 90 days of history while retaining dispatch reservations for deduplication.

## [0.1.0-alpha.2] - 2026-12-02

### Added
- Native EWA SMS Plus tab under WooCommerce settings and a Settings link on the WordPress Plugins screen.
- Plugin listing metadata and readme links for Error Web Agency and SMSPlus.

### Changed
- Public name to EWA SMS Plus, an Error Web Agency and SMSPlus collaboration.

## [0.1.0-alpha.1] - 2026-12-01

### Added
- Plugin bootstrap file `ewa-sms-plus-reminder.php` with `0.1.0-alpha.1` version metadata, `Requires Plugins: woocommerce`, native PSR-4 autoloader, and WooCommerce HPOS (`custom_order_tables`) compatibility declaration.
- `Ewa\SmsPlusReminder\Plugin` lifecycle coordinator for activation, deactivation, and textdomain loading.
- `Ewa\SmsPlusReminder\Config\SecretMasker` for bulleted secret masking and safe preservation across masked or blank form submissions.
- `Ewa\SmsPlusReminder\Config\SettingsRepository` for `ewa_smsplus_settings` defaults, hard-excluded order status enforcement, explicit `clear_secrets` support, and `ewa_smsplus_circuit_breaker` state management.
- `Ewa\SmsPlusReminder\Storage\LogRepository` managing `{prefix}ewa_smsplus_logs` via `dbDelta`, prepared SQL queries, idempotent attempt logging across dry-run/skipped/failed rows, status polling queries, paginated history, and 90-day retention purging.
- Standalone `uninstall.php` cleanup removing scheduled hooks, `ewa_smsplus_*` options and transients, and dropping the custom log table.
- WordPress `readme.txt` with External Services disclosures (SMSPlus, Speedy, Econt, BoxNow, Pigeon Express) and `LICENSE.txt` (`GPL-2.0-or-later`).

## Original SMSPlus releases

- 1.0.1 improved gateway response validation in the connection test.
- 1.0.0 introduced configurable SMS notifications for WooCommerce order statuses.
