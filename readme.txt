=== Authyo OTP for Bit Form ===
Contributors: konceptwise
Tags: otp verification, bit form, sms otp, email otp, spam protection
Requires at least: 6.5
Tested up to: 7.1
Stable tag: 1.0.0
Requires PHP: 7.4
Requires Plugins: bit-form
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Stop spam and verify real users - add Email, SMS, WhatsApp, or Voice OTP verification to any Bit Form form in minutes.

== Description ==

**Are fake submissions flooding your Bit Form forms? Is spam eating up your leads?**

Authyo OTP for Bit Form adds a One-Time Password (OTP) verification step to your Bit Form forms, so a visitor must prove they control the email address or phone number they enter before the form is accepted.

Whether you're running a contact form, registration form, lead generation page, or booking form, the plugin checks on the server that the email or phone number being submitted is the one that was verified.

**By default, a form with a native Email or Phone field is only accepted once that value has been verified.** There are two situations where a form is deliberately accepted without a verified value, and you control or can see both:
- If you switch on **Skip Verification** for a channel, visitors can skip verification for that channel.
- If your Authyo wallet balance runs out, OTP checks are bypassed so genuine leads are not lost, and the site administrator is notified.

OTP verification reduces fake sign-ups and makes junk submissions harder; it does not stop every kind of spam.

== Who Is This Plugin For? ==

- **Business owners** tired of fake leads from contact forms
- **Developers** who need secure, verified form submissions for clients
- **Marketers** who want a clean, verified leads database
- **Agencies** managing multiple WordPress sites built with Bit Form

== How It Works ==

1. A visitor fills out your Bit Form form's native Email or Phone field
2. A Send OTP button appears automatically next to that field
3. They receive a One-Time Password via Email, SMS, WhatsApp, or Voice Call
4. They enter the OTP to verify their identity
5. Only after successful verification can they submit the form (unless you have enabled the optional Skip Verification setting for that channel, or your Authyo wallet balance is exhausted - see "Smart Fallback" below)

The OTP panel is added to the field by the plugin; you do not add any extra field or shortcode.

== Key Features ==

**Multiple Verification Channels**
Give your users flexibility with four OTP delivery options:
- Email OTP - fast and universally accessible
- SMS OTP - instant delivery to any mobile number worldwide
- WhatsApp OTP - perfect for audiences active on WhatsApp
- Voice Call OTP - ideal for users with accessibility needs. **Note: Voice Call OTP currently works only on Indian phone numbers.**

