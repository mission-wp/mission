=== Mission - Donation Plugin for WordPress - Fundraising & Recurring Donations ===
Contributors: missionwp
Tags: crowdfunding, donate, donation, fundraising, recurring donations
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.0
Stable Tag: 1.7.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept donations, manage recurring giving, and run peer-to-peer fundraising with Mission, a free WordPress donation plugin for nonprofits

== Description ==

Mission is a free WordPress donation plugin built for nonprofits. Accept one-time and recurring donations, let supporters fundraise for you with peer-to-peer crowdfunding campaigns, manage donors and campaigns, give your supporters a self-service dashboard, and track everything from a modern admin, without paying for a single add-on.

Most donation plugins lock the features you actually need behind a paid tier. Recurring donations? Add-on. Custom fields? Add-on. Peer-to-peer fundraising? That one costs hundreds per year. Donor dashboards, fee recovery, exports? Add-on, add-on, add-on. Mission takes a different approach: every feature ships in the free plugin, and we're funded by an optional tip donors can choose to add at checkout. Donors can change the tip, lower it, or set it to zero. 100% of the donation amount always reaches your nonprofit.

The result is a donation platform that grows with your organization without surprise upgrade prompts. The plugin you install today is the plugin handling your donations next year, with no upsell screens between you and your supporters.

=== ✨ Why Mission ===

**No paid add-ons. Ever.**
Recurring donations, peer-to-peer fundraising, donor dashboards, campaign management, custom fields, tribute donations, fee recovery, exports, activity logs. All included in the free plugin. There is no "Mission Pro" version, no premium tier, and no upsell at checkout.

**Modern donation forms that convert.**
Multi-step forms with suggested amounts, custom amounts, tribute dedications, anonymous donations, optional fee recovery. Built to feel quick and trustworthy on every device.

**Built for performance.**
The donation form is built on the WordPress Interactivity API, so there's no React on the public-facing site, no bloated JavaScript, and fast page loads for your donors. Donor data lives in dedicated database tables, not post meta, so reporting stays fast as your donor list grows into the thousands.

=== 💝 Powerful donation forms ===

The Donation Form block can be dropped into any post, page, or campaign. Configure it once and it adapts to your campaign and your brand:

* Suggested amounts and an optional custom-amount field, configured per frequency
* One-time and recurring giving (weekly, monthly, quarterly, annually), with per-form control over which frequencies to offer
* Multi-step layout that keeps the donor focused
* Cover-the-fees option lets donors absorb processing fees so 100% of their donation reaches your cause
* Anonymous donation toggle
* Tribute and memorial dedications, with an optional notification email to the honoree
* Custom fields per form: text, textarea, select, multiselect, radio, checkbox
* Built-in client and server-side validation
* Low-specificity CSS with no `!important` rules so themes can restyle freely

=== 🔁 Recurring donations included free ===

Recurring donations are the single biggest revenue lever for nonprofits, and they're the feature other plugins charge extra for. Mission ships them free:

* Weekly, monthly, quarterly, and annual frequencies
* Automatic renewal with retry on failure
* Donor self-service: pause, resume, or cancel from the donor dashboard
* Renewal history tracked per subscription
* Email notifications for renewals, cancellations, and failed payments
* Admin controls to pause, resume, cancel, or retry any subscription

=== 👥 A donor dashboard your supporters will actually use ===

Drop the Donor Dashboard block on any page and your supporters get a self-service portal. They can:

* See a complete donation history
* Manage recurring donations: pause, resume, or cancel without contacting you
* Download a receipt for any donation, and a statement for any year
* Update their profile and email address
* Sign in with a magic-link email, so there's no password to forget

Every action your donors can take in the dashboard is one less email in your inbox.

=== 🎯 Campaign management ===

Run a single ongoing campaign or dozens of named campaigns side by side:

* Set goals by total raised, donation count, or unique donor count
* Auto-generated campaign pages built on the WordPress block editor
* Start and end dates per campaign
* Active, draft, and archived statuses
* Real-time aggregates that update as donations complete

Mission ships twelve campaign and donation blocks: donation form, donate button, campaign card, campaign grid, campaign image, campaign description, campaign progress bar, campaign statistic, donor wall, recent donors, top donors, and donor dashboard. Mix and match them to build campaign pages that match your brand. Not using the block editor? Every block has a shortcode equivalent that works in page builders like Elementor and Bricks.

=== 🤝 Peer-to-peer fundraising ===

Let your supporters fundraise for you. Mark a campaign as peer-to-peer and anyone can sign up, on their own or as part of a team, and get a personal crowdfunding page to share:

