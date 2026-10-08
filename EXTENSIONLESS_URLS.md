# Extensionless URLs — the second half

`.htaccess` makes `/qbank/questions` work and redirects
`/qbank/questions.php` to it. On its own that means every link in the
app still points at the `.php`, and every click costs a redirect before
the page loads.

So `url()` has to stop emitting the extension. Replace it in
`lib/Helpers.php`:

```php
/**
 * Build a URL under the app root.
 *
 * The .php is dropped because .htaccess serves the file behind a tidy
 * path. Leaving it on would still work — the redirect catches it — but
 * every link would cost a round trip before the page even starts, and
 * the address bar would flicker from one form to the other.
 *
 * Only a trailing .php goes. A query string keeps its place, and
 * anything under assets/ or uploads/ is a real file requested by its
 * real name and is left exactly as it is.
 */
function url(string $path = ''): string
{
    $path = ltrim($path, '/');

    if ($path !== '' && !preg_match('#^(assets|uploads)/#', $path)) {
        $path = preg_replace('/\.php(?=$|\?)/', '', $path, 1);
    }

    return BASE_URL . '/' . $path;
}
```

---

## What else has to change

`url()` covers most links. These do not go through it and will still
show the extension:

**Form actions written by hand.** Grep `admin/`, `qbank/` and
`student/` for `action="` and look for anything ending `.php`. They
still work — a POST is never redirected — but the address bar shows the
extension after a submit that does not redirect.

Leave two alone on purpose:

- `qbank/publish_api.php`, posted to by `fetch` from `publish.php`
- `student/save_answer.php`, posted to by `quiz.js`

Both are POST-only endpoints that no one types, and changing them gains
nothing while risking a path that no longer resolves.

**`redirect()`** already calls `url()`, so it follows automatically.

---

## Check these after applying

- [ ] `/qbank/questions.php` redirects to `/qbank/questions`
- [ ] `/qbank/questions` loads
- [ ] signing in lands on the right page and the address has no `.php`
- [ ] a form that posts and redirects — saving a chapter — ends on a
      tidy URL
- [ ] **the publish bridge still works.** Run a publish. If a batch
      comes back empty or unauthorised, the `sync/` exclusion in
      `.htaccess` is not matching
- [ ] the quiz saves answers — watch the network tab for
      `save_answer.php` returning 200, not 301
- [ ] images inside questions still load
- [ ] `/AGENTS.md` and `/migrations/001_schema.sql` return 403

The publish and quiz lines are the ones that matter. Both are POSTs to
a `.php` path, and a redirect rule that catches them drops the body
without an error anyone would notice.
