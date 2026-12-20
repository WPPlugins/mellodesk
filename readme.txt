=== MelloDesk – AI Support: Live Chat, Tickets & Help Desk for WooCommerce ===
Contributors: toufiqabedin
Tags: live chat, helpdesk, support ticket, woocommerce, ai chatbot
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Answer every WooCommerce customer faster. AI help desk with live chat, support tickets and AI reply drafts that read the order.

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
* Search (also inside every message), filters, bulk actions and keyboard shortcuts (j/k, Enter, r, n, s, Esc). Stays fast with 100,000 conversations.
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

= AI that helps you write (your own key) =

* "Draft with AI" writes a first reply from the conversation, your help articles, your saved replies and the customer's orders. You read it, change what you need and press Send. AI never sends anything by itself.
* "Rewrite" fixes spelling and grammar or makes your reply clearer, friendlier, more formal or shorter. "Undo rewrite" brings your own words back.
* "Summarize" sums up a long conversation in a few lines: what the customer wants, what happened, what is still open. Keep it as a private note with one click.
* "Translate" shows a customer's message in your language, and translates your reply into the customer's language before you send it.
* Drafts and the help center search find the right section of your help articles and saved replies, not just the article title.
* Bring your own Claude (Anthropic) or OpenAI key in Settings → AI. You pay them directly for what you use; Mello Desk never sees or resells it. The key is stored encrypted and never shown again. AI stays off until you add a key.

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

Data leaves your site only through the services you set up yourself; see External services below.

= What happens to my data if I delete the plugin? =

It stays. Deactivating or deleting Mello Desk keeps every conversation, customer, help article and setting, so installing it again brings everything back. To remove everything when the plugin is deleted, turn on "Delete all MelloDesk data when the plugin is deleted" in Settings → Tools first. Then deleting the plugin removes its tables, settings, the Support agent role and the `uploads/mellodesk` folder. On a multisite network each site decides for itself.

= Do I need an AI key? =

No. Everything works without one, and AI stays off until you add a key. With a key from Claude (Anthropic) or OpenAI you get "Draft with AI", "Rewrite", "Summarize" and "Translate". Get a key at console.anthropic.com or platform.openai.com, paste it in Settings → AI and press "Test the connection". The AI company bills you for what you use; smaller models cost less.

= What does the AI see? =

Only when someone on your team presses "Draft with AI", "Rewrite", "Summarize" or "Translate". For a draft: the last messages of that conversation (never private notes), the customer's name, orders and earlier requests, the best matching parts of your help articles and saved replies, with email addresses removed. For a rewrite: only the text in the reply box. For a summary: the last messages of that conversation, including your team's private notes, with email addresses removed. For a translation: only the one message, or the text in the reply box. Nothing is sent in the background.

= Something does not work. What should I do? =

Open Mello Desk → Quick setup: it checks support email, sending, receiving and background jobs live and says what to fix. Settings → Tools → Problem log lists the last problems Mello Desk hit in the background (an email that could not be fetched or sent, a failed job), in plain words. WordPress's Tools → Site Health shows the same checks. If you still need help, press "Copy system info" (Quick setup or Settings → Tools) and paste it in your support request: it has everything needed and no passwords or keys.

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

**AI services: Anthropic (Claude) and OpenAI** (only if you add your own key under Settings → AI, and only the one you choose). When someone on your team presses "Test the connection", "Draft with AI", "Rewrite", "Summarize" or "Translate", the site sends the request to that service with your key: for a draft, the last messages of the conversation (not private notes), the customer's name, orders and earlier requests, matching help articles and saved replies, with email addresses removed; for a rewrite, only the text in the reply box; for a summary, the last messages of the conversation including private notes, with email addresses removed; for a translation, only that one message or the text in the reply box. The answer is shown in the reply box and nothing is sent to the customer until a person presses Send. Nothing is sent in the background.

