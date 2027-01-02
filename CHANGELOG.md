# Changelog

## 1.7.0 (2027-01-02)

* Security: Updated the library that creates PDF receipts, with its latest security fixes
* Feature: Email every donor their year-end giving statement as a PDF, or send and download them for any year from a donor's page
* Feature: Import everything at once by uploading the ZIP from Export All Data
* Feature: Export and import fundraisers and teams, with their campaigns, captains, and donation credit
* Enhancement: Campaign, fundraiser, and team images are now copied to your site when you import them
* Enhancement: Recurring donations moved from GiveWP now keep their real schedule, like every 2 weeks or every 6 months, including ones you already moved
* Enhancement: Donations moved from GiveWP now show their fund, and migrating again adds it to donations you already moved
* Enhancement: After moving from GiveWP, see which recurring donations to cancel yourself, and get an email when one takes its last payment
* Enhancement: After moving from GiveWP, Mission now looks up your recurring donations in Stripe, adds payments it missed, and lists any it can't find
* Enhancement: The GiveWP scan now lists what stays behind, and after moving you can compare totals and see what was not moved and why
* Enhancement: If an earlier move from GiveWP missed something, Mission now tells you, and running it again adds only what's missing
* Fix: Campaigns now keep their milestones and peer-to-peer setting when you export and import them
* Fix: The "campaign ended" message now appears on ended campaign pages, with links to your active campaigns
* Fix: When a campaign ends and is set to stop accepting donations, its forms now close everywhere on your site
* Fix: Donations now show the currency they were made in, and donor totals and yearly statements show each currency separately
* Fix: Fees that donors covered now show separately from the gift on donations moved from GiveWP, including ones you already moved
* Fix: Moving from GiveWP now includes donations from deleted donors and donations that share a payment ID
* Fix: Campaigns moved from GiveWP now stay separate when they share a name, and keep their goals, drafts, and closed status
* Fix: Custom form answers and PDF receipts now show accents, quotation marks, and Polish, Greek, and Cyrillic letters correctly
* Fix: Buttons in customized emails now open the right page, including in emails you already customized
* Fix: Donors can now turn off donation receipt emails from their dashboard, and the unused "Campaign Updates" option is gone
* Fix: Emails about yearly donations now read naturally, like "your annual gift"
* Fix: Exports, import templates, and receipts now download with every permalink setting
* Fix: Donations moved from GiveWP now keep the date they were given, including ones you already moved
* Fix: Recurring payments now show up once when you run the GiveWP migration again, even if both plugins recorded them
* Fix: Refunds made in Stripe or GiveWP now reach donations you moved, and the Refund button says where to refund them
* Fix: Donors now see who to contact about a recurring donation that was set up in GiveWP
* Fix: Imports now show progress from the start, can be canceled right away, and remove unused uploads within a day
* Fix: Importing or moving past donations no longer sends campaign milestone emails
* Fix: Tools pages now fit on phone screens
* Tweak: Donations above $1,000 now start with a smaller suggested tip

## 1.6.5 (2026-12-27)

* Security: Stripe accounts can now only be connected by the admin who started the connection
* Enhancement: The Stripe disconnect message now explains what happens to new and recurring donations
* Enhancement: Receipts for partly refunded donations now show the refund and the remaining amount
* Fix: Settings and the setup wizard now tell you when a newly connected Stripe account still needs setup before it can accept payments
* Fix: Disconnecting Stripe on a staging copy of your site now leaves the live site connected
* Fix: Reconnecting your default Stripe account now keeps it as the default
* Fix: Refunds of recurring donations now always go through the Stripe account that was paid
* Fix: Refunded donations now stay refunded if the donor's browser repeats its confirmation
* Fix: Dashboard and donation totals now subtract partial refunds
* Fix: The donation form now keeps its message on screen when a card is declined
* Fix: Donor and dedication exports now leave out test donations
* Fix: Dashboard and monthly comparisons now cover matching periods and follow your site's time zone
* Fix: Donors now get an email when their paused or past-due recurring donation is canceled
* Fix: Recurring donations now stay active when an old failed-payment notice arrives after the donor has paid
* Fix: Renewal dates for donations started at the end of a month now match Stripe, and "Total Contributed" stays right after an amount change
* Fix: Refund emails to admins now say "full" only when the whole payment, including any tip and fee, was returned
* Fix: Dedication and team invitation emails that fail to send are no longer marked as sent
* Fix: Emails to donors without a name no longer have a gap where the name should be
* Fix: Fundraiser and team goals now use your site's currency, and the tip buttons now move by one unit in currencies without cents
* Fix: Screen readers and keyboards are now taken to the donation form's message when a payment fails
* Tweak: Public team sizes now count active members only