* Supporters sign up right on the campaign page, verify their email, and their page is live in minutes
* Personal pages with a story, cover photo, goal, and live progress bar
* Teams, with captains who can invite members by email, keep the team private, promote a new captain, and manage the roster
* Approve every sign-up manually, or let pages go live instantly
* A fundraiser dashboard where participants edit their page, track progress, see their donors, and grab share links
* Donations automatically credit the fundraiser and their team, including recurring renewals
* Milestone emails celebrate 25%, 50%, 75%, and 100% of each fundraiser's goal
* Twelve more blocks for fundraiser and team pages, including Top Fundraisers and Top Teams leaderboards, with both page layouts editable as Site Editor templates

Peer-to-peer crowdfunding is the feature other donation platforms charge hundreds of dollars a year for. In Mission it's free, like everything else.

=== 🧾 Year-end giving statements ===

When tax season comes around, email every donor a PDF statement of what they gave that year. Mission sends them in the background, skips anyone who opted out, and shows you if any didn't go through.

Prefer to send them yourself? Download every statement in one ZIP, or open a donor's page to email or download just theirs.

=== 📊 Reports and exports you can actually use ===

The admin dashboard surfaces what fundraisers care about: total revenue, donation count, average donation, repeat donor count, top donor, and month-over-month growth, in test and live modes side by side.

Need the data outside WordPress? Export donors, transactions, campaigns, subscriptions, fundraisers, and teams to CSV or JSON, one at a time or all together in a single ZIP.

A built-in activity log records every donation, refund, subscription event, webhook, email, and admin action with a 90-day retention window so you can audit anything that happened on your site.

=== 🧑‍🤝‍🧑 Who Mission is for ===

Mission is built to fit any organization or individual raising money online:

* Nonprofits and charities
* Foundations, clubs, and NGOs
* Churches and faith communities
* Schools, PTAs, and education nonprofits
* Political campaigns and advocacy groups
* Community groups and mutual aid funds
* Individuals crowdfunding for a specific cause

=== 🫙 How the optional tip model works ===

Mission is funded by donor tips, not by selling features. Here's exactly how that works:

* At checkout, donors see a small optional tip alongside their donation amount.
* The tip is preselected at a small percentage by default. Donors can change it, lower it, or set it to zero.
* 100% of the donation amount goes to your connected Stripe account.
* Prefer a flat platform fee instead of donor tips? You can switch to a fixed 3% platform fee per form.

== Source Code ==

The full, unminified source code for this plugin is publicly available on GitHub at https://github.com/mission-wp/mission

See the README in the repository for full development setup, contribution guidelines, and a description of the build pipeline.

== Installation ==

