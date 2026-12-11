# Tersora – AI Post Summaries

Short TL;DR summaries for WordPress posts, shown inline or behind a "TL;DR" button. Built on the WordPress 7.0 **AI Client** and the **Abilities API**.

[![WordPress plugin](https://img.shields.io/wordpress/plugin/v/tersora?label=wordpress.org)](https://wordpress.org/plugins/tersora/)
![Requires WordPress 7.0+](https://img.shields.io/badge/WordPress-7.0%2B-21759b)
![Requires PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
[![License: GPL v2 or later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE.txt)

**Install it from wordpress.org:** <https://wordpress.org/plugins/tersora/>

This repository holds the plugin source together with its tests and coding-standards setup. The release on wordpress.org contains only the plugin files.

---

## How it works

Summaries are generated in the admin and saved with the post. The front end only displays the saved summary, so visitors never trigger an AI request. There's no cost per page view and no slowdown, and every summary can be checked by a person before it goes live.

```
Editor clicks "Generate"  ──►  REST route (edit_post permission)
                                   │
                                   ▼
                          Ability: tersora/summarize-post
                                   │
                                   ▼
                          wp_ai_client_prompt()  ──►  the site's connected AI provider
                                   │
                                   ▼
                          Saved to post meta (_ali_tldr_summary)
                                   │
Visitor views the post  ◄──  the_content filter, block or shortcode shows it
```

Tersora uses whichever AI provider the site has connected under **Settings → Connectors**. It never asks for or stores API keys.

## Features

- **Generate in the editor.** An "AI Summary (TL;DR)" panel in the block editor sidebar, or a meta box in the classic editor. Use Generate or Regenerate, edit the result, or write your own.
- **Two display modes.** An always-visible summary box, or a TL;DR button that reveals the summary. The button follows the accessible disclosure pattern (`aria-expanded`) and works with the keyboard.
- **Placement.** Before the content (right after the title), after the content, or manual with the **TL;DR Summary block** or the `[ali_tldr_summary]` shortcode.
- **Styling without code.** Colors, font style, weight, size and family for the summary. Normal and hover/focus colors, radius, padding, alignment and labels for the button. The settings page has a live preview and a color-contrast warning.
- **Length and format.** Short, medium or long, as a paragraph or a bullet list. Short posts automatically get a shorter summary.
- **Auto-generate (optional).** Off, on publish, or on publish and when content changes. It runs in the background through WP-Cron and never replaces a summary someone wrote or edited by hand.
- **Abilities API.** `tersora/summarize-post` and `tersora/get-summary` can be called from PHP, JavaScript, REST and AI agents through the MCP Adapter.
- **Lightweight front end.** One stylesheet using CSS custom properties, and about 30 lines of vanilla JavaScript, loaded only on posts that show a summary. No jQuery and no web fonts.

## Requirements

- WordPress 7.0 or later
- PHP 7.4 or later
- An AI provider plugin connected under **Settings → Connectors**

## Project structure

```
tersora.php              Plugin header, constants, bootstrap
uninstall.php            Removes options and post meta
includes/
  class-plugin.php       Wires the hooks
  class-settings.php     Settings API page and sanitization
  class-summarizer.php   AI Client call and prompt
  class-abilities.php    Abilities API registration
  class-rest.php         REST routes for the editor
  class-meta-box.php     Classic editor meta box and post meta
  class-auto-generate.php Background generation on publish/update
  class-frontend.php     the_content filter, shortcode, CSS variables
  functions.php          Public helper functions
blocks/summary/          Dynamic TL;DR Summary block
assets/css, assets/js    Front-end, admin and editor assets (no build step)
languages/               Translation template (tersora.pot)
tests/                   PHPUnit tests
```

## Development

The plugin itself needs no build step. The tooling below is for tests and code checks only.

**You need:** Node.js, and Docker for `wp-env`.

Clone into a folder named `tersora` (lowercase), because the test commands use that path:

```bash
git clone https://github.com/alithedvlpr/Tersora.git tersora
cd tersora
npm install
npm run env:start          # starts a local WordPress in Docker
npm run composer install   # installs PHPUnit and the coding standards
```

| Command | What it does |
|---|---|
| `npm run test:php` | Runs the PHPUnit tests |
| `npm run lint:php` | Checks PHP against the WordPress Coding Standards |
| `npm run lint:js` | Lints the JavaScript |
| `npm run lint:css` | Lints the CSS |
| `npm run make-pot` | Regenerates `languages/tersora.pot` |
| `npm run env:stop` | Stops the local WordPress |

The tests never call a real AI provider. They use the core `wp_ai_client_prevent_prompt` filter and fake responses, so they cost nothing to run.

Files listed in `.distignore` (tests, tooling and config) are left out of the wordpress.org release.

## For developers

**Filters and actions**

| Hook | Type | Purpose |
|---|---|---|
| `ali_tldr_system_instruction` | filter | The instruction sent to the AI. Args: `$instruction`, `$settings` |
| `ali_tldr_model_preferences` | filter | Preferred model IDs, best first. Default: empty |
| `ali_tldr_summary_html` | filter | The summary HTML. Args: `$html`, `$post_id` |
| `ali_tldr_summary_generated` | action | After a summary is saved. Args: `$post_id`, `$summary` |

Generate and save a summary from PHP with `ali_tldr_generate_summary( $post_id )`.

**Abilities**

- `tersora/summarize-post` takes `{ "post_id": 123 }` and returns the saved summary.
  REST: `POST /wp-json/wp-abilities/v1/abilities/tersora/summarize-post/run`
- `tersora/get-summary` is read-only and returns `summary`, `generated_at`, `hidden` and `stale`.
  REST: `GET /wp-json/wp-abilities/v1/abilities/tersora/get-summary/run?input[post_id]=123`

Both need permission to edit the post.

## Privacy

Tersora makes no external requests of its own and does no tracking. When an editor generates a summary, or auto-generate runs, the post's title and text (up to 12,000 characters) go to the AI provider connected in Settings → Connectors, through the WordPress AI Client. Nothing is sent when visitors view a post.

## License

[GPL-2.0-or-later](LICENSE.txt)