* Anthropic – api.anthropic.com – [Terms](https://www.anthropic.com/legal/commercial-terms), [Privacy](https://www.anthropic.com/legal/privacy)
* OpenAI – api.openai.com – [Terms](https://openai.com/policies/services-agreement/), [Privacy](https://openai.com/policies/privacy-policy/)

**Gravatar** (off by default; only if you turn on Settings → Live chat & widget → "Show Gravatar photos"). Pictures of customers and teammates in the inbox, and of the team in the help widget, are then loaded from gravatar.com, which receives a hash of each person's email address. With it off, everyone is shown with their initials and nothing is sent. [Terms](https://wordpress.com/tos/), [Privacy](https://automattic.com/privacy/)

== Privacy ==

Conversations and customers are stored in your WordPress database, and files in `uploads/mellodesk/`. Replies you send by email go through the email service you choose (see External services). Gravatar photos are off unless you turn them on. AI is off unless you add your own key; with a key, a conversation's text goes to the AI service you chose only when a person presses "Draft with AI", "Rewrite", "Summarize" or "Translate" (see External services). Mello Desk adds its data to Tools → Export Personal Data and Tools → Erase Personal Data, and suggests text for your privacy policy (Settings → Privacy). The chat widget keeps a small key in the visitor's browser (local storage) so the conversation continues on the next page; it sets no cookies.

== Screenshots ==

1. The shared inbox.
2. A conversation with the customer's orders in the sidebar.
3. The help button and live chat on your site.
4. Track my order in the widget.
5. Connecting the support mailbox.
6. Reports.

== Changelog ==

= 1.3.0 =
* New: "Summarize" in a conversation sums it up in a few lines for the team, with "Keep as note" and Copy. Needs your AI key; nothing is sent to the customer.
* New: "Translate" under every customer message shows it in your language, and the reply box can translate your answer into the customer's language. Nothing is saved or sent until you press Send.
* New: AI drafts and the help center search now find the right section of a help article or saved reply, with synonyms and word forms, and update the moment you save an article.
* New: Tools → Site Health shows Mello Desk's checks (background jobs, mailbox, sending, saved passwords, blocked REST API, memory) and an Info section. "Copy system info" copies everything a support request needs, without passwords or keys.
* New: Settings → Tools → Problem log keeps the last 200 problems Mello Desk hit in the background (an email that could not be fetched or sent, a failed job), with passwords and keys hidden.
* New: when the WordPress security keys change (site move, backup restore, security plugin), Mello Desk now says which saved password or key can no longer be read and how to fix it, instead of a puzzling login error.
* Deleting the plugin now keeps your conversations, customers and settings, so a reinstall brings everything back. To remove everything, turn on Settings → Tools → "Delete all MelloDesk data when the plugin is deleted" first.
* Faster: the inbox, live chat and search stay quick with 100,000 conversations and a million messages (lists about 10 times faster, search about 8 times faster). Paging shows "51–100 of 523" and keeps your page when you come back from a conversation.

= 1.2.0 =
* New: "Draft with AI" writes a first reply from the conversation, your help articles, saved replies and the customer's orders. You check it and press Send yourself; AI never sends anything.
* New: "Rewrite" in the reply box fixes spelling and grammar or makes a reply clearer, friendlier, more formal or shorter, with "Undo rewrite".
* New: Settings → AI. Use your own Claude (Anthropic) or OpenAI key, with a connection test. The key is stored encrypted and never shown again. AI stays off until you add a key.
* New: when background jobs run late (few visitors, or WP-Cron turned off), Quick setup and Settings → Tools show copy-and-paste steps to run them from your hosting control panel (cPanel, hPanel, Plesk) or an online cron service.
* New: simpler mailbox setup in three steps (address, password, test email). Mello recognises where your email is hosted (Google Workspace, Microsoft 365, Zoho, Hostinger or your web hosting) and shows only the 2-3 steps for that provider, with direct links. If it guesses wrong, pick the right one from a list.
* New: one "Connect" button. Mello finds the right mail server and port by itself, and saves only settings that really work. If something is wrong, it says what in plain words and how to fix it.
* After connecting: a big "Send a test email" button and a short summary of what customers see (From, Sent through, Signature) with Edit. Rarely used options (other sending services, webhook, alerts) are folded under "Advanced".
* Old email problems no longer stay on screen: they show when they happened, have a Dismiss button, disappear after a new setup and clear by themselves once email works again.
* Gmail: the app-password form now shows first, so Gmail works without creating a Google app. "Connect Google" shows only when your own Google app is set up.
* If one screen of Mello Desk hits a problem, only that screen shows a message with Reload and Back to the Inbox; the rest keeps working. The help widget can never break a store page.
* A conversation that a teammate deleted or merged while you had it open now says so and takes you back to the list.
* Fix: sites whose wp-config.php has no AUTH_KEY no longer get an error on Mello Desk's signed links.
* New name on WordPress.org: "MelloDesk – AI Support: Live Chat, Tickets & Help Desk for WooCommerce".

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

= 1.3.0 =
AI summaries and translation, a much faster inbox and search on big stores, Site Health checks with a problem log, and deleting the plugin now keeps your data.

= 1.2.0 =
AI reply drafts and rewrites with your own Claude or OpenAI key, a much simpler mailbox setup with one Connect button, and help for sites where background jobs run late.

= 1.1.0 =
Quick setup checklist and a support form you can build yourself.

= 1.0.0 =
First release.
