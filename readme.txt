=== Mission - Donation Plugin for WordPress - Fundraising & Recurring Donations ===
Contributors: missionwp
Tags: crowdfunding, donate, donation, fundraising, recurring donations
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.0
Stable Tag: 1.6.3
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
* Download a receipt for any donation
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

=== 📊 Reports and exports you can actually use ===

The admin dashboard surfaces what fundraisers care about: total revenue, donation count, average donation, repeat donor count, top donor, and month-over-month growth, in test and live modes side by side.

Need the data outside WordPress? Export donors, transactions, campaigns, and subscriptions to CSV or JSON in a single click.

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

= 1.6.4 =
* Security: Personal messages in customized tribute emails can no longer contain hidden links or code
* Security: Donor names, dedications and stories can no longer run shortcodes on your site
* Security: A donor's phone number and address now change only after a completed donation
* Security: Spreadsheet exports now neutralize cells that could run as formulas
* Enhancement: Donors with a failed recurring payment now see a notice in their dashboard and can update their card there
* Enhancement: Donation and subscription exports now include the donor's email and the campaign title
* Enhancement: Unfinished donations are now checked with Stripe every day, then completed if paid or closed if abandoned
* Enhancement: Recurring payments your site missed are now recorded automatically
* Fix: Recurring-only donation forms, and forms that start on a recurring amount, now accept payments
* Fix: Card details stay filled in when a donor changes their tip on a recurring donation
* Fix: Donors can cancel a recurring donation from their dashboard again
* Fix: Typing a custom tip now records exactly the amount entered
* Fix: Adding a donation in the admin keeps the donor's giving totals, and totals that were reset are restored automatically
* Fix: "Delete test donors" now removes only donors who have nothing but test activity
* Fix: Tribute notifications are now sent once the donation is paid
* Fix: Marking a dedication as sent keeps all of its details
* Fix: Changing a subscription's status in the admin now also updates it in Stripe
* Fix: Changing a recurring amount now keeps covered fees and tips correct
* Fix: Each donation and renewal is now recorded once, even when Stripe reports it twice
* Fix: Cancelled recurring donations now stay cancelled
* Fix: Reports, giving totals and annual receipts now account for refunds and use your site's time zone
* Fix: Donations entered with a past date now count toward the correct year
* Fix: Moving a donation to another campaign now moves its total too
* Fix: Test donations no longer affect a campaign's live milestones
* Fix: Campaign start and end dates can now be cleared
* Fix: Campaigns that closed after reaching their goal now stay closed when edited
* Fix: Donation forms now accept payments with any connected Stripe account, not just the default one
* Fix: Donation forms now keep working on cached pages
* Fix: Donors now see a message when their card details need attention
* Fix: The first donation during fundraiser sign-up now shows your site's currency
* Fix: Passwords containing quotes now work everywhere donors log in
* Fix: WordPress password reset links now bring donors to their dashboard again
* Fix: Fundraiser sign-up now works for donors whose account uses a different email
* Fix: Updating a profile in the donor dashboard now leaves the WordPress account email unchanged
* Fix: Removed notification recipients now stop receiving emails
* Fix: Fundraising email settings are now saved
* Fix: Unchecking "send receipt" on a manual donation now skips the email
* Fix: Exports now respect the selected donation, dedication filters and full date range
* Fix: Amounts now stay the same when exporting to JSON and importing again
* Fix: Imports now handle blank lines, match the right donors and keep details missing from the file
* Fix: Cancelling an import or undoing a migration now keeps giving totals and newer donations correct
* Fix: Opening the email editor now keeps the default template, and "Reset to default template" works again
* Fix: Setup answers are now kept after connecting Stripe, and problems while saving are shown
* Fix: Unsaved settings are now kept when you change Stripe accounts
* Fix: The dashboard now always shows the selected period, and admin dates use the correct day
* Fix: Campaign page saving problems are now reported

= 1.6.3 =
* Fix: Restored deleting campaigns from the Campaigns list on WordPress 7.2
* Tweak: Tested with WordPress 7.2

= 1.6.2 =
* Fix: Donors now pay exactly the amount they chose on donation forms set to "Organization absorbs fees"

= 1.6.1 =
* New: Mission is now available in French, including Canadian and Belgian French
* Enhancement: Button labels on the Campaign Progress, Fundraiser Progress, Team Progress, Recent Donors, Top Donors, Top Fundraisers and Top Teams blocks can now be edited in the block settings
* Fix: Campaigns with no end date are now labeled correctly on campaign cards in Spanish and Finnish
* Fix: The Donor Wall and the donor dashboard's donation history now stay in the site's language after loading more donations or changing pages
* Fix: Messages, button labels and confirmations in the donation form and donor dashboard now appear in the site's language instead of English
* Fix: Donation and donor counts above one now appear in Spanish and Finnish instead of English
* Tweak: Counts and summaries in the admin now read naturally in every language
* Tweak: Developers can adjust the donor dashboard's script text with the mission_donor_dashboard_strings filter

= 1.6.0 =
* Fix: Donors whose email already has an account on the site can now connect their donations by signing in with that account's password, from the activation link or fundraiser signup
* Fix: Donors linked to an existing site account, such as those brought over from GiveWP, can now log in to the donor dashboard

The full changelog for earlier releases is available [on GitHub](https://github.com/mission-wp/mission/blob/main/CHANGELOG.md).
