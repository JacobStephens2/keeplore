// Collection page progressive enhancements: filter the Add games list,
// copy plain-text/acquisition lists, remember folded sections, and preserve
// scroll position across inline item removals.

bindAddFilter();
bindCopy();
rememberFolds();
keepScroll();

function bindAddFilter() {
  document.querySelectorAll('.collection-add-form').forEach((form) => {
    const filter = form.querySelector('.collection-add-filter');
    const gamesOnly = form.querySelector('.collection-add-games-only');
    const list = form.querySelector('.collection-add-list');
    const empty = form.querySelector('.collection-add-empty');
    const submit = form.querySelector('.collection-add-submit');
    if (!filter || !list) {
      return;
    }
    const choices = [...list.querySelectorAll('.collection-choice')];

    function updateSubmit() {
      const selected = list.querySelectorAll('input:checked').length;
      submit.disabled = selected === 0;
      submit.textContent = selected === 0
        ? 'Add selected games'
        : `Add ${selected} ${selected === 1 ? 'game' : 'games'}`;
    }

    function applyFilter() {
      const needle = filter.value.trim().toLowerCase();
      let shown = 0;
      choices.forEach((choice) => {
        const match = choice.querySelector('input').checked
          || ((needle === '' || choice.dataset.title.includes(needle))
            && (!gamesOnly || !gamesOnly.checked || choice.dataset.game === '1'));
        choice.hidden = !match;
        shown += match ? 1 : 0;
      });
      if (empty) {
        empty.hidden = shown > 0;
      }
    }

    filter.addEventListener('input', applyFilter);
    if (gamesOnly) {
      gamesOnly.addEventListener('change', applyFilter);
    }
    applyFilter();
    filter.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') {
        event.preventDefault();
      }
    });
    list.addEventListener('change', updateSubmit);
    updateSubmit();
  });
}

function bindCopy() {
  document.querySelectorAll('.collection-copy').forEach((button) => {
    button.addEventListener('click', async () => {
      const target = document.getElementById(button.dataset.copy);
      const status = button.nextElementSibling;
      if (!target) {
        return;
      }
      try {
        await navigator.clipboard.writeText(target.value);
        if (status) {
          status.textContent = 'Copied.';
        }
      } catch (e) {
        target.select();
        if (status) {
          status.textContent = 'Press Ctrl/Cmd+C to copy.';
        }
      }
    });
  });
}

function rememberFolds() {
  const page = document.querySelector('.collection-page');
  if (!page) {
    return;
  }
  const key = `keeplore-collection-folds-${page.dataset.collectionKey || 'kept'}`;
  let saved = {};
  try {
    saved = JSON.parse(window.sessionStorage.getItem(key) || '{}') || {};
  } catch (e) {
    saved = {};
  }
  document.querySelectorAll('details[data-fold]').forEach((el) => {
    const id = el.dataset.fold;
    if (Object.prototype.hasOwnProperty.call(saved, id) && !el.hasAttribute('data-fold-keep-open')) {
      el.open = Boolean(saved[id]);
    }
    el.addEventListener('toggle', () => {
      saved[id] = el.open;
      try {
        window.sessionStorage.setItem(key, JSON.stringify(saved));
      } catch (e) {
        // Ignore storage errors.
      }
    });
  });
}

function keepScroll() {
  const key = 'keeplore-collection-scroll';
  try {
    const y = window.sessionStorage.getItem(key);
    if (y !== null) {
      window.sessionStorage.removeItem(key);
      window.scrollTo(0, Number(y) || 0);
    }
  } catch (e) {
    // Ignore storage errors.
  }
  document.querySelectorAll('.collection-keep-scroll').forEach((form) => {
    form.addEventListener('submit', () => {
      try {
        window.sessionStorage.setItem(key, String(window.scrollY));
      } catch (e) {
        // Ignore storage errors.
      }
    });
  });
}
