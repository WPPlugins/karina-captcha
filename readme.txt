=== Karina Captcha ===
Contributors: mohsenhasanpour
Tags: captcha, anti-spam, security, woocommerce, contact form 7
Requires at least: 5.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Interactive captcha for your forms: four challenge styles, pointer-movement analysis and one-time tokens, verified by the Karina Captcha API.

== Description ==

Karina Captcha ships four interactive captcha styles:

1. **Drag-and-Drop Range Slider** - drag a handle to a randomly placed target.
2. **Puzzle Piece Slider** - slide a missing piece into a randomly placed slot.
3. **Color-Matching Geometric Shapes** - pick every shape that matches the requested color.
4. **Classic Text/Numeric Captcha** - type the distorted alphanumeric code.

Challenges are created and answers are judged by the Karina Captcha service on karinaco.net, so the solution never exists on your site. Each challenge is protected by:

* a single-use token that belongs to your API key (default 2 minute lifetime),
* full mouse-trajectory recording and statistical validation,
* a CSS-hidden honeypot field.

It integrates out-of-the-box with WordPress core forms (login, register, lost password, comments), WooCommerce (login, register, checkout, lost password), Contact Form 7, Gravity Forms, WPForms, wpDiscuz and Digits. Each form can use its own captcha style (for example Puzzle on the login form and Slider on comments). A `[karina_captcha]` shortcode is available for custom forms.

= Fast by design =

* Pages render without calling the service: the visitor's browser loads a challenge (through your site) only when they start using the form.
* A form submission costs one short server-to-server request.
* Empty answers, filled honeypots and over-eager clients are refused on your server, without a request.

= Tokens =

Showing a challenge is free. Each checked challenge costs 1 token of your karinaco.net balance, whether the answer is right or wrong. Checking it again before the form is submitted (the shapes "Confirm" button, comment pre-validation) is free. Unknown or expired challenges are never charged.

== External services ==

This plugin relies on the Karina Captcha API operated by karinaco.net. It does not work without it: without an API key, it protects no form.

* **What it is used for:** creating captcha challenges and checking visitors' answers.
* **When data is sent:** when a visitor starts using a protected form (a challenge is requested), and when such a form, the shapes "Confirm" button or the comment pre-check is submitted (the answer is checked). An administrator clicking **Test connection** also requests one challenge. Nothing is sent on plain page views, and nothing at all until you save an API key.
* **What is sent:** your API key; the captcha style, language and lifetime; the visitor's IP address (for the service's per-visitor rate limit); the challenge token, the visitor's answer and the recorded pointer movement (coordinates and timings over the captcha) when an answer is checked; your site's address in the User-Agent header. No form content (names, e-mails, messages, passwords) is ever sent.
* **Service provider:** karinaco.net - [Terms of service](https://karinaco.net/terms), [Privacy policy](https://karinaco.net/privacy).

== Installation ==

1. Upload the `karina-captcha` directory to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu.
3. Sign up at [karinaco.net](https://karinaco.net/register) and create an API key.
4. Paste the key under **Settings > Karina Captcha > General** and click **Test connection**.
5. Turn on the forms you want to protect on the **Integrations** tab.

== Frequently Asked Questions ==

= What happens when the service is unreachable or my tokens run out? =
You choose on the General tab. By default forms keep accepting submissions (without a captcha) until the service is back, so nobody is locked out of the login form; you can choose to reject submissions instead. Either way, a notice on the Dashboard tells you what went wrong.

= Does my API key reach visitors' browsers? =
No. Browsers only talk to your site; your server talks to the API.

= How do I add the captcha to my own form? =
Drop `[karina_captcha]` anywhere inside your `<form>` markup, then verify on submit with:

`\CaptchaPress\Controllers\CaptchaController::verify_request();`

= Does it work with LiteSpeed Cache, WP Rocket and other page caches? =
Yes. Widgets are rendered empty and each visitor's browser loads its own challenge when they start using the form, so a cached page never carries a stale challenge. Expired nonces in cached pages are renewed automatically. Nothing needs to be excluded from the cache.

= Does the widget link to your site? =
Not unless you opt in. The small "Karina Captcha" label on the widget is plain text by default; turn on **Style > Widget appearance > Link the Karina Captcha label to the product page** to make it a link.

= Does it store anything about visitors? =
It sets no cookies. It keeps short-lived transients only: rate-limit counters keyed by a hash of the visitor's IP (deleted after a minute by default), and, when a comment is refused for a wrong captcha on a page without JavaScript, the typed comment and name/e-mail/URL for 10 minutes so the form can be refilled. See "External services" for what is sent to the API.

== Credits ==

* [Vazirmatn](https://github.com/rastikerdar/vazirmatn) and [Parastoo](https://github.com/rastikerdar/parastoo-font) fonts by Saber Rastikerdar, SIL Open Font License 1.1 (see `OFL.txt` in each font folder).
* Yekan Bakh font (settings screen only) by Reza Bakhtiarifard, published by [FontIran](https://fontiran.com), included under the plugin author's license.

== Screenshots ==

1. The four captcha styles: slider, puzzle, shapes and text.
2. Puzzle captcha on the WordPress login form.
3. General settings: API connection, tokens left and service status.
4. Style settings: color mode, robot icon and font.
5. Integrations: turn the captcha on per form, each with its own style.

== Changelog ==

= 2.0.0 =
* New: redesigned settings screen: side navigation, an overview with tokens left and protected forms, live service status, and switches for every option.
* Renamed from CaptchaPress to Karina Captcha (slug `karina-captcha`). Saved settings, hooks and the `[captchapress]` shortcode keep working.
* New: the captcha is now a service. Challenges are created and answers are checked by the Karina Captcha API on karinaco.net; the solution never exists on your site. Requires an API key (General tab).
* New: "Test connection" button, with the number of tokens left.
* New: "When the service is unavailable" option: accept submissions (default) or reject them.
* New: Dashboard notices when the API key is missing or rejected, or tokens run out.
* Improved: pages no longer create a challenge while rendering; the browser loads one when the visitor starts using the form. Faster pages, and always page-cache safe (the "Page-cache compatibility" option is gone).
* Improved: empty answers and filled honeypots are refused locally without spending a token.
* Fix: the hidden honeypot no longer widens right-to-left pages on phones.
* Removed: the "Minimum trajectory points" option (the service applies the trajectory checks).
* Changed: the Karina Captcha label on the widget is no longer a link unless you opt in (Style tab).
* Changed: challenge markup received from the service is filtered to a strict list of HTML/SVG elements before it reaches the page.
* Removed: the generic `[custom_recaptcha]` shortcode alias. Use `[karina_captcha]`.
* Removed: the Dana, IRANSansX and Yekan fonts, and Yekan Bakh as a widget font. Vazirmatn and Parastoo remain; sites that used a removed font fall back to the theme font.

= 1.1.1 =
* New: "Disable widget copyright link" option (Style tab) shows the Karina Captcha label as plain text.
* New: full wpDiscuz integration.
* New: "Page-cache compatibility" option (General tab).
* Fix: comment form rejected correct answers on cached pages.

= 1.1.0 =
* New: choose a different captcha style for each form.
* New: WPForms (Lite and Pro) integration.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 2.0.0 =
Karina Captcha (formerly CaptchaPress) verifies captchas through the Karina Captcha API. Add your karinaco.net API key under Settings > Karina Captcha - until then no form is protected.