1. Upload the `mission-donation-platform` folder to `/wp-content/plugins/`, or install Mission directly from the WordPress.org plugin directory.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Open the new **Mission** menu and click **Connect Stripe** to link your Stripe account. Onboarding takes about two minutes through Stripe Connect.
4. Create your first campaign under **Mission → Campaigns**, set a goal, and customize the donation form.
5. Add the Donation Form block (or any of Mission's blocks) to a page, and you are ready to accept donations.

== Frequently Asked Questions ==

= Is Mission really free? =

Yes. Every feature ships in the free plugin. There is no Pro tier, no premium add-ons, and no plan to introduce one. Mission is funded by optional tips that donors can choose to add at checkout. They can change the tip, lower it, or set it to zero, and 100% of the donation amount always reaches your nonprofit.

= Will I ever be asked to pay for a feature? =

No. There is no upgrade prompt, no upsell screen, and no premium version. The plugin you install today includes every feature Mission ships, and that is not going to change.

= Which payment gateways are supported? =

Mission currently supports Stripe via Stripe Connect for credit and debit card donations. We focused on building a deep Stripe integration before adding more gateways.

= Does Mission support recurring donations? =

Yes. Recurring donations are included free, with no add-on required. Donors can choose weekly, monthly, quarterly, or annual frequencies (configurable per form). Renewals are processed automatically via Stripe with retry on failure, and donors can pause, resume, or cancel their own subscriptions from the donor dashboard.

= Does Mission support peer-to-peer fundraising? =

Yes, and it's free. Mark a campaign as peer-to-peer and supporters can sign up to fundraise for you with their own personal pages, individually or in teams, like a crowdfunding platform running on your own site. You choose whether sign-ups go live instantly or wait for your approval, fundraisers get a dashboard to manage their page and track progress, and every donation automatically credits the right fundraiser and team.

= Do donors need an account to donate? =

No. The donation form is fully public and requires no account. If a donor wants to manage their recurring donations or download receipts later, they can sign in to the donor dashboard with a magic link sent to the email address they used when donating.

= Can I customize the donation form? =

Yes. Every form has its own settings: amounts, frequencies, fields, fee handling, color, anonymous donation toggle, tribute support, and custom fields (text, textarea, select, radio, checkbox). Layout, spacing, and typography use WordPress's native block controls, and themes can restyle the form freely thanks to low-specificity CSS, `--mission-*` custom properties, no `!important` declarations, and no inline styles.

= Can I use Mission with Elementor, Bricks, or the Classic Editor? =

Yes. Every Mission block has a shortcode equivalent that works anywhere shortcodes do, including page builders like Elementor, Bricks, and Divi. The available shortcodes are `[mission_donation_form]`, `[mission_donate_button]`, `[mission_campaign]`, `[mission_campaign_grid]`, `[mission_campaign_image]`, `[mission_campaign_progress]`, `[mission_campaign_statistics]`, `[mission_donor_wall]`, `[mission_recent_donors]`, `[mission_top_donors]`, and `[mission_donor_dashboard]`. Attributes mirror the block settings in snake_case, for example: `[mission_donation_form campaign_id="12" amounts="10,25,50" default_amount="25"]`.

= How is Mission different from GiveWP or Charitable? =

The headline difference is the business model. GiveWP and Charitable both run on a freemium model where the most useful features (recurring donations, fee recovery, custom fields, advanced reports, peer-to-peer fundraising) are paid add-ons that stack into a meaningful yearly cost. Mission flips this: every feature is free, and the platform is funded by optional donor tips instead.

If you want a single open-source plugin without surprise costs, and Stripe handles your payments, Mission is the simplest path to launch.

= How do I remove Mission from my Stripe account? =

Disconnecting in the plugin stops that site from taking donations through Stripe. Mission stays listed in your Stripe account, so you can connect again whenever you like. Recurring donations are not canceled: they continue, and you can manage them in your Stripe Dashboard.

To remove Mission's access as well, open your Stripe Dashboard, go to **Apps > Apps overview > Installed**, choose Mission, and remove it. This disconnects every site that uses the account.

**Warning: this may be permanent.** Stripe may not let the account connect to Mission, or to any other platform, again. If you might want to use Mission later, leave it in place.

= Where can I get support? =

Free community support lives on the [WordPress.org support forum](https://wordpress.org/support/plugin/mission-donation-platform/) and on [GitHub issues](https://github.com/mission-wp/mission/issues). Feature requests, bug reports, and questions are all welcome there.

= How do I report a security issue? =

Please report security issues privately by emailing hello@missionwp.com rather than opening a public GitHub issue. We will respond promptly and credit you in the changelog if you would like.

== Screenshots ==

1. The Mission admin dashboard with revenue, donation, donor, and campaign metrics in test and live modes.
2. The donation form with suggested amounts, frequency picker, and tribute support.
3. The donor-facing dashboard for viewing history, managing recurring donations, and downloading receipts.
4. The transaction detail screen with payment info, donor details, and quick actions like refund, resend receipt, and PDF export.
5. The donor profile in the admin with donation history, recurring subscriptions, and contact details.
6. The campaign detail screen in the admin with stats, progress bar, goal info, and campaign image.
7. Public-facing campaign page built from blocks for progress tracking, donor wall, and an inline donation form.
8. A peer-to-peer campaign landing page with live progress, fundraiser and team counts, and one-click sign-up.

== External Services ==

This plugin connects to the following third-party services:

**Stripe** processes donations. Payment data is sent from the donor's browser to Stripe via Stripe.js, and Stripe sends webhook notifications back for payment, refund, and subscription events. See Stripe's [Terms](https://stripe.com/legal) and [Privacy Policy](https://stripe.com/privacy).

**Mission API** proxies Stripe Connect onboarding, payment requests, and webhook forwarding to your site. If you opt in to feature notifications under Tools > Features, your email is also sent here. See Mission's [Terms](https://missionwp.com/terms) and [Privacy Policy](https://missionwp.com/privacy).

**Gravatar** supplies donor avatars in the admin and on the Donor Wall block. Email addresses are hashed before being sent. See Gravatar's [Terms](https://wordpress.com/tos/) and [Privacy Policy](https://automattic.com/privacy/).

== Changelog ==

= 1.7.0 =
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

= 1.6.5 =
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

= 1.6.4 =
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

= 1.6.3 =
* Fix: Restored deleting campaigns from the Campaigns list on WordPress 7.2
* Tweak: Tested with WordPress 7.2

= 1.6.2 =
* Fix: Donors now pay exactly the amount they chose on donation forms set to "Organization absorbs fees"

The full changelog for earlier releases is available [on GitHub](https://github.com/mission-wp/mission/blob/main/CHANGELOG.md).
