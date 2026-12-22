# kcm_contentsignals: Content Signals (robots.txt)

Adds a `Content-Signal` line to `robots.txt` (see [contentsignals.org](https://contentsignals.org/)),
declaring your preferences for three things automated systems might do with your content:

- `ai-train` - may AI companies use this content to train their models?
- `search` - may search engines index this content? (almost always "yes")
- `ai-input` - may an AI assistant (ChatGPT, Claude, a shopping agent, ...) use this content live, to answer
  a user's question?

This is not part of the robots.txt standard and is not honoured by every crawler - treat it the same way the
standard itself says to treat `Disallow`: a signal of intent, not an access control.

## Setup

Install the module, then set the three preferences (Modules > this module > Configure) - each one is a
simple Yes/No switch. Saving regenerates `robots.txt` immediately.

Example output:

```
# Content Signals (https://contentsignals.org/)
Content-Signal: ai-train=no, search=yes, ai-input=yes
```

## Why this needs its own module (and not a direct file edit)

PrestaShop 9 regenerates `robots.txt` from scratch on various back-office actions (the admin page itself
says so: "Don't edit this file manually - use the appropriate hooks to modify its content"). A line added by
directly editing the generated file would simply be overwritten on the next regeneration.

Instead, this module hooks `actionAdminMetaAfterWriteRobotsFile` - fired by
`Tools::generateRobotsFile()` right after the Sitemap section is written, with the still-open file handle
(`$params['write_fd']`) passed by reference. Writing to that handle there survives every future
regeneration. (There is also an earlier `actionAdminMetaBeforeWriteRobotsFile` hook, which instead lets a
module mutate the `rb_data` array before anything is written - this module does not need that one.)

The appended line applies to the file's one and only `User-agent: *` block (right at the top), under the
normal robots.txt rule that a directive belongs to the nearest preceding `User-agent` line, regardless of
where in the file it physically appears.

## Troubleshooting: the line doesn't show up after installing

On at least one install, the hook did not run as part of the module's own `install()` step. If this happens
to you too: go to **Shop Parameters/Preferences > Traffic & SEO > SEO & URLs** and click
**"Generate robots.txt file"** once by hand - this calls the same core function with hooks enabled and
reliably picks it up.

## Security notes

No API keys, shop data or credentials are stored by this module - just three Yes/No configuration values.
