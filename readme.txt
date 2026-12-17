=== Tersora – AI Post Summaries ===
Contributors: alithewpdev
Tags: ai, summary, tldr, summarize, artificial intelligence
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-generated TL;DR summaries for your posts, shown inline or behind a "TL;DR" button. Built on the WordPress AI Client.

== Description ==

Tersora adds a short, AI-generated summary (TL;DR) to your posts. You generate it in the editor, check and edit it, and Tersora shows it to visitors either as a summary box or behind a "TL;DR" button.

Tersora uses the AI Client built into WordPress 7.0, so it works with whichever AI provider your site has connected under **Settings → Connectors** (for example Anthropic, Google or OpenAI). The plugin never asks for or stores API keys.

**Summaries are generated in the admin, never by visitors.** The summary is saved with the post and the front end only displays it. Visitors never trigger an AI request, so there is no per-view cost and no slowdown.

= Features =

* **Generate in the editor.** An "AI Summary (TL;DR)" panel in the editor's right-hand sidebar (Post settings), or an "AI Summary (TL;DR)" box in the classic editor. Both have a Generate / Regenerate button. Edit the result before publishing, or write your own.
* **Two display modes.** An always-visible summary box, or a "TL;DR" button that reveals the summary (accessible disclosure pattern with `aria-expanded`, works with the keyboard).
* **Placement.** Before the content (right after the title), after the content, or manual: place it yourself with the **TL;DR Summary block** (great in block themes, e.g. under the Post Title block) or the `[ali_tldr_summary]` shortcode.
* **Styling without code.** Text color, background, font style, weight, size and family for the summary; colors (normal and hover/focus), border radius, padding, alignment and labels for the button. Live preview and a color-contrast warning on the settings page.
* **Length and format.** Short (about 30 words), medium (about 60) or long (about 100), as a paragraph or a bullet list. Short posts automatically get a shorter summary, so it is never longer than about a third of the post.
* **Auto-generate (optional).** Choose **Off**, **Generate when publishing** (only posts without a summary), or **Generate when publishing and when content changes**. It runs in the background, so saving stays fast, and summaries you wrote or edited yourself are never replaced.
* **"Content changed" hint.** The editor tells you when the post changed after the summary was generated.
* **Abilities API.** `tersora/summarize-post` and `tersora/get-summary` are registered as abilities, so they can be used from PHP, JavaScript, the REST API and AI agents (via the MCP Adapter).
* **Lightweight.** One small stylesheet using CSS custom properties, and about 30 lines of vanilla JavaScript loaded only for the TL;DR button, only on posts that show a summary. No jQuery and no web fonts on the front end.

= Privacy and external services =

Tersora makes no external requests of its own and does no tracking.

When an editor clicks **Generate** (or when auto-generate runs), the post's title and text (up to 12,000 characters) are sent to the AI provider your site has connected in **Settings → Connectors**, through the WordPress AI Client. That provider's terms of service and privacy policy apply. Nothing is sent when visitors view your posts.

Site owners can block all AI requests with the core `wp_ai_client_prevent_prompt` filter; Tersora then disables generation and shows a notice.

== Installation ==

1. Install and activate Tersora.
2. Install an AI provider plugin and connect it under **Settings → Connectors**.
3. Choose display mode, placement and styles under **Settings → Tersora**.
4. Edit a post and click **Generate summary** in the **AI Summary (TL;DR)** panel of the right-hand sidebar (or set **Auto-generate summary** and just publish). Review the text and update the post.

== Frequently Asked Questions ==

= Do I need an API key? =

Not for Tersora. Keys are managed by WordPress itself under Settings → Connectors. Tersora only uses the provider you connected there.

= Does it cost money each time a visitor reads a post? =

No. The summary is created once, in the admin, and saved with the post. Visitors only see the saved text.

= The Generate button is disabled. =

No AI provider is connected, or AI has been disabled on the site. Administrators see a link to Settings → Connectors in the AI Summary (TL;DR) panel.

= I can't see the AI Summary (TL;DR) panel in the editor. =

It is in the right-hand sidebar, on the **Post** tab. If the sidebar is closed, click the **Settings** button (the square icon next to Save/Update) to open it. The panel only appears on post types enabled under Settings → Tersora, and can be turned off and on under the editor's Options menu (⋮) → Preferences → Panels.

= Can I edit the summary? =

Yes. The summary is a normal text field. Lines starting with "- " are shown to visitors as a bulleted list.

= How do I place the summary somewhere specific? =

Set **Placement** to **Manual**, then add the **TL;DR Summary** block (block themes: in the Single Posts template, for example below the Post Title block) or the `[ali_tldr_summary]` shortcode. Use `[ali_tldr_summary id="123"]` to show another post's summary.