## 1.6.4 (2026-12-26)

* Security: Text from donors, such as names, dedications, stories and messages, can no longer run code on your site, in emails or in spreadsheet exports
* Security: A donor's phone number and address now change only after a completed donation
* Enhancement: Donors with a failed recurring payment now see a notice in their dashboard and can update their card there
* Enhancement: Unfinished donations and missed recurring payments are now checked with Stripe every day and recorded if paid
* Enhancement: Donation and subscription exports now include the donor's email and the campaign title
* Fix: Donation forms now accept payments when they start on a recurring amount, use a second Stripe account or sit on a cached page
* Fix: Donation forms now keep card details when the tip changes, record custom tips exactly and explain card problems
* Fix: Recurring donations now stay in step with Stripe when they are changed or cancelled, with correct fees and tips
* Fix: Giving totals, reports and annual receipts now account for refunds, past-dated donations, campaign changes and your time zone, and donor totals that were reset are restored automatically
* Fix: Tribute notifications are now sent once the donation is paid, and marking a dedication as sent keeps all of its details
* Fix: Campaign dates can now be cleared, campaigns closed by reaching their goal stay closed, and test donations no longer affect live milestones
* Fix: Donor login, password resets and fundraiser sign-up now work with quotes in passwords and with accounts that use a different email
* Fix: Email settings now save correctly, including removed recipients, fundraising emails, default templates and skipped receipts
* Fix: Exports now respect the selected donation, filters and full date range
* Fix: Amounts in JSON exports are now in full currency units (50.00 instead of 5000), so they stay the same when imported again
* Fix: Imports now handle blank lines, match the right donors and keep details missing from the file, and undoing a migration keeps newer donations
* Fix: "Delete test donors" now removes only donors who have nothing but test activity
* Fix: Setup answers, unsaved settings and the dashboard period are now kept, and problems saving setup or campaign pages are shown

## 1.6.3 (2026-12-08)

* Fix: Restored deleting campaigns from the Campaigns list on WordPress 7.2
* Tweak: Tested with WordPress 7.2

## 1.6.2 (2026-11-16)

* Fix: Donors now pay exactly the amount they chose on donation forms set to "Organization absorbs fees"

## 1.6.1 (2026-11-16)

* New: Mission is now available in French, including Canadian and Belgian French
* Enhancement: Button labels on the Campaign Progress, Fundraiser Progress, Team Progress, Recent Donors, Top Donors, Top Fundraisers and Top Teams blocks can now be edited in the block settings
* Fix: Campaigns with no end date are now labeled correctly on campaign cards in Spanish and Finnish
* Fix: The Donor Wall and the donor dashboard's donation history now stay in the site's language after loading more donations or changing pages
* Fix: Messages, button labels and confirmations in the donation form and donor dashboard now appear in the site's language instead of English
* Fix: Donation and donor counts above one now appear in Spanish and Finnish instead of English
* Tweak: Counts and summaries in the admin now read naturally in every language
* Tweak: Developers can adjust the donor dashboard's script text with the mission_donor_dashboard_strings filter

## 1.6.0 (2026-11-09)

* Fix: Donors whose email already has an account on the site can now connect their donations by signing in with that account's password, from the activation link or fundraiser signup
* Fix: Donors linked to an existing site account, such as those brought over from GiveWP, can now log in to the donor dashboard

## 1.5.2 (2026-11-09)

* Fix: Account activation and password reset links from Mission emails now open the donor account page as expected

## 1.5.1 (2026-10-23)

* New: Donation forms can now be recurring-only. Turn off One-time under Donation Frequencies and donors choose from the recurring options alone
* Fix: Campaign settings that are switched off now stay shown as off after saving
* Fix: The minimum donation notice, tribute notification fields and custom field errors now stay hidden until they apply, including on sites running the Gutenberg plugin

## 1.5.0 (2026-09-18)

* Enhancement: Buttons, fields and links in the donation form, fundraiser signup, donor dashboard, campaign cards and donate button now keep their own look on any theme, including themes that add borders or outlines to every button
* Enhancement: The optional tip now stays visible to donors even when a theme or custom CSS hides it by mistake, and any form where it can't be shown is handled the same way as the 3% platform fee option
* Fix: Plugin updates now reach returning visitors right away instead of waiting for cached block styles to expire

