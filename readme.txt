=== Mello Desk – Help Desk & Live Chat for WooCommerce ===
Contributors: toufiqabedin
Tags: helpdesk, live chat, support ticket, shared inbox, woocommerce
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A shared inbox for support email, live chat and contact forms, with a help center and WooCommerce orders next to every conversation.

== Description ==

Mello Desk turns your WordPress site into a help desk. Emails, chats and contact form messages land in one shared inbox, your team answers from WordPress, and customers get replies by email or right in the chat. It runs on your own site, with no account to create.

= Quick setup =

* A checklist of what support needs to work, checked live: support address, sending, receiving, the support page, background jobs, and a one-click test that sends a ticket through the form, answers it and checks that the reply email goes out.
* If something stops working later (the mailbox disconnects, replies fail, jobs stall), it shows up there and as a dot in the menu.

= Support form you build yourself =

* Customers first pick what they need help with (topics you choose, with icons). Each topic shows its own fields and can assign a teammate, add a tag and set the priority.
* 20 field types: name, email, subject, message, order, product, files, text, long text, phone, number, link, date, dropdown, choose one, checkboxes, agree checkbox, hidden value, heading and text block. Required, half width, help text, placeholder, fill from the page address.
* Answers go to the ticket, a conversation field, or the customer's profile (phone or a customer field).
* With WooCommerce, signed-in customers pick their order from a list and then the product; "Where is my order?" shows the status and tracking before they write.
* Help articles are suggested while the customer types the subject.
* One form everywhere: the support page Mello Desk creates (only if your site has none), the "Support form" block, the `[mellodesk_support]` shortcode, My Account and the help widget.

= Shared inbox =

* Needs reply, All conversations, Waiting on customer, Snoozed, Closed and Spam, plus Mine / Unassigned / Assigned for teams.
* Search, filters, bulk actions and keyboard shortcuts (j/k, Enter, r, n, s, Esc).
* Reply with formatting, links, pictures and attachments. Private notes with @mentions.
* Saved replies with placeholders (customer name, order number, order status, tracking link).
* Tags, priority, assign, snooze (wakes up early when the customer writes), merge, forward and change customer.
* See when a teammate is looking at or replying to the same conversation.

= Live chat and site widget =

* A help button on your site: search help articles, send a message (with a file) or chat live.
* Works on any host (no websockets needed). When nobody is online it becomes a message form; chats whose visitor left continue by email.
* "Track my order" in the widget: customers type the order number and email and see the status, tracking and downloads. Link to it with `#mellodesk-track`.

= Support email =

* Connect your support mailbox over IMAP in a few clicks (Gmail, Microsoft 365, Zoho, Yahoo, iCloud, Fastmail, cPanel/Plesk hosting and more), or sign in with Google or Microsoft (OAuth) using your own app.
* Or receive email by webhook from Amazon SES, Postmark, Mailgun, SendGrid or any JSON source.
* Send through WordPress (wp_mail), SMTP, Amazon SES, Postmark, SendGrid, Mailgun or Brevo.
* Replies thread correctly in the customer's mail app. Bounces and out-of-office replies are skipped.
* Email health: last check, last email, send failures and a one-click test.
* Email design: your logo, brand color and footer on every reply.

= Help center and customer portal =

* `[mellodesk_docs]`: a help center with categories, search and "Was this helpful?".
* `[mellodesk_support]` and a WooCommerce "Support" tab where logged-in customers read and reply to the conversations they opened while signed in.
* Public or team-only articles.

= Customers and WooCommerce =

* Customer profiles with notes, tags, custom fields, VIP and block (goes to Spam), and a timeline.
* WooCommerce orders, subscriptions, downloads and lifetime spend next to every conversation.
* CSV import and export.

= Works the way you like =

* Works inside the normal WordPress admin; a full-screen workspace is one click away (each teammate chooses for themselves).
* Notices from WordPress and your other plugins are never hidden: they show at the top of Mello Desk (in full screen, behind the "WordPress notices" button).
* Every screen adapts to phones, tablets and big monitors, with or without the WordPress menu.

= Team and reports =

* Auto reply (with an after-hours version), office hours and holidays, round-robin or balanced assignment, Away status.
* One-click satisfaction ratings in every reply.
* Reports: volume, first reply time, time to close, happiness, busiest hours, channels and tags, with CSV export.
* A "Support agent" role for people who should only use the inbox (plus picture uploads for replies).

WooCommerce is optional. Without it, Mello Desk works as a help desk and live chat for any WordPress site.

== Installation ==

1. Plugins → Add New → search for "Mello Desk", or upload the zip → Activate.
2. Mello Desk → Settings → Mailbox & email: set your support address, connect the mailbox and choose how email is sent.
3. Settings → Live chat & widget: pick your color. The help button shows on your site right away.
4. Optional: add `[mellodesk_docs]` to a page for the help center and `[mellodesk_support]` for the customer portal.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. With WooCommerce you also get orders in the sidebar, order tracking in the widget and the "Support" tab in My Account.

= Where is my data stored? =

On your own site:

