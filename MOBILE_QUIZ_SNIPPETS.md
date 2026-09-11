# Mobile quiz layout — the two pieces that go with the CSS

Append `student-mobile.css` to `assets/css/student.css` first. Then
these two small changes.

---

## 1. `student/quiz.php` — two elements

### Inside `.quiz-footer`, after the Save & Next button

```html
<button type="button" class="palette-open-btn" id="palette-open">
  <span id="palette-open-label">Questions</span>
</button>
```

### Immediately before `<div class="quiz-panel">`

```html
<div class="palette-scrim" id="palette-scrim"></div>
```

Nothing else moves. On a phone the CSS turns the existing
`.quiz-panel` into a bottom sheet; on a desktop it stays the right-hand
column and both of these are hidden.

---

## 2. `assets/js/quiz.js` — open and close

Add near the other wiring:

```js
(function () {
  var openBtn = document.getElementById('palette-open');
  var scrim   = document.getElementById('palette-scrim');
  if (!openBtn) return;

  function open()  { document.body.classList.add('palette-open'); }
  function close() { document.body.classList.remove('palette-open'); }

  openBtn.addEventListener('click', open);
  scrim.addEventListener('click', close);

  // Escape closes it, and so does picking a question — the point of
  // opening the palette is almost always to jump somewhere, and being
  // left staring at the sheet afterwards is a small daily annoyance.
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape') close();
  });

  var grid = document.getElementById('palette-grid');
  if (grid) {
    grid.addEventListener('click', function (ev) {
      if (ev.target.closest('button')) close();
    });
  }

  // Dragging back to desktop width with the sheet open would otherwise
  // leave the scrim covering the page.
  window.addEventListener('resize', function () {
    if (window.innerWidth >= 900) close();
  });

  // Keep the count on the button current. A student checks how many
  // are left far more often than they open the palette, so putting the
  // number on the button saves most of those taps.
  window.updatePaletteButton = function (answered, total) {
    var label = document.getElementById('palette-open-label');
    if (label) label.textContent = 'Questions — ' + answered + ' of ' + total + ' answered';
  };
})();
```

Then call `updatePaletteButton(answeredCount, totalCount)` wherever the
palette counts are already recalculated, so the button and the sheet
never disagree.

---

## What to check on a phone

- the question and all its options are visible without the layout
  clipping anything
- the three action buttons stay on screen while the question scrolls
- the palette opens, a number jumps to that question, and the sheet
  closes on its own
- tapping outside the sheet closes it
- Submit is reachable inside the sheet
- rotating to landscape does not strand anything off screen
- a long question with a figure still scrolls to the end above the
  action bar

Real device, real mobile data. A narrow browser window on a desktop
does not reproduce the on-screen keyboard, the safe-area inset, or how
much of the screen a thumb can actually reach.