**Works With Any Form, Automatically - With Per-Form Control**
Configure your Authyo settings once. From then on, every Bit Form form with a native Email and/or Phone field is protected automatically - no separate widget to drag in, no shortcodes. Need to turn OTP off for one specific form (while building or testing it, or because that form doesn't need verification)? The Forms tab lets you switch OTP on/off per form, without touching your site-wide settings.

**No Extra Fields to Add**
This plugin enhances the native Email and Phone fields your form already has - just build your form as usual in the Bit Form editor. OTP verification appears on its own.

**Guided Setup Tour & Checklist**
A built-in step-by-step tour walks you through creating your Authyo account, adding your keys, choosing channels and OTP options, and switching OTP on or off per form. A setup checklist on the General tab shows what is done and what is left. Close the tour at any time and restart it with the "Take the tour" button.

**Visitor Channel Choice**
Optionally let visitors pick their preferred verification method (SMS, WhatsApp, or Voice) right on the form - improving completion rates and user satisfaction.

**Smart Fallback Protection (No Lead Loss)**
If your Authyo wallet balance runs out, Authyo reports this to the plugin when an OTP is requested and the field is marked as verified automatically, so the visitor can still submit the form. This intentional fallback ensures you never lose a genuine lead because of an exhausted balance, and the site admin is notified by email (at most once per hour) so the balance can be topped up. Note that this applies only when Authyo answers the request: if the Authyo service cannot be reached at all, the visitor sees an error and can try again - the form is not submitted without verification.

**Strong, Standards-Based Security**
- API credentials are stored encrypted (AES-256-CBC via the PHP OpenSSL extension, which virtually every host provides; keyed from your site's own WordPress security salts, so they are unreadable from a database backup alone), with automatic detection if those salts are changed
- Rate limiting on OTP send and verify endpoints
- Server-side verification enforced independently of the visitor's browser - it is not bypassed by disabling JavaScript
- OTP format validation before every API call

**Global Phone Coverage**
The list of countries Authyo can deliver to is downloaded from Authyo when you save your credentials, stored on your site and refreshed automatically once a week. Show all countries, a selected group, or a single country - perfect for region-specific forms.

**Skip Verification Option**
Need flexibility? Enable the per-channel skip option and a "Skip Verification" button is shown to visitors on that channel's OTP panel, letting them submit the form without completing OTP verification. Use it for forms where verification is encouraged but not mandatory.

**Per-Form Enable/Disable**
Turn OTP verification off for individual forms from the Forms tab - handy while you're still building or testing a form, or for a form that doesn't need verification. Every other form keeps working as configured; a form with no explicit setting stays OTP-enabled by default.

== Why Verified Leads Matter ==

Every fake submission wastes your time, pollutes your CRM, and skews your analytics. With Authyo OTP verification:

- Your leads list stays clean and actionable
- Your sales team follows up with real contacts only
- Your email campaigns reach real inboxes
- Your conversion data reflects genuine user interest

Verified contact details = higher ROI on every form you run.

== External Services ==

This plugin relies on the **Authyo API** to send One-Time Passwords via Email, SMS, WhatsApp, and Voice calls.

This plugin sends the visitor's email address and/or phone number to the Authyo API (app.authyo.io) to generate and verify one-time passcodes. The Authyo service is required for the plugin to work: without an Authyo account and API keys no OTP is sent and the plugin stays inactive.

- **Service Name:** Authyo
- **Service URL:** https://authyo.io/
- **API Host:** https://app.authyo.io/ (endpoints used: `/api/v1/auth/sendotp`, `/api/v1/auth/verifyotp`, `/api/v1/user/getcountrylist`)
- **Privacy Policy:** https://authyo.io/privacy-policy/
- **Terms of Service:** https://authyo.io/terms-service/

**Data Sent:** Phone number (for SMS/WhatsApp/Voice OTP) and/or email address (for Email OTP); the OTP length, expiry, and delivery channel when requesting a code; the code the visitor enters when verifying it; and this site's domain (for account attribution). Every request also carries the Client ID and Client Secret you entered in the plugin settings, so Authyo can authenticate your account.

**Why:** To deliver the One-Time Password to the user for identity verification, and to load the list of countries Authyo supports for phone verification (used for the country selector next to phone fields).

**When:** Nothing is sent to Authyo until an administrator has entered and saved Authyo API credentials in the plugin settings. After that: the OTP send and verify endpoints are called only when a visitor actively requests or verifies a one-time code on a form protected by Authyo. The country-list endpoint is called on exactly three explicit triggers - once when credentials are saved, when an administrator clicks the Refresh button on the Verification Methods tab, and by a weekly scheduled (WP-Cron) refresh. It is never called from a visitor's page view, and never as a side effect of simply opening a WordPress admin screen. No OTP content or form submission data is stored by this plugin - verified submissions are handled entirely by Bit Form's own storage.

**Data processed locally (not sent to Authyo):** To rate-limit OTP requests and to link a completed verification to the visitor's form submission, the plugin temporarily stores these on your own site, each as a salted, non-reversible hash and for at most 30 minutes: the visitor's IP address (rate limiting only), a hash of a random per-visitor secret (or the user ID for logged-in visitors), and a fingerprint of the verified email address or phone number. In the visitor's browser the plugin writes a random session token in `sessionStorage` and, when the visitor requests an OTP, one first-party cookie named `authyo_bf_vid`: a random 32-character value with no personal data, HttpOnly, lasting 30 minutes, used only to tell visitors apart so that one visitor's verification cannot be used by another visitor on the same network. For each administrator, the plugin also remembers which step of its setup tour was last reached (in WordPress user meta; no personal information) - it is removed when the plugin is deleted. A suggested paragraph covering all of this is added to Settings > Privacy > Policy Guide for your site's privacy policy.

== Company Information ==

This plugin is an add-on for Bit Form, developed and maintained by Konceptwise Digital Media Pvt. Ltd., and integrates securely with the Authyo OTP service.

Konceptwise Digital Media Pvt. Ltd. is the parent company that officially develops and maintains this plugin. Authyo is a product line developed and owned by Konceptwise Digital Media Pvt. Ltd.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/authyo-otp-for-bit-form` directory, or install directly via the WordPress Plugins screen.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. Ensure the **Bit Form** plugin is installed and active.
4. Navigate to **Authyo OTP for Bit Form** in the admin menu to enter your Client ID and Client Secret and configure global settings.
5. Build your form in Bit Form with a native **Email** and/or **Phone** field, as usual - no extra step needed. Tip: rename the field's label to "Authyo Verified Email" or similar if you'd like it to read as a dedicated verification field in the builder.
6. Visit the page containing the form - as soon as a visitor types a valid email address or phone number, an OTP panel with a Send OTP button appears automatically under the field.

== Frequently Asked Questions ==

= Do I need an Authyo account to use this plugin? =
Yes. You need a free Authyo account and a Client ID / Client Secret pair to send OTPs via Email, SMS, WhatsApp, or Voice Call. Visit https://app.authyo.io/account/welcome to create your account and get started.

= Do I need to add a special field to my form? =
No. This plugin works with the standard Email and Phone fields Bit Form already provides - just build your form normally. Once a channel is turned on in the Authyo settings, OTP verification is active automatically on every form that has a matching field.

= When does OTP verification actually start? =
Only after an administrator has saved a valid Authyo Client ID and Client Secret in the plugin settings. Until then the plugin is completely dormant: it adds nothing to your pages, calls no external service, and every Bit Form form keeps submitting exactly as it did before the plugin was installed. The same applies if the saved credentials can no longer be read (for example after the WordPress security salts in wp-config.php are changed) - forms keep working without OTP, and a warning is shown in the WordPress admin asking you to re-enter the credentials.

= Can I turn OTP off for a specific form? =
Yes. The Forms tab lists every Bit Form form with an on/off switch, so you can disable OTP for an individual form - useful while building or testing it - without affecting any other form or your site-wide channel settings. Forms default to OTP-enabled until you switch one off.

= What happens if my Authyo wallet balance runs out? =
The plugin includes a smart fallback: when a visitor requests an OTP and Authyo reports that your wallet balance is exhausted, the field is automatically marked as verified so genuine users are not blocked, and the site admin receives an email alert (at most one per hour) until the balance is topped up. This is an intentional safety mechanism to prevent lead loss. It only applies when Authyo answers the request - if the service cannot be reached at all, the visitor is shown an error and can retry, and the form is not submitted unverified.

= Can I let users choose how they receive their OTP? =
Yes. The plugin includes a "Visitor Choice" option that lets users pick their preferred OTP delivery method - SMS, WhatsApp, or Voice Call - directly on the form.

= Which OTP delivery channels are supported? =
Authyo OTP for Bit Form supports four channels: Email, SMS, WhatsApp, and Voice Call. Please note that Voice Call OTP works only on Indian phone numbers as of now. You can enable one or multiple channels site-wide from the Verification Methods tab.

= Is this plugin secure? =
It is built with the usual safeguards: API credentials are stored encrypted (AES-256-CBC via the PHP OpenSSL extension, keyed from your site's WordPress security salts), every OTP endpoint is rate limited, and a server-side verification gate is enforced independently of the visitor's browser, so it is not bypassed by disabling JavaScript. For email fields the gate also checks that the address submitted is the one that was verified; for phone fields it checks that the visitor completed verification for that form and channel. Some things worth knowing: (1) A completed verification is remembered for up to 30 minutes per visitor (a random first-party cookie for guests, or the logged-in user), form and channel, and is tied to the exact email address or phone number that was verified. Visitors who block cookies cannot complete verification, because the verification could not be matched to them. (2) Credentials are encrypted with OpenSSL; on the rare server without the OpenSSL extension they can only be Base64-encoded, which is not encryption. (3) The server-side check runs inside Bit Form's own submission validation (the bitform_filter_form_validation filter); if a Bit Form update changes its submission pipeline, this plugin shows an admin notice and, so that genuine leads are never lost, lets submissions through until the plugin is updated. No security measure is absolute, so keep WordPress, Bit Form and this plugin up to date.

= My site is behind a proxy or CDN - does rate limiting still work? =
Rate limits are tracked per visitor using the IP address WordPress sees. Most hosts and CDN integrations already pass the real visitor address through; if yours does not (every visitor appears to share the proxy's address), a developer can return the real address via the `authyo_bf_remote_ip` filter; for logged-in visitors the overall per-visitor limit is tracked by user account instead of by address.

= I use a caching plugin - do I need to do anything? =
While OTP verification is active, pages that show a Bit Form form are automatically marked as not cacheable (the standard DONOTCACHEPAGE signal that every major caching plugin honours), so the OTP panel is always served fresh. Pages without a form are not affected. One thing to remember: if you turn OTP on for a form, or enable a channel, after that page was already cached, clear your caching plugin's cache once so visitors get the updated page.

= Does the plugin store my visitors' personal data? =
No. Email addresses and phone numbers are sent to Authyo only to deliver and check the one-time code, and are never saved by this plugin. On your own site it keeps only short-lived (30 minutes maximum), salted, non-reversible hashes - of the visitor's IP address (for rate limiting), of a random per-visitor secret held in the `authyo_bf_vid` cookie, and of the verified value, so the submitted value can be matched to the one that was verified. These hashes cannot be turned back into the original data, so there is nothing for the WordPress personal-data export or erasure tools to find. Your visitors' submissions themselves are stored by Bit Form exactly as they were before this plugin was installed.

= Does the plugin support international phone numbers? =
Yes. A country selector is added next to each phone field, using the list of countries Authyo supports (downloaded from Authyo and refreshed weekly). You can display all countries, a filtered selection, or a single country - ideal for region-specific forms.

= Can I remove my saved Authyo keys? =
Yes. On the General tab, under API Credentials, click "Remove saved keys" and confirm. Your Client ID and Client Secret are deleted from your site, the downloaded country list is cleared, and OTP verification switches off on all forms until you add new keys. Your other settings are kept.

= Where can I get support? =
If you want support, you can connect with the Authyo support team by filling out the form at https://authyo.io/support/ . Visit https://authyo.io/ for documentation and tutorials.

== Changelog ==

= 1.0.0 =
* Initial release: Authyo OTP verification (Email, SMS, WhatsApp, Voice Call) for Bit Form's native Email and Phone Number fields, with the same settings screens, setup tour, country selector, OTP widget and server-side enforcement as Authyo OTP for Easy Form Builder 1.0.1.