* Conversations, customers, articles and settings are in your WordPress database.
* Files sent in conversations are in `wp-content/uploads/mellodesk/`, each in a folder with a random name. CSV files you import wait in `uploads/mellodesk/imports/` (closed to the web) and are deleted after the import.
* Email attachments that are HTML, scripts, programs or other unknown types are not saved. The conversation gets a note naming them, so your team can ask the customer to send them another way.

Data leaves your site only through the services you set up yourself; see External services below. Deleting the plugin removes its tables, settings and the `uploads/mellodesk` folder.

= Can I keep the WordPress menu visible? =

Yes. Click the "Show the WordPress menu" button at the top of Mello Desk, or turn off "Full screen" in My settings. Each person's choice is remembered.

= Does live chat need a special server? =

No. The chat checks for new messages every few seconds, so it works on shared hosting.

= Is the JavaScript source included? =

Yes. The admin app is built with React and Vite. Its source is in the `app-src` folder of the plugin; run `npm install && npm run build` there to rebuild `assets/app`.

== External services ==

Mello Desk only talks to the services below, and only the ones you set up in Settings.

**Email sending services** (only the one you choose under Settings → Mailbox & email → Sending email). When you reply, the email (recipient, subject, message, attachments) is sent to that service so it can deliver it.

* Amazon SES – https://aws.amazon.com/ses/ – [Terms](https://aws.amazon.com/service-terms/), [Privacy](https://aws.amazon.com/privacy/)
* Postmark – https://postmarkapp.com/ – [Terms](https://postmarkapp.com/terms-of-service), [Privacy](https://postmarkapp.com/privacy-policy)
* SendGrid – https://sendgrid.com/ – [Terms](https://www.twilio.com/en-us/legal/tos), [Privacy](https://www.twilio.com/en-us/legal/privacy)
* Mailgun – https://www.mailgun.com/ – [Terms](https://www.mailgun.com/legal/terms/), [Privacy](https://www.mailgun.com/legal/privacy-policy/)
* Brevo – https://www.brevo.com/ – [Terms](https://www.brevo.com/legal/termsofuse/), [Privacy](https://www.brevo.com/legal/privacypolicy/)
* Your own SMTP or IMAP server, at the address you enter.

**Amazon SNS** (only if you receive email through Amazon SES): when SES sends the first webhook, the plugin opens the confirmation link Amazon includes (`sns.<region>.amazonaws.com`) to confirm the subscription. Nothing else is sent.

**Google and Microsoft sign-in** (only if you click "Connect Google" or "Connect Microsoft" under Mailbox & email). Your browser goes to Google or Microsoft to sign in, and your site exchanges the code for access tokens so it can read and send the support mailbox. Tokens are stored encrypted on your site.

* Google – accounts.google.com, oauth2.googleapis.com, imap.gmail.com, smtp.gmail.com – [Terms](https://policies.google.com/terms), [Privacy](https://policies.google.com/privacy)
* Microsoft – login.microsoftonline.com, outlook.office365.com – [Terms](https://www.microsoft.com/servicesagreement), [Privacy](https://privacy.microsoft.com/privacystatement)

**Gravatar** (off by default; only if you turn on Settings → Live chat & widget → "Show Gravatar photos"). Pictures of customers and teammates in the inbox, and of the team in the help widget, are then loaded from gravatar.com, which receives a hash of each person's email address. With it off, everyone is shown with their initials and nothing is sent. [Terms](https://wordpress.com/tos/), [Privacy](https://automattic.com/privacy/)

== Privacy ==

Conversations and customers are stored in your WordPress database, and files in `uploads/mellodesk/`. Replies you send by email go through the email service you choose (see External services). Gravatar photos are off unless you turn them on. Mello Desk adds its data to Tools → Export Personal Data and Tools → Erase Personal Data, and suggests text for your privacy policy (Settings → Privacy). The chat widget keeps a small key in the visitor's browser (local storage) so the conversation continues on the next page; it sets no cookies.

== Screenshots ==

1. The shared inbox.
2. A conversation with the customer's orders in the sidebar.
3. The help button and live chat on your site.
4. Track my order in the widget.
5. Connecting the support mailbox.
6. Reports.

== Changelog ==

= 1.1.0 =
* New: Quick setup checklist with live checks, a test email and a whole-way test.
* New: support form builder with topics, routing per topic, 20 field types, WooCommerce order and product pickers, order status first, article suggestions and a live preview.
* New: "Support form" block. The help widget, the shortcode and My Account use the same form.
* New: a support page is created on activation when the site has none; an existing support page is never changed without asking.
* New: a clean, professional support page: topic cards with icons and short descriptions, two simple steps, help-article search, drag-and-drop files, and a side panel with your reply time, office hours, the customer's past requests and popular answers.
* Fix: Reports "Open conversations" counted every conversation that was not closed and could go below zero.
* The customer's past requests and the thank-you page show details only to the signed-in account that opened the request.
* Fix: exporting customers to CSV no longer runs out of memory on stores with thousands of customers.
* Email to your support mailbox now arrives within a minute while MelloDesk is open, even when the site has no visitors.

= 1.0.0 =
* First release on WordPress.org.
* Uses Action Scheduler 4.2.0; requires WordPress 6.9.
* My Account → Support lists only conversations the signed-in customer opened themselves.

== Upgrade Notice ==

= 1.1.0 =
Quick setup checklist and a support form you can build yourself.

= 1.0.0 =
First release.
