# `qbank/publish.php` — the publish handler

`publish_api.php` has been rewritten to match the server's contract.
Three response shapes changed, so the button handler in `publish.php`
needs replacing. Everything above it — the checks handler and the
markup — stays as it is.

What changed:

- `question_ids` now returns `{ids: [], already_live: n}` rather than a
  bare array, and the ids exclude anything live already holds. On a
  re-publish that means almost nothing is uploaded rather than every
  image going up again to be skipped on arrival.
- `publish_batch` returns `{saved, skipped, failed: [{position, reason}]}`.
- `verify` returns `{ok, local_count, live_count, missing, missing_figures, is_visible}`.

Replace the whole `btnPublish.addEventListener('click', ...)` block
with this:

```js
  btnPublish.addEventListener('click', async () => {
    btnPublish.disabled = true;
    btnCheck.disabled = true;

    function post(action, extra) {
      const fd = new FormData();
      fd.append('action', action);
      fd.append('chapter_id', chapterId);
      fd.append('_csrf', csrf);
      for (const k in (extra || {})) fd.append(k, extra[k]);
      return fetch('publish_api.php', { method: 'POST', body: fd }).then(r => r.json());
    }

    // Built with textContent, never innerHTML: these strings carry
    // question text from the server, and this page is the admin's own
    // browser.
    function line(text, kind) {
      const el = document.createElement('div');
      if (kind) el.className = 'notice notice-' + kind;
      el.textContent = text;
      return el;
    }

    try {
      const idsRes = await post('question_ids');
      if (idsRes.error) throw new Error(idsRes.error);

      const ids = idsRes.ids || [];
      if (ids.length === 0) {
        statusDiv.replaceChildren(
          line('Everything in this chapter is already on live. Nothing to send.', 'success')
        );
        return;
      }

      const CHUNK = 25;
      const chunks = [];
      for (let i = 0; i < ids.length; i += CHUNK) chunks.push(ids.slice(i, i + CHUNK));

      let saved = 0, skipped = 0;
      const failed = [];

      for (let i = 0; i < chunks.length; i++) {
        statusDiv.replaceChildren(
          line('Sending batch ' + (i + 1) + ' of ' + chunks.length + '…')
        );

        const b = await post('publish_batch', { ids: chunks[i].join(',') });

        // A transport failure stops everything — the next batch would
        // fail the same way. Questions that failed validation do not:
        // the server kept the ones that worked, and a retry skips them
        // by fingerprint, so carrying on is right.
        if (b.error) throw new Error('Batch ' + (i + 1) + ': ' + b.error);

        saved   += b.saved   || 0;
        skipped += b.skipped || 0;
        (b.failed || []).forEach(f => failed.push(f));
      }

      statusDiv.replaceChildren(line('Verifying against the live server…'));
      const v = await post('verify');
      if (v.error) throw new Error(v.error);

      const out = document.createElement('div');
      out.appendChild(line(
        saved + ' published, ' + skipped + ' already there, ' + failed.length + ' failed.',
        v.ok && failed.length === 0 ? 'success' : 'warn'
      ));

      if (!v.ok) {
        out.appendChild(line(
          v.missing + ' question(s) did not arrive. Live has ' + v.live_count +
          ', this chapter has ' + v.local_count + '. Publish again — anything ' +
          'already there is skipped.', 'error'));
      }

      if (v.missing_figures > 0) {
        out.appendChild(line(
          v.missing_figures + ' question(s) on live point at a figure that is not ' +
          'on the server. Check those before letting students see the chapter.', 'error'));
      }

      if (!v.is_visible) {
        out.appendChild(line(
          'This chapter is hidden on live. A published chapter arrives hidden so ' +
          'somebody can look at it first — turn it on from Chapters when you are ready.',
          'warn'));
      }

      failed.forEach(f => out.appendChild(
        line('Question #' + f.position + ': ' + f.reason, 'error')));

      statusDiv.replaceChildren(out);

    } catch (e) {
      statusDiv.appendChild(line(e.message, 'error'));
      btnPublish.disabled = false;
      btnCheck.disabled = false;
    }
  });
```

Two smaller things on the same page:

**The check panel builds HTML from server strings with `innerHTML`.**
Those strings contain question text. Use `textContent` there too.

**`btn-success` is not a class that exists.** `admin.css` has
`btn-primary` and `btn-danger`. The publish button should be
`btn-primary`.

And the inline `style="margin: 20px 0"` and `style="max-width: 400px"`
belong in the stylesheet.