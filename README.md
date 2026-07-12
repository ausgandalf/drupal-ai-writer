# AI Writer

An OpenAI-powered writing assistant for Drupal 10/11. It adds an **AI Writer**
panel to node add/edit forms: type an instruction such as _"Write a 300-word
news article about the recent slap-fight result between Maharabali and
Blahblah"_, click **Generate draft**, and the returned HTML is dropped straight
into the body CKEditor 5 editor.

---

## Table of contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [The API key](#the-api-key)
  - [Resolution order](#resolution-order)
  - [Where to set the environment variable](#where-to-set-the-environment-variable)
- [Permissions](#permissions)
- [How it works](#how-it-works)
- [File layout](#file-layout)
- [Testing](#testing)
- [Security notes](#security-notes)
- [Troubleshooting](#troubleshooting)

---

## Features

- **Config page** at **Administration → Configuration → Content authoring →
  AI Writer** (`/admin/config/content/ai-writer`) for the OpenAI API key, model,
  system prompt, and generation parameters (max tokens, temperature).
- **AI Writer panel** on every content type's add/edit form, shown only to users
  with the _Use AI Writer_ permission.
- **Server-side API calls.** The OpenAI Chat Completions API is called from PHP
  — the API key is never sent to the browser.
- **Inserts into CKEditor 5.** Generated HTML is placed into the body field's
  editor (with a graceful fallback to the raw textarea if no WYSIWYG is
  attached).
- **Safe output.** Model output is passed through Drupal's XSS filter (a limited
  set of formatting tags) before it reaches the editor.
- **Env-first API key** so secrets can stay out of the database and out of
  exported configuration.
- **Unit tested** — the OpenAI client is covered by PHPUnit tests that run
  without a network call.

## Requirements

- Drupal `^10 || ^11`
- The `node` module (dependency)
- An OpenAI API key with access to a chat model (default `gpt-4o-mini`)

## Installation

1. The module lives at `web/modules/custom/ai_writer` (already in place).
2. Enable it:
   ```
   drush en ai_writer -y
   drush cr
   ```
   or via **Extend** in the admin UI.
3. Provide an API key — either set the `OPENAI_API_KEY` environment variable
   (recommended, see [The API key](#the-api-key)) or paste it on the settings
   page at `/admin/config/content/ai-writer`.
4. Grant the **Use AI Writer** permission to the roles that should see the
   assistant (e.g. Author, Editor) at `/admin/people/permissions`.

## Configuration

Settings page: `/admin/config/content/ai-writer` (requires the _Administer
AI Writer_ permission).

| Setting | Default | Notes |
| --- | --- | --- |
| **OpenAI API key** | _(empty)_ | Fallback only; the `OPENAI_API_KEY` env var wins if set. |
| **Model** | `gpt-4o-mini` | Any OpenAI chat model, e.g. `gpt-4o`, `gpt-4.1-mini`. |
| **System prompt** | _(HTML-formatting instructions)_ | Shapes every generation; this is where the "return semantic HTML" rules live. |
| **Max output tokens** | `1500` | Upper bound on the length of the generated draft. |
| **Temperature** | `0.7` | `0` = focused/deterministic, `1`+ = more creative. |

Defaults are shipped in `config/install/ai_writer.settings.yml` and validated by
`config/schema/ai_writer.schema.yml`.

## The API key

### Resolution order

The key is resolved at request time in this order:

1. **`OPENAI_API_KEY` environment variable** — takes precedence if set.
   The service reads it from `getenv()`, `$_ENV`, and `$_SERVER`, so it works
   regardless of how your host or web server exposes environment variables.
2. **Settings-page value** — the key stored in the `ai_writer.settings` config
   object, used only when no environment variable is present.

When the environment variable is active, the settings page shows a notice
explaining that the config field is being used only as a fallback.

### Where to set the environment variable

**Local development (this project uses Laragon).** Add the key to
`web/sites/default/settings.local.php`, which is git-ignored:

```php
putenv('OPENAI_API_KEY=sk-your-key-here');
```

**Pantheon (this project's host).** Pantheon has no general-purpose environment
variable UI. Use one of:

- **Pantheon Secrets** (recommended) — store the key out of git via Terminus:
  ```
  terminus secret:site:set <site-name> OPENAI_API_KEY sk-your-key-here
  ```
  Then bridge it to an env var in `web/sites/default/settings.pantheon.php`
  (this file is committed, but only reads the secret — it never contains it):
  ```php
  if (function_exists('pantheon_get_secret')) {
    putenv('OPENAI_API_KEY=' . pantheon_get_secret('OPENAI_API_KEY'));
  }
  ```
  (Requires Pantheon's Secrets integration to be enabled on the site.)
- **Config page** — simplest: just paste the key into
  `/admin/config/content/ai-writer` on each environment. The key then lives in
  the database; if you export configuration, scrub it before committing.

**Other hosts.** Most hosting "environment variables" panels set real process
env vars that land in `getenv()`/`$_ENV`/`$_SERVER`, so setting
`OPENAI_API_KEY` there is picked up automatically — nothing else to do.

## Permissions

| Permission | Description |
| --- | --- |
| **Administer AI Writer** | Manage the API key and settings. Marked as a restricted permission. |
| **Use AI Writer** | See and use the assistant on content add/edit forms. |

## How it works

1. `hook_form_node_form_alter()` (in `ai_writer.module`) adds the prompt textarea
   and **Generate draft** button to every node form, for users with the
   _Use AI Writer_ permission, and attaches the `ai_writer/assistant` library.
2. The JavaScript (`js/ai_writer.js`) fetches a CSRF session token from
   `/session/token`, then `POST`s the prompt as JSON to `/ai-writer/generate`
   with an `X-CSRF-Token` header.
3. The route (`ai_writer.generate`) is protected by the _Use AI Writer_
   permission and `_csrf_request_header_token`. `AiWriterController::generate()`
   validates the prompt and calls the `ai_writer.openai_client` service.
4. `OpenAiClient::generate()` resolves the API key, builds the Chat Completions
   payload (system prompt + user prompt, model, max tokens, temperature), and
   calls the OpenAI API with Guzzle.
5. The response is unwrapped, any Markdown code fences are stripped, and the
   controller runs the HTML through `Xss::filter()` before returning it.
6. The JS inserts the sanitized HTML into the body field's CKEditor 5 instance
   (`Drupal.CKEditor5Instances`), or the raw textarea as a fallback.

## File layout

```
ai_writer/
├── ai_writer.info.yml            Module definition
├── ai_writer.routing.yml         Settings page + AJAX generate endpoint
├── ai_writer.permissions.yml     administer / use permissions
├── ai_writer.links.menu.yml      Admin menu link
├── ai_writer.libraries.yml       JS/CSS library (ai_writer/assistant)
├── ai_writer.services.yml        Registers ai_writer.openai_client
├── ai_writer.module              Form alter + help
├── config/
│   ├── install/ai_writer.settings.yml   Default settings
│   └── schema/ai_writer.schema.yml      Config schema
├── css/ai_writer.css
├── js/ai_writer.js
├── src/
│   ├── Controller/AiWriterController.php   AJAX endpoint
│   ├── Form/AiWriterSettingsForm.php       Settings form
│   └── Service/OpenAiClient.php            OpenAI wrapper
└── tests/src/Unit/OpenAiClientTest.php     PHPUnit unit tests
```

## Testing

The OpenAI client is covered by PHPUnit unit tests that drive the real Guzzle
client through a `MockHandler` — so request building, response parsing, and
error handling are all exercised **without making a real network call**.

Run just this module's tests:

```
cd web/core
php ../../vendor/phpunit/phpunit/phpunit -c phpunit.xml.dist ../modules/custom/ai_writer
```

Or by group from anywhere:

```
php vendor/phpunit/phpunit/phpunit -c web/core/phpunit.xml.dist --group ai_writer
```

The suite covers:

- Successful generation, and that the outgoing request uses `POST`, the correct
  endpoint, a `Bearer` auth header, and the expected JSON payload.
- Stripping of Markdown code fences (` ```html … ``` `).
- A missing API key raising a clear error.
- An empty model response raising an error.
- OpenAI API errors (e.g. a `401`) being surfaced with the API's own message.
- The environment key taking precedence over the config key, and the config key
  being used when no environment variable is set.

> These tests deliberately do **not** call the real OpenAI API — that would cost
> money, require a live key, and be flaky in CI. They verify the module's logic
> given any API response.

## Security notes

- The API key is only ever used server-side; it is never added to
  `drupalSettings` or otherwise exposed to the browser.
- The generate endpoint requires the _Use AI Writer_ permission and a valid CSRF
  token.
- Model output is sanitized with `Xss::filter()` (allowing a limited set of
  formatting tags) before being returned to the editor.
- If you store the key in configuration and export that configuration, treat the
  export as sensitive. Prefer the environment variable / Pantheon Secrets on
  production.

## Troubleshooting

- **"AI Writer is not configured" notice on content forms** — no key was found.
  Set `OPENAI_API_KEY` or enter a key on the settings page, then clear cache.
- **The panel doesn't appear** — the user's role lacks the _Use AI Writer_
  permission, or the JS library didn't attach (run `drush cr`).
- **"The request to OpenAI failed"** — check the reported message; common causes
  are an invalid key, an unavailable model name, or outbound network
  restrictions on the environment.
- **Nothing inserted into the body** — confirm the target field is the body and
  uses CKEditor 5; otherwise the text is appended to the raw textarea.