## 1.4.0 (2026-08-06)

* Security: User-supplied names and titles in admin activity feed messages are now escaped before display
* New: Peer-to-peer fundraising! Create a P2P campaign and let supporters raise money for your cause with their own personal fundraising pages, on their own or in teams
* New: Fundraisers sign up right on the campaign page and manage their story, photo, goal, and sharing from a new dashboard, while admins review and manage everyone from new Fundraisers and Teams screens with an optional approval workflow
* New: Donations through a fundraiser page credit the fundraiser and their team on live progress bars and leaderboards, and seven new editable emails cover the lifecycle from welcome to goal milestones
* Enhancement: The donor dashboard is now a full account area with separate Donations and Fundraising sections that appear based on each person's role
* Enhancement: Donation form amounts now follow the site's language for number formatting instead of the browser's
* Enhancement: Database updates now run on any visit, so a background plugin update can never stall donation processing
* Fix: Block cards and buttons no longer overflow their containers in themes without a border-box reset
* Tweak: Sites behind a proxy other than Cloudflare can declare trusted client-IP headers with the mission_trusted_proxy_headers filter so rate limits see real visitor addresses
* Tweak: Updated the Spanish and Finnish translations with all of the new peer-to-peer strings

## 1.3.3 (2026-08-05)

* Enhancement: The donation form now shows a clear message when a payment can't start or is taking unusually long, instead of an endless loading spinner
* Enhancement: The donation form now explains when the payment field can't load, instead of failing silently
* Fix: Restored reliable checkout on pages that contain more than one donation form
* Tweak: Stripe.js now loads with Stripe's recommended script tag for maximum compatibility with Stripe's fraud protection

## 1.3.2 (2026-07-01)

* New: Added a complete Finnish (fi) translation

## 1.3.1 (2026-06-11)

* Enhancement: Faster dashboard and reports on sites with many donations
* Enhancement: New developer hooks fire when imports, exports, and cleanup operations complete, and clearing the activity log now leaves an audit entry
* Enhancement: Clearer error messages when cancelling, pausing, resuming, or updating subscriptions
* Fix: Ending a campaign now cancels or redirects all of its active recurring donations, no matter how many there are
* Fix: Restored the donate button's filled/outline styles and the campaign image block's border, shadow, and duotone settings
* Fix: Restored donor card rendering on the donor wall
* Fix: Improved PHP 8.0 compatibility by aligning all plugin code and bundled dependencies with Mission's minimum supported PHP version
* Fix: Weekly recurring donations now show as recurring in admin donation lists and are accepted by the REST API frequency filter
* Tweak: Added save_silent() and recompute_aggregates() model methods for developers
* Tweak: REST API not-found errors now use entity-specific error codes (e.g. campaign_not_found)
* Tweak: The subscriptions and donor wall list endpoints now validate page and per_page ranges like all other endpoints

## 1.3.0 (2026-06-11)

* New: One-click migration from GiveWP, bringing over donors, donations, campaigns, and subscriptions with a pre-flight scan, live progress, and a full undo (Tools > Migration)
* New: Outgoing webhooks. Notify external services when donations, subscriptions, donors, or campaigns change, with signed payloads, automatic retries, and a delivery log (Tools > Webhooks)
* New: Choose the URL slug used for campaign pages (Settings > General). Fresh installs automatically avoid clashing with an existing "campaigns" page
* Enhancement: The donation form shortcode now inherits the campaign's configured form settings when campaign_id is set
* Fix: Mission now works on SQLite-based WordPress installs (WordPress Playground, WP Studio) by removing MySQL-only SQL from campaign, subscription, reporting, cleanup, and activity log queries
* Fix: The "delete test data" tools now also remove the meta rows belonging to deleted test transactions, donors, and subscriptions (the cleanup previously referenced the wrong meta column and silently skipped them)
* Tweak: Renamed all developer hooks (actions and filters) from missiondp_ to mission_. If you have custom code hooking into Mission, update the hook names. Scheduled task hooks, options, and database tables are unchanged.
* Tweak: REST API parameters that declare allowed values or numeric ranges now reject invalid input with a clear 400 error instead of silently accepting it

## 1.2.0 (2026-06-10)