= Can summaries be created automatically? =

Yes. Under Settings → Tersora, set **Auto-generate summary**:

* **Off** – you generate summaries yourself with the Generate button.
* **Generate when publishing (if summary is missing)** – a summary is made when you publish or update a post that has none. An existing summary is never changed.
* **Generate when publishing and when content changes** – as above, and the summary is made again when you update a published post whose title or text changed. Changes to formatting, blocks, images or categories don't count.

Either way it runs in the background after you save. If you write or edit a summary yourself, Tersora never replaces it; click **Regenerate** to hand it back to AI. Each generation is one request to your AI provider. Drafts and autosaves never trigger it.

= How do I hide the summary on one post? =

Tick "Hide summary on this post" in the AI Summary (TL;DR) panel and update the post.

= Can I translate Tersora, or use it on a multilingual site? =

Yes. All texts are translatable (text domain `tersora`, template in `languages/tersora.pot`). On multilingual sites with WPML or Polylang, each translation gets its own summary: a new translation starts empty, and Generate (or auto-generate) writes the summary in that post's language. The TL;DR labels from Settings → Tersora can be translated as strings.

= Can I choose the AI model? =

By default Tersora uses a small, fast model from your provider (a short summary doesn't need a large one). If a model is busy, out of quota or retired, it tries the next one and remembers the one that works. Developers can set preferences with the `ali_tldr_model_preferences` filter (see Developers in the Details tab); unknown models are ignored.

== Developers ==

Tersora is developed in the open on GitHub: [github.com/alithedvlpr/Tersora](https://github.com/alithedvlpr/Tersora). Bug reports and pull requests are welcome there.

= Hooks =

* `ali_tldr_system_instruction` (filter) – the instruction sent to the AI. Args: `$instruction`, `$settings`.
* `ali_tldr_model_preferences` (filter) – preferred model IDs, best first. Default: empty.
* `ali_tldr_summary_html` (filter) – the summary HTML. Args: `$html`, `$post_id`.
* `ali_tldr_summary_generated` (action) – after a summary is saved. Args: `$post_id`, `$summary`.
* `ali_tldr_generate_summary( $post_id )` – generate and save a summary from PHP.

= Abilities =

* `tersora/summarize-post` – input `{ "post_id": 123 }`, returns the saved summary. REST: `POST /wp-json/wp-abilities/v1/abilities/tersora/summarize-post/run`.
* `tersora/get-summary` – read-only; returns `summary`, `generated_at`, `hidden`, `stale`. REST: `GET …/tersora/get-summary/run?input[post_id]=123`.

Both require permission to edit the post.

== Screenshots ==

1. The TL;DR button on a post, collapsed and expanded.
2. Inline summary box shown right after the title.
3. The AI Summary (TL;DR) panel in the block editor's right-hand sidebar.
4. Settings → Tersora: summary and button styles with live preview.
5. The TL;DR Summary block placed under the Post Title block in a block theme template.

== Changelog ==

= 0.1.1 =
* Fix: when the AI provider picks a model that has been retired or is not available to your account (for example a "404 Not Found" or "model is no longer available" error), Tersora now tries the provider's other models (smaller, cheaper ones first) and remembers the one that works.
* Fix: summaries from "thinking" models (for example Gemini Flash) were cut off after a few words. Tersora now leaves room for the model's reasoning, asks once more if an answer is still cut off, and never saves a cut-off summary.
* Fix: when a model is busy ("high demand", 503), too slow or out of quota, Tersora tries the provider's other models instead of failing. Small, fast models are tried first, a model that fails is skipped for 15 minutes (30 days if it was retired), and the model that worked is tried first next time. One generation never takes more than about 50 seconds.
* New: while a summary is being generated, the editor shows what is happening, for example "Asking gemini-3.5-flash-lite for a summary…" or "… is busy right now. Trying …".
* New: errors are explained in plain words (busy model, usage limit or quota, wrong API key, no credit, no answer in time, safety filter), followed by the provider's own message.
* New: when a short post gets a shorter summary than the length setting asks for, the editor says why.
* Fix: a post title repeated by the AI at the start of the summary is removed.

= 0.1.0 =
* First release: AI Summary (TL;DR) panel in the editor sidebar, inline and button display, placements, shortcode, block, styling settings, auto-generate (off, on publish, or on publish and content changes), Abilities API.

== Upgrade Notice ==

= 0.1.1 =
Fixes summaries failing or cut off with some AI models (retired, busy or "thinking" models).

= 0.1.0 =
First release.