* New: Added a data import tool for donors, transactions, campaigns, subscriptions, and dedications, with CSV and JSON support
* New: Preview and validate your file before importing, with per-row warnings and the choice to skip or update existing records
* New: Large imports run in the background so they don't time out
* New: Mission is now fully translatable and ships with a complete Spanish (es_ES) translation
* New: Every block now has a shortcode equivalent, so Mission can be used with page builders like Elementor and Bricks and in the Classic Editor
* Enhancement: Improved support for international currencies, with correct amounts, fees, and decimals for currencies like the Japanese yen and Kuwaiti dinar
* Enhancement: Donation minimums now follow Stripe's per-currency minimums, with clearer messages when an amount is too low
* Enhancement: The Dedications export now includes a Charge ID column so dedications can be matched back to their transactions when re-imported
* Enhancement: The activity log now shows who ran an import and how many records were imported or updated
* Enhancement: Improved the donation form layout on small screens and in narrow spaces like sidebars
* Tweak: Updated the currency list to match the currencies Stripe currently supports
* Tweak: Internal code quality and maintainability improvements

## 1.1.7 (2026-06-08)

* New: Connect multiple Stripe accounts, mark one as the default, and choose per donation form which account receives donations
* New: Added an "Edit Campaign" link to the admin bar when viewing a campaign on the frontend
* Enhancement: Tools > Status now lists every connected Stripe account instead of only the default one

## 1.1.6 (2026-06-07)

* Enhancement: Expanded the country dropdown to the full ISO 3166-1 list so any country is selectable
* Fix: Fixed the plugin update entry in the activity log to show the correct new version

## 1.1.5 (2026-06-05)

* New: Added a data export tool for transactions, donors, subscriptions, and campaigns
* New: Shows an admin notice when the site is running PHP below 8.0
* Enhancement: Auto-scrolls to the first newly loaded entry when expanding the logs list
* Fix: Donors can now sign in with their new email address after changing it on the donor dashboard
* Fix: Fixed donor dashboard form fields losing their class and id attributes
* Fix: Restored the database size display in System Status

## 1.1.4 (2026-06-02)

* Fix: No longer shows the empty-state shell on Subscriptions and Transactions when a search is active
* Fix: Fixed multi-word search on Donors, Transactions, and Subscriptions admin pages
* Fix: Fixed a fatal on subscription detail when a transaction had no recorded fee_amount
* Tweak: Updated screenshots and banners

## 1.1.3 (2026-05-23)

* Enhancement: API and webhook diagnostics now appear in Tools > Logs alongside other plugin activity
* Tweak: Tested with WordPress 7.0
* Tweak: Refreshed the admin menu icon
* Tweak: Internal code quality and maintainability improvements

## 1.1.2 (2026-05-15)

* Security: Converted ReportingService identifier interpolation to %i placeholders
* Fix: Fixed onboarding state select rendering taller than adjacent input fields
* Tweak: Updated @wordpress/dataviews to 14.3.0 and @wordpress/icons to 13.1.0
* Tweak: Wrapped PHP templates in IIFEs to scope file-local variables
* Tweak: Silenced Plugin Check false positives in the custom-table data layer
* Tweak: Prefixed $autoloader and silenced the core-hook invocation sniff

## 1.1.1 (2026-05-10)

* Enhancement: Donor login now goes through WordPress's standard auth pipeline for better compatibility with security plugins
* Tweak: Donor user accounts are no longer deleted automatically when the plugin is uninstalled

## 1.1.0 (2026-05-02)

* Security: Refactored DataStore queries and Cleanup IN-clauses to use wpdb::prepare() with proper placeholders
* Security: Escaped block render output through wp_kses with an allowlist that preserves SVG icons and Interactivity API directives
* Security: Moved security checks into permission_callback for state-changing public REST endpoints (donation/subscription confirm, email-change confirm)
* Fix: Fixed MISSIONDP_STRIPE_PK_TEST to match the live platform Stripe account
* Tweak: Renamed the plugin slug to mission-donation-platform and prefixed all PHP and JS identifiers with missiondp_ per WordPress.org review
* Tweak: Added a Source Code section to the readme linking to the public GitHub repo with build instructions
* Tweak: Disclosed Gravatar usage under External Services in the readme
* Tweak: Removed unused stripe/stripe-php dependency
* Tweak: Added WordPress.org directory assets (banners, icons, screenshots)

## 1.0.1 (2026-04-19)

* Tweak: Renamed plugin to Mission Donation Platform per WordPress.org review team guidance

## 1.0.0 (2026-04-06)

* New: Initial release
